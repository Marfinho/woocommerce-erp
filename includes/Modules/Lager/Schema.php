<?php
/**
 * Tabellen des Moduls Lager-Hub – und ihr Rückbau.
 *
 * Das Modul legt drei kleine Tabellen an und erweitert die vorhandenen
 * Picklisten (lw16_picklists / lw16_picklist_items) um wenige Spalten.
 * Bewusst kein zweites Picklisten-Konzept: Die Lagerbuchung beim
 * Bestellabschluss holt sich ihren Lagerplatz weiterhin aus denselben
 * Tabellen, und die bestehenden ERP-Seiten zeigen die Listen mit an.
 *
 * - lager_ort       Schnappschuss des Hubs: in welchen Behältern liegt ein
 *                   Artikel je Farbe (der Hub ist dafür führend).
 * - lager_buchung   Journal aller Buchungen des Hubs, eindeutig je UUID –
 *                   macht den Sync idempotent.
 * - lager_aenderung Änderungsmarke je Artikel: liefert `?seit=` und den
 *                   ETag von GET artikel über einen einzigen Index.
 * - picklist_orders Welche Bestellungen auf welcher Liste stehen, mit
 *                   Bestellnummer und Kunde zum Zeitpunkt der Anlage
 *                   (die Schnittstelle liefert sie ohne Bestellung zu laden).
 *
 * Die Definitionen sind dbDelta-tauglich und werden vom Installer
 * mitgeführt (DB_VERSION 63). rueckbau() entfernt genau das wieder.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager;

defined( 'ABSPATH' ) || exit;

/**
 * CREATE-TABLE-Anweisungen, Erstbefüllung und Rückbau.
 */
class Schema {

	/**
	 * Neue Spalten der vorhandenen Tabelle lw16_picklists.
	 */
	const PICKLIST_COLUMNS = array( 'wc_order_id', 'typ', 'version', 'updated_at', 'flag' );

	/**
	 * Neue Spalten der vorhandenen Tabelle lw16_picklist_items.
	 */
	const ITEM_COLUMNS = array( 'origin', 'orders_json' );

	/**
	 * Neue Indizes der vorhandenen Tabelle lw16_picklists.
	 */
	const PICKLIST_KEYS = array( 'status_updated', 'typ_updated', 'wc_order_id' );

	/**
	 * Eigene Tabellen (ohne Präfix lw16_).
	 */
	const OWN_TABLES = array( 'lager_ort', 'lager_buchung', 'lager_aenderung', 'picklist_orders' );

	/**
	 * Eigene Tabellen des Moduls.
	 *
	 * Die Erweiterung der Picklisten steht in der Definition von
	 * Betrieb\Schema – dbDelta braucht die vollständige Tabelle an einer Stelle.
	 *
	 * @param string $p               Präfix inkl. lw16_.
	 * @param string $charset_collate Zeichensatz-Klausel.
	 * @return string[]
	 */
	public static function tables( $p, $charset_collate ) {
		$t = array();

		$t[] = "CREATE TABLE {$p}lager_ort (
			artikel_id BIGINT UNSIGNED NOT NULL,
			farbe VARCHAR(50) NOT NULL DEFAULT '',
			orte_json TEXT NULL,
			menge_physisch DECIMAL(10,3) NOT NULL DEFAULT 0,
			aktualisiert DATETIME NOT NULL,
			PRIMARY KEY  (artikel_id, farbe),
			KEY aktualisiert (aktualisiert)
		) {$charset_collate};";

