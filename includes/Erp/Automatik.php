<?php
/**
 * Abläufe, die das ERP selbst erledigt: Mahnschreiben und DHL-Etiketten.
 *
 * Beide sind ab Werk aus. Sie verschicken Post an Kunden oder kosten Geld.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

use Lindenweg16\Core\AuditLog;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Schalter, Läufe und Rückblick.
 */
class Automatik {

	const OPTION = 'lw16_erp_automatik';

	/** Recht je Schalter. */
	const PERMS = array(
		'mahnungen' => 'finanzen.mahnwesen',
		'etiketten' => 'verkauf.versand.etikett',
	);

	/** Höchstens so viele je Lauf, damit ein Fehler keine Flut auslöst. */
	const MAX_PER_RUN = 10;

	/** Ältere Bankdaten sind für Mahnungen zu alt. */
	const BANK_MAX_AGE_DAYS = 3;

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		// Eines der Rechte genügt; gespeichert wird je Schalter nur mit dem passenden.
		$needs = function () {
			foreach ( self::PERMS as $perm ) {
				if ( Access::can( $perm ) ) {
					return true;
				}
			}

			return false;
		};
		$ns    = RestApi::NAMESPACE_V1;

		register_rest_route( $ns, '/erp/automatik', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'index' ), 'permission_callback' => $needs ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'save' ), 'permission_callback' => $needs ),
		) );
	}

	/**
	 * Gespeicherte Schalter.
	 *
	 * @return array Schalter => bool.
	 */
	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		$out   = array();

		foreach ( array_keys( self::PERMS ) as $key ) {
			$out[ $key ] = ! empty( $saved[ $key ] );
		}

		return $out;
	}

	/**
	 * Schalter lesen (nur die erlaubten).
	 *
	 * @return WP_REST_Response
	 */
	public static function index() {
		$out = array();

		foreach ( self::settings() as $key => $on ) {
			if ( Access::can( self::PERMS[ $key ] ) ) {
				$out[ $key ] = $on;
			}
		}

		return new WP_REST_Response( array( 'settings' => $out ) );
	}

	/**
	 * Schalter speichern. Jeder Schalter braucht sein eigenes Recht.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function save( WP_REST_Request $request ) {
		$in  = Kit::input( $request );
		$all = self::settings();

		foreach ( self::PERMS as $key => $perm ) {
			if ( array_key_exists( $key, $in ) && Access::can( $perm ) ) {
				$all[ $key ] = ! empty( $in[ $key ] );
				AuditLog::record( 'erp_automatik_geaendert', 'settings', 0, array( 'schalter' => $key, 'an' => $all[ $key ] ) );
			}
		}

		update_option( self::OPTION, $all, false );

		return self::index();
	}

	/**
	 * Ob ein Posten von selbst angeschrieben werden darf – reine Regel.
	 *
	 * Die 2. Mahnung mit Zinsen und Pauschale bleibt Handarbeit. Passt ein noch
	 * offener Zahlungseingang zum Betrag oder zur Nummer, wird nicht gemahnt.
	 *
	 * @param array $item     Posten aus Mahnwesen::all_items().
	 * @param array $incoming Offene Eingänge: {amount, purpose}.
	 * @return bool
	 */
	public static function may_remind( array $item, array $incoming ) {
		if ( empty( $item['next_due'] ) || ! in_array( (int) $item['next_level'], array( 1, 2 ), true ) || empty( $item['email'] ) ) {
			return false;
		}

		$number = ltrim( (string) $item['number'], '#' );

		foreach ( $incoming as $tx ) {
			if ( abs( (float) $tx['amount'] - (float) $item['value'] ) < 0.005 ) {
				return false;
			}
			if ( strlen( $number ) >= 3 && false !== stripos( (string) $tx['purpose'], $number ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Täglicher Lauf: fällige Erinnerungen und 1. Mahnungen verschicken.
	 *
	 * @return int Anzahl verschickt.
	 */
	public static function run_reminders() {
		global $wpdb;

		if ( ! self::settings()['mahnungen'] ) {
			return 0;
		}

		// Ohne frische Bankdaten sähe eine bezahlte Rechnung noch offen aus.
		$newest = max(
			(string) $wpdb->get_var( 'SELECT MAX(last_sync_at) FROM ' . Kit::table( 'bank_accounts' ) ), // phpcs:ignore WordPress.DB.PreparedSQL
			(string) $wpdb->get_var( 'SELECT MAX(created_at) FROM ' . Kit::table( 'bank_imports' ) ) // phpcs:ignore WordPress.DB.PreparedSQL
		);

		if ( '' === $newest || strtotime( $newest . ' UTC' ) < time() - self::BANK_MAX_AGE_DAYS * DAY_IN_SECONDS ) {
			AuditLog::record( 'erp_mahnung_ausgesetzt', 'settings', 0, array( 'grund' => 'bankdaten_alt' ) );
			return 0;
		}

		$incoming = (array) $wpdb->get_results( 'SELECT amount, purpose FROM ' . Kit::table( 'bank_transactions' ) . " WHERE status = 'offen' AND amount > 0", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$sent     = 0;

		foreach ( Pages\Mahnwesen::all_items() as $item ) {
			if ( $sent >= self::MAX_PER_RUN ) {
				break;
			}
			if ( self::may_remind( $item, $incoming ) && Pages\Mahnwesen::send_default( $item ) ) {
				++$sent;
			}
		}

		return $sent;
	}

	/**
	 * Stündlicher Lauf: Etikett für versandbereite Aufträge kaufen.
	 *
	 * Ein Fehlversuch setzt den Auftrag auf „Label-Fehler“; der bleibt dann liegen.
	 *
	 * @return int Anzahl erzeugt.
	 */
	public static function run_labels() {
		if ( ! self::settings()['etiketten'] ) {
			return 0;
		}

		$orders = OrderFlowService::open_orders();
		$loaded = OrderFlowService::load( $orders );
		$done   = 0;
		$tried  = 0;

		foreach ( $orders as $order ) {
			if ( $tried >= self::MAX_PER_RUN ) {
				break;
			}
			if ( OrderFlow::VERSANDBEREIT !== $loaded[ (int) $order->get_id() ]['state'] ) {
				continue;
			}
			++$tried;
			$res = OrderShipService::vorbereiten( $order, array(), 0 );
			if ( ! empty( $res['ok'] ) ) {
				++$done;
			}
		}

		return $done;
	}

	/**
	 * Was das ERP seit gestern ohne Person getan hat.
	 *
	 * @return array Liste {label, count, href, perm}.
	 */
	public static function done_since_yesterday() {
		global $wpdb;

		$types = array(
			'erp_mahnung'                       => array( __( 'Mahnschreiben verschickt', 'lindenweg16' ), '#/seite/mahnwesen', 'finanzen.mahnwesen' ),
			'erp_versand_vorbereitet'           => array( __( 'Versandetiketten erzeugt', 'lindenweg16' ), '#/seite/versand', 'verkauf.versand' ),
			'bambu_platte_zum_slicen_eingereiht' => array( __( 'Platten zum Slicen gegeben', 'lindenweg16' ), '#/seite/workflow', 'fertigung.workflow' ),
			'bambu_druck_gestartet'             => array( __( 'Drucke gestartet', 'lindenweg16' ), '#/seite/druckfarm', 'fertigung.druckfarm' ),
		);

		$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$from = gmdate( 'Y-m-d 00:00:00', strtotime( current_time( 'Y-m-d' ) . ' -1 day' ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT aktion, details FROM ' . AuditLog::table() . " WHERE user_id = 0 AND erstellt_am >= %s AND aktion IN ({$in})", array_merge( array( $from ), array_keys( $types ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB

		$count = array();
		foreach ( $rows as $row ) {
			$details = json_decode( (string) $row['details'], true );
			if ( isset( $details['ok'] ) && ! $details['ok'] ) {
				continue;
			}
			$count[ $row['aktion'] ] = ( $count[ $row['aktion'] ] ?? 0 ) + 1;
		}

		$out = array();
		foreach ( $types as $key => $t ) {
			if ( ! empty( $count[ $key ] ) && Access::can( $t[2] ) ) {
				$out[] = array( 'label' => $t[0], 'count' => $count[ $key ], 'href' => $t[1] );
			}
		}

		return $out;
	}
}
