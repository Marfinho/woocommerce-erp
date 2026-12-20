<?php
/**
 * „Platte frei“ als einmaliges Token (Etappe 4, E9).
 *
 * Jede Meldung „Platte ist frei“ legt eine Freigabe an (Drucker,
 * `consumed_by_job` leer). Der Claim der Bridge verbraucht sie in **einem**
 * bedingten UPDATE; ohne unverbrauchte Freigabe gibt es keinen Job. Eine
 * Freigabe autorisiert genau einen Druck:
 *
 * - Doppelklick: Es gibt je Drucker höchstens eine offene Freigabe.
 * - Doppelter Claim / wiederholter Request: Der Job-Claim ist bedingt
 *   (queued → claimed), das Token wird danach nur einmal verbraucht.
 * - Endet ein Job vor gemeldetem Druckstart (Upload-Abbruch), wird die
 *   Freigabe NICHT zurückgegeben: Die Platte ist dann unbekannt, der Job
 *   wird „unklar“ bzw. es braucht eine neue Meldung.
 *
 * `bambu_printers.bed_clear` bleibt als abgeleitete Anzeige erhalten
 * (1 = offene Freigabe vorhanden).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Bambu;

defined( 'ABSPATH' ) || exit;

/**
 * Freigaben je Drucker.
 */
class BedReleaseRepository {

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_bambu_bed_releases';
	}

	/**
	 * Offene (unverbrauchte, nicht verfallene) Freigabe eines Druckers.
	 *
	 * @param string $printer_id Drucker.
	 * @return object|null
	 */
	public static function open_for( $printer_id ) {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE printer_id = %s AND consumed_by_job IS NULL AND voided_at IS NULL ORDER BY id ASC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(string) $printer_id
			)
		);
	}

	/**
	 * Freigabe anlegen. Ist schon eine offene da, bleibt es bei ihr (ein
	 * Doppelklick oder eine wiederholte Meldung erzeugt keine zweite).
	 *
	 * @param string $printer_id Drucker.
	 * @return int Freigabe-ID.
	 */
	public static function issue( $printer_id ) {
		global $wpdb;

		$open = self::open_for( $printer_id );

		if ( $open ) {
			return (int) $open->id;
		}

		$wpdb->insert(
			self::table(),
			array(
				'printer_id' => (string) $printer_id,
				'created_at' => current_time( 'mysql', true ),
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Freigabe verbrauchen: ein bedingtes UPDATE. Gelingt es nicht, gab es
	 * keine unverbrauchte Freigabe – dann gibt es auch keinen Job.
	 *
	 * @param string $printer_id Drucker.
	 * @param int    $job_id     Job, der sie verbraucht.
	 * @return bool
	 */
	public static function consume( $printer_id, $job_id ) {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET consumed_by_job = %d, consumed_at = %s' // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				. ' WHERE printer_id = %s AND consumed_by_job IS NULL AND voided_at IS NULL ORDER BY id ASC LIMIT 1',
				(int) $job_id,
				current_time( 'mysql', true ),
				(string) $printer_id
			)
		);

		if ( (int) $updated > 0 ) {
			self::sync_display( $printer_id );
		}

		return (int) $updated > 0;
	}

	/**
	 * Offene Freigabe verfallen lassen: Ein Druck hat begonnen (auch von
	 * Hand), die Platte ist belegt, eine alte Meldung gilt nicht mehr.
	 *
	 * @param string $printer_id Drucker.
	 */
	public static function void_open( $printer_id ) {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET voided_at = %s WHERE printer_id = %s AND consumed_by_job IS NULL AND voided_at IS NULL', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				current_time( 'mysql', true ),
				(string) $printer_id
			)
		);
	}

	/**
	 * Hat dieser Job eine Freigabe verbraucht?
	 *
	 * @param int $job_id Job.
	 * @return bool
	 */
	public static function consumed_by( $job_id ) {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . self::table() . ' WHERE consumed_by_job = %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $job_id
			)
		) > 0;
	}

	/**
	 * Altbestand nach dem Update auf die Freigaben (DB 81): Ein Drucker, der
	 * schon vorher als „Platte frei“ markiert war, bekommt genau eine offene
	 * Freigabe. Sonst holte die Bridge nie wieder einen Druck ab, und der
	 * Knopf „Platte ist frei“ erschien nicht, weil die Anzeige „frei“ sagte.
	 *
	 * @return int Wie viele Drucker eine Freigabe bekommen haben.
	 */
	public static function backfill_from_display() {
		global $wpdb;

		$ids = $wpdb->get_col( 'SELECT printer_id FROM ' . BambuPrinterRepository::table() . ' WHERE bed_clear = 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n   = 0;

		foreach ( (array) $ids as $printer_id ) {
			if ( ! self::open_for( (string) $printer_id ) ) {
				self::issue( (string) $printer_id );
				++$n;
			}
		}

		return $n;
	}

	/**
	 * Abgeleitete Anzeige `bambu_printers.bed_clear` nachziehen.
	 *
	 * @param string $printer_id Drucker.
	 */
	public static function sync_display( $printer_id ) {
		global $wpdb;

		$wpdb->update(
			BambuPrinterRepository::table(),
			array( 'bed_clear' => self::open_for( $printer_id ) ? 1 : 0 ),
			array( 'printer_id' => (string) $printer_id )
		);
	}
}