		$t[] = "CREATE TABLE {$p}lager_buchung (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			zeit DATETIME NOT NULL,
			artikel_id BIGINT UNSIGNED NOT NULL,
			farbe VARCHAR(50) NOT NULL DEFAULT '',
			menge_delta DECIMAL(10,3) NOT NULL DEFAULT 0,
			art VARCHAR(20) NOT NULL,
			behaelter_id VARCHAR(64) NULL,
			pickliste_id BIGINT UNSIGNED NULL,
			order_id BIGINT UNSIGNED NULL,
			quelle VARCHAR(30) NOT NULL DEFAULT 'hub',
			bewegung_id BIGINT UNSIGNED NULL,
			verarbeitet DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY artikel_id (artikel_id),
			KEY order_id (order_id),
			KEY verarbeitet (verarbeitet)
		) {$charset_collate};";

		$t[] = "CREATE TABLE {$p}lager_aenderung (
			artikel_id BIGINT UNSIGNED NOT NULL,
			geaendert DATETIME NOT NULL,
			PRIMARY KEY  (artikel_id),
			KEY geaendert (geaendert, artikel_id)
		) {$charset_collate};";

		$t[] = "CREATE TABLE {$p}picklist_orders (
			picklist_id BIGINT UNSIGNED NOT NULL,
			wc_order_id BIGINT UNSIGNED NOT NULL,
			nummer VARCHAR(40) NULL,
			kunde VARCHAR(190) NULL,
			PRIMARY KEY  (picklist_id, wc_order_id),
			KEY wc_order_id (wc_order_id)
		) {$charset_collate};";

		return $t;
	}

	/**
	 * Tabellen anlegen bzw. nachziehen (auch nach einem Rückbau).
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$p       = $wpdb->prefix . 'lw16_';
		$charset = $wpdb->get_charset_collate();
		$tables  = self::tables( $p, $charset );

		// Die Picklisten-Definition kommt aus Betrieb\Schema, damit es nur eine gibt.
		foreach ( \Lindenweg16\Modules\Betrieb\Schema::tables( $p, $charset ) as $sql ) {
			if ( false !== strpos( $sql, "{$p}picklists (" ) || false !== strpos( $sql, "{$p}picklist_items (" ) ) {
				$tables[] = $sql;
			}
		}

		dbDelta( $tables );
		self::seed();
		Einstellungen::ensure_role();
	}

	/**
	 * Änderungsmarken für alle vorhandenen Artikel setzen.
	 *
	 * Ohne Marke tauchte ein Artikel in GET artikel erst nach seiner ersten
	 * Änderung auf. INSERT IGNORE: vorhandene Marken bleiben, wie sie sind.
	 */
	public static function seed() {
		global $wpdb;

		$marken  = $wpdb->prefix . 'lw16_lager_aenderung';
		$artikel = $wpdb->prefix . 'lw16_articles';

		$wpdb->query( "INSERT IGNORE INTO {$marken} (artikel_id, geaendert) SELECT id, UTC_TIMESTAMP() FROM {$artikel}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Rückbau: eigene Tabellen, neue Spalten, Rolle und Einstellungen weg.
	 *
	 * Die Picklisten selbst bleiben stehen (sie gehören dem Modul Betrieb);
	 * Listen, die der Hub angelegt hat, werden dabei zu gewöhnlichen Listen.
	 * Das Journal lw16_lager_buchung geht mit – vorher exportieren, wenn es
	 * noch gebraucht wird. Bestandsbewegungen im Konto bleiben unberührt.
	 *
	 * @return string[] Was entfernt wurde.
	 */
	public static function rueckbau() {
		global $wpdb;

		$done = array();
		$p    = $wpdb->prefix . 'lw16_';

		foreach ( self::OWN_TABLES as $name ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$p}{$name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuerySchemaChange
			$done[] = $p . $name;
		}

		foreach ( self::PICKLIST_KEYS as $key ) {
			if ( self::has_index( $p . 'picklists', $key ) ) {
				$wpdb->query( "ALTER TABLE `{$p}picklists` DROP INDEX `{$key}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuerySchemaChange
			}
		}

		foreach ( array( 'picklists' => self::PICKLIST_COLUMNS, 'picklist_items' => self::ITEM_COLUMNS ) as $table => $columns ) {
			foreach ( $columns as $column ) {
				if ( self::has_column( $p . $table, $column ) ) {
					$wpdb->query( "ALTER TABLE `{$p}{$table}` DROP COLUMN `{$column}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuerySchemaChange
					$done[] = $p . $table . '.' . $column;
				}
			}
		}

		Einstellungen::remove_role();
		delete_option( Einstellungen::OPTION );
		delete_option( Einstellungen::OPTION_KONTAKT );

		return $done;
	}

	/**
	 * Sind die Tabellen des Moduls da?
	 *
	 * @return bool
	 */
	public static function installed() {
		global $wpdb;
		$table = $wpdb->prefix . 'lw16_lager_buchung';

		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Gibt es die Spalte?
	 *
	 * @param string $table  Tabelle.
	 * @param string $column Spalte.
	 * @return bool
	 */
	protected static function has_column( $table, $column ) {
		global $wpdb;

		return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Gibt es den Index?
	 *
	 * @param string $table Tabelle.
	 * @param string $key   Index.
	 * @return bool
	 */
	protected static function has_index( $table, $key ) {
		global $wpdb;

		return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}
}
