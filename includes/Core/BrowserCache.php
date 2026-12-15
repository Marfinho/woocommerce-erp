<?php
/**
 * Browser-Cache und Kompression für statische Dateien.
 *
 * PageSpeed meldet „Effiziente Verweildauer im Cache verwenden“, wenn Schriften,
 * Bilder, CSS und JS ohne Ablaufzeit ausgeliefert werden. PHP kann das nicht
 * setzen, denn der Apache liefert diese Dateien selbst aus. Deshalb schreibt das
 * Plugin einen eigenen Block in die `.htaccess` im WordPress-Ordner (zwischen
 * den Marken `Lindenweg16 Browser-Cache`). Fehlen die Apache-Module, ignoriert
 * der Server den Block (`IfModule`).
 *
 * Der Block entsteht nur, wenn die `.htaccess` beschreibbar ist und keine andere
 * Regel (z. B. LiteSpeed Cache) schon `ExpiresByType` setzt. Er wird beim
 * Deaktivieren des Plugins wieder entfernt.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Schreibt und entfernt den Cache-Block.
 */
class BrowserCache {

	const MARKER = 'Lindenweg16 Browser-Cache';

	const OPTION_HASH = 'lw16_browsercache_hash';

	/**
	 * Die Regeln, Zeile für Zeile.
	 *
	 * @return string[]
	 */
	public static function rules() {
		return array(
			'<IfModule mod_expires.c>',
			'ExpiresActive On',
			'ExpiresByType font/woff2 "access plus 1 year"',
			'ExpiresByType font/woff "access plus 1 year"',
			'ExpiresByType image/jpeg "access plus 6 months"',
			'ExpiresByType image/png "access plus 6 months"',
			'ExpiresByType image/gif "access plus 6 months"',
			'ExpiresByType image/webp "access plus 6 months"',
			'ExpiresByType image/avif "access plus 6 months"',
			'ExpiresByType image/svg+xml "access plus 6 months"',
			'ExpiresByType image/x-icon "access plus 6 months"',
			'ExpiresByType text/css "access plus 1 month"',
			'ExpiresByType application/javascript "access plus 1 month"',
			'ExpiresByType text/javascript "access plus 1 month"',
			'</IfModule>',
			'<IfModule mod_deflate.c>',
			'<IfModule mod_filter.c>',
			'AddOutputFilterByType DEFLATE text/html text/css text/javascript application/javascript application/json image/svg+xml',
			'</IfModule>',
			'</IfModule>',
		);
	}

	/**
	 * Prüft, ob eine fremde Regel schon Ablaufzeiten setzt.
	 *
	 * @param string $htaccess Inhalt der .htaccess ohne unseren Block.
	 */
	public static function fremde_regeln_vorhanden( $htaccess ) {
		$ohne = preg_replace( '/# BEGIN ' . preg_quote( self::MARKER, '/' ) . '.*?# END ' . preg_quote( self::MARKER, '/' ) . '/s', '', (string) $htaccess );
		return (bool) preg_match( '/^\s*ExpiresByType\s/mi', (string) $ohne );
	}

	/**
	 * Pfad der .htaccess.
	 */
	protected static function datei() {
		return trailingslashit( ABSPATH ) . '.htaccess';
	}

	/**
	 * Block schreiben, wenn sich die Regeln geändert haben.
	 */
	public static function maybe_apply() {
		if ( ! apply_filters( 'lw16_browsercache_aktiv', true ) ) {
			if ( get_option( self::OPTION_HASH ) ) {
				self::remove();
			}
			return;
		}
		global $is_apache;
		if ( empty( $is_apache ) && ! ( function_exists( 'got_mod_rewrite' ) && got_mod_rewrite() ) ) {
			return;
		}
		$hash = md5( implode( "\n", self::rules() ) );
		if ( get_option( self::OPTION_HASH ) === $hash ) {
			return;
		}
		$datei = self::datei();
		if ( ! file_exists( $datei ) || ! wp_is_writable( $datei ) ) {
			return;
		}
		$inhalt = (string) file_get_contents( $datei ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( self::fremde_regeln_vorhanden( $inhalt ) ) {
			update_option( self::OPTION_HASH, 'fremd', false );
			return;
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		if ( ! insert_with_markers( $datei, self::MARKER, self::rules() ) ) {
			return;
		}
		// Sicherung: ExpiresActive braucht „AllowOverride Indexes“. Fehlt das,
		// antwortet der Server mit 500. Dann den Block sofort wieder entfernen.
		$antwort = wp_remote_get( home_url( '/' ), array( 'timeout' => 10, 'redirection' => 3 ) );
		if ( ! is_wp_error( $antwort ) && (int) wp_remote_retrieve_response_code( $antwort ) >= 500 ) {
			insert_with_markers( $datei, self::MARKER, array() );
			update_option( self::OPTION_HASH, 'fehler', false );
			return;
		}
		update_option( self::OPTION_HASH, $hash, false );
	}

	/**
	 * Block entfernen (Deaktivieren).
	 */
	public static function remove() {
		$datei = self::datei();
		if ( file_exists( $datei ) && wp_is_writable( $datei ) ) {
			if ( ! function_exists( 'insert_with_markers' ) ) {
				require_once ABSPATH . 'wp-admin/includes/misc.php';
			}
			insert_with_markers( $datei, self::MARKER, array() );
		}
		delete_option( self::OPTION_HASH );
	}
}
