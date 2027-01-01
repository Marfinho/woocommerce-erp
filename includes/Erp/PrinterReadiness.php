<?php
/**
 * Ist der Drucker bereit für einen automatischen Start?
 *
 * Nach „Platte frei“ startet die Bridge den nächsten Job von selbst. Das
 * darf nicht auf einem Drucker passieren, der pausiert, einen Fehlercode
 * meldet, offline ist oder dessen Wartung überfällig ist. Die Regel selbst
 * (`evaluate`) ist rein und ohne Datenbank testbar.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

use Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository;
use Lindenweg16\Modules\Betrieb\MaintenanceRepository;
use Lindenweg16\Modules\Betrieb\PrinterRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Sperren für den automatischen Start.
 */
class PrinterReadiness {

	/**
	 * Fehlercodes, die nur „am Display abgebrochen“ heißen (wie in bambu_bridge.py).
	 */
	const CANCEL_CODES = array( 50348044 );

	/**
	 * Option mit dem letzten Sperrgrund je Drucker (für die Anzeige).
	 */
	const REASON_OPTION = 'lw16_auto_start_block';

	/**
	 * Reine Regel.
	 *
	 * @param array $f {enabled, online, status, last_error, overdue (string[])}.
	 * @return string[] Sperrgründe; leer = bereit.
	 */
	public static function evaluate( array $f ) {
		$reasons = array();
		$status  = strtolower( trim( (string) ( isset( $f['status'] ) ? $f['status'] : '' ) ) );
		$error   = trim( (string) ( isset( $f['last_error'] ) ? $f['last_error'] : '' ) );

		if ( empty( $f['enabled'] ) ) {
			$reasons[] = __( 'Automatischer Start ist ausgeschaltet.', 'lindenweg16' );
		}

		if ( empty( $f['online'] ) ) {
			$reasons[] = __( 'Drucker ist offline.', 'lindenweg16' );
		}

		if ( 'pause' === $status ) {
			$reasons[] = __( 'Drucker ist pausiert.', 'lindenweg16' );
		}

		$code = preg_match( '/(\d{6,})/', $error, $m ) ? (int) $m[1] : 0;

		if ( $code && ! in_array( $code, self::CANCEL_CODES, true ) ) {
			/* translators: %s: Fehlercode. */
			$reasons[] = sprintf( __( 'Drucker meldet Fehlercode %s.', 'lindenweg16' ), (string) $code );
		} elseif ( '' !== $error && ! $code ) {
			/* translators: %s: Fehlertext. */
			$reasons[] = sprintf( __( 'Drucker meldet einen Fehler: %s', 'lindenweg16' ), $error );
		} elseif ( 'failed' === $status && ! $code ) {
			$reasons[] = __( 'Der letzte Druck ist fehlgeschlagen.', 'lindenweg16' );
		}

		foreach ( (array) ( isset( $f['overdue'] ) ? $f['overdue'] : array() ) as $reason ) {
			$reasons[] = (string) $reason;
		}

		return $reasons;
	}

	/**
	 * Sperrgründe eines Bambu-Druckers (liest Datenbank).
	 *
	 * @param object $printer       Datensatz aus bambu_printers.
	 * @param bool   $ignore_switch Schalter „Automatischer Start“ nicht werten (fürs Planen).
	 * @return string[]
	 */
	public static function reasons( $printer, $ignore_switch = false ) {
		$overdue = array();

		if ( ! empty( $printer->geraet_id ) ) {
			$device = PrinterRepository::find( (int) $printer->geraet_id );

			if ( $device ) {
				$overdue = MaintenanceRepository::reasons_for( $device, true );
			}
		}

		return self::evaluate(
			array(
				'enabled'    => $ignore_switch || ! empty( Workflow::settings()['auto_start'] ),
				'online'     => BambuPrinterRepository::is_online( $printer ),
				'status'     => $printer->status,
				'last_error' => $printer->last_error,
				'overdue'    => $overdue,
			)
		);
	}

