<?php
/**
 * Seite „Überblick“ (#/ueberblick): alle offenen Punkte der angemeldeten
 * Person – dieselbe Liste, die morgens als Benachrichtigung kommt.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\Access;
use Lindenweg16\Erp\Digest;
use Lindenweg16\Erp\Kit;
use Lindenweg16\Erp\Push;
use Lindenweg16\Erp\RestApi;
use WP_REST_Response;

/**
 * Routen.
 */
class Ueberblick {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		$use = array( $api, 'can_use' );
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/ueberblick', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'show' ), 'permission_callback' => $use ) );
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/ueberblick/senden', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'send' ), 'permission_callback' => $use ) );
	}

	/**
	 * Die Punkte.
	 *
	 * @return WP_REST_Response
	 */
	public static function show() {
		$uid      = get_current_user_id();
		$sections = Digest::sections( $uid );
		$s        = Kit::settings( 'digest' );
		$out      = array();

		foreach ( $sections as $sec ) {
			$lines = array();
			foreach ( $sec['lines'] as $l ) {
				$lines[] = array(
					'text' => Digest::line_text( $l ),
					'href' => is_array( $l ) && ! empty( $l['href'] ) ? (string) $l['href'] : '',
				);
			}
			$out[] = array( 'title' => $sec['title'], 'href' => $sec['href'], 'info' => $sec['info'], 'lines' => $lines );
		}

		$resp = new WP_REST_Response(
			array(
				'sections' => $out,
				'count'    => Digest::count( $sections ),
				'push'     => array(
					'geraete' => count( Push::devices( $uid ) ),
					'an'      => Push::wants( $uid, 'tagesueberblick' ),
				),
				'zustellung' => array(
					'aktiv'  => (bool) $s['aktiv'],
					'kanal'  => (string) $s['kanal'],
					'stunde' => (int) $s['stunde'],
					'darf'   => Access::can( 'finanzen.liquiditaet' ),
				),
			)
		);
		$resp->header( 'Cache-Control', 'no-store' );
		return $resp;
	}

	/**
	 * Den eigenen Überblick sofort als Benachrichtigung schicken (zum Ausprobieren).
	 *
	 * @return WP_REST_Response
	 */
	public static function send() {
		$uid = get_current_user_id();
		if ( ! Push::devices( $uid ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => __( 'Auf diesem Konto ist noch kein Gerät für Benachrichtigungen angemeldet.', 'lindenweg16' ) ), 400 );
		}
		$p = Digest::push_text( Digest::sections( $uid ) );
		if ( ! $p['count'] ) {
			return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'Gerade ist nichts offen – es wurde nichts geschickt.', 'lindenweg16' ) ) );
		}
		Push::deliver( $uid, Push::message( $p['title'], $p['body'], '#/ueberblick', 'tagesueberblick' ) );
		return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'Überblick an deine Geräte geschickt.', 'lindenweg16' ) ) );
	}
}
