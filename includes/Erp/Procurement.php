<?php
/**
 * Einkauf im Workflow: Bestellen – Unterwegs – Eingegangen.
 *
 * Die Karten „Bestellen“ kommen aus dem bestehenden Beschaffungsalarm
 * (Reichweite gegen Lieferzeit plus Puffer, auch für Filament). Eine Karte
 * verschwindet, sobald eine offene Bestellung zum selben Teil existiert.
 * „Bestellt“ legt die Bestellung an, „Eingegangen“ bucht den Bestand: bei
 * Artikeln als Bewegung im Lagerjournal, bei Kleinteilen und Verbrauchsmaterial
 * als Aufschlag, bei Filament als neue Charge (Rolle).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Betrieb\ArticleRepository;
use Lindenweg16\Modules\Betrieb\ColorRegistry;
use Lindenweg16\Modules\Betrieb\ComponentRepository;
use Lindenweg16\Modules\Betrieb\ProcurementAlert;
use Lindenweg16\Modules\Betrieb\Purchase;
use Lindenweg16\Modules\Betrieb\PurchaseRepository;
use Lindenweg16\Modules\Betrieb\SupplyRepository;

/**
 * Daten und Aktionen des Einkaufs-Workflows.
 */
class Procurement {

	/**
	 * Alarmart (ProcurementAlert) auf Bestellart (Purchase) abbilden – reine Regel.
	 *
	 * @param string $kind Alarmart.
	 * @return string Bestellart oder leer.
	 */
	public static function type_for_kind( $kind ) {
		$map = array(
			'artikel'            => 'article',
			'komponente'         => 'component',
			'verbrauchsmaterial' => 'supply',
			'filament'           => 'filament',
		);

		return isset( $map[ $kind ] ) ? $map[ $kind ] : '';
	}

	/**
	 * Einheit zur Bestellart – reine Regel.
	 *
	 * @param string $type Bestellart.
	 * @return string
	 */
	public static function unit( $type ) {
		return 'filament' === $type ? 'kg' : 'Stück';
	}