	/**
	 * Gründe merken, damit die Oberfläche sie zeigen kann.
	 *
	 * @param string   $printer_id Drucker.
	 * @param string[] $reasons    Gründe (leer löscht).
	 */
	public static function remember( $printer_id, array $reasons ) {
		$all = (array) get_option( self::REASON_OPTION, array() );

		if ( $reasons ) {
			$all[ (string) $printer_id ] = array( 'at' => time(), 'reasons' => array_values( $reasons ) );
		} else {
			unset( $all[ (string) $printer_id ] );
		}

		update_option( self::REASON_OPTION, $all, false );
	}

	/**
	 * Zu alte wartende Jobs aussortieren.
	 *
	 * @param array $jobs     Job-Datensätze (created_at in GMT).
	 * @param int   $now      Zeitpunkt (Unix).
	 * @param int   $max_h    Höchstalter in Stunden, 0 = kein Limit.
	 * @param int[] $released Jobs, die trotz Alter starten sollen.
	 * @return array
	 */
	public static function fresh_jobs( array $jobs, $now, $max_h, array $released = array() ) {
		return array_values(
			array_filter(
				$jobs,
				static function ( $job ) use ( $now, $max_h, $released ) {
					return ! self::is_stale( $job, $now, $max_h, $released );
				}
			)
		);
	}

	/**
	 * Reine Regel: Wartet der Job zu lange, um noch von selbst zu starten?
	 *
	 * @param object $job      Job-Datensatz (created_at in GMT).
	 * @param int    $now      Zeitpunkt (Unix).
	 * @param int    $max_h    Höchstalter in Stunden, 0 = kein Limit.
	 * @param int[]  $released Jobs, die trotz Alter starten sollen.
	 * @return bool
	 */
	public static function is_stale( $job, $now, $max_h, array $released = array() ) {
		if ( $max_h <= 0 || ( isset( $job->id ) && in_array( (int) $job->id, $released, true ) ) ) {
			return false;
		}

		$created = isset( $job->created_at ) ? strtotime( $job->created_at . ' UTC' ) : 0;

		return $created && ( $now - $created ) > $max_h * 3600;
	}

	/**
	 * Reine Regel: Darf jetzt die nächste Platte angeordnet und geslict werden?
	 *
	 * Nicht auf Vorrat: erst wenn der Drucker druckbereit ist (Platte frei
	 * gemeldet, gesund) oder in höchstens `lead` Minuten fertig wird.
	 *
	 * @param array $f {health (string[]), open (int), bed_clear (bool), printing (bool), remaining (int|null), lead (int)}.
	 * @return array {go (bool), reason (string)}
	 */
	public static function slice_gate( array $f ) {
		if ( ! empty( $f['health'] ) ) {
			return array( 'go' => false, 'reason' => implode( ' ', (array) $f['health'] ) );
		}

		if ( ! empty( $f['open'] ) ) {
			return array( 'go' => false, 'reason' => __( 'Eine Platte wartet schon auf den Druck.', 'lindenweg16' ) );
		}

		if ( ! empty( $f['bed_clear'] ) ) {
			return array( 'go' => true, 'reason' => '' );
		}

		if ( ! empty( $f['printing'] ) ) {
			$left = isset( $f['remaining'] ) ? $f['remaining'] : null;
			$lead = (int) ( isset( $f['lead'] ) ? $f['lead'] : 0 );

			if ( null !== $left && (int) $left <= $lead ) {
				return array( 'go' => true, 'reason' => '' );
			}

			return array(
				'go'     => false,
				/* translators: 1: Restminuten, 2: Vorlauf in Minuten. */
				'reason' => null === $left
					? __( 'Drucker druckt noch, Restzeit unbekannt.', 'lindenweg16' )
					: sprintf( __( 'Drucker druckt noch %1$d Min.; geslict wird ab %2$d Min. vor dem Ende.', 'lindenweg16' ), (int) $left, $lead ),
			);
		}

		return array( 'go' => false, 'reason' => __( 'Platte noch nicht frei gemeldet.', 'lindenweg16' ) );
	}

