<?php
/**
 * Bedarfszeile je Artikel und Farbe (Tabelle `lw16_supply_demand`).
 *
 * Eine Zeile je Artikel/Farbe mit Auftragsmenge, Lagermenge, brutto, geplant,
 * laufend und netto. Die Zeile wird bei jeder Neuberechnung **überschrieben,
 * nie ergänzt**; Eingeplantes (Platten der Werkstatt, Bambu-Aufträge) wird
 * abgezogen. Wer zweimal rechnet, bekommt dasselbe Ergebnis – es entsteht keine
 * Doppelplanung.
 *
 * Neu gerechnet wird nach jeder Bestandsänderung und jeder Änderung an offenen
 * Aufträgen (gesammelt am Ende der Anfrage, Hook wie `OrderIntake`) sowie
 * stündlich per Scheduler. Die Mengenformel steht in
 * `ProductionAllocation::demand_row()` und `DemandPlanner::net_split()`.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

use Lindenweg16\Core\Log;
use Lindenweg16\Core\Scheduler;
use Lindenweg16\Erp\RunFlow;
use Lindenweg16\Erp\RunRepository;
use Lindenweg16\Erp\Workflow;
use Lindenweg16\Modules\Betrieb\Bambu\BambuJobRepository;
use Lindenweg16\Modules\Betrieb\Nesting\PlateJobRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Bedarfszeilen berechnen, speichern und lesen.
 */
class SupplyDemand {

	/**
	 * Bambu-Aufträge, die noch nicht gedruckt sind.
	 */
	const JOB_PLANNED = array( 'wartet_fach', 'queued' );

	/**
	 * Bambu-Aufträge, die gerade laufen (oder deren Ausgang unklar ist).
	 */
	const JOB_RUNNING = array( 'claimed', 'uploading', 'printing', 'unklar' );

	/**
	 * Wartet eine Neuberechnung auf das Ende der Anfrage?
	 *
	 * @var bool
	 */
	protected static $dirty = false;

	/**
	 * Ist der Abschluss am Ende der Anfrage angemeldet?
	 *
	 * @var bool
	 */
	protected static $armed = false;

	/**
	 * Läuft gerade eine Neuberechnung (Schutz gegen Schleifen)?
	 *
	 * @var bool
	 */
	protected static $running = false;

	/**
	 * Ist der Druck dieser Platte laut Bridge fehlgeschlagen oder storniert?
	 *
	 * @param array $run Platte.
	 * @return bool
	 */
	public static function print_failed( array $run ) {
		if ( empty( $run['plate_job_id'] ) ) {
			return false;
		}

		$plate = PlateJobRepository::find( (int) $run['plate_job_id'] );
		$job   = $plate && ! empty( $plate->bambu_job_id ) ? BambuJobRepository::find( (int) $plate->bambu_job_id ) : null;

		return $job && in_array( (string) $job->status, array( 'failed', 'cancelled' ), true );
	}

