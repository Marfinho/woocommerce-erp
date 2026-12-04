<?php
/**
 * Gemeinsame Regeln für die Job-Abfragen der Raspberry-Pi-Programme.
 *
 * Bis 0.110.0 hielt GET /jobs (Etikettendrucker, Bambu-Bridge,
 * Slicing-Worker) einen PHP-Prozess bis zu 30 Sekunden in einer
 * Warteschleife fest („Long-Polling“). Auf dem Shared Hosting ist die Zahl
 * gleichzeitiger PHP-Prozesse knapp: Drei wartende Pi-Programme belegten
 * dauerhaft drei davon, und Besucher mussten auf einen freien Prozess
 * warten. Seit 0.111.0 antwortet GET /jobs sofort; die Pause zwischen zwei
 * Abfragen macht das Pi-Programm selbst.
 *
 * Diese Klasse bündelt, was alle drei Warteschlangen dafür brauchen:
 * - die Drossel, damit das Freigeben verwaister Jobs höchstens einmal je
 *   Minute läuft statt bei jeder Abfrage,
 * - den Vermerk, dass ein Pi-Programm noch `wait` > 0 schickt (veraltete
 *   Version, siehe Systemprüfung).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Drossel und Altversions-Vermerk der Pi-Abfragen.
 */
class DevicePoll {

	/**
	 * Option mit den Pi-Programmen, die zuletzt noch `wait` > 0 schickten.
	 * Aufbau: "kanal|kennung" => array( 'wait' => int, 'zeit' => int ).
	 */
	const LEGACY_OPTION = 'lw16_pi_wait_alt';

	/**
	 * Wie lange ein Vermerk gilt (Sekunden). Wer so lange kein wait > 0
	 * mehr geschickt hat, gilt als aktualisiert.
	 */
	const LEGACY_KEEP = 2 * DAY_IN_SECONDS;

	/**
	 * Höchstens so oft wird derselbe Vermerk neu geschrieben (Sekunden).
	 */
	const LEGACY_WRITE_EVERY = HOUR_IN_SECONDS;

	/**
	 * Abstand zwischen zwei Läufen von release_stale_locks() (Sekunden).
	 */
	const STALE_LOCK_EVERY = 60;

	/**
	 * Ist ein Durchgang „verwaiste Jobs freigeben“ fällig? Setzt die Sperre
	 * gleich mit: Der nächste Aufruf innerhalb einer Minute bekommt false.
	 *
	 * Die Wartungs-Cronjobs geben verwaiste Jobs ohnehin regelmäßig frei;
	 * die Abfrage der Pi-Programme muss das nicht bei jedem Aufruf tun.
	 *
	 * @param string $channel Warteschlange (etikett, bambu, slicing).
	 * @return bool
	 */
	public static function stale_locks_due( $channel ) {
		$key = 'lw16_stale_' . preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $channel ) );

		if ( get_transient( $key ) ) {
			return false;
		}

		set_transient( $key, 1, self::STALE_LOCK_EVERY );

		return true;
	}

	/**
	 * Vermerken, dass ein Pi-Programm noch Long-Polling verlangt. Schreibt
	 * je Gerät höchstens einmal je Stunde in die Datenbank.
	 *
	 * @param string $channel   Warteschlange.
	 * @param string $device    Kennung des Geräts (Drucker-ID oder „worker“).
	 * @param int    $requested Angeforderte Wartezeit (nach clamp_wait()).
	 * @param int    $now       Zeitpunkt.
	 */
	public static function note_wait( $channel, $device, $requested, $now = null ) {
		$requested = (int) $requested;

		if ( $requested <= 0 ) {
			return;
		}

		$now  = null === $now ? time() : (int) $now;
		$all  = get_option( self::LEGACY_OPTION, array() );
		$all  = is_array( $all ) ? $all : array();
		$key  = (string) $channel . '|' . (string) $device;
		$last = isset( $all[ $key ]['zeit'] ) ? (int) $all[ $key ]['zeit'] : 0;

		if ( $now - $last < self::LEGACY_WRITE_EVERY ) {
			return;
		}

		$all[ $key ] = array(
			'wait' => $requested,
			'zeit' => $now,
		);

		update_option( self::LEGACY_OPTION, self::prune( $all, $now ), false );
	}

	/**
	 * Abgelaufene Vermerke entfernen – reine Regel.
	 *
	 * @param array $all Vermerke.
	 * @param int   $now Zeitpunkt.
	 * @return array
	 */
	public static function prune( array $all, $now ) {
		$out = array();

		foreach ( $all as $key => $row ) {
			if ( is_array( $row ) && isset( $row['zeit'] ) && (int) $now - (int) $row['zeit'] <= self::LEGACY_KEEP ) {
				$out[ $key ] = $row;
			}
		}

		return $out;
	}

	/**
	 * Pi-Programme, die in den letzten zwei Tagen noch `wait` > 0 schickten.
	 *
	 * @param int|null $now Zeitpunkt.
	 * @return array "kanal|kennung" => array( 'wait', 'zeit' ).
	 */
	public static function legacy_clients( $now = null ) {
		$all = get_option( self::LEGACY_OPTION, array() );

		return self::prune( is_array( $all ) ? $all : array(), null === $now ? time() : (int) $now );
	}
}
