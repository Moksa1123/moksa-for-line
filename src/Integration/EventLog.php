<?php
/**
 * The binding changes a connector can read back over REST, for systems that
 * cannot receive webhooks or missed some. Each entry is the same envelope a
 * webhook carries (same event id), plus an increasing `id` to read on from.
 *
 * Kept in the plugin's own table, so the id comes from AUTO_INCREMENT and
 * two events written at the same moment never share or lose a number. Only
 * entries at least a few seconds old are handed out: of two events written
 * together, the later number can be stored first, and a reader who saw it
 * before the earlier one was stored would read past that one for good.
 *
 * The last 1000 entries, and nothing older than 30 days, are kept. The
 * newest entry always stays, so an emptied table can never hand out an old
 * number again. How far entries have been removed is remembered; a reader
 * behind that point is told to start over from a full listing.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

use Mofoline\Support\Db;
use Mofoline\Support\Logger;
use Mofoline\Support\Migrator;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class EventLog {

	const READY_OPTION  = 'mofoline_link_events_ready';
	const PRUNED_OPTION = 'mofoline_link_events_pruned';
	const PRUNE_LOCK    = 'mofoline_link_events_pruning';

	const KEEP       = 1000;
	const KEEP_DAYS  = 30;
	const SETTLE     = 5;
	const LIMIT_MAX  = 500;
	const LIMIT_BASE = 100;

	public static function table(): string {
		return Migrator::table( 'link_events' );
	}

	/**
	 * Make the table, once. Called when a connector is added.
	 */
	public static function install(): void {
		if ( get_option( self::READY_OPTION ) ) {
			return;
		}

		Migrator::install_link_events();

		// Only mark the log as kept once the table is really there; if it
		// could not be made, the next connector call tries again.
		$table = self::table();

		if ( Db::get_var( Db::prepare( 'SHOW TABLES LIKE %s', Db::esc_like( $table ) ) ) !== $table ) {
			Logger::error( 'Connector event table could not be created.', array(), 'integration' );
			return;
		}

		update_option( self::READY_OPTION, 1, false );
	}

	public static function ready(): bool {
		return (bool) get_option( self::READY_OPTION );
	}

	/**
	 * Store one event envelope.
	 *
	 * @param array $envelope Envelope as sent to webhooks.
	 */
	public static function record( array $envelope ): void {
		if ( ! self::ready() ) {
			return;
		}

		$data = (array) ( $envelope['data'] ?? array() );
		$time = strtotime( (string) $envelope['occurred_at'] );

		$written = Db::insert(
			self::table(),
			array(
				'event_id'     => (string) $envelope['event_id'],
				'type'         => (string) $envelope['type'],
				'wp_user_id'   => (int) ( $data['wp_user_id'] ?? 0 ),
				'line_user_id' => (string) ( $data['line_user_id'] ?? '' ),
				'reason'       => (string) ( $data['reason'] ?? '' ),
				'occurred_at'  => gmdate( 'Y-m-d H:i:s', false !== $time ? $time : time() ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( ! $written ) {
			Logger::error( 'Connector event could not be stored.', array( 'event_id' => (string) $envelope['event_id'] ), 'integration' );
		}

		self::maybe_prune();
	}

	/**
	 * Entries after a given id, oldest first.
	 *
	 * @param int|null $since_id Read after this id; null starts from the oldest kept.
	 * @param int      $limit    How many at most.
	 * @return array{items:array,next_since_id:int,has_more:bool}|WP_Error
	 */
	public static function read( $since_id, int $limit ) {
		self::install();
		self::maybe_prune();

		$table  = self::table();
		$limit  = max( 1, min( self::LIMIT_MAX, $limit ) );
		$latest = self::latest_id();
		$gone   = self::removed_through();

		if ( null === $since_id ) {
			$since_id = $gone;
		}

		if ( $since_id < $gone || $since_id > $latest ) {
			return self::expired();
		}

		// Stop before the first entry that is still too new to be sure every
		// earlier number has been stored.
		$cutoff    = gmdate( 'Y-m-d H:i:s', time() - self::SETTLE );
		$unsettled = (int) Db::get_var( Db::prepare( 'SELECT MIN(id) FROM %i WHERE id > %d AND occurred_at > %s', $table, $since_id, $cutoff ) );
		$ceiling   = $unsettled > 0 ? $unsettled : PHP_INT_MAX;

		$rows = (array) Db::get_results(
			Db::prepare(
				'SELECT id, event_id, type, wp_user_id, line_user_id, reason, occurred_at FROM %i WHERE id > %d AND id < %d ORDER BY id ASC LIMIT %d',
				$table,
				$since_id,
				$ceiling,
				$limit + 1
			)
		);

		// Entries may have been removed while this was read (another request
		// pruning at the same moment). Then the page could have a gap, so
		// the reader starts over as if it had come too late.
		if ( $since_id < self::removed_through() ) {
			return self::expired();
		}

		$has_more = count( $rows ) > $limit;
		$rows     = array_slice( $rows, 0, $limit );
		$last     = $rows ? (int) end( $rows )->id : $since_id;

		return array(
			'items'         => array_map( array( self::class, 'shape' ), $rows ),
			'next_since_id' => $last,
			'has_more'      => $has_more,
		);
	}

	/**
	 * Blank the LINE id in a person's older entries when their data is
	 * erased. The newest entry for each id keeps it, so a connector reading
	 * on still learns which binding to drop.
	 *
	 * @param string[] $line_ids LINE user ids.
	 * @return int Entries changed.
	 */
	public static function forget( array $line_ids ): int {
		if ( ! self::ready() ) {
			return 0;
		}

		$table   = self::table();
		$changed = 0;

		foreach ( array_unique( array_filter( array_map( 'strval', $line_ids ) ) ) as $line_id ) {
			$newest = (int) Db::get_var( Db::prepare( 'SELECT MAX(id) FROM %i WHERE line_user_id = %s', $table, $line_id ) );

			if ( $newest > 0 ) {
				$changed += (int) Db::query( Db::prepare( "UPDATE %i SET line_user_id = '' WHERE line_user_id = %s AND id < %d", $table, $line_id, $newest ) );
			}
		}

		return $changed;
	}

	private static function expired(): WP_Error {
		return new WP_Error(
			'mofoline_events_expired',
			__( 'Events after this id are no longer all kept. List every binding again with /links, then read events from the events_cursor it returns.', 'moksa-for-line' ),
			array( 'status' => 410 )
		);
	}

	/**
	 * Where a reader who has just listed every binding should read events
	 * from: just before the first entry still too new to be sure every
	 * earlier number has been stored, or the newest id when all are settled.
	 * Events after this may already be in the listing; reading them again
	 * does no harm.
	 */
	public static function cursor(): int {
		if ( ! self::ready() ) {
			return 0;
		}

		$cutoff    = gmdate( 'Y-m-d H:i:s', time() - self::SETTLE );
		$unsettled = (int) Db::get_var( Db::prepare( 'SELECT MIN(id) FROM %i WHERE occurred_at > %s', self::table(), $cutoff ) );

		return $unsettled > 0 ? $unsettled - 1 : self::latest_id();
	}

	/**
	 * The newest id written, or 0.
	 */
	public static function latest_id(): int {
		if ( ! self::ready() ) {
			return 0;
		}

		return (int) Db::get_var( Db::prepare( 'SELECT MAX(id) FROM %i', self::table() ) );
	}

	/**
	 * Everything up to this id has been removed. Taken from the remembered
	 * value and from the oldest entry still there, so a lost update of the
	 * remembered value can only make a reader start over, never skip events.
	 */
	private static function removed_through(): int {
		$remembered = (int) get_option( self::PRUNED_OPTION, 0 );
		$oldest     = (int) Db::get_var( Db::prepare( 'SELECT MIN(id) FROM %i', self::table() ) );

		return max( $remembered, $oldest > 0 ? $oldest - 1 : 0 );
	}

	/**
	 * Remove entries past the limits, at most once a minute.
	 */
	private static function maybe_prune(): void {
		if ( ! self::ready() || false !== get_transient( self::PRUNE_LOCK ) ) {
			return;
		}

		set_transient( self::PRUNE_LOCK, 1, MINUTE_IN_SECONDS );

		$table   = self::table();
		$latest  = self::latest_id();
		$old     = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		$through = (int) Db::get_var( Db::prepare( 'SELECT MAX(id) FROM %i WHERE ( id <= %d OR occurred_at < %s ) AND id < %d', $table, $latest - self::KEEP, $old, $latest ) );

		if ( $through <= 0 ) {
			return;
		}

		Db::query( Db::prepare( 'DELETE FROM %i WHERE id <= %d AND id < %d', $table, $through, $latest ) );
		update_option( self::PRUNED_OPTION, max( $through, (int) get_option( self::PRUNED_OPTION, 0 ) ), false );
	}

	/**
	 * @param object $row Table row.
	 */
	private static function shape( $row ): array {
		$data = array(
			'wp_user_id'   => (int) $row->wp_user_id,
			'line_user_id' => (string) $row->line_user_id,
		);

		if ( 'mofoline.link.removed' === $row->type ) {
			$data['reason'] = (string) $row->reason;
		}

		return array(
			'id'          => (int) $row->id,
			'event_id'    => (string) $row->event_id,
			'type'        => (string) $row->type,
			'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row->occurred_at . ' UTC' ) ),
			'api_version' => Webhooks::API_VERSION,
			'site'        => home_url(),
			'data'        => $data,
		);
	}
}
