<?php
/**
 * Datenbankspeicher für die Label-Sperre (siehe DhlIdempotenz).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Dhl;

defined( 'ABSPATH' ) || exit;

/**
 * Zeilen im Zustand angefragt / unklar in `lw16_shipping_labels`.
 */
class DhlLabelStore {

	/**
	 * Wie lange ein Versuch „angefragt“ sein darf, bevor er als unklar gilt (Sekunden).
	 */
	const STALE_AFTER = 600;

	/**
	 * Laufender oder unklarer Versuch zu einem Auftrag.
	 *
	 * Ein Versuch, der länger als STALE_AFTER „angefragt“ ist, ist abgestürzt
	 * und wird zu `unklar`: Die Anfrage kann die DHL erreicht haben.
	 *
	 * @param int $order_id Auftrag.
	 * @return array|null
	 */
	public function blockiert( $order_id ) {
		global $wpdb;

		$t = DhlLabelRepository::table();

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$t} SET status = 'unklar' WHERE order_id = %d AND status = 'angefragt' AND erstellt_am < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id,
				gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - self::STALE_AFTER )
			)
		);

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE order_id = %d AND status IN ('angefragt','unklar') ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id
			),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Zeile mit eindeutigem Schlüssel anlegen.
	 *
	 * @param int $order_id Auftrag.
	 * @return array|null {id, key}; null, wenn der Schlüssel schon vergeben ist.
	 */
	public function reservieren( $order_id ) {
		global $wpdb;

		$t      = DhlLabelRepository::table();
		$nummer = 1 + (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE order_id = %d", (int) $order_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$key    = DhlIdempotenz::key( $order_id, $nummer );

		$wpdb->suppress_errors( true );
		$ok = $wpdb->insert(
			$t,
			array(
				'order_id'       => (int) $order_id,
				'shipment_no'    => '',
				'product'        => '',
				'billing_number' => '',
				'filename'       => '',
				'weight_g'       => 0,
				'storniert'      => 0,
				'status'         => DhlIdempotenz::ANGEFRAGT,
				'ref_key'        => $key,
				'erstellt_am'    => current_time( 'mysql' ),
			)
		);
		$wpdb->suppress_errors( false );

		return $ok ? array( 'id' => (int) $wpdb->insert_id, 'key' => $key ) : null;
	}

	/**
	 * Zeile freigeben (klare Ablehnung): Es gibt keine Sendung.
	 *
	 * @param int $id Zeile.
	 */
	public function freigeben( $id ) {
		global $wpdb;

		$wpdb->delete( DhlLabelRepository::table(), array( 'id' => (int) $id ) );
	}

	/**
	 * Zeile auf „unklar“ setzen.
	 *
	 * @param int    $id   Zeile.
	 * @param string $info Meldung.
	 */
	public function unklar( $id, $info = '' ) {
		global $wpdb;

		$wpdb->update(
			DhlLabelRepository::table(),
			array(
				'status'      => DhlIdempotenz::UNKLAR,
				'status_info' => substr( (string) $info, 0, 250 ),
			),
			array( 'id' => (int) $id )
		);
	}
}
