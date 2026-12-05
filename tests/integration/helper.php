<?php
/**
 * Local test helper for connectors (never shipped).
 *
 * Mounted as a mu-plugin on a throwaway Playground site. Admin-only routes
 * create connector accounts and connectors, run queued webhook deliveries on
 * demand, and run the import command with a stand-in for WP-CLI. Outgoing
 * webhook requests to hooks.example.test never leave the machine: they are
 * recorded and answered with whatever status the test asked for.
 */

// The built-in server does not always fill PHP_AUTH_USER from the header.
if ( empty( $_SERVER['PHP_AUTH_USER'] ) && ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) && 0 === stripos( $_SERVER['HTTP_AUTHORIZATION'], 'basic ' ) ) {
	$g3_pair = explode( ':', (string) base64_decode( substr( $_SERVER['HTTP_AUTHORIZATION'], 6 ) ), 2 );
	if ( 2 === count( $g3_pair ) ) {
		$_SERVER['PHP_AUTH_USER'] = $g3_pair[0];
		$_SERVER['PHP_AUTH_PW']   = $g3_pair[1];
	}
}

// Deliveries run only when the test asks, never from a cron spawn racing it.
if ( ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}

// A lower per-minute limit, so the test can reach it on a slow local server.
add_filter(
	'mofoline_connector_rate_limit',
	function ( $limit ) {
		$override = (int) get_option( 'mofoline_g3_rate_limit', 0 );
		return $override > 0 ? $override : $limit;
	}
);

// The local server is plain http; the test switches the HTTPS rule on to see it refuse.
add_filter(
	'mofoline_api_require_https',
	function () {
		return (bool) get_option( 'mofoline_g3_require_https', false );
	}
);

add_filter( 'wp_is_application_passwords_available', '__return_true' );
add_filter( 'wp_is_application_passwords_available_for_user', '__return_true' );

