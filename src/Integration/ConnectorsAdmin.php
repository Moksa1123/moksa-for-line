<?php
/**
 * The Connectors screen: add, change, switch off and delete connectors,
 * make and revoke API keys, replace a signing secret, send a test event,
 * and read the recent calls and failed deliveries.
 *
 * Every action is a form posted back to this page, with its own nonce, for
 * people who can manage the site. An action that makes a key or a secret
 * answers with the page itself instead of a redirect, so the plain text is
 * only ever in that one response (sent as no-store) -- never in a URL, a
 * transient or the database.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

use Mofoline\Admin\AdminModule;
use Mofoline\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

class ConnectorsAdmin {

	const PAGE = AdminModule::SLUG . '-connectors';

	/** Actions a form may post, each checked against its own nonce. */
	const ACTIONS = array( 'save', 'delete', 'issue_key', 'revoke_key', 'rotate', 'ping' );

	/**
	 * What this response shows once: connector id, key, secret, notice.
	 *
	 * @var array{connector?:string,key?:string,secret?:string,done?:string,error?:string}
	 */
	private static $reveal = array();

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
	}

	public function menu(): void {
		$hook = add_submenu_page(
			AdminModule::SLUG,
			__( 'Connectors', 'moksa-for-line' ),
			__( 'Connectors', 'moksa-for-line' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);

		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'handle_post' ) );
		}
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<div class="mofoline-group-tabs-wrap">';
		\Mofoline\Admin\Menu::tabs( self::PAGE );
		echo '</div>';

		include MOFOLINE_DIR . 'views/connectors.php';
	}

	/**
	 * Run a posted action before the page is drawn.
	 */
	public function handle_post(): void {
		$action = Ajax::key( 'mofoline_do' );

		if ( '' === $action ) {
			return;
		}

		if ( ! in_array( $action, self::ACTIONS, true ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage connectors.', 'moksa-for-line' ), 403 );
		}

		check_admin_referer( 'mofoline_connector_' . $action );

		$id = Ajax::key( 'connector' );

		// Each form carries a one-time token. Sending the same form again
		// (reload, back button) would otherwise make another key, or drop
		// old keys a second time; it is refused instead.
		$once = Ajax::key( 'mofoline_once' );
		$seen = 'mofoline_once_' . md5( $once );

		if ( '' === $once || false !== get_transient( $seen ) ) {
			self::back( '' !== $id ? array( 'connector' => $id ) : array(), 'mofoline_resubmitted' );

			return;
		}

		set_transient( $seen, 1, HOUR_IN_SECONDS );

		switch ( $action ) {
			case 'save':
				$this->save( $id );
				break;

			case 'delete':
				Connectors::delete( $id );
				self::back( array(), '', 'deleted' );
				break;

			case 'issue_key':
				$this->reveal_or_back( $id, Connectors::issue_key( $id, Ajax::flag( 'immediate' ) ), 'key', 'key_issued' );
				break;

			case 'revoke_key':
				$result = Connectors::revoke_key( $id, Ajax::key( 'key_id' ) );
				self::back( array( 'connector' => $id ), is_wp_error( $result ) ? $result->get_error_code() : '', 'key_revoked' );
				break;

			case 'rotate':
				$this->reveal_or_back( $id, Connectors::rotate_secret( $id, Ajax::flag( 'immediate' ) ), 'secret', 'rotated' );
				break;

			case 'ping':
				$result = Webhooks::ping( $id );
				self::back( array( 'connector' => $id ), is_wp_error( $result ) ? $result->get_error_code() : '', 'pinged' );
				break;
		}
	}

	/**
	 * What this response shows once, if anything.
	 *
	 * @return array{connector?:string,key?:string,secret?:string,done?:string,error?:string}
	 */
	public static function reveal(): array {
		return self::$reveal;
	}

	// --- Internals --------------------------------------------------------------

	/**
	 * @param string $id Connector id, or '' for a new one.
	 */
	private function save( string $id ): void {
		$input = array(
			'name'           => Ajax::text( 'name' ),
			'enabled'        => Ajax::flag( 'enabled' ),
			'scopes'         => Ajax::texts( 'scopes' ),
			'events'         => Ajax::texts( 'events' ),
			'webhook_url'    => Ajax::raw_url( 'webhook_url' ),
			'previous_hours' => Ajax::int( 'previous_hours', Connectors::PREVIOUS_HOURS_DEFAULT ),
		);

		if ( '' !== $id ) {
			$result = Connectors::update( $id, $input );
			self::back( array( 'connector' => $id ), is_wp_error( $result ) ? $result->get_error_code() : '', 'saved' );

			return;
		}

		$result = Connectors::create( $input );

		if ( is_wp_error( $result ) ) {
			self::back( array( 'new' => '1' ), $result->get_error_code() );

			return;
		}

		self::no_store();
		self::$reveal = array(
			'connector' => (string) $result['id'],
			'key'       => (string) $result['key_plain'],
			'secret'    => (string) $result['secret_plain'],
			'done'      => 'created',
		);
	}

	/**
	 * Show a new key or secret on this response, or go back with the error.
	 *
	 * @param string           $id     Connector id.
	 * @param string|\WP_Error $result Plain text, or the error.
	 * @param string           $what   `key` or `secret`.
	 * @param string           $done   Notice key.
	 */
	private function reveal_or_back( string $id, $result, string $what, string $done ): void {
		if ( is_wp_error( $result ) ) {
			self::back( array( 'connector' => $id ), $result->get_error_code() );

			return;
		}

		self::no_store();
		self::$reveal = array(
			'connector' => $id,
			$what       => (string) $result,
			'done'      => $done,
		);
	}

	private static function no_store(): void {
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
	}

	/**
	 * @param array  $args   Query arguments.
	 * @param string $error  Error code.
	 * @param string $notice Notice key, shown when there is no error.
	 */
	private static function back( array $args, string $error = '', string $notice = '' ): void {
		$args['page'] = self::PAGE;

		if ( '' !== $error ) {
			$args['error'] = $error;
		} elseif ( '' !== $notice ) {
			$args['done'] = $notice;
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}
}
