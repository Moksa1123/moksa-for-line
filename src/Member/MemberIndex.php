<?php
/**
 * Code -> customer lookup for membership cards.
 *
 * The code itself stays in user meta (that is what the card shows). Looking a
 * customer up by it goes through a private taxonomy instead: one term per
 * code, attached to the user. A term lookup is an indexed query WordPress
 * already knows how to run, where a search of user meta by value is not.
 *
 * Codes issued before the index existed are copied into it in the background, 200
 * users per run. Until that finishes, a code that is not in the index yet is
 * reported as "being updated" rather than "unknown", so a valid card is never
 * turned away as fake.
 *
 * @package Mofoline
 */

namespace Mofoline\Member;

use Mofoline\Support\Logger;

defined( 'ABSPATH' ) || exit;

final class MemberIndex {

	const TAXONOMY = 'mofoline_member_code';

	/** Backfill state: array{done:bool,paged:int,indexed:int}. */
	const STATE = 'mofoline_member_index';

	const HOOK = 'mofoline_member_index_batch';

	const BATCH = 200;

	/** Returned by lookup() while the backfill is still running. */
	const UPDATING = -1;

	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'register_taxonomy' ), 5 );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ), 20 );
		add_action( self::HOOK, array( __CLASS__, 'run_batch' ) );
		add_action( 'deleted_user', array( __CLASS__, 'forget' ) );
		add_action( 'mofoline_personal_data_erased', array( __CLASS__, 'forget' ) );
		add_action( 'admin_notices', array( __CLASS__, 'progress_notice' ) );
	}

	/**
	 * While the backfill runs, say how far it has got on this plugin's screens.
	 */
	public static function progress_notice(): void {
		if ( self::is_complete() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || false === strpos( (string) $screen->id, 'moksa-for-line' ) ) {
			return;
		}

		$progress = self::progress();

		printf(
			'<div class="notice notice-info"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: users checked so far, 2: total users, 3: cards indexed. */
					__( 'Updating the membership card index: %1$d of %2$d accounts checked, %3$d cards added. Cards not yet added show "being updated" when scanned.', 'moksa-for-line' ),
					$progress['checked'],
					$progress['total'],
					$progress['indexed']
				)
			)
		);
	}

	public static function register_taxonomy(): void {
		register_taxonomy(
			self::TAXONOMY,
			'user',
			array(
				'public'                => false,
				'show_ui'               => false,
				'show_in_rest'          => false,
				'show_in_nav_menus'     => false,
				'show_tagcloud'         => false,
				'query_var'             => false,
				'rewrite'               => false,
				'hierarchical'          => false,
				'update_count_callback' => '_update_generic_term_count',
			)
		);
	}

	/**
	 * Point the index at a user's current code, dropping their old one.
	 *
	 * @param int    $user_id WordPress user id.
	 * @param string $code    The code.
	 */
	public static function index( int $user_id, string $code ): void {
		if ( $user_id <= 0 || ! MemberCard::is_well_formed( $code ) ) {
			return;
		}

		self::register_taxonomy_once();

		$old = wp_get_object_terms( $user_id, self::TAXONOMY, array( 'fields' => 'ids' ) );

		wp_set_object_terms( $user_id, array( $code ), self::TAXONOMY, false );

		// A retired code's term is removed outright, so it can never match.
		foreach ( is_array( $old ) ? $old : array() as $term_id ) {
			$term = get_term( (int) $term_id, self::TAXONOMY );

			if ( $term && ! is_wp_error( $term ) && $term->name !== $code ) {
				wp_delete_term( (int) $term_id, self::TAXONOMY );
			}
		}
	}

	/**
	 * Remove a user from the index.
	 *
	 * @param int $user_id WordPress user id.
	 */
	public static function forget( $user_id ): void {
		$user_id = (int) $user_id;

		if ( $user_id <= 0 ) {
			return;
		}

		self::register_taxonomy_once();

		$terms = wp_get_object_terms( $user_id, self::TAXONOMY, array( 'fields' => 'ids' ) );

		foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
			wp_delete_term( (int) $term_id, self::TAXONOMY );
		}
	}

	/**
	 * Who holds a code.
	 *
	 * @param string $code A normalised code.
	 * @return int User id; 0 when nobody does; UPDATING while older codes
	 *             are still being copied in and this one was not found.
	 */
	public static function lookup( string $code ): int {
		self::register_taxonomy_once();

		$term = get_term_by( 'name', $code, self::TAXONOMY );
		$ids  = $term ? get_objects_in_term( (int) $term->term_id, self::TAXONOMY ) : array();
		$ids  = is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array();

		// Two users on one code should be impossible; refusing beats guessing.
		if ( 1 === count( $ids ) ) {
			return $ids[0];
		}

		if ( count( $ids ) > 1 ) {
			return 0;
		}

		if ( ! self::is_complete() ) {
			Logger::info( 'A membership card was looked up while the card index was still being built', array(), 'member' );

			return self::UPDATING;
		}

		return 0;
	}

	/**
	 * Whether every existing code has been copied into the index.
	 */
	public static function is_complete(): bool {
		$state = get_option( self::STATE );

		return is_array( $state ) && ! empty( $state['done'] );
	}

	/**
	 * Backfill progress, for the admin screen.
	 *
	 * @return array{done:bool,checked:int,total:int,indexed:int}
	 */
	public static function progress(): array {
		$state = get_option( self::STATE );
		$state = is_array( $state ) ? $state : array();
		$total = count_users();

		return array(
			'done'    => ! empty( $state['done'] ),
			'checked' => min( (int) ( $total['total_users'] ?? 0 ), max( 0, ( (int) ( $state['paged'] ?? 1 ) - 1 ) * self::BATCH ) ),
			'total'   => (int) ( $total['total_users'] ?? 0 ),
			'indexed' => (int) ( $state['indexed'] ?? 0 ),
		);
	}

	/**
	 * Queue the next batch if the backfill is not finished and nothing is
	 * queued yet.
	 */
	public static function maybe_schedule(): void {
		if ( self::is_complete() ) {
			return;
		}

		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_enqueue_async_action' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK, array(), 'moksa-for-line' ) ) {
				as_enqueue_async_action( self::HOOK, array(), 'moksa-for-line' );
			}

			return;
		}

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::HOOK );
		}
	}

	/**
	 * Copy one page of users' codes into the index.
	 *
	 * Safe to repeat: indexing a user whose code is already indexed changes
	 * nothing, so a batch cut short by a timeout just runs again.
	 */
	public static function run_batch(): void {
		if ( self::is_complete() ) {
			return;
		}

		$state = get_option( self::STATE );
		$state = is_array( $state ) ? $state : array(
			'done'    => false,
			'paged'   => 1,
			'indexed' => 0,
		);
		$paged = max( 1, (int) $state['paged'] );

		$users = get_users(
			array(
				'fields'      => 'ID',
				'number'      => self::BATCH,
				'paged'       => $paged,
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'count_total' => false,
			)
		);

		foreach ( $users as $user_id ) {
			$code = (string) get_user_meta( (int) $user_id, MemberCard::META, true );

			if ( MemberCard::is_well_formed( $code ) ) {
				$current = wp_get_object_terms( (int) $user_id, self::TAXONOMY, array( 'fields' => 'names' ) );

				if ( ! is_array( $current ) || ! in_array( $code, $current, true ) ) {
					self::index( (int) $user_id, $code );
					++$state['indexed'];
				}
			}
		}

		$state['paged'] = $paged + 1;
		$state['done']  = count( $users ) < self::BATCH;

		update_option( self::STATE, $state, false );

		if ( $state['done'] ) {
			Logger::info( 'The membership card index is complete', array( 'indexed' => (int) $state['indexed'] ), 'member' );

			return;
		}

		self::maybe_schedule();
	}

	/**
	 * register_taxonomy() runs on init; a lookup or index from code that runs
	 * earlier (or from WP-CLI) still needs the taxonomy to exist.
	 */
	private static function register_taxonomy_once(): void {
		if ( ! taxonomy_exists( self::TAXONOMY ) ) {
			self::register_taxonomy();
		}
	}
}
