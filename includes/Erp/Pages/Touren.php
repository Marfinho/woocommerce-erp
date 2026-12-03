<?php
/**
 * Geführte Touren: Definitionen und Stand je Person.
 *
 * Die Touren selbst stehen in `Tours`; diese Seite bringt nur die Routen.
 * Jede angemeldete Person mit ERP-Zugang darf ihren eigenen Stand lesen und
 * melden – welche Tour sie sieht, entscheidet die Oberfläche anhand der
 * Navigation (nur Seiten, für die sie ein Recht hat).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\RestApi;
use Lindenweg16\Erp\Tours;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Routen der Touren.
 */
class Touren {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/touren',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_tours' ),
				'permission_callback' => array( $api, 'can_use' ),
			)
		);

		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/touren/(?P<id>[a-z0-9-]+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'report' ),
				'permission_callback' => array( $api, 'can_use' ),
				'args'                => array(
					'status'  => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => Tours::STATUS,
					),
					'schritt' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Touren und eigener Stand.
	 *
	 * @return WP_REST_Response
	 */
	public static function list_tours() {
		return new WP_REST_Response(
			array(
				'touren' => Tours::definitions(),
				'stand'  => (object) Tours::clean_state( get_user_meta( get_current_user_id(), Tours::META, true ) ),
			)
		);
	}

	/**
	 * Stand melden: fertig, abgebrochen, ausgeblendet oder zurück auf neu.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function report( WP_REST_Request $request ) {
		$user  = get_current_user_id();
		$stand = Tours::update_state(
			get_user_meta( $user, Tours::META, true ),
			(string) $request['id'],
			(string) $request['status'],
			(int) $request['schritt'],
			time()
		);

		if ( null === $stand ) {
			return new WP_Error( 'lw16_erp_tour', __( 'Diese Tour gibt es nicht.', 'lindenweg16' ), array( 'status' => 404 ) );
		}

		update_user_meta( $user, Tours::META, $stand );

		return new WP_REST_Response( array( 'stand' => (object) $stand ) );
	}
}
