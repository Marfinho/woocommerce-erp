<?php
/**
 * Tatsachen sammeln und die Zustandsregel anwenden.
 *
 * Lädt für viele Aufträge auf einmal (je Tatsache eine Abfrage, nicht je
 * Auftrag), ruft `OrderFlow::state()` und liefert die Arbeitslisten für das
 * Cockpit: alle offenen Aufträge, keine Stichprobe.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

use Lindenweg16\Modules\Betrieb\ArticleRepository;
use Lindenweg16\Modules\Betrieb\Dhl\DhlLabelRepository;
use Lindenweg16\Modules\Betrieb\OrderAllocation;
use Lindenweg16\Modules\Betrieb\OrderFlowRepository;
use Lindenweg16\Modules\Betrieb\OrderLineRepository;
use Lindenweg16\Modules\Betrieb\OrderPicking;
use Lindenweg16\Modules\Betrieb\OrderReservationRepository;
use Lindenweg16\Modules\Betrieb\PurchaseRepository;
use Lindenweg16\Modules\Betrieb\StockOwnership;

defined( 'ABSPATH' ) || exit;

/**
 * Zustände und Arbeitslisten aus WooCommerce und den Betriebstabellen.
 */
class OrderFlowService {

	/**
	 * Frist, nach der ein Auftrag als überfällig gilt (Tage).
	 *
	 * @return int
	 */
	public static function overdue_days() {
		return (int) apply_filters( 'lw16_erp_versand_frist_tage', 3 );
	}

	/**
	 * Zustände und Angaben für mehrere Aufträge.
	 *
	 * @param \WC_Order[] $orders Aufträge.
	 * @return array Auftrag => {state, facts, flow, missing}.
	 */
	public static function load( array $orders ) {
		$ids = array();

		foreach ( $orders as $order ) {
			$ids[] = (int) $order->get_id();
		}

		$flows      = OrderFlowRepository::many( $ids );
		$incomplete = StockOwnership::is_active() ? OrderReservationRepository::incomplete( $ids ) : array();
		$known      = StockOwnership::is_active() ? array_flip( OrderReservationRepository::known( $ids ) ) : array();
		$labels     = DhlLabelRepository::states_for( $ids );
		$label_n    = DhlLabelRepository::count_valid( $ids );
		$articles   = ArticleRepository::all_by_id();
		$flags      = array();

		foreach ( $articles as $id => $article ) {
			$flags[ (int) $id ] = array(
				'assembly' => isset( $article['assembly_before_ship'] ) && null !== $article['assembly_before_ship'] ? (int) $article['assembly_before_ship'] : null,
				'check'    => isset( $article['check_before_ship'] ) && null !== $article['check_before_ship'] ? (int) $article['check_before_ship'] : null,
			);
		}

		$now = time();
		$out = array();

		foreach ( $orders as $order ) {
			$id      = (int) $order->get_id();
			$flow    = $flows[ $id ] ?? OrderFlowRepository::defaults( $id );
			$status  = (string) $order->get_status();
			$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
			$picked  = OrderPicking::STATUS === $status;
			$montage = false;

			if ( $picked ) {
				$montage = OrderFlow::braucht_montage( OrderLineRepository::lines_for_order( $order ), $flags, ! empty( $flow['montage_aus'] ) );
			}

			$label = $labels[ $id ] ?? '';

			// Das Label einer Teilsendung ist kein Label für den Rest.
			$teil = OrderPartialService::records( $order );

			if ( 'erzeugt' === $label && $teil && ! OrderPartial::has_final_label( $label_n[ $id ] ?? 0, count( $teil ) ) ) {
				$label = '';
			}

			if ( '' === $label && '' !== (string) $flow['label_fehler'] ) {
				$label = 'fehler';
			}

			$facts = array(
				'status'          => $status,
				'picked'          => $picked,
				'expired'         => OrderAllocation::vorkasse_abgelaufen( $status, $created, $now, OrderAllocation::vorkasse_tage() ),
				'reserved'        => self::reserved( $id, $known, $incomplete, $created, $now ),
				'assigned_to'     => (int) $flow['assigned_to'],
				'klaeren'         => (string) $flow['klaeren'],
				'braucht_montage' => $montage,
				'montage_done'    => ! empty( $flow['montage_am'] ),
				'label'           => $label,
				'packed'          => (bool) $order->get_meta( OrderProcess::PACKED ),
			);

			$out[ $id ] = array(
				'state' => OrderFlow::state( $facts ),
				'facts' => $facts,
				'flow'  => $flow,
			);
		}

		return $out;
	}

