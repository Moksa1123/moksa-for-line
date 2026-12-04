<?php
/**
 * Uninstall: remove plugin data only when the operator has opted in.
 *
 * Deleting conversation history and payment records by default would destroy
 * evidence a shop may legally need, so nothing is removed unless
 * MOFOLINE_REMOVE_DATA is defined as true in wp-config.php.
 *
 * @package Mofoline
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Capabilities added to connector accounts mean nothing once the plugin is
// gone, so they always go, and so does any delivery still waiting.
$mofoline_connectors = get_option( 'mofoline_connectors', array() );

foreach ( is_array( $mofoline_connectors ) ? $mofoline_connectors : array() as $mofoline_connector ) {
	$mofoline_account = get_userdata( (int) ( $mofoline_connector['user_id'] ?? 0 ) );

	if ( $mofoline_account instanceof WP_User ) {
		foreach ( (array) ( $mofoline_connector['granted'] ?? array() ) as $mofoline_cap ) {
			$mofoline_account->remove_cap( (string) $mofoline_cap );
		}
	}
}

wp_unschedule_hook( 'mofoline_webhook_deliver' );

if ( ! defined( 'MOFOLINE_REMOVE_DATA' ) || ! MOFOLINE_REMOVE_DATA ) {
	return;
}

foreach ( is_array( $mofoline_connectors ) ? array_keys( $mofoline_connectors ) : array() as $mofoline_connector_id ) {
	delete_option( 'mofoline_connector_calls_' . $mofoline_connector_id );
	delete_option( 'mofoline_connector_failures_' . $mofoline_connector_id );
}

foreach ( array( 'mofoline_connectors', 'mofoline_connectors_seq', 'mofoline_webhook_queue_full' ) as $mofoline_option ) {
	delete_option( $mofoline_option );
}

require_once __DIR__ . '/src/Support/Statement.php';
require_once __DIR__ . '/src/Support/Db.php';
require_once __DIR__ . '/src/Support/Migrator.php';
require_once __DIR__ . '/src/Support/Options.php';
require_once __DIR__ . '/src/Support/Crypto.php';

use Mofoline\Support\Migrator;

Migrator::drop_all();

// Options, by name: every setting in the schema plus the bookkeeping
// options the plugin writes itself.
$mofoline_options = array_map(
	static function ( $key ) {
		return Mofoline\Support\Options::PREFIX . $key;
	},
	array_keys( Mofoline\Support\Options::schema() )
);

$mofoline_options = array_merge(
	$mofoline_options,
	array( 'mofoline_account_endpoint', 'mofoline_liff_page_id', 'mofoline_member_index', 'mofoline_member_rewrite', 'mofoline_upgrading', 'mofoline_pay_raw_slim', 'woocommerce_mofoline_pay_settings' )
);

// Each credential's version token, which the settings screen keeps beside it
// so two people replacing the same key do not overwrite each other unseen.
foreach ( array_keys( Mofoline\Support\Options::schema() ) as $mofoline_key ) {
	if ( ! empty( Mofoline\Support\Options::schema()[ $mofoline_key ]['secret'] ) ) {
		$mofoline_options[] = Mofoline\Support\Options::PREFIX . $mofoline_key . '_rev';
	}
}

foreach ( array_unique( $mofoline_options ) as $mofoline_option ) {
	delete_option( $mofoline_option );
}

foreach ( array( 'mofoline_liff_page', 'mofoline_pay_suspicious', 'mofoline_profile_warned', 'mofoline_reachable', 'mofoline_schema_ok', 'mofoline_settings_warning' ) as $mofoline_transient ) {
	delete_transient( $mofoline_transient );
}

// User meta, for every user, through the metadata API.
foreach ( array( 'mofoline_user_id', 'mofoline_avatar', '_mofoline_member_code', '_mofoline_email_completed', '_mofoline_linked_at' ) as $mofoline_meta_key ) {
	delete_metadata( 'user', 0, $mofoline_meta_key, '', true );
}

// The membership card index.
register_taxonomy( 'mofoline_member_code', 'user', array( 'public' => false ) );

$mofoline_terms = get_terms(
	array(
		'taxonomy'   => 'mofoline_member_code',
		'hide_empty' => false,
		'fields'     => 'ids',
	)
);

foreach ( is_array( $mofoline_terms ) ? $mofoline_terms : array() as $mofoline_term ) {
	wp_delete_term( (int) $mofoline_term, 'mofoline_member_code' );
}

wp_clear_scheduled_hook( 'mofoline_daily_maintenance' );
wp_clear_scheduled_hook( 'mofoline_process_events' );
wp_clear_scheduled_hook( 'mofoline_reconcile_payments' );
