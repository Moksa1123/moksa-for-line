<?php
/**
 * Bindings written at the same moment by separate PHP processes, then read
 * back over the connector API, on a site with a real database (MySQL).
 *
 * What it checks:
 *   1. /links/events after the writes has exactly one link.created per test
 *      binding, and every event id is different.
 *   2. Nothing is missed by a reader who lists everything at once and then
 *      follows the event log: each test binding is either in the /links
 *      listing taken straight after the writes, or in the events read from
 *      that listing's events_cursor six seconds later.
 * Then it removes what it made: the test bindings, the test accounts and the
 * test LINE records. Their link and unlink events stay in the event log (and
 * go to the connector's webhook, if it has one); the test LINE ids all start
 * with "Uc0c0c0c0" so a receiver can tell them apart.
 *
 * Needs WP-CLI on the site, the Connectors feature switched on (Settings ›
 * Features), a connector with the "Read LINE bindings"
 * permission, and its API key in MOFOLINE_KEY (read from the environment,
 * never printed). Run from the WordPress folder:
 *
 *   MOFOLINE_KEY=... wp eval-file concurrent-links.php            (8 processes)
 *   MOFOLINE_KEY=... wp eval-file concurrent-links.php run 10     (5 to 10)
 *
 * Exit status 0 when every check passes. Not shipped with the plugin.
 *
 * @package Mofoline
 */

use Mofoline\Data\Users;
use Mofoline\Support\Db;
use Mofoline\Support\Migrator;

$mode = $args[0] ?? 'run';

// --- One writer: wait for the shared start moment, then bind. --------------------
if ( 'child' === $mode ) {
	list( , $uid, $line, $start ) = $args;
	while ( microtime( true ) < (float) $start ) {
		usleep( 500 );
	}
	$at = microtime( true );
	Users::link( (string) $line, (int) $uid );
	echo wp_json_encode( array( 'uid' => (int) $uid, 'at' => $at ) ), "\n";
	return;
}

// --- The run. ----------------------------------------------------------------------
$key = (string) getenv( 'MOFOLINE_KEY' );
$n   = max( 5, min( 10, (int) ( $args[1] ?? 8 ) ) );
$wp  = getenv( 'WP_CLI_BIN' ) ? (string) getenv( 'WP_CLI_BIN' ) : 'wp';
$run = substr( md5( uniqid( '', true ) ), 0, 8 );
$ok  = true;

if ( '' === $key ) {
	WP_CLI::error( 'Set MOFOLINE_KEY to the connector\'s API key.' );
}

$say = function ( string $line ) {
	WP_CLI::log( $line );
};

$check = function ( string $name, bool $pass, string $detail = '' ) use ( &$ok, $say ) {
	$ok = $ok && $pass;
	$say( ( $pass ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' — ' . $detail : '' ) );
};

// $query is added with add_query_arg, which works with and without pretty permalinks.
$api = function ( string $path, array $query = array() ) use ( $key ) {
	$res = wp_remote_get(
		add_query_arg( $query, rest_url( 'mofoline/v1' . $path ) ),
		array(
			'timeout' => 30,
			'headers' => array( 'Authorization' => 'Bearer ' . $key ),
		)
	);
	// Thrown, not WP_CLI::error(): that exits at once and would skip the clean-up.
	if ( is_wp_error( $res ) ) {
		throw new RuntimeException( 'API call failed: ' . $res->get_error_message() );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	if ( 200 !== $code ) {
		throw new RuntimeException( "API $path answered $code: " . wp_json_encode( $json ) );
	}
	return $json;
};

// Every binding, all pages; returns [ wp_user_ids, events_cursor of the first page ].
$list_all = function () use ( $api ) {
	$ids    = array();
	$after  = 0;
	$cursor = null;
	do {
		$page   = $api(
			'/links',
			array(
				'per_page'      => 500,
				'after_user_id' => $after,
			)
		);
		$cursor = $cursor ?? (int) $page['events_cursor'];
		foreach ( $page['items'] as $item ) {
			$ids[ (int) $item['wp_user_id'] ] = true;
		}
		$after = (int) $page['next_after_user_id'];
	} while ( ! empty( $page['has_more'] ) );
	return array( $ids, $cursor );
};

$events_since = function ( int $since ) use ( $api ) {
	$all = array();
	do {
		$page  = $api(
			'/links/events',
			array(
				'limit'    => 500,
				'since_id' => $since,
			)
		);
		$all   = array_merge( $all, $page['items'] );
		$since = (int) $page['next_since_id'];
	} while ( ! empty( $page['has_more'] ) );
	return $all;
};

$say( "Run $run: $n processes." );

$users   = array();
$cleanup = function () use ( &$users, $say ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $uid => $line ) {
		Users::unlink( (int) $uid, Users::REASON_ADMIN );
		wp_delete_user( (int) $uid );
		Db::query( Db::prepare( 'DELETE FROM %i WHERE line_user_id = %s', Migrator::table( 'users' ), $line ) );
	}
	$say( 'Removed ' . count( $users ) . ' test accounts, their bindings and test LINE records.' );
};

