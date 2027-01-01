<?php
/**
 * Welche wartende Platte druckt der Bambu-Drucker als Nächstes?
 *
 * Bis 0.126 gab die Warteschlange die Platten strikt in der Reihenfolge
 * ihrer Freigabe heraus. Jetzt entscheidet PlateSchedule nach den
 * Zeitfenstern, in denen jemand die Platte wechseln kann: Platten für offene
 * Bestellungen zuerst, dann die Reihenfolge, mit der alles am frühesten
 * fertig ist. Eine Platte lässt sich von Hand auf „als Nächstes“ setzen.
 *
 * Diese Klasse holt die Daten (wartende Jobs, Druckdauer aus dem G-Code,
 * offene Bestellungen, Einstellungen) und gibt den Plan an Warteschlange
 * und Workflow-Anzeige.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Betrieb\DemandPlanner;
use Lindenweg16\Modules\Betrieb\ModelFile;
use Lindenweg16\Modules\Betrieb\ProductionAllocation;
use Lindenweg16\Modules\Betrieb\Bambu\BambuJobRepository;
use Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository;

/**
 * Plan der wartenden Platten je Drucker.
 */
class PlateQueue {

	/** Option: Bambu-Drucker => Job, der als Nächstes druckt. */
	const PIN_OPTION = 'lw16_platte_als_naechstes';

	/** Option: Jobs, die trotz Höchstalter starten dürfen. */
	const RELEASE_OPTION = 'lw16_job_trotzdem_starten';

	/** Druckdauer, wenn weder G-Code noch Schätzung etwas sagen. */
	const FALLBACK_MINUTES = 60;

	/**
	 * Artikel mit offenem Bedarf aus Bestellungen (je Anfrage einmal).
	 *
	 * @var array|null
	 */
	protected static $order_articles = null;

