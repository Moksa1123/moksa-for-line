<?php
/**
 * Local test helper for the grouped menu and feature switches (never shipped).
 * Admin-only REST routes:
 *   GET  /g3/v1/menu/state    raw facts the upgrade detection reads, and the result
 *   POST /g3/v1/menu/upgrade  make the site look like it is upgrading from
 *                             db_version 1.0.4 (feature settings removed), then
 *                             run the upgrade; { raw_defaults: true } also
 *                             removes inbox_enabled and member_card, as on a
 *                             site that never saved them; { pay: true } first
 *                             sets pay_enabled '1', placeholder LINE Pay
 *                             credentials, the store currency and the gateway
 *                             switch, and needs the payments table empty
 *   POST /g3/v1/menu/pay-checkout  whether the LINE Pay gateway is registered
 *                             and offered at checkout on this request
 *   POST /g3/v1/menu/pay-restore   put back what { pay: true } changed
 */
add_action(
	'rest_api_init',
	function () {
		$admin = function () {
			return current_user_can( 'manage_options' );
		};

		$state = function () {
			global $wpdb;
			wp_cache_flush();
			\Mofoline\Support\Options::flush_cache();
			$rows = array();
			foreach ( array( 'messages', 'conversations', 'auto_replies', 'quick_replies', 'flows', 'richmenus', 'notify_history', 'payments' ) as $t ) {
				$rows[ $t ] = (bool) $wpdb->get_var( 'SELECT 1 FROM ' . $wpdb->prefix . 'mofoline_' . $t . ' LIMIT 1' );
			}
			$raw = array();
			foreach ( array( 'db_version', 'inbox_enabled', 'member_card', 'woo_notify', 'pay_enabled', 'ai_enabled', 'greeting_message', 'liff_id', 'liff_chat_id', 'liff_pay_id' ) as $k ) {
				$raw[ $k ] = get_option( 'mofoline_' . $k, null );
			}
			$on = array();
			foreach ( array_keys( \Mofoline\Support\Features::OPTIONS ) as $f ) {
				$on[ $f ] = \Mofoline\Support\Features::on( $f );
			}
			$stored = array();
			foreach ( \Mofoline\Support\Features::OPTIONS as $f => $opt ) {
				$stored[ $f ] = get_option( 'mofoline_' . $opt, null );
			}
			return array(
				'rows'       => $rows,
				'raw'        => $raw,
				'messaging'  => \Mofoline\Api\TokenManager::is_configured(),
				'templates'  => count( get_posts( array( 'post_type' => 'moksa-order-notify', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids' ) ) ) > 0,
				'connectors' => count( (array) get_option( 'mofoline_connectors', array() ) ),
				'woo'        => class_exists( 'WooCommerce' ),
				'on'         => $on,
				'stored'     => $stored,
				'hidden'     => get_option( 'mofoline_features_hidden', null ),
			);
		};

		register_rest_route(
			'g3/v1',
			'/menu/state',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => $state,
			)
		);

		register_rest_route(
			'g3/v1',
			'/menu/upgrade',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( $r ) use ( $state ) {
					if ( $r['pay'] ) {
						global $wpdb;
						if ( $wpdb->get_var( 'SELECT 1 FROM ' . $wpdb->prefix . 'mofoline_payments LIMIT 1' ) ) {
							return new WP_Error( 'g3_payments_not_empty', 'payments table has rows', array( 'status' => 409 ) );
						}
						$keep = array();
						foreach ( array( 'mofoline_pay_enabled', 'mofoline_pay_channel_id', 'mofoline_pay_channel_secret', 'mofoline_pay_currency', 'woocommerce_mofoline_pay_settings' ) as $name ) {
							$keep[ $name ] = get_option( $name, null );
						}
						update_option( 'g3_pay_saved', $keep, false );
						update_option( 'mofoline_pay_enabled', '1', false );
						\Mofoline\Support\Options::set( 'pay_channel_id', '1655000003' );
						\Mofoline\Support\Options::set( 'pay_channel_secret', 'g3-placeholder-secret' );
						\Mofoline\Support\Options::set( 'pay_currency', get_woocommerce_currency() );
						$gw            = (array) get_option( 'woocommerce_mofoline_pay_settings', array() );
						$gw['enabled'] = 'yes';
						update_option( 'woocommerce_mofoline_pay_settings', $gw );
					}
					$before = $state();
					foreach ( \Mofoline\Support\Features::OPTIONS as $opt ) {
						if ( 0 === strpos( $opt, 'feature_' ) ) {
							delete_option( 'mofoline_' . $opt );
						}
					}
					if ( $r['raw_defaults'] ) {
						delete_option( 'mofoline_inbox_enabled' );
						delete_option( 'mofoline_member_card' );
					}
					delete_option( 'mofoline_features_hidden' );
					update_option( 'mofoline_db_version', '1.0.4', false );
					wp_cache_flush();
					\Mofoline\Support\Options::flush_cache();
					$raw = array(
						'inbox_enabled' => get_option( 'mofoline_inbox_enabled', null ),
						'member_card'   => get_option( 'mofoline_member_card', null ),
					);
					\Mofoline\Support\Migrator::maybe_upgrade();
					return array(
						'before'     => $before,
						'raw_before' => $raw,
						'after'      => $state(),
					);
				},
			)
		);

		register_rest_route(
			'g3/v1',
			'/menu/pay-checkout',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function () {
					$all       = WC()->payment_gateways()->payment_gateways();
					$available = WC()->payment_gateways()->get_available_payment_gateways();
					return array(
						'registered' => isset( $all['mofoline_pay'] ),
						'available'  => isset( $available['mofoline_pay'] ),
					);
				},
			)
		);

		register_rest_route(
			'g3/v1',
			'/menu/pay-restore',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function () {
					foreach ( (array) get_option( 'g3_pay_saved', array() ) as $name => $value ) {
						if ( null === $value ) {
							delete_option( $name );
						} else {
							update_option( $name, $value, false );
						}
					}
					delete_option( 'g3_pay_saved' );
					return array( 'ok' => true );
				},
			)
		);
	}
);
