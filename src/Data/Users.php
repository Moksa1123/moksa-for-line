<?php
/**
 * Access to the LINE users table.
 *
 * A row here exists for every LINE user we have ever seen, including friends
 * of the bot who have never logged into the site. wp_user_id is 0 until the
 * account is actually linked, which is why the login flow must never assume a
 * row implies a WordPress user.
 *
 * @package Mofoline
 */

namespace Mofoline\Data;

use Mofoline\Support\Db;
use Mofoline\Support\Migrator;

defined( 'ABSPATH' ) || exit;

class Users {

	/**
	 * User meta holding the bound LINE user id. Other plugins read it; only
	 * this plugin writes or deletes it.
	 */
	const META_KEY = 'mofoline_user_id';

	/**
	 * User meta holding when the current binding was made, as a Unix
	 * timestamp. Bindings made before this was kept have none.
	 */
	const LINKED_AT_KEY = '_mofoline_linked_at';

	/** Why a binding ended, as passed to `mofoline_user_unlinked`. */
	const REASON_USER            = 'user';
	const REASON_ADMIN           = 'admin';
	const REASON_ACCOUNT_DELETED = 'account_deleted';
	const REASON_PRIVACY_ERASURE = 'privacy_erasure';

	public static function table(): string {
		return Migrator::table( 'users' );
	}

	/**
	 * Look a LINE user up by their LINE id.
	 *
	 * @param string $line_user_id LINE user id.
	 * @return object|null
	 */
	public static function by_line_id( string $line_user_id ) {
		$table = self::table();

		return Db::get_row( Db::prepare( 'SELECT * FROM %i WHERE line_user_id = %s', $table, $line_user_id ) );
	}

	/**
	 * Look a LINE user up by the WordPress account they are linked to.
	 *
	 * @param int $wp_user_id WordPress user id.
	 * @return object|null
	 */
	public static function by_wp_id( int $wp_user_id ) {
		if ( $wp_user_id <= 0 ) {
			return null;
		}

		$table = self::table();

		// Newest binding first, so a stray duplicate never decides who gets
		// an order notice.
		return Db::get_row( Db::prepare( 'SELECT * FROM %i WHERE wp_user_id = %d ORDER BY id DESC LIMIT 1', $table, $wp_user_id ) );
	}

	/**
	 * Insert or update a LINE user by LINE id.
	 *
	 * @param string $line_user_id LINE user id.
	 * @param array  $fields       Any subset of the writable columns.
	 * @return int Row id, or 0 on failure.
	 */
	public static function upsert( string $line_user_id, array $fields = array() ): int {
		$now      = current_time( 'mysql', true );
		$existing = self::by_line_id( $line_user_id );

		$writable = array(
			'wp_user_id'     => '%d',
			'display_name'   => '%s',
			'picture_url'    => '%s',
			'status_message' => '%s',
			'email'          => '%s',
			'language'       => '%s',
			'is_friend'      => '%d',
			'followed_at'    => '%s',
			'unfollowed_at'  => '%s',
			'last_login_at'  => '%s',
		);

		$data   = array();
		$format = array();

		foreach ( $writable as $column => $spec ) {
			if ( array_key_exists( $column, $fields ) ) {
				$data[ $column ] = $fields[ $column ];
				$format[]        = $spec;
			}
		}

		$data['updated_at'] = $now;
		$format[]           = '%s';

		if ( $existing ) {
			if ( ! empty( $data ) ) {
				Db::update( self::table(), $data, array( 'id' => (int) $existing->id ), $format, array( '%d' ) );
			}

			return (int) $existing->id;
		}

		$data['line_user_id'] = $line_user_id;
		$format[]             = '%s';
		$data['created_at']   = $now;
		$format[]             = '%s';

		$inserted = Db::insert( self::table(), $data, $format );

		return $inserted ? (int) Db::insert_id() : 0;
	}

