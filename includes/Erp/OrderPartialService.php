<?php
/**
 * Teillieferung (E5) am Auftrag: Auswahl, zweites Label, Lagerabgang nur für das Versendete.
 *
 * Reine Regeln stehen in OrderPartial. Hier die Anbindung: Teilsendungen liegen als
 * Meta am Auftrag; der Rest bleibt reserviert und offen (die Reservierung und die
 * Pickliste rechnen das Versendete heraus). Die Rechnung bleibt eine Gesamtrechnung:
 * Sie entsteht, wie bisher, erst beim Abschluss („completed“), und der Auftrag ist
 * erst abgeschlossen, wenn auch der Rest versendet ist. Deshalb gibt es keine
 * Doppelrechnung.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\Lock;
use Lindenweg16\Modules\Betrieb\Dhl\DhlLabelRepository;
use Lindenweg16\Modules\Betrieb\Dhl\DhlShipping;
use Lindenweg16\Modules\Betrieb\OrderAllocation;
use Lindenweg16\Modules\Betrieb\OrderLineRepository;
use Lindenweg16\Modules\Betrieb\WooIntegration;

/**
 * Teilversand am Auftrag.
 */
class OrderPartialService {

	const META = '_lw16_teilsendungen';

	/**
	 * Teilsendungen eines Auftrags.
	 *
	 * @param \WC_Order|null $order Auftrag.
	 * @return array
	 */
	public static function records( $order ) {
		if ( ! $order || ! method_exists( $order, 'get_meta' ) ) {
			return array();
		}

		$raw = $order->get_meta( self::META );

		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}

