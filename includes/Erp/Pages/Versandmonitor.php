<?php
/**
 * Versandmonitor im ERP: erzeugte DHL-Labels, Trackingstatus aus dem Cache und
 * Auffälligkeiten, je Sendung zusammengeführt (Liste links, Verlauf rechts).
 *
 * Nur Anzeige. Die Daten und Regeln kommen unverändert aus
 * `Modules\Betrieb\ShippingMonitor` (wie die alte Seite ShippingMonitorPage);
 * hier wird nur zu einer Liste je Sendung zusammengesetzt. Die Zusammenführung
 * ist als reine Methode `merge()` getestet (tests/ErpVersandmonitorTest.php).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Settings;
use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Betrieb\ShippingMonitor;
use Lindenweg16\Modules\Production\DhlTracking;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Route und Zusammenführung des Versandmonitors.
 */
class Versandmonitor {

	/**
	 * Route anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/versandmonitor',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'overview' ),
				'permission_callback' => $api->needs( array( 'verkauf.versandmonitor' ) ),
			)
		);
	}

	/**
	 * Alles für die Seite.
	 *
	 * @param WP_REST_Request $request Anfrage (ohne Parameter).
	 * @return WP_REST_Response
	 */
	public static function overview( WP_REST_Request $request ) {
		unset( $request );

		$data      = ShippingMonitor::load();
		$anomalies = ShippingMonitor::anomalies( $data['labels'], $data['tracking'], $data['shipments'] );
		$latest    = ShippingMonitor::latest_fetch( $data['tracking'] );

		return new WP_REST_Response(
			array(
				'latest'     => self::dt( $latest ),
				'kpi'        => ShippingMonitor::kpis( $data['labels'], $anomalies ),
				'anomalies'  => array_map( array( __CLASS__, 'anomaly' ), $anomalies ),
				'items'      => self::with_refresh( self::merge( $data['labels'], $data['tracking'], $anomalies ) ),
				'shiptastic' => (bool) $data['shiptastic'],
				'shipments'  => array_map( array( __CLASS__, 'shipment' ), (array) $data['shipments'] ),
			)
		);
	}

	/**
	 * Labels, Tracking-Cache und Auffälligkeiten je Sendungsnummer zusammenführen.
	 *
	 * Erst alle Labels (neueste zuerst, wie geliefert), danach Sendungen, die nur
	 * im Tracking-Cache stehen. Jede Auffälligkeit hängt an der Sendung, deren
	 * Nummer in `referenz` steht.
	 *
	 * @param array[] $labels    Labelzeilen aus ShippingMonitor::labels().
	 * @param array[] $tracking  Zeilen aus ShippingMonitor::tracking().
	 * @param array[] $anomalies Auffälligkeiten aus ShippingMonitor::anomalies().
	 * @return array[]
	 */
	public static function merge( array $labels, array $tracking, array $anomalies ) {
		$by_no = array();
		foreach ( $tracking as $t ) {
			$by_no[ trim( (string) $t['tracking_nummer'] ) ] = $t;
		}

		$notes = array();
		foreach ( $anomalies as $a ) {
			$notes[ trim( (string) $a['referenz'] ) ][] = (string) $a['text'];
		}

		$items = array();
		$seen  = array();

		foreach ( $labels as $l ) {
			$no    = trim( (string) $l['shipment_no'] );
			$t     = isset( $by_no[ $no ] ) ? $by_no[ $no ] : null;
			$aktiv = ShippingMonitor::is_active( $l );

			$seen[ $no ] = true;
			$items[]     = array(
				'key'      => 'l' . (int) $l['id'],
				'order_id' => (int) $l['order_id'],
				'nummer'   => $no,
				'aktiv'    => $aktiv,
				'status'   => self::status( isset( $l['sendungsstatus'] ) ? $l['sendungsstatus'] : '', isset( $l['sendungsstatus_code'] ) ? $l['sendungsstatus_code'] : '' ),
				'abruf'    => self::dt( isset( $l['letzter_abruf'] ) ? $l['letzter_abruf'] : '' ),
				'eta'      => $t && $t['voraussichtliches_lieferdatum'] ? self::dt( $t['voraussichtliches_lieferdatum'], 'd.m.Y' ) : '',
				'label'    => array(
					'id'        => (int) $l['id'],
					'gewicht_g' => (int) $l['weight_g'],
					'kosten'    => isset( $l['kosten_netto'] ) && '' !== $l['kosten_netto'] && null !== $l['kosten_netto'] ? (float) $l['kosten_netto'] : null,
					'erstellt'  => self::dt( $l['erstellt_am'] ),
					'storniert' => self::dt( $l['storniert_am'] ),
				),
				'events'   => $t ? self::events( $t['events'] ) : null,
				'hinweise' => isset( $notes[ $no ] ) ? $notes[ $no ] : array(),
			);
		}

		foreach ( $tracking as $t ) {
			$no = trim( (string) $t['tracking_nummer'] );
			if ( isset( $seen[ $no ] ) ) {
				continue;
			}

			$items[] = array(
				'key'      => 't' . $no,
				'order_id' => (int) $t['order_id'],
				'nummer'   => $no,
				'aktiv'    => null,
				'status'   => self::status( $t['aktueller_status'], isset( $t['status_code'] ) ? $t['status_code'] : '' ),
				'abruf'    => self::dt( $t['letzter_abruf'] ),
				'eta'      => $t['voraussichtliches_lieferdatum'] ? self::dt( $t['voraussichtliches_lieferdatum'], 'd.m.Y' ) : '',
				'label'    => null,
				'events'   => self::events( $t['events'] ),
				'hinweise' => isset( $notes[ $no ] ) ? $notes[ $no ] : array(),
			);
		}

		return $items;
	}

