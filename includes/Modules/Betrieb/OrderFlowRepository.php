<?php
/**
 * Tabelle `lw16_order_flow`: Übernahme, Versandwahl und Versandmeldung je Auftrag.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Ein Datensatz je Auftrag, angelegt beim ersten Schreiben.
 */
class OrderFlowRepository {

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_order_flow';
	}

	/**
	 * Datensatz eines Auftrags (mit Vorgabewerten, wenn es keinen gibt).
	 *
	 * @param int $order_id Auftrag.
	 * @return array
	 */
	public static function get( $order_id ) {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d", (int) $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $row ) ? $row : self::defaults( $order_id );
	}

	/**
	 * Vorgabewerte.
	 *
	 * @param int $order_id Auftrag.
	 * @return array
	 */
	public static function defaults( $order_id ) {
		return array(
			'order_id'    => (int) $order_id,
			'assigned_to' => null,
			'assigned_at' => null,
			'vorziehen'   => 0,
			'montage_aus' => 0,
			'montage_am'  => null,
			'montage_von' => null,
			'versandart'  => '',
			'karton'      => '',
			'gewicht_g'   => 0,
			'shipped_at'  => null,
			'shipped_by'  => null,
			'tracking'    => '',
			'label_fehler' => '',
			'klaeren'     => '',
		);
	}

	/**
	 * Felder schreiben (Datensatz wird bei Bedarf angelegt).
	 *
	 * @param int   $order_id Auftrag.
	 * @param array $fields   Spalte => Wert.
	 */
	public static function update( $order_id, array $fields ) {
		global $wpdb;

		$table = self::table();
		$known = array_keys( self::defaults( 0 ) );
		$data  = array_intersect_key( $fields, array_flip( $known ) );
		unset( $data['order_id'] );

		if ( ! $data ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (order_id) VALUES (%d)", (int) $order_id ) );
		$wpdb->update( $table, $data, array( 'order_id' => (int) $order_id ) );
	}

	/**
	 * Übernimmt einen Auftrag, solange ihn niemand sonst hat (ein bedingtes UPDATE).
	 *
	 * @param int $order_id Auftrag.
	 * @param int $user_id  Person.
	 * @return bool Ob die Übernahme geklappt hat (oder schon bei dieser Person liegt).
	 */
	public static function claim( $order_id, $user_id ) {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (order_id) VALUES (%d)", (int) $order_id ) );

		$done = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET assigned_to = %d, assigned_at = %s WHERE order_id = %d AND (assigned_to IS NULL OR assigned_to = 0 OR assigned_to = %d)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $user_id,
				gmdate( 'Y-m-d H:i:s' ),
				(int) $order_id,
				(int) $user_id
			)
		);

		return false !== $done && (int) self::get( $order_id )['assigned_to'] === (int) $user_id;
	}

	/**
	 * Aufträge, die vorgezogen sind.
	 *
	 * @return int[]
	 */
	public static function pulled_ids() {
		global $wpdb;

		$table = self::table();

		return array_map( 'intval', (array) $wpdb->get_col( "SELECT order_id FROM {$table} WHERE vorziehen = 1" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Aufträge mit offenem Klärfall.
	 *
	 * @return int[]
	 */
	public static function klaeren_ids() {
		global $wpdb;

		$table = self::table();

		return array_map( 'intval', (array) $wpdb->get_col( "SELECT order_id FROM {$table} WHERE klaeren <> ''" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Datensätze mehrerer Aufträge in einer Abfrage.
	 *
	 * @param int[] $order_ids Aufträge.
	 * @return array Auftrag => Datensatz.
	 */
	public static function many( array $order_ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $order_ids ) ) );
		$out = array();

		if ( ! $ids ) {
			return $out;
		}

		$table = self::table();
		$rows  = (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE order_id IN (" . implode( ',', $ids ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( $rows as $row ) {
			$out[ (int) $row['order_id'] ] = $row;
		}

		return $out;
	}
}
