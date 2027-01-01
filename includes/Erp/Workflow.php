<?php
/**
 * Der Auftragsablauf der Werkstatt: Bedarf → Plan → Platte → Ist → Bestand.
 *
 * Der Dienst bündelt, was bisher auf vielen Seiten verteilt war, ohne
 * eigene Geschäftsregeln zu erfinden:
 *
 * - Bedarf: DemandPlanner (Bestellungen, Merklisten, Sollbestand) plus
 *   Hochrechnung aus dem Verkaufsverlauf.
 * - Dateien: PlateService ordnet die Artikel auf dem Druckbett an und
 *   erzeugt die Projekt-3MF; geslict wird vom Mitarbeiter.
 * - Etikett: das vorhandene Etikettensystem (LabelPdf, Druck-Warteschlange).
 * - Ist-Meldung: das Druckjournal (PrintJobRepository) – es bucht den
 *   Lagerzugang und verbaut Kleinteile; dazu kommen Rüst- und Druckzeit
 *   als Zeiteinträge.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Erp\Pages\BambuDruck;
use Lindenweg16\Modules\Betrieb\ArticleRepository;
use Lindenweg16\Modules\Betrieb\BinRepository;
use Lindenweg16\Modules\Betrieb\FilamentBooking;
use Lindenweg16\Modules\Betrieb\FilamentRolls;
use Lindenweg16\Modules\Betrieb\RollAllocator;
use Lindenweg16\Modules\Betrieb\Bambu\BambuJobRepository;
use Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository;
use Lindenweg16\Modules\Betrieb\Bambu\BambuService;
use Lindenweg16\Modules\Betrieb\DemandPlanner;
use Lindenweg16\Modules\Betrieb\FilamentRepository;
use Lindenweg16\Modules\Betrieb\LabelPdf;
use Lindenweg16\Modules\Betrieb\LabelSheet;
use Lindenweg16\Modules\Betrieb\MachineRate;
use Lindenweg16\Modules\Betrieb\ModelFile;
use Lindenweg16\Modules\Betrieb\Nesting\PlateJobRepository;
use Lindenweg16\Modules\Betrieb\Nesting\PlateService;
use Lindenweg16\Modules\Betrieb\Nesting\PrintTilt;
use Lindenweg16\Modules\Betrieb\Nesting\Silhouette;
use Lindenweg16\Modules\Betrieb\Nesting\SlicingJobRepository;
use Lindenweg16\Modules\Betrieb\Nesting\SlicingService;
use Lindenweg16\Modules\Betrieb\PrintJobRepository;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrintQueueService;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrinterRepository as QueuePrinterRepository;
use Lindenweg16\Modules\Betrieb\PrinterRepository;
use Lindenweg16\Modules\Betrieb\RevisionRepository;
use Lindenweg16\Modules\Betrieb\TimeRepository;

/**
 * Dienste des Workflows.
 */
class Workflow {

	/**
	 * Option mit den Einstellungen.
	 */
	const OPTION = 'lw16_erp_workflow';

	/**
	 * Mögliche Inhalte des Etiketts.
	 *
	 * @return array Kennung => Beschriftung.
	 */
	public static function label_field_options() {
		return array(
			'platte'   => __( 'Plattennummer', 'lindenweg16' ),
			'artikel'  => __( 'Artikel und Menge', 'lindenweg16' ),
			'material' => __( 'Material (Farbe)', 'lindenweg16' ),
			'drucker'  => __( 'Drucker und Dauer', 'lindenweg16' ),
			'auftrag'  => __( 'Plannummer', 'lindenweg16' ),
		);
	}

	/**
	 * Fehlerursachen für Ausschuss, wie sie das Druckjournal kennt.
	 *
	 * @return array {id, label}
	 */
	public static function failure_reasons() {
		$labels = PrintJobRepository::failure_labels();
		$out    = array();

		foreach ( PrintJobRepository::FAILURE_REASONS as $reason ) {
			if ( 'keine' !== $reason ) {
				$out[] = array( 'id' => $reason, 'label' => isset( $labels[ $reason ] ) ? $labels[ $reason ] : $reason );
			}
		}

		return $out;
	}

	/**
	 * Vorgaben.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'label_roll'    => LabelSheet::DEFAULT_ROLL,
			'label_printer' => '',
			'label_copies'  => 1,
			'label_auto'    => 1,
			'label_fields'  => array_keys( self::label_field_options() ),
			'weeks'         => Forecast::WEEKS,
			'cover_weeks'   => Forecast::COVER_WEEKS,
			'hide_wpadmin'  => 0,
			'lock_wpadmin'  => 0,
			'filament_lead_days'   => 10,
			'filament_safety_days' => 5,
			// Reihenfolge der Platten nach Tageszeit (siehe ShiftOrder).
			'shift_end'            => '17:00',
			'shift_lead_h'         => 2.0,
			'long_h'               => 4.0,
			// Zeitfenster zum Plattenwechsel je Wochentag (siehe PlateSchedule).
			'print_windows'        => PlateSchedule::default_windows(),
			// So viele Minuten vor Fensterende muss eine Platte fertig sein.
			'window_buffer_min'    => 15,
			// Geplante Rüstzeit je Platte in Minuten (Soll für Soll gegen Ist).
			'setup_plan_min'       => 10.0,
			// In der Kasse angelegte Produkte aus Bedarf, „Planen“ und Nachbestellen heraushalten.
			'skip_pos'             => 1,
			// Nachproduktion: aus dem Netto-Bedarf selbst Platten anordnen und slicen (siehe AutoPlanner).
			'auto_plan'            => 1,
			// Höchstens so viele offene automatische Platten (0 = unbegrenzt).
			'auto_plan_cap'        => 4,
			// Automatischer Start am Drucker nach „Platte frei“ (siehe PrinterReadiness). Aus = es startet nichts von selbst.
			'auto_start'           => 1,
			// Ältere wartende Druckjobs (Stunden) starten nicht von selbst; 0 = kein Limit.
			'auto_start_max_age_h' => 24,
			// Slicen erst, wenn der Drucker druckbereit ist (Platte frei, gesund) oder gleich fertig wird – nicht auf Vorrat.
			'auto_plan_jit'        => 1,
			// So viele Minuten vor dem Druckende wird die nächste Platte angeordnet und geslict.
			'auto_slice_lead_min'  => 15,
			// Rhythmus der Bedarfsprüfung in Stunden: Nur alle X Stunden zählt neuer Bedarf für neue Platten (0 = laufend).
			'auto_plan_interval_h' => 24,
		);
	}

	/**
	 * Aktuelle Einstellungen.
	 *
	 * @return array
	 */
	public static function settings() {
		$saved = get_option( self::OPTION, array() );

		return self::sanitize_settings( array_merge( self::defaults(), is_array( $saved ) ? $saved : array() ) );
	}

	/**
	 * Eingaben bereinigen – unbekannte Werte fallen auf die Vorgabe zurück.
	 *
	 * @param array $in Eingabe.
	 * @return array
	 */
	public static function sanitize_settings( array $in ) {
		$def = self::defaults();

		$roll = isset( $in['label_roll'] ) ? sanitize_key( (string) $in['label_roll'] ) : $def['label_roll'];
		$out  = array(
			'label_roll'    => LabelSheet::has_roll( $roll ) ? $roll : $def['label_roll'],
			'label_printer' => isset( $in['label_printer'] ) ? sanitize_key( (string) $in['label_printer'] ) : '',
			'label_copies'  => min( 5, max( 1, (int) ( isset( $in['label_copies'] ) ? $in['label_copies'] : 1 ) ) ),
			'label_auto'    => ! empty( $in['label_auto'] ) ? 1 : 0,
			'label_fields'  => array_values( array_intersect( array_keys( self::label_field_options() ), (array) ( isset( $in['label_fields'] ) ? $in['label_fields'] : array() ) ) ),
			'weeks'         => min( 26, max( 1, (int) ( isset( $in['weeks'] ) ? $in['weeks'] : $def['weeks'] ) ) ),
			'cover_weeks'   => min( 12.0, max( 0.0, (float) ( isset( $in['cover_weeks'] ) ? $in['cover_weeks'] : $def['cover_weeks'] ) ) ),
			'hide_wpadmin'  => ! empty( $in['hide_wpadmin'] ) ? 1 : 0,
			'lock_wpadmin'  => ! empty( $in['lock_wpadmin'] ) ? 1 : 0,
			'filament_lead_days'   => min( 120, max( 0, (int) ( isset( $in['filament_lead_days'] ) ? $in['filament_lead_days'] : $def['filament_lead_days'] ) ) ),
			'filament_safety_days' => min( 60, max( 0, (int) ( isset( $in['filament_safety_days'] ) ? $in['filament_safety_days'] : $def['filament_safety_days'] ) ) ),
			'shift_end'            => preg_match( '/^([01]?\d|2[0-3]):[0-5]\d$/', isset( $in['shift_end'] ) ? (string) $in['shift_end'] : '' ) ? (string) $in['shift_end'] : $def['shift_end'],
			'shift_lead_h'         => min( 8.0, max( 0.0, (float) ( isset( $in['shift_lead_h'] ) ? $in['shift_lead_h'] : $def['shift_lead_h'] ) ) ),
			'long_h'               => min( 48.0, max( 0.5, (float) ( isset( $in['long_h'] ) ? $in['long_h'] : $def['long_h'] ) ) ),
			'print_windows'        => PlateSchedule::sanitize_windows( isset( $in['print_windows'] ) ? $in['print_windows'] : $def['print_windows'] ),
			'window_buffer_min'    => min( 120, max( 0, (int) ( isset( $in['window_buffer_min'] ) ? $in['window_buffer_min'] : $def['window_buffer_min'] ) ) ),
			'setup_plan_min'       => min( 240.0, max( 0.0, round( (float) str_replace( ',', '.', (string) ( isset( $in['setup_plan_min'] ) ? $in['setup_plan_min'] : $def['setup_plan_min'] ) ), 1 ) ) ),
			'skip_pos'             => ! array_key_exists( 'skip_pos', $in ) ? $def['skip_pos'] : ( ! empty( $in['skip_pos'] ) ? 1 : 0 ),
			'auto_plan'            => ! array_key_exists( 'auto_plan', $in ) ? $def['auto_plan'] : ( ! empty( $in['auto_plan'] ) ? 1 : 0 ),
			'auto_plan_cap'        => min( 50, max( 0, (int) ( isset( $in['auto_plan_cap'] ) ? $in['auto_plan_cap'] : $def['auto_plan_cap'] ) ) ),
			'auto_start'           => ! array_key_exists( 'auto_start', $in ) ? $def['auto_start'] : ( ! empty( $in['auto_start'] ) ? 1 : 0 ),
			'auto_start_max_age_h' => min( 720, max( 0, (int) ( isset( $in['auto_start_max_age_h'] ) ? $in['auto_start_max_age_h'] : $def['auto_start_max_age_h'] ) ) ),
			'auto_plan_jit'        => ! array_key_exists( 'auto_plan_jit', $in ) ? $def['auto_plan_jit'] : ( ! empty( $in['auto_plan_jit'] ) ? 1 : 0 ),
			'auto_slice_lead_min'  => min( 240, max( 0, (int) ( isset( $in['auto_slice_lead_min'] ) ? $in['auto_slice_lead_min'] : $def['auto_slice_lead_min'] ) ) ),
			'auto_plan_interval_h' => min( 168, max( 0, (int) ( isset( $in['auto_plan_interval_h'] ) ? $in['auto_plan_interval_h'] : $def['auto_plan_interval_h'] ) ) ),
		);

		// Ohne irgendeinen Inhalt wäre das Etikett leer.
		if ( ! $out['label_fields'] ) {
			$out['label_fields'] = array( 'platte' );
		}

		return $out;
	}

