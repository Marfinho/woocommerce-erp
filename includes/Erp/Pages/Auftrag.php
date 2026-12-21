<?php
/**
 * Arbeitslisten und Aktionen am Auftrag (Übernehmen, Pickliste, Vorziehen, Montage).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\Access;
use Lindenweg16\Erp\OrderFlow;
use Lindenweg16\Erp\OrderFlowService;
use Lindenweg16\Erp\OrderPartialService;
use Lindenweg16\Erp\OrderReturnService;
use Lindenweg16\Erp\OrderShipService;
use Lindenweg16\Erp\OrderShortage;
use Lindenweg16\Erp\RestApi;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Routen.
 */
class Auftrag {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		$versand = $api->needs( array( 'verkauf.versand' ) );
		$ns      = RestApi::NAMESPACE_V1;

		register_rest_route( $ns, '/erp/arbeitslisten', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'listen' ), 'permission_callback' => array( $api, 'can_use' ) ) );
		register_rest_route( $ns, '/erp/auftrag/(?P<id>\d+)/pickliste', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'pickliste' ), 'permission_callback' => $versand ) );

		foreach ( array( 'versand-vorbereiten' => 'versand_vorbereiten', 'abgleichen' => 'abgleichen', 'versendet' => 'versendet' ) as $pfad => $methode ) {
			register_rest_route( $ns, '/erp/auftrag/(?P<id>\d+)/' . $pfad, array( 'methods' => 'POST', 'callback' => array( __CLASS__, $methode ), 'permission_callback' => $versand ) );
		}

		foreach ( array( 'teilversand' => 'teilversand', 'retoure' => 'retoure' ) as $pfad => $methode ) {
			register_rest_route( $ns, '/erp/auftrag/(?P<id>\d+)/' . $pfad, array( 'methods' => 'POST', 'callback' => array( __CLASS__, $methode ), 'permission_callback' => $versand ) );
		}

		foreach ( array( 'uebernehmen', 'freigeben', 'vorziehen', 'montage', 'fehlmenge', 'geklaert' ) as $aktion ) {
			register_rest_route( $ns, '/erp/auftrag/(?P<id>\d+)/' . $aktion, array( 'methods' => 'POST', 'callback' => array( __CLASS__, $aktion ), 'permission_callback' => $versand ) );
		}
	}

	/**
	 * Beide Arbeitslisten: Aufträge und Produktion, ohne Stichprobe.
	 *
	 * @return WP_REST_Response
	 */
	public static function listen() {
		$out = array( 'auftraege' => null, 'produktion' => null, 'zustaende' => array() );

		foreach ( OrderFlow::meta() as $key => $meta ) {
			$out['zustaende'][ $key ] = $meta['label'];
		}

		if ( Access::can( 'verkauf.versand' ) ) {
			$out['auftraege'] = OrderFlowService::worklist_orders();
		}

		if ( Access::can( 'fertigung.workflow' ) ) {
			$out['produktion'] = OrderFlowService::worklist_production();

			try {
				$out['druck_auto'] = \Lindenweg16\Erp\PrinterReadiness::summary();
			} catch ( \Throwable $e ) {
				$out['druck_auto'] = array();
			}
		}

		$resp = new WP_REST_Response( $out );
		$resp->header( 'Cache-Control', 'no-store' );

		return $resp;
	}

	/**
	 * Auftrag laden.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return \WC_Order|\WP_Error
	 */
	protected static function order( WP_REST_Request $request ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $request['id'] ) : null;

		return $order ? $order : new \WP_Error( 'lw16_auftrag_fehlt', __( 'Auftrag nicht gefunden.', 'lindenweg16' ), array( 'status' => 404 ) );
	}

	/**
	 * Antwort aus {ok, message}.
	 *
	 * @param array $res Ergebnis.
	 * @return WP_REST_Response|\WP_Error
	 */
	protected static function answer( array $res ) {
		return $res['ok'] ? rest_ensure_response( $res ) : new \WP_Error( 'lw16_auftrag_konflikt', $res['message'], array( 'status' => 409 ) );
	}

	/**
	 * Pickliste mit Soll, gepickt und Rest.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function pickliste( WP_REST_Request $request ) {
		$order = self::order( $request );

		return is_wp_error( $order ) ? $order : rest_ensure_response( array( 'zeilen' => OrderFlowService::pickliste( $order ) ) );
	}

	/**
	 * Übernehmen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function uebernehmen( WP_REST_Request $request ) {
		$order = self::order( $request );

		return is_wp_error( $order ) ? $order : self::answer( OrderFlowService::claim( $order, get_current_user_id() ) );
	}

	/**
	 * Übernahme zurückgeben.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function freigeben( WP_REST_Request $request ) {
		$order = self::order( $request );

		return is_wp_error( $order ) ? $order : self::answer( OrderFlowService::release( $order, get_current_user_id() ) );
	}

	/**
	 * Vorziehen / einreihen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function vorziehen( WP_REST_Request $request ) {
		$order = self::order( $request );
		$p     = (array) $request->get_json_params();

		return is_wp_error( $order ) ? $order : self::answer( OrderFlowService::pull( $order, ! empty( $p['an'] ) ) );
	}

	/**
	 * Fehlmenge beim Picken melden.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function fehlmenge( WP_REST_Request $request ) {
		$order = self::order( $request );
		$p     = (array) $request->get_json_params();
		$ist   = array();

		foreach ( (array) ( $p['ist'] ?? array() ) as $item => $qty ) {
			$ist[ (int) $item ] = is_numeric( $qty ) ? (float) $qty : -1;
		}

		return is_wp_error( $order ) ? $order : self::answer( OrderShortage::report( $order, $ist, get_current_user_id() ) );
	}

	/**
	 * Klärfall abschließen („Geklärt“, „Zurückgelegt“).
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function geklaert( WP_REST_Request $request ) {
		$order = self::order( $request );

		return is_wp_error( $order ) ? $order : self::answer( OrderFlowService::klaeren_loesen( $order, get_current_user_id() ) );
	}

	/**
	 * Montage/Prüfung.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function montage( WP_REST_Request $request ) {
		$order = self::order( $request );
		$p     = (array) $request->get_json_params();

		return is_wp_error( $order ) ? $order : self::answer( OrderFlowService::montage( $order, sanitize_key( (string) ( $p['aktion'] ?? 'erledigt' ) ), get_current_user_id() ) );
	}

	/**
	 * Versand vorbereiten: Versandart, Karton, Gewicht, Label.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function versand_vorbereiten( WP_REST_Request $request ) {
		$order = self::order( $request );
		$p     = (array) $request->get_json_params();

		return is_wp_error( $order ) ? $order : self::answer(
			OrderShipService::vorbereiten(
				$order,
				array(
					'versandart' => strtoupper( sanitize_text_field( (string) ( $p['versandart'] ?? '' ) ) ),
					'karton'     => sanitize_text_field( (string) ( $p['karton'] ?? '' ) ),
					'gewicht_g'  => (int) ( $p['gewicht_g'] ?? 0 ),
				),
				get_current_user_id()
			)
		);
	}

	/**
	 * Unklares Label bei der DHL abgleichen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function abgleichen( WP_REST_Request $request ) {
		$order = self::order( $request );

		return is_wp_error( $order ) ? $order : self::answer( OrderShipService::abgleichen( $order ) );
	}

	/**
	 * Als versendet markieren.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function versendet( WP_REST_Request $request ) {
		$order = self::order( $request );

		return is_wp_error( $order ) ? $order : self::answer( OrderShipService::versendet( $order, get_current_user_id() ) );
	}

	/**
	 * Teilweise versenden (Ausnahme): Positionen mit Menge, zweites Label, Lagerabgang nur für das Versendete.
	 *
	 * @param WP_REST_Request $request Anfrage {positionen: {id: Menge}, versandart, gewicht_g}.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function teilversand( WP_REST_Request $request ) {
		$order = self::order( $request );
		$p     = (array) $request->get_json_params();
		$wish  = array();

		foreach ( (array) ( $p['positionen'] ?? array() ) as $item => $qty ) {
			$wish[ (int) $item ] = is_scalar( $qty ) ? (string) $qty : '0';
		}

		return is_wp_error( $order ) ? $order : self::answer(
			OrderPartialService::versenden(
				$order,
				$wish,
				array(
					'versandart' => strtoupper( sanitize_text_field( (string) ( $p['versandart'] ?? '' ) ) ),
					'gewicht_g'  => (int) ( $p['gewicht_g'] ?? 0 ),
				),
				get_current_user_id()
			)
		);
	}

	/**
	 * Retoure erfassen: je Position Menge und Prüfergebnis.
	 *
	 * @param WP_REST_Request $request Anfrage {positionen: {id: {qty, befund}}, grund, note}.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function retoure( WP_REST_Request $request ) {
		$order = self::order( $request );
		$p     = (array) $request->get_json_params();
		$wish  = array();

		foreach ( (array) ( $p['positionen'] ?? array() ) as $item => $w ) {
			$w                   = (array) $w;
			$wish[ (int) $item ] = array(
				'qty'    => isset( $w['qty'] ) && is_scalar( $w['qty'] ) ? (string) $w['qty'] : '0',
				'befund' => sanitize_key( (string) ( $w['befund'] ?? '' ) ),
			);
		}

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		return self::answer(
			OrderReturnService::erfassen(
				$order,
				$wish,
				sanitize_key( (string) ( $p['grund'] ?? '' ) ),
				sanitize_textarea_field( (string) ( $p['note'] ?? '' ) ),
				OrderFlowService::one( $order )['state']
			)
		);
	}
}
