<?php
/**
 * Daten für die nativen ERP-Seiten Druckfarm, Aufträge und Versand.
 *
 * Die Seiten im wp-admin bleiben unverändert; hier werden dieselben
 * Datenquellen (Repositories, WooCommerce, DHL-Anbindung) als JSON
 * bereitgestellt, damit die Oberfläche sie ohne eingebettete Seite zeigt.
 * Schreibende Vorgänge rufen die vorhandenen Fachklassen auf – es gibt
 * keine zweite Geschäftslogik.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Betrieb\Admin\BambuPrintersPage;
use Lindenweg16\Modules\Betrieb\Admin\ShippingPage;
use Lindenweg16\Modules\Betrieb\Bambu\BambuJobRepository;
use Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository;
use Lindenweg16\Core\Lock;
use Lindenweg16\Modules\Betrieb\BinRepository;
use Lindenweg16\Modules\Betrieb\ColorRegistry;
use Lindenweg16\Modules\Betrieb\OrderAllocation;
use Lindenweg16\Modules\Betrieb\OrderLines;
use Lindenweg16\Modules\Betrieb\StockRepository;
use Lindenweg16\Modules\Betrieb\WooIntegration;
use Lindenweg16\Modules\Betrieb\ContactRepository;
use Lindenweg16\Modules\Betrieb\Dhl\DhlClient;
use Lindenweg16\Modules\Betrieb\Dhl\DhlLabelRepository;
use Lindenweg16\Modules\Betrieb\Dhl\DhlProduct;
use Lindenweg16\Modules\Betrieb\Dhl\DhlShipping;
use Lindenweg16\Modules\Betrieb\Dhl\Versandmail;
use Lindenweg16\Modules\Betrieb\MaintenanceRepository;
use Lindenweg16\Modules\Betrieb\OrderOpsRepository;
use Lindenweg16\Modules\Betrieb\OrderInserts;
use Lindenweg16\Modules\Betrieb\OrderPicking;
use Lindenweg16\Modules\Betrieb\PrinterRepository;
use Lindenweg16\Modules\Betrieb\PrintJobRepository;
use Lindenweg16\Modules\Production\DhlTracking;

/**
 * Bereitet die Daten der nativen Seiten auf.
 */
class Screens {

	/**
	 * Druckerstatus-Wörter, wie sie die Karten im wp-admin zeigen.
	 *
	 * @return array
	 */
	public static function printer_status_labels() {
		return array(
			'mqtt_getrennt' => __( 'Drucker nicht erreichbar', 'lindenweg16' ),
			'idle'          => __( 'bereit', 'lindenweg16' ),
			'running'       => __( 'druckt', 'lindenweg16' ),
			'prepare'       => __( 'bereitet vor', 'lindenweg16' ),
			'pause'         => __( 'pausiert', 'lindenweg16' ),
			'finish'        => __( 'fertig', 'lindenweg16' ),
			'failed'        => __( 'Fehler', 'lindenweg16' ),
		);
	}

	/**
	 * Farbe und Text eines AMS-Fachs; leere Fächer entfallen.
	 *
	 * Reine Aufbereitung ohne Datenbank: Die Bridge liefert Farben als
	 * Hex mit Alphakanal und Restmengen manchmal leer oder negativ.
	 *
	 * @param array $units AMS-Einheiten wie aus BambuPrinterRepository::ams_units().
	 * @return array Liste von {material, color, remain}.
	 */
	public static function ams_trays( array $units ) {
		$out = array();

		foreach ( $units as $unit ) {
			foreach ( (array) ( isset( $unit['trays'] ) ? $unit['trays'] : array() ) as $tray ) {
				$material = isset( $tray['type'] ) ? trim( (string) $tray['type'] ) : '';

				if ( '' === $material ) {
					continue;
				}

				$color  = isset( $tray['color'] ) ? preg_replace( '/[^0-9A-Fa-f]/', '', (string) $tray['color'] ) : '';
				$color  = $color ? substr( str_pad( $color, 6, '0' ), 0, 6 ) : 'cccccc';
				$remain = isset( $tray['remain'] ) && null !== $tray['remain'] && '' !== $tray['remain'] ? (int) $tray['remain'] : null;

				if ( null !== $remain && ( $remain < 0 || $remain > 100 ) ) {
					$remain = null;
				}

				$out[] = array(
					'material' => $material,
					'color'    => '#' . strtolower( $color ),
					'remain'   => $remain,
				);
			}
		}

		return $out;
	}

	/**
	 * Live-Stand aller Bambu-Drucker.
	 *
	 * @return array
	 */
	public static function printer_farm() {
		$labels = self::printer_status_labels();
		$out    = array();

		foreach ( BambuPrinterRepository::all() as $printer ) {
			$online = BambuPrinterRepository::is_online( $printer );
			$status = strtolower( (string) $printer->status );

			$snapshot = '';
			if ( $printer->snapshot_at ) {
				$snapshot = Shell::nonce_url(
					add_query_arg(
						array(
							'action'     => 'lw16_bambu_snapshot',
							'printer_id' => $printer->printer_id,
							't'          => strtotime( $printer->snapshot_at . ' UTC' ),
						),
						admin_url( 'admin-post.php' )
					),
					BambuPrintersPage::NONCE . '_snapshot'
				);
			}

			$out[] = array(
				'id'        => $printer->printer_id,
				'name'      => $printer->name,
				'model'     => (string) $printer->printer_model,
				'online'    => (bool) $online,
				'status'    => $online ? $status : 'offline',
				'text'      => $online ? ( isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $printer->status ) : __( 'offline', 'lindenweg16' ),
				'progress'  => $online && null !== $printer->progress_percent ? (int) $printer->progress_percent : null,
				'remaining' => $online && null !== $printer->remaining_minutes ? (int) $printer->remaining_minutes : null,
				'nozzle'    => $online && null !== $printer->nozzle_temp ? (float) $printer->nozzle_temp : null,
				'bed'       => $online && null !== $printer->bed_temp ? (float) $printer->bed_temp : null,
				'trays'     => $online ? self::ams_trays( BambuPrinterRepository::ams_units( $printer ) ) : array(),
				'error'     => \Lindenweg16\Modules\Betrieb\Bambu\BambuFehlertexte::anzeige( (string) $printer->last_error ),
				'queue'     => (int) BambuJobRepository::count_queued( $printer->printer_id ),
				'seen'      => $printer->last_seen_at ? strtotime( $printer->last_seen_at . ' UTC' ) : 0,
				'snapshot'  => $snapshot,
				'service'   => self::service_reasons( $printer->printer_id ),
			);
		}

		return $out;
	}

	/**
	 * Fällige Wartung zu einem Bambu-Drucker (über das verknüpfte Gerät).
	 *
	 * @param string $bambu_id Bambu-Drucker.
	 * @return string[]
	 */
	protected static function service_reasons( $bambu_id ) {
		$device = Workflow::device_for( $bambu_id );
		$row    = $device ? PrinterRepository::find( $device ) : null;

		return $row ? MaintenanceRepository::reasons_for( $row ) : array();
	}

