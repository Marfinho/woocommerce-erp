<?php
/**
 * Klärfälle an Bestellungen, Druckplatten und Einkäufen.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Modules\Betrieb\PurchaseRepository;

defined( 'ABSPATH' ) || exit;

class ProcessCases {

	const RIGHTS = array( 'order' => 'verkauf.versand', 'run' => 'fertigung.workflow', 'purchase' => 'lager.einkauf' );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_process_cases';
	}

	public static function can( $kind ) {
		return isset( self::RIGHTS[ $kind ] ) && Access::can( self::RIGHTS[ $kind ] );
	}

	public static function reasons() {
		return array(
			'ausschuss' => __( 'Ausschuss / Nachfertigung', 'lindenweg16' ),
			'lieferung' => __( 'Teillieferung / Lieferverzug', 'lindenweg16' ),
			'charge'    => __( 'Fehlende oder unklare Charge', 'lindenweg16' ),
			'versand'   => __( 'Versandproblem', 'lindenweg16' ),
			'bestand'   => __( 'Fehlbestand / Zuordnung klären', 'lindenweg16' ),
			'sonstiges' => __( 'Sonstiges', 'lindenweg16' ),
		);
	}

	public static function context( $kind, $id ) {
		if ( $id < 1 ) {
			return null;
		}
		switch ( $kind ) {
			case 'order':
				$order = function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null;
				return $order instanceof \WC_Order ? array( 'title' => 'Bestellung #' . $order->get_order_number(), 'href' => '#/bestellung/' . $id ) : null;
			case 'run':
				return RunRepository::find( $id ) ? array( 'title' => 'Platte ' . $id, 'href' => '#/platte/' . $id ) : null;
			case 'purchase':
				return PurchaseRepository::find( $id ) ? array( 'title' => 'Einkauf #' . $id, 'href' => '#/seite/einkauf' ) : null;
		}
		return null;
	}

	public static function rows( $kind, $id ) {
		global $wpdb;
		$table = self::table();
		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE kind = %s AND object_id = %d ORDER BY id DESC LIMIT 50", $kind, $id
		), ARRAY_A );
	}

	public static function add( $kind, $id, $reason, $note ) {
		global $wpdb;
		if ( ! isset( self::reasons()[ $reason ] ) || '' === $note ) {
			return false;
		}
		$user = get_current_user_id();
		$ok = $wpdb->insert( self::table(), array(
			'kind' => $kind, 'object_id' => $id, 'reason' => $reason, 'note' => $note,
			'status' => 'offen', 'owner_id' => 0, 'created_by' => $user,
			'updated_at' => current_time( 'mysql', true ),
		) );
		if ( ! $ok ) {
			return false;
		}
		$case_id = (int) $wpdb->insert_id;
		AuditLog::record( 'prozess_klaerfall_angelegt', 'process_case', $case_id, array( 'kind' => $kind, 'object_id' => $id, 'reason' => $reason ) );
		return true;
	}

	public static function change( $kind, $id, $case_id, $action, $resolution ) {
		global $wpdb;
		$table = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND kind = %s AND object_id = %d", $case_id, $kind, $id ), ARRAY_A );
		$user = get_current_user_id();
		if ( ! $row || ( $row['owner_id'] && (int) $row['owner_id'] !== $user && ! Access::is_full() ) ) {
			return false;
		}
		$next = ProcessState::case_next( $row['status'], $action );
		if ( ! $next || ( 'resolve' === $action && '' === $resolution ) ) {
			return false;
		}
		$ok = $wpdb->update( $table, array(
			'status' => $next,
			'owner_id' => 'reopen' === $action ? 0 : $user,
			'resolution' => 'resolve' === $action ? $resolution : '',
			'updated_at' => current_time( 'mysql', true ),
		), array( 'id' => $case_id, 'status' => $row['status'], 'owner_id' => $row['owner_id'] ) );
		if ( 1 !== $ok ) {
			return false;
		}
		AuditLog::record( 'prozess_klaerfall_geaendert', 'process_case', $case_id, array( 'status' => $next, 'resolution' => $resolution ) );
		return true;
	}

	public static function tasks() {
		global $wpdb;
		$tasks = array();
		$table = self::table();
		foreach ( array_keys( self::RIGHTS ) as $kind ) {
			if ( ! self::can( $kind ) ) {
				continue;
			}
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, object_id, reason, owner_id FROM {$table}
				WHERE kind = %s AND status <> 'erledigt' AND owner_id IN (0, %d)
				ORDER BY owner_id DESC, updated_at ASC, id ASC LIMIT 5",
				$kind, get_current_user_id()
			), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$context = self::context( $kind, (int) $row['object_id'] );
				if ( ! $context ) {
					continue;
				}
				$tasks[] = array(
					'kind' => 'klaerfall', 'title' => $context['title'],
					'sub' => ( self::reasons()[ $row['reason'] ] ?? $row['reason'] ) . ' · ' . ( $row['owner_id'] ? 'Bei dir' : 'Noch ohne Zuständigkeit' ),
					'cta' => 'Klärfall öffnen', 'href' => '#/prozess/' . $kind . '/' . (int) $row['object_id'],
				);
			}
		}
		return $tasks;
	}
}
