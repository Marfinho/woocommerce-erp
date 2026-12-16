<?php
/**
 * Auftragsakte und Aufgaben für den Packtisch.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

use Lindenweg16\Modules\Betrieb\ColorRegistry;
use Lindenweg16\Modules\Betrieb\OrderLines;
use Lindenweg16\Modules\Betrieb\OrderAllocation;
use Lindenweg16\Modules\Betrieb\WooIntegration;
use Lindenweg16\Modules\Betrieb\OrderPicking;
use Lindenweg16\Modules\Betrieb\Purchase;
use Lindenweg16\Modules\Betrieb\PurchaseRepository;
use Lindenweg16\Modules\Betrieb\StockOwnership;
use Lindenweg16\Modules\Betrieb\StockRepository;

defined( 'ABSPATH' ) || exit;

class OrderProcess {

	const PACKED = '_lw16_erp_packed_at';

	public static function stage( $order ) {
		return ProcessState::shipping( $order->get_status(), OrderPicking::STATUS, (bool) $order->get_meta( self::PACKED ) );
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
	public static function tasks() {
		if ( ! Access::can( 'verkauf.versand' ) || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders( array(
			'status' => array( OrderPicking::STATUS, 'processing', 'on-hold' ),
			'limit' => 8, 'orderby' => 'date', 'order' => 'ASC',
		) );
		$tasks = array();
		foreach ( $orders as $order ) {
			$stage = self::stage( $order );
			$action = self::action( $stage );
			if ( ! $action ) {
				continue;
			}
			$date = $order->get_date_created();
			$tasks[] = array(
				'kind' => 'auftrag', 'title' => 'Bestellung #' . $order->get_order_number(),
				'sub' => $action . ( $date ? ' · Eingang ' . wp_date( 'd.m.', $date->getTimestamp() ) : '' ),
				'cta' => 'Auftragsakte öffnen', 'href' => '#/prozess/order/' . $order->get_id(),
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
			$ctx = OrderLines::context();
			$needed = array();
			$unmapped = array();
			foreach ( $order->get_items() as $item ) {
				$lines = OrderLines::for_item( $item, $ctx );
				if ( ! $lines ) {
					$unmapped[] = $item->get_name();
				}
				foreach ( $lines as $line ) {
					if ( empty( $line['exact'] ) || ColorRegistry::UNRESOLVED === $line['color'] ) {
						$unmapped[] = $item->get_name();
						continue;
					}
					$id = (int) $line['article_id'];
					$color = (string) $line['color'];
					$needed[ $id ][ $color ] = ( $needed[ $id ][ $color ] ?? 0 ) + (float) $line['qty'];
				}
			}
			$allocations = OrderAllocation::calculate( WooIntegration::open_order_lines(), StockRepository::balances() );
			$mine = $allocations[ (int) $order->get_id() ] ?? array();
			$runs = Access::can( 'fertigung.workflow' ) ? RunRepository::active() : array();
			foreach ( $needed as $id => $colors ) {
				foreach ( $colors as $color => $qty ) {
					$stock = (float) ( $mine[ $id ][ $color ]['assigned'] ?? 0 );
					if ( $stock >= $qty ) {
						$available[] = array( 'name' => $ctx['articles'][ $id ]['name'] ?? ( '#' . $id ), 'color' => $color, 'qty' => $qty );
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
					);
				}
			}
		}
		return array(
			'stage' => $stage, 'action' => $shortages ? 'Fehlbestand klären' : self::action( $stage ),
			'items' => $items, 'available' => $available, 'shortages' => $shortages, 'unmapped' => array_values( array_unique( $unmapped ?? array() ) ),
			'assessed' => self::can_assess( $stage ),
		);
	}

	private static function can_assess( $stage ) {
		return ProcessState::CAN_PICK === $stage && StockOwnership::is_active();
	}
}
