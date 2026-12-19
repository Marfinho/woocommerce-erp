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
use Lindenweg16\Modules\Betrieb\OrderPicking;
use Lindenweg16\Modules\Betrieb\Purchase;
use Lindenweg16\Modules\Betrieb\PurchaseRepository;
use Lindenweg16\Modules\Betrieb\StockOwnership;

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
	const ANZEIGE = 8;

	public static function tasks() {
		if ( ! Access::can( 'verkauf.versand' ) || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		// Alle offenen Aufträge, älteste zuerst, seitenweise gelesen: Die
		// Reihenfolge und die Gesamtzahl hängen nicht an einer Stichprobe.
		// Nur die Anzeige ist auf ANZEIGE Karten begrenzt.
		$tasks = array();
		$total = 0;
		$page  = 1;
		do {
			$batch = wc_get_orders( array(
				'status' => array( OrderPicking::STATUS, 'processing', 'on-hold' ),
				'limit' => 100, 'paged' => $page, 'orderby' => 'date', 'order' => 'ASC',
			) );
			foreach ( (array) $batch as $order ) {
				$stage = self::stage( $order );
				$action = self::action( $stage );
				if ( ! $action ) {
					continue;
				}
				++$total;
				if ( count( $tasks ) >= self::ANZEIGE ) {
					continue;
				}
				$date = $order->get_date_created();
				$tasks[] = array(
					'kind' => 'auftrag', 'title' => 'Bestellung #' . $order->get_order_number(),
					'sub' => $action . ( $date ? ' · Eingang ' . wp_date( 'd.m.', $date->getTimestamp() ) : '' ),
					'cta' => 'Auftragsakte öffnen', 'href' => '#/prozess/order/' . $order->get_id(),
				);
			}
			++$page;
		} while ( count( (array) $batch ) >= 100 && $page <= 100 );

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
			$allocations = OrderAllocation::refresh();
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
