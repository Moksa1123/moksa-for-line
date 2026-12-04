<?php
/**
 * Connectors: REST lookups of LINE bindings, binding events sent to a
 * webhook, and the import command.
 *
 * Nothing is reachable and nothing is sent until the site owner adds a
 * connector: without one the routes are not even registered.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

defined( 'ABSPATH' ) || exit;

class IntegrationModule {

	public function register(): void {
		add_action( 'mofoline_user_linked', array( Webhooks::class, 'on_linked' ), 10, 2 );
		add_action( 'mofoline_user_unlinked', array( Webhooks::class, 'on_unlinked' ), 10, 3 );
		add_action( Webhooks::CRON_HOOK, array( Webhooks::class, 'deliver' ), 10, 3 );
		add_action( 'deleted_user', array( Connectors::class, 'on_user_deleted' ) );
		add_action(
			'remove_user_from_blog',
			static function ( $user_id, $blog_id ) {
				// The connectors belong to this site; another site's removal is not ours.
				if ( (int) $blog_id === get_current_blog_id() ) {
					Connectors::on_user_deleted( $user_id );
				}
			},
			10,
			2
		);

		if ( Connectors::exists_any() ) {
			add_action( 'rest_api_init', array( new LinksController(), 'register_routes' ) );
			add_filter( 'rest_post_dispatch', array( Gate::class, 'after_dispatch' ), 10, 3 );
		}

		if ( is_admin() ) {
			( new ConnectorsAdmin() )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'mofoline import-links', ImportLinksCommand::class );
		}
	}
}
