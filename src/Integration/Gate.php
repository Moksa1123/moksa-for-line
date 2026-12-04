<?php
/**
 * The checks every connector call passes, in order:
 *
 *   1. signed in (WordPress checks the application password)   401
 *   2. the account is bound to a connector that is switched on  403 mofoline_connector_disabled
 *   3. the connector has the route's scopes ticked, and the
 *      account really holds each matching capability           403 mofoline_scope_denied
 *   4. under the connector's per-minute limit                  429 mofoline_rate_limited
 *
 * Scope and connector come before the limit, so a refused account does not
 * use up anyone's allowance. Every call that reaches step 2 is logged
 * against its connector after the response is built, refusals included.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

class Gate {

	/** Calls per connector per minute, by kind. */
	const LIMITS = array(
		'lookup'  => 60,
		'refused' => 60,
	);

	/**
	 * Connector id the current request was checked against.
	 *
	 * @var string
	 */
	private static $connector_id = '';

	/**
	 * Build a permission callback for a route.
	 *
	 * @param string[] $scopes Scopes the route needs.
	 * @param string   $kind   Which limit applies.
	 * @return callable
	 */
	public static function permission( array $scopes, string $kind ): callable {
		return static function () use ( $scopes, $kind ) {
			return self::check( $scopes, $kind );
		};
	}

	/**
	 * @param string[] $scopes Scopes the route needs.
	 * @param string   $kind   Which limit applies.
	 * @return true|WP_Error
	 */
	public static function check( array $scopes, string $kind ) {
		self::$connector_id = '';

		$user_id = get_current_user_id();

		// Only an application password counts: a browser session on the
		// same account, however it came about, does not.
		if ( $user_id <= 0 || null === rest_get_authenticated_app_password() ) {
			return new WP_Error( 'rest_not_logged_in', __( 'Sign in with the connector account\'s application password.', 'moksa-for-line' ), array( 'status' => 401 ) );
		}

		$connector = Connectors::for_user( $user_id );

		if ( null === $connector ) {
			return self::refuse( 'mofoline_connector_disabled', $user_id );
		}

		self::$connector_id = (string) $connector['id'];

		// The account is checked again here, not only when it was chosen:
		// one given more rights since then is no longer used.
		if ( empty( $connector['enabled'] ) || ! Connectors::account_allowed( $user_id ) ) {
			return self::refuse( 'mofoline_connector_disabled', $user_id );
		}

		foreach ( $scopes as $scope ) {
			$cap = Connectors::SCOPES[ $scope ] ?? '';

			if ( '' === $cap || ! in_array( $scope, (array) $connector['scopes'], true ) || ! current_user_can( $cap ) ) {
				return self::refuse( 'mofoline_scope_denied', $user_id );
			}
		}

		$wait = self::spend( self::$connector_id, $kind );

		return $wait > 0 ? self::limited( $wait ) : true;
	}

	/**
	 * @param int $wait Seconds until the next window.
	 */
	private static function limited( int $wait ): WP_Error {
		return new WP_Error(
			'mofoline_rate_limited',
			__( 'Too many requests. Try again after the time in the Retry-After header.', 'moksa-for-line' ),
			array(
				'status'      => 429,
				'retry_after' => $wait,
			)
		);
	}

	/**
	 * Count one call against the connector's current minute.
	 *
	 * @param string $id   Connector id.
	 * @param string $kind Which limit applies.
	 * @return int Seconds to wait, or 0 when the call may go ahead.
	 */
	private static function spend( string $id, string $kind ): int {
		/**
		 * Calls a connector may make per minute.
		 *
		 * @param int    $limit Default for this kind of call.
		 * @param string $kind  Kind of call, such as `lookup`.
		 * @param string $id    Connector id.
		 */
		$limit  = max( 1, (int) apply_filters( 'mofoline_connector_rate_limit', self::LIMITS[ $kind ] ?? 60, $kind, $id ) );
		$now    = time();
		$window = (int) floor( $now / MINUTE_IN_SECONDS );
		$key    = 'mofoline_rl_' . $id . '_' . $kind . '_' . $window;
		$used   = (int) get_transient( $key );
		$wait   = MINUTE_IN_SECONDS - ( $now % MINUTE_IN_SECONDS );

		if ( $used >= $limit ) {
			return max( 1, $wait );
		}

		set_transient( $key, $used + 1, MINUTE_IN_SECONDS * 2 );

		return 0;
	}

	/**
	 * A 403. Refusals are limited per account too, so a refused password
	 * cannot be used to hammer the site or fill the call log; past the limit
	 * the answer is a 429 that is not logged.
	 *
	 * @param string $code    Error code.
	 * @param int    $user_id Account that called.
	 */
	private static function refuse( string $code, int $user_id ): WP_Error {
		$wait = self::spend( 'u' . $user_id, 'refused' );

		if ( $wait > 0 ) {
			self::$connector_id = '';

			return self::limited( $wait );
		}

		$messages = array(
			'mofoline_connector_disabled' => __( 'This account is not bound to a connector that is switched on.', 'moksa-for-line' ),
			'mofoline_scope_denied'       => __( 'This connector is not allowed to use this endpoint.', 'moksa-for-line' ),
		);

		return new WP_Error( $code, $messages[ $code ] ?? $code, array( 'status' => 403 ) );
	}

	/**
	 * After a connector route has answered: add Retry-After to a rate-limit
	 * refusal and log the call.
	 *
	 * @param WP_HTTP_Response $response Response.
	 * @param mixed            $server   REST server.
	 * @param WP_REST_Request  $request  Request.
	 * @return WP_HTTP_Response
	 */
	public static function after_dispatch( $response, $server, $request ) {
		if ( ! $response instanceof WP_HTTP_Response || ! $request instanceof WP_REST_Request ) {
			return $response;
		}

		$route = $response instanceof WP_REST_Response ? (string) $response->get_matched_route() : '';

		if ( ! self::is_connector_route( '' !== $route ? $route : (string) $request->get_route() ) ) {
			return $response;
		}

		$data = $response->get_data();
		$code = is_array( $data ) && isset( $data['code'] ) && $response->get_status() >= 400 ? (string) $data['code'] : '';

		if ( 'mofoline_rate_limited' === $code && isset( $data['data']['retry_after'] ) ) {
			$response->header( 'Retry-After', (string) (int) $data['data']['retry_after'] );
		}

		if ( '' !== self::$connector_id && '' !== $route ) {
			CallLog::call(
				self::$connector_id,
				(string) $request->get_method(),
				CallLog::template( $route, LinksController::NAMESPACE_V1 ),
				(int) $response->get_status(),
				$code,
				(int) round( timer_float() * 1000 )
			);
		}

		self::$connector_id = '';

		return $response;
	}

	/**
	 * @param string $route Route or matched pattern.
	 */
	private static function is_connector_route( string $route ): bool {
		return 0 === strpos( $route, '/' . LinksController::NAMESPACE_V1 . '/links/' );
	}
}
