<?php
/**
 * Schnittstelle für den OCR-Worker (Abruf durch den Worker, kein offener Port im Heimnetz).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Accounting;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Wie die Slicing-Schnittstelle: Bearer-Token statt WordPress-Konto, Ratenlimit
 * je IP, nie ohne Token-Prüfung zuerst. Der Worker fragt alle 5 bis 60 Sekunden an.
 */
class OcrRestApi {

	const NAMESPACE_V1 = 'lw16-ocr/v1';

	/**
	 * Routen anmelden.
	 */
	public function register_routes() {
		$auth = array( $this, 'authenticate' );

		register_rest_route( self::NAMESPACE_V1, '/jobs', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_jobs' ),
			'permission_callback' => $auth,
		) );
		register_rest_route( self::NAMESPACE_V1, '/jobs/(?P<id>[a-f0-9]{24})/claim', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'claim' ),
			'permission_callback' => $auth,
		) );
		register_rest_route( self::NAMESPACE_V1, '/jobs/(?P<id>[a-f0-9]{24})/file', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'file' ),
			'permission_callback' => $auth,
		) );
		register_rest_route( self::NAMESPACE_V1, '/jobs/(?P<id>[a-f0-9]{24})/complete', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'complete' ),
			'permission_callback' => $auth,
		) );
		register_rest_route( self::NAMESPACE_V1, '/jobs/(?P<id>[a-f0-9]{24})/failed', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'failed' ),
			'permission_callback' => $auth,
		) );
	}

	/**
	 * Bearer-Token prüfen, Ratenlimit anwenden.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return bool|WP_Error
	 */
	public function authenticate( $request ) {
		$this->send_nocache_headers();

		$header = $request->get_header( 'authorization' );
		$token  = '';

		if ( $header && 0 === stripos( trim( $header ), 'Bearer ' ) ) {
			$token = trim( substr( trim( $header ), 7 ) );
		}

		$ip = $this->client_ip();

		// Erst das Token prüfen, dann das Ratenlimit (siehe BridgeAuthReihenfolgeTest):
		// Ein gültiges Token wird nie gesperrt.
		$gueltig = '' !== $token && OcrQueue::has_token() && OcrQueue::verify( $token );

		if ( ! $gueltig ) {
			if ( $this->rate_limited( $ip ) ) {
				return new WP_Error( 'lw16_ocr_rate_limited', __( 'Zu viele Anfragen. Bitte kurz warten.', 'lindenweg16' ), array( 'status' => 429 ) );
			}

			$this->register_auth_failure( $ip );

			return new WP_Error( 'lw16_ocr_unauthorized', __( 'Ungültiges Token.', 'lindenweg16' ), array( 'status' => 401 ) );
		}

		return true;
	}

	/**
	 * Keine Zwischenspeicherung durch Seiten- oder CDN-Caches.
	 */
	protected function send_nocache_headers() {
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
	}

	/**
	 * Anfragende IP.
	 *
	 * @return string
	 */
	protected function client_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	/**
	 * Ratenlimit gegen Token-Raten.
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	protected function rate_limited( $ip ) {
		if ( '' === $ip ) {
			return false;
		}
		return (int) get_transient( 'lw16_ocr_authfail_' . md5( $ip ) ) >= 30;
	}

	/**
	 * Fehlversuch zählen.
	 *
	 * @param string $ip IP.
	 */
	protected function register_auth_failure( $ip ) {
		if ( '' === $ip ) {
			return;
		}
		$key = 'lw16_ocr_authfail_' . md5( $ip );
		set_transient( $key, (int) get_transient( $key ) + 1, MINUTE_IN_SECONDS );
	}

	/**
	 * Wartende Aufträge. Jeder Abruf gilt als Lebenszeichen des Workers.
	 *
	 * @param WP_REST_Request $request Anfrage (optional version, engine).
	 * @return WP_REST_Response
	 */
	public function get_jobs( $request ) {
		OcrQueue::touch( (string) $request->get_param( 'version' ), (string) $request->get_param( 'engine' ) );
		return new WP_REST_Response( array( 'jobs' => OcrQueue::pending() ), 200 );
	}

	/**
	 * Auftrag annehmen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public function claim( $request ) {
		OcrQueue::touch();
		if ( ! OcrQueue::claim( (string) $request['id'] ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'vergeben oder unbekannt' ), 409 );
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Datei eines angenommenen Auftrags ausliefern.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|void
	 */
	public function file( $request ) {
		$pfad = OcrQueue::file_path( (string) $request['id'] );
		if ( '' === $pfad ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'keine Datei' ), 404 );
		}
		$ext  = strtolower( pathinfo( $pfad, PATHINFO_EXTENSION ) );
		$mime = array(
			'jpg'  => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'pdf'  => 'application/pdf',
		);
		header( 'Content-Type: ' . ( isset( $mime[ $ext ] ) ? $mime[ $ext ] : 'application/octet-stream' ) );
		header( 'Content-Length: ' . filesize( $pfad ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $pfad ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * Erkannten Text entgegennehmen.
	 *
	 * @param WP_REST_Request $request Anfrage (JSON: text, engine).
	 * @return WP_REST_Response
	 */
	public function complete( $request ) {
		OcrQueue::touch();
		$p  = $request->get_json_params();
		$p  = is_array( $p ) ? $p : array();
		$ok = OcrQueue::complete( (string) $request['id'], isset( $p['text'] ) ? (string) $p['text'] : '', isset( $p['engine'] ) ? (string) $p['engine'] : '' );
		return new WP_REST_Response( array( 'ok' => $ok ), $ok ? 200 : 409 );
	}

	/**
	 * Fehler des Workers entgegennehmen.
	 *
	 * @param WP_REST_Request $request Anfrage (JSON: error).
	 * @return WP_REST_Response
	 */
	public function failed( $request ) {
		OcrQueue::touch();
		$p  = $request->get_json_params();
		$p  = is_array( $p ) ? $p : array();
		$ok = OcrQueue::fail( (string) $request['id'], isset( $p['error'] ) ? (string) $p['error'] : '' );
		return new WP_REST_Response( array( 'ok' => $ok ), $ok ? 200 : 409 );
	}
}
