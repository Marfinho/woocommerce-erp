<?php
/**
 * Retoure am Auftrag erfassen: je Zeile prüfen, zurück ins Lager oder Ausschuss.
 *
 * Jede Zeile wird ein Fall unter „Reklamationen“ (Rücksendung) und bucht ihre
 * Ware über denselben Weg wie der Wareneingang dort (Bewegung „Retoure“; damit greift
 * die Zuteilung an wartende Aufträge). Die Gutschrift legt der Inhaber im Fall fest.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\Pages\Reklamationen;
use Lindenweg16\Modules\Betrieb\OrderLineRepository;
use WP_REST_Request;

/**
 * Retoure erfassen.
 */
class OrderReturnService {

	const META = '_lw16_retouren';

	/**
	 * Bisherige Retouren des Auftrags.
	 *
	 * @param \WC_Order $order Auftrag.
	 * @return array
	 */
	public static function records( $order ) {
		$raw = $order->get_meta( self::META );

		return is_array( $raw ) ? array_values( $raw ) : array();
	}

	/**
	 * Angaben für die Akte.
	 *
	 * @param \WC_Order $order Auftrag.
	 * @param string    $state Zustand.
	 * @return array {moeglich, zeilen, befunde, grund, faelle}
	 */
	public static function akte( $order, $state ) {
		$records    = self::records( $order );
		$teil       = OrderPartialService::records( $order );
		$shipped    = 'versendet' === $state ? array() : OrderPartial::shipped( $teil );
		$returnable = OrderReturn::returnable( OrderPartialService::ordered( $order ), $shipped, $records );
		$zeilen     = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( isset( $returnable[ (int) $item_id ] ) ) {
				$zeilen[] = array( 'id' => (int) $item_id, 'name' => (string) $item->get_name(), 'max' => $returnable[ (int) $item_id ] );
			}
		}

