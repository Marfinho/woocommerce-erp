<?php
/**
 * Tabelle der Kontaktanfragen aus dem Kontaktformular.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Kontakt;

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
		return array(
			"CREATE TABLE {$p}kontaktanfragen (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(120) NOT NULL DEFAULT '',
				email VARCHAR(190) NOT NULL DEFAULT '',
				nachricht TEXT NULL,
				status VARCHAR(12) NOT NULL DEFAULT 'neu',
				mail_ok TINYINT(1) NOT NULL DEFAULT 0,
				einwilligung_am DATETIME NOT NULL,
				erstellt_am DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY email (email)
			) {$charset_collate};",
		);
	}
}
