<?php
/**
 * Connectors: the outside systems a site lets in.
 *
 * Each connector is bound to one WordPress account, which calls in with an
 * application password. What the account may do is a list of scopes; each
 * scope is a capability this plugin adds to that account directly, so a role
 * change in the user editor never drops it. Only capabilities this plugin
 * added are recorded in `granted`, and only those are ever taken away.
 *
 * A connector may also receive events at a webhook URL, signed with a secret
 * kept encrypted here and shown to the site owner once.
 *
 * Everything lives in two options that are not autoloaded; there is no table.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

use Mofoline\Support\Crypto;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

class Connectors {

	const OPTION     = 'mofoline_connectors';
	const SEQ_OPTION = 'mofoline_connectors_seq';

	/** Scope => capability. Names never change once released; new ones may be added. */
	const SCOPES = array(
		'line:links:read' => 'mofoline_links_read',
	);

	/** Scopes ticked on a new connector. */
	const DEFAULT_SCOPES = array( 'line:links:read' );

	/** Events a connector may subscribe to. `ping` is only ever sent on request. */
	const EVENTS = array( 'mofoline.link.created', 'mofoline.link.removed' );

	/** How long a replaced secret keeps signing, in hours: default and bounds. */
	const PREVIOUS_HOURS_DEFAULT = 24;
	const PREVIOUS_HOURS_MIN     = 1;
	const PREVIOUS_HOURS_MAX     = 168;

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
	 * The connector an account is bound to.
	 *
	 * @param int $user_id WordPress user id.
	 * @return array|null
	 */
	public static function for_user( int $user_id ) {
		if ( $user_id <= 0 ) {
			return null;
		}

		foreach ( self::all() as $connector ) {
			if ( (int) $connector['user_id'] === $user_id ) {
				return $connector;
			}
		}

		return null;
	}

	/**
	 * Add a connector. Returns the new connector, with its secret in plain
	 * text under `secret_plain` -- the only time it is ever available.
	 *
	 * @param array $input name, enabled, user_id, scopes, webhook_url, events, previous_hours.
	 * @return array|WP_Error
	 */
	public static function create( array $input ) {
		if ( ! Crypto::available() ) {
			return new WP_Error( 'mofoline_no_crypto', __( 'This server cannot encrypt the signing secret (the OpenSSL extension is missing), so a connector cannot be added. Ask your host to enable OpenSSL.', 'moksa-for-line' ) );
		}

		// Claim the number before anything else, so two people adding a
		// connector at once never get the same id.
		$seq = max( 1, (int) get_option( self::SEQ_OPTION, 1 ) );

		while ( null !== self::get( 'c' . $seq ) ) {
			++$seq;
		}

		update_option( self::SEQ_OPTION, $seq + 1, false );
		$id = 'c' . $seq;

		$now       = time();
		$connector = array(
			'id'               => $id,
			'name'             => '',
			'enabled'          => true,
			'user_id'          => 0,
			'scopes'           => self::DEFAULT_SCOPES,
			'granted'          => array(),
			'created'          => $now,
			'updated'          => $now,
			'source'           => 'manual',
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

		$plain                     = self::new_secret();
		$connector['secret']       = Crypto::encrypt( $plain );
		$connector['secret_last4'] = substr( $plain, -4 );

		$connector = self::sync_caps( null, $connector );
		self::put( $connector );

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
			return new WP_Error( 'mofoline_not_found', __( 'That connector no longer exists.', 'moksa-for-line' ) );
		}

		$after = self::apply_input( $before, $input );

		if ( is_wp_error( $after ) ) {
			return $after;
		}

		$after            = self::sync_caps( $before, $after );
		$after['updated'] = time();
		self::put( $after );

		return $after;
	}

	/**
	 * Remove a connector, the capabilities it added and its logs.
	 *
	 * @param string $id Connector id.
	 */
	public static function delete( string $id ): void {
		$before = self::get( $id );

		if ( null === $before ) {
			return;
		}

		self::sync_caps( $before, null );

		$all = self::all();
		unset( $all[ $id ] );
		self::write( $all );

		CallLog::forget( $id );
		Webhooks::forget( $id );
	}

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
			return new WP_Error( 'mofoline_not_found', __( 'That connector no longer exists.', 'moksa-for-line' ) );
		}

		if ( ! Crypto::available() ) {
			return new WP_Error( 'mofoline_no_crypto', __( 'This server cannot encrypt the signing secret (the OpenSSL extension is missing), so a connector cannot be added. Ask your host to enable OpenSSL.', 'moksa-for-line' ) );
		}

		$plain = self::new_secret();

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

	/**
	 * When an integration account is deleted, its connector stops and waits
	 * for a new account to be chosen.
	 *
	 * @param int $user_id Deleted user.
	 */
	public static function on_user_deleted( $user_id ): void {
		$connector = self::for_user( (int) $user_id );

		if ( null === $connector ) {
			return;
		}

		$connector['enabled'] = false;
		$connector['user_id'] = 0;
		$connector['granted'] = array();
		$connector['updated'] = time();
		self::put( $connector );
	}

	/**
	 * Whether an account may serve a connector: everything it can do comes
	 * from integration capabilities -- this plugin's, or the points plugin's
	 * API ones when one outside system uses the same account for both -- so
	 * a leaked application password opens nothing else, not even wp-admin.
	 * Checked when the account is chosen and again on every call, in case
	 * someone gave the account more afterwards.
	 *
	 * @param int $user_id WordPress user id.
	 */
	public static function account_allowed( int $user_id ): bool {
		$user = get_userdata( $user_id );

		if ( ! $user instanceof WP_User || is_super_admin( $user_id ) ) {
			return false;
		}

		foreach ( array_keys( array_filter( (array) $user->allcaps ) ) as $cap ) {
			if ( 0 !== strpos( (string) $cap, 'mofoline_' ) && 0 !== strpos( (string) $cap, 'moksafopoi_' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Take away every capability any connector added. Used on uninstall.
	 */
	public static function revoke_all(): void {
		foreach ( self::all() as $connector ) {
			self::sync_caps( $connector, null );
		}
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

		$account_changed = false;

		if ( array_key_exists( 'user_id', $input ) && (int) $input['user_id'] !== (int) $connector['user_id'] ) {
			$user_id = (int) $input['user_id'];
			$taken   = $user_id > 0 ? self::for_user( $user_id ) : null;

			if ( null !== $taken && $taken['id'] !== $connector['id'] ) {
				return new WP_Error( 'mofoline_account_taken', __( 'That account is already used by another connector. Each connector needs its own account.', 'moksa-for-line' ) );
			}

			$connector['user_id'] = $user_id;
			$account_changed      = true;
		}

		if ( array_key_exists( 'scopes', $input ) ) {
			$connector['scopes'] = array_values( array_intersect( array_keys( self::SCOPES ), array_map( 'strval', (array) $input['scopes'] ) ) );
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

		// A switched-off connector can always be saved, so it can be turned
		// off or renamed even after its account was deleted or given more
		// rights. Switching on, or choosing a new account, needs a usable one.
		$user_id = (int) $connector['user_id'];

		if ( $connector['enabled'] && $user_id <= 0 ) {
			return new WP_Error( 'mofoline_invalid_account', __( 'Choose the account this connector signs in with.', 'moksa-for-line' ) );
		}

		if ( $user_id > 0 && ( $connector['enabled'] || $account_changed ) && ! self::account_allowed( $user_id ) ) {
			return new WP_Error( 'mofoline_invalid_account', __( 'Choose an account with no role that cannot manage the site. Create a separate account for each connector.', 'moksa-for-line' ) );
		}

		return $connector;
	}

	/**
	 * Bring the accounts' capabilities in line with a change. A capability
	 * the account already had from elsewhere is left alone and not recorded,
	 * so it is never taken away either.
	 *
	 * @param array|null $before Connector before the change, or null when new.
	 * @param array|null $after  Connector after the change, or null when deleted.
	 * @return array|null `$after` with `granted` updated.
	 */
	private static function sync_caps( $before, $after ) {
		$old_user = $before ? (int) $before['user_id'] : 0;
		$granted  = $before ? (array) $before['granted'] : array();
		$new_user = $after ? (int) $after['user_id'] : 0;
		$wanted   = array();

		if ( $after && $after['enabled'] && $new_user > 0 ) {
			foreach ( (array) $after['scopes'] as $scope ) {
				if ( isset( self::SCOPES[ $scope ] ) ) {
					$wanted[] = self::SCOPES[ $scope ];
				}
			}
		}

		// A different account: everything goes from the old one first.
		if ( $old_user > 0 && $old_user !== $new_user ) {
			self::remove_caps( $old_user, $granted );
			$granted = array();
		}

		if ( $new_user > 0 ) {
			self::remove_caps( $new_user, array_diff( $granted, $wanted ) );

			$user = get_userdata( $new_user );
			$keep = array();

			foreach ( $wanted as $cap ) {
				if ( ! $user instanceof WP_User ) {
					break;
				}

				// Ours already: put it back if something removed it.
				if ( in_array( $cap, $granted, true ) ) {
					if ( empty( $user->caps[ $cap ] ) ) {
						$user->add_cap( $cap );
					}
					$keep[] = $cap;
				} elseif ( ! $user->has_cap( $cap ) ) {
					$user->add_cap( $cap );
					$keep[] = $cap;
				}
			}

			$granted = $keep;
		}

		if ( null === $after ) {
			return null;
		}

		$after['granted'] = array_values( array_unique( $granted ) );

		return $after;
	}

	/**
	 * @param int      $user_id WordPress user id.
	 * @param string[] $caps    Capabilities to remove.
	 */
	private static function remove_caps( int $user_id, array $caps ): void {
		$user = get_userdata( $user_id );

		if ( ! $user instanceof WP_User ) {
			return;
		}

		foreach ( $caps as $cap ) {
			$user->remove_cap( $cap );
		}
	}

	private static function new_secret(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * @param array $connector Connector to store.
	 */
	private static function put( array $connector ): void {
		unset( $connector['secret_plain'] );

		$all                     = self::all();
		$all[ $connector['id'] ] = $connector;
		self::write( $all );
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
