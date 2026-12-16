<?php
/**
 * Verbindliche Reservierungen für offene Bestellungen.
 *
 * @package Lindenweg16
 */
namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Db;

class OrderAllocation {
	const STORAGE = 'lw16_order_stock_reservations';

	/**
	 * Die Optionszeile dient zugleich als transaktionale Schreibsperre.
	 * Direkte SQL-Zugriffe vermeiden veraltete Werte aus dem Optionscache.
	 */
	public static function lock() {
		global $wpdb;
		if ( false === $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			self::STORAGE,
			'[]'
		) ) ) {
			throw new \RuntimeException( 'Reservierungen konnten nicht gesperrt werden.' );
		}
		$value = $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE",
			self::STORAGE
		) );
		$holds = json_decode( (string) $value, true );
		if ( ! is_array( $holds ) ) {
			throw new \RuntimeException( 'Reservierungen konnten nicht gelesen werden.' );
		}
		return $holds;
	}

	public static function refresh() {
		if ( ! StockOwnership::is_active() || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		return Db::transaction( static function () {
			return self::state_locked( self::lock() );
		} );
	}

	/**
	 * Bereits zugesagte Mengen bleiben am Auftrag. Nur der freie Rest
	 * wird in Bestellreihenfolge an offene Bedarfe verteilt.
	 */
	public static function state_locked( array $previous, $additional_order = null, $exclude_order = 0 ) {
		global $wpdb;
		$lines = WooIntegration::open_order_lines();
		if ( $exclude_order ) {
			$lines = array_values( array_filter( $lines, static function ( $line ) use ( $exclude_order ) {
				return (int) $line['wc_order_id'] !== (int) $exclude_order;
			} ) );
		}
		if ( $additional_order ) {
			$id = (int) $additional_order->get_id();
			$lines = array_values( array_filter( $lines, static function ( $line ) use ( $id ) {
				return (int) $line['wc_order_id'] !== $id;
			} ) );
			$lines = array_merge( $lines, WooIntegration::order_lines( $additional_order, OrderLines::context() ) );
		}

		$balances = StockRepository::balances( 0, true );
		$next = self::calculate( $lines, $balances, $previous );
		$holds = array();
		foreach ( $next as $order => $articles ) {
			foreach ( $articles as $article => $colors ) {
				foreach ( $colors as $color => $line ) {
					if ( $line['assigned'] > 0 ) {
						$holds[ $order ][ $article ][ $color ] = $line['assigned'];
					}
				}
			}
		}
		if ( $previous != $holds && false === $wpdb->update(
			$wpdb->options,
			array( 'option_value' => wp_json_encode( $holds ) ),
			array( 'option_name' => self::STORAGE )
		) ) {
			throw new \RuntimeException( 'Reservierungen konnten nicht gespeichert werden.' );
		}
		return $next;
	}

	public static function other_holds( array $state, $article, $color, $order_id ) {
		$total = 0.0;
		foreach ( $state as $order => $articles ) {
			if ( (int) $order !== (int) $order_id ) {
				$total += (float) ( $articles[ $article ][ $color ]['assigned'] ?? 0 );
			}
		}
		return $total;
	}

	/**
	 * Verteilt den Lagerbestand je Artikel und Farbe nach Bestellnummer.
	 *
	 * @param array $lines Offene Zeilen mit wc_order_id, article_id, color und qty.
	 * @param array $balances Bestand wie StockRepository::balances().
	 * @return array Bestell-ID => Artikel-ID => Farbe => {needed, assigned, missing}.
	 */
	public static function calculate( array $lines, array $balances, array $previous = array() ) {
		$demands = array();
		foreach ( $lines as $line ) {
			$order = (int) ( $line['wc_order_id'] ?? 0 );
			$article = (int) ( $line['article_id'] ?? 0 );
			$color = (string) ( $line['color'] ?? '' );
			$qty = (float) ( $line['qty'] ?? 0 );
			if ( $order < 1 || $article < 1 || $qty <= 0 || ( isset( $line['exact'] ) && ! $line['exact'] ) || ColorRegistry::UNRESOLVED === $color ) {
				continue;
			}
			$demands[ $order ][ $article ][ $color ] = ( $demands[ $order ][ $article ][ $color ] ?? 0.0 ) + $qty;
		}
		ksort( $demands, SORT_NUMERIC );
		$remaining = array();
		$kept = array();
		foreach ( $demands as $order => $articles ) {
			foreach ( $articles as $article => $colors ) {
				foreach ( $colors as $color => $qty ) {
					$held = min( $qty, (float) ( $previous[ $order ][ $article ][ $color ] ?? 0 ) );
					$kept[ $order ][ $article ][ $color ] = $held;
					$remaining[ $article ][ $color ] = ( $remaining[ $article ][ $color ] ?? (float) ( $balances[ $article ][ $color ]['lager'] ?? 0 ) ) - $held;
				}
			}
		}
		$out = array();
		foreach ( $demands as $order => $articles ) {
			foreach ( $articles as $article => $colors ) {
				foreach ( $colors as $color => $qty ) {
					$held = $kept[ $order ][ $article ][ $color ];
					$added = min( $qty - $held, max( 0.0, $remaining[ $article ][ $color ] ) );
					$assigned = round( $held + $added, 3 );
					$remaining[ $article ][ $color ] -= $added;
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
