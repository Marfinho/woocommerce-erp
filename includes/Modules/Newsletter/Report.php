<?php
/**
 * Auswertung einer Sendung: Versand und Umsatz über die UTM-Kampagnenkennung.
 *
 * Es gibt keine Öffnungs- oder Klickverfolgung und keine IP-Speicherung. Der Umsatz stammt
 * aus der Herkunft, die WooCommerce an jede Bestellung schreibt (utm_campaign).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * Zahlen je Sendung.
 */
class Report {

	const META_UTM_CAMPAIGN = '_wc_order_attribution_utm_campaign';

	/**
	 * Bestellungen und Umsatz einer Sendung (netto nach Erstattungen).
	 *
	 * @param object $send Sendung.
	 * @return array {anzahl, summe}
	 */
	public static function umsatz( $send ) {
		$leer = array( 'anzahl' => 0, 'summe' => 0.0 );

		if ( '' === (string) $send->utm_campaign || ! function_exists( 'wc_get_orders' ) ) {
			return $leer;
		}

		$key = 'lw16_nl_umsatz_' . (int) $send->id;
		$hit = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit;
		}

		$orders = wc_get_orders(
			array(
				'status'       => array( 'wc-completed', 'wc-processing', 'wc-kommissioniert' ),
				'date_created' => '>=' . strtotime( (string) $send->started_at . ' UTC' ),
				'limit'        => -1,
				'return'       => 'objects',
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'   => self::META_UTM_CAMPAIGN,
						'value' => $send->utm_campaign,
					),
				),
			)
		);

		$out = $leer;
		foreach ( $orders as $order ) {
			$netto = (float) $order->get_total() - (float) $order->get_total_refunded();
			if ( (float) $order->get_total_refunded() > 0 && $netto <= 0 ) {
				continue;
			}
			++$out['anzahl'];
			$out['summe'] += $netto;
		}
		$out['summe'] = round( $out['summe'], 2 );

		set_transient( $key, $out, 10 * MINUTE_IN_SECONDS );

		return $out;
	}
}