	/**
	 * Einstellungen speichern.
	 *
	 * @param array $in Eingabe.
	 * @return array Gespeicherte Einstellungen.
	 */
	public static function save_settings( array $in ) {
		$before   = self::settings();
		$settings = self::sanitize_settings( array_merge( $before, $in ) );

		update_option( self::OPTION, $settings, false );

		// Neuer Rhythmus: Die nächste Planung prüft den Bedarf sofort neu.
		if ( isset( $in['auto_plan_interval_h'] ) && (int) $in['auto_plan_interval_h'] !== (int) $before['auto_plan_interval_h'] ) {
			delete_option( 'lw16_auto_plan_rhythm' );
		}

		delete_transient( 'lw16_erp_sales_' . $settings['weeks'] );

		return $settings;
	}

	/**
	 * Adresse der mobilen Seite einer Platte – steht im QR-Code.
	 *
	 * @param int $id Platte.
	 * @return string
	 */
	public static function run_url( $id ) {
		return Shell::url() . 'p/' . (int) $id;
	}

	/* ====================================================================
	 * Bedarf
	 * ================================================================== */

	/**
	 * Bedarf als Karten: nur, was gedruckt werden muss.
	 *
	 * @return array
	 */
	public static function demand() {
		$settings = self::settings();
		$demands  = DemandPlanner::collect( true );

		$open = array();
		foreach ( $demands as $demand ) {
			if ( 'bestellung' === $demand['source'] ) {
				$open[ (int) $demand['article_id'] ] = ( isset( $open[ (int) $demand['article_id'] ] ) ? $open[ (int) $demand['article_id'] ] : 0.0 ) + (float) $demand['qty'];
			}
		}

		$flat = Forecast::demands( Forecast::sales_by_article( $settings['weeks'] ), $open, $settings['weeks'], $settings['cover_weeks'] );

		// Das Prognosemodell (Trend, Saison, Dienstgrad) ersetzt die einfache
		// Hochrechnung für Artikel mit genug Verlauf; für alle anderen gilt
		// weiter das Wochenmittel.
		if ( \Lindenweg16\Modules\Betrieb\ForecastService::settings()['use_model'] ) {
			$modelled = \Lindenweg16\Modules\Betrieb\ForecastService::modelled_articles();
			$flat     = array_values(
				array_filter(
					$flat,
					static function ( $row ) use ( $modelled ) {
						return ! isset( $modelled[ (int) $row['article_id'] ] );
					}
				)
			);
			$flat = array_merge( $flat, \Lindenweg16\Modules\Betrieb\ForecastService::model_demands( $open ) );
		}

		// Hat ein Artikel einen Sollbestand, ist der Sollbestand der Puffer.
		// Die Hochrechnung käme sonst obendrauf (M-BSM: Soll 5 + Ø 0,1/Woche = 6).
		$targeted = array();
		foreach ( $demands as $demand ) {
			if ( 'sollbestand' === $demand['source'] ) {
				$targeted[ (int) $demand['article_id'] ] = true;
			}
		}
		$flat = DemandPlanner::without( $flat, $targeted );

		// Kassenprodukte nicht hochrechnen, wenn sie ausgeklammert sind.
		$demands = array_merge( $demands, DemandPlanner::without( $flat, DemandPlanner::skipped_articles() ) );

		$ctx    = DemandPlanner::context();
		$plan   = DemandPlanner::plan( $demands, $ctx );
		$labels = DemandPlanner::source_labels();
		$cards  = array();

		foreach ( DemandPlanner::actionable( $plan['articles'] ) as $row ) {
			if ( 'drucken' !== $row['action'] ) {
				continue;
			}

			$chips = array();
			foreach ( $row['sources'] as $source => $info ) {
				$count   = count( $info['labels'] );
				$chips[] = 'bestellung' === $source && $count
					/* translators: %d: Anzahl Bestellungen. */
					? sprintf( _n( '%d Bestellung', '%d Bestellungen', $count, 'lindenweg16' ), $count )
					: ( 'hochrechnung' === $source && $info['labels'] ? (string) $info['labels'][0] : $labels[ $source ] );
			}

			$revision = RevisionRepository::active_for_article( (int) $row['article_id'] );

			$model_key = PrintTilt::model_key( $revision );

			$cards[] = array(
				'article_id' => (int) $row['article_id'],
				'sku'        => $row['sku'],
				'name'       => $row['name'],
				'qty'        => (int) ceil( $row['net'] ),
				'stock'      => $row['stock'],
				'chips'      => array_values( array_unique( $chips ) ),
				'order_count' => isset( $row['sources']['bestellung']['labels'] ) ? count( $row['sources']['bestellung']['labels'] ) : 0,
				'order_labels' => isset( $row['sources']['bestellung']['labels'] ) ? array_values( $row['sources']['bestellung']['labels'] ) : array(),
				'has_model'  => '' !== $model_key,
				'model_key'  => $model_key,
				'print_tilt' => isset( $revision['print_tilt_x'], $revision['print_tilt_y'] ) ? PrintTilt::saved_angles( $revision ) : null,
			);
		}

		return array(
			'cards'    => $cards,
			'assembly' => Assembly::cards( $plan, $ctx, $labels ),
			'warnings' => $plan['warnings'],
		);
	}

	/* ====================================================================
	 * Platten: Vorschau und Freigabe
	 * ================================================================== */

	/**
	 * Bambu-Drucker zur Auswahl.
	 *
	 * @return array
	 */
	public static function printers() {
		$out = array();

		foreach ( BambuPrinterRepository::all() as $printer ) {
			if ( ! (int) $printer->active ) {
				continue;
			}

			$out[] = array(
				'id'     => $printer->printer_id,
				'name'   => $printer->name,
				'online' => (bool) BambuPrinterRepository::is_online( $printer ),
			);
		}

		return $out;
	}

	/**
	 * Etikettendrucker der Druck-Warteschlange zur Auswahl.
	 *
	 * @return array
	 */
	public static function queue_printers() {
		$out = array();

		foreach ( QueuePrinterRepository::all() as $printer ) {
			$out[] = array(
				'id'     => $printer->printer_id,
				'name'   => $printer->name,
				'online' => (bool) QueuePrinterRepository::is_online( $printer ),
			);
		}

		return $out;
	}

	/**
	 * Dasselbe Mesh wie für den Umriss und die Plattenanordnung.
	 *
	 * @param int $article_id Artikel.
	 * @return array|null Eckpunkte und Dreiecke oder null.
	 */
	public static function print_mesh( $article_id ) {
		$revision = RevisionRepository::active_for_article( $article_id );
		$model_key = PrintTilt::model_key( $revision );
		if ( '' === $model_key ) {
			return null;
		}

		$mesh = Silhouette::mesh_of_file( ModelFile::safe_path( $revision['model_file'] ) );
		return $mesh ? array( 'vertices' => $mesh[0], 'triangles' => $mesh[1], 'model_key' => $model_key ) : null;
	}

	/**
	 * Aus ausgewählten Bedarfszeilen Platten anordnen (noch ohne Freigabe).
	 *
	 * Die Dateien entstehen sofort, bleiben aber „entworfen“: Wer die
	 * Vorschau verwirft, hat nichts angerichtet.
	 *
	 * @param array  $items       Liste {article_id, qty, tilt_x?, tilt_y?, model_key?}.
	 * @param string $bambu_id    Bambu-Drucker.
	 * @return array {ok, plates, warnings, error}
	 */
	public static function preview( array $items, $bambu_id ) {
		$clean = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$article_id = isset( $item['article_id'] ) && is_scalar( $item['article_id'] ) ? (int) $item['article_id'] : 0;
			$qty        = isset( $item['qty'] ) && is_scalar( $item['qty'] ) ? (int) $item['qty'] : 0;

			if ( $article_id <= 0 || $qty <= 0 ) {
				continue;
			}

			$tilt = PrintTilt::from_item( $item );
			if ( null === $tilt ) {
				return array( 'ok' => false, 'plates' => array(), 'warnings' => array(), 'error' => __( 'Bitte für X und Y Kippwinkel von −180 bis 180 Grad eingeben.', 'lindenweg16' ) );
			}

			$row = array( 'article_id' => $article_id, 'qty' => $qty );
			if ( isset( $item['tilt_x'] ) || isset( $item['tilt_y'] ) ) {
				$row += array( 'tilt_x' => $tilt[0], 'tilt_y' => $tilt[1] );
			}
			if ( isset( $item['model_key'] ) ) {
				$row['model_key'] = $item['model_key'];
			}
			$clean[] = $row;
		}

		if ( ! $clean ) {
			return array( 'ok' => false, 'plates' => array(), 'warnings' => array(), 'error' => __( 'Bitte mindestens eine Position wählen.', 'lindenweg16' ) );
		}

		// Eine Platte = eine Qualitätsstufe (Schichthöhe): je Stufe getrennt anordnen.
		$result = array( 'ok' => true, 'plate_ids' => array(), 'warnings' => array(), 'error' => '' );

		foreach ( \Lindenweg16\Modules\Betrieb\Nesting\PlateQuality::split( $clean ) as $group ) {
			$part = PlateService::build_plates( $bambu_id, $group );

			if ( empty( $part['ok'] ) ) {
				$result = $part;
				break;
			}

			$result['plate_ids'] = array_merge( $result['plate_ids'], (array) $part['plate_ids'] );
			$result['warnings']  = array_merge( $result['warnings'], (array) $part['warnings'] );
		}

		if ( empty( $result['ok'] ) ) {
			// Die Hinweise zu einzelnen Artikeln sind die eigentliche Ursache;
			// ohne sie bliebe nur „Keine Platte konnte angeordnet werden“.
			$why = trim( (string) $result['error'] . ' ' . ( (string) $result['error'] === implode( ' ', (array) $result['warnings'] ) ? '' : implode( ' ', (array) $result['warnings'] ) ) );

			return array( 'ok' => false, 'plates' => array(), 'warnings' => (array) $result['warnings'], 'error' => $why );
		}

		$plates   = array();
		$all      = array();
		$warnings = (array) $result['warnings'];

		foreach ( $result['plate_ids'] as $plate_id ) {
			$view = self::plate_preview( (int) $plate_id );
			if ( $view ) {
				$plates[] = $view;
				$all      = array_merge( $all, $view['items'] );
			}
		}

		// Reicht das Filament? Vor dem Freigeben sagen, nicht nach dem
		// Rüsten feststellen, dass die Rolle leer ist.
		$material = self::material_view( Material::check( $all ) );

		foreach ( $material as $row ) {
			if ( ! $row['ok'] ) {
				$warnings[] = sprintf(
					/* translators: 1: Farbe, 2: fehlende Menge in Gramm. */
					__( 'Material reicht nicht: %1$s – es fehlen %2$s g.', 'lindenweg16' ),
					$row['label'],
					number_format_i18n( $row['missing_kg'] * 1000, 0 )
				);
			}
		}

