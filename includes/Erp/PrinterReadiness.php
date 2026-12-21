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
	 * @param object $printer Datensatz aus bambu_printers.
	 * @return string[]
	 */
	public static function reasons( $printer ) {
		$overdue = array();

		if ( ! empty( $printer->geraet_id ) ) {
			$device = PrinterRepository::find( (int) $printer->geraet_id );

			if ( $device ) {
				$overdue = MaintenanceRepository::reasons_for( $device, true );
			}
		}

		return self::evaluate(
			array(
				'enabled'    => ! empty( Workflow::settings()['auto_start'] ),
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
	 * @param array $jobs  Job-Datensätze (created_at in GMT).
	 * @param int   $now   Zeitpunkt (Unix).
	 * @param int   $max_h Höchstalter in Stunden, 0 = kein Limit.
	 * @return array
	 */
	public static function fresh_jobs( array $jobs, $now, $max_h ) {
		if ( $max_h <= 0 ) {
			return $jobs;
		}

		return array_values(
			array_filter(
				$jobs,
				static function ( $job ) use ( $now, $max_h ) {
					$created = isset( $job->created_at ) ? strtotime( $job->created_at . ' UTC' ) : 0;

					return ! $created || ( $now - $created ) <= $max_h * 3600;
				}
			)
		);
	}
}
