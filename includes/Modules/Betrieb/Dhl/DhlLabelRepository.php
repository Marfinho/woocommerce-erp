<?php
/**
 * Erzeugte Versandlabels.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Dhl;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Installer;

/**
 * Führt Buch über die Labels: welche Sendung, welches Produkt, welche
 * Datei – und ob sie storniert wurde.
 *
 * Ein Label ist eine Frankierung und damit ein Kostenbeleg. Es wird
 * deshalb nicht gelöscht, wenn es storniert wird, sondern als storniert
 * markiert. Sonst stünde in der Abrechnung der DHL eine Position, zu der
 * es hier keinen Vorgang mehr gibt.
 */
class DhlLabelRepository {

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_shipping_labels';
	}

	/**
	 * Dateiname eines Labels – reine Zeichenkettenlogik.
	 *
	 * Die Sendungsnummer steckt im Namen, damit sich eine Datei im
	 * Verzeichnis auch ohne Datenbank zuordnen lässt.
	 *
	 * @param int    $order_id    Bestellung.
	 * @param string $shipment_no Sendungsnummer.
	 * @return string
	 */
	public static function filename( $order_id, $shipment_no ) {
		$nummer = preg_replace( '/[^0-9A-Za-z]/', '', (string) $shipment_no );

		return sprintf( 'dhl-label-%d-%s.pdf', (int) $order_id, $nummer );
	}

	/**
	 * Label ablegen und eintragen.
	 *
	 * @param array $daten {order_id, shipment_no, product, billing_number, filename, weight_g}
	 * @return int
	 */
	public static function create( array $daten ) {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			array(
				'order_id'       => (int) $daten['order_id'],
				'shipment_no'    => (string) $daten['shipment_no'],
				'product'        => (string) $daten['product'],
				'billing_number' => (string) $daten['billing_number'],
				'filename'       => (string) $daten['filename'],
				'weight_g'       => isset( $daten['weight_g'] ) ? (int) $daten['weight_g'] : 0,
				'storniert'      => 0,
				'kosten_netto'   => isset( $daten['kosten_netto'] ) ? $daten['kosten_netto'] : null,
				'kosten_info'    => isset( $daten['kosten_info'] ) ? (string) $daten['kosten_info'] : null,
				'erstellt_am'    => current_time( 'mysql' ),
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Berechnetes Porto aller gültigen Labels einer Bestellung (netto).
	 *
	 * @param int $order_id Bestellung.
	 * @return float|null Null, wenn kein Label ein Porto hat.
	 */
	public static function cost_for_order( $order_id ) {
		$sum   = 0.0;
		$known = false;

		foreach ( self::all_for_order( $order_id ) as $label ) {
			if ( null !== $label->kosten_netto ) {
				$sum  += (float) $label->kosten_netto;
				$known = true;
			}
		}

		return $known ? round( $sum, 2 ) : null;
	}

	/**
	 * Alle gültigen Labels einer Bestellung, das älteste zuerst.
	 *
	 * Eine Bestellung kann in mehreren Paketen gehen (zum Beispiel ein Set).
	 *
	 * @param int $order_id Bestellung.
	 * @return object[]
	 */
	public static function all_for_order( $order_id ) {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE order_id = %d AND storniert = 0 AND status = \'erzeugt\' ORDER BY id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id
			)
		);
	}

	/**
	 * Sendungsnummern der stornierten (oder ausgeblendeten) Labels einer Bestellung.
	 *
	 * @param int $order_id Bestellung.
	 * @return string[]
	 */
	public static function voided_numbers( $order_id ) {
		global $wpdb;

		return array_map(
			'strval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					'SELECT shipment_no FROM ' . self::table() . ' WHERE order_id = %d AND storniert = 1 AND status = \'erzeugt\'', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(int) $order_id
				)
			)
		);
	}

	/**
	 * Reservierte Zeile (angefragt) zum fertigen Label machen.
	 *
	 * @param int   $id    Zeile aus DhlLabelStore::reservieren().
	 * @param array $daten {shipment_no, product, billing_number, filename, weight_g, kosten_netto, kosten_info}
	 * @return int Die Zeilen-ID.
	 */
	public static function complete( $id, array $daten ) {
		global $wpdb;

		$wpdb->update(
			self::table(),
			array(
				'status'         => 'erzeugt',
				'status_info'    => null,
				'shipment_no'    => (string) $daten['shipment_no'],
				'product'        => (string) $daten['product'],
				'billing_number' => (string) $daten['billing_number'],
				'filename'       => (string) $daten['filename'],
				'weight_g'       => isset( $daten['weight_g'] ) ? (int) $daten['weight_g'] : 0,
				'kosten_netto'   => isset( $daten['kosten_netto'] ) ? $daten['kosten_netto'] : null,
				'kosten_info'    => isset( $daten['kosten_info'] ) ? (string) $daten['kosten_info'] : null,
				'erstellt_am'    => current_time( 'mysql' ),
			),
			array( 'id' => (int) $id )
		);

		return (int) $id;
	}

	/**
	 * Versuche eines Auftrags, die noch nicht abgeschlossen sind (angefragt oder unklar).
	 *
	 * @param int $order_id Auftrag.
	 * @return object[]
	 */
	public static function open_attempts( $order_id ) {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . " WHERE order_id = %d AND status IN ('angefragt','unklar') ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id
			)
		);
	}

	/**
	 * Unklaren Versuch freigeben, nachdem bei der DHL keine Sendung zur Referenz gefunden wurde.
	 *
	 * @param int $id Zeile.
	 * @return bool
	 */
	public static function release_unclear( $id ) {
		global $wpdb;

		return (bool) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . self::table() . " WHERE id = %d AND status IN ('angefragt','unklar')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $id
			)
		);
	}

	/**
	 * Label-Zustand mehrerer Aufträge in einer Abfrage.
	 *
	 * `unklar` (oder noch `angefragt`) geht vor `erzeugt`.
	 *
	 * @param int[] $order_ids Aufträge.
	 * @return array Auftrag => 'unklar' | 'erzeugt'.
	 */
	public static function states_for( array $order_ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $order_ids ) ) );
		$out = array();

		if ( ! $ids ) {
			return $out;
		}

		$rows = (array) $wpdb->get_results(
			'SELECT order_id, status FROM ' . self::table() . ' WHERE storniert = 0 AND order_id IN (' . implode( ',', $ids ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$id = (int) $row['order_id'];

			if ( in_array( $row['status'], array( 'unklar', 'angefragt' ), true ) ) {
				$out[ $id ] = 'unklar';
			} elseif ( 'erzeugt' === $row['status'] && empty( $out[ $id ] ) ) {
				$out[ $id ] = 'erzeugt';
			}
		}

		return $out;
	}

	/**
	 * Anzahl gültiger Labels je Auftrag (Teillieferung: wie viele Pakete gibt es schon?).
	 *
	 * @param int[] $order_ids Aufträge.
	 * @return array Auftrag => Anzahl.
	 */
	public static function count_valid( array $order_ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $order_ids ) ) );
		$out = array();

		if ( ! $ids ) {
			return $out;
		}

		$rows = (array) $wpdb->get_results(
			'SELECT order_id, COUNT(*) AS n FROM ' . self::table() . ' WHERE storniert = 0 AND status = \'erzeugt\' AND order_id IN (' . implode( ',', $ids ) . ') GROUP BY order_id', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$out[ (int) $row['order_id'] ] = (int) $row['n'];
		}

		return $out;
	}

	/**
	 * Gültiges Label einer Bestellung.
	 *
	 * @param int $order_id Bestellung.
	 * @return object|null
	 */
	public static function for_order( $order_id ) {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE order_id = %d AND storniert = 0 AND status = \'erzeugt\' ORDER BY id DESC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id
			)
		);
	}

	/**
	 * Einzelnes Label.
	 *
	 * @param int $id Label.
	 * @return object|null
	 */
	public static function find( $id ) {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Als storniert markieren.
	 *
	 * @param int $id Label.
	 */
	public static function mark_voided( $id ) {
		global $wpdb;

		$wpdb->update(
			self::table(),
			array(
				'storniert'     => 1,
				'storniert_am'  => current_time( 'mysql' ),
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Vollständiger Pfad einer Labeldatei.
	 *
	 * @param string $filename Dateiname.
	 * @return string
	 */
	public static function path( $filename ) {
		return trailingslashit( Installer::docs_dir() ) . $filename;
	}
}