	/**
	 * Hooks anmelden.
	 */
	public static function register() {
		add_action( 'lw16_betrieb_stock_booked', array( __CLASS__, 'mark' ), 30, 0 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'mark' ), 30, 0 );
		add_action( Scheduler::HOOK_SHOP_STOCK, array( __CLASS__, 'cron' ), 40, 0 );
		add_action( AutoPlanner::HOOK_PRINTER, array( __CLASS__, 'cron_printer' ), 10, 1 );
	}

	/**
	 * Für einen Drucker neu rechnen und planen (nach „Platte frei“ oder kurz vor Druckende).
	 *
	 * @param string $printer_id Bambu-Drucker.
	 */
	public static function cron_printer( $printer_id ) {
		self::refresh( (string) $printer_id );
	}

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_supply_demand';
	}

	/**
	 * Eine Bestands- oder Auftragsänderung vormerken.
	 */
	public static function mark() {
		self::$dirty = true;

		if ( ! self::$armed ) {
			self::$armed = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 8 );
		}
	}

	/**
	 * Vorgemerkte Änderungen verarbeiten: Bedarf neu rechnen, dann planen.
	 */
	public static function flush() {
		if ( ! self::$dirty ) {
			return;
		}

		self::$dirty = false;
		self::refresh();
	}

	/**
	 * Stündlicher Lauf.
	 */
	public static function cron() {
		self::refresh();
	}

	/**
	 * Bedarf neu rechnen und, wenn eingeschaltet, automatisch planen.
	 *
	 * Ein Fehler hier darf weder die Buchung noch den Auftrag aufhalten.
	 *
	 * @return array {rows, plan}
	 */
	public static function refresh( $only_printer = '' ) {
		$out = array( 'rows' => 0, 'plan' => array() );

		if ( self::$running || ! StockOwnership::is_active() ) {
			return $out;
		}

		self::$running = true;

		try {
			$out['rows'] = count( self::recalc() );

			if ( ! empty( Workflow::settings()['auto_plan'] ) ) {
				$out['plan'] = AutoPlanner::run( $only_printer );
			}
		} catch ( \Throwable $e ) {
			Log::error( 'lager', 'Bedarfsrechnung fehlgeschlagen: ' . $e->getMessage() );
		}

		self::$running = false;

		return $out;
	}

	/**
	 * Alles neu rechnen und die Tabelle überschreiben.
	 *
	 * @return array Berechnete Zeilen.
	 */
	public static function recalc() {
		global $wpdb;

		$rows  = self::compute( self::inputs() );
		$table = self::table();
		$now   = current_time( 'mysql', true );

		foreach ( $rows as $row ) {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table} (article_id, color, stock_qty, order_need, stock_need, gross, planned, running, net, net_order, net_stock, updated_at)
					VALUES (%d, %s, %f, %f, %f, %f, %f, %f, %f, %f, %f, %s)
					ON DUPLICATE KEY UPDATE stock_qty = VALUES(stock_qty), order_need = VALUES(order_need), stock_need = VALUES(stock_need),
					gross = VALUES(gross), planned = VALUES(planned), running = VALUES(running), net = VALUES(net),
					net_order = VALUES(net_order), net_stock = VALUES(net_stock), updated_at = VALUES(updated_at)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$row['article_id'],
					$row['color'],
					$row['stock_qty'],
					$row['order_need'],
					$row['stock_need'],
					$row['gross'],
					$row['planned'],
					$row['running'],
					$row['net'],
					$row['net_order'],
					$row['net_stock'],
					$now
				)
			);
		}

		// Zeilen, die es nicht mehr gibt (Sollbestand entfernt, Auftrag erledigt).
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE updated_at <> %s", $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $rows;
	}

	/**
	 * Gespeicherte Zeilen.
	 *
	 * @return array Liste von Zeilen (article_id, color, …).
	 */
	public static function all() {
		global $wpdb;

		$table = self::table();
		$rows  = (array) $wpdb->get_results( "SELECT * FROM {$table} ORDER BY article_id, color", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( array( __CLASS__, 'cast' ), $rows );
	}

	/**
	 * Gespeicherte Zeilen eines Artikels.
	 *
	 * @param int $article_id Artikel.
	 * @return array
	 */
	public static function for_article( $article_id ) {
		return array_values(
			array_filter(
				self::all(),
				static function ( $row ) use ( $article_id ) {
					return (int) $row['article_id'] === (int) $article_id;
				}
			)
		);
	}

	/**
	 * Zahlen aus der Datenbank in Zahlen umwandeln.
	 *
	 * @param array $row Zeile.
	 * @return array
	 */
	protected static function cast( array $row ) {
		$row['article_id'] = (int) $row['article_id'];

		foreach ( array( 'stock_qty', 'order_need', 'stock_need', 'gross', 'planned', 'running', 'net', 'net_order', 'net_stock' ) as $key ) {
			$row[ $key ] = isset( $row[ $key ] ) ? (float) $row[ $key ] : 0.0;
		}

		return $row;
	}

	/* -----------------------------------------------------------------
	 * Rechnung – reine Logik (compute) und Datenbeschaffung (inputs).
	 * ------------------------------------------------------------- */

	/**
	 * Bedarfszeilen aus den Eingaben rechnen – ohne Datenbank.
	 *
	 * Eingeplantes ohne passende Farbe (etwa eine Platte, die nur den Artikel
	 * kennt) wird auf die Farben verteilt, bei denen noch etwas offen ist,
	 * größter Rest zuerst. So wird nie mehr abgezogen als geplant ist und nie
	 * zweimal.
	 *
	 * @param array $in {orders, stock, targets, planned, running}, je
	 *                  article_id => color => Menge; targets: color => {target, min}.
	 * @return array Liste von Zeilen {article_id, color, stock_qty, order_need, stock_need,
	 *               gross, planned, running, net, net_order, net_stock}.
	 */
	public static function compute( array $in ) {
		$orders  = isset( $in['orders'] ) ? (array) $in['orders'] : array();
		$stock   = isset( $in['stock'] ) ? (array) $in['stock'] : array();
		$targets = isset( $in['targets'] ) ? (array) $in['targets'] : array();
		$planned = isset( $in['planned'] ) ? (array) $in['planned'] : array();
		$running = isset( $in['running'] ) ? (array) $in['running'] : array();
		$rows    = array();

		$articles = array_unique( array_merge( array_keys( $orders ), array_keys( $targets ) ) );
		sort( $articles );

		foreach ( $articles as $article_id ) {
			$article_id = (int) $article_id;
			$colors     = array_map(
				'strval',
				array_unique(
					array_merge(
						isset( $orders[ $article_id ] ) ? array_keys( (array) $orders[ $article_id ] ) : array(),
						isset( $targets[ $article_id ] ) ? array_keys( (array) $targets[ $article_id ] ) : array()
					)
				)
			);
			sort( $colors, SORT_STRING );

			$pl = array();
			$ru = array();
			foreach ( $colors as $color ) {
				$pl[ $color ] = isset( $planned[ $article_id ][ $color ] ) ? max( 0.0, (float) $planned[ $article_id ][ $color ] ) : 0.0;
				$ru[ $color ] = isset( $running[ $article_id ][ $color ] ) ? max( 0.0, (float) $running[ $article_id ][ $color ] ) : 0.0;
			}

			$row_of = static function ( $color ) use ( $article_id, $orders, $stock, $targets, &$pl, &$ru ) {
				$t = isset( $targets[ $article_id ][ $color ] ) ? (array) $targets[ $article_id ][ $color ] : array();

				return ProductionAllocation::demand_row(
					isset( $orders[ $article_id ][ $color ] ) ? (float) $orders[ $article_id ][ $color ] : 0.0,
					isset( $stock[ $article_id ][ $color ] ) ? (float) $stock[ $article_id ][ $color ] : 0.0,
					isset( $t['target'] ) ? (float) $t['target'] : 0.0,
					isset( $t['min'] ) ? (float) $t['min'] : 0.0,
					$pl[ $color ],
					$ru[ $color ]
				);
			};

			// Eingeplantes ohne eigene Bedarfsfarbe in den Topf legen.
			$pool = array( 'planned' => 0.0, 'running' => 0.0 );
			foreach ( (array) ( isset( $planned[ $article_id ] ) ? $planned[ $article_id ] : array() ) as $color => $qty ) {
				if ( ! in_array( (string) $color, $colors, true ) ) {
					$pool['planned'] += max( 0.0, (float) $qty );
				}
			}
			foreach ( (array) ( isset( $running[ $article_id ] ) ? $running[ $article_id ] : array() ) as $color => $qty ) {
				if ( ! in_array( (string) $color, $colors, true ) ) {
					$pool['running'] += max( 0.0, (float) $qty );
				}
			}

			foreach ( array( 'planned', 'running' ) as $kind ) {
				while ( $pool[ $kind ] > 0.0005 ) {
					$best      = null;
					$best_open = 0.0005;

					foreach ( $colors as $color ) {
						$open = $row_of( (string) $color )['netto'];

						if ( $open > $best_open ) {
							$best      = (string) $color;
							$best_open = $open;
						}
					}

					if ( null === $best ) {
						break;
					}

					$give = min( $pool[ $kind ], $best_open );

					if ( 'planned' === $kind ) {
						$pl[ $best ] += $give;
					} else {
						$ru[ $best ] += $give;
					}

					$pool[ $kind ] -= $give;
				}
			}

			foreach ( $colors as $color ) {
				$r = $row_of( $color );

				$rows[] = array(
					'article_id' => $article_id,
					'color'      => (string) $color,
					'stock_qty'  => round( isset( $stock[ $article_id ][ $color ] ) ? (float) $stock[ $article_id ][ $color ] : 0.0, 3 ),
					'order_need' => $r['auftrag'],
					'stock_need' => $r['lager'],
					'gross'      => $r['brutto'],
					'planned'    => $r['geplant'],
					'running'    => $r['laufend'],
					'net'        => $r['netto'],
					'net_order'  => $r['auftrag_net'],
					'net_stock'  => $r['lager_net'],
				);
			}
		}

		return $rows;
	}

	/**
	 * Eingaben für compute() aus der Datenbank sammeln.
	 *
	 * @return array
	 */
	public static function inputs() {
		$orders  = array();
		$targets = array();
		$mins    = array();

		foreach ( StockRepository::targets() as $target ) {
			$mins[ (int) $target['article_id'] ][ (string) $target['color'] ] = isset( $target['min_qty'] ) ? (float) $target['min_qty'] : 0.0;
		}

		// collect() filtert ausgelaufene und in der Kasse angelegte Artikel bereits heraus.
		foreach ( DemandPlanner::collect( false ) as $demand ) {
			$id    = (int) $demand['article_id'];
			$color = isset( $demand['color'] ) ? (string) $demand['color'] : '';

			if ( 'bestellung' === $demand['source'] ) {
				$orders[ $id ][ $color ] = ( isset( $orders[ $id ][ $color ] ) ? $orders[ $id ][ $color ] : 0.0 ) + (float) $demand['qty'];
			} elseif ( 'sollbestand' === $demand['source'] ) {
				$targets[ $id ][ $color ] = array(
					'target' => (float) $demand['qty'],
					'min'    => isset( $mins[ $id ][ $color ] ) ? $mins[ $id ][ $color ] : 0.0,
				);
			}
		}

		$stock = array();
		foreach ( StockRepository::balances() as $article_id => $colors ) {
			foreach ( $colors as $color => $locations ) {
				$stock[ (int) $article_id ][ (string) $color ] = isset( $locations['lager'] ) ? (float) $locations['lager'] : 0.0;
			}
		}

		$work = self::in_work();

		return array(
			'orders'  => $orders,
			'stock'   => $stock,
			'targets' => $targets,
			'planned' => $work['planned'],
			'running' => $work['running'],
		);
	}

	/**
	 * Geplante und laufende Druckmengen je Artikel und Farbe.
	 *
	 * Quellen: Platten der Werkstatt (`lw16_runs`), Platten in der Bambu-Warteschlange
	 * ohne Werkstatt-Platte (`bambu_plate_jobs` mit `bambu_jobs`) und Bambu-Aufträge
	 * mit Revision ohne Platte. Fertigungsaufträge der Montage zählt
	 * `DemandPlanner::in_work()` für die Stücklisten-Rechnung; hier geht es nur um Druck.
	 *
	 * @return array {planned, running}: article_id => color => Menge.
	 */
	public static function in_work() {
		global $wpdb;

		$planned = array();
		$running = array();
		$add     = static function ( array &$bucket, $article_id, $color, $qty ) {
			$bucket[ (int) $article_id ][ (string) $color ] = ( isset( $bucket[ (int) $article_id ][ (string) $color ] ) ? $bucket[ (int) $article_id ][ (string) $color ] : 0.0 ) + (float) $qty;
		};

		foreach ( RunRepository::active() as $run ) {
			$laeuft = in_array( $run['status'], array( RunFlow::DRUCKT, RunFlow::ZU_MELDEN ), true );

			// Ein fehlgeschlagener Druck liefert nichts mehr: Seine Menge zählt
			// nicht als „in Arbeit“, der Restbedarf wird neu gerechnet. Die
			// Platte bleibt bis zur Ist-Meldung (0 gut) offen; dabei bucht sie
			// nichts doppelt.
			if ( $laeuft && self::print_failed( $run ) ) {
				continue;
			}

			foreach ( (array) $run['items'] as $item ) {
				if ( ! empty( $item['no_stock'] ) ) {
					continue; // Muster aus einem Testdruck, kein Nachschub.
				}

				$color = isset( $item['stock_color'] ) ? (string) $item['stock_color'] : '';

				if ( $laeuft ) {
					$add( $running, $item['article_id'], $color, $item['qty'] );
				} else {
					$add( $planned, $item['article_id'], $color, $item['qty'] );
				}
			}
		}

		$runs_table = RunRepository::table();
		$with_run   = array_map( 'intval', (array) $wpdb->get_col( "SELECT plate_job_id FROM {$runs_table} WHERE plate_job_id IS NOT NULL" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$with_run   = array_flip( $with_run );
		$jobs_table = \Lindenweg16\Modules\Betrieb\Bambu\BambuJobRepository::table();
		$plates     = \Lindenweg16\Modules\Betrieb\Nesting\PlateJobRepository::table();
		$open       = array_merge( self::JOB_PLANNED, self::JOB_RUNNING );
		$marks      = implode( ',', array_fill( 0, count( $open ), '%s' ) );

		$orphans = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id AS plate_id, p.placements, j.status FROM {$jobs_table} j INNER JOIN {$plates} p ON p.id = j.plate_job_id WHERE j.status IN ({$marks})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$open
			),
			ARRAY_A
		);

		foreach ( $orphans as $orphan ) {
			if ( isset( $with_run[ (int) $orphan['plate_id'] ] ) ) {
				continue; // Steckt schon über die Werkstatt-Platte drin.
			}

			$placements = json_decode( (string) $orphan['placements'], true );
			$counts     = is_array( $placements ) && isset( $placements['counts_by_article'] ) ? (array) $placements['counts_by_article'] : array();

			foreach ( $counts as $article_id => $qty ) {
				if ( in_array( $orphan['status'], self::JOB_RUNNING, true ) ) {
					$add( $running, $article_id, '', $qty );
				} else {
					$add( $planned, $article_id, '', $qty );
				}
			}
		}

		// Bambu-Aufträge direkt aus einer Revision (ohne Platte, ohne Fertigungsauftrag).
		$loose = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT article_revision_id, parts_planned, status FROM {$jobs_table} WHERE plate_job_id IS NULL AND work_order_id IS NULL AND druckauftrag_id IS NULL AND article_revision_id IS NOT NULL AND parts_planned > 0 AND status IN ({$marks})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$open
			),
			ARRAY_A
		);

		foreach ( $loose as $job ) {
			$revision = RevisionRepository::find( (int) $job['article_revision_id'] );

			if ( ! $revision ) {
				continue;
			}

			if ( in_array( $job['status'], self::JOB_RUNNING, true ) ) {
				$add( $running, $revision['article_id'], '', $job['parts_planned'] );
			} else {
				$add( $planned, $revision['article_id'], '', $job['parts_planned'] );
			}
		}

		return array( 'planned' => $planned, 'running' => $running );
	}
}