	/**
	 * Die Akte eines Druckers: Live-Stand, aktuelle Platte, Verlauf, Wartung.
	 *
	 * @param string $bambu_id Bambu-Drucker.
	 * @return array|null
	 */
	public static function printer_file( $bambu_id ) {
		$printer = BambuPrinterRepository::find_by_printer_id( sanitize_key( (string) $bambu_id ) );

		if ( ! $printer ) {
			return null;
		}

		$live = array();
		foreach ( self::printer_farm() as $row ) {
			if ( $row['id'] === $printer->printer_id ) {
				$live = $row;
			}
		}

		$device   = Workflow::device_for( $printer->printer_id );
		$row      = $device ? PrinterRepository::find( $device ) : null;
		$history  = array();
		$current  = null;
		$week_min = 0.0;
		$since    = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$job_ids  = array();

		foreach ( RunRepository::for_printer( $printer->printer_id, 25 ) as $run ) {
			$lines = array();
			foreach ( $run['items'] as $item ) {
				$lines[] = (int) $item['qty'] . '× ' . ( isset( $item['name'] ) ? $item['name'] : '' );
			}

			if ( in_array( $run['status'], array( RunFlow::RUESTEN, RunFlow::DRUCKT, RunFlow::ZU_MELDEN ), true ) && ! $current ) {
				$current = array( 'id' => (int) $run['id'], 'status' => $run['status'], 'text' => implode( ', ', $lines ) );
			}

			$minutes = Variance::run_minutes( $run );

			if ( ! empty( $run['print_job_ids'] ) ) {
				$job_ids = array_merge( $job_ids, explode( ',', (string) $run['print_job_ids'] ) );
			}

			if ( $minutes && (string) $run['reported_at'] >= $since ) {
				$week_min += $minutes['print'];
			}

			$history[] = array(
				'id'     => (int) $run['id'],
				'status' => $run['status'],
				'text'   => implode( ', ', $lines ),
				'when'   => $run['reported_at'] ? strtotime( $run['reported_at'] . ' UTC' ) : ( $run['released_at'] ? strtotime( $run['released_at'] . ' UTC' ) : 0 ),
				'plan'   => (int) $run['est_minutes'],
				'actual' => $minutes ? (int) round( $minutes['print'] ) : null,
			);
		}

		$log = array();
		if ( $device ) {
			foreach ( array_slice( MaintenanceRepository::for_printer( $device ), 0, 6 ) as $entry ) {
				$log[] = array(
					'on'   => $entry['performed_on'],
					'type' => (string) $entry['interval_type'],
					'part' => (string) $entry['part_replaced'],
					'note' => (string) $entry['note'],
				);
			}
		}

		return array(
			'id'       => $printer->printer_id,
			'name'     => $printer->name,
			'model'    => (string) $printer->printer_model,
			'live'     => $live,
			'current'  => $current,
			'week_h'   => round( $week_min / 60, 1 ),
			'service'  => $live ? $live['service'] : array(),
			'log'      => $log,
			'history'  => $history,
			'device'   => $row ? array(
				'code'   => (string) $row['code'],
				'status' => (string) $row['status'],
				// Stunden des Geräts plus die der Platten dieses Druckers, die beim Melden auf einem anderen Gerät landeten.
				'hours'  => round( PrintJobRepository::operating_hours( $device ) + PrintJobRepository::hours_elsewhere( $job_ids, $device ), 1 ),
			) : null,
			'linked'   => (bool) $device,
			'free'     => BambuPrinterRepository::free_prints( $printer->printer_id, 20 ),
		);
	}

	/**
	 * Aufträge (Bestellungen im Betrieb) mit Kontakt und Wert.
	 *
	 * @param string $status Filter: alle, entwurf, bestaetigt, storniert.
	 * @return array
	 */
	public static function orders( $status = '' ) {
		$args = array( 'limit' => 100 );

		if ( in_array( $status, array( 'entwurf', 'bestaetigt', 'storniert' ), true ) ) {
			$args['order_status'] = $status;
		}

		$contacts = array();
		$out      = array();

		foreach ( OrderOpsRepository::all( $args ) as $order ) {
			$cid = (int) $order['contact_id'];

			if ( $cid && ! isset( $contacts[ $cid ] ) ) {
				$row              = ContactRepository::find( $cid );
				$contacts[ $cid ] = $row ? (string) $row['company'] : '';
			}

			// Direktverkauf ohne Kontakt: Name vom Angebot. Rechnung nur bei
			// Aufträgen von Hand – Shop-Bestellungen haben ihre eigene.
			$manual  = ! (int) $order['wc_order_id'];
			$invoice = $manual ? \Lindenweg16\Modules\Accounting\InvoiceGenerator::get_by_order_op( (int) $order['id'] ) : null;
			$name    = $cid ? $contacts[ $cid ] : ( $manual ? \Lindenweg16\Erp\Pages\AuftragRechnung::customer( $order )['name'] : '' );

			$out[] = array(
				'id'      => (int) $order['id'],
				'wc'      => (int) $order['wc_order_id'],
				'contact' => $name,
				'manual'  => $manual,
				'invoice_number' => $invoice ? (string) $invoice->rechnungsnummer : '',
				'date'    => OrderOpsRepository::order_date( $order ),
				'value'   => OrderOpsRepository::order_value( $order ),
				'status'  => (string) $order['order_status'],
				'invoice' => (string) $order['invoice_status'],
				'overdue' => OrderOpsRepository::is_overdue( $order ),
			);
		}

		return $out;
	}

	/**
	 * Entwurf bestätigen.
	 *
	 * @param int $id Auftrag.
	 * @return array {ok, message}
	 */
	public static function confirm_order( $id ) {
		$ok = OrderOpsRepository::confirm( (int) $id );

		return array(
			'ok'      => $ok,
			'message' => $ok
				? __( 'Bestellung bestätigt, Lagerabgang und offener Posten gebucht.', 'lindenweg16' )
				: __( 'Nur Entwürfe lassen sich bestätigen.', 'lindenweg16' ),
		);
	}

	/**
	 * Zusammenfassung des Bestellinhalts: erste drei Positionen.
	 *
	 * @param array $lines Liste von {qty, name}.
	 * @return string
	 */
	public static function summarize_items( array $lines ) {
		if ( ! $lines ) {
			return '—';
		}

		$parts = array();
		foreach ( array_slice( $lines, 0, 3 ) as $line ) {
			$parts[] = $line['qty'] . '× ' . $line['name'];
		}

		if ( count( $lines ) > 3 ) {
			/* translators: %d: Anzahl weiterer Positionen. */
			$parts[] = sprintf( __( '… und %d weitere', 'lindenweg16' ), count( $lines ) - 3 );
		}

		return implode( ', ', $parts );
	}

	/**
	 * Die DHL-Angaben, die die Oberfläche braucht.
	 *
	 * @return array {configured, sandbox, products}
	 */
	protected static function dhl_info() {
		$dhl = array(
			'configured' => (bool) DhlClient::configured(),
			'sandbox'    => (bool) ( DhlClient::configured() && DhlClient::sandbox() ),
			'products'   => array(),
		);

		foreach ( DhlProduct::all() as $key => $product ) {
			$dhl['products'][] = array( 'id' => $key, 'label' => $product );
		}

		return $dhl;
	}