	/**
	 * Den nächsten Job für die Warteschlange wählen.
	 *
	 * Geht beim Planen etwas schief, gilt die alte Reihenfolge nach Nummer:
	 * Ein Fehler hier darf den Drucker nicht anhalten.
	 *
	 * @param string $printer_id Bambu-Drucker.
	 * @return array Liste mit höchstens einem Job-Datensatz.
	 */
	public static function next_job( $printer_id ) {
		$jobs = PrinterReadiness::fresh_jobs(
			BambuJobRepository::queued_for_printer( $printer_id, 100 ),
			time(),
			self::max_age_hours(),
			self::released_jobs()
		);

		if ( count( $jobs ) <= 1 ) {
			return $jobs;
		}

		try {
			$plan = self::plan_for( $printer_id, $jobs, time(), true );

			if ( $plan['rows'] ) {
				$first = (int) $plan['rows'][0]['id'];

				foreach ( $jobs as $job ) {
					if ( (int) $job->id === $first ) {
						return array( $job );
					}
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return array( $jobs[0] );
	}

	/**
	 * Höchstalter wartender Jobs in Stunden (0 = kein Limit).
	 *
	 * @return int
	 */
	public static function max_age_hours() {
		return (int) Workflow::settings()['auto_start_max_age_h'];
	}

	/**
	 * Jobs, die trotz Höchstalter starten dürfen.
	 *
	 * @return int[]
	 */
	public static function released_jobs() {
		return array_map( 'intval', (array) get_option( self::RELEASE_OPTION, array() ) );
	}

	/**
	 * Einen alten Job für den Start freigeben.
	 *
	 * @param int $job_id Bambu-Job.
	 */
	public static function release_job( $job_id ) {
		$ids   = array_diff( self::released_jobs(), array( (int) $job_id ) );
		$ids[] = (int) $job_id;

		// Nur die letzten 50 merken; ältere Jobs sind längst gedruckt.
		update_option( self::RELEASE_OPTION, array_values( array_slice( $ids, -50 ) ), false );
	}

	/**
	 * Startet dieser wartende Job wegen seines Alters nicht mehr?
	 *
	 * @param object $job Job-Datensatz.
	 * @return bool
	 */
	public static function job_is_stale( $job ) {
		return PrinterReadiness::is_stale( $job, time(), self::max_age_hours(), self::released_jobs() );
	}

	/**
	 * Wartender Job einer Platte auf einem Drucker.
	 *
	 * @param string $printer_id Drucker.
	 * @param int    $plate_id   Plattenauftrag.
	 * @return object|null
	 */
	public static function queued_job_for_plate( $printer_id, $plate_id ) {
		foreach ( (array) BambuJobRepository::queued_for_printer( $printer_id, 100 ) as $job ) {
			if ( ! empty( $job->plate_job_id ) && (int) $job->plate_job_id === (int) $plate_id ) {
				return $job;
			}
		}

		return null;
	}

	/**
	 * Plan eines Druckers für die Anzeige.
	 *
	 * Druckt er gerade, wird der erste Wechsel nach dem Ende des laufenden
	 * Drucks geplant. Ist die Platte schon frei, startet die erste sofort.
	 *
	 * @param string $printer_id Bambu-Drucker.
	 * @return array {rows, finish, start_now}
	 */
	public static function schedule( $printer_id ) {
		$jobs = BambuJobRepository::queued_for_printer( $printer_id, 100 );

		if ( ! $jobs ) {
			return array( 'rows' => array(), 'finish' => null, 'start_now' => false );
		}

		$printer = BambuPrinterRepository::find_by_printer_id( $printer_id );
		$active  = BambuJobRepository::active_for_printer( $printer_id );
		$now     = time();

		if ( $active ) {
			$remaining = null;
			if ( $printer && null !== $printer->remaining_minutes && BambuPrinterRepository::is_printing_status( $printer->status ) ) {
				$remaining = (int) $printer->remaining_minutes;
			} elseif ( null !== $active->remaining_minutes ) {
				$remaining = (int) $active->remaining_minutes;
			}

			// Noch keine Restzeit gemeldet (etwa beim Hochladen): mit der
			// Druckdauer des laufenden Jobs rechnen, abzüglich der Zeit seit Start.
			if ( null === $remaining ) {
				$own       = self::job_minutes( $active )['minutes'];
				$elapsed   = ! empty( $active->started_at ) ? (int) floor( ( $now - (int) strtotime( $active->started_at . ' UTC' ) ) / 60 ) : 0;
				$remaining = max( 0, $own - max( 0, $elapsed ) );
			}

			return self::plan_for( $printer_id, $jobs, $now + max( 0, (int) $remaining ) * 60, false );
		}

		return self::plan_for( $printer_id, $jobs, $now, BambuPrinterRepository::bed_is_clear( $printer ) );
	}

	/**
	 * Plan je Werkstatt-Platte (Run-ID) über alle Drucker.
	 *
	 * @return array Run-ID => {pos, start, end, swap, order, pinned, printer}
	 */
	public static function slots_by_run() {
		$out = array();

		foreach ( (array) BambuPrinterRepository::all() as $printer ) {
			if ( isset( $printer->active ) && ! (int) $printer->active ) {
				continue;
			}

			try {
				$plan = self::schedule( (string) $printer->printer_id );
			} catch ( \Throwable $e ) {
				continue;
			}

			foreach ( $plan['rows'] as $i => $row ) {
				if ( empty( $row['run_id'] ) ) {
					continue;
				}

				$out[ (int) $row['run_id'] ] = array(
					'pos'     => $i + 1,
					'start'   => (int) $row['start'],
					'end'     => (int) $row['end'],
					'swap'    => (int) $row['swap'],
					'minutes' => (int) $row['minutes'],
					'source'  => (string) $row['source'],
					'order'   => (bool) $row['order'],
					'pinned'  => (bool) $row['pinned'],
					'printer' => (string) $printer->printer_id,
					'stale'   => ! empty( $row['stale'] ),
				);
			}
		}

		return $out;
	}

	/**
	 * Plan aus wartenden Jobs rechnen.
	 *
	 * @param string $printer_id Drucker.
	 * @param array  $jobs       Wartende Jobs.
	 * @param int    $start_ts   Erster möglicher Start.
	 * @param bool   $start_now  Erste Platte startet sofort.
	 * @return array {rows, finish, start_now}
	 */
	protected static function plan_for( $printer_id, array $jobs, $start_ts, $start_now ) {
		$settings = Workflow::settings();
		$pin      = self::pinned_job( $printer_id );
		$orders   = self::order_articles();
		$plates   = array();
		$meta     = array();
		$total    = 0;

		foreach ( $jobs as $job ) {
			$run      = ! empty( $job->plate_job_id ) ? RunRepository::find_by_plate( (int) $job->plate_job_id ) : null;
			$duration = self::job_minutes( $job, $run );
			// Priorität „gibt Kunden frei“: Platten mit Auftragsmenge (automatisch
			// geplant) oder mit einem Artikel, den offene Aufträge brauchen.
			$order = $run ? ProductionAllocation::is_order_plate( (array) $run['items'], $orders ) : false;

			$plates[] = array(
				'id'      => (int) $job->id,
				'minutes' => $duration['minutes'],
				'order'   => $order,
				'pinned'  => $pin === (int) $job->id,
			);

			$meta[ (int) $job->id ] = array(
				'run_id'  => $run ? (int) $run['id'] : 0,
				'minutes' => $duration['minutes'],
				'source'  => $duration['source'],
				'stale'   => self::job_is_stale( $job ),
			);

			$total += $duration['minutes'];
		}

		$days      = min( 60, (int) ceil( $total / 1440 ) + 8 );
		$intervals = PlateSchedule::intervals( $settings['print_windows'], (int) $start_ts, $days, wp_timezone(), (int) $settings['window_buffer_min'] );
		$plan      = PlateSchedule::plan( $plates, (int) $start_ts, (bool) $start_now, $intervals );

		foreach ( $plan['rows'] as $i => $row ) {
			$plan['rows'][ $i ] = array_merge( $row, $meta[ (int) $row['id'] ] );
		}

		$plan['start_now'] = (bool) $start_now;

		return $plan;
	}

	/**
	 * Druckdauer eines Jobs: aus dem G-Code, sonst die Schätzung der Platte.
	 *
	 * Die Zahl aus dem geslicten 3MF wird je Job gemerkt - die Datei ändert
	 * sich nicht mehr, und das Auspacken kostet Zeit.
	 *
	 * @param object     $job Job.
	 * @param array|null $run Werkstatt-Platte.
	 * @return array {minutes, source: gcode|schaetzung|vorgabe}
	 */
	public static function job_minutes( $job, $run = null ) {
		$key    = 'lw16_jobmin_' . (int) $job->id;
		$cached = get_transient( $key );

		if ( is_numeric( $cached ) && (int) $cached > 0 ) {
			return array( 'minutes' => (int) $cached, 'source' => 'gcode' );
		}

		$info = ! empty( $job->file_path ) ? ModelFile::slice_info( (string) $job->file_path ) : null;

		if ( $info && ! empty( $info['seconds'] ) ) {
			$minutes = max( 1, (int) round( $info['seconds'] / 60 ) );
			set_transient( $key, $minutes, 30 * DAY_IN_SECONDS );

			return array( 'minutes' => $minutes, 'source' => 'gcode' );
		}

		if ( $run && ! empty( $run['est_minutes'] ) ) {
			return array( 'minutes' => (int) $run['est_minutes'], 'source' => 'schaetzung' );
		}

		return array( 'minutes' => self::FALLBACK_MINUTES, 'source' => 'vorgabe' );
	}

	/**
	 * Artikel, deren offene Bestellungen der Bestand nicht deckt.
	 *
	 * Gerechnet wird über die Stücklisten (ein bestelltes Set braucht seine
	 * Module), aber ohne die Mengen, die schon in Platten stecken: Genau
	 * diese Platten sollen ja als „für Bestellung“ erkannt werden.
	 *
	 * @return array article_id => true
	 */
	public static function order_articles() {
		if ( null !== self::$order_articles ) {
			return self::$order_articles;
		}

		$demands = array_values(
			array_filter(
				DemandPlanner::collect( false ),
				static function ( $d ) {
					return isset( $d['source'] ) && 'bestellung' === $d['source'];
				}
			)
		);

		$out = array();

		if ( $demands ) {
			$ctx            = DemandPlanner::context();
			$ctx['planned'] = array();
			$plan           = DemandPlanner::plan( $demands, $ctx );

			foreach ( $plan['articles'] as $row ) {
				if ( (float) $row['net'] > 0.0005 ) {
					$out[ (int) $row['article_id'] ] = true;
				}
			}
		}

		self::$order_articles = $out;

		return $out;
	}

	/**
	 * Von Hand gewählter Job eines Druckers - nur, solange er noch wartet.
	 *
	 * @param string $printer_id Drucker.
	 * @return int Job-ID oder 0.
	 */
	public static function pinned_job( $printer_id ) {
		$pins = get_option( self::PIN_OPTION, array() );
		$id   = is_array( $pins ) && isset( $pins[ (string) $printer_id ] ) ? (int) $pins[ (string) $printer_id ] : 0;

		if ( ! $id ) {
			return 0;
		}

		$job = BambuJobRepository::find( $id );

		if ( ! $job || 'queued' !== $job->status || (string) $job->printer_id !== (string) $printer_id ) {
			self::set_pin( $printer_id, 0 );
			return 0;
		}

		return $id;
	}

	/**
	 * Job als nächsten setzen oder die Wahl aufheben (0).
	 *
	 * @param string $printer_id Drucker.
	 * @param int    $job_id     Job oder 0.
	 */
	public static function set_pin( $printer_id, $job_id ) {
		$pins = get_option( self::PIN_OPTION, array() );
		$pins = is_array( $pins ) ? $pins : array();

		if ( $job_id ) {
			$pins[ (string) $printer_id ] = (int) $job_id;
		} else {
			unset( $pins[ (string) $printer_id ] );
		}

		update_option( self::PIN_OPTION, $pins, false );
	}
}