try {
	list( , $cursor0 ) = $list_all();

	// Test accounts and LINE ids, made inside the try so a failure still removes them.
	for ( $i = 1; $i <= $n; $i++ ) {
		$login = "concur-$run-$i";
		$uid   = wp_insert_user(
			array(
				'user_login' => $login,
				'user_email' => "$login@example.invalid",
				'user_pass'  => wp_generate_password( 32 ),
				'role'       => 'subscriber',
			)
		);
		if ( is_wp_error( $uid ) ) {
			throw new RuntimeException( 'Could not create a test account: ' . $uid->get_error_message() );
		}
		$users[ $uid ] = 'Uc0c0c0c0' . substr( hash( 'sha256', $run . $i ), 0, 24 );
	}

	// Start all writers, each waiting for the same moment after WordPress has loaded.
	$start = microtime( true ) + 4 + $n * 0.5;
	$procs = array();
	foreach ( $users as $uid => $line ) {
		$cmd     = escapeshellarg( $wp ) . ' eval-file ' . escapeshellarg( __FILE__ ) . ' child ' . (int) $uid . ' ' . escapeshellarg( $line ) . ' ' . escapeshellarg( (string) $start ) . ' --path=' . escapeshellarg( ABSPATH );
		$pipes   = array();
		$proc    = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$procs[] = array( $proc, $pipes );
	}
	$written = array();
	$errors  = '';
	foreach ( $procs as list( $proc, $pipes ) ) {
		$out     = stream_get_contents( $pipes[1] );
		$errors .= stream_get_contents( $pipes[2] );
		proc_close( $proc );
		foreach ( array_filter( explode( "\n", (string) $out ) ) as $row ) {
			$row = json_decode( $row, true );
			if ( is_array( $row ) ) {
				$written[ (int) $row['uid'] ] = (float) $row['at'];
			}
		}
	}
	$spread = $written ? round( ( max( $written ) - min( $written ) ) * 1000 ) : -1;
	$check( "all $n processes wrote their binding", count( $written ) === $n, trim( substr( $errors, 0, 300 ) ) );
	$say( "Writes started within {$spread} ms of each other." );

	// Straight after: the listing and its cursor.
	list( $listed, $cursor1 ) = $list_all();
	$say( "events_cursor before: $cursor0, straight after the writes: $cursor1." );

	sleep( 6 );

	// 1. Exactly one link.created per test binding, ids all different.
	$events  = $events_since( $cursor0 );
	$created = array_values( array_filter( $events, fn( $e ) => 'mofoline.link.created' === $e['type'] && isset( $users[ (int) $e['data']['wp_user_id'] ] ) ) );
	$ids     = array_map( fn( $e ) => (int) $e['id'], $created );
	$eids    = array_map( fn( $e ) => (string) $e['event_id'], $created );
	$check( "events: one link.created per binding ($n)", count( $created ) === $n, 'got ' . count( $created ) );
	$check( 'events: every id is different', count( array_unique( $ids ) ) === count( $ids ), implode( ',', $ids ) );
	$check( 'events: every event_id is different', count( array_unique( $eids ) ) === count( $eids ) );
	$lines_ok = true;
	foreach ( $created as $e ) {
		$lines_ok = $lines_ok && $users[ (int) $e['data']['wp_user_id'] ] === $e['data']['line_user_id'];
	}
	$check( 'events: each carries its own LINE id', $lines_ok );

	// 2. Listing straight after + events from its cursor = every binding.
	$after1 = array();
	foreach ( $events_since( $cursor1 ) as $e ) {
		if ( 'mofoline.link.created' === $e['type'] ) {
			$after1[ (int) $e['data']['wp_user_id'] ] = true;
		}
	}
	$missing = array();
	foreach ( array_keys( $users ) as $uid ) {
		if ( empty( $listed[ $uid ] ) && empty( $after1[ $uid ] ) ) {
			$missing[] = $uid;
		}
	}
	$check( 'listing + events from its cursor: none missed', array() === $missing, $missing ? 'missing users ' . implode( ',', $missing ) : count( array_intersect_key( $users, $listed ) ) . ' in the listing, ' . count( array_intersect_key( $users, $after1 ) ) . ' in the events after it' );
} catch ( Throwable $e ) {
	$check( 'the run finished', false, $e->getMessage() );
} finally {
	$cleanup();
}

if ( ! $ok ) {
	WP_CLI::halt( 1 );
}
WP_CLI::success( 'All checks passed.' );