	/**
	 * Eine Bestellung als Karte des Versand-Workflows.
	 *
	 * Die Stufe ergibt sich aus den Tatsachen, nicht aus einem Merker: Bezahlt
	 * ist die Bestellung zu kommissionieren, kommissioniert ohne Label zu
	 * packen, mit Label zu versenden, im Status „abgeschlossen“ versendet. So kann der Stand nie von der Wirklichkeit
	 * abweichen, auch wenn jemand im Shop etwas anders macht.
	 *
	 * @param \WC_Order $order Bestellung.
	 * @param array     $dhl   Angaben aus dhl_info().
	 * @return array
	 */
	protected static function ship_entry( $order, array $dhl ) {
		$id    = $order->get_id();
		$lines = array();

		foreach ( $order->get_items() as $item ) {
			$lines[] = array( 'qty' => $item->get_quantity(), 'name' => $item->get_name() );
		}

		$land  = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
		$label = DhlLabelRepository::for_order( $id );
		$rows  = DhlTracking::rows_for_order( $id );
		$row   = $rows ? $rows[0] : null;
		$stage = OrderProcess::stage( $order );

		$entry = array(
			'id'        => $id,
			'number'    => $order->get_order_number(),
			'ts'        => $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0,
			'status'    => wc_get_order_status_name( $order->get_status() ),
			'stage'     => $stage,
			'name'      => $order->get_formatted_shipping_full_name() ? $order->get_formatted_shipping_full_name() : $order->get_formatted_billing_full_name(),
			'place'     => trim( $order->get_shipping_postcode() . ' ' . $order->get_shipping_city() . ' ' . $land ),
			'content'   => self::summarize_items( $lines ),
			'tracking'  => $row ? (string) $row->tracking_nummer : (string) DhlTracking::extract_tracking_number( $order ),
			'tstatus'   => $row ? DhlTracking::status_text( $row->aktueller_status, isset( $row->status_code ) ? $row->status_code : '' ) : '',
			'slip'      => Shell::nonce_url( admin_url( 'admin-post.php?action=lw16_packliste&order_id=' . $id ), 'lw16_packliste_' . $id ),
			'edit'      => $order->get_edit_order_url(),
			'label'     => null,
			'suggested' => null,
		);

		$see_cost               = Access::can( 'finanzen.kosten' );
		// Weitere Pakete: jede weitere Zeile der Sendungsverfolgung, dazu
		// Nummern, die nur in der Bestellung stehen (vor DB_VERSION 66).
		$more = array();
		foreach ( array_slice( $rows, 1 ) as $weitere ) {
			$more[] = (string) $weitere->tracking_nummer;
		}
		$more                   = array_merge( $more, array_map( 'strval', (array) $order->get_meta( DhlShipping::META_MORE ) ) );
		$entry['tracking_more'] = array_values( array_unique( array_filter( array_diff( $more, array( $entry['tracking'] ) ) ) ) );
		$entry['labels']        = array();

		foreach ( DhlLabelRepository::all_for_order( $id ) as $l ) {
			$entry['labels'][] = array(
				'id'      => (int) $l->id,
				'number'  => (string) $l->shipment_no,
				'product' => DhlProduct::label( $l->product ),
				'weight'  => (int) $l->weight_g,
				'pdf'     => Shell::nonce_url( admin_url( 'admin-post.php?action=lw16_betrieb_dhl_pdf&label=' . (int) $l->id ), 'lw16_betrieb_dhl_pdf_' . (int) $l->id ),
				// Porto nur mit dem Recht, Preise und Kosten zu sehen.
				'cost'    => $see_cost && null !== $l->kosten_netto ? (float) $l->kosten_netto : null,
				'cost_note' => $see_cost ? (string) $l->kosten_info : '',
			);
		}

		$entry['cost_total'] = $see_cost ? DhlLabelRepository::cost_for_order( $id ) : null;

		if ( $label ) {
			$entry['label'] = array(
				'id'      => (int) $label->id,
				'product' => DhlProduct::label( $label->product ),
				'weight'  => (int) $label->weight_g,
				'pdf'     => Shell::nonce_url( admin_url( 'admin-post.php?action=lw16_betrieb_dhl_pdf&label=' . (int) $label->id ), 'lw16_betrieb_dhl_pdf_' . (int) $label->id ),
			);
		}

		if ( $dhl['configured'] && in_array( $stage, array( 'pack', 'send' ), true ) ) {
			$weight             = DhlShipping::weight_g( $order );
			$entry['suggested'] = array(
				'weight'  => $label ? 0 : (int) $weight,
				'product' => DhlProduct::for_destination( $land, $weight, 1 === (int) \Lindenweg16\Core\Settings::get( 'dhl_versand_warenpost', 0 ) ),
			);
		}

		return $entry;
	}

	/**
	 * Versand-Workflow: offene Bestellungen und heute Versendetes.
	 *
	 * Die Kennzahlen (`kpi`) zählen alle offenen Bestellungen per Abfrage,
	 * nicht nur die angezeigte Seite. Angezeigt wird seitenweise, älteste
	 * zuerst; die Seitenzahl steht in `paging`.
	 *
	 * @param int $page     Seite, ab 1.
	 * @param int $per_page Einträge je Seite.
	 * @return array {orders, dhl, kpi, paging}
	 */
	public static function shipping( $page = 1, $per_page = 100 ) {
		$dhl = self::dhl_info();

		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array( 'orders' => array(), 'dhl' => $dhl, 'kpi' => self::shipping_kpi( array( 'total' => 0, 'oldest' => 0, 'overdue' => 0 ) ), 'paging' => array( 'page' => 1, 'per_page' => (int) $per_page, 'total' => 0, 'pages' => 1 ) );
		}

		$page     = max( 1, (int) $page );
		$per_page = max( 1, min( 500, (int) $per_page ) );
		$orders   = array();
		$since    = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->getTimestamp();
		$status   = array( 'wc-processing', 'wc-on-hold', 'wc-' . OrderPicking::STATUS );

		// Älteste zuerst: Wer am längsten wartet, steht oben.
		$open = wc_get_orders( array( 'status' => $status, 'limit' => $per_page, 'paged' => $page, 'paginate' => true, 'orderby' => 'date', 'order' => 'ASC' ) );

		OrderProcess::prime( (array) $open->orders );

		foreach ( (array) $open->orders as $order ) {
			$orders[] = self::ship_entry( $order, $dhl );
		}

		OrderProcess::unprime();

		// Heute Versendetes steht nur auf der ersten Seite.
		if ( 1 === $page ) {
			foreach ( wc_get_orders( array( 'status' => array( 'wc-completed' ), 'limit' => 50, 'orderby' => 'date', 'order' => 'DESC', 'date_completed' => '>=' . $since ) ) as $order ) {
				$orders[] = self::ship_entry( $order, $dhl );
			}
		}

