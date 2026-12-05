<?php
/**
 * The admin menu, grouped.
 *
 * Every screen keeps its own page slug, registered as before, so addresses,
 * permission checks, form nonces and per-screen assets do not change, and
 * bookmarks and links to any screen keep working. Only what the sidebar
 * shows changes: at most five entries (overview, inbox, messages, orders,
 * settings), each opening a group of screens joined by a row of tabs.
 * Screens of a feature that is switched off leave the sidebar and the tabs;
 * opened directly, they say the feature is off and link to the switch.
 *
 * The sidebar is shortened on admin_head, after WordPress has checked access
 * to the current screen against the full menu, so each screen's capability
 * is still checked by WordPress itself.
 *
 * @package Mofoline
 */

namespace Mofoline\Admin;

use Mofoline\Support\Features;

defined( 'ABSPATH' ) || exit;

final class Menu {

	/**
	 * Groups in sidebar order => screens in tab order, by slug suffix ('' is
	 * the overview). The notification template list is a post type screen.
	 */
	const GROUPS = array(
		'home'     => array( '', '-users' ),
		'inbox'    => array( '-inbox' ),
		'messages' => array( '-broadcast', '-replies', '-flows', '-richmenus', '-flex', '-templates', '-imagemaps' ),
		'orders'   => array( '-notifications', 'templates', '-payments' ),
		'settings' => array( '-settings', '-connectors', '-logs' ),
	);

	/**
	 * After menu editors swap in their own copy of the menu. Admin Menu Editor
	 * does that on `submenu_file` at 1001, just before the sidebar is printed,
	 * from a copy taken at the end of `admin_menu`; changes made to the menu
	 * after that copy (in `admin_head`, say) are not in what it prints.
	 */
	const LATE = 2000;

	public static function register(): void {
		add_action( 'admin_head', array( self::class, 'shorten' ) );
		add_filter( 'submenu_file', array( self::class, 'highlight' ), 10, 2 );
		add_filter( 'submenu_file', array( self::class, 'late' ), self::LATE, 2 );
	}

	/**
	 * Whether a menu editor replaced the sidebar for this page. Its names and
	 * order are the site owner's, so they are left alone.
	 */
	public static function edited(): bool {
		return (bool) apply_filters( 'mofoline_menu_edited', did_action( 'admin_menu_editor-menu_replaced' ) > 0 );
	}

	/**
	 * The menu as it is about to be printed. Under a menu editor: take out the
	 * screens of switched-off features wherever the editor put them, and
	 * highlight the screen itself. Otherwise shorten() already did the work.
	 *
	 * @param string|null $submenu_file Highlighted submenu slug.
	 * @param string      $parent_file  Open top-level menu.
	 * @return string|null
	 */
	public static function late( $submenu_file, $parent_file ) {
		if ( ! self::edited() ) {
			return $submenu_file;
		}

		global $menu, $submenu;

		foreach ( (array) $submenu as $parent => $items ) {
			foreach ( (array) $items as $i => $item ) {
				if ( self::switched_off( (string) ( $item[2] ?? '' ) ) ) {
					unset( $submenu[ $parent ][ $i ] );
				}
			}
		}

		foreach ( (array) $menu as $i => $item ) {
			if ( self::switched_off( (string) ( $item[2] ?? '' ) ) ) {
				unset( $menu[ $i ] );
			}
		}

		$current = self::current();

		return '' !== $current && AdminModule::SLUG === $parent_file ? $current : $submenu_file;
	}

	/**
	 * Whether a menu entry opens a screen of a switched-off feature. Menu
	 * editors keep the page slug, or write it as a full admin URL.
	 *
	 * @param string $target The entry's slug or URL.
	 */
	private static function switched_off( string $target ): bool {
		$slug = $target;

		if ( false !== strpos( $target, '?' ) ) {
			$query = array();
			wp_parse_str( (string) wp_parse_url( $target, PHP_URL_QUERY ), $query );

			if ( isset( $query['post_type'] ) && \Mofoline\Woo\NotifyTemplates::POST_TYPE === $query['post_type'] ) {
				$slug = self::slug( 'templates' );
			} else {
				$slug = isset( $query['page'] ) ? (string) $query['page'] : '';
			}
		}

		return '' !== $slug && '' !== self::group_of( $slug ) && ! self::enabled( $slug );
	}

