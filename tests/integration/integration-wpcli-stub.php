<?php
/**
 * Stand-in for WP-CLI's output calls, for running a command inside a local
 * test request (never shipped).
 */

class G3CliExit extends Exception {}

class WP_CLI {
	public static $out = array();

	public static function log( $m ) {
		self::$out[] = 'log: ' . $m;
	}

	public static function warning( $m ) {
		self::$out[] = 'warning: ' . $m;
	}

	public static function success( $m ) {
		self::$out[] = 'success: ' . $m;
	}

	public static function error( $m ) {
		self::$out[] = 'error: ' . $m;
		throw new G3CliExit( $m );
	}
}
