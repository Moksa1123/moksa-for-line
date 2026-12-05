<?php
/**
 * What each connector did recently: its last calls, and separately its last
 * webhook failures, so a busy connector never pushes its failures out.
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

	const CALLS_PREFIX    = 'mofoline_connector_calls_';
	const FAILURES_PREFIX = 'mofoline_connector_failures_';

	const CALLS_KEEP    = 200;
	const FAILURES_KEEP = 50;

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
		self::append( self::CALLS_PREFIX . $id, array( time(), $method, $template, $status, $code, $ms, $hint ), self::CALLS_KEEP );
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
	 * Newest first.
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