add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( 'hooks.example.test' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return $pre;
		}
		$log   = (array) get_option( 'g3_hooks', array() );
		$log[] = array(
			'url'         => $url,
			'headers'     => $args['headers'],
			'body'        => $args['body'],
			'timeout'     => $args['timeout'],
			'redirection' => $args['redirection'],
			'user-agent'  => $args['user-agent'],
		);
		update_option( 'g3_hooks', $log, false );
		$status = (int) get_option( 'g3_hook_status', 200 );
		if ( 0 === $status ) {
			return new WP_Error( 'http_request_failed', 'simulated network error' );
		}
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array( 'code' => $status, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

// The test host is not resolvable; let the safe request through to the filter above.
add_filter(
	'http_request_host_is_external',
	function ( $external, $host ) {
		return 'hooks.example.test' === $host ? true : $external;
	},
	10,
	2
);

add_action(
	'rest_api_init',
	function () {
		$admin = function () {
			return current_user_can( 'manage_options' );
		};

		// An account with no role and a fresh application password.
		register_rest_route(
			'g3/v1',
			'/integration/account',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( WP_REST_Request $r ) {
					$login = sanitize_user( (string) $r['login'] );
					$id    = wp_insert_user(
						array(
							'user_login' => $login,
							'user_email' => $login . '@example.test',
							'user_pass'  => wp_generate_password( 24 ),
							'role'       => '',
						)
					);
					if ( is_wp_error( $id ) ) {
						return $id;
					}
					( new WP_User( $id ) )->set_role( '' );
					$made = WP_Application_Passwords::create_new_application_password( $id, array( 'name' => 'g3' ) );
					return array(
						'id'       => $id,
						'login'    => $login,
						'password' => $made[0],
					);
				},
			)
		);

		register_rest_route(
			'g3/v1',
			'/integration/connector',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( WP_REST_Request $r ) {
					$op = (string) $r['op'];
					if ( 'create' === $op ) {
						return \Mofoline\Integration\Connectors::create( (array) $r['input'] );
					}
					if ( 'update' === $op ) {
						return \Mofoline\Integration\Connectors::update( (string) $r['id'], (array) $r['input'] );
					}
					if ( 'delete' === $op ) {
						\Mofoline\Integration\Connectors::delete( (string) $r['id'] );
						return array( 'ok' => true );
					}
					if ( 'rotate' === $op ) {
						return array( 'secret' => \Mofoline\Integration\Connectors::rotate_secret( (string) $r['id'], (bool) $r['immediate'] ) );
					}
					if ( 'issue-key' === $op ) {
						return array( 'key' => \Mofoline\Integration\Connectors::issue_key( (string) $r['id'], (bool) $r['immediate'] ) );
					}
					if ( 'revoke-key' === $op ) {
						return array( 'ok' => \Mofoline\Integration\Connectors::revoke_key( (string) $r['id'], (string) $r['key_id'] ) );
					}
					if ( 'expire-keys' === $op ) {
						// Move every replaced key's end into the past, as if a day went by.
						$all = get_option( 'mofoline_connectors' );
						foreach ( $all[ (string) $r['id'] ]['keys'] as $i => $key ) {
							if ( ! empty( $key['expires'] ) ) {
								$all[ (string) $r['id'] ]['keys'][ $i ]['expires'] = time() - 1;
							}
						}
						update_option( 'mofoline_connectors', $all, false );
						\Mofoline\Integration\Connectors::flush_cache();
						return array( 'ok' => true );
					}
					// The failure tally itself, without HTTP: for a test site too slow
					// to send twenty requests inside one minute.
					if ( 'tally-direct' === $op ) {
						delete_transient( \Mofoline\Integration\Gate::failures_key() );
						$m = new ReflectionMethod( \Mofoline\Integration\Gate::class, 'count_failure' );
						$m->setAccessible( true );
						$out = array();
						for ( $i = 0; $i < 22; $i++ ) {
							$out[] = $m->invoke( null, 'g3-direct-' . $r['run'] );
						}
						delete_transient( \Mofoline\Integration\Gate::failures_key() );
						return array( 'limited' => $out );
					}
					if ( 'clear-auth-failures' === $op ) {
						$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
						$key   = \Mofoline\Integration\Gate::failures_key();
						$tally = get_transient( $key );
						$was   = is_array( $tally ) ? ( $tally[ \Mofoline\Integration\Gate::address_bucket() ] ?? false ) : false;
						if ( ! $r['peek'] ) {
							delete_transient( $key );
						}
						return array(
							'ip'    => $ip,
							'count' => $was,
						);
					}
					if ( 'events' === $op ) {
						global $wpdb;
						$table = $wpdb->prefix . 'mofoline_link_events';
						if ( $r['age'] ) {
							// Make every entry old enough to be handed out without waiting.
							$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET occurred_at = DATE_SUB(occurred_at, INTERVAL %d SECOND)", (int) $r['age'] ) );
						}
						if ( $r['future'] ) {
							// Make every entry look just written, however slow this server is.
							$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET occurred_at = %s", gmdate( 'Y-m-d H:i:s', time() + (int) $r['future'] ) ) );
						}
						if ( $r['prune'] ) {
							delete_transient( 'mofoline_link_events_pruning' );
						}
						return array(
							'rows'   => $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id" ),
							'pruned' => (int) get_option( 'mofoline_link_events_pruned', 0 ),
							'ready'  => (bool) get_option( 'mofoline_link_events_ready' ),
						);
					}
					// Put an old-style log (every call one by one) back, then split it as the upgrade does.
					if ( 'old-log' === $op ) {
						$id  = (string) $r['id'];
						$now = time();
						$old = array(
							array( $now - 300, 'GET', '/health', 200, '', 5, 'abcd' ),
							array( $now - 200, 'GET', '/links', 200, '', 9, 'abcd' ),
							array( $now - 150, 'GET', '/links', 403, 'mofoline_scope_denied', 3, 'abcd' ),
							array( $now - 100, 'GET', '/health', 200, '', 4, 'abcd' ),
							array( $now - 50, 'GET', '/links', 200, '', 8, 'abcd' ),
						);
						update_option( 'mofoline_connector_calls_' . $id, $old, false );
						delete_option( 'mofoline_connector_ok_' . $id );
						\Mofoline\Integration\CallLog::split_old();
						$first = array(
							'calls' => \Mofoline\Integration\CallLog::calls( $id ),
							'ok'    => \Mofoline\Integration\CallLog::successes( $id ),
						);
						\Mofoline\Integration\CallLog::split_old();
						return array(
							'now'    => $now,
							'first'  => $first,
							'second' => array(
								'calls' => \Mofoline\Integration\CallLog::calls( $id ),
								'ok'    => \Mofoline\Integration\CallLog::successes( $id ),
							),
						);
					}
					if ( 'ping' === $op ) {
						return array( 'event_id' => \Mofoline\Integration\Webhooks::ping( (string) $r['id'] ) );
					}
					if ( 'state' === $op ) {
						$id = (string) $r['id'];
						\Mofoline\Integration\Connectors::flush_cache();
						$c = \Mofoline\Integration\Connectors::get( $id );
						return array(
							'connector' => $c,
							'used'      => get_option( 'mofoline_api_key_used_' . $id, array() ),
							'salt_set'  => '' !== (string) get_option( 'mofoline_api_key_salt', '' ),
							'calls'     => \Mofoline\Integration\CallLog::calls( $id ),
							'ok'        => \Mofoline\Integration\CallLog::successes( $id ),
							'failures'  => \Mofoline\Integration\CallLog::failures( $id ),
							'pending'   => \Mofoline\Integration\Webhooks::pending( $id ),
							'stored'    => array(
								'calls'    => null !== get_option( 'mofoline_connector_calls_' . $id, null ),
								'ok'       => null !== get_option( 'mofoline_connector_ok_' . $id, null ),
								'failures' => null !== get_option( 'mofoline_connector_failures_' . $id, null ),
							),
							'autoload'  => array(
								'connectors' => wp_load_alloptions()['mofoline_connectors'] ?? null,
								'calls'      => wp_load_alloptions()[ 'mofoline_connector_calls_' . $id ] ?? null,
								'ok'         => wp_load_alloptions()[ 'mofoline_connector_ok_' . $id ] ?? null,
							),
						);
					}
					return new WP_Error( 'g3_op', 'unknown op' );
				},
			)
		);

		// Every route this plugin registers, read from the REST server itself.
		register_rest_route(
			'g3/v1',
			'/integration/routes',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => function () {
					$out = array();
					foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
						if ( 0 !== strpos( $route, '/mofoline/' ) && 0 !== strpos( $route, '/moksa-line/' ) ) {
							continue;
						}
						foreach ( $handlers as $handler ) {
							$guard = 'none';
							$cb    = $handler['permission_callback'] ?? null;
							if ( $cb instanceof Closure ) {
								$scope = ( new ReflectionFunction( $cb ) )->getClosureScopeClass();
								$guard = $scope ? $scope->getName() : 'closure';
							} elseif ( is_array( $cb ) ) {
								$guard = ( is_object( $cb[0] ) ? get_class( $cb[0] ) : (string) $cb[0] ) . '::' . $cb[1];
							} elseif ( is_string( $cb ) ) {
								$guard = $cb;
							}
							$args = array();
							foreach ( (array) ( $handler['args'] ?? array() ) as $name => $arg ) {
								$args[ $name ] = array_intersect_key( (array) $arg, array_flip( array( 'type', 'default', 'minimum', 'maximum', 'required', 'enum' ) ) );
							}
							$out[] = array(
								'route'   => $route,
								'methods' => array_keys( array_filter( (array) $handler['methods'] ) ),
								'guard'   => $guard,
								'args'    => $args,
							);
						}
					}
					return $out;
				},
			)
		);

		// Webhook capture: read and reset, and choose the next answer.
		register_rest_route(
			'g3/v1',
			'/integration/hooks',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( WP_REST_Request $r ) {
					$log = (array) get_option( 'g3_hooks', array() );
					if ( $r['reset'] ) {
						delete_option( 'g3_hooks' );
					}
					if ( null !== $r['status'] ) {
						update_option( 'g3_hook_status', (int) $r['status'], false );
					}
					return $log;
				},
			)
		);

		// Queued deliveries, and running them now regardless of their time.
		register_rest_route(
			'g3/v1',
			'/integration/cron',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( WP_REST_Request $r ) {
					$jobs = array();
					foreach ( (array) _get_cron_array() as $time => $hooks ) {
						foreach ( (array) ( $hooks['mofoline_webhook_deliver'] ?? array() ) as $job ) {
							$jobs[] = array(
								'time' => (int) $time,
								'args' => $job['args'],
							);
						}
					}
					if ( ! $r['run'] ) {
						return $jobs;
					}
					$ran = 0;
					foreach ( $jobs as $job ) {
						wp_unschedule_event( $job['time'], 'mofoline_webhook_deliver', $job['args'] );
						do_action_ref_array( 'mofoline_webhook_deliver', $job['args'] );
						++$ran;
					}
					return array(
						'ran'  => $ran,
						'jobs' => $jobs,
					);
				},
			)
		);

		// Link or unlink through the plugin's own code paths.
		register_rest_route(
			'g3/v1',
			'/integration/bind',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( WP_REST_Request $r ) {
					$user = (int) $r['wp_user_id'];
					if ( 'link' === $r['op'] ) {
						\Mofoline\Data\Users::link( (string) $r['line_user_id'], $user );
					} elseif ( 'unlink' === $r['op'] ) {
						\Mofoline\Data\Users::unlink( $user, (string) $r['reason'] );
					} elseif ( 'delete-user' === $r['op'] ) {
						require_once ABSPATH . 'wp-admin/includes/user.php';
						wp_delete_user( $user );
					} elseif ( 'erase' === $r['op'] ) {
						$email = get_userdata( $user )->user_email;
						foreach ( apply_filters( 'wp_privacy_personal_data_erasers', array() ) as $key => $eraser ) {
							if ( 0 === strpos( $key, 'moksa-for-line' ) || 0 === strpos( $key, 'mofoline' ) ) {
								call_user_func( $eraser['callback'], $email, 1 );
							}
						}
					} elseif ( 'remove-cap' === $r['op'] ) {
						( new WP_User( $user ) )->remove_cap( (string) $r['cap'] );
					} elseif ( 'flood' === $r['op'] ) {
						for ( $i = 0; $i < (int) $r['count']; $i++ ) {
							wp_schedule_single_event( time() + DAY_IN_SECONDS + $i, 'mofoline_webhook_deliver', array( (string) $r['connector'], '{"event_id":"flood-' . $i . '","type":"ping"}', 1 ) );
						}
					} elseif ( 'set-role' === $r['op'] ) {
						( new WP_User( $user ) )->set_role( (string) $r['role'] );
					} elseif ( 'corrupt-secret' === $r['op'] ) {
						$all = get_option( 'mofoline_connectors' );
						$all[ (string) $r['connector'] ]['secret']          = 'mlx1:not-decryptable';
						$all[ (string) $r['connector'] ]['previous_secret'] = '';
						update_option( 'mofoline_connectors', $all, false );
					} elseif ( 'clear-cron' === $r['op'] ) {
						wp_unschedule_hook( 'mofoline_webhook_deliver' );
					} elseif ( 'meta' === $r['op'] ) {
						update_user_meta( $user, (string) $r['key'], (string) $r['value'] );
					}
					return array( 'ok' => true );
				},
			)
		);

		// The import command with a stand-in for WP-CLI.
		register_rest_route(
			'g3/v1',
			'/integration/import',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( WP_REST_Request $r ) {
					if ( ! class_exists( 'WP_CLI' ) ) {
						// Kept out of the mu-plugins top level, where it would load on
						// every request and look like the real WP-CLI to other plugins.
						require __DIR__ . '/g3-stubs/integration-wpcli-stub.php';
					}
					WP_CLI::$out = array();
					$assoc       = array();
					if ( $r['csv'] ) {
						require_once ABSPATH . 'wp-admin/includes/file.php';
						$path = wp_tempnam( 'g3links' );
						file_put_contents( $path, (string) $r['csv'] );
						$assoc['file'] = $path;
					}
					if ( $r['meta_key'] ) {
						$assoc['meta-key'] = (string) $r['meta_key'];
					}
					if ( $r['yes'] ) {
						$assoc['yes'] = true;
					}
					$exit = 0;
					try {
						( new \Mofoline\Integration\ImportLinksCommand() )( array(), $assoc );
					} catch ( G3CliExit $e ) {
						$exit = 1;
					}
					if ( isset( $path ) ) {
						wp_delete_file( $path );
					}
					return array(
						'exit' => $exit,
						'out'  => WP_CLI::$out,
					);
				},
			)
		);
	}
);