	/**
	 * Ist alles reserviert? null = noch nicht gerechnet (frisch eingegangen).
	 *
	 * @param int   $id         Auftrag.
	 * @param array $known      Aufträge mit Reservierungszeilen (als Schlüssel).
	 * @param array $incomplete Aufträge mit Fehlmenge.
	 * @param int   $created    Eingang (Unix-Zeit).
	 * @param int   $now        Jetzt.
	 * @return bool|null
	 */
	protected static function reserved( $id, array $known, array $incomplete, $created, $now ) {
		if ( ! StockOwnership::is_active() ) {
			return true;
		}

		if ( isset( $known[ $id ] ) ) {
			return empty( $incomplete[ $id ] );
		}

		// Keine Zeile heißt: nichts zu reservieren (kein Betrieb-Artikel, nicht eindeutig) – außer bei ganz frischen Aufträgen.
		return ( $created && ( $now - $created ) < 600 ) ? null : true;
	}

	/**
	 * Zustand eines einzelnen Auftrags.
	 *
	 * @param \WC_Order $order Auftrag.
	 * @return array {state, facts, flow}
	 */
	public static function one( $order ) {
		$all = self::load( array( $order ) );

		return $all[ (int) $order->get_id() ];
	}

	/**
	 * Alle offenen Aufträge, älteste zuerst, seitenweise gelesen.
	 *
	 * @return \WC_Order[]
	 */
	public static function open_orders() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$orders = array();
		$page   = 1;

		do {
			$batch = (array) wc_get_orders(
				array(
					'status'  => array( OrderPicking::STATUS, 'processing', 'on-hold' ),
					'limit'   => 100,
					'paged'   => $page,
					'orderby' => 'date',
					'order'   => 'ASC',
				)
			);

			$orders = array_merge( $orders, $batch );
			++$page;
		} while ( count( $batch ) >= 100 && $page <= 100 );

		// Stornierte Aufträge mit Klärfall („Zurücklegen“) bleiben in der Liste, bis sie erledigt sind.
		$klaeren = OrderFlowRepository::klaeren_ids();

		if ( $klaeren ) {
			$orders = array_merge(
				$orders,
				(array) wc_get_orders(
					array(
						'include' => $klaeren,
						'status'  => array( 'cancelled', 'refunded' ),
						'limit'   => 100,
					)
				)
			);
		}

