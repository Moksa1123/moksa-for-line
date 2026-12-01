<?php
/**
 * Local G3 test helper (never shipped). Admin-only REST routes to read raw
 * mofoline_* options with autoload, seed raw values, and create test users.
 */
add_action( 'rest_api_init', function () {
	$admin = function () {
		return current_user_can( 'manage_options' );
	};
	register_rest_route( 'g3/v1', '/options', array(
		'methods'             => 'GET',
		'permission_callback' => $admin,
		'callback'            => function () {
			global $wpdb;
			wp_cache_flush();
			$rows = $wpdb->get_results( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'mofoline\\_%' ORDER BY option_name", ARRAY_A );
			return $rows;
		},
	) );
	register_rest_route( 'g3/v1', '/set', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( $r ) {
			$name = (string) $r['name'];
			if ( 0 !== strpos( $name, 'mofoline_' ) ) {
				return new WP_Error( 'no', 'no', array( 'status' => 400 ) );
			}
			if ( $r['delete'] ) {
				delete_option( $name );
			} else {
				update_option( $name, $r['value'], false );
			}
			wp_cache_flush();
			return array( 'ok' => true );
		},
	) );
	register_rest_route( 'g3/v1', '/user', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( $r ) {
			// A fresh random password on every run, handed back to the caller.
			$login = (string) $r['login'];
			$pass  = wp_generate_password( 24, false );
			$u     = get_user_by( 'login', $login );
			if ( $u ) {
				wp_set_password( $pass, $u->ID );
				$u->set_role( (string) $r['role'] );
				return array( 'id' => $u->ID, 'password' => $pass );
			}
			$id = wp_insert_user( array( 'user_login' => $login, 'user_pass' => $pass, 'user_email' => $login . '@example.test', 'role' => (string) $r['role'] ) );
			return is_wp_error( $id ) ? $id : array( 'id' => $id, 'password' => $pass );
		},
	) );
	register_rest_route( 'g3/v1', '/decrypt', array(
		'methods'             => 'GET',
		'permission_callback' => $admin,
		'callback'            => function ( $r ) {
			\Mofoline\Support\Options::flush_cache();
			return array( 'value' => \Mofoline\Support\Options::get( (string) $r['key'] ) );
		},
	) );
} );
