<?php
/**
 * Fehlmenge beim Picken melden.
 *
 * Wer am Regal weniger findet, als die Pickliste verlangt, meldet je Zeile
 * die Ist-Menge. Das ERP
 *
 * 1. prüft die Meldung mit der Regel aus dem Lager-Hub (`Regeln::fehlmenge_belegt`:
 *    mindestens eine Zeile unter Soll, keine negative Menge),
 * 2. bucht die fehlende Menge als Korrektur auf dem Lagerplatz ab – als
 *    nachvollziehbare Bewegung mit Bezug zum Auftrag,
 * 3. verteilt die Reservierung neu (der Auftrag behält nur, was wirklich
 *    da ist; niemand sonst verliert dadurch Ware),
 * 4. setzt den Auftrag zurück: `pickbereit`, wenn anderswo freie Ware
 *    liegt, sonst `wartet_teile`. Der Restbedarf erscheint danach von
 *    selbst in Planung und Einkauf (Bedarf = Aufträge minus Bestand).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\Db;
use Lindenweg16\Core\Log;
use Lindenweg16\Modules\Betrieb\BinRepository;
use Lindenweg16\Modules\Betrieb\OrderAllocation;
use Lindenweg16\Modules\Betrieb\OrderFlowRepository;
use Lindenweg16\Modules\Betrieb\OrderLineRepository;
use Lindenweg16\Modules\Betrieb\OrderPicking;
use Lindenweg16\Modules\Betrieb\StockOwnership;
use Lindenweg16\Modules\Betrieb\StockRepository;
use Lindenweg16\Modules\Lager\Regeln;

defined( 'ABSPATH' ) || exit;

/**
 * Fehlmengen und ihre Folgen.
 */
class OrderShortage {

	/**
	 * Fehlende Menge je Bauteil aus den Ist-Mengen der Pickzeilen – reine Rechnung.
	 *
	 * Eine Pickzeile (Position des Auftrags) kann aus mehreren Bauteilen bestehen
	 * (Set). Fehlt die Hälfte der Position, fehlt von jedem Teil die Hälfte.
	 *
	 * @param array $lines Pickzeilen: id => {qty}.
	 * @param array $ist   Ist-Menge je Pickzeile: id => Menge.
	 * @param array $parts Snapshot-Zeilen: {item_id, article_id, color, qty}.
	 * @return array Liste {article_id, color, missing}, nach Artikel/Farbe zusammengefasst.
	 */
	public static function missing_parts( array $lines, array $ist, array $parts ) {
		$out = array();

		foreach ( $parts as $part ) {
			$item = (int) $part['item_id'];

			if ( ! isset( $lines[ $item ] ) || ! isset( $ist[ $item ] ) || (float) $lines[ $item ]['qty'] <= 0 ) {
				continue;
			}

			$soll = (float) $lines[ $item ]['qty'];
			$gap  = max( 0.0, $soll - min( $soll, max( 0.0, (float) $ist[ $item ] ) ) );

			if ( $gap <= 0.0005 ) {
				continue;
			}

			$key = (int) $part['article_id'] . '|' . (string) $part['color'];

			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array( 'article_id' => (int) $part['article_id'], 'color' => (string) $part['color'], 'missing' => 0.0 );
			}

			$out[ $key ]['missing'] += round( (float) $part['qty'] * $gap / $soll, 3 );
		}

