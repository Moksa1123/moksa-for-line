<?php
/**
 * What each connector did recently: the last successful call of each kind of
 * request, its failed calls one by one, and separately its webhook failures,
 * so a busy connector never pushes its failures out.
 *
 * Successful calls are not logged one by one: for each request (method and
 * route) only the last success is kept, written at most once a minute, so
 * the time shown can be up to a minute earlier than the real last success.
 * A success that follows a failure is written at once.
 * Failed calls (after the key was accepted) are kept one by one.
 *
 * Neither log holds a request or response body, a person's details or an IP
 * address. Paths are the registered route template, so no ids appear either.
 * Each log is one option per connector, not autoloaded, overwritten oldest
 * first. Two requests landing at once may lose one entry; the logs are for
 * people to read, never for reconciling anything.
 *
 * @package Mofoline
 */

namespace Mofoline\Integration;

defined( 'ABSPATH' ) || exit;

class CallLog {

	/** Failed calls, one entry each. */
	const CALLS_PREFIX = 'mofoline_connector_calls_';

	/** Last successful call of each request: "METHOD template" => entry. */
	const OK_PREFIX = 'mofoline_connector_ok_';

	const FAILURES_PREFIX = 'mofoline_connector_failures_';

	const CALLS_KEEP    = 200;
	const FAILURES_KEEP = 50;

	/** A success is written again only after this many seconds, or when its status changes. */
	const OK_EVERY = 60;

	/**
	 * Record a call: [time, method, route template, HTTP status, error code,
	 * milliseconds, last four characters of the key used].
	 *
	 * @param string $id       Connector id.
	 * @param string $method   HTTP method.
	 * @param string $template Route template.
	 * @param int    $status   HTTP status.
	 * @param string $code     Error code, or '' on success.
	 * @param int    $ms       Time taken.
	 * @param string $hint     Last four characters of the key.
	 */
	public static function call( string $id, string $method, string $template, int $status, string $code, int $ms, string $hint = '' ): void {
		$row = array( time(), $method, $template, $status, $code, $ms, $hint );

		if ( $status >= 400 ) {
			self::append( self::CALLS_PREFIX . $id, $row, self::CALLS_KEEP );
			return;
		}

		$ok   = self::read( self::OK_PREFIX . $id );
		$key  = $method . ' ' . $template;
		$last = $ok[ $key ] ?? null;

		// A success older than the newest failure is written at once, so the
		// newest call shown is not a failure that has since recovered.
		$fails       = self::read( self::CALLS_PREFIX . $id );
		$newest_fail = $fails ? (int) end( $fails )[0] : 0;

		if ( is_array( $last ) && (int) $last[3] === $status && (int) $last[0] > time() - self::OK_EVERY && (int) $last[0] > $newest_fail ) {
			return;
		}

		$ok[ $key ] = $row;
		update_option( self::OK_PREFIX . $id, $ok, false );
	}

	/**
	 * Last successful call of each request, newest first.
	 *
	 * @param string $id Connector id.
	 * @return array[]
	 */
	public static function successes( string $id ): array {
		$rows = array_values( self::read( self::OK_PREFIX . $id ) );

		usort(
			$rows,
			static function ( $a, $b ) {
				return (int) $b[0] <=> (int) $a[0];
			}
		);

		return $rows;
	}

	/**
	 * The newest call, successful or not, or null.
	 *
	 * @param string $id Connector id.
	 * @return array|null
	 */
	public static function last( string $id ) {
		$ok   = self::successes( $id )[0] ?? null;
		$fail = self::calls( $id )[0] ?? null;

		if ( null === $ok || ( null !== $fail && (int) $fail[0] >= (int) $ok[0] ) ) {
			return $fail;
		}

		return $ok;
	}

	/**
	 * Logs written when every call was kept one by one: keep the last success
	 * of each request, and only the failures in the list. Safe to repeat.
	 */
	public static function split_old(): void {
		foreach ( array_keys( (array) get_option( Connectors::OPTION, array() ) ) as $id ) {
			$rows = self::read( self::CALLS_PREFIX . $id );
			$ok   = self::read( self::OK_PREFIX . $id );
			$fail = array();

			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || count( $row ) < 7 ) {
					continue;
				}

				if ( (int) $row[3] >= 400 ) {
					$fail[] = $row;
					continue;
				}

				$key = $row[1] . ' ' . $row[2];

				if ( ! isset( $ok[ $key ] ) || (int) $ok[ $key ][0] <= (int) $row[0] ) {
					$ok[ $key ] = $row;
				}
			}

			if ( count( $fail ) !== count( $rows ) ) {
				update_option( self::CALLS_PREFIX . $id, $fail, false );
				update_option( self::OK_PREFIX . $id, $ok, false );
			}
		}
	}

	/**
	 * Record a webhook delivery that did not arrive:
	 * [time, event id, event type, HTTP status or error kind, attempt, next try or 0].
	 *
	 * @param string     $id       Connector id.
	 * @param string     $event_id Event id.
	 * @param string     $type     Event type.
	 * @param int|string $result   HTTP status, or an error kind such as `network`.
	 * @param int        $attempt  Which attempt this was, from 1.
	 * @param int        $next     When the next attempt is due, or 0 when there is none.
	 */
	public static function failure( string $id, string $event_id, string $type, $result, int $attempt, int $next ): void {
		self::append( self::FAILURES_PREFIX . $id, array( time(), $event_id, $type, $result, $attempt, $next ), self::FAILURES_KEEP );
	}

	/**
	 * Failed calls, newest first.
	 *
	 * @param string $id Connector id.
	 * @return array[]
	 */
	public static function calls( string $id ): array {
		return array_reverse( self::read( self::CALLS_PREFIX . $id ) );
	}

	/**
	 * Newest first.
	 *
	 * @param string $id Connector id.
	 * @return array[]
	 */
	public static function failures( string $id ): array {
		return array_reverse( self::read( self::FAILURES_PREFIX . $id ) );
	}

	/**
	 * @param string $id Connector id.
	 */
	public static function forget( string $id ): void {
		delete_option( self::CALLS_PREFIX . $id );
		delete_option( self::OK_PREFIX . $id );
		delete_option( self::FAILURES_PREFIX . $id );
	}

	/**
	 * Turn a registered route pattern into a readable template:
	 * `/mofoline/v1/links/by-user/(?P<wp_user_id>\d+)` becomes `/links/by-user/{wp_user_id}`.
	 *
	 * @param string $pattern Registered route.
	 * @param string $rest_ns REST namespace to strip.
	 */
	public static function template( string $pattern, string $rest_ns ): string {
		$template = (string) preg_replace( '#\(\?P<([a-z0-9_]+)>[^)]*\)#i', '{$1}', $pattern );
		$prefix   = '/' . $rest_ns;

		if ( 0 === strpos( $template, $prefix ) ) {
			$template = substr( $template, strlen( $prefix ) );
		}

		return '' === $template ? '/' : $template;
	}

	/**
	 * @param string $option Option name.
	 * @return array[]
	 */
	private static function read( string $option ): array {
		$rows = get_option( $option, array() );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param string $option Option name.
	 * @param array  $row    Entry.
	 * @param int    $keep   How many to keep.
	 */
	private static function append( string $option, array $row, int $keep ): void {
		$rows   = self::read( $option );
		$rows[] = $row;

		if ( count( $rows ) > $keep ) {
			$rows = array_slice( $rows, -$keep );
		}

		update_option( $option, $rows, false );
	}
}
