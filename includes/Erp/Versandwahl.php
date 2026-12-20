<?php
/**
 * Versandart, Karton und Gewicht eines Auftrags – reine Regeln (E11).
 *
 * Einstellungen (Texte, je Zeile ein Eintrag):
 * - Versandart je Land: `AT=V54EPAK`
 * - Kartons: `Name;Länge;Breite;Höhe;Leergewicht g;max. Inhalt g` (Maße in mm)
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Vorschläge, die der Mensch beim „Versand vorbereiten“ ändern darf.
 */
class Versandwahl {

	/**
	 * Standard-Versandart je Land.
	 *
	 * @param string $text Einstellung.
	 * @return array Land => Produktschlüssel.
	 */
	public static function laender( $text ) {
		$out = array();

		foreach ( preg_split( '/\R/', (string) $text ) as $zeile ) {
			if ( preg_match( '/^\s*([A-Za-z]{2})\s*=\s*([A-Za-z0-9]+)\s*$/', $zeile, $m ) ) {
				$out[ strtoupper( $m[1] ) ] = strtoupper( $m[2] );
			}
		}

		return $out;
	}

	/**
	 * Versandart: Einstellung je Land, sonst leer (dann entscheidet DhlProduct).
	 *
	 * @param string $land Zielland.
	 * @param string $text Einstellung.
	 * @return string
	 */
	public static function versandart( $land, $text ) {
		$map = self::laender( $text );

		return $map[ strtoupper( trim( (string) $land ) ) ] ?? '';
	}

	/**
	 * Kartons aus der Einstellung, aufsteigend nach Inhaltsgrenze.
	 *
	 * @param string $text Einstellung.
	 * @return array[] name, l, b, h (mm), leer_g, max_g.
	 */
	public static function kartons( $text ) {
		$out = array();

		foreach ( preg_split( '/\R/', (string) $text ) as $zeile ) {
			$p = array_map( 'trim', explode( ';', $zeile ) );

			if ( count( $p ) < 6 || '' === $p[0] || (float) $p[5] <= 0 ) {
				continue;
			}

			$out[] = array(
				'name'   => $p[0],
				'l'      => (int) $p[1],
				'b'      => (int) $p[2],
				'h'      => (int) $p[3],
				'leer_g' => (float) $p[4],
				'max_g'  => (float) $p[5],
			);
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return $a['max_g'] <=> $b['max_g'];
			}
		);

		return $out;
	}

	/**
	 * Kleinster Karton, in den der Inhalt dem Gewicht nach passt; sonst der größte.
	 *
	 * @param array $kartons  Aus kartons().
	 * @param float $inhalt_g Gewicht des Inhalts.
	 * @return array|null
	 */
	public static function karton( array $kartons, $inhalt_g ) {
		foreach ( $kartons as $k ) {
			if ( (float) $inhalt_g <= $k['max_g'] ) {
				return $k;
			}
		}

		return $kartons ? end( $kartons ) : null;
	}

	/**
	 * Karton nach Name.
	 *
	 * @param array  $kartons Aus kartons().
	 * @param string $name    Name.
	 * @return array|null
	 */
	public static function karton_nach_name( array $kartons, $name ) {
		foreach ( $kartons as $k ) {
			if ( 0 === strcasecmp( $k['name'], (string) $name ) ) {
				return $k;
			}
		}

		return null;
	}

	/**
	 * Gesamtgewicht: Inhalt plus Karton-Leergewicht, sonst plus Zuschlag aus den Einstellungen.
	 *
	 * @param float      $inhalt_g  Inhalt.
	 * @param array|null $karton    Karton.
	 * @param float      $zuschlag  Verpackungszuschlag.
	 * @return float
	 */
	public static function gewicht( $inhalt_g, $karton, $zuschlag ) {
		return (float) $inhalt_g + ( $karton ? (float) $karton['leer_g'] : (float) $zuschlag );
	}

	/**
	 * Wie ein Ergebnis von DhlShipping::create_label() den Auftrag zeichnet.
	 *
	 * @param array $ergebnis {ok, status, message}.
	 * @return array {label_fehler: string|null} – null = unverändert, '' = löschen.
	 */
	public static function label_wirkung( array $ergebnis ) {
		if ( ! empty( $ergebnis['ok'] ) ) {
			return array( 'label_fehler' => '' );
		}

		$status = (string) ( $ergebnis['status'] ?? 'fehler' );

		// Unklar und gesperrt stehen in der Label-Tabelle, nicht als Fehlertext.
		if ( in_array( $status, array( 'unklar', 'gesperrt' ), true ) ) {
			return array( 'label_fehler' => null );
		}

		return array( 'label_fehler' => substr( (string) ( $ergebnis['message'] ?? '' ), 0, 250 ) );
	}
}