	/**
	 * Full slug of a screen in GROUPS.
	 *
	 * @param string $suffix Slug suffix.
	 */
	public static function slug( string $suffix ): string {
		if ( 'templates' === $suffix ) {
			return 'edit.php?post_type=' . \Mofoline\Woo\NotifyTemplates::POST_TYPE;
		}

		return AdminModule::SLUG . $suffix;
	}

	/**
	 * Whether a screen belongs to a feature that is on (core screens always are).
	 *
	 * @param string $slug Full slug.
	 */
	public static function enabled( string $slug ): bool {
		switch ( substr( $slug, strlen( AdminModule::SLUG ) ) ) {
			case '-inbox':
				return Features::on( 'inbox' );
			case '-replies':
			case '-flows':
				return Features::on( 'autoreply' );
			case '-broadcast':
				return Features::on( 'broadcast' );
			case '-richmenus':
				return Features::on( 'richmenu' );
			case '-flex':
			case '-templates':
			case '-imagemaps':
				return Features::content();
			case '-notifications':
				return Features::on( 'ordernotify' );
			case '-payments':
				// Payment records stay readable while LINE Pay is off.
				return Features::on( 'pay' ) || ( class_exists( 'WooCommerce' ) && Features::has_payments() );
			case '-connectors':
				return Features::on( 'connectors' );
		}

		if ( self::slug( 'templates' ) === $slug ) {
			return Features::on( 'ordernotify' );
		}

		return true;
	}

	/**
	 * The group a screen is in, or ''.
	 *
	 * @param string $slug Full slug.
	 */
	public static function group_of( string $slug ): string {
		foreach ( self::GROUPS as $group => $suffixes ) {
			foreach ( $suffixes as $suffix ) {
				if ( self::slug( $suffix ) === $slug ) {
					return $group;
				}
			}
		}

		return '';
	}

	/**
	 * Screens of a group whose feature is on, in tab order.
	 *
	 * @param string $group Group key.
	 * @return string[] Full slugs.
	 */
	public static function shown( string $group ): array {
		$out = array();

		foreach ( self::GROUPS[ $group ] ?? array() as $suffix ) {
			$slug = self::slug( $suffix );

			if ( self::enabled( $slug ) ) {
				$out[] = $slug;
			}
		}

		return $out;
	}

	/**
	 * Sidebar and tab names.
	 *
	 * @return array<string,string> Group key or full slug => name.
	 */
	private static function names(): array {
		return array(
			'home'                         => __( 'Dashboard', 'moksa-for-line' ),
			'messages'                     => __( 'Messages', 'moksa-for-line' ),
			'orders'                       => __( 'Orders', 'moksa-for-line' ),
			'settings'                     => __( 'Settings', 'moksa-for-line' ),
			self::slug( '' )               => __( 'Dashboard', 'moksa-for-line' ),
			self::slug( '-users' )         => __( 'LINE users', 'moksa-for-line' ),
			self::slug( '-broadcast' )     => __( 'Broadcast', 'moksa-for-line' ),
			self::slug( '-replies' )       => __( 'Auto replies', 'moksa-for-line' ),
			self::slug( '-flows' )         => __( 'Conversation flows', 'moksa-for-line' ),
			self::slug( '-richmenus' )     => __( 'Rich menus', 'moksa-for-line' ),
			self::slug( '-flex' )          => __( 'Flex messages', 'moksa-for-line' ),
			self::slug( '-templates' )     => __( 'Template messages', 'moksa-for-line' ),
			self::slug( '-imagemaps' )     => __( 'Imagemaps', 'moksa-for-line' ),
			self::slug( '-notifications' ) => __( 'Order notifications', 'moksa-for-line' ),
			self::slug( 'templates' )      => __( 'Notification templates', 'moksa-for-line' ),
			self::slug( '-payments' )      => __( 'Payments', 'moksa-for-line' ),
			self::slug( '-settings' )      => __( 'Settings', 'moksa-for-line' ),
			self::slug( '-connectors' )    => __( 'Connectors', 'moksa-for-line' ),
			self::slug( '-logs' )          => __( 'Logs', 'moksa-for-line' ),
		);
	}

