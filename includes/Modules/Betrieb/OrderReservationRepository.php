<?php
/**
 * Tabelle `lw16_order_reservations`: Reservierung je Auftrag, Artikel und Farbe.
 *
 * Ersetzt das JSON in der Option `lw16_order_stock_reservations`. Die
 * Optionszeile bleibt als Schreibsperre (siehe OrderAllocation::lock()),
 * die Mengen liegen hier und sind per SQL abfragbar („welche Aufträge
 * warten auf Teil X“).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Lesen und Schreiben der Reservierungen.
 */
class OrderReservationRepository {

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_order_reservations';
	}

	/**
	 * Alle Reservierungen als Auftrag => Artikel => Farbe => Menge.
	 *
	 * @return array
	 */
	public static function holds() {
		global $wpdb;

		$table = self::table();
		$rows  = (array) $wpdb->get_results( "SELECT order_id, article_id, color, qty_reserved FROM {$table} WHERE qty_reserved > 0", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();

		foreach ( $rows as $row ) {
			$out[ (int) $row['order_id'] ][ (int) $row['article_id'] ][ (string) $row['color'] ] = (float) $row['qty_reserved'];
		}

		return $out;
	}

	/**
	 * Hat die Tabelle noch keine Zeile (Umstellung vom JSON)?
	 *
	 * @return bool
	 */
	public static function is_empty() {
		global $wpdb;

		$table = self::table();

		return ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Schreibt den neuen Stand: Zeilen, die nicht mehr vorkommen, entfallen.
	 *
	 * Muss unter der Sperre aus OrderAllocation::lock() laufen.
	 *
	 * @param array $state Auftrag => Artikel => Farbe => {needed, assigned, missing}.
	 * @return bool
	 */
	public static function save( array $state ) {
		global $wpdb;

		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$keep  = array();

		foreach ( $state as $order => $articles ) {
			foreach ( $articles as $article => $colors ) {
				foreach ( $colors as $color => $line ) {
					$keep[ (int) $order . '|' . (int) $article . '|' . (string) $color ] = true;

					$ok = $wpdb->query(
						$wpdb->prepare(
							"INSERT INTO {$table} (order_id, article_id, color, qty_needed, qty_reserved, updated_at) VALUES (%d, %d, %s, %f, %f, %s)
							 ON DUPLICATE KEY UPDATE qty_needed = VALUES(qty_needed), qty_reserved = VALUES(qty_reserved), updated_at = VALUES(updated_at)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							(int) $order,
							(int) $article,
							(string) $color,
							(float) $line['needed'],
							(float) $line['assigned'],
							$now
						)
					);

					if ( false === $ok ) {
						return false;
					}
				}
			}
		}

		$existing = (array) $wpdb->get_results( "SELECT id, order_id, article_id, color FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$gone     = array();

		foreach ( $existing as $row ) {
			if ( empty( $keep[ (int) $row['order_id'] . '|' . (int) $row['article_id'] . '|' . (string) $row['color'] ] ) ) {
				$gone[] = (int) $row['id'];
			}
		}

		if ( $gone ) {
			$wpdb->query( "DELETE FROM {$table} WHERE id IN (" . implode( ',', $gone ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return true;
	}

	/**
	 * Aufträge, die auf einen Artikel in einer Farbe warten (Fehlmenge > 0).
	 *
	 * @param int    $article_id Artikel.
	 * @param string $color      Farbe.
	 * @return array Zeilen {order_id, qty_needed, qty_reserved}.
	 */
	public static function waiting_for( $article_id, $color ) {
		global $wpdb;

		$table = self::table();

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT order_id, qty_needed, qty_reserved FROM {$table} WHERE article_id = %d AND color = %s AND qty_reserved < qty_needed ORDER BY order_id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $article_id,
				(string) $color
			),
			ARRAY_A
		);
	}

	/**
	 * Aufträge unter den genannten, bei denen etwas fehlt (Reservierung kleiner als Bedarf).
	 *
	 * @param int[] $order_ids Aufträge.
	 * @return array Auftrag => Anzahl Zeilen mit Fehlmenge.
	 */
	public static function incomplete( array $order_ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $order_ids ) ) );
		$out = array();

		if ( ! $ids ) {
			return $out;
		}

		$table = self::table();
		$rows  = (array) $wpdb->get_results( "SELECT order_id, COUNT(*) AS n FROM {$table} WHERE order_id IN (" . implode( ',', $ids ) . ') AND qty_reserved + 0.0005 < qty_needed GROUP BY order_id', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( $rows as $row ) {
			$out[ (int) $row['order_id'] ] = (int) $row['n'];
		}

		return $out;
	}

	/**
	 * Aufträge unter den genannten, für die überhaupt gerechnet wurde.
	 *
	 * @param int[] $order_ids Aufträge.
	 * @return int[]
	 */
	public static function known( array $order_ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $order_ids ) ) );

		if ( ! $ids ) {
			return array();
		}

		$table = self::table();

		return array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT order_id FROM {$table} WHERE order_id IN (" . implode( ',', $ids ) . ')' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Fehlende Mengen je Auftrag (für die Blockade in den Arbeitslisten).
	 *
	 * @param int[] $order_ids Aufträge.
	 * @return array Auftrag => Liste {article_id, color, missing}.
	 */
	public static function missing( array $order_ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $order_ids ) ) );
		$out = array();

		if ( ! $ids ) {
			return $out;
		}

		$table = self::table();
		$rows  = (array) $wpdb->get_results( "SELECT order_id, article_id, color, qty_needed - qty_reserved AS missing FROM {$table} WHERE order_id IN (" . implode( ',', $ids ) . ') AND qty_reserved + 0.0005 < qty_needed ORDER BY order_id, article_id', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( $rows as $row ) {
			$out[ (int) $row['order_id'] ][] = array( 'article_id' => (int) $row['article_id'], 'color' => (string) $row['color'], 'missing' => round( (float) $row['missing'], 3 ) );
		}

		return $out;
	}

	/**
	 * Fehlende Mengen aller Aufträge (Teilebedarf der wartenden Aufträge).
	 *
	 * @return array Auftrag => Liste {article_id, color, missing}.
	 */
	public static function missing_all() {
		global $wpdb;

		$table = self::table();
		$rows  = (array) $wpdb->get_results( "SELECT order_id, article_id, color, qty_needed - qty_reserved AS missing FROM {$table} WHERE qty_reserved + 0.0005 < qty_needed ORDER BY order_id, article_id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();

		foreach ( $rows as $row ) {
			$out[ (int) $row['order_id'] ][] = array( 'article_id' => (int) $row['article_id'], 'color' => (string) $row['color'], 'missing' => round( (float) $row['missing'], 3 ) );
		}

		return $out;
	}

	/**
	 * Aufträge, bei denen etwas fehlt, mit Zahl der Zeilen.
	 *
	 * @return array Auftrag => Anzahl Zeilen mit Fehlmenge.
	 */
	public static function waiting_orders() {
		global $wpdb;

		$table = self::table();
		$out   = array();

		foreach ( (array) $wpdb->get_results( "SELECT order_id, COUNT(*) AS n FROM {$table} WHERE qty_reserved + 0.0005 < qty_needed GROUP BY order_id", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out[ (int) $row['order_id'] ] = (int) $row['n'];
		}

		return $out;
	}
}
