<?php
/**
 * The Connectors screen: add, change, switch off and delete connectors,
 * replace a signing secret, send a test event, and read the recent calls and
 * failed deliveries.
 *
 * Every action is its own admin-post form with its own nonce, limited to
 * people who can manage the site, because saving a connector changes another
 * account's capabilities.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

use Mofoline\Admin\AdminModule;
use Mofoline\Admin\Ajax;
use Mofoline\Support\Crypto;

defined( 'ABSPATH' ) || exit;

class ConnectorsAdmin {

	const PAGE = AdminModule::SLUG . '-connectors';

	/** A new secret waits here for the one page view that shows it. */
	const SECRET_TRANSIENT = 'mofoline_connector_secret_';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );

		foreach ( array( 'save', 'delete', 'rotate', 'ping' ) as $action ) {
			add_action( 'admin_post_mofoline_connector_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	public function menu(): void {
		add_submenu_page(
			AdminModule::SLUG,
			__( 'Connectors', 'moksa-for-line' ),
			__( 'Connectors', 'moksa-for-line' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		include MOFOLINE_DIR . 'views/connectors.php';
	}

	public function handle_save(): void {
		$this->guard( 'mofoline_connector_save' );

		$id    = Ajax::key( 'connector' );
		$input = array(
			'name'           => Ajax::text( 'name' ),
			'enabled'        => Ajax::flag( 'enabled' ),
			'user_id'        => Ajax::int( 'user_id' ),
			'scopes'         => Ajax::texts( 'scopes' ),
			'events'         => Ajax::texts( 'events' ),
			'webhook_url'    => Ajax::raw_url( 'webhook_url' ),
			'previous_hours' => Ajax::int( 'previous_hours', Connectors::PREVIOUS_HOURS_DEFAULT ),
		);

		if ( '' === $id ) {
			$result = Connectors::create( $input );

			if ( is_wp_error( $result ) ) {
				self::back( array( 'new' => '1' ), $result->get_error_code() );
			}

			self::hold_secret( (string) $result['id'], (string) $result['secret_plain'] );
			self::back( array( 'connector' => $result['id'] ), '', 'created' );
		}

		$result = Connectors::update( $id, $input );

		if ( is_wp_error( $result ) ) {
			self::back( array( 'connector' => $id ), $result->get_error_code() );
		}

		self::back( array( 'connector' => $id ), '', 'saved' );
	}

	public function handle_delete(): void {
		$this->guard( 'mofoline_connector_delete' );
		Connectors::delete( Ajax::key( 'connector' ) );
		self::back( array(), '', 'deleted' );
	}

	public function handle_rotate(): void {
		$this->guard( 'mofoline_connector_rotate' );

		$id     = Ajax::key( 'connector' );
		$result = Connectors::rotate_secret( $id, Ajax::flag( 'immediate' ) );

		if ( is_wp_error( $result ) ) {
			self::back( array( 'connector' => $id ), $result->get_error_code() );
		}

		self::hold_secret( $id, $result );
		self::back( array( 'connector' => $id ), '', 'rotated' );
	}

	public function handle_ping(): void {
		$this->guard( 'mofoline_connector_ping' );

		$id     = Ajax::key( 'connector' );
		$result = Webhooks::ping( $id );

		if ( is_wp_error( $result ) ) {
			self::back( array( 'connector' => $id ), $result->get_error_code() );
		}

		self::back( array( 'connector' => $id ), '', 'pinged' );
	}

	/**
	 * The secret shown once after it was made, then forgotten.
	 *
	 * @param string $id Connector id.
	 */
	public static function take_secret( string $id ): string {
		$key    = self::SECRET_TRANSIENT . get_current_user_id() . '_' . $id;
		$stored = (string) get_transient( $key );
		delete_transient( $key );

		return '' === $stored ? '' : Crypto::decrypt( $stored );
	}

	/**
	 * Accounts that may be chosen: no role (or only the points plugin's API
	 * role), nothing beyond integration capabilities, and not already used by
	 * another connector. The connector's own account is always listed, so
	 * the form can still be saved after that account was given more rights.
	 *
	 * @param int $current The connector's account, if any.
	 * @return \WP_User[]
	 */
	public static function account_choices( int $current ): array {
		$taken = array();

		foreach ( Connectors::all() as $connector ) {
			$taken[ (int) $connector['user_id'] ] = true;
		}

		$roles = array_diff( array_keys( wp_roles()->roles ), array( 'moksafopoi_points_api' ) );
		$users = get_users(
			array(
				'role__not_in' => $roles,
				'number'       => 500,
				'orderby'      => 'login',
			)
		);

		$choices = array();

		foreach ( $users as $user ) {
			if ( $user->ID === $current || ( ! isset( $taken[ $user->ID ] ) && Connectors::account_allowed( $user->ID ) ) ) {
				$choices[] = $user;
			}
		}

		if ( $current > 0 && ! in_array( $current, wp_list_pluck( $choices, 'ID' ), true ) ) {
			$own = get_userdata( $current );

			if ( $own ) {
				array_unshift( $choices, $own );
			}
		}

		return $choices;
	}

	// --- Internals --------------------------------------------------------------

	/**
	 * @param string $action Nonce action.
	 */
	private function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage connectors.', 'moksa-for-line' ), 403 );
		}

		check_admin_referer( $action );
	}

	/**
	 * @param string $id     Connector id.
	 * @param string $secret Secret in plain text.
	 */
	private static function hold_secret( string $id, string $secret ): void {
		// Encrypted like the stored secret, so a database copy taken before
		// the page is opened does not hold it in plain text either.
		set_transient( self::SECRET_TRANSIENT . get_current_user_id() . '_' . $id, Crypto::encrypt( $secret ), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * @param array  $args   Query arguments.
	 * @param string $error  Error code.
	 * @param string $notice Notice key.
	 */
	private static function back( array $args, string $error = '', string $notice = '' ): void {
		$args['page'] = self::PAGE;

		if ( '' !== $error ) {
			$args['error'] = $error;
		}

		if ( '' !== $notice ) {
			$args['done'] = $notice;
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}
}
