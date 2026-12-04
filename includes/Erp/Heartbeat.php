<?php
/**
 * WordPress-Heartbeat auf ERP-Seiten auf 60 Sekunden.
 *
 * Der Heartbeat ist eine Hintergrundabfrage von WordPress an admin-ajax.php;
 * jede davon startet auf dem Webspace WordPress mit allen Plugins und belegt
 * einen der knappen PHP-Prozesse. Auf den Seiten des Plugins (auch in den
 * Rahmen der ERP-Oberfläche) fragt er deshalb seit 0.111.0 höchstens jede
 * Minute. Was das ERP selbst nachlädt, regelt `poll()` in assets/erp/erp.js.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Heartbeat-Takt.
 */
class Heartbeat {

	/**
	 * Abstand in Sekunden.
	 */
	const INTERVAL = 60;

	/**
	 * Hook registrieren.
	 */
	public static function register() {
		add_filter( 'heartbeat_settings', array( self::class, 'settings' ) );
	}

	/**
	 * Gehört die Seite zum ERP? Reine Regel.
	 *
	 * @param string $page     Parameter page der Admin-Seite.
	 * @param bool   $embedded Läuft die Seite in einem Rahmen der ERP-Oberfläche?
	 * @param bool   $shell    Ist es die ERP-Oberfläche selbst?
	 * @return bool
	 */
	public static function is_erp_page( $page, $embedded = false, $shell = false ) {
		return (bool) $embedded || (bool) $shell || 1 === preg_match( '/^(lw16|lindenweg16)/', (string) $page );
	}

	/**
	 * Einstellungen des Heartbeats anpassen – reine Regel.
	 *
	 * @param mixed $settings Bisherige Einstellungen.
	 * @return array
	 */
	public static function slow( $settings ) {
		$settings                    = is_array( $settings ) ? $settings : array();
		$settings['interval']        = self::INTERVAL;
		$settings['minimalInterval'] = self::INTERVAL;

		return $settings;
	}

	/**
	 * Filter heartbeat_settings.
	 *
	 * @param mixed $settings Einstellungen.
	 * @return mixed
	 */
	public static function settings( $settings ) {
		// phpcs:ignore WordPress.Security.NonceVerification
		$page  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$shell = function_exists( 'get_query_var' ) && (bool) get_query_var( Shell::QUERY_VAR );

		return self::is_erp_page( $page, Shell::is_embedded(), $shell ) ? self::slow( $settings ) : $settings;
	}
}
