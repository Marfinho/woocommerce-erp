<?php
/**
 * Nachbestellungen lesen und schreiben.
 *
 * Der Wareneingang ist die einzige Stelle, an der eine Bestellung den
 * Bestand verändert – und er tut es genau einmal. Danach ist die Bestellung
 * geliefert und kann nicht erneut eingebucht werden.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Db;
use Lindenweg16\Core\Lock;

/**
 * Datenzugriff für Nachbestellungen.
 */
class PurchaseRepository {

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_purchases';
	}

	/**
	 * Alle Bestellungen, neueste zuerst.
	 *
	 * @param string $status Optionaler Filter.
	 * @return array
	 */
	public static function all( $status = '' ) {
		global $wpdb;
		$table = self::table();

		if ( '' === $status ) {
			return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY ordered_on DESC, id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s ORDER BY ordered_on DESC, id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$status
			),
			ARRAY_A
		);
	}

	/**
	 * Alles, was noch unterwegs ist.
	 *
	 * @return array
	 */
	public static function open() {
		return self::all( 'bestellt' );
	}

	/**
	 * Eine Bestellung.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function find( $id ) {
		global $wpdb;
		$table = self::table();

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Tabelle der Teileingänge.
	 *
	 * @return string
	 */
	public static function receipts_table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_purchase_receipts';
	}

	/**
	 * Teileingänge mehrerer Bestellungen.
	 *
	 * @param int[] $ids Bestellungen.
	 * @return array Bestellung => Liste {qty, received_on}, älteste zuerst.
	 */
	public static function receipts_for( array $ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		$out = array();

		if ( ! $ids ) {
			return $out;
		}

		$rows = (array) $wpdb->get_results(
			'SELECT purchase_id, qty, received_on FROM ' . self::receipts_table() . ' WHERE purchase_id IN (' . implode( ',', $ids ) . ') ORDER BY received_on ASC, id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$out[ (int) $row['purchase_id'] ][] = array( 'qty' => (float) $row['qty'], 'received_on' => (string) $row['received_on'] );
		}

		return $out;
	}

	/**
	 * Bestellungen, die für einen Kundenauftrag aufgegeben wurden.
	 *
	 * @param int $order_id Auftrag.
	 * @return array
	 */
	public static function for_order( $order_id ) {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE order_ids LIKE %s ORDER BY ordered_on DESC, id DESC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'%,' . (int) $order_id . ',%'
			),
			ARRAY_A
		);
	}

	/**
	 * Liefertermin einer offenen Bestellung pflegen.
	 *
	 * @param int    $id   Bestellung.
	 * @param string $date Termin (Y-m-d) oder leer.
	 * @return array {success, message}
	 */
	public static function set_expected( $id, $date ) {
		global $wpdb;

		$purchase = self::find( $id );

		if ( ! $purchase || ! Purchase::is_open( $purchase ) ) {
			return array( 'success' => false, 'message' => __( 'Bei dieser Bestellung lässt sich der Termin nicht mehr ändern.', 'lindenweg16' ) );
		}

		$clean = \Lindenweg16\Erp\PurchaseTrail::clean_date( $date, (string) $purchase['ordered_on'] );

		if ( ! $clean['ok'] ) {
			return array( 'success' => false, 'message' => $clean['error'] );
		}

		$data = array( 'expected_on' => $clean['value'], 'updated_at' => current_time( 'mysql', true ) );
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
		BetriebAudit::record( 'update', 'purchases', (int) $id, $purchase, $data, __( 'Liefertermin geändert.', 'lindenweg16' ) );

		return array( 'success' => true, 'message' => __( 'Liefertermin gespeichert. Der Auftrag zeigt ihn als erwartete Verfügbarkeit.', 'lindenweg16' ) );
	}

	/**
	 * Bestellung anlegen.
	 *
	 * @param array $input Eingaben.
	 * @return array {success, id, errors}
	 */
	public static function create( array $input ) {
		global $wpdb;

		$result = Purchase::validate( $input, gmdate( 'Y-m-d' ) );

		if ( $result['errors'] ) {
			return array( 'success' => false, 'id' => 0, 'errors' => $result['errors'] );
		}

		$data = $result['data'];

		$data['supplier']   = $data['supplier'] ? sanitize_text_field( $data['supplier'] ) : null;
		$data['order_ref']  = $data['order_ref'] ? sanitize_text_field( $data['order_ref'] ) : null;
		$data['note']       = $data['note'] ? sanitize_textarea_field( $data['note'] ) : null;
		$data['created_at'] = current_time( 'mysql', true );
		$data['created_by'] = get_current_user_id();

		if ( false === $wpdb->insert( self::table(), $data ) ) {
			return array(
				'success' => false,
				'id'      => 0,
				'errors'  => array( __( 'Die Bestellung ließ sich nicht speichern.', 'lindenweg16' ) ),
			);
		}

		$id = (int) $wpdb->insert_id;
		BetriebAudit::record( 'create', 'purchases', $id, null, $data );

		return array( 'success' => true, 'id' => $id, 'errors' => array() );
	}

	/**
	 * Wareneingang buchen und einen offenen Rest weiterführen.
	 *
	 * Die tatsächlich gelieferte Menge kann von der bestellten abweichen –
	 * gebucht wird, was ankam, nicht was bestellt war.
	 *
	 * @param int    $id    Bestellung.
	 * @param float  $qty   Gelieferte Menge.
	 * @param string $datum Lieferdatum.
	 * @param array  $extra Bei Filament: lot_code, material (für die neue Charge).
	 * @return array {success, message}
	 */
	public static function receive( $id, $qty, $datum = '', array $extra = array() ) {
		$lock = 'purchase_' . (int) $id;
		if ( ! Lock::acquire( $lock ) ) {
			return array( 'success' => false, 'message' => __( 'Diese Bestellung wird gerade bearbeitet.', 'lindenweg16' ) );
		}

		try {
			return Db::transaction(
				static function () use ( $id, $qty, $datum, $extra ) {
					return self::receive_locked( $id, $qty, $datum, $extra );
				}
			);
		} catch ( \RuntimeException $e ) {
			return array( 'success' => false, 'message' => __( 'Wareneingang konnte nicht vollständig gespeichert werden. Bitte erneut versuchen.', 'lindenweg16' ) );
		} finally {
			Lock::release( $lock );
		}
	}

	protected static function receive_locked( $id, $qty, $datum, array $extra ) {
		global $wpdb;

		$purchase = self::find( $id );

		if ( ! $purchase ) {
			return array( 'success' => false, 'message' => __( 'Diese Bestellung gibt es nicht.', 'lindenweg16' ) );
		}

		if ( ! Purchase::is_open( $purchase ) ) {
			return array(
				'success' => false,
				'message' => __( 'Diese Bestellung ist bereits abgeschlossen – ein zweiter Wareneingang würde den Bestand verdoppeln.', 'lindenweg16' ),
			);
		}

		$received = (float) $purchase['received_qty'];
		if ( isset( $extra['expected_received'] ) && abs( $received - (float) $extra['expected_received'] ) >= 0.0005 ) {
			return array( 'success' => false, 'message' => __( 'Inzwischen wurde bereits ein Wareneingang gebucht. Bitte die Bestellung neu laden.', 'lindenweg16' ) );
		}

		$raw = str_replace( ',', '.', trim( (string) $qty ) );
		$qty = (float) $raw;
		if ( ! preg_match( '/^\d+(?:\.\d{1,3})?$/D', $raw ) || $qty <= 0 || $received + $qty > 9999999 ) {
			return array( 'success' => false, 'message' => __( 'Bitte eine gelieferte Menge größer als null eingeben.', 'lindenweg16' ) );
		}
		$total = round( $received + $qty, 3 );
		$rest  = Purchase::remaining( array_merge( $purchase, array( 'received_qty' => $total ) ) );
		$close = 0.0 === $rest || ! empty( $extra['close_remainder'] );

		$datum = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $datum ) ? $datum : gmdate( 'Y-m-d' );

		// Filament kommt als Charge ins Lager. Geprüft wird vor dem Buchen,
		// damit eine abgelehnte Charge die Bestellung nicht schon schließt.
		$lot = null;
		if ( 'filament' === $purchase['item_type'] ) {
			$lot = FilamentRepository::validate(
				array(
					'lot_code'     => isset( $extra['lot_code'] ) && '' !== trim( (string) $extra['lot_code'] ) ? $extra['lot_code'] : 'B' . (int) $id . '-' . str_replace( '-', '', $datum ) . '-' . (int) round( $received * 1000 ),
					'received_on'  => $datum,
					'material'     => isset( $extra['material'] ) && '' !== trim( (string) $extra['material'] ) ? $extra['material'] : 'PETG',
					'color'        => (string) $purchase['item_ref'],
					'kg_received'  => $qty,
					'price_per_kg' => (float) $purchase['unit_price_net'],
					'notes'        => sprintf( /* translators: 1: Bestellung, 2: Lieferant. */ __( 'Wareneingang zu Bestellung %1$d (%2$s)', 'lindenweg16' ), (int) $id, (string) $purchase['supplier'] ),
				)
			);

			if ( $lot['errors'] ) {
				return array( 'success' => false, 'message' => implode( ' ', $lot['errors'] ) );
			}
		}

		$data = array(
			'status'       => $close ? 'geliefert' : 'bestellt',
			'received_on'  => $datum,
			'received_qty' => $total,
			'updated_at'   => current_time( 'mysql', true ),
		);

		if ( false === $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ) ) {
			return array( 'success' => false, 'message' => __( 'Der Wareneingang ließ sich nicht speichern.', 'lindenweg16' ) );
		}

		BetriebAudit::record( 'update', 'purchases', (int) $id, $purchase, $data, __( 'Wareneingang gebucht.', 'lindenweg16' ) );

		// Jeder Teileingang bleibt als eigene Zeile stehen (Auftragsakte: was wann ankam).
		$wpdb->insert(
			self::receipts_table(),
			array(
				'purchase_id' => (int) $id,
				'qty'         => $qty,
				'received_on' => $datum,
				'created_at'  => current_time( 'mysql', true ),
				'created_by'  => get_current_user_id(),
			)
		);

		if ( $lot ) {
			if ( ! FilamentRepository::insert( $lot['data'] ) ) {
				throw new \RuntimeException( 'Filamentcharge fehlt.' );
			}
		} elseif ( 'article' === $purchase['item_type'] ) {
			$movement = StockRepository::book(
				array(
					'article_id'    => (int) $purchase['item_id'],
					'qty'           => $qty,
					'movement_type' => 'wareneingang',
					'ref_type'      => 'purchase',
					'ref_id'        => (int) $id,
					'note'          => __( 'Wareneingang zur Bestellung', 'lindenweg16' ) . ' #' . (int) $id,
				)
			);
			if ( ! $movement ) {
				throw new \RuntimeException( 'Lagerbewegung fehlt.' );
			}
		} elseif ( ! self::add_stock( $purchase['item_type'], (int) $purchase['item_id'], $qty ) ) {
			throw new \RuntimeException( 'Bestand konnte nicht erhöht werden.' );
		}

		if ( $rest > 0 ) {
			return array( 'success' => true, 'message' => sprintf( $close ? __( 'Wareneingang gebucht. Restmenge %s geschlossen.', 'lindenweg16' ) : __( 'Wareneingang gebucht. Restmenge %s bleibt offen.', 'lindenweg16' ), number_format_i18n( $rest, 3 ) ) );
		}

		return array(
			'success' => true,
			'message' => sprintf(
				/* translators: %s: Menge. */
				'filament' === $purchase['item_type'] ? __( 'Wareneingang gebucht: %s kg als neue Charge im Lager.', 'lindenweg16' ) : __( 'Wareneingang gebucht: %s Stück im Bestand.', 'lindenweg16' ),
				number_format_i18n( $qty, 'filament' === $purchase['item_type'] ? 2 : 0 )
			),
		);
	}

	/**
	 * Bestellung stornieren – ohne Bestandswirkung, denn es kam nichts an.
	 *
	 * @param int    $id     Bestellung.
	 * @param string $reason Begründung.
	 * @return array {success, message}
	 */
	public static function cancel( $id, $reason = '' ) {
		global $wpdb;

		$purchase = self::find( $id );

		if ( ! $purchase || ! Purchase::is_open( $purchase ) ) {
			return array( 'success' => false, 'message' => __( 'Diese Bestellung lässt sich nicht mehr stornieren.', 'lindenweg16' ) );
		}

		$data = array(
			'status'     => 'storniert',
			'updated_at' => current_time( 'mysql', true ),
		);

		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
		BetriebAudit::record( 'update', 'purchases', (int) $id, $purchase, $data, $reason ? sanitize_text_field( $reason ) : __( 'Bestellung storniert.', 'lindenweg16' ) );

		return array( 'success' => true, 'message' => __( 'Bestellung storniert.', 'lindenweg16' ) );
	}

	/**
	 * Den Bestand des bestellten Teils erhöhen.
	 *
	 * Kleinteile und Verbrauchsmaterial führen ihren Bestand als Feld, nicht
	 * als Bewegungskonto – anders als die Artikel. Deshalb hier ein
	 * Aufschlag statt einer Buchung.
	 *
	 * @param string $type    component oder supply.
	 * @param int    $item_id Teil.
	 * @param float  $qty     Menge.
	 */
	protected static function add_stock( $type, $item_id, $qty ) {
		global $wpdb;

		$table = 'supply' === $type
			? $wpdb->prefix . 'lw16_supplies'
			: $wpdb->prefix . 'lw16_components';

		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET stock_qty = stock_qty + %f WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(float) $qty,
				(int) $item_id
			)
		);
	}

	/**
	 * Die letzte Bestellung zu einem Teil: Lieferant und Preis zum Vorbelegen.
	 *
	 * @param string $type    Art.
	 * @param int    $item_id Teil (bei Filament 0).
	 * @param string $ref     Bei Filament die Farbe.
	 * @return array|null
	 */
	public static function last_for( $type, $item_id, $ref = '' ) {
		global $wpdb;
		$table = self::table();

		if ( '' !== $ref ) {
			return $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE item_type = %s AND item_ref = %s AND status <> 'storniert' ORDER BY ordered_on DESC, id DESC LIMIT 1", (string) $type, (string) $ref ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
		}

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE item_type = %s AND item_id = %d AND status <> 'storniert' ORDER BY ordered_on DESC, id DESC LIMIT 1", (string) $type, (int) $item_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Bestellungen zu einem Teil, neueste zuerst.
	 *
	 * @param string $type    component oder supply.
	 * @param int    $item_id Teil.
	 * @return array
	 */
	public static function for_item( $type, $item_id ) {
		global $wpdb;
		$table = self::table();

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE item_type = %s AND item_id = %d ORDER BY ordered_on DESC, id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(string) $type,
				(int) $item_id
			),
			ARRAY_A
		);
	}
}
