<?php
/**
 * Klartext zu den Fehlercodes der Bambu-Drucker.
 *
 * Der Drucker meldet einen numerischen print_error (z. B. 50364422). Als Hex
 * gelesen ist das die HMS-Nummer von Bambu (0300-8006). Der Text dazu kommt
 * aus der öffentlichen Fehlerliste von Bambu (auf Deutsch, einmal pro Woche
 * geholt und zwischengespeichert). Ohne Netz oder bei unbekanntem Code bleibt
 * ein verständlicher Hinweis mit Bereich und Nummer.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Bambu;

defined( 'ABSPATH' ) || exit;

/**
 * Fehlercode → Text.
 */
class BambuFehlertexte {

	const TRANSIENT = 'lw16_bambu_fehlertexte';
	const QUELLE    = 'https://e.bambulab.com/query.php?lang=de';

	/**
	 * Fest hinterlegte Texte (gelten auch ohne Netz).
	 *
	 * @return array ecode (8 Zeichen, hex, groß) => Text.
	 */
	public static function bekannt() {
		return array(
			'0300400C' => __( 'Der Druckauftrag wurde abgebrochen.', 'lindenweg16' ),
			'0500400E' => __( 'Der Druck wurde abgebrochen.', 'lindenweg16' ),
		);
	}

	/**
	 * Zahl aus „Fehlercode 50364422“ (oder nur der Zahl) lesen.
	 *
	 * @param string $roh Gespeicherter Fehlertext.
	 * @return int 0, wenn kein Code darin steht.
	 */
	public static function code_aus_text( $roh ) {
		return preg_match( '/^\s*(?:Fehlercode\s+)?(\d{5,10})\s*$/u', (string) $roh, $m ) ? (int) $m[1] : 0;
	}

	/**
	 * HMS-Schreibweise 0300-8006 (acht Hexstellen, nach vier Stellen ein Strich).
	 *
	 * @param int $code Fehlercode.
	 * @return string
	 */
	public static function hms( $code ) {
		$hex = sprintf( '%08X', (int) $code );
		return substr( $hex, 0, 4 ) . '-' . substr( $hex, 4 );
	}

	/**
	 * Bereich, in dem der Fehler liegt (vordere vier Hexstellen).
	 *
	 * @param int $code Fehlercode.
	 * @return string
	 */
	public static function bereich( $code ) {
		$map = array(
			'03' => __( 'Mechanik, Heizung oder Bewegung', 'lindenweg16' ),
			'05' => __( 'Druckablauf oder Steuerung', 'lindenweg16' ),
			'07' => __( 'AMS (Materialsystem)', 'lindenweg16' ),
			'08' => __( 'Düse oder Werkzeugkopf', 'lindenweg16' ),
			'0C' => __( 'Kamera oder Lidar', 'lindenweg16' ),
			'12' => __( 'AMS lite', 'lindenweg16' ),
		);
		$hi  = substr( sprintf( '%08X', (int) $code ), 0, 2 );
		return isset( $map[ $hi ] ) ? $map[ $hi ] : __( 'Drucker', 'lindenweg16' );
	}

	/**
	 * Text in der Fehlerliste von Bambu suchen. Die Liste ist verschachtelt;
	 * jeder Eintrag mit „ecode“ und „intro“ zählt, egal wie tief er liegt.
	 *
	 * @param mixed  $daten  Entschlüsselte Liste.
	 * @param string $ecode  Gesucht (8 Hexstellen).
	 * @return string Leer, wenn nicht gefunden.
	 */
	public static function in_liste( $daten, $ecode ) {
		if ( ! is_array( $daten ) ) {
			return '';
		}
		if ( isset( $daten['ecode'], $daten['intro'] ) && strtoupper( (string) $daten['ecode'] ) === $ecode ) {
			return trim( (string) $daten['intro'] );
		}
		foreach ( $daten as $teil ) {
			$fund = self::in_liste( $teil, $ecode );
			if ( '' !== $fund ) {
				return $fund;
			}
		}
		return '';
	}

	/**
	 * Fehlerliste von Bambu holen (eine Woche gemerkt, ein Fehlschlag eine Stunde).
	 *
	 * @return array
	 */
	protected static function liste() {
		$gemerkt = get_transient( self::TRANSIENT );
		if ( is_array( $gemerkt ) ) {
			return $gemerkt;
		}
		$antwort = wp_remote_get( self::QUELLE, array( 'timeout' => 4 ) );
		$daten   = ! is_wp_error( $antwort ) && 200 === (int) wp_remote_retrieve_response_code( $antwort )
			? json_decode( wp_remote_retrieve_body( $antwort ), true )
			: null;
		if ( is_array( $daten ) ) {
			set_transient( self::TRANSIENT, $daten, WEEK_IN_SECONDS );
			return $daten;
		}
		set_transient( self::TRANSIENT, array(), HOUR_IN_SECONDS );
		return array();
	}

	/**
	 * Verständlicher Text zu einem Fehlercode.
	 *
	 * @param int $code Fehlercode.
	 * @return string
	 */
	public static function text( $code ) {
		$ecode = sprintf( '%08X', (int) $code );
		$fest  = self::bekannt();
		if ( isset( $fest[ $ecode ] ) ) {
			return $fest[ $ecode ];
		}
		$fund = self::in_liste( self::liste(), $ecode );
		if ( '' !== $fund ) {
			return $fund;
		}
		/* translators: 1: Bereich, 2: Nummer wie 0300-8006 */
		return sprintf( __( 'Der Drucker meldet einen Fehler (%1$s), Nummer %2$s. Details am Display oder in der Bambu-Fehlersuche.', 'lindenweg16' ), self::bereich( $code ), self::hms( $code ) );
	}

	/**
	 * Gespeicherten Fehlertext für die Anzeige: Steht nur ein Code darin,
	 * kommt der Klartext; alles andere bleibt unverändert.
	 *
	 * @param string $roh Wert aus last_error.
	 * @return string
	 */
	public static function anzeige( $roh ) {
		$code = self::code_aus_text( $roh );
		return $code ? self::text( $code ) : (string) $roh;
	}
}
