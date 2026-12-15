<?php
/**
 * Standard-Zuständigkeiten im Kalender: welche Person welchen Bereich bekommt.
 *
 * Ein Bereich ist ein Schlüssel wie `druck:x1c_1` (Plattenwechsel an einem
 * Drucker), `wartung:3` (Wartung eines Geräts) oder `nachfassen` (Wiedervorlagen).
 * Ohne Eintrag sieht jede Person den Termin. Mit Eintrag sieht ihn nur die
 * zuständige Person. Reine Regeln ohne Datenbank.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Zuständigkeiten.
 */
class Duties {

	/**
	 * Name der Option.
	 */
	const OPTION = 'lw16_erp_calendar_duties';

	/**
	 * Eingabe bereinigen: nur bekannte Bereiche, nur bekannte Personen.
	 *
	 * @param mixed $input      Eingabe (Bereich => Person).
	 * @param array $areas      Erlaubte Bereichsschlüssel.
	 * @param int[] $people_ids Erlaubte Personen.
	 * @return array Bereich => Person (nur belegte).
	 */
	public static function clean( $input, array $areas, array $people_ids ) {
		$out = array();

		foreach ( is_array( $input ) ? $input : array() as $key => $user ) {
			$key  = (string) $key;
			$user = (int) $user;

			if ( $user > 0 && in_array( $key, $areas, true ) && in_array( $user, array_map( 'intval', $people_ids ), true ) ) {
				$out[ $key ] = $user;
			}
		}

		return $out;
	}

	/**
	 * Personen, die einen Termin dieses Bereichs sehen. Leer = alle.
	 *
	 * @param array  $map  Zuständigkeiten.
	 * @param string $area Bereichsschlüssel.
	 * @return int[]
	 */
	public static function users_for( array $map, $area ) {
		return isset( $map[ $area ] ) && (int) $map[ $area ] > 0 ? array( (int) $map[ $area ] ) : array();
	}

	/**
	 * Gespeicherte Zuständigkeiten lesen.
	 *
	 * @return array
	 */
	public static function all() {
		$raw = get_option( self::OPTION, array() );

		return is_array( $raw ) ? array_map( 'intval', $raw ) : array();
	}
}