	/**
	 * Bind a LINE identity to a WordPress account.
	 *
	 * @param string $line_user_id LINE user id.
	 * @param int    $wp_user_id   WordPress user id.
	 */
	public static function link( string $line_user_id, int $wp_user_id ): void {
		$previous = (string) get_user_meta( $wp_user_id, self::META_KEY, true );
		$record   = self::by_line_id( $line_user_id );
		$other    = $record ? (int) $record->wp_user_id : 0;

		// The LINE account moves away from another WordPress account: that
		// account is no longer bound, and is told so.
		if ( $other > 0 && $other !== $wp_user_id ) {
			delete_user_meta( $other, self::META_KEY );
			delete_user_meta( $other, self::LINKED_AT_KEY );
			self::fire_unlinked( $other, $line_user_id, self::REASON_USER );
		}

		// One account, one binding: any other LINE record still pointing at
		// this account lets go, so lookups never find the old one.
		$table = self::table();
		Db::query(
			Db::prepare(
				'UPDATE %i SET wp_user_id = 0, updated_at = %s WHERE wp_user_id = %d AND line_user_id <> %s',
				$table,
				current_time( 'mysql', true ),
				$wp_user_id,
				$line_user_id
			)
		);

		self::upsert( $line_user_id, array( 'wp_user_id' => $wp_user_id ) );
		update_user_meta( $wp_user_id, self::META_KEY, $line_user_id );

		if ( $previous === $line_user_id ) {
			return;
		}

		if ( '' !== $previous ) {
			self::fire_unlinked( $wp_user_id, $previous, self::REASON_USER );
		}

		update_user_meta( $wp_user_id, self::LINKED_AT_KEY, time() );

		/**
		 * Fires when a WordPress account becomes bound to a LINE account.
		 * Signing in again with the same binding does not fire it.
		 *
		 * @param int    $wp_user_id   WordPress user id.
		 * @param string $line_user_id LINE user id.
		 */
		do_action( 'mofoline_user_linked', $wp_user_id, $line_user_id );
	}

