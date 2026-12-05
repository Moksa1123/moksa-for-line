<?php
/**
 * Connectors: the outside systems a site lets in.
 *
 * Each connector calls in with an API key this plugin issues. Only a keyed
 * hash of the key's secret part is kept, with its last four characters for
 * the screen; the key itself is shown once, when it is made. A connector has
 * at most two keys at a time, so a replacement can overlap the old one while
 * the outside system switches over. What a connector may do is its list of
 * scopes; no WordPress account is involved.
 *
 * A connector may also receive events at a webhook URL, signed with a secret
 * kept encrypted here (it is needed in full to sign) and shown once.
 *
 * Everything lives in options that are not autoloaded; there is no table.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

use Mofoline\Support\Crypto;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class Connectors {

	const OPTION      = 'mofoline_connectors';
	const SEQ_OPTION  = 'mofoline_connectors_seq';
	const SALT_OPTION = 'mofoline_api_key_salt';
	const USED_PREFIX = 'mofoline_api_key_used_';

	/** Scopes a connector may be given. Names never change once released; new ones may be added. */
	const SCOPES = array( 'line:links:read' );

	/** Scopes ticked on a new connector. */
	const DEFAULT_SCOPES = array( 'line:links:read' );

	/** Events a connector may subscribe to. `ping` is only ever sent on request. */
	const EVENTS = array( 'mofoline.link.created', 'mofoline.link.removed' );

	/** How long a replaced signing secret keeps signing, in hours: default and bounds. */
	const PREVIOUS_HOURS_DEFAULT = 24;
	const PREVIOUS_HOURS_MIN     = 1;
	const PREVIOUS_HOURS_MAX     = 168;

	/** API keys: prefix, how many may be valid at once, and how long a replaced one lasts. */
	const KEY_PREFIX     = 'mofoline';
	const KEYS_MAX       = 2;
	const KEY_GRACE      = DAY_IN_SECONDS;
	const KEY_TOUCH_SECS = 60;

	/** @var array<string,array>|null */
	private static $cache = null;

	/**
	 * Every connector, keyed by id.
	 *
	 * @return array<string,array>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = is_array( $stored ) ? $stored : array();
		}

		return self::$cache;
	}

	public static function exists_any(): bool {
		return array() !== self::all();
	}

	/**
	 * @param string $id Connector id.
	 * @return array|null
	 */
	public static function get( string $id ) {
		$all = self::all();

		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Add a connector with its first API key and its signing secret. Both
	 * come back in plain text under `key_plain` and `secret_plain` -- the
	 * only time either is available.
	 *
	 * @param array $input name, enabled, scopes, webhook_url, events, previous_hours.
	 * @return array|WP_Error
	 */
	public static function create( array $input ) {
		if ( ! Crypto::available() ) {
			return new WP_Error( 'mofoline_no_crypto', __( 'This server cannot encrypt the signing secret (the OpenSSL extension is missing), so a connector cannot be added. Ask your host to enable OpenSSL.', 'moksa-for-line' ) );
		}

		$now       = time();
		$connector = array(
			'id'               => '',
			'name'             => '',
			'enabled'          => true,
			'scopes'           => self::DEFAULT_SCOPES,
			'created'          => $now,
			'updated'          => $now,
			'source'           => 'manual',
			'keys'             => array(),
			'webhook_url'      => '',
			'events'           => self::EVENTS,
			'secret'           => '',
			'secret_last4'     => '',
			'previous_secret'  => '',
			'previous_expires' => 0,
			'previous_hours'   => self::PREVIOUS_HOURS_DEFAULT,
		);

		$connector = self::apply_input( $connector, $input );

		if ( is_wp_error( $connector ) ) {
			return $connector;
		}

		// Claim the number before anything else, so two people adding a
		// connector at once never get the same id.
		$seq = max( 1, (int) get_option( self::SEQ_OPTION, 1 ) );

		while ( null !== self::get( 'c' . $seq ) ) {
			++$seq;
		}

		update_option( self::SEQ_OPTION, $seq + 1, false );
		$connector['id'] = 'c' . $seq;

		$plain                     = self::random_hex( 32 );
		$connector['secret']       = Crypto::encrypt( $plain );
		$connector['secret_last4'] = substr( $plain, -4 );

		$made              = self::make_key();
		$connector['keys'] = array( $made['record'] );

		self::put( $connector );
		EventLog::install();

		$connector['key_plain']    = $made['plain'];
		$connector['secret_plain'] = $plain;

		return $connector;
	}

	/**
	 * Change a connector's settings.
	 *
	 * @param string $id    Connector id.
	 * @param array  $input Any of the fields create() takes.
	 * @return array|WP_Error
	 */
	public static function update( string $id, array $input ) {
		$before = self::get( $id );

		if ( null === $before ) {
			return self::missing();
		}

		$after = self::apply_input( $before, $input );

		if ( is_wp_error( $after ) ) {
			return $after;
		}

		$after['updated'] = time();
		self::put( $after );

		return $after;
	}

	/**
	 * Remove a connector, its keys and its logs.
	 *
	 * @param string $id Connector id.
	 */
	public static function delete( string $id ): void {
		if ( null === self::get( $id ) ) {
			return;
		}

		$all = self::all();
		unset( $all[ $id ] );
		self::write( $all );

		delete_option( self::USED_PREFIX . $id );
		CallLog::forget( $id );
		Webhooks::forget( $id );
	}

	// --- API keys ---------------------------------------------------------------

	/**
	 * Issue a new API key. Normally the keys already there stay valid for
	 * one more day, so the outside system can switch over without a gap;
	 * `$immediate` drops them at once, for a key that leaked. With two keys
	 * already valid, one must be revoked first, unless both are dropped.
	 *
	 * @param string $id        Connector id.
	 * @param bool   $immediate Drop the keys already there now.
	 * @return string|WP_Error The new key in plain text.
	 */
	public static function issue_key( string $id, bool $immediate = false ) {
		$connector = self::get( $id );

		if ( null === $connector ) {
			return self::missing();
		}

		$keys = self::live_keys( $connector );

		if ( $immediate ) {
			$keys = array();
		} else {
			if ( count( $keys ) >= self::KEYS_MAX ) {
				return new WP_Error( 'mofoline_too_many_keys', __( 'This connector already has two keys. Revoke one before making another.', 'moksa-for-line' ) );
			}

			$until = time() + self::KEY_GRACE;

			foreach ( $keys as $i => $key ) {
				if ( empty( $key['expires'] ) || (int) $key['expires'] > $until ) {
					$keys[ $i ]['expires'] = $until;
				}
			}
		}

		$made                 = self::make_key();
		$keys[]               = $made['record'];
		$connector['keys']    = array_values( $keys );
		$connector['updated'] = time();
		self::put( $connector );

		return $made['plain'];
	}

	/**
	 * Revoke one API key at once.
	 *
	 * @param string $id     Connector id.
	 * @param string $key_id Key id.
	 * @return true|WP_Error
	 */
	public static function revoke_key( string $id, string $key_id ) {
		$connector = self::get( $id );

		if ( null === $connector ) {
			return self::missing();
		}

		$keys = array_values(
			array_filter(
				self::live_keys( $connector ),
				static function ( array $key ) use ( $key_id ): bool {
					return ! hash_equals( (string) $key['key_id'], $key_id );
				}
			)
		);

		$connector['keys']    = $keys;
		$connector['updated'] = time();
		self::put( $connector );

		return true;
	}

	/**
	 * Keys that are still valid.
	 *
	 * @param array $connector Connector.
	 * @return array[]
	 */
	public static function live_keys( array $connector ): array {
		$now = time();

		return array_values(
			array_filter(
				(array) ( $connector['keys'] ?? array() ),
				static function ( $key ) use ( $now ): bool {
					return is_array( $key ) && ( empty( $key['expires'] ) || (int) $key['expires'] > $now );
				}
			)
		);
	}

	/**
	 * Check a presented API key. The same work is done whether or not the
	 * key id exists, so the time taken does not tell which ids are real.
	 *
	 * @param string $presented The key as sent.
	 * @return array{ok:bool,reason:string,connector?:array,key?:array}
	 */
	public static function verify_key( string $presented ): array {
		$parsed = self::parse_key( $presented );
		$salt   = (string) get_option( self::SALT_OPTION, '' );
		$found  = null;

		if ( null !== $parsed ) {
			foreach ( self::all() as $connector ) {
				foreach ( (array) ( $connector['keys'] ?? array() ) as $key ) {
					if ( is_array( $key ) && hash_equals( (string) $key['key_id'], $parsed['key_id'] ) ) {
						$found = array(
							'connector' => $connector,
							'key'       => $key,
						);
					}
				}
			}
		}

		$expected = null !== $found ? (string) $found['key']['key_hash'] : str_repeat( '0', 64 );
		$actual   = hash_hmac( 'sha256', null !== $parsed ? $parsed['secret'] : $presented, '' !== $salt ? $salt : 'none' );

		if ( null === $found || '' === $salt || ! hash_equals( $expected, $actual ) ) {
			return array(
				'ok'     => false,
				'reason' => 'invalid_key',
			);
		}

		if ( ! empty( $found['key']['expires'] ) && (int) $found['key']['expires'] <= time() ) {
			return array(
				'ok'     => false,
				'reason' => 'expired_key',
			);
		}

		return array(
			'ok'        => true,
			'reason'    => '',
			'connector' => $found['connector'],
			'key'       => $found['key'],
		);
	}

	/**
	 * Record when a key was last used, at most once a minute, in an option
	 * per connector: a call never rewrites the connectors themselves, so it
	 * cannot write back a key that was revoked a moment earlier.
	 *
	 * @param string $id     Connector id.
	 * @param string $key_id Key id.
	 */
	public static function touch_key( string $id, string $key_id ): void {
		$used = self::used( $id );
		$now  = time();

		if ( $now - (int) ( $used[ $key_id ] ?? 0 ) < self::KEY_TOUCH_SECS ) {
			return;
		}

		$used[ $key_id ] = $now;
		update_option( self::USED_PREFIX . $id, $used, false );
	}

	/**
	 * When a key was last used, or 0.
	 *
	 * @param string $id     Connector id.
	 * @param string $key_id Key id.
	 */
	public static function key_last_used( string $id, string $key_id ): int {
		return (int) ( self::used( $id )[ $key_id ] ?? 0 );
	}

	/**
	 * @param string $id Connector id.
	 * @return array<string,int>
	 */
	private static function used( string $id ): array {
		$used = get_option( self::USED_PREFIX . $id, array() );

		return is_array( $used ) ? $used : array();
	}

	/**
	 * Forget last-used times of a connector's keys that no longer exist.
	 *
	 * @param array $connector Connector as stored.
	 */
	private static function prune_used( array $connector ): void {
		$used = self::used( (string) $connector['id'] );

		if ( array() === $used ) {
			return;
		}

		$kept = array_intersect_key( $used, array_flip( wp_list_pluck( (array) $connector['keys'], 'key_id' ) ) );

		if ( count( $kept ) !== count( $used ) ) {
			update_option( self::USED_PREFIX . $connector['id'], $kept, false );
		}
	}

	// --- Signing secret -----------------------------------------------------------

	/**
	 * Issue a new signing secret. Normally the old one keeps signing until
	 * its grace period ends, so the receiver can switch over without missing
	 * an event; `$immediate` drops it at once, for a secret that leaked.
	 *
	 * @param string $id        Connector id.
	 * @param bool   $immediate Drop the old secret now.
	 * @return string|WP_Error The new secret in plain text.
	 */
	public static function rotate_secret( string $id, bool $immediate = false ) {
		$connector = self::get( $id );

		if ( null === $connector ) {
			return self::missing();
		}

		if ( ! Crypto::available() ) {
			return new WP_Error( 'mofoline_no_crypto', __( 'This server cannot encrypt the signing secret (the OpenSSL extension is missing), so a connector cannot be added. Ask your host to enable OpenSSL.', 'moksa-for-line' ) );
		}

		$plain = self::random_hex( 32 );

		if ( $immediate ) {
			$connector['previous_secret']  = '';
			$connector['previous_expires'] = 0;
		} else {
			$connector['previous_secret']  = $connector['secret'];
			$connector['previous_expires'] = time() + HOUR_IN_SECONDS * (int) $connector['previous_hours'];
		}

		$connector['secret']       = Crypto::encrypt( $plain );
		$connector['secret_last4'] = substr( $plain, -4 );
		$connector['updated']      = time();
		self::put( $connector );

		return $plain;
	}

	/**
	 * The secrets that sign a delivery right now: the current one, then the
	 * replaced one while its grace period lasts.
	 *
	 * @param array $connector Connector.
	 * @return string[]
	 */
	public static function signing_secrets( array $connector ): array {
		$secrets = array();
		$current = Crypto::decrypt( (string) $connector['secret'] );

		if ( '' !== $current ) {
			$secrets[] = $current;
		}

		if ( '' !== (string) $connector['previous_secret'] && (int) $connector['previous_expires'] > time() ) {
			$previous = Crypto::decrypt( (string) $connector['previous_secret'] );

			if ( '' !== $previous ) {
				$secrets[] = $previous;
			}
		}

		return $secrets;
	}

	// --- Internals --------------------------------------------------------------

	/**
	 * Validate and merge form input into a connector.
	 *
	 * @param array $connector Current state.
	 * @param array $input     Submitted fields.
	 * @return array|WP_Error
	 */
	private static function apply_input( array $connector, array $input ) {
		if ( array_key_exists( 'name', $input ) ) {
			$name = mb_substr( sanitize_text_field( (string) $input['name'] ), 0, 60 );

			if ( '' === $name ) {
				return new WP_Error( 'mofoline_invalid_name', __( 'Give the connector a name.', 'moksa-for-line' ) );
			}

			$connector['name'] = $name;
		}

		if ( array_key_exists( 'enabled', $input ) ) {
			$connector['enabled'] = (bool) $input['enabled'];
		}

		if ( array_key_exists( 'scopes', $input ) ) {
			$connector['scopes'] = array_values( array_intersect( self::SCOPES, array_map( 'strval', (array) $input['scopes'] ) ) );
		}

		if ( array_key_exists( 'events', $input ) ) {
			$connector['events'] = array_values( array_intersect( self::EVENTS, array_map( 'strval', (array) $input['events'] ) ) );
		}

		if ( array_key_exists( 'webhook_url', $input ) ) {
			$url = trim( (string) $input['webhook_url'] );

			if ( '' !== $url ) {
				$url = esc_url_raw( $url, array( 'https' ) );

				if ( '' === $url || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
					return new WP_Error( 'mofoline_invalid_webhook_url', __( 'The webhook address must start with https://.', 'moksa-for-line' ) );
				}
			}

			$connector['webhook_url'] = $url;
		}

		if ( array_key_exists( 'previous_hours', $input ) ) {
			$connector['previous_hours'] = min( self::PREVIOUS_HOURS_MAX, max( self::PREVIOUS_HOURS_MIN, (int) $input['previous_hours'] ) );
		}

		return $connector;
	}

	/**
	 * A new key: its plain text, and the record kept for it.
	 *
	 * @return array{plain:string,record:array}
	 */
	private static function make_key(): array {
		$key_id = self::random_hex( 6 );
		$secret = self::random_hex( 32 );

		return array(
			'plain'  => self::KEY_PREFIX . '_' . $key_id . '_' . $secret,
			'record' => array(
				'key_id'   => $key_id,
				'key_hash' => hash_hmac( 'sha256', $secret, self::salt() ),
				'key_hint' => substr( $secret, -4 ),
				'created'  => time(),
				'expires'  => 0,
			),
		);
	}

	/**
	 * @param string $presented The key as sent.
	 * @return array{key_id:string,secret:string}|null
	 */
	private static function parse_key( string $presented ) {
		if ( 1 !== preg_match( '/^' . self::KEY_PREFIX . '_([0-9a-f]{12})_([0-9a-f]{64})$/', $presented, $m ) ) {
			return null;
		}

		return array(
			'key_id' => $m[1],
			'secret' => $m[2],
		);
	}

	/**
	 * The plugin's own salt for key hashes, made on first use. It is not
	 * WordPress's salts, so changing those does not break every key.
	 */
	private static function salt(): string {
		$salt = (string) get_option( self::SALT_OPTION, '' );

		if ( '' === $salt ) {
			$salt = self::random_hex( 32 );
			add_option( self::SALT_OPTION, $salt, '', false );
			$salt = (string) get_option( self::SALT_OPTION, $salt );
		}

		return $salt;
	}

	/**
	 * @param int $bytes Random bytes.
	 */
	private static function random_hex( int $bytes ): string {
		return bin2hex( random_bytes( $bytes ) );
	}

	private static function missing(): WP_Error {
		return new WP_Error( 'mofoline_not_found', __( 'That connector no longer exists.', 'moksa-for-line' ) );
	}

	/**
	 * @param array $connector Connector to store.
	 */
	private static function put( array $connector ): void {
		unset( $connector['key_plain'], $connector['secret_plain'] );

		// Expired keys go on any write, so they need no cron.
		$connector['keys'] = self::live_keys( $connector );

		$all                     = self::all();
		$all[ $connector['id'] ] = $connector;
		self::write( $all );
		self::prune_used( $connector );
	}

	/**
	 * @param array<string,array> $all Every connector.
	 */
	private static function write( array $all ): void {
		self::$cache = $all;
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Forget the in-memory copy, for tests and long-running processes.
	 */
	public static function flush_cache(): void {
		self::$cache = null;
	}
}
