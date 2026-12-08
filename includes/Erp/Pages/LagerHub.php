<?php
/**
 * ERP-Seite „Lager-Hub“: Picklisten, Sammellisten, Einstellungen.
 *
 * Schnittstelle für die native Oberfläche (assets/erp/pages/lagerhub.js).
 * Die Fachlogik steht in Modules\Lager; hier nur Rechte, Eingaben, Antworten.
 * Die Routen melden sich nur an, wenn die Anfrage wirklich dieser Seite
 * gilt – andere REST-Aufrufe (Kasse, Warenkorb) bleiben unberührt.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\Access;
use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Lager\Admin\OrderBox;
use Lindenweg16\Modules\Lager\Einstellungen;
use Lindenweg16\Modules\Lager\Picklisten;
use Lindenweg16\Modules\Lager\Regeln;
use Lindenweg16\Modules\Lager\Schema;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Routen der Seite Lager-Hub.
 */
class LagerHub {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api ERP-Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( (string) $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' !== $uri && false === strpos( $uri, '/erp/lagerhub' ) ) {
			return;
		}

		$needs = $api->needs( array( 'lager.hub' ) );

		register_rest_route( RestApi::NAMESPACE_V1, '/erp/lagerhub', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'get' ), 'permission_callback' => $needs ) );
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/lagerhub/liste/(?P<id>\d+)', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'liste' ), 'permission_callback' => $needs ) );
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/lagerhub/liste/(?P<id>\d+)/aufkleber', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'aufkleber' ), 'permission_callback' => $needs ) );
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/lagerhub/sammel', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'sammel' ), 'permission_callback' => $needs ) );
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/lagerhub/nachholen', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'nachholen' ), 'permission_callback' => $needs ) );
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/lagerhub/einstellungen', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'speichern' ), 'permission_callback' => $needs ) );
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/lagerhub/zugang', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'zugang' ), 'permission_callback' => $needs ) );
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/lagerhub/rueckbau', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rueckbau' ), 'permission_callback' => $needs ) );
	}

	/**
	 * Fehler mit Text.
	 *
	 * @param string $msg    Text.
	 * @param int    $status Status.
	 * @return WP_REST_Response
	 */
	protected static function fail( $msg, $status = 422 ) {
		return new WP_REST_Response( array( 'ok' => false, 'message' => $msg ), $status );
	}

	/**
	 * Darf einrichten?
	 *
	 * @return bool
	 */
	protected static function darf_einrichten() {
		return Access::can( 'lager.hub.einstellungen' );
	}

	/**
	 * Bestellstatus ohne „wc-“.
	 *
	 * @return array slug => Name
	 */
	protected static function statuses() {
		$out = array();
		foreach ( function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array() as $slug => $name ) {
			$out[ preg_replace( '/^wc-/', '', $slug ) ] = $name;
		}
		return $out;
	}

	/**
	 * Druck-Link einer Liste (admin-post, mit Nonce).
	 *
	 * @param int $id Liste.
	 * @return string
	 */
	protected static function druck_url( $id ) {
		return \Lindenweg16\Erp\Shell::nonce_url( admin_url( 'admin-post.php?action=lw16_lager_druck&id=' . (int) $id ), 'lw16_lager_druck' . (int) $id );
	}

	/**
	 * GET: Übersicht, Einstellungen, offene Bestellungen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function get( WP_REST_Request $request ) {
		global $wpdb;

		$installiert = Schema::installed();
		$status      = Regeln::status_intern( (string) $request->get_param( 'status' ) );
		$listen      = $installiert ? Picklisten::uebersicht( $status ) : array();

		foreach ( $listen as &$l ) {
			$l['druck_url'] = self::druck_url( $l['id'] );
		}
		unset( $l );

		// Bestellungen in den Auslöser-Status – Kandidaten für Sammellisten.
		$bestellungen = array();
		if ( $installiert && function_exists( 'wc_get_orders' ) && Einstellungen::get( 'ausloeser' ) ) {
			$orders = wc_get_orders(
				array(
					'status'  => (array) Einstellungen::get( 'ausloeser' ),
					'limit'   => 100,
					'orderby' => 'date',
					'order'   => 'ASC',
				)
			);
			$ids    = array();
			foreach ( $orders as $o ) {
				$ids[] = (int) $o->get_id();
			}
			$auf = array();
			if ( $ids ) {
				$t    = Picklisten::t();
				$rows = (array) $wpdb->get_results( "SELECT o.wc_order_id, l.id, l.status, l.typ FROM {$t['o']} o JOIN {$t['l']} l ON l.id = o.picklist_id WHERE l.status <> 'storniert' AND o.wc_order_id IN (" . implode( ',', $ids ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( $rows as $r ) {
					$auf[ (int) $r['wc_order_id'] ] = array(
						'id'     => (int) $r['id'],
						'status' => Regeln::status_api( $r['status'] ),
						'typ'    => (string) $r['typ'],
					);
				}
			}
			foreach ( $orders as $o ) {
				$id             = (int) $o->get_id();
				$bestellungen[] = array(
					'id'     => $id,
					'nummer' => (string) $o->get_order_number(),
					'name'   => trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ),
					'datum'  => $o->get_date_created() ? $o->get_date_created()->date( 'd.m.Y H:i' ) : '',
					'liste'  => isset( $auf[ $id ] ) ? $auf[ $id ] : null,
				);
			}
		}

		$kontakt = (int) get_option( Einstellungen::OPTION_KONTAKT, 0 );
		$sync    = $installiert ? $wpdb->get_var( "SELECT MAX(verarbeitet) FROM {$wpdb->prefix}lw16_lager_buchung" ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return new WP_REST_Response(
			array(
				'installiert'    => $installiert,
				'einstellungen'  => Einstellungen::all(),
				'darf_einrichten' => self::darf_einrichten(),
				'statuses'       => self::statuses(),
				'typen'          => array(
					'fertig'   => __( 'Fertigprodukte (verkaufbar)', 'lindenweg16' ),
					'halbzeug' => __( 'Halbzeuge und Module (nicht einzeln verkaufbar)', 'lindenweg16' ),
				),
				'arten'          => array(
					'zugang'    => __( 'Zugang (Einräumen) – Vorsicht: Druck und Wareneingang buchen schon zu', 'lindenweg16' ),
					'entnahme'  => __( 'Entnahme ohne Bestellung (Muster, Ausschuss)', 'lindenweg16' ),
					'inventur'  => __( 'Inventur (Zähldifferenz)', 'lindenweg16' ),
					'korrektur' => __( 'Korrektur', 'lindenweg16' ),
				),
				'letzter_kontakt' => $kontakt ? $kontakt : null,
				'letzter_sync'    => $sync ? strtotime( $sync . ' UTC' ) : null,
				'listen'         => $listen,
				'bestellungen'   => $bestellungen,
				'api_basis'      => rest_url( 'lw16/v1/lager/' ),
				'jetzt'          => time(),
			)
		);
	}

	/**
	 * GET: eine Liste mit Positionen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function liste( WP_REST_Request $request ) {
		$list = Picklisten::finden( (int) $request['id'] );
		if ( ! $list ) {
			return self::fail( __( 'Diese Pickliste gibt es nicht.', 'lindenweg16' ), 404 );
		}

		$out                 = Picklisten::ausgeben( array( $list ) );
		$out[0]['hub_link']  = Einstellungen::hub_link( 'picken/' . (int) $list['id'] );
		$out[0]['druck_url'] = self::druck_url( (int) $list['id'] );
		$out[0]['hinweis_text'] = '' !== $out[0]['hinweis'] ? OrderBox::hinweis_text( $out[0]['hinweis'] ) : '';

		return new WP_REST_Response( $out[0] );
	}

	/**
	 * POST: Sammelliste aus markierten Bestellungen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function sammel( WP_REST_Request $request ) {
		if ( ! Einstellungen::aktiv() ) {
			return self::fail( __( 'Das Modul Lager-Hub ist ausgeschaltet.', 'lindenweg16' ) );
		}

		$r = Picklisten::sammel_anlegen( (array) $request->get_param( 'bestellungen' ) );

		return $r['ok'] ? new WP_REST_Response( $r ) : self::fail( $r['message'] );
	}

	/**
	 * POST: Listen für Bestellungen nachholen, die schon vor dem Einschalten
	 * im Auslöser-Status standen.
	 *
	 * @return WP_REST_Response
	 */
	public static function nachholen() {
		if ( ! Einstellungen::aktiv() || ! function_exists( 'wc_get_orders' ) ) {
			return self::fail( __( 'Das Modul Lager-Hub ist ausgeschaltet.', 'lindenweg16' ) );
		}

		$ids = wc_get_orders(
			array(
				'status' => (array) Einstellungen::get( 'ausloeser' ),
				'limit'  => 200,
				'return' => 'ids',
			)
		);

		$neu = 0;
		foreach ( (array) $ids as $id ) {
			if ( ! Picklisten::fuer_bestellung( (int) $id ) && Picklisten::sicherstellen( (int) $id ) ) {
				$neu++;
			}
		}

		return new WP_REST_Response(
			array(
				'ok'      => true,
				/* translators: %d: Anzahl. */
				'message' => sprintf( __( '%d Picklisten angelegt.', 'lindenweg16' ), $neu ),
			)
		);
	}

	/**
	 * POST: Karton-Aufkleber einer Liste (nach-)drucken.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function aufkleber( WP_REST_Request $request ) {
		if ( ! Picklisten::finden( (int) $request['id'] ) ) {
			return self::fail( __( 'Diese Pickliste gibt es nicht.', 'lindenweg16' ), 404 );
		}

		$r = \Lindenweg16\Modules\Lager\Aufkleber::drucken( (int) $request['id'] );

		return $r['ok'] ? new WP_REST_Response( $r ) : self::fail( $r['message'] );
	}

	/**
	 * POST: Einstellungen speichern.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function speichern( WP_REST_Request $request ) {
		if ( ! self::darf_einrichten() ) {
			return self::fail( __( 'Dafür fehlt dir das Recht „Lager-Hub einrichten“.', 'lindenweg16' ), 403 );
		}

		$in = (array) $request->get_json_params();

		$einschalten = ! empty( $in['aktiv'] ) && ! Einstellungen::aktiv();
		if ( ! empty( $in['aktiv'] ) && ! Schema::installed() ) {
			Schema::install();
		}

		$werte = Einstellungen::save(
			array(
				'aktiv'         => ! empty( $in['aktiv'] ),
				'hub_url'       => isset( $in['hub_url'] ) ? (string) $in['hub_url'] : '',
				'ausloeser'     => isset( $in['ausloeser'] ) ? (array) $in['ausloeser'] : array(),
				'typen'         => isset( $in['typen'] ) ? (array) $in['typen'] : array(),
				'bestand_arten' => isset( $in['bestand_arten'] ) ? (array) $in['bestand_arten'] : array(),
				'aufkleber_auto' => ! empty( $in['aufkleber_auto'] ),
			),
			array_keys( self::statuses() )
		);

		// Solange das Modul aus war, wurden keine Änderungsmarken geschrieben.
		if ( $einschalten ) {
			\Lindenweg16\Modules\Lager\Artikel::alle_markieren();
		}

		return new WP_REST_Response(
			array(
				'ok'            => true,
				'message'       => __( 'Gespeichert.', 'lindenweg16' ),
				'einstellungen' => $werte,
			)
		);
	}

	/**
	 * POST: Hub-Benutzer anlegen und Anwendungspasswort ausstellen.
	 *
	 * @return WP_REST_Response
	 */
	public static function zugang() {
		if ( ! self::darf_einrichten() ) {
			return self::fail( __( 'Dafür fehlt dir das Recht „Lager-Hub einrichten“.', 'lindenweg16' ), 403 );
		}

		$r = Einstellungen::zugang_anlegen();

		return $r['ok'] ? new WP_REST_Response( $r ) : self::fail( $r['message'] );
	}

	/**
	 * POST: Rückbau (nur bei ausgeschaltetem Modul, mit Bestätigung).
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function rueckbau( WP_REST_Request $request ) {
		if ( ! self::darf_einrichten() ) {
			return self::fail( __( 'Dafür fehlt dir das Recht „Lager-Hub einrichten“.', 'lindenweg16' ), 403 );
		}
		if ( Einstellungen::aktiv() ) {
			return self::fail( __( 'Erst das Modul ausschalten und speichern, dann zurückbauen.', 'lindenweg16' ) );
		}
		if ( 'RUECKBAU' !== (string) $request->get_param( 'bestaetigung' ) ) {
			return self::fail( __( 'Zur Bestätigung bitte RUECKBAU eintippen.', 'lindenweg16' ) );
		}

		$weg = Schema::rueckbau();
		Einstellungen::reset();

		return new WP_REST_Response(
			array(
				'ok'      => true,
				/* translators: %d: Anzahl. */
				'message' => sprintf( __( 'Zurückgebaut: %d Tabellen bzw. Spalten entfernt. Beim nächsten Einschalten wird alles neu angelegt.', 'lindenweg16' ), count( $weg ) ),
			)
		);
	}
}
