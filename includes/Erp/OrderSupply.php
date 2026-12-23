<?php
/**
 * Erwartete Verfügbarkeit fehlender Teile (Zustand „wartet_teile“).
 *
 * Für jede Fehlmenge eines Auftrags wird gesagt, woher die Ware kommt und
 * wann: aus dem Plattenplan (Druckteile), aus offenen Lieferantenbestellungen
 * (Zukauf) oder aus Fertigungsaufträgen (Montage). Wartet kein Zugang auf das
 * Teil, steht dort „nicht eingeplant“ – das ist die Blockade, die man sehen
 * muss.
 *
 * Mehrere wartende Aufträge teilen sich die Zugänge nach Vorrang (E6): Wer
 * zuerst dran ist, bekommt die frühesten Mengen. `plan()` ist reine
 * Rechnung ohne Datenbank.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

use Lindenweg16\Modules\Betrieb\Purchase;
use Lindenweg16\Modules\Betrieb\PurchaseRepository;
use Lindenweg16\Modules\Betrieb\WorkOrderRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Zugänge sammeln und auf wartende Aufträge verteilen.
 */
class OrderSupply {

	const DRUCK   = 'druck';
	const MONTAGE = 'montage';
	const ZUKAUF  = 'zukauf';
	const KEINE   = 'keine';

	/**
	 * Wartende Mengen auf erwartete Zugänge verteilen.
	 *
	 * @param array $waiting  Wartende Zeilen in Vorrangfolge: {order_id, article_id, color, missing}.
	 * @param array $supplies Zugänge je Schlüssel `artikel|farbe` (Farbe leer = gilt für jede Farbe):
	 *                        Liste von {id, quelle, qty, ts, label}; ts 0 = ohne Termin.
	 * @return array Je Eintrag von $waiting (gleicher Index): {quelle, ts, label, covered, uncovered}.
	 *               quelle = keine, wenn die Menge nicht vollständig durch Zugänge gedeckt ist.
	 */
	public static function plan( array $waiting, array $supplies ) {
		$left = array();

		foreach ( $supplies as $list ) {
			foreach ( $list as $s ) {
				$left[ (string) $s['id'] ] = isset( $left[ (string) $s['id'] ] ) ? $left[ (string) $s['id'] ] : (float) $s['qty'];
			}
		}

		$out = array();

		foreach ( $waiting as $i => $w ) {
			$need    = (float) $w['missing'];
			$key     = (int) $w['article_id'] . '|' . (string) $w['color'];
			$pool    = array_merge( isset( $supplies[ $key ] ) ? $supplies[ $key ] : array(), isset( $supplies[ (int) $w['article_id'] . '|' ] ) ? $supplies[ (int) $w['article_id'] . '|' ] : array() );
			$covered = 0.0;
			$last    = null;
			$ts      = 0;
			$dated   = true;

			// Früheste Zugänge zuerst, Zugänge ohne Termin zuletzt.
			usort(
				$pool,
				static function ( $a, $b ) {
					$ta = (int) $a['ts'] > 0 ? (int) $a['ts'] : PHP_INT_MAX;
					$tb = (int) $b['ts'] > 0 ? (int) $b['ts'] : PHP_INT_MAX;

					return $ta <=> $tb;
				}
			);

			foreach ( $pool as $s ) {
				if ( $need - $covered <= 0.0005 ) {
					break;
				}

				$avail = isset( $left[ (string) $s['id'] ] ) ? $left[ (string) $s['id'] ] : 0.0;

				if ( $avail <= 0.0005 ) {
					continue;
				}

				$take                       = min( $avail, $need - $covered );
				$left[ (string) $s['id'] ] = $avail - $take;
				$covered                   += $take;
				$last                       = $s;

				if ( (int) $s['ts'] > 0 ) {
					$ts = max( $ts, (int) $s['ts'] );
				} else {
					$dated = false;
				}
			}

			$uncovered = max( 0.0, round( $need - $covered, 3 ) );

			if ( $uncovered > 0.0005 || ! $last ) {
				$out[ $i ] = array( 'quelle' => self::KEINE, 'ts' => 0, 'label' => '', 'covered' => round( $covered, 3 ), 'uncovered' => $uncovered );
				continue;
			}

			$out[ $i ] = array(
				'quelle'    => (string) $last['quelle'],
				'ts'        => $dated ? $ts : 0,
				'label'     => (string) $last['label'],
				'covered'   => round( $covered, 3 ),
				'uncovered' => 0.0,
			);
		}

		return $out;
	}

