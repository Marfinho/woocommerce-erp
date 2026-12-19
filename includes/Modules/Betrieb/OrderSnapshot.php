<?php
/**
 * Eingefrorene Zusammensetzung eines Auftrags.
 *
 * Beim Eingang werden die Bestellpositionen einmal in Artikel + Farbe
 * aufgelöst (Variante, Set, Konfigurator) und in `lw16_order_lines`
 * abgelegt. Reservierung, Pickliste, Bedarf und Versandgewicht lesen nur
 * noch diese Zeilen. Ändert sich später eine Stückliste oder die
 * Variantenzuordnung, bleibt ein offener Auftrag, wie er war.
 *
 * Diese Klasse ist reine Logik (keine Datenbank, kein WooCommerce): Die
 * Aufrufer reichen die aufgelösten Zeilen herein.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Zeilen für den Snapshot bilden und zurücklesen.
 */
class OrderSnapshot {

	/**
	 * Herkunft einer Zeile.
	 */
	const EINZELN = 'einzeln';
	const SET     = 'set';

	/**
	 * Zeilen für die Tabelle bilden.
	 *
	 * @param array  $items     Liste von {item_id, lines}, lines wie OrderLines::for_item().
	 * @param string $bom_stand Stand der Stücklisten (siehe stand()).
	 * @return array Datensätze für die Tabelle.
	 */
	public static function rows( array $items, $bom_stand = '' ) {
		$rows = array();
		$no   = 0;

		foreach ( $items as $entry ) {
			foreach ( (array) ( $entry['lines'] ?? array() ) as $line ) {
				if ( empty( $line['article_id'] ) ) {
					continue;
				}

				++$no;
				$rows[] = array(
					'line_no'    => $no,
					'item_id'    => (int) ( $entry['item_id'] ?? 0 ),
					'article_id' => (int) $line['article_id'],
					'color'      => (string) ( $line['color'] ?? '' ),
					'qty'        => (float) ( $line['qty'] ?? 0 ),
					'set_id'     => (int) ( $line['set_id'] ?? 0 ),
					'exact'      => empty( $line['exact'] ) ? 0 : 1,
					'source'     => empty( $line['set_id'] ) ? self::EINZELN : self::SET,
					'bom_stand'  => (string) $bom_stand,
					'data'       => $line,
				);
			}
		}

		return $rows;
	}

	/**
	 * Zeile aus dem Datensatz zurück in die Form von OrderLines::for_item().
	 *
	 * @param array $row Datensatz.
	 * @return array
	 */
	public static function line( array $row ) {
		$line = array();

		if ( isset( $row['data'] ) ) {
			$decoded = is_array( $row['data'] ) ? $row['data'] : json_decode( (string) $row['data'], true );
			$line    = is_array( $decoded ) ? $decoded : array();
		}

		// Die Spalten sind maßgeblich, das JSON trägt nur die Zusatzangaben.
		$line['article_id'] = (int) $row['article_id'];
		$line['color']      = (string) $row['color'];
		$line['qty']        = (float) $row['qty'];
		$line['set_id']     = (int) $row['set_id'];
		$line['exact']      = ! empty( $row['exact'] );
		$line['item_id']    = (int) ( $row['item_id'] ?? 0 );
		$line               = $line + array( 'resolved' => '', 'components' => array() );

		return $line;
	}

	/**
	 * Zeilen im Format der Reservierung und der Pickliste.
	 *
	 * @param int   $order_id Auftrag.
	 * @param array $rows     Datensätze.
	 * @return array Zeilen mit article_id, color, qty, wc_order_id, set_id, exact.
	 */
	public static function order_lines( $order_id, array $rows ) {
		$out = array();

		foreach ( $rows as $row ) {
			$line  = self::line( $row );
			$out[] = array(
				'article_id'  => $line['article_id'],
				'color'       => $line['color'],
				'qty'         => $line['qty'],
				'wc_order_id' => (int) $order_id,
				'set_id'      => $line['set_id'],
				'exact'       => $line['exact'],
				'item_id'     => $line['item_id'],
			);
		}

		return $out;
	}

	/**
	 * Kurzer Stand der Stücklisten: ändert sich, wenn sich die Auflösung ändert.
	 *
	 * @param array $bom Stücklisten je Elternartikel.
	 * @return string
	 */
	public static function stand( array $bom ) {
		ksort( $bom );

		return substr( md5( (string) json_encode( $bom ) ), 0, 12 );
	}
}