	/**
	 * Planungs-Gate eines Bambu-Druckers (liest Datenbank).
	 *
	 * @param object $printer Datensatz aus bambu_printers.
	 * @return array {go, reason}
	 */
	public static function gate_for( $printer ) {
		$open = 0;

		foreach ( \Lindenweg16\Erp\RunRepository::active() as $run ) {
			if ( isset( $run['bambu_printer'] ) && (string) $run['bambu_printer'] === (string) $printer->printer_id
				&& in_array( $run['status'], array( RunFlow::FREIGEGEBEN, RunFlow::RUESTEN ), true ) ) {
				++$open;
			}
		}

		return self::slice_gate(
			array(
				'health'    => self::reasons( $printer, true ),
				'open'      => $open,
				'bed_clear' => BambuPrinterRepository::bed_is_clear( $printer ),
				'printing'  => BambuPrinterRepository::is_printing_status( $printer->status ),
				'remaining' => isset( $printer->remaining_minutes ) && null !== $printer->remaining_minutes ? (int) $printer->remaining_minutes : null,
				'lead'      => (int) Workflow::settings()['auto_slice_lead_min'],
			)
		);
	}

	/**
	 * Für die Startseite: Was passiert als Nächstes an jedem Drucker – oder warum nichts?
	 *
	 * @return array Liste aus {drucker, ton (ok|warn|idle), text}.
	 */
	public static function summary() {
		$out = array();

		foreach ( BambuPrinterRepository::all() as $printer ) {
			if ( empty( $printer->active ) ) {
				continue;
			}

			$name   = (string) $printer->name;
			$health = self::reasons( $printer );
			$open   = null;

			foreach ( \Lindenweg16\Erp\RunRepository::active() as $run ) {
				if ( isset( $run['bambu_printer'] ) && (string) $run['bambu_printer'] === (string) $printer->printer_id
					&& in_array( $run['status'], array( RunFlow::FREIGEGEBEN, RunFlow::RUESTEN ), true ) ) {
					$open = $run;
					break;
				}
			}

			$job   = $open && ! empty( $open['plate_job_id'] ) ? PlateQueue::queued_job_for_plate( (string) $printer->printer_id, (int) $open['plate_job_id'] ) : null;
			$stale = $job && PlateQueue::job_is_stale( $job );

			if ( $health ) {
				$text = sprintf( /* translators: %s: Gründe. */ __( 'Automatischer Start gesperrt: %s', 'lindenweg16' ), implode( ' ', $health ) );
				$tone = 'warn';
			} elseif ( $stale ) {
				/* translators: 1: Plattennummer, 2: Stunden. */
				$text = sprintf( __( 'Platte %1$d wartet länger als %2$d Stunden und startet nicht von selbst. Öffne die Platte und tippe „Trotzdem starten“.', 'lindenweg16' ), (int) $open['id'], PlateQueue::max_age_hours() );
				$tone = 'warn';
			} elseif ( $open ) {
				$text = BambuPrinterRepository::bed_is_clear( $printer )
					? sprintf( /* translators: %d: Plattennummer. */ __( 'Nächster Druck: Platte %d – startet, sobald sie geslict ist.', 'lindenweg16' ), (int) $open['id'] )
					: sprintf( /* translators: %d: Plattennummer. */ __( 'Nächster Druck: Platte %d – startet nach „Platte frei“.', 'lindenweg16' ), (int) $open['id'] );
				$tone = 'ok';
			} else {
				$gate = self::gate_for( $printer );
				$text = $gate['go']
					? __( 'Plant die nächste Platte (oder es gibt keinen Bedarf).', 'lindenweg16' )
					: sprintf( /* translators: %s: Grund. */ __( 'Keine Platte geplant: %s', 'lindenweg16' ), $gate['reason'] );
				$tone = 'idle';
			}

			$out[] = array( 'drucker' => $name, 'ton' => $tone, 'text' => $text );
		}

		return $out;
	}
}
