<?php
/**
 * Translations shipped with the plugin.
 *
 * @package Mofoline
 */

namespace Mofoline\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin carries its own translations in languages/. A language pack
 * from translate.wordpress.org (wp-content/languages/plugins/), when the
 * site has one, is used instead; the bundled copy only fills in where there
 * is none. PHP strings (.mo) and script strings (.json) alike.
 */
final class BundledTranslations {

	const DOMAIN = 'moksa-for-line';

	/**
	 * Hook in. Runs before any string of the plugin is translated.
	 */
	public static function init(): void {
		add_filter( 'lang_dir_for_domain', array( self::class, 'lang_dir' ), 10, 3 );
		add_filter( 'load_script_translation_file', array( self::class, 'script_file' ), 10, 3 );
	}

	/**
	 * The bundled translations folder, with a trailing slash.
	 */
	public static function dir(): string {
		return trailingslashit( MOFOLINE_DIR . 'languages' );
	}

	/**
	 * Where WordPress looks for this plugin's translations. It passes the
	 * language-pack folder when that holds a file for the locale, and false
	 * otherwise; only then is the bundled folder offered.
	 *
	 * @param string|false $path   Folder found so far.
	 * @param string       $domain Text domain.
	 * @param string       $locale Locale.
	 * @return string|false
	 */
	public static function lang_dir( $path, $domain, $locale ) {
		if ( self::DOMAIN !== $domain || false !== $path ) {
			return $path;
		}

		$base = self::dir() . self::DOMAIN . '-' . $locale;

		if ( is_readable( $base . '.l10n.php' ) || is_readable( $base . '.mo' ) ) {
			return self::dir();
		}

		return $path;
	}

	/**
	 * The JSON a script's strings are read from. Scripts are registered
	 * without a folder, so WordPress looks in the language-pack folder; when
	 * that file is missing, the same file name in the bundled folder is used.
	 *
	 * @param string|false $file   File WordPress is about to read.
	 * @param string       $handle Script handle.
	 * @param string       $domain Text domain.
	 * @return string|false
	 */
	public static function script_file( $file, $handle, $domain ) {
		unset( $handle );

		if ( self::DOMAIN !== $domain || ! is_string( $file ) || '' === $file || is_readable( $file ) ) {
			return $file;
		}

		$bundled = self::dir() . basename( $file );

		return is_readable( $bundled ) ? $bundled : $file;
	}
}