		return array_values( $out );
	}

	/**
	 * Neue Verteilung nach einer Fehlmenge – reine Rechnung.
	 *
	 * Die Zusage des meldenden Auftrags sinkt um die fehlende Menge, der
	 * Bestand ebenso. Damit bleibt jeder andere Auftrag, wie er war.
	 *
	 * @param array $lines    Offene Zeilen wie für OrderAllocation::calculate().
	 * @param array $balances Bestand wie StockRepository::balances().
	 * @param array $previous Zusagen: Auftrag => Artikel => Farbe => Menge.
	 * @param int   $order_id Meldender Auftrag.
	 * @param array $missing  Liste {article_id, color, missing}.
	 * @return array Verteilung wie OrderAllocation::calculate().
	 */
	public static function redistribute( array $lines, array $balances, array $previous, $order_id, array $missing ) {
		foreach ( $missing as $m ) {
			$a = (int) $m['article_id'];
			$c = (string) $m['color'];

			$held                                 = (float) ( $previous[ $order_id ][ $a ][ $c ] ?? 0 );
			$previous[ $order_id ][ $a ][ $c ]    = max( 0.0, $held - (float) $m['missing'] );
			$balances[ $a ][ $c ]['lager']        = (float) ( $balances[ $a ][ $c ]['lager'] ?? 0 ) - (float) $m['missing'];
		}

		return OrderAllocation::calculate( $lines, $balances, $previous );
	}

	/**
	 * Fehlmenge für einen Auftrag melden.
	 *
	 * @param \WC_Order $order   Auftrag.
	 * @param array     $ist     Pickzeile (Position) => gefundene Menge.
	 * @param int       $user_id Person.
	 * @return array {ok, message, state?}
	 */
	public static function report( $order, array $ist, $user_id ) {
		$order_id = (int) $order->get_id();
		$info     = OrderFlowService::one( $order );

		if ( ! in_array( $info['state'], array( OrderFlow::PICKBEREIT, OrderFlow::IN_KOMMISSIONIERUNG ), true ) ) {
			return array( 'ok' => false, 'message' => __( 'Eine Fehlmenge lässt sich nur während des Pickens melden.', 'lindenweg16' ) );
		}

		if ( ! StockOwnership::is_active() ) {
			return array( 'ok' => false, 'message' => __( 'Die Lagerführung im ERP ist nicht aktiv.', 'lindenweg16' ) );
		}

		$lines = array();
		$soll  = array();

		foreach ( OrderPicking::lines( $order ) as $line ) {
			$lines[ (int) $line['id'] ] = $line;
			$soll[ (int) $line['id'] ]  = (float) $line['qty'];
		}

		$clean = array();

		foreach ( $ist as $item => $qty ) {
			if ( ! isset( $soll[ (int) $item ] ) || ! is_numeric( $qty ) || (float) $qty < 0 ) {
				return array( 'ok' => false, 'message' => __( 'Ungültige Meldung: Position unbekannt oder Menge negativ.', 'lindenweg16' ) );
			}

			$clean[ (int) $item ] = (float) $qty;
		}

		if ( ! Regeln::fehlmenge_belegt( $soll, $clean ) ) {
			return array( 'ok' => false, 'message' => __( 'Eine Fehlmenge braucht mindestens eine Position mit weniger gefunden als verlangt.', 'lindenweg16' ) );
		}

		$missing = self::missing_parts( $lines, $clean, OrderLineRepository::lines_for_order( $order ) );

		if ( ! $missing ) {
			return array( 'ok' => false, 'message' => __( 'Zu dieser Meldung gehört kein Lagerartikel; bitte im Lager klären.', 'lindenweg16' ) );
		}

		try {
			Db::transaction(
				static function () use ( $order, $order_id, $missing ) {
					$previous = OrderAllocation::lock();
					$bins     = BinRepository::busiest( BinRepository::balances( StockRepository::all() ) );

					foreach ( $missing as $m ) {
						$a  = (int) $m['article_id'];
						$c  = (string) $m['color'];
						$id = StockRepository::book(
							array(
								'article_id'    => $a,
								'color'         => $c,
								'qty'           => -1 * (float) $m['missing'],
								'movement_type' => 'korrektur',
								'location'      => 'lager',
								'bin_id'        => isset( $bins[ $a ] ) ? (int) $bins[ $a ] : 0,
								'ref_type'      => 'wc_order_fehlmenge',
								'ref_id'        => $order_id,
								/* translators: %s: Bestellnummer. */
								'note'          => sprintf( __( 'Fehlmenge beim Picken, Bestellung %s', 'lindenweg16' ), $order->get_order_number() ),
							),
							true
						);

						if ( ! $id ) {
							throw new \RuntimeException( 'Korrekturbuchung fehlgeschlagen.' );
						}

						$held                              = (float) ( $previous[ $order_id ][ $a ][ $c ] ?? 0 );
						$previous[ $order_id ][ $a ][ $c ] = max( 0.0, $held - (float) $m['missing'] );
					}

					OrderAllocation::state_locked( $previous );
				}
			);
		} catch ( \Throwable $e ) {
			Log::error( 'lager', 'Fehlmenge nicht gebucht: ' . $e->getMessage(), array( 'order_id' => $order_id ) );

			return array( 'ok' => false, 'message' => __( 'Die Fehlmenge konnte nicht gebucht werden. Bitte erneut versuchen.', 'lindenweg16' ) );
		}

		// Pickliste neu: Wartet der Auftrag, wird alles zurückgelegt und die Übernahme frei; sonst zählt nur die kurze Zeile neu.
		$after = OrderFlowService::one( $order );

		if ( OrderFlow::WARTET_TEILE === $after['state'] ) {
			OrderPicking::save_scans( $order, array() );
			OrderFlowRepository::update( $order_id, array( 'assigned_to' => null, 'assigned_at' => null ) );
		} else {
			$scans = OrderPicking::scans( $order );

			foreach ( $clean as $item => $qty ) {
				if ( $qty < $soll[ $item ] ) {
					$scans[ $item ] = (int) floor( $qty );
				}
			}

			OrderPicking::save_scans( $order, array_filter( $scans ) );
		}

		$text = array();

		foreach ( $missing as $m ) {
			$text[] = OrderFlowService::qty( $m['missing'] ) . ' × #' . $m['article_id'] . ( '' !== $m['color'] ? ' ' . $m['color'] : '' );
		}

		$order->add_order_note( sprintf( /* translators: %s: Teile. */ __( 'Betrieb: Fehlmenge beim Picken gemeldet (%s). Bestand korrigiert, Reservierung neu verteilt.', 'lindenweg16' ), implode( ', ', $text ) ) );
		AuditLog::record( 'erp_fehlmenge', 'order', $order_id, array( 'teile' => $missing, 'user' => (int) $user_id ) );
		Log::attention( 'lager', 'Fehlmenge beim Picken in Bestellung #' . $order_id . ': ' . implode( ', ', $text ), array( 'order_id' => $order_id ) );

		$state = OrderFlowService::one( $order )['state'];

		return array(
			'ok'      => true,
			'state'   => $state,
			'message' => OrderFlow::WARTET_TEILE === $state
				? __( 'Fehlmenge gebucht. Der Auftrag wartet jetzt auf Teile, der Restbedarf geht an Planung und Einkauf. Gepicktes bitte zurücklegen.', 'lindenweg16' )
				: __( 'Fehlmenge gebucht. Der Rest liegt woanders frei: Die Pickliste zeigt, was noch fehlt.', 'lindenweg16' ),
		);
	}
}