		return array(
			'moeglich' => ( 'versendet' === $state || $teil ) && $zeilen,
			'zeilen'   => $zeilen,
			'befunde'  => OrderReturn::befunde(),
			'gruende'  => Reklamationen::reasons(),
			'faelle'   => array_map(
				static function ( $r ) {
					return array( 'nummer' => (string) ( $r['nummer'] ?? '' ), 'text' => (string) ( $r['text'] ?? '' ) );
				},
				$records
			),
		);
	}

	/**
	 * Retoure erfassen.
	 *
	 * @param \WC_Order $order Auftrag.
	 * @param array     $wish  Position => {qty, befund}.
	 * @param string    $grund Grund der Rücksendung (Schlüssel aus Reklamationen::reasons()).
	 * @param string    $note  Anmerkung.
	 * @param string    $state Zustand.
	 * @return array {ok, message}
	 */
	public static function erfassen( $order, array $wish, $grund, $note, $state ) {
		$akte  = self::akte( $order, $state );

		if ( empty( $akte['moeglich'] ) ) {
			return array( 'ok' => false, 'message' => __( 'Zu diesem Auftrag ist nichts versendet, das zurückkommen könnte.', 'lindenweg16' ) );
		}

		if ( ! isset( Reklamationen::reasons()[ $grund ] ) ) {
			return array( 'ok' => false, 'message' => __( 'Bitte den Grund der Rücksendung wählen.', 'lindenweg16' ) );
		}

		$returnable = array();
		foreach ( $akte['zeilen'] as $z ) {
			$returnable[ $z['id'] ] = $z['max'];
		}

		$check = OrderReturn::validate( $returnable, $wish );

		if ( ! $check['ok'] ) {
			return array( 'ok' => false, 'message' => implode( ' ', $check['errors'] ) );
		}

		$ordered  = OrderPartialService::ordered( $order );
		$snapshot = OrderLineRepository::lines_for_order( $order );
		$records  = self::records( $order );
		$done     = array();
		$name     = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$name     = '' !== $name ? $name : (string) $order->get_billing_company();

		foreach ( $check['lines'] as $line ) {
			$parts = OrderReturn::split( $snapshot, $ordered[ $line['item_id'] ] ?? 0, $line['qty'], $line['item_id'] );

			if ( ! $parts ) {
				return array( 'ok' => false, 'message' => __( 'Zu einer Position gibt es keine Lagerzuordnung. Bitte den Fall unter „Reklamationen“ von Hand anlegen.', 'lindenweg16' ) );
			}

			foreach ( $parts as $part ) {
				$fall = self::fall( $order, $part, $line['befund'], $grund, $note, $name );

				if ( '' !== $fall['error'] ) {
					return array( 'ok' => false, 'message' => $fall['error'] . ( $done ? ' ' . __( 'Bereits erfasste Zeilen bleiben gebucht.', 'lindenweg16' ) : '' ) );
				}

				$done[] = $fall['nummer'];
			}

			$records[] = array(
				'item_id' => (int) $line['item_id'],
				'qty'     => (float) $line['qty'],
				'befund'  => $line['befund'],
				'nummer'  => implode( ', ', $done ),
				'text'    => ( OrderReturn::befunde()[ $line['befund'] ] ?? '' ),
				'at'      => gmdate( 'Y-m-d H:i:s' ),
			);
			$order->update_meta_data( self::META, $records );
			$order->save();
		}

		$order->add_order_note( sprintf( /* translators: %s: Fallnummern. */ __( 'Retoure erfasst: %s. Gutschrift im Fall festlegen.', 'lindenweg16' ), implode( ', ', $done ) ) );

		return array(
			'ok'      => true,
			'message' => sprintf( /* translators: %s: Fallnummern. */ __( 'Retoure gebucht (%s). Die Gutschrift legst du im Fall unter „Reklamationen“ fest.', 'lindenweg16' ), implode( ', ', $done ) ),
		);
	}

	/**
	 * Einen Fall anlegen und die Ware dort einbuchen.
	 *
	 * @param \WC_Order $order  Auftrag.
	 * @param array     $part   {article_id, color, qty}.
	 * @param string    $befund lager oder ausschuss.
	 * @param string    $grund  Grund.
	 * @param string    $note   Anmerkung.
	 * @param string    $name   Kunde.
	 * @return array {nummer, error}
	 */
	protected static function fall( $order, array $part, $befund, $grund, $note, $name ) {
		$create = self::request(
			array(
				'customer'    => '' !== $name ? $name : __( 'Kunde', 'lindenweg16' ),
				'email'       => (string) $order->get_billing_email(),
				'reason'      => $grund,
				'qty'         => $part['qty'],
				'article_id'  => $part['article_id'],
				'color'       => $part['color'],
				'wc_order_id' => (int) $order->get_id(),
				'description' => $note,
			)
		);
		$made   = Reklamationen::create( $create );
		$data   = $made->get_data();

		if ( empty( $data['ok'] ) || empty( $data['id'] ) ) {
			return array( 'nummer' => '', 'error' => isset( $data['message'] ) ? (string) $data['message'] : __( 'Der Fall ließ sich nicht anlegen.', 'lindenweg16' ) );
		}

		$recv = self::request(
			array(
				( OrderReturn::LAGER === $befund ? 'restock' : 'scrap' ) => $part['qty'],
				'note'               => OrderReturn::befunde()[ $befund ] ?? '',
			)
		);
		$recv->set_param( 'id', (int) $data['id'] );
		$got = Reklamationen::receive( $recv );
		$res = $got->get_data();

		if ( empty( $res['ok'] ) ) {
			return array( 'nummer' => '', 'error' => isset( $res['message'] ) ? (string) $res['message'] : __( 'Die Ware ließ sich nicht einbuchen.', 'lindenweg16' ) );
		}

		return array( 'nummer' => preg_match( '/Fall (\S+) angelegt/', (string) ( $data['message'] ?? '' ), $m ) ? $m[1] : '#' . (int) $data['id'], 'error' => '' );
	}

	/**
	 * Interne Anfrage mit JSON-Inhalt.
	 *
	 * @param array $body Inhalt.
	 * @return WP_REST_Request
	 */
	protected static function request( array $body ) {
		$request = new WP_REST_Request( 'POST' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		return $request;
	}
}
