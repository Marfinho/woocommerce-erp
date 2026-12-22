<?php
/**
 * Lager-Etiketten (Artikel, Lagerplätze) direkt an den Etikettendrucker.
 *
 * Gleicher Weg wie Spulen- und Produktetiketten: Der Auftrag kommt in die
 * Druck-Warteschlange, der Pi „haster-print“ holt ihn ab. Je Etikett ein
 * Auftrag, weil der Drucker je Auftrag eine Seite nimmt.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Betrieb\LabelPdf;
use Lindenweg16\Modules\Betrieb\LabelSheet;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrintQueueService;

/**
 * Druckt Lager-Etiketten über die Warteschlange.
 */
class LabelPrint {

	/**
	 * Höchstzahl Etiketten je Aufruf.
	 */
	const MAX = 100;

	/**
	 * Etiketten wählen – reine Auswahl, kein PDF.
	 *
	 * @param array  $labels Alle Etiketten einer Sorte.
	 * @param string $code   Leer = alle, sonst nur dieses Etikett.
	 * @return array
	 */
	public static function filter( array $labels, $code ) {
		if ( '' === $code ) {
			return array_values( $labels );
		}

		return array_values(
			array_filter(
				$labels,
				static function ( $label ) use ( $code ) {
					return isset( $label['code'] ) && (string) $label['code'] === $code;
				}
			)
		);
	}

	/**
	 * Etiketten drucken.
	 *
	 * @param string $was  „articles“ oder „bins“.
	 * @param string $code Einzelnes Etikett (Artikelnummer bzw. Platzcode) oder leer für alle aktiven.
	 * @return array {ok, message}
	 */
	public static function print_labels( $was, $code = '' ) {
		$settings = Workflow::settings();

		if ( '' === $settings['label_printer'] ) {
			return array( 'ok' => false, 'message' => __( 'Kein Etikettendrucker eingestellt – es wurde nichts gedruckt.', 'lindenweg16' ) );
		}

		if ( 'articles' === $was ) {
			$all = LabelPdf::article_labels( true );
		} elseif ( 'bins' === $was ) {
			$all = LabelPdf::bin_labels( true );
		} else {
			return array( 'ok' => false, 'message' => __( 'Unbekannte Etikettensorte.', 'lindenweg16' ) );
		}

		$labels = self::filter( $all, sanitize_text_field( $code ) );

		if ( ! $labels ) {
			return array( 'ok' => false, 'message' => __( 'Es gibt kein Etikett zu drucken.', 'lindenweg16' ) );
		}

		if ( count( $labels ) > self::MAX ) {
			/* translators: %d: Höchstzahl. */
			return array( 'ok' => false, 'message' => sprintf( __( 'Höchstens %d Etiketten auf einmal.', 'lindenweg16' ), self::MAX ) );
		}

		$format = $settings['label_roll'];
		$roll   = LabelSheet::roll( $format );
		$width  = LabelSheet::is_landscape( $roll ) ? (float) $roll['h'] : (float) $roll['w'];
		$height = LabelSheet::is_landscape( $roll ) ? (float) $roll['w'] : (float) $roll['h'];

		foreach ( $labels as $label ) {
			$pdf = LabelPdf::build_roll( array( $label ), $format );
			$job = $pdf ? PrintQueueService::enqueue_pdf_labels( $settings['label_printer'], $pdf->output(), 'article_bin_label', $width, $height, $format ) : 0;

			if ( ! $job ) {
				return array( 'ok' => false, 'message' => __( 'Der Druckjob konnte nicht angelegt werden – ist der Etikettendrucker richtig eingestellt?', 'lindenweg16' ) );
			}
		}

		$n = count( $labels );

		/* translators: %d: Anzahl Etiketten. */
		return array( 'ok' => true, 'message' => sprintf( _n( '%d Etikett geht an den Drucker.', '%d Etiketten gehen an den Drucker.', $n, 'lindenweg16' ), $n ) );
	}
}
