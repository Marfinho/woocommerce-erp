<?php
/**
 * Auftragsakte und Klärfälle im ERP.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

use Lindenweg16\Erp\OrderProcess;
use Lindenweg16\Erp\ProcessCases;
use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Betrieb\Purchase;
use Lindenweg16\Modules\Betrieb\PurchaseRepository;

defined( 'ABSPATH' ) || exit;

class Prozess {

	public static function register( RestApi $api ) {
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/prozess/(?P<kind>order|run|purchase)/(?P<id>\d+)', array(
			array( 'methods' => 'GET', 'callback' => array( self::class, 'view' ), 'permission_callback' => array( self::class, 'allowed' ) ),
			array( 'methods' => 'POST', 'callback' => array( self::class, 'change' ), 'permission_callback' => array( self::class, 'allowed' ) ),
		) );
	}

	public static function allowed( \WP_REST_Request $request ) {
		return ProcessCases::can( (string) $request['kind'] );
	}

	public static function view( \WP_REST_Request $request ) {
		$kind = (string) $request['kind'];
		$id = (int) $request['id'];
		$context = ProcessCases::context( $kind, $id );
		if ( ! $context ) {
			return new \WP_Error( 'lw16_prozess_missing', __( 'Vorgang nicht gefunden.', 'lindenweg16' ), array( 'status' => 404 ) );
		}
		$rows = ProcessCases::rows( $kind, $id );
		foreach ( $rows as &$row ) {
			$user = ! empty( $row['owner_id'] ) ? get_userdata( (int) $row['owner_id'] ) : null;
			$row['owner'] = $user ? $user->display_name : '';
			$row['editable'] = ! $user || (int) $user->ID === get_current_user_id() || \Lindenweg16\Erp\Access::is_full();
			unset( $row['created_by'], $row['owner_id'] );
		}
		unset( $row );
		$order = 'order' === $kind ? wc_get_order( $id ) : null;
		$purchase = 'purchase' === $kind ? PurchaseRepository::find( $id ) : null;
		return rest_ensure_response( array(
			'context' => $context,
			'order' => $order ? OrderProcess::summary( $order ) : null,
			'purchase' => $purchase ? array( 'qty' => (float) $purchase['qty'], 'received' => (float) $purchase['received_qty'], 'remaining' => Purchase::is_open( $purchase ) ? Purchase::remaining( $purchase ) : 0, 'expected' => $purchase['expected_on'] ) : null,
			'cases' => $rows, 'reasons' => ProcessCases::reasons(),
		) );
	}

	public static function change( \WP_REST_Request $request ) {
		$kind = (string) $request['kind'];
		$id = (int) $request['id'];
		if ( ! ProcessCases::context( $kind, $id ) ) {
			return new \WP_Error( 'lw16_prozess_missing', __( 'Vorgang nicht gefunden.', 'lindenweg16' ), array( 'status' => 404 ) );
		}
		$params = (array) $request->get_json_params();
		$action = sanitize_key( (string) ( $params['action'] ?? '' ) );
		$note = mb_substr( sanitize_textarea_field( (string) ( $params['note'] ?? '' ) ), 0, 1500 );
		$ok = 'add' === $action
			? ProcessCases::add( $kind, $id, sanitize_key( (string) ( $params['reason'] ?? '' ) ), $note )
			: ProcessCases::change( $kind, $id, (int) ( $params['case_id'] ?? 0 ), $action, $note );
		if ( ! $ok ) {
			return new \WP_Error( 'lw16_prozess_conflict', __( 'Änderung nicht gespeichert. Bitte Eingaben und Zuständigkeit prüfen und die Seite neu laden.', 'lindenweg16' ), array( 'status' => 409 ) );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}
}
