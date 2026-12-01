<?php
/**
 * Behälter-Etiketten für den Lager-Hub.
 *
 * Format DK-11201 (29 × 90 mm, quer beschriftet), gerendert mit dem
 * vorhandenen PDF- und QR-Code-Werkzeug des Moduls Betrieb:
 *
 * - links der QR-Code, 22 × 22 mm, Inhalt nur die Behälter-ID,
 *   Fehlerkorrektur M, 2 mm Ruhezone rundum;
 * - rechts die ID groß, darunter Artikelname, SKU bzw. zweite Zeile.
 *
 * Alle Etiketten eines Aufrufs werden ein mehrseitiges PDF und genau ein
 * Job in der Druckwarteschlange (source = lager_label).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Pdf;
use Lindenweg16\Erp\Workflow;
use Lindenweg16\Modules\Betrieb\LabelSheet;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrintQueueService;
use Lindenweg16\Modules\Betrieb\QrCode;

/**
 * Baut und verschickt die Etiketten.
 */
class Etiketten {

	/**
	 * Höchstzahl je Aufruf.
	 */
	const MAX = 50;

	/**
	 * Maße in mm.
	 */
	const BREITE   = 90.0;
	const HOEHE    = 29.0;
	const QR       = 22.0;
	const RUHEZONE = 2.0;

	/**
	 * Rollenformat.
	 */
	const ROLLE = 'dk11201';

	/**
	 * Eingaben prüfen – reine Regel.
	 *
	 * @param mixed $roh Liste aus dem Request.
	 * @return array {ok, grund?, etiketten?}
	 */
	public static function pruefen( $roh ) {
		if ( ! is_array( $roh ) || ! $roh ) {
			return array( 'ok' => false, 'grund' => 'keine_etiketten' );
		}
		if ( count( $roh ) > self::MAX ) {
			return array( 'ok' => false, 'grund' => 'zu_viele' );
		}

		$out = array();
		foreach ( $roh as $e ) {
			$id = is_array( $e ) && isset( $e['behaelter_id'] ) && is_scalar( $e['behaelter_id'] ) ? Regeln::text( (string) $e['behaelter_id'] ) : '';
			if ( '' === $id || strlen( $id ) > 64 ) {
				return array( 'ok' => false, 'grund' => 'behaelter_id_ungueltig' );
			}
			$out[] = array(
				'behaelter_id' => $id,
				'artikel_sku'  => isset( $e['artikel_sku'] ) && is_scalar( $e['artikel_sku'] ) ? substr( Regeln::text( (string) $e['artikel_sku'] ), 0, 64 ) : '',
				'artikel_name' => isset( $e['artikel_name'] ) && is_scalar( $e['artikel_name'] ) ? substr( Regeln::text( (string) $e['artikel_name'] ), 0, 120 ) : '',
				'zeile2'       => isset( $e['zeile2'] ) && is_scalar( $e['zeile2'] ) ? substr( Regeln::text( (string) $e['zeile2'] ), 0, 120 ) : '',
			);
		}

		return array( 'ok' => true, 'etiketten' => $out );
	}

	/**
	 * Lage des QR-Codes – reine Regel, in mm in der gedrehten Seite.
	 *
	 * Der Code sitzt senkrecht mittig; links bleibt mindestens die
	 * Ruhezone plus der unbedruckbare Rand des Druckkopfs.
	 *
	 * @param int $module Module je Seite des Codes.
	 * @return array {x, y, size, module}
	 */
	public static function qr_lage( $module ) {
		$y = ( self::HOEHE - self::QR ) / 2;

		return array(
			'x'      => max( $y, self::RUHEZONE + LabelSheet::UNPRINTABLE_EDGE_MM ),
			'y'      => $y,
			'size'   => self::QR,
			'module' => self::QR / max( 1, (int) $module ),
		);
	}

	/**
	 * PDF bauen.
	 *
	 * @param array $etiketten Geprüfte Etiketten.
	 * @return Pdf
	 */
	public static function pdf( array $etiketten ) {
		$mm  = LabelSheet::MM;
		$pdf = new Pdf( self::HOEHE * $mm, self::BREITE * $mm, 0 );

		foreach ( array_values( $etiketten ) as $i => $e ) {
			if ( $i ) {
				$pdf->add_page();
			}

			$pdf->begin_quarter_turn();

			// Inhalt nur die Behälter-ID, Fehlerkorrektur M.
			$matrix = QrCode::matrix( $e['behaelter_id'], 'M' );
			$lage   = self::qr_lage( count( $matrix ) );

			$pdf->set_color( '#000000' );
			foreach ( LabelSheet::runs( $matrix ) as $run ) {
				$pdf->rect(
					( $lage['x'] + $run['col'] * $lage['module'] ) * $mm,
					( $lage['y'] + $run['row'] * $lage['module'] ) * $mm,
					$run['length'] * $lage['module'] * $mm,
					$lage['module'] * $mm
				);
			}

			$x      = ( $lage['x'] + self::QR + 3.0 ) * $mm;
			$breite = ( self::BREITE - LabelSheet::UNPRINTABLE_EDGE_MM ) * $mm - $x;
			$zeilen = array_values(
				array_filter(
					array( $e['artikel_name'], '' !== $e['artikel_sku'] ? 'SKU ' . $e['artikel_sku'] : '', $e['zeile2'] ),
					'strlen'
				)
			);

			$pdf->text_xy( LabelSheet::shorten( $e['behaelter_id'], (int) ( $breite / ( 16 * 0.56 ) ) ), $x, 3.5 * $mm, 16, true );

			$pdf->set_color( '#3A434D' );
			foreach ( array_slice( $zeilen, 0, 3 ) as $n => $zeile ) {
				$pdf->text_xy( LabelSheet::shorten( $zeile, (int) ( $breite / ( 8 * 0.5 ) ) ), $x, ( 12.0 + $n * 4.2 ) * $mm, 8 );
			}

			$pdf->end_quarter_turn();
		}

		return $pdf;
	}

	/**
	 * Etiketten als einen Druckjob einreihen.
	 *
	 * @param array  $etiketten Geprüfte Etiketten.
	 * @param string $drucker   Drucker-ID oder leer (Etikettendrucker aus dem Workflow).
	 * @return array {ok, job_id?, grund?}
	 */
	public static function drucken( array $etiketten, $drucker = '' ) {
		$drucker = '' !== (string) $drucker ? sanitize_key( (string) $drucker ) : (string) Workflow::settings()['label_printer'];

		if ( '' === $drucker ) {
			return array( 'ok' => false, 'grund' => 'kein_drucker' );
		}

		$pdf = self::pdf( $etiketten );
		$job = PrintQueueService::enqueue_pdf_labels( $drucker, $pdf->output(), 'lager_label', self::BREITE, self::HOEHE, LabelSheet::roll( self::ROLLE )['label'] );

		if ( ! $job ) {
			return array( 'ok' => false, 'grund' => 'druckjob_fehlgeschlagen' );
		}

		return array( 'ok' => true, 'job_id' => (int) $job );
	}
}
