<?php
/**
 * Rechnerische Verteilung des verfügbaren Bestands auf offene Bestellungen.
 *
 * @package Lindenweg16
 */
namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

class OrderAllocation {
	/**
	 * Verteilt den Lagerbestand je Artikel und Farbe nach Bestellnummer.
	 *
	 * @param array $lines Offene Zeilen mit wc_order_id, article_id, color und qty.
	 * @param array $balances Bestand wie StockRepository::balances().
	 * @return array Bestell-ID => Artikel-ID => Farbe => {needed, assigned, missing}.
	 */
	public static function calculate( array $lines, array $balances ) {
		$demands = array();
		foreach ( $lines as $line ) {
			$order = (int) ( $line['wc_order_id'] ?? 0 );
			$article = (int) ( $line['article_id'] ?? 0 );
			$color = (string) ( $line['color'] ?? '' );
			$qty = (float) ( $line['qty'] ?? 0 );
			if ( $order < 1 || $article < 1 || $qty <= 0 ) {
				continue;
			}
			$demands[ $order ][ $article ][ $color ] = ( $demands[ $order ][ $article ][ $color ] ?? 0.0 ) + $qty;
		}
		ksort( $demands, SORT_NUMERIC );
		$remaining = array();
		$out = array();
		foreach ( $demands as $order => $articles ) {
			foreach ( $articles as $article => $colors ) {
				foreach ( $colors as $color => $qty ) {
					if ( ! isset( $remaining[ $article ][ $color ] ) ) {
						$remaining[ $article ][ $color ] = max( 0.0, (float) ( $balances[ $article ][ $color ]['lager'] ?? 0 ) );
					}
					$assigned = min( $qty, $remaining[ $article ][ $color ] );
					$remaining[ $article ][ $color ] -= $assigned;
					$out[ $order ][ $article ][ $color ] = array(
						'needed' => $qty,
						'assigned' => $assigned,
						'missing' => max( 0.0, $qty - $assigned ),
					);
				}
			}
		}
		return $out;
	}
}
