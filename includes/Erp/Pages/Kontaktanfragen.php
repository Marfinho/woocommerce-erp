<?php
/**
 * ERP-Seite „Kontaktanfragen“: Nachrichten aus dem Kontaktformular der Website.
 *
 * Recht: `verkauf.kontaktanfragen`. Enthält Namen und Mailadressen von Besuchern.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Kontakt\KontaktModule;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Routen für die Seite.
 */
class Kontaktanfragen {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		$needs = $api->needs( array( 'verkauf.kontaktanfragen' ) );
		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/kontaktanfragen',
			array(
				array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'liste' ), 'permission_callback' => $needs ),
				array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'aktion' ), 'permission_callback' => $needs ),
			)
		);
	}

	/**
	 * Alle Anfragen, neue zuerst.
	 *
	 * @return WP_REST_Response
	 */
	public static function liste() {
		global $wpdb;
		$t    = KontaktModule::table();
		$rows = (array) $wpdb->get_results( "SELECT * FROM {$t} ORDER BY (status = 'neu') DESC, id DESC LIMIT 500", ARRAY_A ); // phpcs:ignore WordPress.DB

		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'id'        => (int) $r['id'],
				'name'      => (string) $r['name'],
				'email'     => (string) $r['email'],
				'nachricht' => (string) $r['nachricht'],
				'status'    => (string) $r['status'],
				'mail_ok'   => (bool) $r['mail_ok'],
				'erstellt'  => (string) $r['erstellt_am'],
			);
		}

		return new WP_REST_Response( array( 'anfragen' => $out ) );
	}

	/**
	 * Status ändern oder löschen.
	 *
	 * @param WP_REST_Request $request Anfrage (aktion = status | loeschen, id, status).
	 * @return WP_REST_Response
	 */
	public static function aktion( WP_REST_Request $request ) {
		global $wpdb;
		$in = (array) $request->get_json_params();
		$id = isset( $in['id'] ) ? (int) $in['id'] : 0;
		$t  = KontaktModule::table();

		if ( $id < 1 ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => __( 'Anfrage fehlt.', 'lindenweg16' ) ), 422 );
		}

		if ( isset( $in['aktion'] ) && 'loeschen' === $in['aktion'] ) {
			$wpdb->delete( $t, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
			return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'Anfrage gelöscht.', 'lindenweg16' ) ) );
		}

		$status = isset( $in['status'] ) && 'erledigt' === $in['status'] ? 'erledigt' : 'neu';
		$wpdb->update( $t, array( 'status' => $status ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB

		return new WP_REST_Response( array( 'ok' => true, 'message' => 'erledigt' === $status ? __( 'Als erledigt markiert.', 'lindenweg16' ) : __( 'Wieder auf neu gesetzt.', 'lindenweg16' ) ) );
	}
}
