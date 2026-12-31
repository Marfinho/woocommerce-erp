<?php
/**
 * Tabelle des Redaktionsplans.
 *
 * Enthält Beiträge für Instagram. Kundendaten kommen darin nicht vor.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Redaktion;

defined( 'ABSPATH' ) || exit;

/**
 * Liefert die CREATE-TABLE-Anweisung für den dbDelta-Durchlauf.
 */
class Schema {

	/**
	 * Tabellendefinitionen.
	 *
	 * @param string $p               Präfix inklusive lw16_.
	 * @param string $charset_collate Zeichensatz der Installation.
	 * @return array
	 */
	public static function tables( $p, $charset_collate ) {
		return array(
			"CREATE TABLE {$p}redaktion_beitraege (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			art VARCHAR(16) NOT NULL DEFAULT 'reel',
			titel VARCHAR(190) NOT NULL DEFAULT '',
			text TEXT NOT NULL,
			medien VARCHAR(255) NOT NULL DEFAULT '',
			termin DATETIME NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'entwurf',
			container_id VARCHAR(64) NOT NULL DEFAULT '',
			media_id VARCHAR(64) NOT NULL DEFAULT '',
			fehler VARCHAR(255) NOT NULL DEFAULT '',
			freigabe_von BIGINT UNSIGNED NOT NULL DEFAULT 0,
			veroeffentlicht DATETIME NULL,
			zahlen TEXT NULL,
			zahlen_stand DATETIME NULL,
			geaendert DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY status_termin (status, termin)
		) {$charset_collate};",
		);
	}
}
