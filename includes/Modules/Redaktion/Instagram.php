<?php
/**
 * Anschluss an die Instagram-Schnittstelle (Instagram API mit Instagram-Login).
 *
 * Für das eigene Konto reicht „Standard Access“; eine App-Prüfung durch Meta
 * ist dafür nicht nötig. Der Zugangsschlüssel gilt 60 Tage und wird vom
 * Zeitplan erneuert. Er liegt verschlüsselt in einer Option.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Redaktion;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Mailbox\MailCrypto;

/**
 * HTTP-Aufrufe an graph.instagram.com.
 */
class Instagram {

	const BASE   = 'https://graph.instagram.com/v25.0/';
	const OPTION = 'lw16_redaktion_instagram';

	// Erst nach 7 Tagen erneuern (frühestens nach 24 Stunden möglich).
	const ERNEUERN_NACH = 604800;

	/**
	 * Gespeicherte Verbindung ohne Schlüssel.
	 *
	 * @return array
	 */
	public static function verbindung() {
		$v = (array) get_option( self::OPTION, array() );

		return array(
			'verbunden' => '' !== self::token(),
			'name'      => isset( $v['name'] ) ? (string) $v['name'] : '',
			'gueltig_bis' => isset( $v['gueltig_bis'] ) ? (int) $v['gueltig_bis'] : 0,
			'fehler'    => isset( $v['fehler'] ) ? (string) $v['fehler'] : '',
		);
	}

	/**
	 * Zugangsschlüssel im Klartext.
	 *
	 * @return string
	 */
	protected static function token() {
		$v = (array) get_option( self::OPTION, array() );

		return empty( $v['token'] ) ? '' : (string) MailCrypto::decrypt( $v['token'] );
	}

	/**
	 * Konto-ID.
	 *
	 * @return string
	 */
	public static function konto() {
		$v = (array) get_option( self::OPTION, array() );

		return isset( $v['id'] ) ? (string) $v['id'] : '';
	}

	/**
	 * Verbinden: Schlüssel prüfen und speichern.
	 *
	 * @param string $token Schlüssel aus dem App-Dashboard von Meta.
	 * @return true|\WP_Error
	 */
	public static function verbinden( $token ) {
		$token = trim( (string) $token );
		$me    = self::call( 'GET', 'me', array( 'fields' => 'user_id,username' ), $token );

		if ( is_wp_error( $me ) ) {
			return $me;
		}

		$me = isset( $me['data'][0] ) ? $me['data'][0] : $me;
		if ( empty( $me['user_id'] ) ) {
			return new \WP_Error( 'lw16_ig', __( 'Instagram hat kein Konto genannt.', 'lindenweg16' ) );
		}

		$enc = MailCrypto::encrypt( $token );
		if ( '' === $enc ) {
			return new \WP_Error( 'lw16_ig', __( 'Der Server kann den Schlüssel nicht verschlüsseln (libsodium fehlt).', 'lindenweg16' ) );
		}

		update_option(
			self::OPTION,
			array(
				'token'       => $enc,
				'id'          => (string) $me['user_id'],
				'name'        => isset( $me['username'] ) ? (string) $me['username'] : '',
				'seit'        => time(),
				'gueltig_bis' => time() + 60 * DAY_IN_SECONDS,
				'fehler'      => '',
			),
			false
		);

		return true;
	}

	/**
	 * Verbindung entfernen.
	 */
	public static function trennen() {
		delete_option( self::OPTION );
	}

	/**
	 * Schlüssel erneuern, wenn er älter als 7 Tage ist.
	 */
	public static function erneuern() {
		$v     = (array) get_option( self::OPTION, array() );
		$token = self::token();

		if ( '' === $token || time() - (int) ( isset( $v['seit'] ) ? $v['seit'] : 0 ) < self::ERNEUERN_NACH ) {
			return;
		}
		// Nach einem Fehlschlag höchstens einmal je Stunde versuchen.
		if ( get_transient( 'lw16_redaktion_erneuern' ) ) {
			return;
		}
		set_transient( 'lw16_redaktion_erneuern', 1, HOUR_IN_SECONDS );

		$r = self::call( 'GET', 'https://graph.instagram.com/refresh_access_token', array( 'grant_type' => 'ig_refresh_token' ), $token );

		if ( is_wp_error( $r ) || empty( $r['access_token'] ) ) {
			$v['fehler'] = __( 'Der Zugang ließ sich nicht erneuern. Verbinde Instagram neu.', 'lindenweg16' );
		} else {
			$v['token']       = MailCrypto::encrypt( $r['access_token'] );
			$v['seit']        = time();
			$v['gueltig_bis'] = time() + (int) ( isset( $r['expires_in'] ) ? $r['expires_in'] : 0 );
			$v['fehler']      = '';
		}

		update_option( self::OPTION, $v, false );
	}

