<?php
/**
 * `wp mofoline import-links`: bring LINE bindings in from a list or from
 * another plugin's user meta.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

use Mofoline\Data\Users;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

class ImportLinksCommand {

	/**
	 * Import LINE bindings. Without --yes nothing is written.
	 *
	 * Bindings already on the site always win: a row that disagrees with
	 * them -- the LINE user id is bound to another account, or the account
	 * is bound to another LINE user id -- is reported as a conflict and
	 * skipped, never overwritten. Two rows in the source that disagree with
	 * each other are conflicts too. Every row written is read back through
	 * the same lookup the REST API uses; any mismatch ends with a non-zero
	 * exit status.
	 *
	 * The LINE user ids must come from a channel under the same LINE
	 * provider as this site's LINE Login channel. Their format is checked;
	 * the provider cannot be, so confirm it before importing.
	 *
	 * Importing sends no webhook events.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : CSV with two columns, wp_user_id,line_user_id. A header row is
	 * skipped. Keep it outside the web root and delete it afterwards.
	 *
	 * [--meta-key=<key>]
	 * : User meta key another plugin stored the LINE user id under.
	 *
	 * [--yes]
	 * : Write the bindings. Without it the command only reports.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mofoline import-links --file=../private/links.csv
	 *     wp mofoline import-links --meta-key=old_line_user_id --yes
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function __invoke( $args, $assoc_args ): void {
		$file     = isset( $assoc_args['file'] ) ? (string) $assoc_args['file'] : '';
		$meta_key = isset( $assoc_args['meta-key'] ) ? (string) $assoc_args['meta-key'] : '';
		$write    = ! empty( $assoc_args['yes'] );

		if ( ( '' === $file ) === ( '' === $meta_key ) ) {
			WP_CLI::error( 'Give exactly one of --file or --meta-key.' );
		}

		if ( '' !== $file ) {
			$rows = $this->read_csv( $file );
		} elseif ( Users::META_KEY === $meta_key ) {
			WP_CLI::error( 'That meta key is this plugin\'s own; there is nothing to import from it.' );
		} else {
			$rows = $this->read_meta( $meta_key );
		}

		$plan = self::plan( $rows );

		WP_CLI::log( sprintf( 'Rows: %d', count( $rows ) ) );
		WP_CLI::log( sprintf( 'To link: %d', count( $plan['link'] ) ) );
		WP_CLI::log( sprintf( 'Already linked the same way: %d', count( $plan['same'] ) ) );
		WP_CLI::log( sprintf( 'Invalid, skipped: %d', count( $plan['invalid'] ) ) );
		WP_CLI::log( sprintf( 'Conflicts, skipped: %d', count( $plan['conflict'] ) ) );

		foreach ( $plan['invalid'] as $item ) {
			WP_CLI::log( sprintf( '  invalid   line %d: %s', $item['line'], $item['why'] ) );
		}

		foreach ( $plan['conflict'] as $item ) {
			WP_CLI::log( sprintf( '  conflict  line %d: user %d / %s: %s', $item['line'], $item['wp_user_id'], $item['line_user_id'], $item['why'] ) );
		}

		if ( ! $write ) {
			WP_CLI::success( 'Dry run: nothing was written. Add --yes to link the rows above.' );
			return;
		}

		Webhooks::suppress( true );

		foreach ( $plan['link'] as $item ) {
			Users::link( $item['line_user_id'], $item['wp_user_id'] );
		}

		Webhooks::suppress( false );

		$mismatch = 0;

		foreach ( $plan['link'] as $item ) {
			$by_line = LinksController::find_by_line( $item['line_user_id'] );
			$by_user = LinksController::find_by_user( $item['wp_user_id'] );

			$ok = $by_line && $by_user
				&& $by_line['wp_user_id'] === $item['wp_user_id']
				&& $by_user['line_user_id'] === $item['line_user_id'];

			if ( ! $ok ) {
				++$mismatch;
				WP_CLI::warning( sprintf( 'Read back does not match: line %d, user %d / %s', $item['line'], $item['wp_user_id'], $item['line_user_id'] ) );
			}
		}

		$expected = count( $plan['link'] );
		$message  = sprintf( 'Expected %d, read back %d, mismatched %d.', $expected, $expected - $mismatch, $mismatch );

		if ( $mismatch > 0 ) {
			WP_CLI::error( $message );
		}

		WP_CLI::success( $message );
	}

	/**
	 * Sort rows into what would be linked, what already is, what is invalid
	 * and what conflicts. Writes nothing.
	 *
	 * @param array[] $rows Each [line number, wp_user_id, line_user_id].
	 * @return array{link:array[],same:array[],invalid:array[],conflict:array[]}
	 */
	public static function plan( array $rows ): array {
		$plan     = array(
			'link'     => array(),
			'same'     => array(),
			'invalid'  => array(),
			'conflict' => array(),
		);
		$valid    = array();
		$per_line = array();
		$per_user = array();

		foreach ( $rows as $row ) {
			list( $line, $raw_user, $raw_line_id ) = $row;

			$wp_user_id   = ctype_digit( (string) $raw_user ) ? (int) $raw_user : 0;
			$line_user_id = (string) $raw_line_id;

			if ( $wp_user_id <= 0 || ! get_userdata( $wp_user_id ) ) {
				$plan['invalid'][] = array(
					'line' => $line,
					'why'  => 'no such WordPress user',
				);
				continue;
			}

			if ( ! LinksController::is_line_user_id( $line_user_id ) ) {
				$plan['invalid'][] = array(
					'line' => $line,
					'why'  => 'not a LINE user id (U + 32 lowercase hex)',
				);
				continue;
			}

			$item = array(
				'line'         => $line,
				'wp_user_id'   => $wp_user_id,
				'line_user_id' => $line_user_id,
			);

			$valid[]                     = $item;
			$per_line[ $line_user_id ][] = $wp_user_id;
			$per_user[ $wp_user_id ][]   = $line_user_id;
		}

		foreach ( $valid as $item ) {
			$line_user_id = $item['line_user_id'];
			$wp_user_id   = $item['wp_user_id'];

			if ( count( array_unique( $per_line[ $line_user_id ] ) ) > 1 ) {
				$plan['conflict'][] = $item + array( 'why' => 'the source gives this LINE user id to more than one account' );
				continue;
			}

			if ( count( array_unique( $per_user[ $wp_user_id ] ) ) > 1 ) {
				$plan['conflict'][] = $item + array( 'why' => 'the source gives this account more than one LINE user id' );
				continue;
			}

			$by_line = LinksController::find_by_line( $line_user_id );
			$by_user = LinksController::find_by_user( $wp_user_id );

			if ( $by_line && $by_line['wp_user_id'] === $wp_user_id ) {
				$plan['same'][ $line_user_id ] = $item;
				continue;
			}

			if ( $by_line ) {
				$plan['conflict'][] = $item + array( 'why' => sprintf( 'this LINE user id is already linked to user %d', $by_line['wp_user_id'] ) );
				continue;
			}

			if ( $by_user ) {
				$plan['conflict'][] = $item + array( 'why' => 'this account is already linked to a different LINE user id' );
				continue;
			}

			$plan['link'][ $line_user_id ] = $item;
		}

		$plan['link'] = array_values( $plan['link'] );
		$plan['same'] = array_values( $plan['same'] );

		return $plan;
	}

	/**
	 * @param string $path CSV path.
	 * @return array[]
	 */
	private function read_csv( string $path ): array {
		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		WP_Filesystem();

		if ( ! $wp_filesystem || ! $wp_filesystem->is_readable( $path ) ) {
			WP_CLI::error( 'Cannot read that file.' );
		}

		$real = realpath( $path );
		$root = realpath( ABSPATH );

		if ( $real && $root && 0 === strpos( $real, $root ) ) {
			WP_CLI::warning( 'The file is inside the web root, where it may be downloadable. Move it out, and delete it once the import is done.' );
		}

		$lines = (array) $wp_filesystem->get_contents_array( $path );
		$rows  = array();

		foreach ( $lines as $index => $text ) {
			$text = trim( (string) $text );

			if ( 0 === $index ) {
				$text = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $text );
			}

			if ( '' === $text ) {
				continue;
			}

			$cells = array_map( 'trim', str_getcsv( $text ) );

			// A header row: the first cell is not a number.
			if ( 0 === $index && ! ctype_digit( (string) $cells[0] ) ) {
				continue;
			}

			$rows[] = array( $index + 1, $cells[0] ?? '', $cells[1] ?? '' );
		}

		return $rows;
	}

	/**
	 * @param string $meta_key User meta key.
	 * @return array[]
	 */
	private function read_meta( string $meta_key ): array {
		$rows = array();
		$page = 1;

		// Every account in pages, reading the key from each: a one-off
		// command, so a plain walk is clearer than a meta query.
		do {
			$ids = get_users(
				array(
					'fields' => 'ID',
					'number' => 500,
					'paged'  => $page,
					'order'  => 'ASC',
				)
			);

			foreach ( $ids as $id ) {
				$value = trim( (string) get_user_meta( (int) $id, $meta_key, true ) );

				if ( '' !== $value ) {
					$rows[] = array( (int) $id, (string) (int) $id, $value );
				}
			}

			++$page;
			$more = 500 === count( $ids );
		} while ( $more );

		return $rows;
	}
}
