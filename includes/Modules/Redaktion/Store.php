<?php
/**
 * Speicher des Redaktionsplans.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Redaktion;

defined( 'ABSPATH' ) || exit;

/**
 * Datenbankzugriffe.
 */
class Store {

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	protected static function table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_redaktion_beitraege';
	}

	/**
	 * Alle Beiträge, nach Termin.
	 *
	 * @return array
	 */
	public static function alle() {
		global $wpdb;
		$t = self::table();

		return (array) $wpdb->get_results( "SELECT * FROM {$t} ORDER BY (status = 'veroeffentlicht'), termin IS NULL, termin, id LIMIT 300", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Ein Beitrag.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function holen( $id ) {
		global $wpdb;
		$t = self::table();

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Fällige und laufende Beiträge.
	 *
	 * @param string $jetzt UTC.
	 * @return array
	 */
	public static function faellig( $jetzt ) {
		global $wpdb;
		$t = self::table();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status IN ('freigegeben','laeuft') AND termin <= %s ORDER BY termin LIMIT 10", $jetzt ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Veröffentlichte Beiträge der letzten 30 Tage, deren Zahlen älter als 1 Tag sind.
	 *
	 * @return array
	 */
	public static function zahlen_faellig() {
		global $wpdb;
		$t = self::table();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'veroeffentlicht' AND media_id <> '' AND veroeffentlicht > %s AND (zahlen_stand IS NULL OR zahlen_stand < %s) LIMIT 5", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Anlegen.
	 *
	 * @param array $data Spalten.
	 * @return int ID, 0 bei Fehler.
	 */
	public static function anlegen( array $data ) {
		global $wpdb;

		return $wpdb->insert( self::table(), $data ) ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Ändern.
	 *
	 * @param int    $id    ID.
	 * @param array  $data  Spalten.
	 * @param string $nur_wenn Nur ändern, wenn der Status noch dieser ist ('' = immer).
	 * @return bool Ob eine Zeile geändert wurde.
	 */
	public static function aendern( $id, array $data, $nur_wenn = '' ) {
		global $wpdb;
		$where = array( 'id' => (int) $id );
		if ( '' !== $nur_wenn ) {
			$where['status'] = $nur_wenn;
		}
		$data['geaendert'] = gmdate( 'Y-m-d H:i:s' );

		return (bool) $wpdb->update( self::table(), $data, $where );
	}

	/**
	 * Löschen.
	 *
	 * @param int $id ID.
	 */
	public static function loeschen( $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) );
	}
}
