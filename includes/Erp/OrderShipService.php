<?php
/**
 * Versand eines Auftrags: vorbereiten, abgleichen, als versendet markieren (Etappe 1b).
 *
 * Etikettendruck ist nicht Teil davon: Nach dem Label läuft `PrintQueueService`
 * unverändert über den Drucker `a4`.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\Settings;
use Lindenweg16\Modules\Betrieb\Dhl\DhlClient;
use Lindenweg16\Modules\Betrieb\Dhl\DhlLabelRepository;
use Lindenweg16\Modules\Betrieb\Dhl\DhlProduct;
use Lindenweg16\Modules\Betrieb\Dhl\DhlShipping;
use Lindenweg16\Modules\Betrieb\Dhl\Versandmail;
use Lindenweg16\Modules\Betrieb\OrderFlowRepository;

/**
 * Schritte nach der Kommissionierung.
 */
class OrderShipService {

	/**
	 * Vorbelegung für „Versand vorbereiten“ (gespeicherte Wahl gewinnt).
	 *
	 * @param \WC_Order $order Auftrag.
	 * @return array {versandart, karton, gewicht_g, produkte, kartons}
	 */
	public static function vorschlag( $order ) {
		$flow     = OrderFlowRepository::get( (int) $order->get_id() );
		$land     = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
		$zuschlag = (float) Settings::get( 'dhl_versand_verpackung_g', 150 );
		$inhalt   = max( 0.0, DhlShipping::weight_g( $order ) - $zuschlag );
		// Nach Teillieferungen wiegt das Paket nur noch den Rest.
		$inhalt   = max( 0.0, $inhalt - (float) OrderPartial::weight( OrderPartialService::records( $order ) ) );
		$kartons  = Versandwahl::kartons( (string) Settings::get( 'versand_kartons', '' ) );
		$karton   = '' !== (string) $flow['karton']
			? Versandwahl::karton_nach_name( $kartons, $flow['karton'] )
			: Versandwahl::karton( $kartons, $inhalt );
		$art      = '' !== (string) $flow['versandart'] ? (string) $flow['versandart'] : Versandwahl::versandart( $land, (string) Settings::get( 'versand_land_standard', '' ) );

		if ( '' === $art ) {
			$art = DhlProduct::for_destination( $land, $inhalt + $zuschlag, 1 === (int) Settings::get( 'dhl_versand_warenpost', 0 ) );
		}

		return array(
			'versandart' => $art,
			'karton'     => $karton ? $karton['name'] : '',
			'gewicht_g'  => (int) round( (int) $flow['gewicht_g'] > 0 ? (int) $flow['gewicht_g'] : Versandwahl::gewicht( $inhalt, $karton, $zuschlag ) ),
			'produkte'   => DhlProduct::all(),
			'kartons'    => array_column( $kartons, 'name' ),
		);
	}

	/**
	 * Wahl speichern, Label erzeugen und ablegen.
	 *
	 * @param \WC_Order $order   Auftrag.
	 * @param array     $wahl    versandart, karton, gewicht_g.
	 * @param int       $user_id Person.
	 * @return array {ok, message}
	 */
	public static function vorbereiten( $order, array $wahl, $user_id ) {
		$id = (int) $order->get_id();

		$state = OrderFlowService::one( $order )['state'];
		if ( OrderFlow::LABEL_UNKLAR === $state ) {
			return array( 'ok' => false, 'message' => __( 'Die letzte Label-Anfrage ist unklar ausgegangen. Erst mit der DHL abgleichen, sonst entsteht womöglich ein zweites Label.', 'lindenweg16' ) );
		}
		if ( ! in_array( $state, array( OrderFlow::VERSANDBEREIT, OrderFlow::LABEL_FEHLER ), true ) ) {
			return array( 'ok' => false, 'message' => __( 'Für diesen Auftrag kann jetzt kein Label erzeugt werden.', 'lindenweg16' ) );
		}

		$vorschlag = self::vorschlag( $order );
		$art       = isset( $wahl['versandart'] ) && isset( $vorschlag['produkte'][ $wahl['versandart'] ] ) ? (string) $wahl['versandart'] : $vorschlag['versandart'];
		$kartons   = Versandwahl::kartons( (string) Settings::get( 'versand_kartons', '' ) );
		$karton    = Versandwahl::karton_nach_name( $kartons, isset( $wahl['karton'] ) ? $wahl['karton'] : $vorschlag['karton'] );
		$gewicht   = isset( $wahl['gewicht_g'] ) && (int) $wahl['gewicht_g'] > 0 ? (int) $wahl['gewicht_g'] : (int) $vorschlag['gewicht_g'];

		OrderFlowRepository::update(
			$id,
			array(
				'versandart' => $art,
				'karton'     => $karton ? $karton['name'] : '',
				'gewicht_g'  => $gewicht,
			)
		);

		$wunsch = array( 'product' => $art, 'weight_g' => $gewicht );

		// Gab es schon Teillieferungen, ist dies das weitere Label für den Rest.
		if ( OrderPartialService::records( $order ) && DhlLabelRepository::for_order( $id ) ) {
			$wunsch['weiteres'] = true;
		}

		if ( $karton ) {
			$wunsch['dim'] = array( 'l' => $karton['l'], 'b' => $karton['b'], 'h' => $karton['h'] );
		}

		$ergebnis = DhlShipping::create_label( $id, $wunsch );
		$wirkung  = Versandwahl::label_wirkung( $ergebnis );

		if ( null !== $wirkung['label_fehler'] ) {
			OrderFlowRepository::update( $id, array( 'label_fehler' => $wirkung['label_fehler'] ) );
		}

		AuditLog::record( 'erp_versand_vorbereitet', 'order', $id, array( 'ok' => ! empty( $ergebnis['ok'] ), 'versandart' => $art, 'user' => (int) $user_id ) );

		return array( 'ok' => ! empty( $ergebnis['ok'] ), 'message' => (string) $ergebnis['message'] );
	}