		return array(
			'orders' => $orders,
			'dhl'    => $dhl,
			'kpi'    => self::shipping_kpi( self::open_figures( $status, (int) $open->total ) ),
			'paging' => array( 'page' => $page, 'per_page' => $per_page, 'total' => (int) $open->total, 'pages' => max( 1, (int) $open->max_num_pages ) ),
		);
	}

	/**
	 * Alle offenen Bestellungen (alle Seiten) – für Stapelaktionen, die nichts auslassen dürfen.
	 *
	 * @return array {orders, dhl}
	 */
	public static function shipping_all() {
		$page   = 1;
		$orders = array();

		do {
			$data   = self::shipping( $page, 100 );
			$orders = array_merge( $orders, $data['orders'] );
			++$page;
		} while ( $page <= $data['paging']['pages'] );

		return array( 'orders' => $orders, 'dhl' => $data['dhl'] );
	}

	/**
	 * Zahlen über alle offenen Bestellungen: Anzahl, ältester Eingang, überfällige.
	 *
	 * Überfällig heißt: Eingang länger als `lw16_erp_versand_frist_tage` (Standard 3) her.
	 *
	 * @param array $status Offene Status.
	 * @param int   $total  Anzahl aller offenen.
	 * @return array {total, oldest, overdue}
	 */
	protected static function open_figures( array $status, $total ) {
		$oldest = 0;
		$late   = 0;

		if ( $total > 0 ) {
			$first = wc_get_orders( array( 'status' => $status, 'limit' => 1, 'orderby' => 'date', 'order' => 'ASC' ) );
			$date  = $first ? $first[0]->get_date_created() : null;
			$oldest = $date ? (int) $date->getTimestamp() : 0;

			$days   = max( 1, (int) apply_filters( 'lw16_erp_versand_frist_tage', 3 ) );
			$cut    = wc_get_orders( array( 'status' => $status, 'limit' => 1, 'paginate' => true, 'return' => 'ids', 'date_created' => '<' . ( time() - $days * DAY_IN_SECONDS ) ) );
			$late   = (int) $cut->total;
		}

		return array( 'total' => (int) $total, 'oldest' => $oldest, 'overdue' => $late );
	}

	/**
	 * Kennzahlen für die Anzeige.
	 *
	 * @param array $f {total, oldest, overdue}
	 * @return array {open, oldest_ts, oldest_days, overdue}
	 */
	public static function shipping_kpi( array $f ) {
		return array(
			'open'        => (int) $f['total'],
			'oldest_ts'   => (int) $f['oldest'],
			'oldest_days' => $f['oldest'] ? (int) floor( ( time() - (int) $f['oldest'] ) / DAY_IN_SECONDS ) : 0,
			'overdue'     => (int) $f['overdue'],
		);
	}

	/**
	 * Scanpositionen für mehrere Bestellungen in einem Lagergang.
	 * Mehrteilige Sets bleiben in der Auftragsansicht, wo sie zusammen geprüft werden.
	 */
	public static function picking_route( array $ids ) {
		if ( ! function_exists( 'wc_get_orders' ) || ! $ids ) {
			return array( 'rows' => array(), 'orders' => array() );
		}
		$hold = OrderAllocation::refresh();
		$managed = \Lindenweg16\Modules\Betrieb\StockOwnership::is_active();
		$ctx = OrderLines::context();
		$bins = array_column( BinRepository::all( true ), 'code', 'id' );
		$bin_stock = BinRepository::balances( StockRepository::all() );
		$locations = array();
		foreach ( $bin_stock as $bin_id => $articles ) {
			if ( ! isset( $bins[ $bin_id ] ) ) {
				continue;
			}
			foreach ( $articles as $article => $colors ) {
				foreach ( $colors as $color => $qty ) {
					if ( $qty > ( $locations[ $article ][ $color ]['qty'] ?? 0 ) ) {
						$locations[ $article ][ $color ] = array( 'qty' => $qty, 'code' => $bins[ $bin_id ] );
					}
				}
			}
		}
		$rows = array();
		$orders = array();
		foreach ( wc_get_orders( array( 'include' => $ids, 'limit' => count( $ids ), 'status' => array( 'processing', 'on-hold' ) ) ) as $order ) {
			$id = (int) $order->get_id();
			$orders[ $id ] = array( 'id' => $id, 'number' => $order->get_order_number(), 'remaining' => 0, 'individual' => false, 'short' => false );
			foreach ( $hold[ $id ] ?? array() as $colors ) {
				foreach ( $colors as $line ) {
					if ( $line['missing'] > 0.0005 ) {
						$orders[ $id ]['short'] = true;
					}
				}
			}
			if ( $orders[ $id ]['short'] ) {
				continue;
			}
			// Nur was nach der einen Regel pickbar ist; die Zeilen kommen aus dem Snapshot.
			if ( ! OrderFlow::may_pick( OrderFlowService::one( $order )['state'] ) ) {
				$orders[ $id ]['short'] = true;
				continue;
			}
			$snapshot = array();
			foreach ( \Lindenweg16\Modules\Betrieb\OrderLineRepository::lines_for_order( $order, $ctx ) as $snap ) {
				$snapshot[ (int) $snap['item_id'] ][] = $snap;
			}
			foreach ( OrderPicking::lines( $order ) as $line ) {
				if ( $line['scanned'] >= $line['qty'] ) {
					continue;
				}
				$orders[ $id ]['remaining']++;
				$mapped = $snapshot[ (int) $line['id'] ] ?? array();
				$part = reset( $mapped );
				if ( ! empty( $line['parts'] ) || count( $mapped ) > 1 || ( $part && ( empty( $part['exact'] ) || abs( (float) $part['qty'] - $line['qty'] ) > 0.0005 || ColorRegistry::UNRESOLVED === $part['color'] ) ) ) {
					$orders[ $id ]['individual'] = true;
					continue;
				}
				if ( $managed && $part && empty( $hold[ $id ][ $part['article_id'] ][ $part['color'] ] ) ) {
					$orders[ $id ]['individual'] = true;
					continue;
				}
				$rows[] = $line + array(
					'order_id' => $id,
					'order_number' => $order->get_order_number(),
					'bin' => $part ? ( $locations[ $part['article_id'] ][ $part['color'] ]['code'] ?? '' ) : '',
					'color' => $part['color'] ?? '',
				);
			}
		}
		usort( $rows, static function ( $a, $b ) {
			return ( ( '' === $a['bin'] ) <=> ( '' === $b['bin'] ) ) ?: strnatcasecmp( $a['bin'], $b['bin'] ) ?: ( $a['order_id'] <=> $b['order_id'] );
		} );
		return array( 'rows' => $rows, 'orders' => array_values( $orders ) );
	}

	/**
	 * Eine Bestellung für die Packseite: Karte, Anschrift, Positionen.
	 *
	 * @param int $order_id Bestellung.
	 * @return array|null
	 */
	public static function ship_order( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order ) {
			return null;
		}

		$dhl   = self::dhl_info();
		$entry = self::ship_entry( $order, $dhl );
		$items = array();

		foreach ( OrderPicking::pick_lines( OrderPicking::lines( $order ), OrderPicking::scans( $order ) ) as $line ) {
			$items[] = array(
				'id'        => $line['id'],
				'set'       => $line['set'] ?? '',
				'name'      => $line['name'],
				'qty'       => $line['qty'],
				'sku'       => $line['sku'],
				'scanned'   => $line['scanned'],
				'scannable' => ! empty( $line['codes'] ),
			);
		}

		$entry['items']   = $items;
		$entry['beilagen'] = OrderInserts::for_order( $order );
		$entry['picked']   = OrderPicking::is_complete( OrderPicking::lines( $order ), OrderPicking::scans( $order ) ) && ! OrderInserts::missing( $entry['beilagen'], OrderInserts::checked( $order ) );
		$entry['code']     = self::friend_code( $order );
		$entry['address'] = array_values( array_filter( array_map( 'trim', explode( '<br/>', (string) $order->get_formatted_shipping_address( $order->get_formatted_billing_address() ) ) ) ) );
		$entry['address'] = array_map( 'wp_strip_all_tags', $entry['address'] );
		$entry['note']    = (string) $order->get_customer_note();
		$entry['dhl']     = $dhl;
		$entry['timeline'] = self::order_timeline( $order, $entry );
		$entry['customer'] = self::order_customer( $order );

		return $entry;
	}

	/**
	 * Der Weg einer Bestellung: Eingang, Notizen, Label, Versand.
	 *
	 * Aus den Bestellnotizen von WooCommerce und den Daten, die der Versand
	 * ohnehin kennt – nichts wird zusätzlich gespeichert.
	 *
	 * @param \WC_Order $order Bestellung.
	 * @param array     $entry Karte aus ship_entry().
	 * @return array Liste aus ts, text, kind – älteste zuerst.
	 */
	protected static function order_timeline( $order, array $entry ) {
		$events = array();

		if ( $order->get_date_created() ) {
			$events[] = array( 'ts' => $order->get_date_created()->getTimestamp(), 'text' => __( 'Bestellung eingegangen', 'lindenweg16' ), 'kind' => 'start' );
		}

		if ( $order->get_date_paid() ) {
			$events[] = array( 'ts' => $order->get_date_paid()->getTimestamp(), 'text' => __( 'Bezahlt', 'lindenweg16' ), 'kind' => 'paid' );
		}

		if ( function_exists( 'wc_get_order_notes' ) ) {
			foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id(), 'limit' => 30 ) ) as $note ) {
				$events[] = array(
					'ts'   => $note->date_created ? $note->date_created->getTimestamp() : 0,
					'text' => wp_strip_all_tags( (string) $note->content ),
					'kind' => $note->customer_note ? 'customer' : 'note',
				);
			}
		}

		if ( $order->get_date_completed() ) {
			$events[] = array( 'ts' => $order->get_date_completed()->getTimestamp(), 'text' => __( 'Versendet, Lagerabgang gebucht', 'lindenweg16' ), 'kind' => 'done' );
		}

		usort(
			$events,
			function ( $a, $b ) {
				return $a['ts'] <=> $b['ts'];
			}
		);

		return $events;
	}

	/**
	 * Wer hat bestellt, und wie oft schon?
	 *
	 * @param \WC_Order $order Bestellung.
	 * @return array
	 */
	protected static function order_customer( $order ) {
		$email = (string) $order->get_billing_email();
		$count = 0;

		if ( '' !== $email && function_exists( 'wc_get_orders' ) ) {
			$count = count( wc_get_orders( array( 'billing_email' => $email, 'limit' => 100, 'return' => 'ids', 'status' => array( 'wc-processing', 'wc-on-hold', 'wc-completed' ) ) ) );
		}

		$company = (string) $order->get_billing_company();
		$row     = OrderOpsRepository::find_by_order( $order->get_id() );
		$linked  = null;

		if ( $row && (int) $row['contact_id'] ) {
			$contact = ContactRepository::find( (int) $row['contact_id'] );
			$linked  = $contact ? array( 'id' => (int) $contact['id'], 'company' => (string) $contact['company'] ) : null;
		}

		return array(
			'name'    => trim( $order->get_formatted_billing_full_name() ),
			'company' => $company,
			'email'   => $email,
			'phone'   => (string) $order->get_billing_phone(),
			'orders'  => $count,
			'edit'    => $order->get_edit_order_url(),
			'contact' => $linked,
			'suggest' => $linked ? array() : OrderContact::suggest( ContactRepository::all(), $email, $company ),
		);
	}

	/**
	 * Als versendet melden: Lagerabgang buchen, Bestellung abschließen.
	 *
	 * Der Lagerabgang passiert hier, beim Versand – nicht erst, wenn jemand
	 * die Bestellung im Shop abschließt. Gebucht wird über die vorhandene
	 * Regel der WooCommerce-Anbindung (einmal je Bestellung, mit Sperre);
	 * der Statuswechsel danach löst sie noch einmal aus und findet nichts
	 * mehr zu tun.
	 *
	 * @param int $order_id Bestellung.
	 * @return array {ok, message}
	 */
	public static function mark_packed( $order_id, $reopen = false ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
		if ( ! $order || ! in_array( OrderProcess::stage( $order ), array( ProcessState::CAN_PACK, ProcessState::CAN_SHIP ), true ) ) {
			return array( 'ok' => false, 'message' => __( 'Bitte zuerst kommissionieren.', 'lindenweg16' ) );
		}

		if ( $reopen ) {
			$order->delete_meta_data( OrderProcess::PACKED );
			$order->save_meta_data();
			$order->add_order_note( __( 'Packliste zur erneuten Prüfung geöffnet.', 'lindenweg16' ) );
			return array( 'ok' => true, 'message' => __( 'Packliste wieder geöffnet.', 'lindenweg16' ) );
		}

		if ( ! $order->get_meta( OrderProcess::PACKED ) ) {
			$order->update_meta_data( OrderProcess::PACKED, current_time( 'mysql', true ) );
			$order->save_meta_data();
			$order->add_order_note( __( 'Packliste geprüft und Paket als gepackt bestätigt.', 'lindenweg16' ) );
		}

		return array( 'ok' => true, 'message' => __( 'Gepackt. Das Paket kann jetzt als versendet gemeldet werden.', 'lindenweg16' ) );
	}

	public static function mark_shipped( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order ) {
			return array( 'ok' => false, 'message' => __( 'Bestellung nicht gefunden.', 'lindenweg16' ) );
		}

		$stage = OrderProcess::stage( $order );
		if ( 'done' === $stage ) {
			return array( 'ok' => true, 'message' => __( 'Schon als versendet gemeldet.', 'lindenweg16' ) );
		}

		if ( ProcessState::CAN_PICK === $stage ) {
			return array( 'ok' => false, 'message' => __( 'Diese Bestellung ist noch nicht kommissioniert. Erst die Ware scannen und „Kommissioniert“ melden.', 'lindenweg16' ) );
		}

		if ( 'blocked' === $stage ) {
			return array( 'ok' => false, 'message' => __( 'Diese Bestellung ist nicht versandbereit (Status: ', 'lindenweg16' ) . wc_get_order_status_name( $order->get_status() ) . ').' );
		}

		if ( ProcessState::CAN_SHIP !== $stage ) {
			return array( 'ok' => false, 'message' => __( 'Bitte zuerst die Packliste prüfen und „Gepackt“ bestätigen.', 'lindenweg16' ) );
		}

		// Der Lagerabgang ist beim Kommissionieren gebucht; die Marke verhindert eine zweite Buchung.
		if ( ! ( new WooIntegration() )->book_stock( (int) $order_id ) ) {
			return array( 'ok' => false, 'message' => __( 'Der Lagerabgang konnte nicht gebucht werden. Prüfe Reservierung, Bestand und Artikelzuordnung.', 'lindenweg16' ) );
		}

		$order->update_status( 'completed', __( 'Versendet über das ERP.', 'lindenweg16' ) );

		\Lindenweg16\Core\AuditLog::record( 'erp_versendet', 'order', (int) $order_id, array() );

		$mail = Versandmail::nach_versand( $order );

		return array(
			'ok'      => true,
			'mail'    => $mail,
			'message' => 'gesendet' === $mail
				? __( 'Versendet. Der Kunde bekommt die Sendungsnummer per Mail.', 'lindenweg16' )
				: __( 'Versendet.', 'lindenweg16' ),
		);
	}

	/**
	 * Höchstzahl Bestellungen je Stapel-Aufruf.
	 *
	 * Ein DHL-Label dauert ein bis zwei Sekunden; 20 bleiben sicher unter
	 * der Laufzeitgrenze des Webspace. Der Rest kommt im nächsten Lauf.
	 */
	const STAPEL_MAX = 20;

	/**
	 * Welche Karten ein Stapel bearbeitet – reine Regel.
	 *
	 * Labels: Stufe „Zu packen“ mit Vorschlag (DHL eingerichtet) und einem
	 * Gewicht über 0 – ohne Gewicht entsteht kein gültiges Label.
	 * Versendet: Stufe „Gepackt – zu versenden“.
	 *
	 * @param array  $entries Karten aus ship_entry().
	 * @param string $art     labels oder versendet.
	 * @param int    $max     Höchstzahl.
	 * @return array {ids, ohne_gewicht, rest}
	 */
	public static function stapel_auswahl( array $entries, $art, $max = self::STAPEL_MAX ) {
		$ids          = array();
		$ohne_gewicht = array();

		foreach ( $entries as $e ) {
			$stage = isset( $e['stage'] ) ? (string) $e['stage'] : '';

			if ( 'versendet' === $art && 'send' === $stage ) {
				$ids[] = (int) $e['id'];
			} elseif ( 'labels' === $art && 'pack' === $stage && ! empty( $e['suggested'] ) ) {
				if ( (int) $e['suggested']['weight'] > 0 ) {
					$ids[] = (int) $e['id'];
				} else {
					$ohne_gewicht[] = (int) $e['id'];
				}
			}
		}

		return array(
			'ids'          => array_slice( $ids, 0, max( 1, (int) $max ) ),
			'ohne_gewicht' => $ohne_gewicht,
			'rest'         => max( 0, count( $ids ) - max( 1, (int) $max ) ),
		);
	}

	/**
	 * Zusammenfassung eines Stapels – reine Regel.
	 *
	 * @param string $art      labels oder versendet.
	 * @param int    $ok       Erfolgreiche.
	 * @param array  $fehler   Liste aus {number, message}.
	 * @param int    $ohne     Karten ohne Gewicht (nur labels).
	 * @param int    $rest     Für den nächsten Lauf übrig.
	 * @param int    $mails    Gesendete Versandmails (nur versendet).
	 * @return string
	 */
	public static function stapel_text( $art, $ok, array $fehler, $ohne = 0, $rest = 0, $mails = 0 ) {
		$teile = array();

		if ( 'labels' === $art ) {
			/* translators: %d: Anzahl Labels. */
			$teile[] = sprintf( _n( '%d Label erzeugt.', '%d Labels erzeugt.', $ok, 'lindenweg16' ), $ok );
		} else {
			/* translators: %d: Anzahl Bestellungen. */
			$teile[] = sprintf( _n( '%d Bestellung versendet.', '%d Bestellungen versendet.', $ok, 'lindenweg16' ), $ok );
			if ( $mails > 0 ) {
				/* translators: %d: Anzahl Mails. */
				$teile[] = sprintf( _n( '%d Versandmail geschickt.', '%d Versandmails geschickt.', $mails, 'lindenweg16' ), $mails );
			}
		}

		foreach ( $fehler as $f ) {
			$teile[] = '#' . $f['number'] . ': ' . $f['message'];
		}

		if ( $ohne > 0 ) {
			/* translators: %d: Anzahl Bestellungen. */
			$teile[] = sprintf( _n( '%d Bestellung ohne Gewicht übersprungen – bitte einzeln erzeugen.', '%d Bestellungen ohne Gewicht übersprungen – bitte einzeln erzeugen.', $ohne, 'lindenweg16' ), $ohne );
		}

		if ( $rest > 0 ) {
			/* translators: %d: Anzahl Bestellungen. */
			$teile[] = sprintf( _n( '%d weitere im nächsten Lauf.', '%d weitere im nächsten Lauf.', $rest, 'lindenweg16' ), $rest );
		}

		return implode( ' ', $teile );
	}

	/**
	 * Labels für alle Karten „Zu packen“ mit dem vorgeschlagenen Produkt und Gewicht.
	 *
	 * Jede Bestellung geht einzeln durch DhlShipping::create_label() –
	 * dieselben Prüfungen, dieselbe Ablage, derselbe automatische Druckjob
	 * wie beim Einzelknopf. Ein Fehler hält den Stapel nicht an.
	 *
	 * @return array {ok, message, erzeugt, fehler}
	 */
	public static function labels_stapel() {
		$data = self::shipping_all();

		if ( empty( $data['dhl']['configured'] ) ) {
			return array( 'ok' => false, 'message' => __( 'Der DHL-Zugang ist nicht eingerichtet.', 'lindenweg16' ) );
		}

		$wahl   = self::stapel_auswahl( $data['orders'], 'labels' );
		$karten = array();
		foreach ( $data['orders'] as $e ) {
			$karten[ (int) $e['id'] ] = $e;
		}

		if ( ! $wahl['ids'] ) {
			return array( 'ok' => false, 'message' => $wahl['ohne_gewicht'] ? self::stapel_text( 'labels', 0, array(), count( $wahl['ohne_gewicht'] ) ) : __( 'Keine Bestellung wartet auf ein Label.', 'lindenweg16' ) );
		}

		$ok     = 0;
		$fehler = array();

		foreach ( $wahl['ids'] as $id ) {
			$karte = $karten[ $id ];
			$r     = DhlShipping::create_label(
				$id,
				array(
					'product'  => (string) $karte['suggested']['product'],
					'weight_g' => (float) $karte['suggested']['weight'],
				)
			);

			if ( $r['ok'] ) {
				++$ok;
			} else {
				$fehler[] = array( 'number' => $karte['number'], 'message' => $r['message'] );
			}
		}

		\Lindenweg16\Core\AuditLog::record( 'erp_labels_stapel', '', 0, array( 'erzeugt' => $ok, 'fehler' => count( $fehler ) ) );

		return array(
			'ok'      => $ok > 0,
			'erzeugt' => $ok,
			'fehler'  => $fehler,
			'message' => self::stapel_text( 'labels', $ok, $fehler, count( $wahl['ohne_gewicht'] ), $wahl['rest'] ),
		);
	}

	/**
	 * Alle Karten „Gepackt – zu versenden“ als versendet melden.
	 *
	 * Je Bestellung derselbe Weg wie der Einzelknopf (Lagerabgang,
	 * Status, Versandmail).
	 *
	 * @return array {ok, message, versendet, fehler}
	 */
	public static function versendet_stapel() {
		$data = self::shipping_all();
		$wahl = self::stapel_auswahl( $data['orders'], 'versendet' );

		if ( ! $wahl['ids'] ) {
			return array( 'ok' => false, 'message' => __( 'Keine gepackte Bestellung wartet auf den Versand.', 'lindenweg16' ) );
		}

		$nummern = array();
		foreach ( $data['orders'] as $e ) {
			$nummern[ (int) $e['id'] ] = $e['number'];
		}

		$ok     = 0;
		$mails  = 0;
		$fehler = array();

		foreach ( $wahl['ids'] as $id ) {
			$r = self::mark_shipped( $id );

			if ( $r['ok'] ) {
				++$ok;
				$mails += isset( $r['mail'] ) && 'gesendet' === $r['mail'] ? 1 : 0;
			} else {
				$fehler[] = array( 'number' => $nummern[ $id ], 'message' => $r['message'] );
			}
		}

		return array(
			'ok'        => $ok > 0,
			'versendet' => $ok,
			'fehler'    => $fehler,
			'message'   => self::stapel_text( 'versendet', $ok, $fehler, 0, $wahl['rest'], $mails ),
		);
	}

	/**
	 * Freunde-werben-Freunde-Code des Kunden – für den Danke-Zettel.
	 *
	 * Gäste bekommen einen Code zu ihrer E-Mail-Adresse (Vorname plus Zahl).
	 *
	 * @param \WC_Order $order Bestellung.
	 * @return string Code oder leer.
	 */
	protected static function friend_code( $order ) {
		if ( ! class_exists( '\Lindenweg16\Modules\Loyalty\LoyaltyCodes' ) ) {
			return '';
		}

		return \Lindenweg16\Modules\Loyalty\LoyaltyCodes::code_for_order( $order );
	}

	/**
	 * Einen Beileger abhaken oder den Haken lösen.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $id       Regel-ID.
	 * @param bool   $checked  Abgehakt?
	 * @return array {ok, message, beilagen, picked}
	 */
	public static function tick_insert( $order_id, $id, $checked ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order ) {
			return array( 'ok' => false, 'message' => __( 'Bestellung nicht gefunden.', 'lindenweg16' ) );
		}

		if ( ! in_array( $order->get_status(), array( 'processing', 'on-hold' ), true ) ) {
			return array( 'ok' => false, 'message' => __( 'Diese Bestellung wird nicht mehr kommissioniert.', 'lindenweg16' ) );
		}

		if ( ! OrderInserts::tick( $order, (string) $id, (bool) $checked ) ) {
			return array( 'ok' => false, 'message' => __( 'Diesen Beileger gibt es bei dieser Bestellung nicht.', 'lindenweg16' ) );
		}

		$order   = wc_get_order( (int) $order_id );
		$inserts = OrderInserts::for_order( $order );

		return array(
			'ok'       => true,
			'message'  => '',
			'beilagen' => $inserts,
			'picked'   => OrderPicking::is_complete( OrderPicking::lines( $order ), OrderPicking::scans( $order ) ) && ! OrderInserts::missing( $inserts, OrderInserts::checked( $order ) ),
		);
	}

	/**
	 * Sendungsnummer eines außerhalb des ERP gekauften Labels eintragen.
	 *
	 * Wer sein Label nicht über die Schnittstelle erzeugt (zum Beispiel bei wenigen
	 * Paketen am Tag, um die Monatspauschale zu vermeiden), trägt die Nummer hier von
	 * Hand ein. Sie geht in die Sendungsverfolgung, der Kunde sieht sie im Konto.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $number   Sendungsnummer.
	 * @return array {ok, message}
	 */
	public static function set_tracking( $order_id, $number ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order ) {
			return array( 'ok' => false, 'message' => __( 'Bestellung nicht gefunden.', 'lindenweg16' ) );
		}

		$number = preg_replace( '/\s+/', '', (string) $number );

		if ( ! preg_match( '/^[0-9A-Za-z]{8,40}$/', $number ) ) {
			return array( 'ok' => false, 'message' => __( 'Das sieht nicht wie eine Sendungsnummer aus (8 bis 40 Buchstaben und Ziffern, ohne Leerzeichen).', 'lindenweg16' ) );
		}

		DhlShipping::hand_over_tracking( (int) $order_id, $number );
		\Lindenweg16\Core\AuditLog::record( 'erp_sendungsnummer_manuell', 'order', (int) $order_id, array( 'sendung' => $number ) );

		return array( 'ok' => true, 'message' => __( 'Sendungsnummer eingetragen. Der Kunde sieht sie im Konto.', 'lindenweg16' ) );
	}

	/**
	 * Eine Position der Bestellung scannen (oder, ohne Code, von Hand abhaken).
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $code     Gescannter Code; leer beim Abhaken.
	 * @param int    $item_id  Positions-ID zum Abhaken einer Position ohne Code.
	 * @return array {ok, result, message, items, picked}
	 */
	public static function scan_item( $order_id, $code, $item_id = 0, $target = 0 ) {
		$key = 'wc_stock_' . (int) $order_id;
		if ( ! Lock::acquire( $key, 5 ) ) {
			return array( 'ok' => false, 'message' => __( 'Die Bestellung ist gerade in Bearbeitung. Bitte erneut versuchen.', 'lindenweg16' ) );
		}
		try {
			return self::scan_item_locked( $order_id, $code, $item_id, $target );
		} finally {
			Lock::release( $key );
		}
	}

	/**
	 * Darf dieser Auftrag jetzt gepickt werden (E4: nie vor Vollständigkeit)?
	 *
	 * Wer scannt, übernimmt den Auftrag, wenn ihn noch niemand hat. Hat ihn
	 * eine andere Person, bleibt er bei ihr (außer mit Vollzugriff).
	 *
	 * @param \WC_Order $order Auftrag.
	 * @param bool      $claim Beim Scannen übernehmen.
	 * @return string Meldung, wenn nicht erlaubt; sonst leer.
	 */
	public static function pick_gate( $order, $claim = true ) {
		$info  = OrderFlowService::one( $order );
		$state = $info['state'];

		if ( OrderFlow::WARTET_TEILE === $state || OrderFlow::NEU === $state ) {
			return __( 'Kein Picken vor Vollständigkeit: Es ist noch nicht alles für diese Bestellung reserviert.', 'lindenweg16' );
		}

		if ( OrderFlow::WARTET_ZAHLUNG === $state ) {
			return __( 'Diese Bestellung ist noch nicht bezahlt.', 'lindenweg16' );
		}

		if ( OrderFlow::KLAEREN === $state ) {
			return __( 'Diese Bestellung muss erst geklärt werden.', 'lindenweg16' );
		}

		if ( OrderFlow::FEHLMENGE === $state ) {
			return __( 'Bei dieser Bestellung fehlt Ware (Fehlmenge). Erst klären.', 'lindenweg16' );
		}

		$me    = get_current_user_id();
		$owner = (int) $info['facts']['assigned_to'];

		if ( $owner && $me && $owner !== $me && ! Access::is_full() ) {
			$user = get_userdata( $owner );
			/* translators: %s: Name. */
			return sprintf( __( 'Diese Bestellung hat %s übernommen.', 'lindenweg16' ), $user ? $user->display_name : '#' . $owner );
		}

		if ( $claim && ! $owner && $me ) {
			\Lindenweg16\Modules\Betrieb\OrderFlowRepository::claim( (int) $order->get_id(), $me );
		}

		return '';
	}

	private static function scan_item_locked( $order_id, $code, $item_id, $target ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order ) {
			return array( 'ok' => false, 'message' => __( 'Bestellung nicht gefunden.', 'lindenweg16' ) );
		}

		if ( ! in_array( $order->get_status(), array( 'processing', 'on-hold' ), true ) ) {
			return array( 'ok' => false, 'message' => __( 'Diese Bestellung wird nicht mehr kommissioniert.', 'lindenweg16' ) );
		}

		$gate = self::pick_gate( $order );

		if ( $gate ) {
			return array( 'ok' => false, 'message' => $gate );
		}

		$lines = OrderPicking::lines( $order );
		$scans = OrderPicking::part_scans( $lines, OrderPicking::scans( $order ) );
		$lines = OrderPicking::pick_lines( $lines, $scans );

		if ( 0 !== (int) $item_id ) {
			$res    = OrderPicking::confirm_manual( $lines, $scans, (int) $item_id );
			$result = $res['ok'] ? 'ok' : 'unknown';
			$msg    = $res['ok'] ? __( 'Abgehakt.', 'lindenweg16' ) : __( 'Diese Position hat einen Code und muss gescannt werden.', 'lindenweg16' );
			$scans  = $res['scans'];
		} else {
			$targets = $target ? array_filter( $lines, static function ( $line ) use ( $target ) {
				return (int) $line['id'] === (int) $target;
			} ) : $lines;
			$res    = OrderPicking::apply_scan( $targets, $scans, $code );
			$result = $res['result'];
			$scans  = $res['scans'];
			$msg    = array(
				'ok'       => __( 'Passt.', 'lindenweg16' ),
				'unknown'  => __( 'Dieser Code gehört nicht zur Bestellung.', 'lindenweg16' ),
				'too_many' => __( 'Zu viel: Von dieser Position ist schon alles gescannt.', 'lindenweg16' ),
			)[ $result ];
		}

		if ( 'ok' === $result ) {
			OrderPicking::save_scans( $order, $scans );
		}

		$items = OrderPicking::lines( $order );
		$parts = OrderPicking::pick_lines( $items, OrderPicking::scans( $order ) );

		return array(
			'ok'      => true,
			'result'  => $result,
			'message' => $msg,
			'items'   => array_map(
				static function ( $l ) {
					return array( 'id' => $l['id'], 'scanned' => $l['scanned'] );
				},
				$parts
			),
			'picked'  => OrderPicking::is_complete( $items, OrderPicking::scans( $order ) ) && ! OrderInserts::missing( OrderInserts::for_order( $order ), OrderInserts::checked( $order ) ),
		);
	}

	/**
	 * Als kommissioniert melden: Lagerabgang buchen, Status setzen.
	 *
	 * Nur, wenn jede Position gescannt (oder abgehakt) ist.
	 *
	 * @param int $order_id Bestellung.
	 * @return array {ok, message}
	 */
	public static function mark_picked( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order ) {
			return array( 'ok' => false, 'message' => __( 'Bestellung nicht gefunden.', 'lindenweg16' ) );
		}

		if ( OrderPicking::STATUS === $order->get_status() ) {
			return array( 'ok' => true, 'message' => __( 'Schon kommissioniert.', 'lindenweg16' ) );
		}

		if ( ! in_array( $order->get_status(), array( 'processing', 'on-hold' ), true ) ) {
			return array( 'ok' => false, 'message' => __( 'Diese Bestellung lässt sich nicht kommissionieren (Status: ', 'lindenweg16' ) . wc_get_order_status_name( $order->get_status() ) . ').' );
		}

		$gate = self::pick_gate( $order, false );

		if ( $gate ) {
			return array( 'ok' => false, 'message' => $gate );
		}

		if ( ! OrderPicking::is_complete( OrderPicking::lines( $order ), OrderPicking::scans( $order ) ) ) {
			return array( 'ok' => false, 'message' => __( 'Es fehlt noch Ware: Jede Position muss gescannt sein.', 'lindenweg16' ) );
		}

		$fehlt = OrderInserts::missing( OrderInserts::for_order( $order ), OrderInserts::checked( $order ) );

		if ( $fehlt ) {
			/* translators: %s: Liste der Beileger. */
			return array( 'ok' => false, 'message' => sprintf( __( 'Es fehlen noch Beileger: %s.', 'lindenweg16' ), implode( ', ', $fehlt ) ) );
		}

		( new \Lindenweg16\Modules\Betrieb\WooIntegration() )->book_stock( (int) $order_id );

		$order->update_status( OrderPicking::STATUS, __( 'Kommissioniert über das ERP.', 'lindenweg16' ) );

		\Lindenweg16\Core\AuditLog::record( 'erp_kommissioniert', 'order', (int) $order_id, array() );

		return array( 'ok' => true, 'message' => __( 'Kommissioniert. Der Lagerabgang ist gebucht.', 'lindenweg16' ) );
	}

	/**
	 * Kommissionieren zurücknehmen: Bestand zurück, Status wieder „in Bearbeitung“.
	 *
	 * Mit Label geht es nicht: erst das Label stornieren, sonst läge ein
	 * frankiertes Paket zu einer Bestellung, die im Lager wieder offen ist.
	 *
	 * @param int $order_id Bestellung.
	 * @return array {ok, message}
	 */
	public static function unpick( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order ) {
			return array( 'ok' => false, 'message' => __( 'Bestellung nicht gefunden.', 'lindenweg16' ) );
		}

		if ( OrderPicking::STATUS !== $order->get_status() ) {
			return array( 'ok' => false, 'message' => __( 'Nur eine kommissionierte Bestellung lässt sich zurücknehmen.', 'lindenweg16' ) );
		}

		if ( DhlLabelRepository::for_order( (int) $order_id ) ) {
			return array( 'ok' => false, 'message' => __( 'Zu dieser Bestellung gibt es ein Label. Erst das Label stornieren, dann zurücknehmen.', 'lindenweg16' ) );
		}

		if ( ! ( new \Lindenweg16\Modules\Betrieb\WooIntegration() )->reverse_stock( (int) $order_id, true ) ) {
			return array( 'ok' => false, 'message' => __( 'Der Lagerabgang konnte nicht zurückgebucht werden. Bitte erneut versuchen.', 'lindenweg16' ) );
		}

		$order->delete_meta_data( OrderProcess::PACKED );
		OrderPicking::save_scans( $order, array() );
		$order->delete_meta_data( OrderInserts::META_CHECKED );
		$order->save();
		$order->update_status( 'processing', __( 'Kommissionieren zurückgenommen über das ERP.', 'lindenweg16' ) );

		\Lindenweg16\Core\AuditLog::record( 'erp_kommissionieren_zurueck', 'order', (int) $order_id, array() );

		return array( 'ok' => true, 'message' => __( 'Zurückgenommen. Der Lagerabgang ist zurückgebucht.', 'lindenweg16' ) );
	}

	/**
	 * Eine Shop-Bestellung einem Kontakt zuordnen (oder die Zuordnung lösen).
	 *
	 * Schreibt über OrderOpsRepository::update_fields mit allen bisherigen
	 * Werten der Betriebszeile, damit nichts anderes verloren geht. Mit
	 * Kontakt wird die Kundenart zur Geschäftskundenart, ohne Kontakt wieder
	 * B2C – so verlangt es die Prüfung dort.
	 *
	 * @param int $wc_order_id Shop-Bestellung.
	 * @param int $contact_id  Kontakt oder 0 zum Lösen.
	 * @return array {ok, message}
	 */
	public static function link_contact( $wc_order_id, $contact_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $wc_order_id ) : null;

		if ( ! $order ) {
			return array( 'ok' => false, 'message' => __( 'Bestellung nicht gefunden.', 'lindenweg16' ) );
		}

		$contact = null;

		if ( (int) $contact_id > 0 ) {
			$contact = ContactRepository::find( (int) $contact_id );

			if ( ! $contact ) {
				return array( 'ok' => false, 'message' => __( 'Diesen Kontakt gibt es nicht (mehr).', 'lindenweg16' ) );
			}
		}

		$id = OrderOpsRepository::ensure_for_order( (int) $wc_order_id );
		$op = $id ? OrderOpsRepository::find( $id ) : null;

		if ( ! $op ) {
			return array( 'ok' => false, 'message' => __( 'Die Betriebszeile zur Bestellung ließ sich nicht anlegen.', 'lindenweg16' ) );
		}

		$input                  = $op;
		$input['contact_id']    = $contact ? (int) $contact['id'] : 0;
		$input['customer_type'] = $contact ? OrderContact::customer_type( (string) $contact['type'] ) : 'B2C';

		if ( ! OrderOpsRepository::update_fields( $id, $input, $contact ? __( 'Kontakt aus dem ERP zugeordnet', 'lindenweg16' ) : __( 'Kontakt-Zuordnung aus dem ERP gelöst', 'lindenweg16' ) ) ) {
			return array( 'ok' => false, 'message' => __( 'Die Zuordnung ließ sich nicht speichern.', 'lindenweg16' ) );
		}

		return array(
			'ok'      => true,
			'message' => $contact
				? sprintf( /* translators: %s: Firma. */ __( 'Der Bestellung ist %s zugeordnet. Sie zählt jetzt in der Akte mit.', 'lindenweg16' ), $contact['company'] )
				: __( 'Die Zuordnung ist gelöst.', 'lindenweg16' ),
		);
	}
}
