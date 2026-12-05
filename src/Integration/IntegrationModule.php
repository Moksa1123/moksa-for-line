<?php
/**
 * Connectors: REST lookups of LINE bindings, binding events sent to a
 * webhook, and the import command.
 *
 * Nothing is reachable and nothing is sent until the site owner switches the
 * feature on and adds a connector: until then the routes are not even
 * registered. While the feature is off, binding events of existing
 * connectors are still written to the local event log (and nowhere else),
 * so a connector that reads the log after the feature is back on misses
 * nothing. Webhook deliveries are not held back: one due while the feature
 * is off is recorded as a "disabled" failure and not retried, and the event
 * log is where the receiver catches up.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

use Mofoline\Support\Features;

defined( 'ABSPATH' ) || exit;

class IntegrationModule {

	public function register(): void {
		add_action( 'mofoline_user_linked', array( Webhooks::class, 'on_linked' ), 10, 2 );
		add_action( 'mofoline_user_unlinked', array( Webhooks::class, 'on_unlinked' ), 10, 3 );
		add_action( Webhooks::CRON_HOOK, array( Webhooks::class, 'deliver' ), 10, 3 );

		if ( ! Features::on( 'connectors' ) ) {
			return;
		}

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
