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
	 * Anlagen planen. Jeder Beleg bekommt genau einen Verbleib:
	 * angehaengt (Anlage im PDF), im_zip (Original im ZIP), ohne_datei,
	 * fehlt (Datei nicht auf dem Server, leer) oder nicht_verfuegbar (zu groß fürs ZIP).
	 *
	 * @param array    $belege  Ausgewählte Belege.
	 * @param callable $pruefer Dateiname => Ergebnis von PdfMerge::vorbereiten() plus 'file' (Originalpfad).
	 * @return array {zeilen, anlagen: [ {teile, titel} ], zip: [ Name im ZIP => Pfad ]}
	 */
	public static function plan( array $belege, callable $pruefer ) {
		$zeilen    = array();
		$anlagen   = array();
		$zip       = array();
		$zip_summe = 0;
		foreach ( $belege as $b ) {
			$nr   = $b->belegnummer ? $b->belegnummer : '#' . $b->id;
			$zeile = array( 'beleg' => $b, 'nr' => $nr, 'status' => '', 'anlage' => 0, 'seiten' => 0, 'grund' => '', 'via' => '', 'zip_name' => '' );

			if ( empty( $b->datei_pfad ) ) {
				$zeile['status'] = 'ohne_datei';
				$zeilen[]        = $zeile;
				continue;
			}
			$p = $pruefer( $b->datei_pfad );

			if ( ! empty( $p['ok'] ) ) {
				$anlage_nr         = count( $anlagen ) + 1;
				$anlagen[]         = array( 'teile' => $p['teile'], 'titel' => 'Anlage ' . $anlage_nr . ' – ' . $nr . ' – ' . $b->datum . ' – ' . $b->haendler );
				$zeile['status']   = 'angehaengt';
				$zeile['anlage']   = $anlage_nr;
				$zeile['seiten']   = (int) $p['seiten'];
				$zeile['via']      = (string) $p['via'];
				$zeilen[]          = $zeile;
				continue;
			}

			$zeile['grund'] = (string) $p['grund'];
			$groesse        = (int) $p['groesse'];
			if ( empty( $p['lesbar'] ) ) {
				$zeile['status'] = 'fehlt';
			} elseif ( $groesse > \Lindenweg16\Core\PdfMerge::MAX_ZIP_DATEI || $zip_summe + $groesse > \Lindenweg16\Core\PdfMerge::MAX_ZIP_GESAMT ) {
				$zeile['status'] = 'nicht_verfuegbar';
				$zeile['grund']  = trim( $zeile['grund'] . '; ' . 'auch fürs ZIP zu groß', '; ' );
			} else {
				$ext = strtolower( pathinfo( (string) $b->datei_pfad, PATHINFO_EXTENSION ) );
				$ext = preg_match( '/^[a-z0-9]{1,5}$/', $ext ) ? '.' . $ext : '';
				$name = 'belege-nicht-eingebettet/' . preg_replace( '/[^A-Za-z0-9._-]+/', '_', $nr ) . $ext;
				while ( isset( $zip[ $name ] ) ) {
					$name = preg_replace( '/(\.[a-z0-9]+)?$/', '_' . ( count( $zip ) + 1 ) . '$1', $name, 1 );
				}
				$zip[ $name ]       = $p['file'];
				$zip_summe         += $groesse;
				$zeile['status']    = 'im_zip';
				$zeile['zip_name']  = $name;
			}
			$zeilen[] = $zeile;
		}
		return array( 'zeilen' => $zeilen, 'anlagen' => $anlagen, 'zip' => $zip );
	}
}