	/**
	 * Unklaren Versuch bei der DHL über die Referenz abgleichen.
	 *
	 * Gefunden: Sendung übernehmen. Keine Sendung (eindeutige leere Antwort): freigeben.
	 * Sonst bleibt der manuelle Weg („Freigeben“ nach Prüfung im DHL-Portal).
	 *
	 * @param \WC_Order $order Auftrag.
	 * @return array {ok, message}
	 */
	public static function abgleichen( $order ) {
		$id = (int) $order->get_id();

		if ( OrderFlow::LABEL_UNKLAR !== OrderFlowService::one( $order )['state'] ) {
			return array( 'ok' => false, 'message' => __( 'Hier gibt es nichts abzugleichen.', 'lindenweg16' ) );
		}

		$versuche = DhlLabelRepository::open_attempts( $id );
		$zeile    = $versuche ? $versuche[0] : null;

		if ( ! $zeile ) {
			return array( 'ok' => false, 'message' => __( 'Kein offener Versuch gefunden.', 'lindenweg16' ) );
		}

		$antwort = DhlClient::find_by_reference( (string) $zeile->ref_key, (string) Settings::get( 'dhl_versand_profil', 'STANDARD_GRUPPENPROFIL' ) );

		if ( 'gefunden' === $antwort['status'] ) {
			DhlLabelRepository::complete(
				(int) $zeile->id,
				array(
					'shipment_no'    => $antwort['shipment_no'],
					'product'        => (string) $zeile->product,
					'billing_number' => (string) $zeile->billing_number,
					'filename'       => '',
					'weight_g'       => (int) $zeile->weight_g,
				)
			);
			DhlShipping::sync_tracking( $id );
			AuditLog::record( 'dhl_abgeglichen_gefunden', 'order', $id, array( 'sendung' => $antwort['shipment_no'] ) );

			return array( 'ok' => true, 'message' => __( 'Die DHL kennt die Sendung. Sie ist übernommen; die Label-Datei bei Bedarf im DHL-Portal holen.', 'lindenweg16' ) );
		}

		if ( 'keine' === $antwort['status'] ) {
			return DhlShipping::release_unclear( (int) $zeile->id );
		}

		return array(
			'ok'      => false,
			'message' => __( 'Die DHL hat nicht eindeutig geantwortet. Im DHL-Portal nach der Referenz suchen; findet sich dort nichts, „Freigeben“ wählen.', 'lindenweg16' ),
		);
	}

	/**
	 * Als versendet markieren: Person, Zeitpunkt, Tracking; Abschluss, Rechnung und Tracking-Mail wie bisher.
	 *
	 * Ein Label allein schließt nichts ab – erst dieser Schritt.
	 *
	 * @param \WC_Order $order   Auftrag.
	 * @param int       $user_id Person.
	 * @return array {ok, message}
	 */
	public static function versendet( $order, $user_id ) {
		$id = (int) $order->get_id();

		$state = OrderFlowService::one( $order )['state'];

		// Doppelklick oder zweites Gerät: schon gemeldet ist kein Fehler.
		if ( OrderFlow::VERSENDET === $state ) {
			return array( 'ok' => true, 'message' => __( 'Schon als versendet gemeldet.', 'lindenweg16' ) );
		}

		if ( OrderFlow::WARTET_UEBERGABE !== $state ) {
			return array( 'ok' => false, 'message' => __( 'Der Auftrag ist noch nicht übergabebereit (Label oder „Gepackt“ fehlt).', 'lindenweg16' ) );
		}

		$ergebnis = Screens::mark_shipped( $id );

		if ( empty( $ergebnis['ok'] ) ) {
			return $ergebnis;
		}

		$order = wc_get_order( $id );

		OrderFlowRepository::update(
			$id,
			array(
				'shipped_at' => gmdate( 'Y-m-d H:i:s' ),
				'shipped_by' => (int) $user_id,
				'tracking'   => substr( implode( ', ', Versandmail::fuer_bestellung( $order ) ), 0, 250 ),
			)
		);

		return $ergebnis;
	}
}
