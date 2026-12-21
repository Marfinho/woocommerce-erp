<?php
/**
 * Pausenuhr: Zeit, in der ein Druck angehalten ist, zählt nicht als Druckzeit.
 *
 * Der Drucker meldet „pause“ (Filament leer, Fehlercode, von Hand angehalten).
 * Solange das gilt, läuft die Maschine nicht: Die Zeit gehört weder in die Ist-Dauer
 * noch in Kosten, Betriebsstunden und das Wartungsintervall. Die Uhr merkt sich die
 * Summe der abgeschlossenen Pausen und den Beginn einer offenen Pause.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Reine Rechenlogik ohne Datenbank.
 */
class PauseClock {

	/**
	 * Hält der Drucker gerade an? Pause oder Fehlercode bei laufendem Druck.
	 *
	 * @param string $status     gcode_state (z. B. running, pause).
	 * @param string $last_error Fehlertext der Bridge (leer = kein Fehler).
	 * @return bool
	 */
	public static function is_paused( $status, $last_error = '' ) {
		$status = strtolower( trim( (string) $status ) );

		if ( 'pause' === $status ) {
			return true;
		}

		return in_array( $status, array( 'running', 'prepare', 'slicing' ), true ) && '' !== trim( (string) $last_error );
	}

	/**
	 * Uhr weiterstellen.
	 *
	 * @param int         $paused_s Summe der abgeschlossenen Pausen in Sekunden.
	 * @param string|null $pause_at Beginn der offenen Pause (GMT-Datetime) oder leer.
	 * @param bool        $paused   Ist der Drucker jetzt angehalten?
	 * @param string      $now      Jetzt (GMT-Datetime).
	 * @return array {paused_s, pause_at}
	 */
	public static function step( $paused_s, $pause_at, $paused, $now ) {
		$paused_s = max( 0, (int) $paused_s );

		if ( $paused ) {
			return array( 'paused_s' => $paused_s, 'pause_at' => $pause_at ? $pause_at : $now );
		}

		if ( $pause_at ) {
			$paused_s += self::seconds( $pause_at, $now );
		}

		return array( 'paused_s' => $paused_s, 'pause_at' => null );
	}

	/**
	 * Gesamte Pausenzeit bis zu einem Zeitpunkt, eine offene Pause eingerechnet.
	 *
	 * @param int         $paused_s Summe der abgeschlossenen Pausen.
	 * @param string|null $pause_at Beginn der offenen Pause.
	 * @param string      $until    Zeitpunkt (GMT-Datetime), meist das Druckende.
	 * @return int Sekunden.
	 */
	public static function total( $paused_s, $pause_at, $until ) {
		return max( 0, (int) $paused_s ) + ( $pause_at ? self::seconds( $pause_at, $until ) : 0 );
	}

	/**
	 * Druckzeit in Minuten ohne Pausen, nie negativ.
	 *
	 * @param string|null $from     Druckstart (GMT-Datetime).
	 * @param string|null $to       Druckende (GMT-Datetime).
	 * @param int         $paused_s Pausenzeit in Sekunden.
	 * @return float
	 */
	public static function net_minutes( $from, $to, $paused_s ) {
		return max( 0.0, ( self::seconds( $from, $to ) - max( 0, (int) $paused_s ) ) / 60.0 );
	}

	/**
	 * Sekunden zwischen zwei GMT-Datetimes, nie negativ.
	 *
	 * @param string|null $from Beginn.
	 * @param string|null $to   Ende.
	 * @return int
	 */
	protected static function seconds( $from, $to ) {
		if ( ! $from || ! $to ) {
			return 0;
		}

		$a = strtotime( $from . ' UTC' );
		$b = strtotime( $to . ' UTC' );

		return $a && $b && $b > $a ? (int) ( $b - $a ) : 0;
	}
}
