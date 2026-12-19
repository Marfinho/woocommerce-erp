<?php
/**
 * Auftragsakte und Aufgaben für den Packtisch.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

use Lindenweg16\Modules\Betrieb\ColorRegistry;
use Lindenweg16\Modules\Betrieb\OrderLines;
use Lindenweg16\Modules\Betrieb\OrderLineRepository;
use Lindenweg16\Modules\Betrieb\OrderAllocation;
use Lindenweg16\Modules\Betrieb\OrderPicking;
use Lindenweg16\Modules\Betrieb\Purchase;
use Lindenweg16\Modules\Betrieb\PurchaseRepository;
use Lindenweg16\Modules\Betrieb\StockOwnership;

defined( 'ABSPATH' ) || exit;

class OrderProcess {

	const PACKED = '_lw16_erp_packed_at';

	/**
	 * Vorab geladene Zustände (Liste mit vielen Aufträgen), Auftrag => Zustand.
	 *
	 * @var array
	 */
	protected static $primed = array();

	/**
	 * Zustände vieler Aufträge in einem Rutsch laden, damit stage() je Auftrag keine Abfragen macht.
	 *
	 * @param \WC_Order[] $orders Aufträge.
	 */
	public static function prime( array $orders ) {
		foreach ( OrderFlowService::load( $orders ) as $id => $row ) {
			self::$primed[ (int) $id ] = $row['state'];
		}
	}

	/**
	 * Geladene Zustände verwerfen.
	 */
	public static function unprime() {
		self::$primed = array();
	}

	/**
	 * Zustand nach der einen Regel (OrderFlow::state()).
	 *
	 * @param \WC_Order $order Auftrag.
	 * @return string
	 */
	public static function state( $order ) {
		$id = (int) $order->get_id();

		return isset( self::$primed[ $id ] ) ? self::$primed[ $id ] : OrderFlowService::one( $order )['state'];
	}

	/**
	 * Grobe Stufe (pick/pack/send/done/blocked) für Ansichten, die sie noch brauchen.
	 *
	 * @param \WC_Order $order Auftrag.
	 * @return string
	 */
	public static function stage( $order ) {
		return OrderFlow::legacy_stage( self::state( $order ) );
	}

	public static function action( $stage ) {
		return array(
			'pick' => 'Kommissionieren',
			'pack' => 'Packliste prüfen',
			'send' => 'Versand melden',
		)[ $stage ] ?? '';
	}

	/**
	 * Konkrete Bestellungen statt einer zweiten Summenliste.
	 */
	const ANZEIGE = 8;

	public static function tasks() {
		if ( ! Access::can( 'verkauf.versand' ) || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		// Alle offenen Aufträge über die eine Zustandsregel; die Zahl hängt
		// nicht an einer Stichprobe. Nur die Anzeige ist auf ANZEIGE Karten begrenzt.
		$tasks = array();
		$total = 0;
		$human = array(
			OrderFlow::PICKBEREIT, OrderFlow::IN_KOMMISSIONIERUNG, OrderFlow::MONTAGE, OrderFlow::VERSANDBEREIT,
			OrderFlow::LABEL_FEHLER, OrderFlow::LABEL_UNKLAR, OrderFlow::WARTET_UEBERGABE,
		);
		foreach ( OrderFlowService::worklist_orders()['rows'] as $row ) {
			if ( ! in_array( $row['state'], $human, true ) ) {
				continue;
			}
			++$total;
			if ( count( $tasks ) >= self::ANZEIGE ) {
				continue;
			}
			$tasks[] = array(
				'kind' => 'auftrag', 'title' => 'Bestellung #' . $row['number'],
				'sub' => $row['schritt'] . ( $row['termin'] ? ' · Eingang ' . $row['termin'] : '' ),
				'cta' => 'Auftragsakte öffnen', 'href' => $row['href'],
			);
		}

		if ( $total > count( $tasks ) ) {
			$tasks[] = array(
				'kind' => 'auftrag', 'title' => ( $total - count( $tasks ) ) . ' weitere offene Bestellungen',
				'sub' => 'Insgesamt ' . $total . ' offen, älteste zuerst oben',
				'cta' => 'Zum Versand', 'href' => '#/seite/versand',
			);
		}
		return $tasks;
	}

	public static function summary( $order ) {
		$stage = self::stage( $order );
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array( 'name' => $item->get_name(), 'qty' => (float) $item->get_quantity() );
		}

		$shortages = array();
		$available = array();
		if ( self::can_assess( $stage ) ) {
			$ctx = OrderLines::cached_context();
			$needed = array();
			$unmapped = array();
			// Aus dem Snapshot beim Eingang, nicht aus dem heutigen Katalog.
			$seen = array();
			foreach ( OrderLineRepository::lines_for_order( $order, $ctx ) as $line ) {
				$seen[ (int) $line['item_id'] ] = true;
				if ( empty( $line['exact'] ) || ColorRegistry::UNRESOLVED === $line['color'] ) {
					$unmapped[] = (string) ( $order->get_item( (int) $line['item_id'] ) ? $order->get_item( (int) $line['item_id'] )->get_name() : '#' . $line['item_id'] );
					continue;
				}
				$id = (int) $line['article_id'];
				$color = (string) $line['color'];
				$needed[ $id ][ $color ] = ( $needed[ $id ][ $color ] ?? 0 ) + (float) $line['qty'];
			}
			foreach ( $order->get_items() as $item_id => $item ) {
				if ( empty( $seen[ (int) $item_id ] ) ) {
					$unmapped[] = $item->get_name();
				}
			}
			$allocations = OrderAllocation::refresh();
			$mine = $allocations[ (int) $order->get_id() ] ?? array();
			$balances = \Lindenweg16\Modules\Betrieb\StockRepository::balances( 0, true );
			$figures = static function ( $id, $color ) use ( $balances, $allocations ) {
				$physical = (float) ( $balances[ $id ][ $color ]['lager'] ?? 0 );
				$reserved = 0.0;
				foreach ( $allocations as $articles ) {
					$reserved += (float) ( $articles[ $id ][ $color ]['assigned'] ?? 0 );
				}
				return array( 'physical' => round( $physical, 3 ), 'reserved' => round( $reserved, 3 ), 'free' => round( $physical - $reserved, 3 ) );
			};
			$runs = Access::can( 'fertigung.workflow' ) ? RunRepository::active() : array();
			foreach ( $needed as $id => $colors ) {
				foreach ( $colors as $color => $qty ) {
					$stock = (float) ( $mine[ $id ][ $color ]['assigned'] ?? 0 );
					if ( $stock >= $qty ) {
						$available[] = array( 'name' => $ctx['articles'][ $id ]['name'] ?? ( '#' . $id ), 'color' => $color, 'qty' => $qty ) + $figures( $id, $color );
						continue;
					}
					$links = array();
					foreach ( $runs as $run ) {
						foreach ( $run['items'] as $line ) {
							if ( (int) $line['article_id'] === $id && (string) $line['color'] === $color ) {
								$links[] = array( 'title' => 'Platte ' . (int) $run['id'], 'href' => '#/platte/' . (int) $run['id'] );
								break;
							}
						}
					}
					if ( Access::can( 'lager.einkauf' ) ) {
						foreach ( PurchaseRepository::for_item( 'article', $id ) as $purchase ) {
							if ( Purchase::is_open( $purchase ) ) {
								$links[] = array( 'title' => 'Einkauf #' . (int) $purchase['id'], 'href' => '#/prozess/purchase/' . (int) $purchase['id'] );
							}
						}
					}
					$shortages[] = array(
						'name' => $ctx['articles'][ $id ]['name'] ?? ( '#' . $id ),
						'color' => $color, 'missing' => round( $qty - $stock, 3 ), 'links' => array_slice( $links, 0, 8 ),
					) + $figures( $id, $color );
				}
			}
		}
		$info = OrderFlowService::one( $order );
		$meta = OrderFlow::meta();
		$flow = $info['flow'];
		$user = (int) $flow['assigned_to'] ? get_userdata( (int) $flow['assigned_to'] ) : null;
		$state = $info['state'];
		$teile = array();
		if ( OrderFlow::WARTET_TEILE === $state ) {
			$names = OrderLines::cached_context();
			foreach ( OrderFlowService::teilebedarf()[ (int) $order->get_id() ] ?? array() as $m ) {
				$teile[] = array(
					'name'    => $names['articles'][ $m['article_id'] ]['name'] ?? ( '#' . $m['article_id'] ),
					'color'   => $m['color'],
					'missing' => $m['missing'],
					'quelle'  => $m['quelle'],
					'text'    => $m['text'],
					'label'   => $m['label'],
				);
			}
		}
		$bestellungen = array();
		$bestell_ids  = PurchaseRepository::for_order( (int) $order->get_id() );
		if ( $bestell_ids ) {
			foreach ( $bestell_ids as $i => $row ) {
				$bestell_ids[ $i ]['label'] = Procurement::label_of( $row );
			}
			$bestellungen = PurchaseTrail::entries( $bestell_ids, PurchaseRepository::receipts_for( array_column( $bestell_ids, 'id' ) ), gmdate( 'Y-m-d' ) );
		}
		return array(
			'bestellungen' => $bestellungen,
			'teilversand' => OrderPartialService::akte( $order, $state ),
			'retoure' => OrderReturnService::akte( $order, $state ),
			'teile' => $teile, 'klaeren' => OrderFlow::KLAEREN === $state ? (string) $flow['klaeren'] : '',
			'can_fehlmenge' => in_array( $state, array( OrderFlow::PICKBEREIT, OrderFlow::IN_KOMMISSIONIERUNG ), true ),
			'state' => $state, 'state_label' => $meta[ $state ]['label'] ?? '', 'next_step' => $meta[ $state ]['schritt'] ?? '',
			'assigned_to' => $user ? $user->display_name : '', 'assigned_me' => (int) $flow['assigned_to'] === get_current_user_id(),
			'assigned_at' => ! empty( $flow['assigned_at'] ) ? get_date_from_gmt( $flow['assigned_at'], 'd.m.Y H:i' ) : '',
			'can_claim' => OrderFlow::PICKBEREIT === $state, 'pull' => ! empty( $flow['vorziehen'] ), 'montage_off' => ! empty( $flow['montage_aus'] ),
			'pickliste' => in_array( $state, array( OrderFlow::PICKBEREIT, OrderFlow::IN_KOMMISSIONIERUNG ), true ) ? OrderFlowService::pickliste( $order ) : array(),
			'versand' => in_array( $state, array( OrderFlow::VERSANDBEREIT, OrderFlow::LABEL_FEHLER ), true ) ? OrderShipService::vorschlag( $order ) : null,
			'label_fehler' => (string) $flow['label_fehler'],
			'stage' => $stage, 'action' => $shortages ? 'Fehlbestand klären' : self::action( $stage ),
			'items' => $items, 'available' => $available, 'shortages' => $shortages, 'unmapped' => array_values( array_unique( $unmapped ?? array() ) ),
			'assessed' => self::can_assess( $stage ),
		);
	}

	private static function can_assess( $stage ) {
		return ProcessState::CAN_PICK === $stage && StockOwnership::is_active();
	}
}
