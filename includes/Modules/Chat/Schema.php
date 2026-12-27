<?php
/**
 * Tabellen des Kunden-Chats.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Chat;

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
			"CREATE TABLE {$p}chats (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				token_hash CHAR(64) NOT NULL DEFAULT '',
				name VARCHAR(120) NOT NULL DEFAULT '',
				email VARCHAR(190) NOT NULL DEFAULT '',
				seite VARCHAR(255) NOT NULL DEFAULT '',
				status VARCHAR(12) NOT NULL DEFAULT 'offen',
				kunde_gelesen BIGINT UNSIGNED NOT NULL DEFAULT 0,
				team_gelesen BIGINT UNSIGNED NOT NULL DEFAULT 0,
				einwilligung_am DATETIME NOT NULL,
				erstellt_am DATETIME NOT NULL,
				geaendert_am DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY token_hash (token_hash),
				KEY status (status),
				KEY email (email)
			) {$charset_collate};",
			"CREATE TABLE {$p}chat_nachrichten (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				chat_id BIGINT UNSIGNED NOT NULL,
				von VARCHAR(8) NOT NULL DEFAULT 'kunde',
				text TEXT NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				erstellt_am DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY chat_id (chat_id, id)
			) {$charset_collate};",
		);
	}
}
