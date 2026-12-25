<?php
/**
 * Every admin page address written in the plugin names a page that exists.
 *
 *   php tests/page-slug-check.php [plugin folder]
 *
 * Reads the source only; no WordPress needed. The registered pages are taken
 * from the menu arrays in AdminModule and from ConnectorsAdmin::PAGE. Exits 1
 * when an address, a form's hidden "page" field, a query argument or a screen
 * id names anything else.
 *
 * @package Mofoline
 */

$root = rtrim( str_replace( '\\', '/', $argv[1] ?? dirname( __DIR__ ) ), '/' );
$main = (string) file_get_contents( $root . '/src/Admin/AdminModule.php' );

if ( ! preg_match( "/const SLUG\s*=\s*'([^']+)'/", $main, $m ) ) {
	fwrite( STDERR, "AdminModule::SLUG not found\n" );
	exit( 2 );
}

$slug = $m[1];

// Registered: array( self::SLUG . '-x', label, 'render_x' ) and the bare slug.
preg_match_all( "/array\( self::SLUG(?: \. '([^']+)')?, .*'render_\w+' \)/", $main, $m );
$known = array_map( static fn( $suffix ) => $slug . $suffix, $m[1] );

$connectors = (string) file_get_contents( $root . '/src/Integration/ConnectorsAdmin.php' );
if ( preg_match( "/const PAGE\s*=\s*AdminModule::SLUG \. '([^']+)'/", $connectors, $m ) ) {
	$known[] = $slug . $m[1];
}

$known = array_unique( $known );

if ( count( $known ) < 10 ) {
	fwrite( STDERR, 'Only ' . count( $known ) . " registered pages found; the menu code changed shape, update this check\n" );
	exit( 2 );
}

// Pages other plugins register that this one links to.
$foreign = array( 'wc-orders', 'wc-settings' );

$constant = '(?:self|AdminModule|\\\\?Mofoline\\\\Admin\\\\AdminModule)::SLUG';
$patterns = array(
	// page=literal, in PHP, HTML or JavaScript.
	'/[?&]page=([A-Za-z0-9_-]+)/'                                          => false,
	'/\$="page=([A-Za-z0-9_-]+)/'                                          => false,
	// 'page' => 'literal' and <input name="page" value="literal">.
	"/'page'\s*=>\s*'([^']+)'/"                                            => false,
	'/name="page"\s+value="([A-Za-z0-9_-]+)"/'                             => false,
	// The page part of a screen id.
	"/screen->id,\s*'([^']+)'/"                                            => false,
	// SLUG . '-suffix', with or without &tab=... after it.
	'/' . $constant . "\s*\.\s*'(-[a-z]+)/"                                => true,
);

$seen  = 0;
$wrong = array();
$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );

foreach ( $files as $file ) {
	$path = substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $root ) + 1 );

	if ( ! preg_match( '#^(?:src|views|assets)/.*\.(?:php|js)$#', $path ) ) {
		continue;
	}

	foreach ( file( $file->getPathname() ) as $n => $line ) {
		foreach ( $patterns as $pattern => $is_suffix ) {
			preg_match_all( $pattern, $line, $hits );

			foreach ( $hits[1] as $hit ) {
				$page = $is_suffix ? $slug . $hit : $hit;
				++$seen;

				if ( ! in_array( $page, $known, true ) && ! in_array( $page, $foreign, true ) ) {
					$wrong[] = $path . ':' . ( $n + 1 ) . '  ' . $page;
				}
			}
		}
	}
}

echo count( $known ) . " registered pages, {$seen} references checked\n";

foreach ( $wrong as $w ) {
	echo "NOT A PAGE  {$w}\n";
}

echo $wrong ? count( $wrong ) . " wrong\n" : "all good\n";
exit( $wrong ? 1 : 0 );