	/**
	 * Remove the binding without deleting the LINE record, so bot history and
	 * friend state survive an unlink.
	 *
	 * @param int    $wp_user_id WordPress user id.
	 * @param string $reason     One of the REASON_* constants.
	 */
	public static function unlink( int $wp_user_id, string $reason = self::REASON_ADMIN ): void {
		if ( $wp_user_id <= 0 ) {
			return;
		}

		$previous = (string) get_user_meta( $wp_user_id, self::META_KEY, true );

		if ( '' === $previous ) {
			$record   = self::by_wp_id( $wp_user_id );
			$previous = $record ? (string) $record->line_user_id : '';
		}

		Db::update(
			self::table(),
			array(
				'wp_user_id' => 0,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'wp_user_id' => $wp_user_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		delete_user_meta( $wp_user_id, self::META_KEY );
		delete_user_meta( $wp_user_id, 'mofoline_avatar' );
		delete_user_meta( $wp_user_id, self::LINKED_AT_KEY );

		if ( '' !== $previous ) {
			self::fire_unlinked( $wp_user_id, $previous, $reason );
		}
	}

	/**
	 * Announce that a binding ended.
	 *
	 * @param int    $wp_user_id   WordPress user id.
	 * @param string $line_user_id LINE user id that was bound.
	 * @param string $reason       One of the REASON_* constants.
	 */
	public static function fire_unlinked( int $wp_user_id, string $line_user_id, string $reason = self::REASON_ADMIN ): void {
		/**
		 * Fires when a WordPress account stops being bound to a LINE account:
		 * the user or an administrator unlinked it, the account was deleted,
		 * or the person's data was erased.
		 *
		 * @param int    $wp_user_id   WordPress user id.
		 * @param string $line_user_id LINE user id that was bound.
		 * @param string $reason       Why: user, admin, account_deleted or
		 *                             privacy_erasure.
		 */
		do_action( 'mofoline_user_unlinked', $wp_user_id, $line_user_id, $reason );
	}

	/**
	 * Callback for the `mofoline_user_by_line_id` filter: the WordPress user
	 * bound to a LINE id, read from the indexed LINE users table.
	 *
	 * @param mixed $wp_user_id   Value from earlier callbacks.
	 * @param mixed $line_user_id LINE user id.
	 * @return int WordPress user id, or 0 when not bound.
	 */
	public static function filter_wp_user_id( $wp_user_id, $line_user_id ): int {
		if ( (int) $wp_user_id > 0 ) {
			return (int) $wp_user_id;
		}

		$line_user_id = is_string( $line_user_id ) ? $line_user_id : '';

		if ( ! preg_match( '/^U[0-9a-f]{32}$/', $line_user_id ) ) {
			return 0;
		}

		$record = self::by_line_id( $line_user_id );

		if ( ! $record || (int) $record->wp_user_id <= 0 ) {
			return 0;
		}

		$wp_user_id = (int) $record->wp_user_id;

		return get_userdata( $wp_user_id ) ? $wp_user_id : 0;
	}

	/**
	 * Mark a user as having added (or blocked) the bot.
	 *
	 * @param string $line_user_id LINE user id.
	 * @param bool   $is_friend    Follow state.
	 */
	public static function set_friend_state( string $line_user_id, bool $is_friend ): void {
		$now = current_time( 'mysql', true );

		self::upsert(
			$line_user_id,
			$is_friend
				? array(
					'is_friend'   => 1,
					'followed_at' => $now,
				)
				: array(
					'is_friend'     => 0,
					'unfollowed_at' => $now,
				)
		);
	}

	/**
	 * LINE ids of everyone currently following the bot.
	 *
	 * @param int $limit Maximum ids to return.
	 * @return string[]
	 */
	public static function friend_ids( int $limit = 5000 ): array {
		$table = self::table();

		$ids = Db::get_col( Db::prepare( 'SELECT line_user_id FROM %i WHERE is_friend = 1 LIMIT %d', $table, $limit ) );

		return array_map( 'strval', (array) $ids );
	}

	/**
	 * Paginated listing for the admin screen.
	 *
	 * @param array $args per_page, page, search, linked.
	 * @return array{rows:array,total:int}
	 */
	public static function paginate( array $args = array() ): array {
		$table = self::table();

		$per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		// Every filter is always in the statement and switched off by its own
		// value, so the statement is one literal with a fixed set of
		// placeholders rather than something assembled at run time.
		$search  = '' !== trim( (string) ( $args['search'] ?? '' ) ) ? '%' . Db::esc_like( (string) $args['search'] ) . '%' : '';
		$linked  = isset( $args['linked'] ) ? ( $args['linked'] ? 1 : 0 ) : -1;
		$friends = empty( $args['friends_only'] ) ? 0 : 1;

		$total = (int) Db::get_var(
			Db::prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE ( %s = '' OR display_name LIKE %s OR line_user_id LIKE %s OR email LIKE %s )
				   AND ( %d = -1 OR ( wp_user_id > 0 ) = %d )
				   AND ( %d = 0 OR is_friend = 1 )",
				$table,
				$search,
				$search,
				$search,
				$search,
				$linked,
				$linked,
				$friends
			)
		);

		$rows = Db::get_results(
			Db::prepare(
				"SELECT * FROM %i
				 WHERE ( %s = '' OR display_name LIKE %s OR line_user_id LIKE %s OR email LIKE %s )
				   AND ( %d = -1 OR ( wp_user_id > 0 ) = %d )
				   AND ( %d = 0 OR is_friend = 1 )
				 ORDER BY updated_at DESC
				 LIMIT %d OFFSET %d",
				$table,
				$search,
				$search,
				$search,
				$search,
				$linked,
				$linked,
				$friends,
				$per_page,
				$offset
			)
		);

		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * Bound accounts in WordPress user id order, after a given id: one row
	 * per account (the newest binding, as by_wp_id() picks), for a full
	 * listing a connector pages through.
	 *
	 * @param int $after_user_id List accounts with a higher id than this.
	 * @param int $limit         How many at most.
	 * @return object[] Rows with wp_user_id and line_user_id.
	 */
	public static function linked_after( int $after_user_id, int $limit ): array {
		$table = self::table();

		return (array) Db::get_results(
			Db::prepare(
				'SELECT u.wp_user_id, u.line_user_id FROM %i u
				 WHERE u.wp_user_id > %d
				   AND u.id = ( SELECT MAX(d.id) FROM %i d WHERE d.wp_user_id = u.wp_user_id )
				 ORDER BY u.wp_user_id ASC
				 LIMIT %d',
				$table,
				max( 0, $after_user_id ),
				$table,
				max( 1, $limit )
			)
		);
	}

	/**
	 * Headline counts for the dashboard.
	 *
	 * @return array{total:int,linked:int,friends:int}
	 */
	public static function stats(): array {
		$table = self::table();

		$row = Db::get_row(
			Db::prepare(
				'SELECT COUNT(*) AS total,
				SUM(CASE WHEN wp_user_id > 0 THEN 1 ELSE 0 END) AS linked,
				SUM(CASE WHEN is_friend = 1 THEN 1 ELSE 0 END) AS friends
			 FROM %i',
				$table
			)
		);

		return array(
			'total'   => $row ? (int) $row->total : 0,
			'linked'  => $row ? (int) $row->linked : 0,
			'friends' => $row ? (int) $row->friends : 0,
		);
	}
}
