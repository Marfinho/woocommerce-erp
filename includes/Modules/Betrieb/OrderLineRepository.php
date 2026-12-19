<?php
/**
 * Tabelle `lw16_order_lines`: die eingefrorenen Zeilen eines Auftrags.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshot lesen und schreiben; Altaufträge beim ersten Zugriff nachziehen.
 */
class OrderLineRepository {

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_order_lines';
	}

	/**
	 * Gespeicherte Zeilen eines Auftrags.
	 *
	 * @param int $order_id Auftrag.
	 * @return array Datensätze, leer ohne Snapshot.
	 */
	public static function rows( $order_id ) {
		global $wpdb;

		$table = self::table();

		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY line_no ASC", (int) $order_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Ersetzt den Snapshot eines Auftrags.
	 *
	 * @param int   $order_id Auftrag.
	 * @param array $rows     Datensätze aus OrderSnapshot::rows().
	 */
	public static function replace( $order_id, array $rows ) {
		global $wpdb;

		$table = self::table();

		// Atomar: ein Leser sieht nie einen halben Snapshot, ein fehlgeschlagener INSERT hinterlässt keinen Rest.
		\Lindenweg16\Core\Db::transaction(
			static function () use ( $wpdb, $table, $order_id, $rows ) {
				$wpdb->delete( $table, array( 'order_id' => (int) $order_id ) );

				foreach ( $rows as $row ) {
					if ( false === $wpdb->insert(
				$table,
				array(
					'order_id'   => (int) $order_id,
					'line_no'    => (int) $row['line_no'],
					'item_id'    => (int) $row['item_id'],
					'article_id' => (int) $row['article_id'],
					'color'      => (string) $row['color'],
					'qty'        => (float) $row['qty'],
					'set_id'     => (int) $row['set_id'],
					'exact'      => (int) $row['exact'],
					'source'     => (string) $row['source'],
					'bom_stand'  => (string) $row['bom_stand'],
					'data'       => wp_json_encode( $row['data'] ),
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
				)
					) ) {
						throw new \RuntimeException( 'Snapshot konnte nicht gespeichert werden.' );
					}
				}
			}
		);
	}

	/**
	 * Entfernt den Snapshot (Auftrag gelöscht).
	 *
	 * @param int $order_id Auftrag.
	 */
	public static function delete( $order_id ) {
		global $wpdb;

		$wpdb->delete( self::table(), array( 'order_id' => (int) $order_id ) );
	}

	/**
	 * Zeilen eines Auftrags im Format von OrderLines::for_item().
	 *
	 * Gibt es noch keinen Snapshot (Altauftrag), wird er jetzt aus dem
	 * heutigen Katalog gebildet und gespeichert: Ab da bleibt er stehen.
	 *
	 * @param \WC_Order  $order Auftrag.
	 * @param array|null $ctx   Kontext (null = laden).
	 * @return array Zeilen, jede mit item_id.
	 */
	public static function lines_for_order( $order, $ctx = null ) {
		$rows = self::rows( (int) $order->get_id() );

		if ( ! $rows ) {
			$rows = self::capture( $order, $ctx );
		}

		return array_map( array( OrderSnapshot::class, 'line' ), $rows );
	}

	/**
	 * Snapshot aus den Positionen bilden und speichern.
	 *
	 * @param \WC_Order  $order Auftrag.
	 * @param array|null $ctx   Kontext (null = laden).
	 * @return array Datensätze.
	 */
	public static function capture( $order, $ctx = null ) {
		$ctx   = is_array( $ctx ) ? $ctx : OrderLines::context();
		$items = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			$lines = OrderLines::for_item( $item, $ctx );

			// Konfigurator-Haken merken: Ohne gepflegtes Merkmal gelten sie als montagepflichtig.
			$haken = is_object( $item ) && method_exists( $item, 'get_meta' ) && '' !== (string) $item->get_meta( '_lw16_haken_gruppe' );

			foreach ( $lines as $i => $line ) {
				$lines[ $i ]['konfigurator'] = $haken;
			}

			$items[] = array(
				'item_id' => (int) $item_id,
				'lines'   => $lines,
			);
		}

		$rows = OrderSnapshot::rows( $items, OrderSnapshot::stand( (array) ( $ctx['bom'] ?? array() ) ) );

		if ( $rows ) {
			self::replace( (int) $order->get_id(), $rows );
		}

		return self::rows_in_shape( $rows );
	}

	/**
	 * Datensätze mit Spalten, wie sie die Tabelle liefert (für die Rückgabe von capture()).
	 *
	 * @param array $rows Datensätze aus OrderSnapshot::rows().
	 * @return array
	 */
	protected static function rows_in_shape( array $rows ) {
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['data'] = wp_json_encode( $row['data'] );
		}

		return $rows;
	}
}