	/**
	 * Container anlegen.
	 *
	 * @param array $params Parameter.
	 * @return string|\WP_Error Container-ID.
	 */
	public static function container( array $params ) {
		$r = self::call( 'POST', self::konto() . '/media', $params );

		if ( is_wp_error( $r ) ) {
			return $r;
		}

		return empty( $r['id'] ) ? new \WP_Error( 'lw16_ig', __( 'Instagram hat keine Kennung geliefert.', 'lindenweg16' ) ) : (string) $r['id'];
	}

	/**
	 * Status eines Containers (IN_PROGRESS, FINISHED, ERROR, EXPIRED, PUBLISHED).
	 *
	 * @param string $id Container.
	 * @return string|\WP_Error
	 */
	public static function status( $id ) {
		$r = self::call( 'GET', $id, array( 'fields' => 'status_code' ) );

		return is_wp_error( $r ) ? $r : (string) ( isset( $r['status_code'] ) ? $r['status_code'] : '' );
	}

	/**
	 * Container veröffentlichen.
	 *
	 * @param string $id Container.
	 * @return string|\WP_Error Beitrags-ID.
	 */
	public static function veroeffentlichen( $id ) {
		$r = self::call( 'POST', self::konto() . '/media_publish', array( 'creation_id' => $id ) );

		if ( is_wp_error( $r ) ) {
			return $r;
		}

		return empty( $r['id'] ) ? new \WP_Error( 'lw16_ig', __( 'Instagram hat keine Kennung geliefert.', 'lindenweg16' ) ) : (string) $r['id'];
	}

	/**
	 * Zahlen eines Beitrags.
	 *
	 * @param string $media_id Beitrag.
	 * @param string $art      Art.
	 * @return array|\WP_Error Name => Wert.
	 */
	public static function zahlen( $media_id, $art ) {
		$metrik = 'reach,likes,comments,shares,saved,views';
		if ( 'reel' === $art ) {
			$metrik .= ',ig_reels_avg_watch_time';
		}

		$r = self::call( 'GET', $media_id . '/insights', array( 'metric' => $metrik ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}

		$out = array();
		foreach ( (array) ( isset( $r['data'] ) ? $r['data'] : array() ) as $m ) {
			if ( isset( $m['name'], $m['values'][0]['value'] ) ) {
				$out[ $m['name'] ] = (int) $m['values'][0]['value'];
			}
		}

		return $out;
	}

	/**
	 * Ein Aufruf.
	 *
	 * @param string $method GET oder POST.
	 * @param string $path   Pfad oder volle Adresse.
	 * @param array  $params Parameter.
	 * @param string $token  Schlüssel (Vorgabe: gespeicherter).
	 * @return array|\WP_Error
	 */
	protected static function call( $method, $path, array $params, $token = null ) {
		$token = null === $token ? self::token() : $token;
		if ( '' === $token ) {
			return new \WP_Error( 'lw16_ig', __( 'Instagram ist nicht verbunden.', 'lindenweg16' ) );
		}

		$url  = 0 === strpos( $path, 'https://' ) ? $path : self::BASE . $path;
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array( 'Authorization' => 'Bearer ' . $token ),
		);
		// Die Erneuerung erwartet den Schlüssel als Parameter.
		if ( isset( $params['grant_type'] ) ) {
			$params['access_token'] = $token;
		}

		if ( 'GET' === $method ) {
			$url = add_query_arg( array_map( 'rawurlencode', $params ), $url );
		} else {
			$args['body'] = $params;
		}

		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'lw16_ig_netz', __( 'Instagram ist nicht erreichbar: ', 'lindenweg16' ) . $res->get_error_message() );
		}

		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$code = (int) wp_remote_retrieve_response_code( $res );

		if ( $code < 200 || $code >= 300 || ! is_array( $body ) ) {
			$msg = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : 'HTTP ' . $code;

			return new \WP_Error( 'lw16_ig', __( 'Instagram meldet: ', 'lindenweg16' ) . $msg );
		}

		return $body;
	}
}
