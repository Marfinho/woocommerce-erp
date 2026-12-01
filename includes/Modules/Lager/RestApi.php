<?php
/**
 * REST-Schnittstelle zum Lager-Hub: /wp-json/lw16/v1/lager/…
 *
 * Der Hub ruft an, das ERP antwortet – das ERP ruft den Hub nie selbst auf.
 * Die Klasse wird nur geladen, wenn die Anfrage wirklich unter
 * /lw16/v1/lager/ läuft (siehe LagerModule).
 *
 * - GET liefert ETag; If-None-Match mit passendem Stand ergibt 304, ohne
 *   die Daten aufzubauen (eine indizierte Abfrage für den Stand).
 * - Zeitstempel ISO 8601 in UTC, Fehler als {code, message}.
 * - Server-Timing-Kopf mit der Serverzeit des Aufrufs (Messung).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;

/**
 * Routen des Lager-Hubs.
 */
class RestApi {

	const NS = 'lw16/v1';

	/**
	 * Routen anmelden.
	 */
	public function register_routes() {
		$lesen     = array( __CLASS__, 'darf_lesen' );
		$schreiben = array( __CLASS__, 'darf_schreiben' );

		register_rest_route( self::NS, '/lager/status', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'status' ), 'permission_callback' => $lesen ) );
		register_rest_route( self::NS, '/lager/artikel', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'artikel' ), 'permission_callback' => $lesen ) );
		register_rest_route( self::NS, '/lager/picklisten', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'picklisten' ), 'permission_callback' => $lesen ) );
		register_rest_route( self::NS, '/lager/picklisten/(?P<id>\d+)', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'pickliste' ), 'permission_callback' => $lesen ) );
		register_rest_route( self::NS, '/lager/picklisten/(?P<id>\d+)/status', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'pickliste_status' ), 'permission_callback' => $schreiben ) );
		register_rest_route( self::NS, '/lager/sync', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'sync' ), 'permission_callback' => $schreiben ) );
		register_rest_route( self::NS, '/lager/etiketten', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'etiketten' ), 'permission_callback' => $schreiben ) );
	}

	/* ------------------------------------------------------------------
	 * Rechte
	 * ---------------------------------------------------------------- */

	/**
	 * Lesen: Hub oder Administrator des ERP.
	 *
	 * @return bool
	 */
	public static function darf_lesen() {
		return current_user_can( Einstellungen::CAP ) || current_user_can( LW16_CAPABILITY );
	}

	/**
	 * Schreiben: nur der Hub.
	 *
	 * @return bool
	 */
	public static function darf_schreiben() {
		return current_user_can( Einstellungen::CAP );
	}

	/* ------------------------------------------------------------------
	 * Hilfen
	 * ---------------------------------------------------------------- */

	/**
	 * Fehlerantwort {code, message, data: {status, …}} (docs/lager-api.md, 4).
	 *
	 * @param string $code    Code, z. B. lager_ungueltig.
	 * @param string $message Text.
	 * @param array  $data    Weitere Angaben in data (status wird gesetzt, wenn er fehlt).
	 * @param array  $kopf    Weitere Kopfzeilen.
	 * @return WP_REST_Response
	 */
	public static function fehler( $code, $message, array $data = array(), array $kopf = array() ) {
		$http = isset( Regeln::CODES[ $code ] ) ? Regeln::CODES[ $code ] : 500;
		if ( ! isset( $data['status'] ) ) {
			$data['status'] = $http;
		}

		return self::antwort(
			array(
				'code'    => $code,
				'message' => $message,
				'data'    => $data,
			),
			$http,
			$kopf
		);
	}

	/**
	 * Antwort mit Server-Timing.
	 *
	 * @param mixed $data   Daten.
	 * @param int   $status Status.
	 * @param array $kopf   Weitere Kopfzeilen.
	 * @return WP_REST_Response
	 */
	public static function antwort( $data, $status = 200, array $kopf = array() ) {
		$r = new WP_REST_Response( $data, $status );

		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		$r->header( 'Server-Timing', sprintf( 'app;dur=%.1f', ( microtime( true ) - $start ) * 1000 ) );
		$r->header( 'Cache-Control', 'private, no-cache' );

		foreach ( $kopf as $k => $v ) {
			$r->header( $k, $v );
		}

		return $r;
	}

	/**
	 * Modul aus? Dann 503.
	 *
	 * @return WP_REST_Response|null
	 */
	protected static function modul_aus() {
		if ( Einstellungen::aktiv() ) {
			return null;
		}

		return self::fehler( 'lager_aus', __( 'Das Modul Lager-Hub ist im ERP ausgeschaltet (ERP → Lager → Lager-Hub).', 'lindenweg16' ), array(), array( 'Retry-After' => '900' ) );
	}

	/**
	 * 304 ohne Körper, wenn If-None-Match passt.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @param string          $etag    ETag.
	 * @return WP_REST_Response|null
	 */
	protected static function nicht_geaendert( WP_REST_Request $request, $etag ) {
		if ( ! Regeln::etag_passt( (string) $request->get_header( 'if_none_match' ), $etag ) ) {
			return null;
		}

		// Kopfzeilen und Status gehen raus, der Körper („null“) nicht.
		add_filter(
			'rest_pre_serve_request',
			static function ( $served, $result ) {
				return ( $result instanceof \WP_HTTP_Response && 304 === $result->get_status() ) ? true : $served;
			},
			10,
			2
		);

		return self::antwort( null, 304, array( 'ETag' => $etag ) );
	}

	/**
	 * `seit` aus der Anfrage (ISO) → MySQL oder Fehler.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return array {ok, seit}
	 */
	protected static function seit( WP_REST_Request $request ) {
		$roh = $request->get_param( 'seit' );
		if ( null === $roh || '' === $roh ) {
			return array( 'ok' => true, 'seit' => null );
		}

		$seit = Regeln::iso_zu_mysql( (string) $roh );

		return array( 'ok' => null !== $seit, 'seit' => $seit );
	}

	/* ------------------------------------------------------------------
	 * Endpunkte
	 * ---------------------------------------------------------------- */

	/**
	 * `seit` ungültig.
	 *
	 * @return WP_REST_Response
	 */
	protected static function seit_fehler() {
		return self::fehler( 'lager_ungueltig', __( '„seit“ muss ein Zeitpunkt nach ISO 8601 sein, z. B. 2026-12-01T13:05:22Z.', 'lindenweg16' ), array( 'felder' => array( 'seit' ) ) );
	}

	/**
	 * GET status – Health-Check, kein ETag.
	 *
	 * @return WP_REST_Response
	 */
	public static function status() {
		global $wpdb;

		$aus = self::modul_aus();
		if ( $aus ) {
			return $aus;
		}

		if ( current_user_can( Einstellungen::CAP ) ) {
			Einstellungen::merke_kontakt();
		}

		$l = Picklisten::t()['l'];
		$b = $wpdb->prefix . 'lw16_lager_buchung';

		return self::antwort(
			array(
				'api'              => Regeln::API,
				'zeit'             => Regeln::jetzt_iso(),
				'picklisten_offen' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$l} WHERE status IN ('offen','in_arbeit') AND typ IN ('auftrag','sammel')" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'letzter_sync'     => Regeln::mysql_zu_iso( $wpdb->get_var( "SELECT MAX(verarbeitet) FROM {$b}" ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'erp_version'      => LW16_VERSION,
			)
		);
	}

	/**
	 * GET artikel?seit=&limit=&nach=
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function artikel( WP_REST_Request $request ) {
		$aus = self::modul_aus();
		if ( $aus ) {
			return $aus;
		}

		$seit = self::seit( $request );
		if ( ! $seit['ok'] ) {
			return self::seit_fehler();
		}

		$limit = Regeln::limit( $request->get_param( 'limit' ) );
		$nach  = max( 0, (int) $request->get_param( 'nach' ) );
		$etag  = Regeln::etag( array( 'artikel', Artikel::stand(), $seit['seit'], $nach, $limit, Einstellungen::get( 'typen' ) ) );

		$nm = self::nicht_geaendert( $request, $etag );
		if ( $nm ) {
			return $nm;
		}

		return self::antwort( Artikel::liste( $seit['seit'], $nach, $limit ), 200, array( 'ETag' => $etag ) );
	}

	/**
	 * GET picklisten?status=offen,in_arbeit&seit=&limit=
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function picklisten( WP_REST_Request $request ) {
		$aus = self::modul_aus();
		if ( $aus ) {
			return $aus;
		}

		$seit = self::seit( $request );
		if ( ! $seit['ok'] ) {
			return self::seit_fehler();
		}

		$status = Regeln::status_filter( $request->get_param( 'status' ) );
		$limit  = Regeln::limit( $request->get_param( 'limit' ) );
		$etag   = Regeln::etag( array( 'picklisten', Picklisten::stand(), $status, $seit['seit'], $limit ) );

		$nm = self::nicht_geaendert( $request, $etag );
		if ( $nm ) {
			return $nm;
		}

		$stand  = Regeln::jetzt_iso();
		$listen = Picklisten::liste( $status, $seit['seit'], $limit + 1 );
		$weiter = count( $listen ) > $limit;
		if ( $weiter ) {
			array_pop( $listen );
		}

		return self::antwort(
			array(
				'picklisten' => $listen,
				'stand'      => $stand,
				'weiter'     => $weiter,
			),
			200,
			array( 'ETag' => $etag )
		);
	}

	/**
	 * GET picklisten/{id}
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function pickliste( WP_REST_Request $request ) {
		$aus = self::modul_aus();
		if ( $aus ) {
			return $aus;
		}

		$list = Picklisten::finden( (int) $request['id'] );
		if ( ! $list ) {
			return self::fehler( 'lager_nicht_gefunden', sprintf( 'Pickliste %d unbekannt.', (int) $request['id'] ) );
		}

		$etag = Regeln::etag( array( 'pickliste', (int) $list['id'], (int) $list['version'], (string) $list['updated_at'] ) );
		$nm   = self::nicht_geaendert( $request, $etag );
		if ( $nm ) {
			return $nm;
		}

		$out = Picklisten::ausgeben( array( $list ) );

		return self::antwort( $out[0], 200, array( 'ETag' => $etag ) );
	}

	/**
	 * POST picklisten/{id}/status {status, version}
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function pickliste_status( WP_REST_Request $request ) {
		$aus = self::modul_aus();
		if ( $aus ) {
			return $aus;
		}

		$status  = (string) $request->get_param( 'status' );
		$version = $request->get_param( 'version' );
		$felder  = array();

		if ( ! in_array( $status, Regeln::STATUS_ENDPUNKT, true ) ) {
			$felder[] = 'status';
		}
		if ( null === $version || ! is_numeric( $version ) ) {
			$felder[] = 'version';
		}
		if ( $felder ) {
			return self::fehler( 'lager_ungueltig', __( 'Erwartet: {"status": "in_arbeit" oder "offen", "version": Zahl}.', 'lindenweg16' ), array( 'felder' => $felder ) );
		}

		$id = (int) $request['id'];
		$r  = Picklisten::status_setzen( $id, $status, (int) $version );

		switch ( $r['ergebnis'] ) {
			case 'nicht_gefunden':
				return self::fehler( 'lager_nicht_gefunden', sprintf( 'Pickliste %d unbekannt.', $id ) );
			case 'storniert':
				// Vertrag 5.5: data.status = "storniert" – der Hub bricht ab.
				return self::fehler(
					'lager_version_konflikt',
					sprintf( 'Pickliste %d ist storniert.', $id ),
					array(
						'status'  => 'storniert',
						'http'    => 409,
						'version' => (int) $r['liste']['version'],
					)
				);
			case 'konflikt':
				return self::fehler(
					'lager_version_konflikt',
					sprintf( 'Pickliste %d hat Version %d, gesendet wurde %d.', $id, $r['liste'] ? (int) $r['liste']['version'] : 0, (int) $version ),
					array(
						'version'       => $r['liste'] ? (int) $r['liste']['version'] : null,
						'listen_status' => $r['liste'] ? Regeln::status_api( $r['liste']['status'] ) : null,
					)
				);
			case 'ungueltig':
				return self::fehler(
					'lager_ungueltig',
					sprintf( 'Von „%1$s“ geht es nicht nach „%2$s“.', Regeln::status_api( $r['liste']['status'] ), $status ),
					array( 'felder' => array( 'status' ) )
				);
		}

		$out = Picklisten::ausgeben( array( $r['liste'] ) );

		return self::antwort( $out[0] );
	}

	/**
	 * POST sync
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function sync( WP_REST_Request $request ) {
		$aus = self::modul_aus();
		if ( $aus ) {
			return $aus;
		}

		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return self::fehler( 'lager_ungueltig', __( 'Der Körper muss ein JSON-Objekt sein.', 'lindenweg16' ), array( 'felder' => array( 'body' ) ) );
		}

		$gross = Regeln::zu_gross( $body );
		if ( $gross ) {
			return self::fehler(
				'lager_zu_gross',
				sprintf( 'Höchstens %d Buchungen, %d Orte und %d Picklisten je Request.', Regeln::MAX_BUCHUNGEN, Regeln::MAX_ORTE, Regeln::MAX_PICKLISTEN ),
				array( 'felder' => $gross )
			);
		}

		Einstellungen::merke_kontakt();

		try {
			$r = Sync::verarbeiten( $body );
		} catch ( \Throwable $e ) {
			if ( 'sync_belegt' === $e->getMessage() ) {
				return self::fehler( 'lager_zu_schnell', __( 'Ein anderer Sync läuft gerade. Bitte später erneut senden – Verarbeitetes kommt dann als „doppelt“ zurück.', 'lindenweg16' ), array(), array( 'Retry-After' => '10' ) );
			}

			return self::fehler( 'lager_intern', __( 'Der Sync wurde vollständig zurückgerollt; es ist nichts gebucht. Bitte das Bündel erneut senden.', 'lindenweg16' ), array( 'detail' => $e->getMessage() ) );
		}

		return self::antwort( $r );
	}

	/**
	 * POST etiketten
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function etiketten( WP_REST_Request $request ) {
		$aus = self::modul_aus();
		if ( $aus ) {
			return $aus;
		}

		$p = Etiketten::pruefen( $request->get_param( 'etiketten' ) );
		if ( ! $p['ok'] ) {
			if ( 'zu_viele' === $p['grund'] ) {
				return self::fehler( 'lager_zu_gross', sprintf( 'Höchstens %d Etiketten je Request.', Etiketten::MAX ), array( 'felder' => array( 'etiketten' ) ) );
			}
			return self::fehler( 'lager_ungueltig', __( 'Jedes Etikett braucht eine behaelter_id (höchstens 64 Zeichen).', 'lindenweg16' ), array( 'felder' => array( 'etiketten' ) ) );
		}

		$r = Etiketten::drucken( $p['etiketten'], (string) $request->get_param( 'drucker_id' ) );
		if ( ! $r['ok'] ) {
			if ( 'kein_drucker' === $r['grund'] ) {
				return self::fehler( 'lager_ungueltig', __( 'Kein Etikettendrucker eingestellt (ERP → Workflow) und keine drucker_id übergeben.', 'lindenweg16' ), array( 'felder' => array( 'drucker_id' ) ) );
			}
			return self::fehler( 'lager_intern', __( 'Der Druckjob konnte nicht angelegt werden.', 'lindenweg16' ) );
		}

		return self::antwort(
			array(
				'job_id' => $r['job_id'],
				'seiten' => count( $p['etiketten'] ),
				'status' => 'pending',
			),
			201
		);
	}
}