	/**
	 * Replace the LINE submenu with one entry per group. Each entry opens the
	 * group's first screen that is on; a group with none is left out.
	 */
	public static function shorten(): void {
		global $submenu;

		if ( empty( $submenu[ AdminModule::SLUG ] ) || ! is_array( $submenu[ AdminModule::SLUG ] ) ) {
			return;
		}

		$present = array();

		foreach ( $submenu[ AdminModule::SLUG ] as $item ) {
			$present[ (string) $item[2] ] = true;
		}

		// The entry each group keeps: its first screen that is on. Entries
		// the current user may not open were already taken out by WordPress.
		$keep = array();

		foreach ( array_keys( self::GROUPS ) as $group ) {
			foreach ( self::shown( $group ) as $slug ) {
				if ( isset( $present[ $slug ] ) ) {
					$keep[ $slug ] = $group;
					break;
				}
			}
		}

		// Entries other plugins added to this menu stay.
		foreach ( array_keys( $present ) as $slug ) {
			if ( '' !== self::group_of( $slug ) && ! isset( $keep[ $slug ] ) ) {
				remove_submenu_page( AdminModule::SLUG, $slug );
			}
		}

		// Screens are registered in group order, so what is left is in
		// sidebar order. The inbox keeps its own name and unread count.
		$names = self::names();

		foreach ( $submenu[ AdminModule::SLUG ] as &$item ) {
			$group = $keep[ (string) $item[2] ] ?? '';

			if ( isset( $names[ $group ] ) ) {
				$item[0] = $names[ $group ];
			}
		}
		unset( $item );
	}

	/**
	 * Highlight the group's sidebar entry on any of its screens.
	 *
	 * @param string|null $submenu_file Highlighted submenu slug.
	 * @param string      $parent_file  Open top-level menu.
	 * @return string|null
	 */
	public static function highlight( $submenu_file, $parent_file ) {
		if ( AdminModule::SLUG !== $parent_file ) {
			return $submenu_file;
		}

		$current = self::current();
		$group   = self::group_of( $current );

		if ( '' === $group ) {
			return $submenu_file;
		}

		global $submenu;

		foreach ( (array) ( $submenu[ AdminModule::SLUG ] ?? array() ) as $item ) {
			if ( self::group_of( (string) $item[2] ) === $group ) {
				return $item[2];
			}
		}

		return $submenu_file;
	}

	/**
	 * Slug of the current LINE screen, or ''.
	 */
	public static function current(): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( $screen && \Mofoline\Woo\NotifyTemplates::POST_TYPE === $screen->post_type ) {
			return self::slug( 'templates' );
		}

		$page = Ajax::query_key( 'page' );

		return '' !== self::group_of( $page ) ? $page : '';
	}

	/**
	 * The tab row of a screen's group. Nothing for a group of one screen.
	 *
	 * @param string $slug Full slug of the screen being drawn.
	 */
	public static function tabs( string $slug ): void {
		$group = self::group_of( $slug );
		$shown = self::shown( $group );

		if ( ! in_array( $slug, $shown, true ) ) {
			$shown[] = $slug;
		}

		if ( count( $shown ) < 2 ) {
			return;
		}

		$names = self::names();
		echo '<nav class="nav-tab-wrapper mofoline-group-tabs" aria-label="' . esc_attr( $names[ $group ] ?? '' ) . '">';

		foreach ( self::GROUPS[ $group ] as $suffix ) {
			$tab = self::slug( $suffix );

			if ( ! in_array( $tab, $shown, true ) ) {
				continue;
			}

			$url = 'templates' === $suffix ? admin_url( $tab ) : admin_url( 'admin.php?page=' . $tab );

			printf(
				'<a class="nav-tab%1$s" href="%2$s"%3$s>%4$s</a>',
				$tab === $slug ? ' nav-tab-active' : '',
				esc_url( $url ),
				$tab === $slug ? ' aria-current="page"' : '',
				esc_html( $names[ $tab ] ?? '' )
			);
		}

		echo '</nav>';
	}

	/**
	 * What a screen of a switched-off feature shows instead of itself.
	 */
	public static function off_notice(): void {
		printf(
			'<div class="wrap mofoline-wrap"><h1>%1$s</h1><div class="notice notice-info inline mofoline-feature-off"><p>%2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a></p></div></div>',
			esc_html( (string) get_admin_page_title() ),
			esc_html__( 'This feature is switched off. Its data is kept.', 'moksa-for-line' ),
			esc_url( admin_url( 'admin.php?page=' . AdminModule::SLUG . '-settings&tab=features' ) ),
			esc_html__( 'Switch it on in Settings › Features', 'moksa-for-line' )
		);
	}
}