	/**
	 * Erwartung als Satzteil für die Blockade.
	 *
	 * @param array $r Ergebnis aus plan().
	 * @return string
	 */
	public static function text( array $r ) {
		if ( self::KEINE === $r['quelle'] ) {
			return __( 'nicht eingeplant', 'lindenweg16' );
		}

		$what = array(
			self::DRUCK   => __( 'Druck', 'lindenweg16' ),
			self::MONTAGE => __( 'Montage', 'lindenweg16' ),
			self::ZUKAUF  => __( 'Lieferung', 'lindenweg16' ),
		)[ $r['quelle'] ] ?? '';

		if ( (int) $r['ts'] > 0 ) {
			/* translators: 1: Quelle (Druck, Lieferung, Montage), 2: Datum. */
			return sprintf( __( 'voraussichtlich %2$s (%1$s)', 'lindenweg16' ), $what, self::day( (int) $r['ts'] ) );
		}

		/* translators: %s: Quelle (Druck, Lieferung, Montage). */
		return sprintf( __( 'unterwegs (%s), Termin offen', 'lindenweg16' ), $what );
	}

	/**
	 * Tag kurz: „Mo 22.12.“.
	 *
	 * @param int $ts Unix-Zeit.
	 * @return string
	 */
	public static function day( $ts ) {
		return function_exists( 'wp_date' ) ? (string) wp_date( 'D d.m.', (int) $ts ) : gmdate( 'D d.m.', (int) $ts );
	}

	/**
	 * Vorrangfolge wartender Aufträge (E6): vorgezogen, bezahlt, dann Eingang.
	 *
	 * @param int[] $order_ids  Aufträge.
	 * @param int[] $pulled     Vorgezogene Aufträge.
	 * @param int[] $unpaid     Unbezahlte (on-hold) Aufträge.
	 * @return int[]
	 */
	public static function rank( array $order_ids, array $pulled, array $unpaid ) {
		$ids = array_values( array_unique( array_map( 'intval', $order_ids ) ) );

		usort(
			$ids,
			static function ( $a, $b ) use ( $pulled, $unpaid ) {
				return array( in_array( $a, $pulled, true ) ? 0 : 1, in_array( $a, $unpaid, true ) ? 1 : 0, $a )
					<=> array( in_array( $b, $pulled, true ) ? 0 : 1, in_array( $b, $unpaid, true ) ? 1 : 0, $b );
			}
		);

		return $ids;
	}

