<?php
/**
 * The card a site sees once after the upgrade that brought feature switches.
 *
 * The upgrade switched off features it found no sign of use for, so their
 * menu entries went away (their data did not). The card lists them, links to
 * the switches and puts them all back in one step.
 *
 * @package Mofoline
 */

namespace Mofoline\Admin;

use Mofoline\Support\Features;
use Mofoline\Support\Migrator;
use Mofoline\Support\Options;

defined( 'ABSPATH' ) || exit;

final class Upgraded {

	const ACTION = 'mofoline_features_upgraded';

	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * The features the upgrade switched off, while the card is still due.
	 *
	 * @return string[]
	 */
	private static function pending(): array {
		$state = get_option( Migrator::FEATURES_HIDDEN_OPTION, array() );

		if ( ! is_array( $state ) || 'new' !== ( $state['state'] ?? '' ) ) {
			return array();
		}

		return array_values( array_intersect( (array) ( $state['features'] ?? array() ), Features::available() ) );
	}

	/**
	 * Shown on the LINE screens, the dashboard and the plugin list.
	 */
	public static function notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = get_current_screen();
		$ours   = '' !== Menu::current();

		if ( ! $ours && ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) ) {
			return;
		}

		$hidden = self::pending();

		if ( ! $hidden ) {
			return;
		}

		$labels = Features::labels();
		$names  = array();

		foreach ( $hidden as $feature ) {
			$names[] = $labels[ $feature ][0] ?? $feature;
		}

		$url = static function ( string $choice ): string {
			return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&choice=' . $choice ), self::ACTION );
		};

		printf(
			'<div class="notice notice-info mofoline-upgraded"><p><strong>%1$s</strong></p><p>%2$s</p><p>%3$s</p><p><a class="button button-primary" href="%4$s">%5$s</a> <a class="button" href="%6$s">%7$s</a> <a href="%8$s">%9$s</a></p></div>',
			esc_html__( 'The LINE menu is shorter now', 'moksa-for-line' ),
			esc_html__( 'Features this site showed no sign of using were switched off, so their menu entries are gone. Nothing was deleted, and what customers see has not changed:', 'moksa-for-line' ),
			esc_html( implode( wp_get_list_item_separator(), $names ) ),
			esc_url( $url( 'restore' ) ),
			esc_html__( 'Put everything back', 'moksa-for-line' ),
			esc_url( $url( 'keep' ) ),
			esc_html__( 'Keep it this way', 'moksa-for-line' ),
			esc_url( admin_url( 'admin.php?page=' . AdminModule::SLUG . '-settings&tab=features' ) ),
			esc_html__( 'Choose in Settings › Features', 'moksa-for-line' )
		);
	}

	/**
	 * Put the features back, or keep them off; either way the card goes.
	 */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'moksa-for-line' ), 403 );
		}

		check_admin_referer( self::ACTION );

		$hidden = self::pending();

		if ( 'restore' === Ajax::query_key( 'choice' ) ) {
			foreach ( $hidden as $feature ) {
				Options::set( Features::OPTIONS[ $feature ], true );
			}
			Options::flush_cache();
			Migrator::maybe_upgrade();
		}

		$state          = (array) get_option( Migrator::FEATURES_HIDDEN_OPTION, array() );
		$state['state'] = 'restore' === Ajax::query_key( 'choice' ) ? 'restored' : 'kept';
		update_option( Migrator::FEATURES_HIDDEN_OPTION, $state, false );

		wp_safe_redirect( admin_url( 'admin.php?page=' . AdminModule::SLUG . '-settings&tab=features' ) );
		exit;
	}
}
