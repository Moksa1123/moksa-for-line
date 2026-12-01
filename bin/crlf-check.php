<?php
/**
 * Lists files under a folder that contain a CR byte (CRLF line endings), skipping vendor/
 * (composer generates it during the build) and the binary .mo / images.
 *
 * Usage: php bin/crlf-check.php <dir>
 * Exit 0 = none found, 1 = found (paths printed relative to <dir>), 2 = bad usage.
 *
 * Done in PHP because Git-for-Windows grep is unreliable at matching a lone CR.
 *
 * @package Mofoline
 */

if ( PHP_SAPI !== 'cli' || $argc < 2 || ! is_dir( $argv[1] ) ) {
	fwrite( STDERR, "usage: php crlf-check.php <dir>\n" );
	exit( 2 );
}

$base  = rtrim( str_replace( '\\', '/', realpath( $argv[1] ) ), '/' );
$skip  = array( 'mo', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'zip', 'gz' );
$found = array();
$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $item ) {
	$rel = ltrim( substr( str_replace( '\\', '/', $item->getPathname() ), strlen( $base ) ), '/' );
	if ( 0 === strpos( $rel, 'vendor/' ) || in_array( strtolower( $item->getExtension() ), $skip, true ) ) {
		continue;
	}
	if ( false !== strpos( (string) file_get_contents( $item->getPathname() ), "\r" ) ) {
		$found[] = $rel;
	}
}
sort( $found );
foreach ( $found as $rel ) {
	echo '  ', $rel, "\n";
}
exit( $found ? 1 : 0 );