	/**
	 * Link „Status jetzt abrufen“ je Sendung – nur mit Produktionsrecht und hinterlegtem DHL-Schlüssel
	 * (wie auf der alten Seite). Der Abruf selbst läuft über denselben admin-post-Handler mit Nonce.
	 *
	 * @param array[] $items Einträge aus merge().
	 * @return array[]
	 */
	protected static function with_refresh( array $items ) {
		$can = current_user_can( 'lw16_mod_produktion' ) && '' !== (string) Settings::get( 'dhl_tracking_api_key', '' );

		foreach ( $items as $k => $item ) {
			$items[ $k ]['refresh'] = '';

			if ( ! $can || null === $item['events'] || ! $item['order_id'] ) {
				continue;
			}

			$url = add_query_arg(
				array(
					'action'   => 'lw16_refresh_tracking',
					'order_id' => (int) $item['order_id'],
					'nummer'   => rawurlencode( (string) $item['nummer'] ),
					'zurueck'  => 'versandmonitor',
					// Wie wp_nonce_url(), aber ohne „&#038;“ im Link (Link geht als JSON ans JS).
					'_wpnonce' => wp_create_nonce( 'lw16_refresh_tracking_' . (int) $item['order_id'] ),
				),
				admin_url( 'admin-post.php' )
			);

			$items[ $k ]['refresh'] = $url;
		}

		return $items;
	}

	/**
	 * Status im Klartext. `fehler`: der Abruf selbst ist gescheitert, `leer`: kein Status im Cache.
	 *
	 * @param mixed $status Status.
	 * @param mixed $code   Statusklasse der DHL.
	 * @return array {text, kuerzel, fehler, leer}
	 */
	public static function status( $status, $code ) {
		$status = trim( (string) $status );

		if ( '' === $status ) {
			return array( 'text' => '', 'kuerzel' => '', 'fehler' => false, 'leer' => true );
		}

		if ( ShippingMonitor::is_error_status( $status ) ) {
			return array( 'text' => $status, 'kuerzel' => '', 'fehler' => true, 'leer' => false );
		}

		$l = DhlTracking::status_label( $status, (string) $code );

		return array( 'text' => (string) $l['text'], 'kuerzel' => (string) $l['kuerzel'], 'fehler' => false, 'leer' => false );
	}

	/**
	 * Ereignisverlauf einer Sendung.
	 *
	 * @param mixed $json Gespeicherte Ereignisse.
	 * @return array {ok, list: [{zeit, status, ort}]}
	 */
	protected static function events( $json ) {
		$parsed = ShippingMonitor::parse_events( $json );
		$list   = array();

		foreach ( $parsed['events'] as $ev ) {
			$ts     = '' !== $ev['zeitstempel'] ? strtotime( $ev['zeitstempel'] ) : false;
			$status = '' !== $ev['status'] ? DhlTracking::status_label( $ev['status'], $ev['code'] ) : null;
			$list[] = array(
				'zeit'   => false === $ts ? ( '' !== $ev['zeitstempel'] ? $ev['zeitstempel'] : '' ) : ( function_exists( 'wp_date' ) ? wp_date( 'd.m.Y H:i', $ts ) : gmdate( 'd.m.Y H:i', $ts ) ),
				'status' => $status ? $status['text'] . ( '' !== $status['kuerzel'] ? ' (' . $status['kuerzel'] . ')' : '' ) : '',
				'ort'    => $ev['ort'],
			);
		}

		return array( 'ok' => (bool) $parsed['ok'], 'list' => $list );
	}

	/**
	 * Auffälligkeit für die Anzeige.
	 *
	 * @param array $a Zeile aus ShippingMonitor::anomalies().
	 * @return array
	 */
	public static function anomaly( array $a ) {
		return array( 'order_id' => (int) $a['order_id'], 'nummer' => (string) $a['referenz'], 'text' => (string) $a['text'] );
	}

	/**
	 * Shiptastic-Sendung für die Anzeige.
	 *
	 * @param array $s Zeile aus ShippingMonitor::shipments().
	 * @return array
	 */
	public static function shipment( array $s ) {
		$status = (string) $s['bestellstatus'];

		return array(
			'id'       => (int) $s['shipment_id'],
			'order_id' => (int) $s['shipment_order_id'],
			'bestell'  => '' === $status ? __( 'Bestellung nicht gefunden', 'lindenweg16' ) : ( function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $status ) : $status ),
			'status'   => (string) $s['shipment_status'],
			'art'      => (string) $s['shipment_type'],
			'nummer'   => (string) $s['shipment_tracking_id'],
			'dienst'   => (string) $s['shipment_shipping_provider'],
			'land'     => (string) $s['shipment_country'],
			'angelegt' => self::dt( $s['shipment_date_created'] ),
			'versendet' => self::dt( $s['shipment_date_sent'] ),
		);
	}

	/**
	 * Datum aus der Datenbank in Ortszeit; leer bei „nie“.
	 *
	 * @param mixed  $value  MySQL-Zeitpunkt.
	 * @param string $format Format.
	 * @return string
	 */
	protected static function dt( $value, $format = 'd.m.Y H:i' ) {
		$value = (string) $value;

		if ( '' === $value || 0 === strpos( $value, '0000-00-00' ) ) {
			return '';
		}

		return function_exists( 'mysql2date' ) ? mysql2date( $format, $value ) : gmdate( $format, (int) strtotime( $value ) );
	}
}