		return is_array( $raw ) ? array_values( $raw ) : array();
	}

	/**
	 * Bestellte Menge je Auftragsposition.
	 *
	 * @param \WC_Order $order Auftrag.
	 * @return array Position => Menge.
	 */
	public static function ordered( $order ) {
		$out = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			$out[ (int) $item_id ] = (float) $item->get_quantity();
		}

		return $out;
	}

	/**
	 * Angaben für die Akte: Zeilen zur Auswahl und bisherige Teilsendungen.
	 *
	 * @param \WC_Order $order Auftrag.
	 * @param string    $state Zustand.
	 * @return array {moeglich, zeilen, sendungen, gewicht_g}
	 */
	public static function akte( $order, $state ) {
		$records   = self::records( $order );
		$remaining = OrderPartial::remaining( self::ordered( $order ), $records );
		$zeilen    = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			$zeilen[] = array(
				'id'       => (int) $item_id,
				'name'     => (string) $item->get_name(),
				'bestellt' => (float) $item->get_quantity(),
				'versendet' => round( (float) $item->get_quantity() - (float) ( $remaining[ (int) $item_id ] ?? 0 ), 3 ),
				'rest'     => (float) ( $remaining[ (int) $item_id ] ?? 0 ),
			);
		}

		$sendungen = array();

		foreach ( $records as $r ) {
			$names = array();

			foreach ( (array) $r['items'] as $item_id => $qty ) {
				$item    = $order->get_item( (int) $item_id );
				$names[] = rtrim( rtrim( number_format( (float) $qty, 3, ',', '' ), '0' ), ',' ) . ' × ' . ( $item ? $item->get_name() : '#' . (int) $item_id );
			}

			$sendungen[] = array(
				'am'       => ! empty( $r['at'] ) ? get_date_from_gmt( (string) $r['at'], 'd.m.Y H:i' ) : '',
				'positionen' => implode( ', ', $names ),
				'sendung'  => (string) ( $r['sendung'] ?? '' ),
				'gewicht_g' => (int) ( $r['weight_g'] ?? 0 ),
			);
		}

		return array(
			'moeglich'  => OrderPartial::may( $state ) && count( $remaining ) > 0,
			'zeilen'    => $zeilen,
			'sendungen' => $sendungen,
			'gewicht_g' => OrderPartial::weight( $records ),
		);
	}

	/**
	 * Teilweise versenden.
	 *
	 * @param \WC_Order $order   Auftrag.
	 * @param array     $wish    Position => Menge.
	 * @param array     $wahl    versandart, karton, gewicht_g (Gewicht dieses Pakets, Pflicht).
	 * @param int       $user_id Person.
	 * @return array {ok, message}
	 */
	public static function versenden( $order, array $wish, array $wahl, $user_id ) {
		$id = (int) $order->get_id();

		if ( ! OrderPartial::may( OrderFlowService::one( $order )['state'] ) ) {
			return array( 'ok' => false, 'message' => __( 'In diesem Zustand lässt sich nicht teilweise versenden (nur vor dem Kommissionieren).', 'lindenweg16' ) );
		}

		$gewicht = isset( $wahl['gewicht_g'] ) ? (int) $wahl['gewicht_g'] : 0;

		if ( $gewicht <= 0 ) {
			return array( 'ok' => false, 'message' => __( 'Bitte das Gewicht dieses Pakets in Gramm angeben.', 'lindenweg16' ) );
		}

		if ( ! Lock::acquire( 'teilversand_' . $id, 10 ) ) {
			return array( 'ok' => false, 'message' => __( 'Dieser Auftrag wird gerade bearbeitet.', 'lindenweg16' ) );
		}

		try {
			$records = self::records( $order );
			$ordered = self::ordered( $order );
			$check   = OrderPartial::validate( OrderPartial::remaining( $ordered, $records ), $wish );

			if ( ! $check['ok'] ) {
				return array( 'ok' => false, 'message' => implode( ' ', $check['errors'] ) );
			}

			$lines = OrderPartial::lines_for( OrderLineRepository::lines_for_order( $order ), $ordered, $check['items'] );
			$vs    = OrderShipService::vorschlag( $order );
			$art   = isset( $wahl['versandart'] ) && isset( $vs['produkte'][ $wahl['versandart'] ] ) ? (string) $wahl['versandart'] : $vs['versandart'];

			// Erst das Label (kann scheitern), dann der Lagerabgang, zuletzt der Eintrag am Auftrag.
			$ergebnis = DhlShipping::create_label(
				$id,
				array(
					'product'  => $art,
					'weight_g' => $gewicht,
					'weiteres' => (bool) DhlLabelRepository::for_order( $id ),
				)
			);

			if ( empty( $ergebnis['ok'] ) ) {
				return array( 'ok' => false, 'message' => (string) $ergebnis['message'] );
			}

			$label = DhlLabelRepository::for_order( $id );
			$sendung = $label && isset( $label->shipment_no ) ? (string) $label->shipment_no : '';

			if ( ! ( new WooIntegration() )->book_partial( $id, $lines ) ) {
				$order->add_order_note( __( 'Teillieferung: Label erzeugt, aber der Lagerabgang ließ sich nicht buchen. Bitte Bestand prüfen und das Label bei Bedarf stornieren.', 'lindenweg16' ) );

				return array( 'ok' => false, 'message' => __( 'Das Label ist erzeugt, der Lagerabgang ließ sich aber nicht buchen. Es ist nichts als versendet vermerkt – bitte den Bestand prüfen.', 'lindenweg16' ) );
			}

			$records[] = OrderPartial::record( $check['items'], $lines, $gewicht, $sendung, $user_id, gmdate( 'Y-m-d H:i:s' ) );
			$order->update_meta_data( self::META, $records );
			$order->add_order_note( __( 'Teillieferung versendet. Der Rest bleibt reserviert und offen.', 'lindenweg16' ) );
			$order->save();

			AuditLog::record( 'erp_teillieferung', 'order', $id, array( 'positionen' => $check['items'], 'sendung' => $sendung, 'user' => (int) $user_id ) );
			OrderAllocation::refresh();

			return array( 'ok' => true, 'message' => __( 'Teillieferung vermerkt: Label erzeugt, Lagerabgang gebucht. Der Rest bleibt offen.', 'lindenweg16' ) );
		} finally {
			Lock::release( 'teilversand_' . $id );
		}
	}
}
