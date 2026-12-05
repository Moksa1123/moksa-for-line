<?php
/**
 * Events sent to connectors: a LINE binding was made or removed, and a test
 * `ping` on request.
 *
 * An event says what happened and carries ids only; the receiver asks the
 * REST API for anything more. Every delivery runs from WP-Cron, never during
 * a sign-in, with the event in the scheduled job's arguments -- there is no
 * queue table. That suits the handful of events bindings produce; each
 * connector holds at most QUEUE_LIMIT waiting deliveries.
 *
 * Signature: `X-Moksa-Signature: t=<unix seconds>,v1=<hex>`, where v1 is
 * HMAC-SHA256 over `t + "." + raw body`. While a replaced secret is still in
 * its grace period a second v1 signed with it follows. Each attempt is signed
 * afresh with the current time, so a retry is never too old to accept.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

use Mofoline\Support\Features;

defined( 'ABSPATH' ) || exit;

class Webhooks {

	const CRON_HOOK = 'mofoline_webhook_deliver';

	const API_VERSION = 1;

	/** Waits before attempts 2 to 8, in seconds. */
	const RETRY_DELAYS = array( 60, 300, 1800, 7200, 21600, 43200, 86400 );

	const QUEUE_LIMIT = 200;

	const TIMEOUT = 5;

	/** Connectors whose queue overflowed, until the owner has seen it. */
	const QUEUE_FULL_OPTION = 'mofoline_webhook_queue_full';

	/** Deliveries attempted in one cron run. */
	const PER_RUN = 20;

	/**
	 * While true, binding changes send no events.
	 *
	 * @var bool
	 */
	private static $suppressed = false;

	/**
	 * Deliveries attempted so far in this request.
	 *
	 * @var int
	 */
	private static $sent_this_run = 0;

	/**
	 * Stop or resume sending binding events, for bulk imports.
	 *
	 * @param bool $suppressed Whether to hold events back.
	 */
	public static function suppress( bool $suppressed ): void {
		self::$suppressed = $suppressed;
	}

	/**
	 * @param int    $wp_user_id   WordPress user id.
	 * @param string $line_user_id LINE user id.
	 */
	public static function on_linked( $wp_user_id, $line_user_id ): void {
		if ( self::$suppressed ) {
			return;
		}

		self::emit(
			'mofoline.link.created',
			array(
				'wp_user_id'   => (int) $wp_user_id,
				'line_user_id' => (string) $line_user_id,
			)
		);
	}

	/**
	 * @param int    $wp_user_id   WordPress user id.
	 * @param string $line_user_id LINE user id.
	 * @param string $reason       Why the binding ended.
	 */
	public static function on_unlinked( $wp_user_id, $line_user_id, $reason = 'admin' ): void {
		if ( self::$suppressed ) {
			return;
		}

		$reasons = array( 'user', 'admin', 'account_deleted', 'privacy_erasure' );

		self::emit(
			'mofoline.link.removed',
			array(
				'wp_user_id'   => (int) $wp_user_id,
				'line_user_id' => (string) $line_user_id,
				'reason'       => in_array( $reason, $reasons, true ) ? $reason : 'admin',
			)
		);
	}

	/**
	 * Queue a test event for one connector, whatever it subscribes to.
	 *
	 * @param string $connector_id Connector id.
	 * @return string|\WP_Error Event id.
	 */
	public static function ping( string $connector_id ) {
		$connector = Connectors::get( $connector_id );

		if ( null === $connector || '' === (string) $connector['webhook_url'] ) {
			return new \WP_Error( 'mofoline_no_webhook', __( 'Enter a webhook address for this connector first.', 'moksa-for-line' ) );
		}

		if ( empty( $connector['enabled'] ) ) {
			return new \WP_Error( 'mofoline_connector_disabled', __( 'Switch the connector on first.', 'moksa-for-line' ) );
		}

		$envelope = self::envelope( 'ping', new \stdClass() );

		if ( self::enqueue( $connector, $envelope ) ) {
			return $envelope['event_id'];
		}

		return self::pending( $connector_id ) >= self::QUEUE_LIMIT
			? new \WP_Error( 'mofoline_queue_full', __( 'This connector already has too many events waiting.', 'moksa-for-line' ) )
			: new \WP_Error( 'mofoline_not_scheduled', __( 'The test event could not be scheduled. Another plugin may be blocking scheduled tasks.', 'moksa-for-line' ) );
	}

	/**
	 * Send an event to every connector that is on, has an address and
	 * subscribes to it.
	 *
	 * @param string $type Event type.
	 * @param array  $data Ids only.
	 */
	public static function emit( string $type, array $data ): void {
		if ( ! Connectors::exists_any() ) {
			return;
		}

		// One envelope for the event log and every webhook, so a receiver
		// that reads both sees the same event id.
		$envelope = self::envelope( $type, $data );
		EventLog::record( $envelope );

		if ( ! Features::on( 'connectors' ) ) {
			return;
		}

		foreach ( Connectors::all() as $connector ) {
			if ( empty( $connector['enabled'] ) || '' === (string) $connector['webhook_url'] || ! in_array( $type, (array) $connector['events'], true ) ) {
				continue;
			}

			self::enqueue( $connector, $envelope );
		}
	}

	/**
	 * Run one delivery attempt. Hooked to the cron job.
	 *
	 * @param string $connector_id Connector id.
	 * @param string $body         Raw JSON body, identical on every attempt.
	 * @param int    $attempt      Which attempt this is, from 1.
	 */
	public static function deliver( $connector_id, $body, $attempt = 1 ): void {
		$connector_id = (string) $connector_id;
		$body         = (string) $body;
		$attempt      = max( 1, (int) $attempt );
		$event        = json_decode( $body, true );
		$event_id     = is_array( $event ) ? (string) ( $event['event_id'] ?? '' ) : '';
		$type         = is_array( $event ) ? (string) ( $event['type'] ?? '' ) : '';
		$connector    = Connectors::get( $connector_id );

		if ( null === $connector ) {
			return;
		}

		$url = (string) $connector['webhook_url'];

		if ( empty( $connector['enabled'] ) || ! Features::on( 'connectors' ) || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			CallLog::failure( $connector_id, $event_id, $type, 'disabled', $attempt, 0 );
			return;
		}

		// One cron run sends a limited number, so a backlog never holds up
		// the site's other scheduled work; the rest wait a minute.
		if ( ++self::$sent_this_run > self::PER_RUN ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK, array( $connector_id, $body, $attempt ) );
			return;
		}

		// A secret that can no longer be decrypted (the site's salts changed)
		// would send an unsigned event the receiver must refuse.
		$secrets = Connectors::signing_secrets( $connector );

		if ( array() === $secrets ) {
			CallLog::failure( $connector_id, $event_id, $type, 'no_secret', $attempt, 0 );
			return;
		}

		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'user-agent'  => 'Moksa-Webhook/1 (moksa-for-line/' . MOFOLINE_VERSION . ')',
				'headers'     => array(
					'Content-Type'      => 'application/json',
					'X-Moksa-Event'     => $type,
					'X-Moksa-Event-Id'  => $event_id,
					'X-Moksa-Signature' => self::signature( $body, $secrets, time() ),
				),
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			self::retry_or_give_up( $connector_id, $body, $attempt, $event_id, $type, 'network' );
			return;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( $status >= 200 && $status < 300 ) {
			return;
		}

		if ( 408 === $status || 429 === $status || $status >= 500 ) {
			self::retry_or_give_up( $connector_id, $body, $attempt, $event_id, $type, $status );
			return;
		}

		// Any other answer means the receiver refused it; sending it again
		// would only be refused again.
		CallLog::failure( $connector_id, $event_id, $type, $status, $attempt, 0 );
	}

	/**
	 * The signature header value.
	 *
	 * @param string   $body    Raw body.
	 * @param string[] $secrets Secrets to sign with.
	 * @param int      $time    Unix time.
	 */
	public static function signature( string $body, array $secrets, int $time ): string {
		$parts = array( 't=' . $time );

		foreach ( $secrets as $secret ) {
			$parts[] = 'v1=' . hash_hmac( 'sha256', $time . '.' . $body, $secret );
		}

		return implode( ',', $parts );
	}

	/**
	 * How many deliveries are waiting for a connector.
	 *
	 * @param string $connector_id Connector id.
	 */
	public static function pending( string $connector_id ): int {
		$count = 0;

		foreach ( (array) _get_cron_array() as $hooks ) {
			if ( empty( $hooks[ self::CRON_HOOK ] ) ) {
				continue;
			}

			foreach ( $hooks[ self::CRON_HOOK ] as $job ) {
				if ( isset( $job['args'][0] ) && $job['args'][0] === $connector_id ) {
					++$count;
				}
			}
		}

		return $count;
	}

	/**
	 * Connectors whose queue overflowed since the owner last looked.
	 *
	 * @return string[]
	 */
	public static function overflowed(): array {
		return array_values( (array) get_option( self::QUEUE_FULL_OPTION, array() ) );
	}

	/**
	 * The owner has seen a connector's overflow notice.
	 *
	 * @param string $connector_id Connector id.
	 */
	public static function clear_overflowed( string $connector_id ): void {
		$full = (array) get_option( self::QUEUE_FULL_OPTION, array() );

		if ( isset( $full[ $connector_id ] ) ) {
			unset( $full[ $connector_id ] );
			update_option( self::QUEUE_FULL_OPTION, $full, false );
		}
	}

	/**
	 * Drop everything waiting for a connector that was deleted.
	 *
	 * @param string $connector_id Connector id.
	 */
	public static function forget( string $connector_id ): void {
		self::clear_overflowed( $connector_id );

		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			foreach ( (array) ( $hooks[ self::CRON_HOOK ] ?? array() ) as $job ) {
				if ( isset( $job['args'][0] ) && $job['args'][0] === $connector_id ) {
					wp_unschedule_event( (int) $time, self::CRON_HOOK, $job['args'] );
				}
			}
		}
	}

	// --- Internals --------------------------------------------------------------

	/**
	 * @param string           $type Event type.
	 * @param array|\stdClass  $data Event data.
	 */
	private static function envelope( string $type, $data ): array {
		return array(
			'event_id'    => wp_generate_uuid4(),
			'type'        => $type,
			'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'api_version' => self::API_VERSION,
			'site'        => home_url(),
			'data'        => $data,
		);
	}

	/**
	 * @param array $connector Connector.
	 * @param array $envelope  Event.
	 * @return bool False when the queue was full.
	 */
	private static function enqueue( array $connector, array $envelope ): bool {
		$id = (string) $connector['id'];

		if ( self::pending( $id ) >= self::QUEUE_LIMIT ) {
			CallLog::failure( $id, (string) $envelope['event_id'], (string) $envelope['type'], 'queue_full', 0, 0 );

			$full        = (array) get_option( self::QUEUE_FULL_OPTION, array() );
			$full[ $id ] = $id;
			update_option( self::QUEUE_FULL_OPTION, $full, false );

			return false;
		}

		$scheduled = wp_schedule_single_event( time(), self::CRON_HOOK, array( $id, (string) wp_json_encode( $envelope ), 1 ) );

		if ( true !== $scheduled ) {
			CallLog::failure( $id, (string) $envelope['event_id'], (string) $envelope['type'], 'not_scheduled', 0, 0 );

			return false;
		}

		return true;
	}

	/**
	 * @param string     $connector_id Connector id.
	 * @param string     $body         Raw body.
	 * @param int        $attempt      Attempt that just failed.
	 * @param string     $event_id     Event id.
	 * @param string     $type         Event type.
	 * @param int|string $result       HTTP status or error kind.
	 */
	private static function retry_or_give_up( string $connector_id, string $body, int $attempt, string $event_id, string $type, $result ): void {
		$delay = self::RETRY_DELAYS[ $attempt - 1 ] ?? 0;

		if ( $delay <= 0 ) {
			CallLog::failure( $connector_id, $event_id, $type, $result, $attempt, 0 );
			return;
		}

		$next = time() + $delay;
		wp_schedule_single_event( $next, self::CRON_HOOK, array( $connector_id, $body, $attempt + 1 ) );
		CallLog::failure( $connector_id, $event_id, $type, $result, $attempt, $next );
	}
}