	/**
	 * Erwartete Zugänge aus Plattenplan, Fertigungsaufträgen und Lieferantenbestellungen.
	 *
	 * @param array $keys Gesuchte Schlüssel `artikel|farbe` (nur diese werden geliefert).
	 * @return array Wie $supplies in plan().
	 */
	public static function supplies( array $keys ) {
		$want = array();
		$arts = array();

		foreach ( $keys as $k ) {
			$want[ $k ]                        = true;
			$arts[ (int) strtok( $k, '|' ) ] = true;
		}

		$out = array();
		$add = static function ( $article, $color, array $s ) use ( &$out, $want, $arts ) {
			if ( empty( $arts[ (int) $article ] ) ) {
				return;
			}

			$key = (int) $article . '|' . (string) $color;

			if ( '' === (string) $color || isset( $want[ $key ] ) ) {
				$out[ $key ][] = $s;
			}
		};

		// Druckteile: Platten, die noch nicht abgeschlossen sind; Termin aus dem Plattenplan.
		$slots = array();

		try {
			$slots = PlateQueue::slots_by_run();
		} catch ( \Throwable $e ) {
			$slots = array();
		}

		foreach ( RunRepository::active() as $run ) {
			$slot = isset( $slots[ (int) $run['id'] ] ) ? $slots[ (int) $run['id'] ] : null;

			foreach ( (array) $run['items'] as $item ) {
				if ( empty( $item['article_id'] ) || ! empty( $item['no_stock'] ) || (float) ( $item['qty'] ?? 0 ) <= 0 ) {
					continue;
				}

				$add(
					(int) $item['article_id'],
					(string) ( $item['color'] ?? '' ),
					array(
						'id'     => 'run' . (int) $run['id'] . '-' . (int) $item['article_id'] . '-' . (string) ( $item['color'] ?? '' ),
						'quelle' => self::DRUCK,
						'qty'    => (float) $item['qty'],
						'ts'     => $slot ? (int) $slot['end'] : 0,
						/* translators: %d: Plattennummer. */
						'label'  => sprintf( __( 'Platte %d', 'lindenweg16' ), (int) $run['id'] ),
					)
				);
			}
		}

		// Montage: offene Fertigungsaufträge ohne Druckauftrag (der steckt sonst schon in der Platte).
		foreach ( (array) WorkOrderRepository::unfinished() as $wo ) {
			$rest = (float) $wo['qty_planned'] - (float) $wo['qty_done'];

			if ( $rest <= 0.0005 || ! empty( $wo['print_job_id'] ) ) {
				continue;
			}

			$add(
				(int) $wo['article_id'],
				(string) ( $wo['color'] ?? '' ),
				array(
					'id'     => 'wo' . (int) $wo['id'],
					'quelle' => self::MONTAGE,
					'qty'    => $rest,
					'ts'     => 0,
					'label'  => (string) $wo['code'],
				)
			);
		}

		// Zukauf: offene Bestellungen, Liefertermin aus der Bestellung.
		foreach ( (array) PurchaseRepository::open() as $p ) {
			if ( 'article' !== $p['item_type'] || ! Purchase::is_open( $p ) ) {
				continue;
			}

			$ts = ! empty( $p['expected_on'] ) ? (int) strtotime( $p['expected_on'] . ' 12:00:00 UTC' ) : 0;

			$add(
				(int) $p['item_id'],
				(string) ( $p['item_ref'] ?? '' ),
				array(
					'id'     => 'po' . (int) $p['id'],
					'quelle' => self::ZUKAUF,
					'qty'    => (float) Purchase::remaining( $p ),
					'ts'     => $ts > 0 ? $ts : 0,
					/* translators: %d: Nummer der Bestellung. */
					'label'  => sprintf( __( 'Bestellung %d', 'lindenweg16' ), (int) $p['id'] ),
				)
			);
		}

		return $out;
	}

	/**
	 * Teilebedarf je Auftrag mit erwarteter Verfügbarkeit.
	 *
	 * @param array $missing Fehlmengen aller wartenden Aufträge (OrderReservationRepository::missing_all()):
	 *                       Auftrag => Liste {article_id, color, missing}.
	 * @param int[] $rank    Aufträge in Vorrangfolge.
	 * @return array Auftrag => Liste {article_id, color, missing, quelle, ts, label, text}.
	 */
	public static function for_orders( array $missing, array $rank ) {
		$waiting = array();
		$keys    = array();

		foreach ( $rank as $order_id ) {
			foreach ( $missing[ $order_id ] ?? array() as $m ) {
				$waiting[] = array( 'order_id' => (int) $order_id ) + $m;
				$keys[]    = (int) $m['article_id'] . '|' . (string) $m['color'];
			}
		}

		$plan = self::plan( $waiting, $waiting ? self::supplies( array_unique( $keys ) ) : array() );
		$out  = array();

		foreach ( $waiting as $i => $w ) {
			$out[ $w['order_id'] ][] = $w + $plan[ $i ] + array( 'text' => self::text( $plan[ $i ] ) );
		}

		return $out;
	}
}
