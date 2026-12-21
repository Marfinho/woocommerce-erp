<?php
/**
 * Belegauswahl und Belegliste für das EÜR-PDF (reine Logik, testbar).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Accounting;

defined( 'ABSPATH' ) || exit;

/**
 * Wählt die Belege, die in der EÜR zählen, und plant die Anlagen.
 */
class EuerPdfBelege {

	/**
	 * Belege, die in der EÜR zählen: festgeschrieben, nicht storniert, kein Storno-Beleg.
	 * Sortiert nach Datum und Nummer aufsteigend.
	 *
	 * @param array $belege Zeilen aus BelegRepository.
	 * @return array
	 */
	public static function auswahl( array $belege ) {
		$out = array();
		foreach ( $belege as $b ) {
			if ( (int) $b->festgeschrieben !== 1 || (int) $b->storniert === 1 || 'storno' === $b->quelle ) {
				continue;
			}
			$out[] = $b;
		}
		usort(
			$out,
			function ( $a, $b ) {
				return strcmp( $a->datum . sprintf( '%010d', $a->id ), $b->datum . sprintf( '%010d', $b->id ) );
			}
		);
		return $out;
	}

	/**
	 * Anlagen planen.
	 *
	 * @param array    $belege  Ausgewählte Belege.
	 * @param callable $pruefer Prüft den Dateinamen, liefert {ok, typ, seiten, grund}; Pfad-Auflösung inklusive.
	 * @return array {zeilen: [ {beleg, status, anlage, seiten, grund} ], anlagen: [ {file, typ, titel} ]}
	 */
	public static function plan( array $belege, callable $pruefer ) {
		$zeilen  = array();
		$anlagen = array();
		foreach ( $belege as $b ) {
			$nr = $b->belegnummer ? $b->belegnummer : '#' . $b->id;
			if ( empty( $b->datei_pfad ) ) {
				$zeilen[] = array( 'beleg' => $b, 'nr' => $nr, 'status' => 'ohne_datei', 'anlage' => 0, 'seiten' => 0, 'grund' => '' );
				continue;
			}
			$p = $pruefer( $b->datei_pfad );
			if ( ! empty( $p['ok'] ) ) {
				$anlage_nr = count( $anlagen ) + 1;
				$anlagen[] = array(
					'file'  => $p['file'],
					'typ'   => $p['typ'],
					'titel' => 'Anlage ' . $anlage_nr . ' – ' . $nr . ' – ' . $b->datum . ' – ' . $b->haendler,
				);
				$zeilen[]  = array( 'beleg' => $b, 'nr' => $nr, 'status' => 'angehaengt', 'anlage' => $anlage_nr, 'seiten' => (int) $p['seiten'], 'grund' => '' );
			} else {
				$zeilen[] = array( 'beleg' => $b, 'nr' => $nr, 'status' => 'nicht_einbettbar', 'anlage' => 0, 'seiten' => 0, 'grund' => (string) $p['grund'] );
			}
		}
		return array( 'zeilen' => $zeilen, 'anlagen' => $anlagen );
	}
}
