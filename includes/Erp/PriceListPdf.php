<?php
/**
 * Preisliste eines Händlers als PDF (A4).
 *
 * Dieselben Daten wie die Ansicht im ERP (Verkauf::price_list_data()):
 * Grundpreise, Händlerrabatt, Staffel, Zahlungsziel und der Hinweis zur
 * Umsatzsteuer. Gebraucht zum Herunterladen, für den ERP-Drucker und als
 * Anhang der Mail.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

use Lindenweg16\Core\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * Baut die Preisliste.
 */
class PriceListPdf {

	/**
	 * Spalten der Tabelle – reine Regel.
	 *
	 * Grundpreis und „Ihr Preis“ erscheinen nur, wenn sie sich von der
	 * Spalte davor unterscheiden; sonst stünde dreimal dieselbe Zahl da.
	 *
	 * @param bool  $net_base Grundpreis ohne Umsatzsteuer.
	 * @param float $base_pct Händlerrabatt in Prozent.
	 * @return string[] Schlüssel aus uvp, list, price.
	 */
	public static function columns( $net_base, $base_pct ) {
		$cols = array( 'uvp' );

		if ( $net_base ) {
			$cols[] = 'list';
		}

		if ( (float) $base_pct > 0 || ! $net_base ) {
			$cols[] = 'price';
		}

		return $cols;
	}

	/**
	 * Prozent in deutscher Schreibweise.
	 *
	 * @param float $n Prozent.
	 * @return string
	 */
	protected static function pct( $n ) {
		return str_replace( '.', ',', (string) round( (float) $n, 1 ) ) . ' %';
	}

	/**
	 * PDF bauen.
	 *
	 * @param array $d Daten aus Verkauf::price_list_data().
	 * @return string PDF.
	 */
	public static function build( array $d ) {
		$pdf  = new Pdf();
		$c    = $d['contact'];
		$base = (float) $d['base_pct'];

		$facts = array(
			__( 'Stand', 'lindenweg16' )        => Kit::dmy( $d['date'] ),
			__( 'Händlerrabatt', 'lindenweg16' ) => $base > 0 ? self::pct( $base ) : '',
			__( 'Zahlungsziel', 'lindenweg16' )  => $d['days'] ? sprintf( /* translators: %d: Tage. */ __( '%d Tage', 'lindenweg16' ), (int) $d['days'] ) : __( 'nach Vereinbarung', 'lindenweg16' ),
			__( 'USt-IdNr.', 'lindenweg16' )     => (string) $c['vat_id'],
		);

		Kit::letter_head( $pdf, array( $c['company'], $c['person'], $c['street'], $c['city'] ), __( 'Preisliste', 'lindenweg16' ), $facts );

		$cols   = self::columns( ! empty( $d['net_base'] ), $base );
		$labels = array(
			'uvp'   => __( 'UVP inkl. USt', 'lindenweg16' ),
			'list'  => __( 'Grundpreis', 'lindenweg16' ),
			'price' => __( 'Ihr Preis', 'lindenweg16' ),
		);
		$num_w  = 80;
		$widths = array( 90, $pdf->content_width() - 90 - $num_w * count( $cols ) );
		$aligns = array( 'l', 'l' );
		$head   = array( __( 'Nr.', 'lindenweg16' ), __( 'Artikel', 'lindenweg16' ) );

		foreach ( $cols as $col ) {
			$widths[] = $num_w;
			$aligns[] = 'r';
			$head[]   = $labels[ $col ];
		}

		$pdf->hr();
		$pdf->table_cols( $head, $widths, $aligns, 9, true );
		$pdf->hr( 0.3 );

		$fixed = false;

		foreach ( $d['rows'] as $r ) {
			$line = array( $r['sku'], Kit::cut( $r['name'], 48 ) . ( $r['discountable'] ? '' : ' *' ) );

			foreach ( $cols as $col ) {
				$line[] = Kit::eur( $r[ $col ] );
			}

			$fixed = $fixed || ! $r['discountable'];
			$pdf->table_cols( $line, $widths, $aligns, 10 );
		}

		$pdf->hr( 0.3 );

		if ( ! $d['rows'] ) {
			$pdf->text( __( 'Zurzeit gibt es keine Artikel auf der Preisliste.', 'lindenweg16' ), 10 );
		}

		if ( $fixed ) {
			$pdf->text( __( '* ohne Rabatt', 'lindenweg16' ), 8 );
		}

		$pdf->space( 10 );

		if ( $base > 0 ) {
			/* translators: %s: Prozent. */
			$pdf->text( sprintf( __( '„Ihr Preis“ enthält Ihren Händlerrabatt von %s.', 'lindenweg16' ), self::pct( $base ) ), 10 );
		}

		if ( ! empty( $d['net_base'] ) ) {
			$pdf->text( __( 'Grundpreis = UVP ohne die Umsatzsteuer, die Sie beim Weiterverkauf abführen.', 'lindenweg16' ), 10 );
		}

		if ( $d['tiers'] ) {
			$pdf->space( 6 );
			$pdf->text( $base > 0 ? __( 'Mengenrabatt statt Händlerrabatt, sobald er mehr bringt:', 'lindenweg16' ) : __( 'Mengenrabatt auf den Bestellwert:', 'lindenweg16' ), 10, true );

			foreach ( $d['tiers'] as $t ) {
				/* translators: 1: Betrag, 2: Prozent. */
				$pdf->text( sprintf( __( 'ab %1$s Bestellwert: %2$s Rabatt', 'lindenweg16' ), Kit::eur( $t['min'] ), self::pct( $t['pct'] ) ), 10, false, 12 );
			}
		}

		$pdf->space( 6 );
		$pdf->text( (string) $d['tax_note'], 9 );
		$pdf->text( __( 'Nachbestellen: über Ihren persönlichen Link, den Sie per Mail erhalten.', 'lindenweg16' ), 9 );

		Kit::letter_foot( $pdf );

		return $pdf->output();
	}
}
