<?php
/**
 * The checks every connector call passes, in order:
 *
 *   0. over HTTPS (local development sites excepted)            403 mofoline_https_required
 *      and this address has not failed too often this minute    429 mofoline_rate_limited
 *   1. a valid API key in `Authorization: Bearer` or
 *      `X-Moksa-Key`                                            401 mofoline_unauthorized
 *   2. the key's connector is switched on                       403 mofoline_connector_disabled
 *   3. the connector has the route's scopes ticked              403 mofoline_scope_denied
 *   4. under the connector's per-minute limit                   429 mofoline_rate_limited
 *
 * The key is checked here, in the routes' own permission callback, and never
 * signs anyone in: it opens this plugin's connector routes and nothing else
 * on the site. A request that carries a key is judged by the key alone, so
 * a wrong key fails even when the browser also sends a login cookie.
 *
 * Calls that get past step 1 are logged against their connector after the
 * response is built, refusals included, with the last four characters of
 * the key used. The key itself is never logged or echoed back.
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

	/** Failed key checks allowed from one address per minute. */
	const AUTH_FAILURES = 20;

	/** Addresses whose failures are counted in one minute, at most. */
	const AUTH_ADDRESSES = 200;

	/** Transient holding this minute's failure counts for every address. */
	const AUTH_TALLY = 'mofoline_auth_failures_';

	/**
	 * Connector id and key hint the current request was checked against.
	 *
	 * @var string
	 */
	private static $connector_id = '';

	/** @var string */
	private static $key_hint = '';

	/**
	 * Permission answers already given, per request object. Keyed by the
	 * object itself, so an answer can never pass to a later request, even
	 * in a server process that handles many.
	 *
	 * @var \WeakMap<WP_REST_Request,array<string,true|WP_Error>>|null
	 */
	private static $answers = null;

	/**
	 * Build a permission callback for a route.
	 *
	 * @param string[] $scopes Scopes the route needs.
	 * @param string   $kind   Which limit applies.
	 * @return callable
	 */
	public static function permission( array $scopes, string $kind ): callable {
		return static function ( $request ) use ( $scopes, $kind ) {
			if ( ! $request instanceof WP_REST_Request ) {
				return self::check( new WP_REST_Request(), $scopes, $kind );
			}

			// WordPress runs a route's permission check again while building
			// the Allow header. The answer is kept for the request, so a call
			// is counted against the limits once, not twice.
			self::$answers = self::$answers ?? new \WeakMap();
			$key           = implode( ',', $scopes ) . '|' . $kind;
			$given         = self::$answers[ $request ] ?? array();

			if ( ! array_key_exists( $key, $given ) ) {
				$given[ $key ]             = self::check( $request, $scopes, $kind );
				self::$answers[ $request ] = $given;
			}

			return $given[ $key ];
		};
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @param string[]        $scopes  Scopes the route needs.
	 * @param string          $kind    Which limit applies.
	 * @return true|WP_Error
	 */
	public static function check( WP_REST_Request $request, array $scopes, string $kind ) {
		self::$connector_id = '';
		self::$key_hint     = '';

		/**
		 * Whether connector calls must arrive over HTTPS. By default they
		 * must, except on a site whose environment type is `local`.
		 *
		 * @param bool $required Whether HTTPS is required.
		 */
		$https_required = (bool) apply_filters( 'mofoline_api_require_https', 'local' !== wp_get_environment_type() );

		if ( $https_required && ! is_ssl() ) {
			return new WP_Error( 'mofoline_https_required', __( 'Connector calls must use HTTPS.', 'moksa-for-line' ), array( 'status' => 403 ) );
		}

		$presented = self::presented_key( $request );

		if ( null === $presented ) {
			return self::unauthorized( 'invalid_key' );
		}

		if ( '' === $presented ) {
			return self::unauthorized( 'missing_credentials' );
		}

		// Read the keys fresh: a key revoked a moment ago must fail even in a
		// server process that has served this site before.
		Connectors::flush_cache();
		$found = Connectors::verify_key( $presented );

		if ( ! $found['ok'] ) {
			return self::unauthorized( (string) $found['reason'] );
		}

		$connector          = $found['connector'];
		self::$connector_id = (string) $connector['id'];
		self::$key_hint     = (string) $found['key']['key_hint'];

		if ( empty( $connector['enabled'] ) ) {
			return self::refuse( 'mofoline_connector_disabled' );
		}

		foreach ( $scopes as $scope ) {
			if ( ! in_array( $scope, (array) $connector['scopes'], true ) ) {
				return self::refuse( 'mofoline_scope_denied' );
			}
		}

		$wait = self::spend( 'c_' . self::$connector_id . '_' . $kind, self::limit( $kind ) );

		if ( $wait > 0 ) {
			// Only the first refusal of the minute is logged, so a caller
			// hammering past its limit does not rewrite the log every time.
			if ( self::spend( 'c_' . self::$connector_id . '_limited', 1 ) > 0 ) {
				self::$connector_id = '';
			}

			return self::limited( $wait );
		}

		Connectors::touch_key( self::$connector_id, (string) $found['key']['key_id'] );

		return true;
	}

	/**
	 * The connector the current request was let in as, or null. Set only
	 * while a connector route is being answered.
	 *
	 * @return array|null
	 */
	public static function current() {
		return '' !== self::$connector_id ? Connectors::get( self::$connector_id ) : null;
	}

	/**
	 * A 401. Failures are counted per address; once an address has failed
	 * too often this minute, its further failures get a 429 instead. A
	 * request with a valid key never reaches this, so someone guessing from
	 * behind the same proxy cannot lock a working connector out.
	 *
	 * @param string $reason missing_credentials, invalid_key or expired_key.
	 */
	private static function unauthorized( string $reason ): WP_Error {
		if ( self::count_failure( self::address_bucket() ) ) {
			return self::limited( self::seconds_left() );
		}

		$messages = array(
			'missing_credentials' => __( 'No API key was sent. Send it as "Authorization: Bearer <key>" or in the X-Moksa-Key header.', 'moksa-for-line' ),
			'expired_key'         => __( 'This API key was replaced and its overlap period is over. Use the new key.', 'moksa-for-line' ),
			'invalid_key'         => __( 'The API key is not valid. It may have been revoked or replaced.', 'moksa-for-line' ),
		);

		return new WP_Error(
			'mofoline_unauthorized',
			$messages[ $reason ] ?? $messages['invalid_key'],
			array(
				'status' => 401,
				'reason' => isset( $messages[ $reason ] ) ? $reason : 'invalid_key',
			)
		);
	}

	/**
	 * The key from `Authorization: Bearer` or `X-Moksa-Key` (for hosts that
	 * drop the Authorization header). Never from the query string, which
	 * ends up in server logs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string|null The key, '' when none was sent, or null when the
	 *                     two headers disagree.
	 */
	private static function presented_key( WP_REST_Request $request ) {
		$authorization = trim( (string) $request->get_header( 'authorization' ) );
		$bearer        = 0 === stripos( $authorization, 'bearer ' ) ? trim( substr( $authorization, 7 ) ) : '';
		$header        = trim( (string) $request->get_header( 'x_moksa_key' ) );

		if ( '' !== $bearer && '' !== $header && ! hash_equals( $bearer, $header ) ) {
			return null;
		}

		return '' !== $bearer ? $bearer : $header;
	}

	/**
	 * A bucket name for the caller's address, from REMOTE_ADDR only (a
	 * forwarded-for header is whatever the caller says it is). An IPv6
	 * address counts by its /64 network, which one machine can fill with
	 * addresses of its own. The address is hashed, so it is not stored as
	 * such.
	 */
	public static function address_bucket(): string {
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$binary = '' !== $ip ? inet_pton( $ip ) : false;

		if ( is_string( $binary ) && 16 === strlen( $binary ) ) {
			$ip = bin2hex( substr( $binary, 0, 8 ) ) . '/64';
		}

		return substr( hash( 'sha256', $ip ), 0, 16 );
	}

	/** Name of this minute's failure tally. */
	public static function failures_key(): string {
		return self::AUTH_TALLY . (int) floor( time() / MINUTE_IN_SECONDS );
	}

	/**
	 * Count a failed key check for an address. All addresses share one
	 * tally per minute holding at most AUTH_ADDRESSES of them; past that,
	 * new addresses go uncounted rather than growing the options table.
	 *
	 * @param string $address Address bucket.
	 * @return bool Whether this address had already failed too often this
	 *              minute (the failure is then not counted again).
	 */
	private static function count_failure( string $address ): bool {
		$key   = self::failures_key();
		$tally = get_transient( $key );
		$tally = is_array( $tally ) ? $tally : array();
		$used  = (int) ( $tally[ $address ] ?? 0 );

		if ( $used >= self::AUTH_FAILURES ) {
			return true;
		}

		if ( 0 === $used && count( $tally ) >= self::AUTH_ADDRESSES ) {
			return false;
		}

		$tally[ $address ] = $used + 1;
		set_transient( $key, $tally, MINUTE_IN_SECONDS );

		return false;
	}

	/**
	 * @param string $kind Which limit applies.
	 */
	private static function limit( string $kind ): int {
		/**
		 * Calls a connector may make per minute.
		 *
		 * @param int    $limit Default for this kind of call.
		 * @param string $kind  Kind of call, such as `lookup`.
		 * @param string $id    Connector id.
		 */
		return max( 1, (int) apply_filters( 'mofoline_connector_rate_limit', self::LIMITS[ $kind ] ?? 60, $kind, self::$connector_id ) );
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
	 * @param string $bucket Counter name.
	 */
	private static function window_key( string $bucket ): string {
		return 'mofoline_rl_' . $bucket . '_' . (int) floor( time() / MINUTE_IN_SECONDS );
	}

	private static function seconds_left(): int {
		return max( 1, MINUTE_IN_SECONDS - ( time() % MINUTE_IN_SECONDS ) );
	}

	/**
	 * Count one against a counter's current minute.
	 *
	 * @param string $bucket Counter name.
	 * @param int    $limit  Allowed per minute.
	 * @return int Seconds to wait, or 0 when the call may go ahead.
	 */
	private static function spend( string $bucket, int $limit ): int {
		$key  = self::window_key( $bucket );
		$used = (int) get_transient( $key );

		if ( $used >= $limit ) {
			return self::seconds_left();
		}

		set_transient( $key, $used + 1, MINUTE_IN_SECONDS * 2 );

		return 0;
	}

	/**
	 * A 403. Refusals are limited per connector too, so a valid key for a
	 * switched-off connector cannot hammer the site or fill the call log;
	 * past the limit the answer is a 429 that is not logged.
	 *
	 * @param string $code Error code.
	 */
	private static function refuse( string $code ): WP_Error {
		$wait = self::spend( 'c_' . self::$connector_id . '_refused', self::limit( 'refused' ) );

		if ( $wait > 0 ) {
			self::$connector_id = '';

			return self::limited( $wait );
		}

		$messages = array(
			'mofoline_connector_disabled' => __( 'This connector is switched off.', 'moksa-for-line' ),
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

		// No user is signed in on a key call, so core adds no cache headers;
		// without these a page cache could hand a keyed answer to anyone.
		$response->header( 'Cache-Control', 'no-store, private' );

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
				(int) round( timer_float() * 1000 ),
				self::$key_hint
			);
		}

		self::$connector_id = '';
		self::$key_hint     = '';

		return $response;
	}

	/**
	 * @param string $route Route or matched pattern.
	 */
	private static function is_connector_route( string $route ): bool {
		$base = '/' . LinksController::NAMESPACE_V1;

		return $route === $base . '/health' || $route === $base . '/links' || 0 === strpos( $route, $base . '/links/' );
	}
}
