<?php
/**
 * Systemprüfung: Was belastet den Webspace?
 *
 * Ergänzt die Systemprüfung (/lw16/v1/erp/einstellungen/systempruefung) seit
 * 0.111.0 um Befunde zur Serverlast:
 * - ein Pi-Programm schickt noch `wait` > 0 (veraltete Version, Long-Polling),
 * - mehr als 500 fehlgeschlagene Hintergrundaufgaben,
 * - der Live-Takt der Besucherzählung ist an,
 * - eine Option der Datenbank ist größer als 1 MB (wird oft bei jedem Aufruf
 *   mitgeladen, z. B. jetpack_log – solche Optionen gehören ihrem Plugin und
 *   werden hier nur gemeldet, nicht gelöscht).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Core;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\Traffic;
use Lindenweg16\Modules\Betrieb\DevicePoll;

/**
 * Befunde zur Serverlast.
 */
class ServerLoad {

	/**
	 * Ab so vielen fehlgeschlagenen Hintergrundaufgaben gibt es eine Warnung.
	 */
	const FAILED_LIMIT = 500;

	/**
	 * Ab dieser Größe (Bytes) gilt eine Option als zu groß.
	 */
	const OPTION_LIMIT = 1048576;

	/**
	 * Fakten sammeln.
	 *
	 * @return array {legacy, failed, live, big_options}
	 */
	public static function collect() {
		global $wpdb;

		$failed = 0;
		$table  = $wpdb->prefix . 'actionscheduler_actions';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			$failed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'failed'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}

		$big = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT option_name AS name, LENGTH(option_value) AS size, autoload FROM {$wpdb->options} WHERE LENGTH(option_value) > %d ORDER BY size DESC LIMIT 20", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::OPTION_LIMIT
			),
			ARRAY_A
		);

		return array(
			'legacy'      => DevicePoll::legacy_clients(),
			'failed'      => $failed,
			'live'        => 'live' === Traffic::current_mode(),
			'big_options' => $big,
		);
	}

	/**
	 * Befunde aus den Fakten – reine Regel.
	 *
	 * @param array $facts Siehe collect().
	 * @return array Befunde {level, area, text, fix} wie Consistency::check().
	 */
	public static function check( array $facts ) {
		$out   = array();
		$names = array(
			'etikett' => __( 'Etikettendrucker-Client', 'lindenweg16' ),
			'bambu'   => __( 'Bambu-Bridge', 'lindenweg16' ),
			'slicing' => __( 'Slicing-Worker', 'lindenweg16' ),
		);

		foreach ( ( isset( $facts['legacy'] ) ? (array) $facts['legacy'] : array() ) as $key => $row ) {
			$parts  = explode( '|', (string) $key, 2 );
			$client = isset( $names[ $parts[0] ] ) ? $names[ $parts[0] ] : $parts[0];
			$device = isset( $parts[1] ) && 'worker' !== $parts[1] ? ' „' . $parts[1] . '“' : '';

			$out[] = array(
				'level' => 'warnung',
				'area'  => __( 'Serverlast', 'lindenweg16' ),
				/* translators: 1: Programm, 2: Gerät, 3: Sekunden. */
				'text'  => sprintf( __( '%1$s%2$s fragt noch mit Long-Polling (wait=%3$d) – veraltete Version. Der Server wartet seit 0.111.0 nicht mehr.', 'lindenweg16' ), $client, $device, (int) ( isset( $row['wait'] ) ? $row['wait'] : 0 ) ),
				'fix'   => __( 'Auf dem Raspberry Pi die Programmdatei aus dem Ordner raspberry-pi aktualisieren, in der .env LONG_POLL_ENABLED=false setzen und den Dienst neu starten (README, Abschnitt „Abfrage-Takt“).', 'lindenweg16' ),
			);
		}

		$failed = isset( $facts['failed'] ) ? (int) $facts['failed'] : 0;

		if ( $failed > self::FAILED_LIMIT ) {
			$out[] = array(
				'level' => 'warnung',
				'area'  => __( 'Serverlast', 'lindenweg16' ),
				/* translators: %d: Anzahl. */
				'text'  => sprintf( __( '%d fehlgeschlagene Hintergrundaufgaben liegen in der Datenbank.', 'lindenweg16' ), $failed ),
				'fix'   => __( 'Unter WooCommerce → Status → Geplante Aktionen → Fehlgeschlagen nachsehen, welcher Hook scheitert, und die Ursache beheben. Fehlschläge älter als 30 Tage löscht die regelmäßige Bereinigung.', 'lindenweg16' ),
			);
		}

		if ( ! empty( $facts['live'] ) ) {
			$out[] = array(
				'level' => 'warnung',
				'area'  => __( 'Serverlast', 'lindenweg16' ),
				'text'  => __( 'Der Live-Takt der Besucherzählung ist an: Jede offene Seite meldet sich jede Minute beim Server.', 'lindenweg16' ),
				'fix'   => __( 'Nur einschalten, wenn die Live-Anzeige gerade gebraucht wird: Verwaltung → Einstellungen → Plugin → Besucherzählung, Häkchen „Live-Takt“ entfernen.', 'lindenweg16' ),
			);
		}

		foreach ( ( isset( $facts['big_options'] ) ? (array) $facts['big_options'] : array() ) as $opt ) {
			$size = isset( $opt['size'] ) ? (int) $opt['size'] : 0;

			if ( $size <= self::OPTION_LIMIT ) {
				continue;
			}

			$auto  = isset( $opt['autoload'] ) && in_array( (string) $opt['autoload'], array( 'yes', 'on', 'auto', 'auto-on' ), true );
			$out[] = array(
				'level' => 'warnung',
				'area'  => __( 'Serverlast', 'lindenweg16' ),
				/* translators: 1: Option, 2: Größe in MB, 3: Hinweis autoload. */
				'text'  => sprintf( __( 'Die Option „%1$s“ ist %2$s MB groß%3$s.', 'lindenweg16' ), (string) $opt['name'], number_format( $size / 1048576, 1, ',', '.' ), $auto ? __( ' und wird bei jedem Seitenaufruf geladen', 'lindenweg16' ) : '' ),
				'fix'   => __( 'Die Option gehört einem Plugin – nicht von Hand löschen. In dessen Einstellungen das Protokoll leeren oder abschalten (bei jetpack_log: Jetpack-Debug).', 'lindenweg16' ),
			);
		}

		return $out;
	}

	/**
	 * Gesammelt und geprüft.
	 *
	 * @return array
	 */
	public static function findings() {
		return self::check( self::collect() );
	}
}
