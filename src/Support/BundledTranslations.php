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
 * from translate.wordpress.org (wp-content/languages/plugins/) comes first;
 * the bundled copy fills in the strings the pack does not have, and is used
 * whole when there is no pack. PHP strings (.mo) and script strings (.json)
 * alike.
 */
final class BundledTranslations {

	const DOMAIN = 'moksa-for-line';

	/**
	 * Set while this class loads files itself, so its own loads pass through.
	 *
	 * @var bool
	 */
	private static $loading = false;

	/**
	 * Hook in. Runs before any string of the plugin is translated.
	 */
	public static function init(): void {
		add_filter( 'lang_dir_for_domain', array( self::class, 'lang_dir' ), 10, 3 );
		add_filter( 'override_load_textdomain', array( self::class, 'load_with_fallback' ), 10, 4 );
		add_filter( 'load_script_translation_file', array( self::class, 'script_file' ), 10, 3 );
		add_filter( 'load_script_translations', array( self::class, 'script_with_fallback' ), 10, 4 );
	}

	/**
	 * The bundled translations folder, with a trailing slash.
	 */
	public static function dir(): string {
		return trailingslashit( MOFOLINE_DIR . 'languages' );
	}

	/**
	 * When WordPress loads a language-pack file for this plugin, load it and
	 * then the bundled one. With several files in one domain the first one
	 * loaded answers first, so the pack's wording wins and the bundled copy
	 * covers what the pack has not translated yet.
	 *
	 * @param bool        $override Whether something else already loaded it.
	 * @param string      $domain   Text domain.
	 * @param string      $mofile   File WordPress is about to load.
	 * @param string|null $locale   Locale.
	 */
	public static function load_with_fallback( $override, $domain, $mofile, $locale = null ): bool {
		if ( $override || self::$loading || self::DOMAIN !== $domain || ! is_string( $mofile ) ) {
			return (bool) $override;
		}

		$locale  = is_string( $locale ) && '' !== $locale ? $locale : determine_locale();
		$bundled = self::bundled_file( $locale );

		if ( null === $bundled || str_starts_with( wp_normalize_path( $mofile ), wp_normalize_path( self::dir() ) ) ) {
			return false;
		}

		global $wp_textdomain_registry;

		self::$loading = true;
		$official      = load_textdomain( $domain, $mofile, $locale );

		// Each load records its folder as the domain's language folder, and
		// scripts look for their JSON there first. The folder WordPress
		// recorded for the language pack is kept and put back once the
		// bundled copy has loaded, so the pack's script strings come first
		// as well.
		$official_dir  = $official ? $wp_textdomain_registry->get( $domain, $locale ) : false;
		$own           = load_textdomain( $domain, $bundled, $locale );
		self::$loading = false;

		if ( is_string( $official_dir ) && '' !== $official_dir ) {
			$wp_textdomain_registry->set( $domain, $locale, $official_dir );
		}

		return $official || $own;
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
		if ( self::DOMAIN !== $domain || false !== $path || ! is_string( $locale ) ) {
			return $path;
		}

		return null !== self::bundled_file( $locale ) ? self::dir() : $path;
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

	/**
	 * A script's strings from a language pack, with the bundled copy filling
	 * in the strings the pack does not have. The pack's wording wins.
	 *
	 * @param string|false $translations JSON WordPress read.
	 * @param string       $file         File it was read from.
	 * @param string       $handle       Script handle.
	 * @param string       $domain       Text domain.
	 * @return string|false
	 */
	public static function script_with_fallback( $translations, $file, $handle, $domain ) {
		unset( $handle );

		if ( self::DOMAIN !== $domain || ! is_string( $translations ) || ! is_string( $file ) ) {
			return $translations;
		}

		$bundled_file = self::dir() . basename( $file );

		if ( wp_normalize_path( $bundled_file ) === wp_normalize_path( $file ) || ! is_readable( $bundled_file ) ) {
			return $translations;
		}

		$official = json_decode( $translations, true );
		$bundled  = wp_json_file_decode( $bundled_file, array( 'associative' => true ) );

		// A pack file that is there but empty or unreadable -- a download cut
		// short, say -- would leave every string in English; the bundled copy
		// is used instead.
		if ( ! is_array( $official ) ) {
			$raw = is_array( $bundled ) ? wp_json_encode( $bundled, JSON_UNESCAPED_UNICODE ) : false;

			return is_string( $raw ) ? $raw : $translations;
		}

		// Strings sit under "messages" or under the domain name, depending on
		// the tool that wrote the file.
		$key    = isset( $official['locale_data'][ $domain ] ) ? $domain : 'messages';
		$theirs = $official['locale_data'][ $key ] ?? null;
		$ours   = is_array( $bundled ) ? ( $bundled['locale_data'][ $domain ] ?? $bundled['locale_data']['messages'] ?? null ) : null;

		if ( ! is_array( $theirs ) || ! is_array( $ours ) ) {
			return $translations;
		}

		$official['locale_data'][ $key ] = $theirs + $ours;

		$merged = wp_json_encode( $official, JSON_UNESCAPED_UNICODE );

		return is_string( $merged ) ? $merged : $translations;
	}

	/**
	 * The bundled .mo for a locale, or null when the plugin has none.
	 *
	 * @param string $locale Locale.
	 */
	private static function bundled_file( string $locale ): ?string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $locale ) ) {
			return null;
		}

		$base = self::dir() . self::DOMAIN . '-' . $locale;

		return ( is_readable( $base . '.l10n.php' ) || is_readable( $base . '.mo' ) ) ? $base . '.mo' : null;
	}
}
