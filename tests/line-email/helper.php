<?php
/**
 * Local test helper for accounts created through LINE (never shipped).
 *
 * Mounted as a mu-plugin on a throwaway Playground site next to
 * tests/settings-kit/g3-helper.php. Admin-only routes create an account the
 * way the LINE callback does, and report what the account looks like
 * afterwards. Mail is recorded instead of sent, and every
 * mofoline_email_completed call is counted.
 */

add_filter(
	'pre_wp_mail',
	function ( $short, $atts ) {
		$log   = (array) get_option( 'g3_mail_log', array() );
		$log[] = array(
			'to'      => implode( ',', (array) $atts['to'] ),
			'subject' => (string) $atts['subject'],
		);
		update_option( 'g3_mail_log', $log, false );
		return true;
	},
	10,
	2
);

add_action(
	'mofoline_email_completed',
	function ( $user_id, $email ) {
		$log   = (array) get_option( 'g3_email_completed', array() );
		$log[] = array( (int) $user_id, (string) $email );
		update_option( 'g3_email_completed', $log, false );
	},
	10,
	2
);

// WooCommerce keeps customers out of wp-admin. With ?g3_admin=1 the test can
// open the profile screen as one, the way a site without WooCommerce would.
add_filter(
	'woocommerce_prevent_admin_access',
	function ( $prevent ) {
		return null !== filter_input( INPUT_GET, 'g3_admin' ) ? false : $prevent;
	}
);

add_action(
	'rest_api_init',
	function () {
		$admin = function () {
			return current_user_can( 'manage_options' );
		};

		// Change an account's address the way any profile save does.
		register_rest_route(
			'g3/v1',
			'/line-user/(?P<id>\d+)/email',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( $r ) {
					$done = wp_update_user(
						array(
							'ID'         => (int) $r['id'],
							'user_email' => (string) $r['email'],
						)
					);
					return is_wp_error( $done ) ? $done : array( 'ok' => true );
				},
			)
		);

		// How the plugin reads an address, and what the classic checkout
		// would fill in for it.
		register_rest_route(
			'g3/v1',
			'/probe',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => function ( $r ) {
					$email = (string) $r['email'];
					return array(
						'placeholder' => \Mofoline\Login\PlaceholderEmail::is_placeholder( $email ),
						'checkout'    => apply_filters( 'default_checkout_billing_email', $email ),
					);
				},
			)
		);

		// What the LINE callback would do for a sign-in with this LINE id and
		// email: the account it lands in, or the error it shows.
		register_rest_route(
			'g3/v1',
			'/line-login',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( $r ) {
					$line_id = '' !== (string) $r['line_id'] ? (string) $r['line_id'] : 'U' . bin2hex( random_bytes( 16 ) );
					$profile = array(
						'displayName'   => 'G3 login',
						'pictureUrl'    => '',
						'statusMessage' => '',
						'email'         => (string) $r['email'],
					);
					$module  = new \Mofoline\Login\LoginModule();
					$resolve = new \ReflectionMethod( $module, 'resolve_user' );
					$result  = $resolve->invoke( $module, $line_id, $profile );
					if ( is_wp_error( $result ) ) {
						return array(
							'error'   => $result->get_error_code(),
							'message' => $result->get_error_message(),
							'line_id' => $line_id,
						);
					}
					return array(
						'id'       => (int) $result,
						'line_id'  => $line_id,
						'linked'   => (int) ( \Mofoline\Data\Users::by_line_id( $line_id )->wp_user_id ?? 0 ),
						'sessions' => count( \WP_Session_Tokens::get_instance( (int) $result )->get_all() ),
					);
				},
			)
		);

		// Signs a user in somewhere else: adds a session token for them.
		register_rest_route(
			'g3/v1',
			'/session',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( $r ) {
					$id = (int) $r['id'];
					\WP_Session_Tokens::get_instance( $id )->create( time() + HOUR_IN_SECONDS );
					return array( 'sessions' => count( \WP_Session_Tokens::get_instance( $id )->get_all() ) );
				},
			)
		);

		// An account exactly as the LINE callback makes it, plus a random
		// password handed back so the test can sign in as that customer.
		register_rest_route(
			'g3/v1',
			'/line-user',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( $r ) {
					$line_id = 'U' . bin2hex( random_bytes( 16 ) );
					$profile = array(
						'displayName'   => 'G3 ' . substr( $line_id, 1, 6 ),
						'pictureUrl'    => '',
						'statusMessage' => '',
						'email'         => (string) $r['email'],
					);
					$module  = new \Mofoline\Login\LoginModule();
					$create  = new \ReflectionMethod( $module, 'create_user' );
					$id      = $create->invoke( $module, $line_id, $profile );
					if ( is_wp_error( $id ) ) {
						return $id;
					}
					$pass = wp_generate_password( 24, false );
					wp_set_password( $pass, $id );
					$user = get_userdata( $id );
					return array(
						'id'       => $id,
						'login'    => $user->user_login,
						'password' => $pass,
						'line_id'  => $line_id,
					);
				},
			)
		);

		register_rest_route(
			'g3/v1',
			'/line-user/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => function ( $r ) {
					clean_user_cache( (int) $r['id'] );
					$user     = get_userdata( (int) $r['id'] );
					$record   = \Mofoline\Data\Users::by_wp_id( (int) $r['id'] );
					$customer = class_exists( 'WC_Customer' ) ? new \WC_Customer( (int) $r['id'] ) : null;
					return array(
						'email'         => $user ? $user->user_email : null,
						'roles'         => $user ? array_values( $user->roles ) : array(),
						'meta'          => (string) get_user_meta( (int) $r['id'], 'mofoline_user_id', true ),
						'linked'        => $record ? (int) $record->wp_user_id : 0,
						'billing_view'  => $customer ? $customer->get_billing_email() : null,
						'billing_raw'   => $customer ? $customer->get_billing_email( 'edit' ) : null,
						'needs_email'   => \Mofoline\Login\PlaceholderEmail::user_needs_email( (int) $r['id'] ),
					);
				},
			)
		);

		// The unlink nonce for whoever is signed in. The account page leaves
		// it out when the account may not unlink, so a test asks for it here
		// to prove the server refuses on its own.
		register_rest_route(
			'g3/v1',
			'/link-nonce',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'is_user_logged_in',
				'callback'            => function () {
					return array( 'nonce' => wp_create_nonce( 'mofoline_link' ) );
				},
			)
		);

		register_rest_route(
			'g3/v1',
			'/log',
			array(
				'methods'             => array( 'GET', 'DELETE' ),
				'permission_callback' => $admin,
				'callback'            => function ( $r ) {
					if ( 'DELETE' === $r->get_method() ) {
						delete_option( 'g3_mail_log' );
						delete_option( 'g3_email_completed' );
						return array( 'ok' => true );
					}
					return array(
						'mail'      => get_option( 'g3_mail_log', array() ),
						'completed' => get_option( 'g3_email_completed', array() ),
					);
				},
			)
		);
	}
);