		return $orders;
	}

	/**
	 * Arbeitsliste „Aufträge“: eine Zeile je offenem Auftrag.
	 *
	 * @return array {rows, counts, total, overdue}
	 */
	public static function worklist_orders() {
		$orders  = self::open_orders();
		$loaded  = self::load( $orders );
		$meta    = OrderFlow::meta();
		$teile   = self::teilebedarf();
		$ctx     = \Lindenweg16\Modules\Betrieb\OrderLines::cached_context();
		$now     = time();
		$limit   = self::overdue_days() * 86400;
		$rows    = array();
		$counts  = array();
		$overdue = 0;
		$zukauf  = self::zukauf_verspaetet();

		foreach ( $orders as $order ) {
			$id    = (int) $order->get_id();
			$state = $loaded[ $id ]['state'];

			if ( ! OrderFlow::is_open( $state ) ) {
				continue;
			}

			$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
			$late    = $created && ( $now - $created ) > $limit;
			$user    = (int) $loaded[ $id ]['facts']['assigned_to'] ? get_userdata( (int) $loaded[ $id ]['facts']['assigned_to'] ) : null;
			$block   = array();

			foreach ( array_slice( $teile[ $id ] ?? array(), 0, 3 ) as $m ) {
				$name    = $ctx['articles'][ $m['article_id'] ]['name'] ?? ( '#' . $m['article_id'] );
				$block[] = rtrim( self::qty( $m['missing'] ) . ' × ' . $name . ( '' !== $m['color'] ? ' ' . $m['color'] : '' ) ) . ': ' . $m['text'];
			}

			$blockade = self::blockade( $state, $block, $loaded[ $id ]['flow'] );

			// Verspätete Lieferantenbestellung für diesen Auftrag: Termin überschritten, Ware nicht da.
			if ( OrderFlow::WARTET_TEILE === $state && ! empty( $zukauf[ $id ] ) ) {
				$blockade = $zukauf[ $id ] . ( '' !== $blockade ? '; ' . $blockade : '' );
			}

			$counts[ $state ] = ( $counts[ $state ] ?? 0 ) + 1;
			$overdue         += $late ? 1 : 0;

			$rows[] = array(
				'id'       => $id,
				'number'   => $order->get_order_number(),
				'state'    => $state,
				'label'    => $meta[ $state ]['label'],
				'schritt'  => $meta[ $state ]['schritt'],
				'wer'      => self::wer( $meta[ $state ]['wer'], $user ),
				'blockade' => $blockade,
				'termin'   => $created ? wp_date( 'd.m.', $created ) : '',
				'ts'       => $created,
				'ueberfaellig' => $late,
				'vorgezogen'   => ! empty( $loaded[ $id ]['flow']['vorziehen'] ),
				'href'     => '#/prozess/order/' . $id,
			);
		}

		// Vorgezogene zuerst, dann nach Eingang; innerhalb der Arbeitsliste bleibt die Reihenfolge stabil.
		usort(
			$rows,
			static function ( $a, $b ) {
				return array( $a['vorgezogen'] ? 0 : 1, $a['ts'], $a['id'] ) <=> array( $b['vorgezogen'] ? 0 : 1, $b['ts'], $b['id'] );
			}
		);

		return array(
			'rows'    => $rows,
			'counts'  => $counts,
			'total'   => count( $rows ),
			'overdue' => $overdue,
		);
	}

	/**
	 * Aufträge mit überfälliger Lieferantenbestellung (Etappe 5).
	 *
	 * @return array Auftrag => Text für die Blockade der Arbeitsliste.
	 */
	public static function zukauf_verspaetet() {
		$today  = gmdate( 'Y-m-d' );
		$by     = array();
		$out    = array();

		foreach ( (array) PurchaseRepository::open() as $p ) {
			if ( PurchaseTrail::late_days( $p, $today ) <= 0 ) {
				continue;
			}

			foreach ( PurchaseTrail::parse( isset( $p['order_ids'] ) ? (string) $p['order_ids'] : '' ) as $order_id ) {
				$by[ $order_id ][] = $p;
			}
		}

		foreach ( $by as $order_id => $purchases ) {
			$out[ $order_id ] = PurchaseTrail::late_text( PurchaseTrail::entries( $purchases, array(), $today ) );
		}

		return $out;
	}

	/**
	 * Teilebedarf aller wartenden Aufträge mit erwarteter Verfügbarkeit.
	 *
	 * Alle Wartenden zusammen, weil sie sich die Zugänge nach Vorrang teilen.
	 *
	 * @return array Auftrag => Liste {article_id, color, missing, quelle, ts, label, text}.
	 */
	public static function teilebedarf() {
		$missing = OrderReservationRepository::missing_all();

		if ( ! $missing ) {
			return array();
		}

		$ids    = array_keys( $missing );
		$unpaid = function_exists( 'wc_get_orders' )
			? array_map( 'intval', (array) wc_get_orders( array( 'include' => $ids, 'status' => array( 'on-hold' ), 'return' => 'ids', 'limit' => -1 ) ) )
			: array();

		return OrderSupply::for_orders( $missing, OrderSupply::rank( $ids, OrderFlowRepository::pulled_ids(), $unpaid ) );
	}

	/**
	 * Klärfall abschließen („Geklärt“, bei Storno „Zurückgelegt“).
	 *
	 * Ein Storno ist damit erledigt. Eine Änderung nach Pickbeginn baut die
	 * Pickliste aus den neuen Positionen neu, solange noch nichts gebucht ist.
	 *
	 * @param \WC_Order $order   Auftrag.
	 * @param int       $user_id Person.
	 * @return array {ok, message}
	 */
	public static function klaeren_loesen( $order, $user_id ) {
		$id   = (int) $order->get_id();
		$flow = OrderFlowRepository::get( $id );

		if ( '' === (string) $flow['klaeren'] ) {
			return array( 'ok' => false, 'message' => __( 'Hier gibt es nichts zu klären.', 'lindenweg16' ) );
		}

		$open = in_array( $order->get_status(), array( 'processing', 'on-hold' ), true );

		if ( $open && ! $order->get_meta( \Lindenweg16\Modules\Betrieb\WooIntegration::META_BOOKED ) ) {
			\Lindenweg16\Modules\Betrieb\OrderLineRepository::capture( $order );
			OrderPicking::save_scans( $order, array() );
		}

		OrderFlowRepository::update( $id, array( 'klaeren' => '', 'assigned_to' => null, 'assigned_at' => null ) );

		if ( $open ) {
			try {
				OrderAllocation::refresh();
			} catch ( \Throwable $e ) {
				\Lindenweg16\Core\Log::error( 'lager', 'Reservierung nach Klärung fehlgeschlagen: ' . $e->getMessage() );
			}
		}

		\Lindenweg16\Core\AuditLog::record( 'erp_klaerfall_erledigt', 'order', $id, array( 'grund' => (string) $flow['klaeren'], 'user' => (int) $user_id ) );

		return array( 'ok' => true, 'message' => $open ? __( 'Geklärt. Die Pickliste ist neu aus den aktuellen Positionen.', 'lindenweg16' ) : __( 'Erledigt: Ware zurückgelegt.', 'lindenweg16' ) );
	}

	/**
	 * Arbeitsliste „Produktion“: offene Platten mit Inhalt, Priorität, Zustand,
	 * nächstem Schritt und Blockade; dazu Artikel, die nicht geplant werden
	 * können, weil Druckstammdaten fehlen.
	 *
	 * @return array {rows, total}
	 */
	public static function worklist_production() {
		$rows   = array();
		$runs   = RunRepository::active();
		$labels = array(
			'geplant'        => __( 'geplant', 'lindenweg16' ),
			'slicing'        => __( 'slicing', 'lindenweg16' ),
			'slice_fehler'   => __( 'Slice-Fehler', 'lindenweg16' ),
			'bereit'         => __( 'bereit', 'lindenweg16' ),
			'druckt'         => __( 'druckt', 'lindenweg16' ),
			'unklar'         => __( 'unklar', 'lindenweg16' ),
			'fehlgeschlagen' => __( 'fehlgeschlagen', 'lindenweg16' ),
			'abraeumen'      => __( 'abräumen', 'lindenweg16' ),
			'fertig'         => __( 'fertig', 'lindenweg16' ),
		);

		$plate_ids = array_values( array_filter( array_map( static function ( $run ) {
			return (int) $run['plate_job_id'];
		}, $runs ) ) );
		$slicing   = \Lindenweg16\Modules\Betrieb\Nesting\SlicingJobRepository::latest_for_plates( $plate_ids );
		$jobs      = self::bambu_status_by_plate( $plate_ids );
		$waiting   = \Lindenweg16\Modules\Betrieb\OrderReservationRepository::missing_all();
		$articles  = array();

		foreach ( $runs as $run ) {
			$printer = ! empty( $run['bambu_printer'] ) ? (string) $run['bambu_printer'] : '';
			$names   = array();
			$orders  = array();
			$for_cu  = 0.0;
			$for_st  = 0.0;
			$pid     = (int) $run['plate_job_id'];

			foreach ( (array) $run['items'] as $line ) {
				$names[] = trim( ( isset( $line['qty'] ) ? self::qty( $line['qty'] ) . ' × ' : '' ) . ( $line['name'] ?? ( '#' . ( $line['article_id'] ?? '' ) ) ) );
				$for_cu += isset( $line['auftrag'] ) ? (float) $line['auftrag'] : 0.0;
				$for_st += isset( $line['lager'] ) ? (float) $line['lager'] : 0.0;

				if ( ! empty( $line['auftrag'] ) ) {
					foreach ( $waiting as $order_id => $missing ) {
						foreach ( $missing as $m ) {
							if ( (int) $m['article_id'] === (int) $line['article_id'] ) {
								$orders[ (int) $order_id ] = true;
							}
						}
					}
				}
			}

			$plate   = $pid ? \Lindenweg16\Modules\Betrieb\Nesting\PlateJobRepository::find( $pid ) : null;
			$slice   = isset( $slicing[ $pid ] ) ? $slicing[ $pid ] : null;
			$error   = $slice && 'failed' === $slice->status && ! empty( $slice->error_message ) ? (string) $slice->error_message : '';
			$stage   = \Lindenweg16\Modules\Betrieb\ProductionAllocation::stage(
				(string) $run['status'],
				$plate ? (string) $plate->status : '',
				isset( $jobs[ $pid ] ) ? $jobs[ $pid ] : null,
				$error
			);
			$created = ! empty( $run['created_at'] ) ? strtotime( (string) $run['created_at'] . ' UTC' ) : 0;

			if ( $for_cu > 0 ) {
				$ids  = array_slice( array_keys( $orders ), 0, 3 );
				$prio = $ids
					? sprintf( /* translators: %s: Bestellnummern. */ __( 'gibt %s frei', 'lindenweg16' ), '#' . implode( ', #', $ids ) )
					: __( 'gibt Kunden frei', 'lindenweg16' );
			} elseif ( $for_st > 0 ) {
				$prio = __( 'füllt auf', 'lindenweg16' );
			} else {
				$prio = '';
			}

			$schritt = (string) $stage['next'];
			$klaeren = '';
			$prozent = null;
			$rest    = '';
			$fertig  = '';

			// Druckstatus sichtbar: Restzeit beim Druck, „klären“ bei unklarem Ausgang.
			if ( 'druckt' === $stage['state'] && $printer ) {
				$live = \Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository::find_by_printer_id( $printer );

				if ( $live && \Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository::is_online( $live ) && null !== $live->remaining_minutes ) {
					$prozent = max( 0, min( 100, (int) $live->progress_percent ) );
					$rest    = RunFlow::duration( (int) $live->remaining_minutes );
					$fertig  = wp_date( 'H:i', time() + 60 * (int) $live->remaining_minutes );
					$schritt .= ' · ' . sprintf(
						/* translators: 1: Restzeit, 2: Fortschritt in Prozent. */
						__( 'noch %1$s (%2$d %%)', 'lindenweg16' ),
						RunFlow::duration( (int) $live->remaining_minutes ),
						(int) $live->progress_percent
					);
				}
			} elseif ( 'unklar' === $stage['state'] ) {
				$klaeren = '#/produktion';
			}

			$rows[] = array(
				'id'        => (int) $run['id'],
				'klaeren'   => $klaeren,
				'job'       => 'Platte ' . (int) $run['id'] . ( $names ? ' · ' . implode( ', ', array_slice( $names, 0, 2 ) ) : '' ),
				'inhalt'    => implode( ', ', $names ),
				'prioritaet' => $prio,
				'zustand'   => $labels[ $stage['state'] ] ?? (string) $stage['state'],
				'auto'      => isset( $run['origin'] ) && 'auto' === $run['origin'],
				'label'     => $labels[ $stage['state'] ] ?? (string) $run['status'],
				'schritt'   => $schritt,
				'state'     => (string) $stage['state'],
				'schritt_kurz' => (string) $stage['next'],
				'fortschritt' => $prozent,
				'rest'      => $rest,
				'fertig_um' => $fertig,
				'wer'       => $printer ? $printer : __( 'Werkstatt', 'lindenweg16' ),
				'blockade'  => $stage['blocked'] ? ( '' !== $error ? $error : $schritt ) : '',
				'termin'    => $created ? wp_date( 'd.m.', $created ) : '',
				'href'      => '#/platte/' . (int) $run['id'],
			);
		}

		foreach ( \Lindenweg16\Modules\Betrieb\AutoPlanner::blockers() as $article_id => $problems ) {
			$article = \Lindenweg16\Modules\Betrieb\ArticleRepository::find( (int) $article_id );

			if ( ! $article || ! $problems ) {
				continue;
			}

			$rows[] = array(
				'id'         => 0,
				'job'        => sprintf( /* translators: %s: Artikel. */ __( 'Nicht planbar: %s', 'lindenweg16' ), trim( $article['sku'] . ' ' . $article['name'] ) ),
				'inhalt'     => '',
				'prioritaet' => '',
				'zustand'    => __( 'blockiert', 'lindenweg16' ),
				'state'      => 'blockiert',
				'auto'       => true,
				'label'      => __( 'blockiert', 'lindenweg16' ),
				'schritt'    => __( 'Druckstammdaten in der Produktakte ergänzen', 'lindenweg16' ),
				'wer'        => __( 'Person', 'lindenweg16' ),
				'blockade'   => implode( ' · ', array_map( static function ( $p ) {
					return (string) $p['text'];
				}, $problems ) ),
				'termin'     => '',
				'href'       => '#/produkt/' . (int) $article_id,
			);
		}

		return array( 'rows' => $rows, 'total' => count( $rows ) );
	}

	/**
	 * Status des jüngsten Bambu-Auftrags je Platte.
	 *
	 * @param int[] $plate_ids Plattendateien.
	 * @return array Platte => Status.
	 */
	protected static function bambu_status_by_plate( array $plate_ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $plate_ids ) ) ) );

		if ( ! $ids ) {
			return array();
		}

		$table = \Lindenweg16\Modules\Betrieb\Bambu\BambuJobRepository::table();
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT plate_job_id, status FROM {$table} WHERE plate_job_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id DESC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$ids
			),
			ARRAY_A
		);
		$out   = array();

		foreach ( $rows as $row ) {
			if ( ! isset( $out[ (int) $row['plate_job_id'] ] ) ) {
				$out[ (int) $row['plate_job_id'] ] = (string) $row['status'];
			}
		}

		return $out;
	}

	/**
	 * Wer ist zuständig?
	 *
	 * @param string        $wer  lager, person, erp oder inhaber.
	 * @param \WP_User|null $user Person, die den Auftrag übernommen hat.
	 * @return string
	 */
	public static function wer( $wer, $user ) {
		if ( $user ) {
			return (string) $user->display_name;
		}

		return array(
			'lager'   => __( 'Lager (frei)', 'lindenweg16' ),
			'person'  => __( 'Lager', 'lindenweg16' ),
			'erp'     => __( 'ERP', 'lindenweg16' ),
			'inhaber' => __( 'Inhaber', 'lindenweg16' ),
		)[ $wer ] ?? '';
	}

	/**
	 * Blockade als Text.
	 *
	 * @param string $state Zustand.
	 * @param array  $parts Fehlteile.
	 * @param array  $flow  Datensatz der Akte.
	 * @return string
	 */
	public static function blockade( $state, array $parts, array $flow ) {
		switch ( $state ) {
			case OrderFlow::WARTET_TEILE:
				return $parts ? implode( '; ', $parts ) : __( 'Teile fehlen', 'lindenweg16' );
			case OrderFlow::WARTET_ZAHLUNG:
				return __( 'Zahlung', 'lindenweg16' );
			case OrderFlow::LABEL_FEHLER:
				return (string) $flow['label_fehler'];
			case OrderFlow::KLAEREN:
				return '' !== (string) $flow['klaeren'] ? (string) $flow['klaeren'] : __( 'Unbezahlte Vorkasse abgelaufen', 'lindenweg16' );
		}

		return '';
	}

	/**
	 * Menge ohne überflüssige Nachkommastellen.
	 *
	 * @param float $qty Menge.
	 * @return string
	 */
	public static function qty( $qty ) {
		return rtrim( rtrim( number_format( (float) $qty, 3, ',', '' ), '0' ), ',' );
	}

	/**
	 * Pickliste eines Auftrags: Soll, gepickt, Rest je Position.
	 *
	 * @param \WC_Order $order Auftrag.
	 * @return array Zeilen {id, name, sku, soll, gepickt, rest, fertig}.
	 */
	public static function pickliste( $order ) {
		$rows = array();

		foreach ( OrderPicking::lines( $order ) as $line ) {
			$rows[] = array(
				'id'      => (int) $line['id'],
				'name'    => (string) $line['name'],
				'sku'     => (string) $line['sku'],
				'soll'    => (int) $line['qty'],
				'gepickt' => (int) $line['scanned'],
				'rest'    => max( 0, (int) $line['qty'] - (int) $line['scanned'] ),
				'fertig'  => (int) $line['scanned'] >= (int) $line['qty'],
			);
		}

		return $rows;
	}

	/**
	 * Auftrag übernehmen („Übernehmen“): Person und Zeitpunkt festhalten.
	 *
	 * @param \WC_Order $order   Auftrag.
	 * @param int       $user_id Person.
	 * @return array {ok, message}
	 */
	public static function claim( $order, $user_id ) {
		$info = self::one( $order );

		if ( ! in_array( $info['state'], array( OrderFlow::PICKBEREIT, OrderFlow::IN_KOMMISSIONIERUNG ), true ) ) {
			return array( 'ok' => false, 'message' => __( 'Dieser Auftrag ist nicht pickbereit.', 'lindenweg16' ) );
		}

		if ( ! OrderFlowRepository::claim( (int) $order->get_id(), (int) $user_id ) ) {
			$owner = get_userdata( (int) OrderFlowRepository::get( (int) $order->get_id() )['assigned_to'] );
			/* translators: %s: Name. */
			return array( 'ok' => false, 'message' => sprintf( __( 'Diesen Auftrag hat schon %s übernommen.', 'lindenweg16' ), $owner ? $owner->display_name : '?' ) );
		}

		\Lindenweg16\Core\AuditLog::record( 'erp_auftrag_uebernommen', 'order', (int) $order->get_id(), array() );

		return array( 'ok' => true, 'message' => __( 'Übernommen. Die Pickliste ist offen.', 'lindenweg16' ) );
	}

	/**
	 * Übernahme zurückgeben (nur die Person selbst oder mit Vollzugriff).
	 *
	 * @param \WC_Order $order   Auftrag.
	 * @param int       $user_id Person, die die Rückgabe auslöst.
	 * @return array {ok, message}
	 */
	public static function release( $order, $user_id ) {
		$flow = OrderFlowRepository::get( (int) $order->get_id() );

		if ( (int) $flow['assigned_to'] && (int) $flow['assigned_to'] !== (int) $user_id && ! Access::is_full() ) {
			return array( 'ok' => false, 'message' => __( 'Nur die Person, die den Auftrag übernommen hat, kann ihn zurückgeben.', 'lindenweg16' ) );
		}

		OrderFlowRepository::update( (int) $order->get_id(), array( 'assigned_to' => null, 'assigned_at' => null ) );

		return array( 'ok' => true, 'message' => __( 'Zurückgegeben.', 'lindenweg16' ) );
	}

	/**
	 * Auftrag vorziehen oder wieder einreihen (E6).
	 *
	 * Wirkt auf die Verteilung neu verfügbarer Ware; bereits Zugesagtes
	 * bleibt, wo es ist.
	 *
	 * @param \WC_Order $order Auftrag.
	 * @param bool      $on    Vorziehen.
	 * @return array {ok, message}
	 */
	public static function pull( $order, $on ) {
		OrderFlowRepository::update( (int) $order->get_id(), array( 'vorziehen' => $on ? 1 : 0 ) );

		try {
			OrderAllocation::refresh();
		} catch ( \Throwable $e ) {
			\Lindenweg16\Core\Log::error( 'lager', 'Reservierung nach Vorziehen fehlgeschlagen: ' . $e->getMessage() );
		}

		return array( 'ok' => true, 'message' => $on ? __( 'Vorgezogen.', 'lindenweg16' ) : __( 'Wieder nach Eingang eingereiht.', 'lindenweg16' ) );
	}

	/**
	 * Montage/Prüfung bestätigen oder für diesen Auftrag ab-/anschalten.
	 *
	 * @param \WC_Order $order   Auftrag.
	 * @param string    $action  erledigt, abschalten oder einschalten.
	 * @param int       $user_id Person.
	 * @return array {ok, message}
	 */
	public static function montage( $order, $action, $user_id ) {
		$id = (int) $order->get_id();

		if ( 'abschalten' === $action ) {
			OrderFlowRepository::update( $id, array( 'montage_aus' => 1 ) );
			return array( 'ok' => true, 'message' => __( 'Montage und Prüfung für diesen Auftrag abgeschaltet.', 'lindenweg16' ) );
		}

		if ( 'einschalten' === $action ) {
			OrderFlowRepository::update( $id, array( 'montage_aus' => 0, 'montage_am' => null, 'montage_von' => null ) );
			return array( 'ok' => true, 'message' => __( 'Montage und Prüfung wieder verlangt.', 'lindenweg16' ) );
		}

		if ( OrderFlow::MONTAGE !== self::one( $order )['state'] ) {
			return array( 'ok' => false, 'message' => __( 'Für diesen Auftrag steht keine Montage an.', 'lindenweg16' ) );
		}

		OrderFlowRepository::update( $id, array( 'montage_am' => gmdate( 'Y-m-d H:i:s' ), 'montage_von' => (int) $user_id ) );
		\Lindenweg16\Core\AuditLog::record( 'erp_montage_erledigt', 'order', $id, array() );

		return array( 'ok' => true, 'message' => __( 'Montage und Prüfung bestätigt.', 'lindenweg16' ) );
	}
}
