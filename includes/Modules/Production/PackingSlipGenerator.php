<?php
/**
 * Lieferschein als PDF (mit Stücklisten-Auflösung).
 *
 * Heißt im Code noch „Packliste", weil der Hook des Action Schedulers so
 * heißt und eingereihte Jobs sonst ins Leere liefen. Gedruckt wird ein
 * Lieferschein: Empfängeranschrift, Inhalt, keine Preise. Die Pickliste
 * im Modul Betrieb ist etwas anderes – der Zettel fürs Lager, mit
 * Lagerplätzen statt Anschrift.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Production;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Installer;
use Lindenweg16\Core\Settings;
use Lindenweg16\Core\Pdf;
use Lindenweg16\Modules\Inventory\Repository;

/**
 * Erzeugt eine Packliste je Bestellung, bei Sets zusätzlich in die
 * enthaltenen Einzelmodule aufgelöst. Bewusst ohne Preise.
 */
class PackingSlipGenerator {

	/**
	 * A5 quer in Punkten (210 × 148,5 mm) und Rand (8 mm): eine Hälfte
	 * eines A4-Klebebogens mit zwei Etiketten (Versandbogen).
	 */
	const A5_W      = 595.28;
	const A5_H      = 420.94;
	const A5_MARGIN = 22.68;

