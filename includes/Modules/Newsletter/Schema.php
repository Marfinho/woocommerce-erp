<?php
/**
 * Tabellen des Newsletters: Sendungen und Warteschlange.
 *
 * In der Warteschlange steht je Sendung und Adresse eine Zeile, aber keine IP-Adresse
 * und kein Öffnungs- oder Klickverfolgung. Zeilen werden 90 Tage nach Ende der Sendung gelöscht.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * CREATE-TABLE-Anweisungen für dbDelta.
 */
class Schema {

	/**
	 * @param string $p               Präfix inklusive lw16_.
	 * @param string $charset_collate Zeichensatz.
	 * @return array
	 */
	public static function tables( $p, $charset_collate ) {
		$t = array();

		$t[] = "CREATE TABLE {$p}newsletter_sends (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			betreff VARCHAR(190) NOT NULL DEFAULT '',
			inhalt LONGTEXT NULL,
			segment VARCHAR(20) NOT NULL DEFAULT 'alle',
			utm_campaign VARCHAR(64) NOT NULL DEFAULT '',
			status VARCHAR(12) NOT NULL DEFAULT 'entwurf',
			total INT UNSIGNED NOT NULL DEFAULT 0,
			sent INT UNSIGNED NOT NULL DEFAULT 0,
			failed INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			started_at DATETIME NULL,
			finished_at DATETIME NULL,
			PRIMARY KEY  (id),
			KEY status (status)
		) {$charset_collate};";

		$t[] = "CREATE TABLE {$p}newsletter_queue (
			send_id BIGINT UNSIGNED NOT NULL,
			email VARCHAR(190) NOT NULL,
			status VARCHAR(12) NOT NULL DEFAULT 'offen',
			sent_at DATETIME NULL,
			fehler VARCHAR(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (send_id, email),
			KEY send_status (send_id, status)
		) {$charset_collate};";

		return $t;
	}
}