	/**
	 * Verspätung einer offenen Bestellung in Tagen – reine Regel.
	 *
	 * @param string $expected_on Erwartet am (Y-m-d) oder leer.
	 * @param string $today       Heute (Y-m-d).
	 * @return int 0, wenn nicht überfällig oder ohne Termin.
	 */
	public static function late_days( $expected_on, $today ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $expected_on ) || (string) $expected_on >= (string) $today ) {
			return 0;
		}

		return (int) floor( ( strtotime( $today . ' UTC' ) - strtotime( $expected_on . ' UTC' ) ) / 86400 );
	}

	/**
	 * Bezeichnung eines bestellten Teils.
	 *
	 * @param array $purchase Bestellung.
	 * @return string
	 */
	public static function label_of( array $purchase ) {
		$id = (int) $purchase['item_id'];

		switch ( $purchase['item_type'] ) {
			case 'filament':
				return sprintf( /* translators: %s: Farbe. */ __( 'Filament %s', 'lindenweg16' ), ColorRegistry::label( (string) $purchase['item_ref'] ) );
			case 'article':
				$a = ArticleRepository::find( $id );
				return $a ? $a['sku'] . ' – ' . $a['name'] : '#' . $id;
			case 'supply':
				$s = SupplyRepository::find( $id );
				return $s ? $s['name'] : '#' . $id;
			default:
				$c = ComponentRepository::find( $id );
				return $c ? $c['code'] . ' – ' . $c['name'] : '#' . $id;
		}
	}

	/**
	 * Eine Bestellung als Karte.
	 *
	 * @param array  $p     Bestellung.
	 * @param string $today Heute.
	 * @return array
	 */
	protected static function purchase_entry( array $p, $today ) {
		return array(
			'id'          => (int) $p['id'],
			'type'        => $p['item_type'],
			'item_ref'    => isset( $p['item_ref'] ) ? (string) $p['item_ref'] : '',
			'label'       => self::label_of( $p ),
			'qty'         => (float) $p['qty'],
			'unit'        => self::unit( $p['item_type'] ),
			'supplier'    => (string) $p['supplier'],
			'order_ref'   => (string) $p['order_ref'],
			'bezug'       => self::bezug( $p ),
			'ordered_on'  => $p['ordered_on'],
			'expected_on' => (string) $p['expected_on'],
			'late'        => 'bestellt' === $p['status'] ? self::late_days( (string) $p['expected_on'], $today ) : 0,
			'remaining'   => \Lindenweg16\Modules\Betrieb\Purchase::remaining( $p ),
			'received_on' => (string) $p['received_on'],
			'received'    => null === $p['received_qty'] ? null : (float) $p['received_qty'],
		);
	}

	/**
	 * „für Auftrag #12, #15“ zu einer Bestellung mit Auftragsbezug.
	 *
	 * @param array $p Bestellung.
	 * @return string
	 */
	protected static function bezug( array $p ) {
		$nums = array();

		foreach ( PurchaseTrail::parse( isset( $p['order_ids'] ) ? (string) $p['order_ids'] : '' ) as $order_id ) {
			$wc     = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
			$nums[] = '#' . ( $wc ? $wc->get_order_number() : $order_id );
		}

		/* translators: %s: Bestellnummern. */
		return $nums ? sprintf( __( 'für Auftrag %s', 'lindenweg16' ), implode( ', ', array_slice( $nums, 0, 5 ) ) ) : '';
	}

	/**
	 * Termin einer offenen Bestellung pflegen.
	 *
	 * @param int    $id   Bestellung.
	 * @param string $date Termin (Y-m-d) oder leer.
	 * @return array {ok, message}
	 */
	public static function set_expected( $id, $date ) {
		$r = PurchaseRepository::set_expected( (int) $id, $date );

		return array( 'ok' => (bool) $r['success'], 'message' => $r['message'] );
	}

	/**
	 * Offene Bestellungen zu einem Teil – für den Wareneingang am Scanner.
	 *
	 * @param string $type Art (article, component, supply).
	 * @param int    $id   Teil.
	 * @return array Bestellungen wie im Board (Karten „Unterwegs“), älteste zuerst.
	 */
	public static function open_for( $type, $id ) {
		if ( ! in_array( $type, array( 'article', 'component', 'supply' ), true ) || (int) $id <= 0 ) {
			return array();
		}

		$today = gmdate( 'Y-m-d' );
		$out   = array();

		foreach ( array_reverse( PurchaseRepository::for_item( $type, (int) $id ) ) as $p ) {
			if ( 'bestellt' === $p['status'] ) {
				$out[] = self::purchase_entry( $p, $today );
			}
		}

		return $out;
	}

	/**
	 * Bestell-Link des Artikels beim Lieferanten (leer, wenn keiner hinterlegt ist).
	 *
	 * @param string $type component oder supply.
	 * @param int    $id   Datensatz.
	 * @return string
	 */
	protected static function order_url( $type, $id ) {
		if ( 'component' === $type ) {
			$row = \Lindenweg16\Modules\Betrieb\ComponentRepository::find( $id );
		} elseif ( 'supply' === $type ) {
			$row = \Lindenweg16\Modules\Betrieb\SupplyRepository::find( $id );
		} else {
			return '';
		}

		return $row ? \Lindenweg16\Modules\Betrieb\Purchase::clean_url( isset( $row['order_url'] ) ? $row['order_url'] : '' ) : '';
	}

	/**
	 * Das Board.
	 *
	 * @return array {order, open, done}
	 */
	public static function board() {
		$today = gmdate( 'Y-m-d' );
		$open  = array();
		$done  = array();
		$known = array();
		$since = gmdate( 'Y-m-d', time() - 14 * DAY_IN_SECONDS );

		foreach ( PurchaseRepository::all() as $p ) {
			if ( 'bestellt' === $p['status'] ) {
				$open[]  = self::purchase_entry( $p, $today );
				$known[] = $p['item_type'] . ':' . (int) $p['item_id'] . ':' . (string) $p['item_ref'];
			} elseif ( 'geliefert' === $p['status'] && (string) $p['received_on'] >= $since ) {
				$done[] = self::purchase_entry( $p, $today );
			}
		}

		$order = array();

		foreach ( ProcurementAlert::all() as $alert ) {
			$type = self::type_for_kind( $alert['kind'] );

			if ( '' === $type ) {
				continue;
			}

			$ref = 'filament' === $type ? (string) $alert['color'] : '';
			$key = $type . ':' . (int) $alert['id'] . ':' . $ref;

			if ( in_array( $key, $known, true ) ) {
				continue;
			}

			$last = PurchaseRepository::last_for( $type, (int) $alert['id'], $ref );

			$order[] = array(
				'type'      => $type,
				'kind'      => $alert['kind_label'],
				'item_id'   => (int) $alert['id'],
				'item_ref'  => $ref,
				'label'     => $alert['label'],
				'unit'      => self::unit( $type ),
				'stock'     => (float) $alert['stock'],
				'coverage'  => null === $alert['coverage_days'] ? null : round( (float) $alert['coverage_days'], 1 ),
				'threshold' => (int) $alert['threshold_days'],
				'qty'       => (float) $alert['order_qty'],
				'supplier'  => $last ? (string) $last['supplier'] : '',
				'price'     => $last ? (float) $last['unit_price_net'] : 0.0,
				'order_url' => self::order_url( $type, (int) $alert['id'] ),
			);
		}

		// Kleinteile, die für den Bedarf (Aufträge, Sollbestand) fehlen – auch ohne
		// Verbrauchshistorie, die der Beschaffungsalarm braucht. Dieselbe Rechnung
		// wie auf der Bedarfsseite, damit „Zum Einkauf“ dort auch hier ankommt.
		$ordered = array();
		foreach ( $order as $o ) {
			$ordered[ $o['type'] . ':' . $o['item_id'] ] = true;
		}

		$planner = '\Lindenweg16\Modules\Betrieb\DemandPlanner';
		$plan    = $planner::plan( $planner::collect( true ), $planner::context() );

		foreach ( (array) $plan['components'] as $row ) {
			$cid = (int) $row['component_id'];

			if ( $row['net'] <= 0.0005 || isset( $ordered[ 'component:' . $cid ] ) || in_array( 'component:' . $cid . ':', $known, true ) ) {
				continue;
			}

			$last = PurchaseRepository::last_for( 'component', $cid, '' );

			$order[] = array(
				'type'      => 'component',
				'kind'      => __( 'Kleinteil – fehlt für den Bedarf', 'lindenweg16' ),
				'item_id'   => $cid,
				'item_ref'  => '',
				'label'     => $row['code'] . ' – ' . $row['name'],
				'unit'      => self::unit( 'component' ),
				'stock'     => (float) $row['stock'],
				'coverage'  => null,
				'threshold' => 0,
				'qty'       => (float) ceil( $row['net'] ),
				'supplier'  => $last ? (string) $last['supplier'] : '',
				'price'     => $last ? (float) $last['unit_price_net'] : 0.0,
				'order_url' => self::order_url( $type, $cid ),
			);
		}

		// Zukaufartikel, die für Kundenaufträge fehlen (E13): Karte „Bestellen“ mit Bezug zum Auftrag.
		// Der Liefertermin der Bestellung wird danach die erwartete Verfügbarkeit am Auftrag.
		$refs = array();

		foreach ( OrderFlowService::teilebedarf() as $order_id => $parts ) {
			foreach ( $parts as $part ) {
				$refs[ (int) $part['article_id'] ][ (int) $order_id ] = true;
			}
		}

		foreach ( (array) $plan['articles'] as $row ) {
			$aid = (int) $row['article_id'];

			if ( 'bestellen' !== $row['action'] || $row['net'] <= 0.0005 || in_array( 'article:' . $aid . ':', $known, true ) ) {
				continue;
			}

			$last  = PurchaseRepository::last_for( 'article', $aid, '' );
			$nums  = array();

			foreach ( array_keys( $refs[ $aid ] ?? array() ) as $order_id ) {
				$wc     = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
				$nums[] = '#' . ( $wc ? $wc->get_order_number() : (int) $order_id );
			}

			$order[] = array(
				'type'      => 'article',
				'kind'      => __( 'Zukauf – fehlt für Aufträge', 'lindenweg16' ),
				'item_id'   => $aid,
				'item_ref'  => '',
				'label'     => trim( $row['sku'] . ' – ' . $row['name'], ' –' ),
				'unit'      => self::unit( 'article' ),
				'stock'     => (float) $row['stock'],
				'coverage'  => null,
				'threshold' => 0,
				'qty'       => (float) ceil( $row['net'] ),
				'order_ids' => array_values( array_keys( $refs[ $aid ] ?? array() ) ),
				'bezug'     => $nums ? sprintf( /* translators: %s: Bestellnummern. */ __( 'für Auftrag %s', 'lindenweg16' ), implode( ', ', array_slice( $nums, 0, 5 ) ) ) : '',
				'supplier'  => $last ? (string) $last['supplier'] : '',
				'price'     => $last ? (float) $last['unit_price_net'] : 0.0,
				'order_url' => '',
			);
		}

		// Die dringendsten zuerst: kleinste Reichweite oben.
		usort(
			$order,
			function ( $a, $b ) {
				$ca = null === $a['coverage'] ? PHP_INT_MAX : $a['coverage'];
				$cb = null === $b['coverage'] ? PHP_INT_MAX : $b['coverage'];

				return $ca <=> $cb;
			}
		);

		return array( 'order' => $order, 'open' => $open, 'done' => $done, 'items' => self::orderable_items() );
	}

	/**
	 * Alle Kleinteile und Verbrauchsmaterialien, die sich von Hand als bestellt vermerken lassen.
	 *
	 * Auch solche, die den Meldebestand noch nicht erreicht haben (Vorratskauf,
	 * Aktionspreis, Sammelbestellung).
	 *
	 * @return array Liste: type, item_id, label, unit, stock, supplier, price, order_url.
	 */
	public static function orderable_items() {
		$out = array();

		foreach ( ComponentRepository::all() as $c ) {
			$out[] = array(
				'type'      => 'component',
				'item_id'   => (int) $c['id'],
				'label'     => $c['code'] . ' – ' . $c['name'],
				'unit'      => self::unit( 'component' ),
				'stock'     => (float) $c['stock_qty'],
				'qty'       => max( 1.0, (float) $c['min_order_qty'] ),
				'supplier'  => (string) $c['supplier'],
				'price'     => (float) $c['pack_price_net'],
				'order_url' => (string) $c['order_url'],
			);
		}

		foreach ( SupplyRepository::all() as $s ) {
			$out[] = array(
				'type'      => 'supply',
				'item_id'   => (int) $s['id'],
				'label'     => $s['name'],
				'unit'      => (string) $s['unit'],
				'stock'     => (float) $s['stock_qty'],
				'qty'       => max( 1.0, (float) $s['min_order_qty'] ),
				'supplier'  => (string) $s['supplier'],
				'price'     => (float) $s['price_per_unit'],
				'order_url' => (string) $s['order_url'],
			);
		}

		return $out;
	}

	/**
	 * Bestellung anlegen.
	 *
	 * @param array $input type, item_id, item_ref, qty, supplier, unit_price_net, expected_on, order_ref.
	 * @return array {ok, message}
	 */
	public static function place( array $input ) {
		$result = PurchaseRepository::create( $input );

		if ( ! $result['success'] ) {
			return array( 'ok' => false, 'message' => implode( ' ', $result['errors'] ) );
		}

		return array( 'ok' => true, 'message' => __( 'Als bestellt vermerkt. Die Karte wartet jetzt unter „Unterwegs“.', 'lindenweg16' ), 'id' => $result['id'] );
	}

	/**
	 * Wareneingang buchen.
	 *
	 * @param int   $id    Bestellung.
	 * @param float $qty   Gelieferte Menge.
	 * @param array $extra Bei Filament lot_code, material.
	 * @return array {ok, message}
	 */
	public static function receive( $id, $qty, array $extra = array() ) {
		$result = PurchaseRepository::receive( (int) $id, $qty, '', $extra );

		return array( 'ok' => (bool) $result['success'], 'message' => $result['message'] );
	}
}
