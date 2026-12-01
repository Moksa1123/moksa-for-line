<?php
/**
 * zip-dir.php <source-dir> <zip-path> <root-prefix>
 *
 * Recursively zip <source-dir>'s contents into <zip-path>, placing every entry under
 * <root-prefix>/ so the archive's top folder == the plugin slug. Used by build.sh
 * because php.exe handles the long Windows stage paths natively, unlike a Git-Bash →
 * PowerShell Compress-Archive call (quoting / path translation is unreliable there).
 */

declare( strict_types=1 );

$src    = $argv[1] ?? '';
$zip_to = $argv[2] ?? '';
$prefix = $argv[3] ?? '';

if ( '' === $src || '' === $zip_to || '' === $prefix || ! is_dir( $src ) ) {
	fwrite( STDERR, "usage: zip-dir.php <source-dir> <zip-path> <root-prefix>\n" );
	exit( 2 );
}

if ( file_exists( $zip_to ) ) {
	unlink( $zip_to );
}

$zip = new ZipArchive();
if ( true !== $zip->open( $zip_to, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	fwrite( STDERR, "cannot open zip for writing: {$zip_to}\n" );
	exit( 1 );
}

// Reproducible output: entries in sorted order, one fixed timestamp (SOURCE_DATE_EPOCH, normally
// the last commit time) and fixed permissions, so the same source always gives the same bytes.
$epoch = (int) ( getenv( 'SOURCE_DATE_EPOCH' ) ?: 0 );
if ( $epoch <= 0 ) {
	fwrite( STDERR, "SOURCE_DATE_EPOCH is not set\n" );
	exit( 2 );
}

$base    = rtrim( str_replace( '\\', '/', realpath( $src ) ), '/' );
$entries = array();
$it      = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::SELF_FIRST
);
foreach ( $it as $item ) {
	$path             = str_replace( '\\', '/', $item->getPathname() );
	$rel              = ltrim( substr( $path, strlen( $base ) ), '/' );
	$entries[ $rel ]  = $item->isDir() ? null : $item->getPathname();
}
ksort( $entries, SORT_STRING );

$count = 0;
foreach ( $entries as $rel => $file ) {
	$local = $prefix . '/' . $rel;
	if ( null === $file ) {
		$local .= '/';
		$zip->addEmptyDir( $local );
		$zip->setExternalAttributesName( $local, ZipArchive::OPSYS_UNIX, ( 040755 << 16 ) );
	} else {
		$zip->addFromString( $local, (string) file_get_contents( $file ) );
		$zip->setExternalAttributesName( $local, ZipArchive::OPSYS_UNIX, ( 0100644 << 16 ) );
		$zip->setCompressionName( $local, ZipArchive::CM_DEFLATE, 9 );
		++$count;
	}
	$zip->setMtimeName( $local, $epoch );
}
$zip->close();
echo "zipped {$count} files → {$zip_to}\n";