	/**
	 * Packliste erzeugen und geschützt ablegen.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $notiz    Hinweis unter der Liste.
	 * @param string $format   a4 (Standard, mit Firmenkopf) oder a5 (A5 quer,
	 *                         kompakt, für den Versandbogen; ein langer
	 *                         Lieferschein läuft über mehrere A5-Seiten).
	 * @return string|false Dateiname.
	 */
	public static function generate( $order_id, $notiz = '', $format = 'a4' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		$a5     = 'a5' === $format;
		$margin = $a5 ? self::A5_MARGIN : Pdf::MARGIN;

		if ( $a5 ) {
			$pdf = new Pdf( self::A5_W, self::A5_H, self::A5_MARGIN );
			$firma = (string) Settings::get( 'firma_name' );
			if ( '' !== $firma ) {
				$pdf->set_color( '#6E7882' );
				$pdf->text( $firma, 8 );
			}
		} else {
			$pdf = new Pdf();
			$pdf->enable_ci();
		}

		$datum = $order->get_date_created()
			? $order->get_date_created()->date_i18n( 'd.m.Y' )
			: gmdate( 'd.m.Y' );

		// Titel + Meta rechts.
		$start_y = $pdf->get_y();
		$pdf->set_color( Pdf::COLOR_TINTE );
		$pdf->text( __( 'Lieferschein', 'lindenweg16' ), $a5 ? 16 : 22, true );

		$meta_x = $pdf->page_width() - $margin;
		$pdf->set_color( '#6E7882' );
		$pdf->text_xy_right( __( 'Bestellnr.', 'lindenweg16' ) . ' #' . $order->get_order_number(), $meta_x, $start_y, 10 );
		$pdf->text_xy_right( __( 'Datum', 'lindenweg16' ) . ' ' . $datum, $meta_x, $start_y + 16, 10 );
		$pdf->set_color( Pdf::COLOR_TINTE );
		$pdf->space( $a5 ? 4 : 12 );

		// Lieferadresse.
		$pdf->set_color( Pdf::COLOR_COGNAC );
		$pdf->text( mb_strtoupper( __( 'Lieferadresse', 'lindenweg16' ) ), 8, true );
		$pdf->set_color( Pdf::COLOR_TINTE );
		$pdf->space( 2 );

		$name = trim( $order->get_formatted_shipping_full_name() ?: $order->get_formatted_billing_full_name() );
		if ( $name ) {
			$pdf->text( $name, $a5 ? 10 : 11 );
		}
		$adr = array(
			$order->get_shipping_address_1() ?: $order->get_billing_address_1(),
			trim( ( $order->get_shipping_postcode() ?: $order->get_billing_postcode() ) . ' ' . ( $order->get_shipping_city() ?: $order->get_billing_city() ) ),
		);
		foreach ( array_filter( $adr ) as $line ) {
			$pdf->text( $line, $a5 ? 10 : 11 );
		}
		$pdf->space( $a5 ? 6 : 12 );

		// Tabellenkopf.
		$widths = $a5 ? array( 28, 100, 362, 60 ) : array( 30, 95, 255, 60 );
		$aligns = array( 'l', 'l', 'l', 'r' );

		$pdf->set_color( '#6E7882' );
		$pdf->table_cols(
			array(
				mb_strtoupper( __( 'Pos', 'lindenweg16' ) ),
				mb_strtoupper( __( 'Art.-Nr.', 'lindenweg16' ) ),
				mb_strtoupper( __( 'Artikel', 'lindenweg16' ) ),
				mb_strtoupper( __( 'Menge', 'lindenweg16' ) ),
			),
			$widths,
			$aligns,
			8,
			true
		);
		$pdf->set_draw_color( Pdf::COLOR_TINTE );
		$pdf->hr( 1.5 );
		$pdf->set_color( Pdf::COLOR_TINTE );

		// Positionen.
		$pos_nr = 0;
		foreach ( $order->get_items() as $item ) {
			$pos_nr++;
			$qty     = (float) $item->get_quantity();
			$produkt = Repository::get_by_woo_id( $item->get_product_id() );

			$pdf->table_cols(
				array( (string) $pos_nr, self::sku_of( $item ), $item->get_name(), self::fmt( $qty ) ),
				$widths,
				$aligns,
				10,
				true
			);
			$pdf->set_draw_color( '#E0E0E0' );
			$pdf->hr( 0.3 );

			if ( $produkt && 'set' === $produkt->typ ) {
				foreach ( self::resolve_modules( $produkt, $qty ) as $mod_name => $menge ) {
					$pdf->set_color( '#6E7882' );
					$pdf->table_cols(
						array( '', '', "\xE2\x80\x94 " . $mod_name, self::fmt( $menge ) ),
						$widths,
						$aligns,
						9
					);
					$pdf->set_color( Pdf::COLOR_TINTE );
				}
			}
		}

		$pdf->space( $a5 ? 8 : 20 );

		if ( $notiz ) {
			$pdf->set_color( '#6E7882' );
			$pdf->text( __( 'Hinweis: ', 'lindenweg16' ) . $notiz, 10 );
			$pdf->set_color( Pdf::COLOR_TINTE );
		}
		$pdf->space( $a5 ? 2 : 8 );
		$pdf->set_color( '#6E7882' );
		$pdf->text( __( 'Bitte prüfe die Sendung bei Erhalt auf Vollständigkeit. Bei Fragen sind wir jederzeit für dich da.', 'lindenweg16' ), $a5 ? 8 : 10 );
		$pdf->set_color( Pdf::COLOR_TINTE );

		$filename = ( $a5 ? 'lieferschein-a5-' : 'packliste-' ) . $order->get_order_number() . '-' . wp_generate_password( 6, false ) . '.pdf';
		$path     = trailingslashit( Installer::docs_dir() ) . $filename;
		$pdf->save( $path );

		// Der A5-Lieferschein ist nur Teil des Versandbogens; der Knopf
		// „Lieferschein“ am Versandboard liefert weiter das A4-Blatt.
		if ( ! $a5 ) {
			$order->update_meta_data( '_lw16_packing_slip', $filename );
			$order->save();
		}

		return $filename;
	}

	public static function resolve_modules( $produkt, $menge, array $acc = array() ) {
		foreach ( Repository::get_stueckliste( $produkt->id ) as $pos ) {
			$modul = Repository::get_product( $pos->modul_id );
			if ( ! $modul ) {
				continue;
			}
			$menge_modul = $menge * (float) $pos->menge;
			if ( 'set' === $modul->typ ) {
				$acc = self::resolve_modules( $modul, $menge_modul, $acc );
			} else {
				$acc[ $modul->name ] = ( $acc[ $modul->name ] ?? 0 ) + $menge_modul;
			}
		}
		return $acc;
	}

	/**
	 * Artikelnummer (SKU) einer Position, leer wenn keine gepflegt ist.
	 *
	 * @param \WC_Order_Item $item Position.
	 * @return string
	 */
	protected static function sku_of( $item ) {
		$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;

		return $product ? (string) $product->get_sku() : '';
	}

	protected static function fmt( $n ) {
		$s = number_format( (float) $n, 2, ',', '.' );
		return rtrim( rtrim( $s, '0' ), ',' );
	}
}