		return array( 'ok' => true, 'plates' => $plates, 'material' => $material, 'warnings' => $warnings, 'error' => '' );
	}

	/**
	 * Inhalt einer angeordneten Platte.
	 *
	 * @param int $plate_id Plattendatei.
	 * @return array|null
	 */
	protected static function plate_preview( $plate_id ) {
		$plate = PlateJobRepository::find( $plate_id );

		if ( ! $plate ) {
			return null;
		}

		$items   = self::plate_items( $plate );
		$printer = BambuPrinterRepository::find_by_printer_id( $plate->printer_id );

		return array(
			'plate_id'    => (int) $plate->id,
			'printer'     => $printer ? $printer->name : $plate->printer_id,
			'items'       => $items['items'],
			'est_minutes' => $items['est_minutes'],
			'layout'      => BambuDruck::layout( $plate ),
		);
	}

	/**
	 * Positionen und geschätzte Dauer aus einer angeordneten Platte.
	 *
	 * Die Dauer ist eine Schätzung aus Plattenzeit und Teilen je Platte der
	 * Revision – ein Richtwert fürs Etikett und die Planung, keine Messung.
	 *
	 * @param object $plate Plattendatei.
	 * @return array {items, est_minutes}
	 */
	protected static function plate_items( $plate ) {
		$placements = json_decode( (string) $plate->placements, true );
		$counts     = is_array( $placements ) && isset( $placements['counts_by_article'] ) ? (array) $placements['counts_by_article'] : array();
		$items      = array();
		$minutes    = 0.0;

		foreach ( $counts as $article_id => $qty ) {
			$article  = ArticleRepository::find( (int) $article_id );
			$revision = RevisionRepository::active_for_article( (int) $article_id );
			$per      = $revision ? max( 1, (int) $revision['parts_per_plate'] ) : 1;

			if ( $revision ) {
				$minutes += ( (int) $qty / $per ) * (float) $revision['print_time_plate_h'] * 60;
			}

			$items[] = array(
				'article_id' => (int) $article_id,
				'sku'        => $article ? (string) $article['sku'] : '',
				'name'       => $article ? (string) $article['name'] : '#' . (int) $article_id,
				'color'      => $revision && ! empty( $revision['color'] ) ? (string) $revision['color'] : '',
				'qty'        => (int) $qty,
			);
		}

		return array( 'items' => $items, 'est_minutes' => (int) round( $minutes ) );
	}

	/**
	 * Betriebsdrucker (Gerätestamm) zu einem Bambu-Drucker.
	 *
	 * Das Druckjournal kennt nur Geräte aus dem Stamm. Fehlt die
	 * Verknüpfung, hilft der einzige produktive Drucker; sonst bleibt es
	 * leer und die Ist-Meldung sagt, was zu tun ist.
	 *
	 * @param string $bambu_id Bambu-Drucker.
	 * @return int
	 */
	public static function device_for( $bambu_id ) {
		$bambu = BambuPrinterRepository::find_by_printer_id( $bambu_id );

		if ( $bambu && (int) $bambu->geraet_id && PrinterRepository::find( (int) $bambu->geraet_id ) ) {
			return (int) $bambu->geraet_id;
		}

		$productive = array();
		foreach ( PrinterRepository::all() as $printer ) {
			if ( in_array( (string) $printer['status'], MachineRate::PRODUCTIVE_STATUS, true ) ) {
				$productive[] = (int) $printer['id'];
			}
		}

		return 1 === count( $productive ) ? $productive[0] : 0;
	}

	/**
	 * Vorschau freigeben: aus den angeordneten Platten werden Platten der
	 * Werkstatt, die Etiketten werden gedruckt.
	 *
	 * @param int[] $plate_ids    Plattendateien aus preview().
	 * @param bool  $print_labels Etiketten drucken.
	 * @param bool  $slice        Gleich automatisch slicen und in die
	 *                            Warteschlange des Druckers legen.
	 * @return array {ok, runs, label, slice, error}
	 */
	public static function release( array $plate_ids, $print_labels = true, $slice = false ) {
		$batch = RunRepository::next_batch();
		$runs  = array();

		foreach ( array_unique( array_map( 'intval', $plate_ids ) ) as $plate_id ) {
			$plate = PlateJobRepository::find( $plate_id );

			if ( ! $plate || RunRepository::find_by_plate( $plate_id ) ) {
				continue;
			}

			$data = self::plate_items( $plate );

			if ( ! $data['items'] ) {
				continue;
			}

			$id = RunRepository::create(
				array(
					'batch'         => $batch,
					'printer_id'    => self::device_for( $plate->printer_id ),
					'bambu_printer' => $plate->printer_id,
					'plate_job_id'  => $plate_id,
					'items'         => $data['items'],
					'est_minutes'   => $data['est_minutes'],
				)
			);

			if ( $id ) {
				$runs[] = $id;
				AuditLog::record( 'erp_platte_freigegeben', 'run', $id, array( 'plan' => $batch, 'platte' => $plate_id ) );
			}
		}

		if ( ! $runs ) {
			return array( 'ok' => false, 'runs' => array(), 'label' => null, 'error' => __( 'Es gab nichts freizugeben – die Platten sind schon freigegeben oder leer.', 'lindenweg16' ) );
		}

		$label = $print_labels ? self::print_labels( $runs ) : null;

		$sliced = null;
		if ( $slice ) {
			$fehler = array();
			foreach ( $runs as $run_id ) {
				$result = self::slice( $run_id );
				if ( ! $result['ok'] ) {
					$fehler[] = sprintf( /* translators: 1: Plattennummer, 2: Grund. */ __( 'Platte %1$d: %2$s', 'lindenweg16' ), $run_id, $result['message'] );
				}
			}
			$sliced = array(
				'ok'      => ! $fehler,
				'message' => $fehler ? implode( ' ', $fehler ) : __( 'Wird geslict und geht danach in die Warteschlange des Druckers.', 'lindenweg16' ),
			);
		}

		return array(
			'ok'    => true,
			'runs'  => array_map( array( __CLASS__, 'view_by_id' ), $runs ),
			'label' => $label,
			'slice' => $sliced,
			'error' => '',
		);
	}

	/**
	 * Etiketten für Platten in die Druck-Warteschlange legen.
	 *
	 * @param int[] $run_ids Platten.
	 * @return array {ok, message}
	 */
	public static function print_labels( array $run_ids ) {
		$settings = self::settings();

		if ( '' === $settings['label_printer'] ) {
			return array( 'ok' => false, 'message' => __( 'Kein Etikettendrucker eingestellt – die Etiketten wurden nicht gedruckt.', 'lindenweg16' ) );
		}

		$labels = array();

		foreach ( $run_ids as $run_id ) {
			$run = RunRepository::find( (int) $run_id );
			if ( ! $run ) {
				continue;
			}

			$text = RunFlow::label_text( self::label_context( $run ), $settings['label_fields'] );

			for ( $i = 0; $i < $settings['label_copies']; $i++ ) {
				$labels[] = array(
					'code'    => $text['code'],
					'name'    => $text['name'],
					'payload' => self::run_url( $run['id'] ),
					'kind'    => $text['kind'],
				);
			}
		}

		if ( ! $labels ) {
			return array( 'ok' => false, 'message' => __( 'Es gab nichts zu drucken.', 'lindenweg16' ) );
		}

		$roll   = LabelSheet::roll( $settings['label_roll'] );
		$width  = LabelSheet::is_landscape( $roll ) ? (float) $roll['h'] : (float) $roll['w'];
		$height = LabelSheet::is_landscape( $roll ) ? (float) $roll['w'] : (float) $roll['h'];

		// Ein Druckauftrag je Etikett: Der Etikettendrucker nimmt je Auftrag
		// eine Seite, weitere gingen sonst verloren.
		foreach ( $labels as $label ) {
			$pdf    = LabelPdf::build_roll( array( $label ), $settings['label_roll'] );
			$job_id = $pdf ? PrintQueueService::enqueue_pdf_labels( $settings['label_printer'], $pdf->output(), 'run_label', $width, $height, $settings['label_roll'] ) : 0;

			if ( ! $job_id ) {
				return array( 'ok' => false, 'message' => __( 'Der Druckjob konnte nicht angelegt werden – ist der Etikettendrucker richtig eingestellt?', 'lindenweg16' ) );
			}
		}

		return array(
			'ok'      => true,
			/* translators: %d: Anzahl Etiketten. */
			'message' => sprintf( _n( '%d Etikett gedruckt.', '%d Etiketten gedruckt.', count( $labels ), 'lindenweg16' ), count( $labels ) ),
		);
	}

	/**
	 * Angaben einer Platte für den Etikettentext.
	 *
	 * @param array $run Platte.
	 * @return array
	 */
	protected static function label_context( array $run ) {
		return array(
			'id'          => $run['id'],
			'printer'     => self::printer_name( $run ),
			'est_minutes' => (int) $run['est_minutes'],
			'order_ref'   => (string) $run['batch'],
			'items'       => $run['items'],
		);
	}

	/**
	 * Kurzname des Druckers einer Platte.
	 *
	 * @param array $run Platte.
	 * @return string
	 */
	protected static function printer_name( array $run ) {
		if ( ! empty( $run['bambu_printer'] ) ) {
			$bambu = BambuPrinterRepository::find_by_printer_id( $run['bambu_printer'] );

			if ( $bambu ) {
				return (string) $bambu->name;
			}
		}

		if ( ! empty( $run['printer_id'] ) ) {
			$printer = PrinterRepository::find( (int) $run['printer_id'] );

			if ( $printer ) {
				return (string) $printer['code'];
			}
		}

		return '';
	}

	/* ====================================================================
	 * Platten: Anzeige
	 * ================================================================== */

	/**
	 * Eine Platte nach ID für die Anzeige.
	 *
	 * @param int $id Platte.
	 * @return array|null
	 */
	public static function view_by_id( $id ) {
		$run = RunRepository::find( (int) $id );

		if ( ! $run ) {
			return null;
		}

		$view  = self::view( $run, true );
		$slots = PlateQueue::slots_by_run();

		$view['slot'] = isset( $slots[ (int) $id ] ) ? $slots[ (int) $id ] : null;

		return $view;
	}

	/**
	 * Materialzeilen für die Anzeige: nur, was die Oberfläche braucht.
	 *
	 * @param array $rows Zeilen aus Material::check().
	 * @return array
	 */
	public static function material_view( array $rows ) {
		return array_map(
			static function ( $row ) {
				return array(
					'color'        => $row['color'],
					'label'        => $row['label'],
					'needed_kg'    => $row['needed_kg'],
					'available_kg' => $row['available_kg'],
					'missing_kg'   => $row['missing_kg'],
					'ok'           => $row['ok'],
					'suggested'    => $row['suggested'],
					'lots'         => array_map(
						static function ( $lot ) {
							return array(
								'id'           => $lot['id'],
								'code'         => $lot['code'],
								'remaining_kg' => $lot['remaining_kg'],
								'rolls'        => self::open_rolls( (int) $lot['id'] ),
							);
						},
						$row['lots']
					),
				);
			},
			$rows
		);
	}

	/**
	 * Nicht leere Rollen (Spulen mit Etikett) einer Filamentcharge – zum
	 * Wählen oder Scannen beim Melden.
	 *
	 * @param int $lot_id Charge.
	 * @return array Liste {id, code}.
	 */
	protected static function open_rolls( $lot_id ) {
		$out = array();

		foreach ( FilamentRolls::for_lot( $lot_id ) as $roll ) {
			if ( RollAllocator::STATUS_EMPTY !== $roll['status'] ) {
				$out[] = array( 'id' => (int) $roll['id'], 'code' => (string) $roll['roll_code'] );
			}
		}

		return $out;
	}

	/**
	 * Aktive Lagerplätze zur Auswahl beim Einlagern.
	 *
	 * @return array Liste {id, code, name}.
	 */
	public static function bin_options() {
		$out = array();

		foreach ( BinRepository::all( true ) as $bin ) {
			$out[] = array( 'id' => (int) $bin['id'], 'code' => (string) $bin['code'], 'name' => (string) $bin['name'] );
		}

		return $out;
	}

	/**
	 * Eine Platte für die Anzeige aufbereiten.
	 *
	 * @param array $run    Platte.
	 * @param bool  $detail Mit Materialprüfung (für die Plattenseite, nicht für die Liste).
	 * @return array
	 */
	public static function view( array $run, $detail = false ) {
		$time = static function ( $value ) {
			return $value ? (int) strtotime( $value . ' UTC' ) : 0;
		};

		$live    = null;
		$bambu   = ! empty( $run['bambu_printer'] ) ? BambuPrinterRepository::find_by_printer_id( $run['bambu_printer'] ) : null;
		$primary = RunFlow::primary( $run['status'] );

		if ( $bambu && BambuPrinterRepository::is_online( $bambu ) ) {
			$live = array(
				'status'    => strtolower( (string) $bambu->status ),
				'progress'  => null !== $bambu->progress_percent ? (int) $bambu->progress_percent : null,
				'remaining' => null !== $bambu->remaining_minutes ? (int) $bambu->remaining_minutes : null,
				'nozzle'    => null !== $bambu->nozzle_temp ? (float) $bambu->nozzle_temp : null,
				'bed'       => null !== $bambu->bed_temp ? (float) $bambu->bed_temp : null,
			);
		}

		// Platte am Drucker frei? Solange nicht bestätigt, schickt die
		// Warteschlange keinen Druck los (siehe BambuRestApi::get_jobs()).
		$bed = $bambu ? array( 'clear' => BambuPrinterRepository::bed_is_clear( $bambu ) ) : null;

		$file   = null;
		$layout = null;
		$queue  = null;
		if ( ! empty( $run['plate_job_id'] ) ) {
			$plate = PlateJobRepository::find( (int) $run['plate_job_id'] );

			if ( $plate ) {
				$queue = self::queue_view( $run, $plate, $bambu );
			}

			if ( $plate && $detail ) {
				$layout = BambuDruck::layout( $plate );
			}

			if ( $plate && is_file( $plate->file_path ) ) {
				$file = array(
					'name' => (string) $plate->file_name,
					'url'  => Shell::nonce_url( admin_url( 'admin-post.php?action=lw16_erp_run_file&run=' . (int) $run['id'] ), 'lw16_erp_run_file_' . (int) $run['id'] ),
				);
			}
		}

		$material = array();
		$items    = $run['items'];

		if ( $detail && in_array( $run['status'], array( RunFlow::FREIGEGEBEN, RunFlow::RUESTEN, RunFlow::DRUCKT, RunFlow::ZU_MELDEN ), true ) ) {
			$material = self::material_view( Material::check( $items ) );

			foreach ( $items as $index => $item ) {
				$article = ArticleRepository::find( (int) $item['article_id'] );

				$items[ $index ]['kg']   = round( Material::weight_kg( $item['article_id'] ) * (float) $item['qty'], 3 );
				$items[ $index ]['ckey'] = Material::color_of( isset( $item['color'] ) ? $item['color'] : '' );
				// Vorschlag zum Einlagern: der Standardplatz des Artikels.
				$items[ $index ]['bin'] = $article && ! empty( $article['default_bin_id'] ) ? (int) $article['default_bin_id'] : 0;
			}
		}

		$bins = $detail && in_array( $run['status'], array( RunFlow::DRUCKT, RunFlow::ZU_MELDEN ), true ) ? self::bin_options() : array();

		return array(
			'layout'      => $layout,
			'material'    => $material,
			'bins'        => $bins,
			'id'          => (int) $run['id'],
			'batch'       => (string) $run['batch'],
			'status'      => $run['status'],
			'column'      => RunFlow::column( $run['status'] ),
			'items'       => $items,
			'printer'     => self::printer_name( $run ),
			'est_minutes' => (int) $run['est_minutes'],
			'released'    => $time( $run['released_at'] ),
			'setup'       => $time( $run['setup_at'] ),
			'setup_min'   => isset( $run['setup_min'] ) && null !== $run['setup_min'] && '' !== $run['setup_min'] ? (float) $run['setup_min'] : null,
			'setup_src'   => (string) $run['setup_src'],
			'setup_paused' => (int) $run['setup_paused_s'],
			'setup_pause_at' => $time( $run['setup_pause_at'] ),
			'print_src'   => (string) $run['print_src'],
			'print_paused' => (int) $run['print_paused_s'],
			'print_pause_at' => $time( $run['print_pause_at'] ),
			'print_failed' => ! empty( $run['print_failed'] ),
			'print'       => $time( $run['print_at'] ),
			'print_end'   => $time( $run['print_end_at'] ),
			'reported'    => $time( $run['reported_at'] ),
			'primary'     => $primary,
			'live'        => $live,
			'bed'         => $bed,
			'printer_key' => $bambu ? 'bambu:' . (string) $bambu->printer_id : ( ! empty( $run['printer_id'] ) ? 'device:' . (int) $run['printer_id'] : '' ),
			'queue'       => $queue,
			'file'        => $file,
			'failure'     => (string) $run['failure_reason'],
			'now'         => time(),
		);
	}

	/**
	 * Hat der Drucker die Datei dieser Platte geladen?
	 *
	 * @param array  $run     Platte.
	 * @param object $printer Bambu-Drucker.
	 * @return bool
	 */
	protected static function file_is_on_printer( array $run, $printer ) {
		$plate = PlateJobRepository::find( (int) $run['plate_job_id'] );

		return $plate && RunFlow::file_matches( (string) $printer->current_file, (string) $plate->file_name );
	}

	/**
	 * Stand von Slicen und Warteschlange einer Platte (siehe RunFlow::queue_state()).
	 *
	 * @param array       $run   Platte.
	 * @param object      $plate Plattendatei.
	 * @param object|null $bambu Bambu-Drucker.
	 * @return array
	 */
	protected static function queue_view( array $run, $plate, $bambu ) {
		$note = null;

		if ( in_array( $plate->status, array( 'wird_geslict', 'fehlgeschlagen' ), true ) ) {
			$latest = SlicingJobRepository::latest_for_plate( (int) $plate->id );
			$note   = BambuDruck::slicing_note(
				$plate->status,
				$latest ? array(
					'status'        => $latest->status,
					'error_message' => (string) $latest->error_message,
					'created_ts'    => $latest->created_at ? (int) strtotime( $latest->created_at . ' UTC' ) : 0,
					'started_ts'    => $latest->started_at ? (int) strtotime( $latest->started_at . ' UTC' ) : 0,
				) : null
			);
		}

		$job = ! empty( $plate->bambu_job_id ) ? BambuJobRepository::find( (int) $plate->bambu_job_id ) : null;

		$state           = RunFlow::queue_state(
			$run['status'],
			(string) $plate->status,
			$note,
			$job ? array( 'status' => $job->status, 'error_message' => (string) $job->error_message ) : null,
			$bambu ? BambuPrinterRepository::bed_is_clear( $bambu ) : null
		);
		$state['job_id'] = $job ? (int) $job->id : 0;

		return $state;
	}

	/**
	 * Platte automatisch slicen lassen; der Slicing-Worker legt das Ergebnis
	 * in die Druck-Warteschlange des Bambu-Druckers. Gedruckt wird, sobald
	 * der Drucker frei und die Platte als frei bestätigt ist.
	 *
	 * @param int $id Werkstatt-Platte.
	 * @return array {ok, status, message, run}
	 */
	public static function slice( $id ) {
		$run = RunRepository::find( (int) $id );

		if ( ! $run || empty( $run['plate_job_id'] ) ) {
			return array( 'ok' => false, 'status' => 404, 'message' => __( 'Zu dieser Platte gibt es keine Plattendatei.', 'lindenweg16' ) );
		}

		if ( ! in_array( $run['status'], array( RunFlow::FREIGEGEBEN, RunFlow::RUESTEN ), true ) ) {
			return array( 'ok' => false, 'status' => 409, 'message' => __( 'Geslict wird nur, solange die Platte auf ihren Druck wartet.', 'lindenweg16' ) );
		}

		$result = SlicingService::enqueue_plate( (int) $run['plate_job_id'] );

		if ( ! $result['ok'] ) {
			return array( 'ok' => false, 'status' => 422, 'message' => $result['error'] );
		}

		AuditLog::record( 'erp_platte_slicen', 'run', (int) $id, array( 'slicing_job_id' => (int) $result['slicing_job_id'] ) );

		return array( 'ok' => true, 'status' => 200, 'message' => __( 'Wird geslict. Danach geht die Platte von selbst in die Warteschlange des Druckers.', 'lindenweg16' ), 'run' => self::view_by_id( (int) $id ) );
	}

	/**
	 * Fehlgeschlagenen oder stornierten Druckauftrag dieser Platte mit
	 * derselben Druckdatei erneut einreihen (etwa nach „Filament nicht im
	 * AMS“), solange die Platte noch auf ihren Druck wartet.
	 *
	 * @param int $id Werkstatt-Platte.
	 * @return array {ok, status, message, run}
	 */
	public static function requeue( $id ) {
		$run   = RunRepository::find( (int) $id );
		$plate = $run && ! empty( $run['plate_job_id'] ) ? PlateJobRepository::find( (int) $run['plate_job_id'] ) : null;

		if ( ! $plate || empty( $plate->bambu_job_id ) ) {
			return array( 'ok' => false, 'status' => 404, 'message' => __( 'Zu dieser Platte gibt es keinen Druckauftrag.', 'lindenweg16' ) );
		}

		if ( ! in_array( $run['status'], array( RunFlow::FREIGEGEBEN, RunFlow::RUESTEN ), true ) ) {
			return array( 'ok' => false, 'status' => 409, 'message' => __( 'Erneut einreihen geht nur, solange die Platte auf ihren Druck wartet.', 'lindenweg16' ) );
		}

		$result = BambuService::requeue_job( (int) $plate->bambu_job_id );

		if ( ! $result['ok'] ) {
			return array( 'ok' => false, 'status' => 422, 'message' => $result['error'] );
		}

		return array( 'ok' => true, 'status' => 200, 'message' => __( 'Erneut in die Warteschlange gelegt.', 'lindenweg16' ), 'run' => self::view_by_id( (int) $id ) );
	}

	/**
	 * „Platte ist frei“ beim Rüsten: Die Platte des Bambu-Druckers dieser
	 * Werkstatt-Platte ist geräumt, die Warteschlange darf wieder drucken.
	 *
	 * @param int $id Werkstatt-Platte.
	 * @return array {ok, status, message, run}
	 */
	public static function clear_bed( $id ) {
		$run     = RunRepository::find( (int) $id );
		$printer = $run && ! empty( $run['bambu_printer'] ) ? BambuPrinterRepository::find_by_printer_id( $run['bambu_printer'] ) : null;

		if ( ! $printer ) {
			return array( 'ok' => false, 'status' => 404, 'message' => __( 'Zu dieser Platte gehört kein Bambu-Drucker.', 'lindenweg16' ) );
		}

		$result = BambuPrinterRepository::mark_bed_clear( (int) $printer->id );

		if ( ! $result['ok'] ) {
			return array( 'ok' => false, 'status' => 409, 'message' => __( 'Der Drucker meldet gerade einen laufenden Druck – die Platte kann noch nicht frei sein.', 'lindenweg16' ) );
		}

		AuditLog::record( 'bambu_platte_frei', 'bambu_printer', (int) $printer->id, array( 'drucker' => $printer->printer_id, 'platte' => (int) $id ) );

		return array( 'ok' => true, 'status' => 200, 'message' => __( 'Platte als frei bestätigt.', 'lindenweg16' ), 'run' => self::view_by_id( (int) $id ) );
	}

	/**
	 * Alle Spalten des Workflows.
	 *
	 * @return array
	 */
	public static function columns() {
		self::sync_printers();

		$cols = array( 'freigegeben' => array(), 'im_druck' => array(), 'zu_melden' => array(), 'erledigt' => array() );

		foreach ( RunRepository::active() as $run ) {
			$col = RunFlow::column( $run['status'] );
			if ( isset( $cols[ $col ] ) ) {
				$cols[ $col ][] = self::view( $run );
			}
		}

		foreach ( RunRepository::done_today() as $run ) {
			$cols['erledigt'][] = self::view( $run );
		}

		$cols['freigegeben'] = self::shift_order( $cols['freigegeben'] );

		// Platten in der Druck-Warteschlange tragen ihren Platz im Plan
		// (Zeitfenster zum Plattenwechsel, siehe PlateQueue) und stehen in
		// dieser Reihenfolge vorn.
		$slots = PlateQueue::slots_by_run();

		foreach ( array( 'freigegeben', 'im_druck' ) as $col ) {
			foreach ( $cols[ $col ] as $i => $run ) {
				$cols[ $col ][ $i ]['slot'] = isset( $slots[ (int) $run['id'] ] ) ? $slots[ (int) $run['id'] ] : null;
			}
		}

		$cols['freigegeben'] = self::slot_order( $cols['freigegeben'] );

		return $cols;
	}

	/**
	 * Geplante Platten nach ihrem Platz im Plan nach vorn, die übrigen
	 * behalten ihre Reihenfolge dahinter.
	 *
	 * @param array $runs Platten mit slot (oder null).
	 * @return array
	 */
	public static function slot_order( array $runs ) {
		$keyed = array();

		foreach ( array_values( $runs ) as $i => $run ) {
			$slot    = isset( $run['slot'] ) ? $run['slot'] : null;
			$keyed[] = array( $slot ? array( 0, (string) $slot['printer'], (int) $slot['pos'] ) : array( 1, '', $i ), $run );
		}

		usort(
			$keyed,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);

		return array_column( $keyed, 1 );
	}

	/**
	 * Platte als nächste Platte ihres Druckers setzen – oder die Wahl
	 * aufheben, wenn sie es schon ist.
	 *
	 * @param int $id Werkstatt-Platte.
	 * @return array {ok, status, message, run}
	 */
	public static function pin_next( $id ) {
		$run   = RunRepository::find( (int) $id );
		$plate = $run && ! empty( $run['plate_job_id'] ) ? PlateJobRepository::find( (int) $run['plate_job_id'] ) : null;
		$job   = $plate && ! empty( $plate->bambu_job_id ) ? BambuJobRepository::find( (int) $plate->bambu_job_id ) : null;

		if ( ! $job || 'queued' !== $job->status ) {
			return array( 'ok' => false, 'status' => 409, 'message' => __( 'Als Nächstes geht nur bei einer Platte, die in der Druck-Warteschlange wartet.', 'lindenweg16' ) );
		}

		$pinned = PlateQueue::pinned_job( $job->printer_id ) === (int) $job->id;
		PlateQueue::set_pin( $job->printer_id, $pinned ? 0 : (int) $job->id );

		AuditLog::record( $pinned ? 'erp_platte_naechste_aufgehoben' : 'erp_platte_naechste', 'run', (int) $id, array( 'job' => (int) $job->id, 'drucker' => (string) $job->printer_id ) );

		return array(
			'ok'      => true,
			'status'  => 200,
			'message' => $pinned ? __( 'Wahl aufgehoben. Der Plan entscheidet wieder.', 'lindenweg16' ) : __( 'Diese Platte druckt als Nächstes.', 'lindenweg16' ),
			'run'     => self::view_by_id( (int) $id ),
		);
	}

	/**
	 * Eine zu alte wartende Platte trotzdem starten: Job freigeben und an die
	 * Spitze der Warteschlange setzen. Alle anderen Sperren gelten weiter.
	 *
	 * @param int $id Werkstatt-Platte.
	 * @return array {ok, status, message, run}
	 */
	public static function force_start( $id ) {
		$run   = RunRepository::find( (int) $id );
		$plate = $run && ! empty( $run['plate_job_id'] ) ? PlateJobRepository::find( (int) $run['plate_job_id'] ) : null;
		$job   = $plate && ! empty( $plate->bambu_job_id ) ? BambuJobRepository::find( (int) $plate->bambu_job_id ) : null;

		if ( ! $job || 'queued' !== $job->status ) {
			return array( 'ok' => false, 'status' => 409, 'message' => __( 'Das geht nur bei einer Platte, die in der Druck-Warteschlange wartet.', 'lindenweg16' ) );
		}

		PlateQueue::release_job( (int) $job->id );
		PlateQueue::set_pin( $job->printer_id, (int) $job->id );

		AuditLog::record( 'erp_platte_trotzdem_starten', 'run', (int) $id, array( 'job' => (int) $job->id, 'drucker' => (string) $job->printer_id ) );

		return array(
			'ok'      => true,
			'status'  => 200,
			'message' => __( 'Freigegeben. Die Platte startet, sobald der Drucker bereit ist.', 'lindenweg16' ),
			'run'     => self::view_by_id( (int) $id ),
		);
	}

	/**
	 * Jetzt in Minuten seit Mitternacht, in der Zeit des Shops.
	 *
	 * @return int
	 */
	public static function now_minutes() {
		$now = new \DateTimeImmutable( 'now', wp_timezone() );

		return (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' );
	}

	/**
	 * Bereite Platten nach Tageszeit ordnen: kurze am Tag, lange über Nacht.
	 *
	 * @param array $runs Platten mit id und est_minutes.
	 * @return array Platten mit zusätzlich long und hint (Code) sowie hint_text.
	 */
	public static function shift_order( array $runs ) {
		$s       = self::settings();
		$end     = ShiftOrder::minutes_of( $s['shift_end'] );
		$ordered = ShiftOrder::order( $runs, self::now_minutes(), $end, (float) $s['shift_lead_h'], (float) $s['long_h'] );
		$start   = $end - (int) round( (float) $s['shift_lead_h'] * 60 );

		foreach ( $ordered as $i => $run ) {
			$ordered[ $i ]['hint_text'] = ShiftOrder::hint_text( $run['hint'], (int) $run['est_minutes'], $start );
		}

		return $ordered;
	}

	/**
	 * Platten mit dem Stand der Bambu-Drucker abgleichen.
	 *
	 * Zuerst über den Druckauftrag: Wurde die Plattendatei automatisch
	 * geslict und über die Warteschlange gedruckt, hängt an ihr die ID des
	 * Bambu-Auftrags – dessen Status ist die verlässliche Quelle (der
	 * Dateiname auf dem Drucker heißt dann „lw16-<Job>-sliced-…“ und passt
	 * nicht zur Plattendatei).
	 *
	 * Für alle anderen Platten (von Hand in Bambu Studio geslict und
	 * gestartet) bleibt der Abgleich über den Dateinamen: Passt der vom
	 * Drucker gemeldete Name zur Plattendatei, ist genau diese gemeint.
	 * Meldet der Drucker „druckt“, ist das Rüsten vorbei; meldet er „fertig“,
	 * ist der Druck zu Ende. Kennt die Bridge noch keinen Dateinamen, gilt:
	 * nur wenn auf dem Drucker genau eine Platte läuft.
	 */
	public static function sync_printers() {
		$by_printer = array();

		foreach ( RunRepository::active() as $run ) {
			if ( ! in_array( $run['status'], array( RunFlow::FREIGEGEBEN, RunFlow::RUESTEN, RunFlow::DRUCKT ), true ) || empty( $run['bambu_printer'] ) ) {
				continue;
			}

			$job = self::queue_job_for_run( $run );

			if ( RunFlow::DRUCKT === $run['status'] ) {
				$run = self::track_pause( $run );
			}

			if ( $job ) {
				self::sync_with_job( $run, $job );
				continue;
			}

			$by_printer[ $run['bambu_printer'] ][] = $run;
		}

		foreach ( $by_printer as $bambu_id => $runs ) {
			$printer = BambuPrinterRepository::find_by_printer_id( $bambu_id );

			if ( ! $printer || ! BambuPrinterRepository::is_online( $printer ) ) {
				continue;
			}

			$run = self::run_for_file( $runs, (string) $printer->current_file );

			if ( ! $run ) {
				// Ohne Dateinamen von der Bridge: alte Regel, aber nur für
				// Platten, die schon gerüstet werden oder drucken.
				if ( '' !== trim( (string) $printer->current_file ) ) {
					continue;
				}

				$started = array_values(
					array_filter(
						$runs,
						static function ( $candidate ) {
							return in_array( $candidate['status'], array( RunFlow::RUESTEN, RunFlow::DRUCKT ), true );
						}
					)
				);

				if ( 1 !== count( $started ) ) {
					continue;
				}

				$run = $started[0];
			}

			$status = strtolower( (string) $printer->status );

			if ( in_array( $run['status'], array( RunFlow::FREIGEGEBEN, RunFlow::RUESTEN ), true ) && RunFlow::printer_started( $status ) ) {
				self::act( $run['id'], 'druckstart', array(), 0 );
			} elseif ( RunFlow::DRUCKT === $run['status'] && RunFlow::printer_ended( $status ) && $run['print_at'] && strtotime( $run['print_at'] . ' UTC' ) < time() - 120 ) {
				self::act( $run['id'], 'druckende', array( 'failed' => 'failed' === $status ), 0 );
			}
		}
	}

	/**
	 * Pausenuhr einer druckenden Platte weiterstellen: Hält der Drucker an (Pause oder
	 * Fehler), zählt die Zeit nicht als Druckzeit. Nur wenn sich etwas ändert, wird geschrieben.
	 *
	 * @param array $run Platte.
	 * @return array Platte mit aktueller Pausenuhr.
	 */
	protected static function track_pause( array $run ) {
		$printer = BambuPrinterRepository::find_by_printer_id( (string) $run['bambu_printer'] );

		if ( ! $printer || ! BambuPrinterRepository::is_online( $printer ) ) {
			return $run;
		}

		$next = PauseClock::step( $run['print_paused_s'], $run['print_pause_at'], PauseClock::is_paused( (string) $printer->status, (string) $printer->last_error ), current_time( 'mysql', true ) );

		if ( (int) $run['print_paused_s'] !== $next['paused_s'] || (string) $run['print_pause_at'] !== (string) $next['pause_at'] ) {
			$run['print_paused_s'] = $next['paused_s'];
			$run['print_pause_at'] = $next['pause_at'];
			RunRepository::update( $run['id'], array( 'print_paused_s' => $next['paused_s'], 'print_pause_at' => $next['pause_at'] ) );
		}

		return $run;
	}

	/**
	 * Der Bambu-Auftrag, über den die Datei dieser Platte gedruckt wird
	 * (automatisch geslict und in die Warteschlange gelegt), oder null.
	 *
	 * @param array $run Platte.
	 * @return object|null
	 */
	protected static function queue_job_for_run( array $run ) {
		if ( empty( $run['plate_job_id'] ) ) {
			return null;
		}

		$plate = PlateJobRepository::find( (int) $run['plate_job_id'] );

		if ( ! $plate || empty( $plate->bambu_job_id ) ) {
			return null;
		}

		return BambuJobRepository::find( (int) $plate->bambu_job_id );
	}

	/**
	 * Platte nach dem Status ihres Bambu-Auftrags weiterschalten.
	 *
	 * @param array  $run Platte.
	 * @param object $job Bambu-Auftrag.
	 */
	protected static function sync_with_job( array $run, $job ) {
		$step = RunFlow::step_for_job( $run['status'], (string) $job->status );

		foreach ( $step as $action ) {
			self::act( $run['id'], $action, array(), 0 );
		}
	}

	/**
	 * Die Platte, deren Datei der Drucker gerade geladen hat.
	 *
	 * @param array  $runs Platten eines Druckers.
	 * @param string $file Dateiname laut Drucker.
	 * @return array|null
	 */
	protected static function run_for_file( array $runs, $file ) {
		if ( '' === RunFlow::normalize_file( $file ) ) {
			return null;
		}

		foreach ( $runs as $run ) {
			$plate = ! empty( $run['plate_job_id'] ) ? PlateJobRepository::find( (int) $run['plate_job_id'] ) : null;

			if ( $plate && RunFlow::file_matches( $file, (string) $plate->file_name ) ) {
				return $run;
			}
		}

		return null;
	}

	/* ====================================================================
	 * Übergänge und Ist-Meldung
	 * ================================================================== */

	/**
	 * Eine Aktion auf einer Platte ausführen.
	 *
	 * @param int    $id      Platte.
	 * @param string $action  ruesten, druckstart, druckende, melden oder abbrechen.
	 * @param array  $input   Eingaben (bei melden: items, failure_reason, note).
	 * @param int    $user_id Handelnde Person; 0 = automatisch.
	 * @return array {ok, message, run, status}
	 */
	public static function act( $id, $action, array $input = array(), $user_id = -1 ) {
		$run = RunRepository::find( (int) $id );

		if ( ! $run ) {
			return array( 'ok' => false, 'status' => 404, 'message' => __( 'Platte nicht gefunden.', 'lindenweg16' ) );
		}

		$user_id = -1 === $user_id ? get_current_user_id() : (int) $user_id;

		if ( 'ruestzeit' === $action ) {
			return self::set_setup_minutes( $run, $input, $user_id );
		}

		if ( 'pause' === $action || 'weiter' === $action ) {
			return self::pause_setup( $run, 'pause' === $action );
		}

		// Das Rüsten lief nur, weil die Datei zum Drucker hochgeladen wurde (Maschinenzeit):
		// Wer selbst rüstet, startet die Uhr neu - ab jetzt zählt sie als Arbeitszeit.
		if ( 'ruesten' === $action && RunFlow::RUESTEN === $run['status'] && $user_id && 'hand' !== (string) $run['setup_src'] ) {
			RunRepository::update(
				$run['id'],
				array(
					'setup_at'       => current_time( 'mysql', true ),
					'setup_src'      => 'hand',
					'setup_paused_s' => 0,
					'setup_pause_at' => null,
					'worker_id'      => $user_id,
				)
			);

			return array( 'ok' => true, 'status' => 200, 'message' => __( 'Rüstzeit läuft – sie zählt jetzt als Arbeitszeit.', 'lindenweg16' ), 'run' => self::view_by_id( $run['id'] ) );
		}

		$step = RunFlow::apply( $run['status'], $action );

		if ( ! $step['ok'] ) {
			return array( 'ok' => false, 'status' => 409, 'message' => __( 'Das geht bei dieser Platte gerade nicht – vermutlich hat sie jemand anders schon weitergeschaltet.', 'lindenweg16' ) );
		}

		if ( $step['noop'] ) {
			return array( 'ok' => true, 'status' => 200, 'message' => '', 'run' => self::view( $run ) );
		}

		$now = current_time( 'mysql', true );

		switch ( $action ) {
			case 'ruesten':
				// Von Hand gestartet zählt die Rüstzeit als Arbeitszeit; der automatische Start (Upload zum Drucker) nicht.
				RunRepository::update(
					$run['id'],
					array(
						'status'         => RunFlow::RUESTEN,
						'setup_at'       => $now,
						'setup_src'      => $user_id ? 'hand' : 'auto',
						'setup_paused_s' => 0,
						'setup_pause_at' => null,
						'worker_id'      => $user_id ? $user_id : null,
					)
				);
				break;

			case 'druckstart':
				// Die Zeit des Druckers (Bambu-Auftrag) ist genauer als der Zeitpunkt, an dem wir es bemerken.
				$job      = $user_id ? null : self::queue_job_for_run( $run );
				$print_at = $now;
				$source   = $user_id ? 'hand' : 'abfrage';

				if ( $job && ! empty( $job->started_at ) && $job->started_at <= $now ) {
					$print_at = $job->started_at;
					$source   = 'drucker';
				}

				$setup_at = $run['setup_at'] && $run['setup_at'] <= $print_at ? $run['setup_at'] : $print_at;
				$paused_s = (int) $run['setup_paused_s'];

				// Reservierung: Plattengramm laut Druckdatei (sonst Revision). Gebucht wird erst bei der Ist-Meldung.
				$plan = self::plate_plan( $run, $job ? $job : self::queue_job_for_run( $run ) );

				if ( $run['setup_pause_at'] ) {
					$paused_s += max( 0, (int) strtotime( $print_at . ' UTC' ) - (int) strtotime( $run['setup_pause_at'] . ' UTC' ) );
				}

				RunRepository::update(
					$run['id'],
					array(
						'status'         => RunFlow::DRUCKT,
						'setup_at'       => $setup_at,
						// Wurde das Rüsten übersprungen, gibt es keine Rüstzeit zu messen.
						'setup_src'      => RunFlow::FREIGEGEBEN === $run['status'] ? null : $run['setup_src'],
						'setup_paused_s' => $paused_s,
						'setup_pause_at' => null,
						'print_at'       => $print_at,
						'print_src'      => $source,
						'reserved_g'     => $plan['g'] > 0 ? $plan['g'] : null,
						'reserved_src'   => $plan['g'] > 0 ? $plan['source'] : null,
						'worker_id'      => $run['worker_id'] ? $run['worker_id'] : ( $user_id ? $user_id : null ),
					)
				);
				break;

			case 'druckende':
				$end    = $now;
				$failed = ! empty( $input['failed'] );
				$job    = $user_id ? null : self::queue_job_for_run( $run );

				if ( $job && 'failed' === (string) $job->status ) {
					$failed = true;
					$end    = ! empty( $job->updated_at ) ? $job->updated_at : $now;
				} elseif ( $job && 'drucker' === (string) $run['print_src'] && ! empty( $job->completed_at ) ) {
					$end = $job->completed_at;
				}

				// Ein Ende vor dem Start oder in der Zukunft ist unplausibel: dann gilt jetzt.
				if ( $end > $now || ( $run['print_at'] && $end <= $run['print_at'] ) ) {
					$end = $now;
				}

				// Eine offene Pause endet mit dem Druck: Sie zählt bis dahin zur Pausenzeit, nicht zur Druckzeit.
				RunRepository::update(
					$run['id'],
					array(
						'status'         => RunFlow::ZU_MELDEN,
						'print_end_at'   => $end,
						'print_failed'   => $failed ? 1 : 0,
						'print_paused_s' => PauseClock::total( $run['print_paused_s'], $run['print_pause_at'], $end ),
						'print_pause_at' => null,
					)
				);
				break;

			case 'abbrechen':
				RunRepository::update(
					$run['id'],
					array(
						'status' => RunFlow::ABGEBROCHEN,
						'note'   => isset( $input['note'] ) ? sanitize_textarea_field( (string) $input['note'] ) : null,
					)
				);
				AuditLog::record( 'erp_platte_abgebrochen', 'run', $run['id'], array() );
				break;

			case 'melden':
				// Testdruck einer bestimmten Revision: Gewicht und Journal nehmen diese.
				foreach ( (array) $run['items'] as $item ) {
					if ( ! empty( $item['revision'] ) ) {
						RevisionRepository::override_for_article( (int) $item['article_id'], (int) $item['revision'] );
					}
				}

				try {
					return self::report( $run, $input, $user_id );
				} finally {
					RevisionRepository::clear_override();
				}
		}

		return array( 'ok' => true, 'status' => 200, 'message' => '', 'run' => self::view_by_id( $run['id'] ) );
	}

	/**
	 * Plattengramm einer Platte: aus der geslicten Druckdatei des Bambu-Auftrags
	 * (used_g aller Filamente inkl. Spülung, Brim, Stützen), sonst Revisionsgewicht × Teile.
	 *
	 * Gilt auch für gemischte Platten (Nesting): Deren Druckdatei ist nach dem
	 * Slicen die ganze Platte; die Verteilung auf die Positionen übernimmt
	 * FilamentBooking::distribute().
	 *
	 * @param array       $run Platte.
	 * @param object|null $job Bambu-Auftrag.
	 * @return array {g, source}
	 */
	protected static function plate_plan( array $run, $job = null ) {
		$slice_g = null;

		if ( $job && ! empty( $job->file_path ) && is_file( (string) $job->file_path ) ) {
			$info    = ModelFile::slice_info( (string) $job->file_path );
			$slice_g = $info && null !== $info['weight_g'] ? (float) $info['weight_g'] : null;
		}

		$items = array();
		foreach ( (array) $run['items'] as $item ) {
			$items[] = array(
				'weight_g' => Material::weight_kg( (int) $item['article_id'] ) * 1000,
				'qty'      => isset( $item['qty'] ) ? (float) $item['qty'] : 0,
			);
		}

		return FilamentBooking::plate_grams( $slice_g, $items );
	}

	/**
	 * Hinweis auf Überverbrauch für die Meldung.
	 *
	 * @param array $overuse [{roll, over_g}].
	 * @return string
	 */
	protected static function overuse_note( array $overuse ) {
		$parts = array();
		foreach ( $overuse as $row ) {
			/* translators: 1: Rollencode, 2: Gramm. */
			$parts[] = sprintf( __( 'Rolle %1$s: %2$s g mehr verbraucht, als sie rechnerisch hatte – bitte wiegen.', 'lindenweg16' ), $row['roll'], number_format_i18n( $row['over_g'], 0 ) );
		}

		return $parts ? ' ' . implode( ' ', $parts ) : '';
	}

	/**
	 * Ist-Menge melden: Druckjournal, Lagerzugang, Zeiten.
	 *
	 * Erst werden alle Positionen geprüft, dann geschrieben – eine
	 * halb gebuchte Platte wäre schlimmer als eine abgelehnte Meldung.
	 *
	 * @param array $run     Platte.
	 * @param array $input   items [{article_id, color, ok}], failure_reason, note.
	 * @param int   $user_id Handelnde Person.
	 * @return array {ok, message, run, status, summary}
	 */
	protected static function report( array $run, array $input, $user_id ) {
		$reason = isset( $input['failure_reason'] ) ? sanitize_key( (string) $input['failure_reason'] ) : 'keine';

		// Fehldruck: von Hand gewählt oder vom Drucker als fehlgeschlagen gemeldet (abwählbar mit booking_type=normal).
		$booking = isset( $input['booking_type'] ) ? sanitize_key( (string) $input['booking_type'] ) : ( ! empty( $run['print_failed'] ) ? FilamentBooking::TYPE_FEHLDRUCK : FilamentBooking::TYPE_NORMAL );
		$booking = FilamentBooking::TYPE_FEHLDRUCK === $booking ? FilamentBooking::TYPE_FEHLDRUCK : FilamentBooking::TYPE_NORMAL;
		$fail    = null;
		if ( FilamentBooking::TYPE_FEHLDRUCK === $booking ) {
			$fail = isset( $input['fail_reason'] ) ? sanitize_key( (string) $input['fail_reason'] ) : '';
			if ( ! in_array( $fail, FilamentBooking::FAIL_REASONS, true ) ) {
				$fail = in_array( $reason, FilamentBooking::FAIL_REASONS, true ) ? $reason : ( 'abbruch' === $reason ? 'abbruch_manuell' : 'sonstiges' );
			}
			if ( 'keine' === $reason ) {
				$reason = FilamentBooking::failure_reason_for( $fail );
			}
		}

		$check  = RunFlow::validate_report( $run['items'], isset( $input['items'] ) ? (array) $input['items'] : array(), $reason, PrintJobRepository::FAILURE_REASONS );

		if ( $check['errors'] ) {
			return array( 'ok' => false, 'status' => 422, 'message' => implode( ' ', $check['errors'] ) );
		}

		// Das Gerät gilt, wie der Bambu-Drucker jetzt verknüpft ist; die Platte kennt nur den Stand beim Freigeben.
		$device     = ! empty( $run['bambu_printer'] ) ? self::device_for( (string) $run['bambu_printer'] ) : 0;
		$printer_id = $device ? $device : (int) $run['printer_id'];

		if ( ! $printer_id || ! PrinterRepository::find( $printer_id ) ) {
			return array( 'ok' => false, 'status' => 422, 'message' => __( 'Dieser Platte ist kein Drucker aus dem Gerätestamm zugeordnet. Bitte beim Bambu-Drucker das Gerät verknüpfen – ohne Gerät lässt sich nichts ins Druckjournal buchen.', 'lindenweg16' ) );
		}

		$now       = current_time( 'mysql', true );
		$print_end = $run['print_end_at'] ? $run['print_end_at'] : $now;
		$print_h   = $run['print_at'] ? max( 0.0, round( RunFlow::hours_between( $run['print_at'], $print_end ) - PauseClock::total( $run['print_paused_s'], $run['print_pause_at'], $print_end ) / 3600, 3 ) ) : 0.0;
		$setup_h   = 0.0;

		$bambu    = self::queue_job_for_run( $run );

		// Filament: Plattengramm (Reservierung beim Druckstart oder jetzt gelesen), anteilig bei Fehldruck.
		$progress = FilamentBooking::TYPE_FEHLDRUCK === $booking
			? FilamentBooking::clamp_progress( isset( $input['progress'] ) && '' !== $input['progress'] ? $input['progress'] : ( $bambu ? $bambu->progress_percent : null ) )
			: null;
		$tray     = $bambu && null !== $bambu->ams_tray_id && '' !== $bambu->ams_tray_id ? (int) $bambu->ams_tray_id : null;

		// Als Arbeitszeit zählt nur, was von Hand gesetzt oder gestoppt wurde (abzüglich Pausen).
		// Die Zeit, in der nur die Datei zum Drucker lief, ist Maschinenzeit und wird nicht gebucht.
		if ( isset( $run['setup_min'] ) && null !== $run['setup_min'] && '' !== $run['setup_min'] ) {
			$setup_h = round( max( 0.0, (float) $run['setup_min'] ) / 60, 3 );
		} elseif ( 'hand' === (string) $run['setup_src'] && $run['setup_at'] ) {
			$setup_h = max( 0.0, round( RunFlow::hours_between( $run['setup_at'], $run['print_at'] ? $run['print_at'] : $print_end ) - (int) $run['setup_paused_s'] / 3600, 3 ) );
		}

		$qtys = array();
		foreach ( $check['items'] as $index => $item ) {
			$qtys[ $index ] = $item['qty'];
		}
		$shares = RunFlow::split_hours( $print_h, $qtys );

		$weights = array();
		foreach ( $check['items'] as $index => $item ) {
			$weights[ $index ] = array( 'weight_g' => Material::weight_kg( $item['article_id'] ) * 1000, 'qty' => $item['qty'] );
		}
		if ( ! empty( $run['reserved_g'] ) && (float) $run['reserved_g'] > 0 ) {
			$plan = array( 'g' => (float) $run['reserved_g'], 'source' => 'slice' === $run['reserved_src'] ? 'slice' : 'revision' );
		} else {
			$plan = self::plate_plan( $run, $bambu );
		}
		// Bei Revisionsgewicht gilt je Position genau Gewicht × Teile; nur die Platte aus der Datei wird verteilt.
		$planned_g = 'slice' === $plan['source'] ? FilamentBooking::distribute( $plan['g'], $weights ) : array();
		$actual_g  = array();
		foreach ( $check['items'] as $index => $item ) {
			if ( ! isset( $planned_g[ $index ] ) ) {
				$planned_g[ $index ] = round( $weights[ $index ]['weight_g'] * $item['qty'], 1 );
			}
			$actual_g[ $index ] = FilamentBooking::actual_grams( $planned_g[ $index ], $booking, $progress );
		}
		$tray_roll = null !== $tray && ! empty( $run['bambu_printer'] ) ? FilamentRolls::find_in_tray( (string) $run['bambu_printer'], $tray ) : null;

		// Welche Rolle liefert das Filament? Gescannt bzw. gewählt (Spule mit
		// Etikett oder Charge) oder die älteste mit genug Rest – ohne Rolle
		// würde der Verbrauch aus dem Bestand verschwinden, ohne dass es
		// jemand merkt.
		$chosen   = isset( $input['lots'] ) && is_array( $input['lots'] ) ? $input['lots'] : array();
		$rolls_in = isset( $input['rolls'] ) && is_array( $input['rolls'] ) ? $input['rolls'] : array();
		$bins_in  = isset( $input['bins'] ) && is_array( $input['bins'] ) ? $input['bins'] : array();
		$note     = isset( $input['note'] ) ? sanitize_textarea_field( (string) $input['note'] ) : '';
		$lot_of   = array();
		$roll_of  = array();
		$bin_of   = array();
		$used     = array();
		$errors   = array();

		foreach ( $check['items'] as $index => $item ) {
			$color = Material::color_of( $item['color'] );
			$kg    = $actual_g[ $index ] / 1000;
			$key   = $item['article_id'] . '|' . $item['color'];
			$lot   = null;

			// Eine gescannte Spule bestimmt ihre Charge – aber nur, wenn sie
			// zur Farbe passt und nicht schon leer gemeldet ist.
			if ( ! empty( $rolls_in[ $key ] ) ) {
				$roll = FilamentRolls::find( (int) $rolls_in[ $key ] );
				if ( $roll && RollAllocator::STATUS_EMPTY !== $roll['status'] ) {
					foreach ( Material::lots_for( $color ) as $candidate ) {
						if ( (int) $candidate['id'] === (int) $roll['lot_id'] ) {
							$lot               = $candidate;
							$roll_of[ $index ] = (int) $roll['id'];
						}
					}
				}
				if ( ! $lot ) {
					$errors[] = __( 'Die gewählte Rolle passt nicht zur Farbe dieser Platte oder ist leer gemeldet.', 'lindenweg16' );
				}
			}

			// Einlagern: gewählter Platz; er muss existieren und offen sein.
			$bin_id = ! empty( $bins_in[ $key ] ) ? (int) $bins_in[ $key ] : 0;
			if ( $bin_id ) {
				$bin = BinRepository::find( $bin_id );
				if ( ! $bin || empty( $bin['is_active'] ) ) {
					$errors[] = __( 'Den gewählten Lagerplatz gibt es nicht (mehr) oder er ist gesperrt.', 'lindenweg16' );
					$bin_id   = 0;
				}
			}
			$bin_of[ $index ] = $bin_id;

			// Keine Rolle gescannt: die Rolle, die im AMS-Fach des Auftrags steckt – wenn sie zur Farbe passt.
			if ( ! $lot && empty( $rolls_in[ $key ] ) && $tray_roll ) {
				foreach ( Material::lots_for( $color ) as $candidate ) {
					if ( (int) $candidate['id'] === (int) $tray_roll['lot_id'] ) {
						$lot               = $candidate;
						$roll_of[ $index ] = (int) $tray_roll['id'];
					}
				}
			}

			if ( ! $lot && ! empty( $chosen[ $key ] ) ) {
				foreach ( Material::lots_for( $color ) as $candidate ) {
					if ( (int) $candidate['id'] === (int) $chosen[ $key ] ) {
						$lot = $candidate;
					}
				}
			}

			if ( ! $lot ) {
				$lot = Material::pick_lot( Material::lots_for( $color ), $kg );
			}

			$lot_of[ $index ] = $lot ? (int) $lot['id'] : 0;
			$used[ $index ]   = array( 'color' => $color, 'kg' => round( $kg, 3 ), 'lot' => $lot );
		}

		// 1. Alles prüfen.
		$jobs = array();

		foreach ( $check['items'] as $index => $item ) {
			$validated = PrintJobRepository::validate(
				array(
					'filament_lot_id' => $lot_of[ $index ],
					'printer_id'     => $printer_id,
					'article_id'     => $item['article_id'],
					'color'          => $item['color'],
					'parts_planned'  => $item['qty'],
					'parts_ok'       => $item['ok'],
					'failure_reason' => $item['scrap'] > 0 ? $reason : 'keine',
					'print_time_h'   => $shares[ $index ],
					'plate_changes'  => 0 === $index ? 1 : 0,
					'note'           => sprintf( /* translators: %d: Plattennummer. */ __( 'Platte %d', 'lindenweg16' ), $run['id'] ) . ( '' !== $note ? ' – ' . $note : '' ),
					'roll_id'                 => isset( $roll_of[ $index ] ) ? $roll_of[ $index ] : null,
					'ams_tray_id'             => $tray,
					'planned_g'               => $planned_g[ $index ],
					'actual_g'                => $actual_g[ $index ],
					'grams_source'            => $plan['source'],
					'booking_type'            => $booking,
					'fail_reason'             => $fail,
					'progress_percent_at_end' => FilamentBooking::TYPE_FEHLDRUCK === $booking ? $progress : ( $bambu ? $bambu->progress_percent : null ),
				)
			);

			if ( $validated['errors'] ) {
				$errors = array_merge( $errors, $validated['errors'] );
				continue;
			}

			$jobs[ $index ] = $validated['data'];

			// Testdruck einer inaktiven Revision: Filament und Druckzeit zählen,
			// aber keine Menge – also kein Lagerzugang, keine Charge, keine Quote.
			if ( self::is_sample( $run, $item['article_id'] ) ) {
				$jobs[ $index ]['parts_planned']  = 0;
				$jobs[ $index ]['parts_ok']       = 0;
				$jobs[ $index ]['failure_reason'] = 'keine';
				$bin_of[ $index ]                 = 0;
			}
		}

		if ( $errors ) {
			return array( 'ok' => false, 'status' => 422, 'message' => implode( ' ', array_unique( $errors ) ) );
		}

		// Rest der Rollen vor der Buchung – für den sichtbaren Überverbrauch.
		$roll_before = array();
		$roll_use    = array();
		foreach ( $roll_of as $index => $roll_id ) {
			if ( ! isset( $roll_before[ $roll_id ] ) ) {
				$found                   = FilamentRolls::find( $roll_id );
				$roll_before[ $roll_id ] = $found ? (float) FilamentRolls::describe( $found )['remaining_g'] : null;
				$roll_use[ $roll_id ]    = 0.0;
			}
			$roll_use[ $roll_id ] += $actual_g[ $index ];
		}

		// 2. Schreiben – der Lagerzugang landet auf dem gewählten Platz.
		$job_ids = array();
		foreach ( $jobs as $index => $job ) {
			$job_id = PrintJobRepository::insert( $job, $bin_of[ $index ] );

			if ( $job_id ) {
				$job_ids[] = $job_id;
			}
		}

		// Gescannte Spulen sind jetzt in Benutzung (am Drucker dieser Platte).
		foreach ( array_unique( $roll_of ) as $roll_id ) {
			FilamentRolls::start_use( $roll_id, self::printer_name( $run ), null !== $tray ? (string) $run['bambu_printer'] : '', $tray );
		}

		$overuse = array();
		foreach ( $roll_use as $roll_id => $grams ) {
			$over = FilamentBooking::overconsumption( $roll_before[ $roll_id ], $grams );
			if ( $over > 0 ) {
				$found     = FilamentRolls::find( $roll_id );
				$overuse[] = array( 'roll' => $found ? (string) $found['roll_code'] : (string) $roll_id, 'over_g' => $over );
			}
		}

		Material::flush();

		$material_summary = array();
		foreach ( $used as $row ) {
			$lot  = $row['lot'];
			$rest = null;

			if ( $lot ) {
				$fresh = FilamentRepository::find( (int) $lot['id'] );
				$rest  = $fresh ? round( FilamentRepository::remaining_kg( $fresh ), 3 ) : null;
			}

			$material_summary[] = array(
				'color'     => $row['color'],
				'label'     => \Lindenweg16\Modules\Betrieb\ColorRegistry::label( $row['color'] ),
				'kg'        => $row['kg'],
				'lot'       => $lot ? $lot['code'] : '',
				'remaining' => $rest,
			);
		}

		$description = sprintf( /* translators: %d: Plattennummer. */ __( 'Platte %d', 'lindenweg16' ), $run['id'] );
		// Nur das Rüsten ist Arbeitszeit. Der Druck selbst ist Maschinenzeit (Druckjournal):
		// Während er läuft, arbeitet die Person an etwas anderem.
		self::book_time( 'ruestzeit', $setup_h, $description, $run['id'] );

		$items = array();
		foreach ( $check['items'] as $index => $item ) {
			$bin = $bin_of[ $index ] ? BinRepository::find( $bin_of[ $index ] ) : null;
			$row = array_merge( $item, array( 'name' => '', 'sku' => '', 'bin' => $bin ? (string) $bin['code'] : '' ) );

			foreach ( $run['items'] as $source ) {
				if ( (int) $source['article_id'] === $item['article_id'] && (string) $source['color'] === $item['color'] ) {
					$row['name'] = $source['name'];
					$row['sku']  = $source['sku'];
				}
			}

			$items[] = $row;
		}

		RunRepository::update(
			$run['id'],
			array(
				'status'         => RunFlow::ERLEDIGT,
				'print_end_at'   => $print_end,
				'reported_at'    => $now,
				'items'          => $items,
				'failure_reason' => $reason,
				'note'           => '' !== $note ? $note : null,
				'print_job_ids'  => implode( ',', $job_ids ),
				'worker_id'      => $run['worker_id'] ? $run['worker_id'] : ( $user_id ? $user_id : null ),
			)
		);

		AuditLog::record( 'erp_platte_gemeldet', 'run', $run['id'], array( 'druckjobs' => $job_ids ) );

		// Ausschuss und 0 gute Teile buchen nichts (kein Lagerereignis): Bedarf
		// trotzdem neu rechnen, damit der Restbedarf einmal und ohne Doppelplanung entsteht.
		\Lindenweg16\Modules\Betrieb\SupplyDemand::mark();

		return array(
			'ok'      => true,
			'status'  => 200,
			'message' => ( self::is_sample( $run, (int) $run['items'][0]['article_id'] ) ? __( 'Testdruck gemeldet. Nichts eingelagert.', 'lindenweg16' ) : __( 'Gemeldet und eingelagert.', 'lindenweg16' ) ) . self::overuse_note( $overuse ),
			'run'     => self::view_by_id( $run['id'] ),
			'summary' => array(
				'material'     => $material_summary,
				'items'        => $items,
				'setup_h'      => $setup_h,
				'print_h'      => $print_h,
				'print_source' => 'wandzeit_ohne_pausen',
				'booking_type' => $booking,
				'fail_reason'  => $fail,
				'progress'     => $progress,
				'grams'        => array( 'planned' => array_sum( $planned_g ), 'actual' => array_sum( $actual_g ), 'source' => $plan['source'] ),
				'overuse'      => $overuse,
			),
		);
	}

	/**
	 * Muster? Testdruck einer inaktiven Revision (ein Artikel je Testplatte).
	 *
	 * @param array $run        Platte.
	 * @param int   $article_id Artikel.
	 * @return bool
	 */
	protected static function is_sample( array $run, $article_id ) {
		foreach ( (array) $run['items'] as $item ) {
			if ( (int) $item['article_id'] === (int) $article_id && ! empty( $item['no_stock'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Rüstzeit einer Platte von Hand setzen (leer = wieder die gestoppte Zeit).
	 *
	 * Gilt bis zum Melden; danach ist die Zeit gebucht.
	 *
	 * @param array $run     Platte.
	 * @param array $input   minutes: Minuten oder leer.
	 * @param int   $user_id Handelnde Person.
	 * @return array {ok, message, run, status}
	 */
	protected static function set_setup_minutes( array $run, array $input, $user_id ) {
		if ( ! in_array( $run['status'], array( RunFlow::FREIGEGEBEN, RunFlow::RUESTEN, RunFlow::DRUCKT, RunFlow::ZU_MELDEN ), true ) ) {
			return array( 'ok' => false, 'status' => 409, 'message' => __( 'Bei dieser Platte lässt sich die Rüstzeit nicht mehr ändern.', 'lindenweg16' ) );
		}

		$raw = isset( $input['minutes'] ) ? trim( str_replace( ',', '.', (string) $input['minutes'] ) ) : '';

		if ( '' === $raw ) {
			$minutes = null;
		} elseif ( ! is_numeric( $raw ) || (float) $raw < 0 || (float) $raw > 1440 ) {
			return array( 'ok' => false, 'status' => 422, 'message' => __( 'Die Rüstzeit muss zwischen 0 und 1440 Minuten liegen.', 'lindenweg16' ) );
		} else {
			$minutes = round( (float) $raw, 1 );
		}

		RunRepository::update( $run['id'], array( 'setup_min' => $minutes ) );
		AuditLog::record( 'erp_platte_ruestzeit', 'run', $run['id'], array( 'minuten' => $minutes, 'vorher' => isset( $run['setup_min'] ) ? $run['setup_min'] : null ) );

		return array( 'ok' => true, 'status' => 200, 'message' => __( 'Rüstzeit gespeichert.', 'lindenweg16' ), 'run' => self::view_by_id( $run['id'] ) );
	}

	/**
	 * Rüsten pausieren oder fortsetzen: Die Pause zählt nicht zur Rüstzeit.
	 *
	 * @param array $run   Platte.
	 * @param bool  $pause Pausieren (true) oder weiter (false).
	 * @return array {ok, message, run, status}
	 */
	protected static function pause_setup( array $run, $pause ) {
		if ( RunFlow::RUESTEN !== $run['status'] ) {
			return array( 'ok' => false, 'status' => 409, 'message' => __( 'Pausieren geht nur, solange die Platte gerüstet wird.', 'lindenweg16' ) );
		}

		if ( 'hand' !== (string) $run['setup_src'] ) {
			return array( 'ok' => false, 'status' => 409, 'message' => __( 'Die Rüstzeit läuft nicht von Hand. Erst „Rüstzeit selbst messen“ tippen.', 'lindenweg16' ) );
		}

		$now = current_time( 'mysql', true );

		if ( $pause && ! $run['setup_pause_at'] ) {
			RunRepository::update( $run['id'], array( 'setup_pause_at' => $now ) );
			$message = __( 'Rüsten pausiert.', 'lindenweg16' );
		} elseif ( ! $pause && $run['setup_pause_at'] ) {
			$paused = max( 0, (int) strtotime( $now . ' UTC' ) - (int) strtotime( $run['setup_pause_at'] . ' UTC' ) );
			RunRepository::update( $run['id'], array( 'setup_paused_s' => (int) $run['setup_paused_s'] + $paused, 'setup_pause_at' => null ) );
			$message = __( 'Rüsten läuft weiter.', 'lindenweg16' );
		} else {
			$message = '';
		}

		return array( 'ok' => true, 'status' => 200, 'message' => $message, 'run' => self::view_by_id( $run['id'] ) );
	}

	/**
	 * Zeit buchen – in Stücken von höchstens 24 Stunden.
	 *
	 * Ein Druck über das Wochenende dauert länger als ein Tag; die
	 * Zeiterfassung lässt je Eintrag höchstens 24 Stunden zu.
	 *
	 * @param string $category    Kategorie der Zeit (der Workflow bucht nur ruestzeit).
	 * @param float  $hours       Stunden.
	 * @param string $description Beschreibung.
	 * @param int    $run_id      Platte.
	 */
	protected static function book_time( $category, $hours, $description, $run_id ) {
		$left = round( (float) $hours, 3 );

		while ( $left > 0.0005 ) {
			$part      = min( 24.0, $left );
			$validated = TimeRepository::validate(
				array(
					'category'    => $category,
					'hours'       => $part,
					'description' => $description,
					'run_id'      => $run_id,
				)
			);

			if ( ! $validated['errors'] ) {
				TimeRepository::insert( $validated['data'] );
			}

			$left = round( $left - $part, 3 );
		}
	}
}
