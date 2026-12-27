<?php
/**
 * ERP-Seite „Chat“: Posteingang des Kunden-Chats.
 *
 * Recht: `verkauf.chat`. Enthält Namen, Mailadressen und Nachrichten von Besuchern.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Chat\ChatModule;
use Lindenweg16\Modules\Chat\Rules;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Routen für die Seite.
 */
class Chat {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		$needs = $api->needs( array( 'verkauf.chat' ) );
		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/chat',
			array(
				array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'liste' ), 'permission_callback' => $needs ),
				array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'aktion' ), 'permission_callback' => $needs ),
			)
		);
		register_rest_route( RestApi::NAMESPACE_V1, '/erp/chat/(?P<id>\d+)', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'verlauf' ), 'permission_callback' => $needs ) );
	}

	/**
	 * Chats mit letzter Nachricht: unbeantwortete zuerst.
	 *
	 * @param WP_REST_Request $request Anfrage (status = offen | erledigt).
	 * @return WP_REST_Response
	 */
	public static function liste( WP_REST_Request $request ) {
		global $wpdb;
		$t      = ChatModule::table();
		$m      = ChatModule::messages_table();
		$status = 'erledigt' === $request->get_param( 'status' ) ? 'erledigt' : 'offen';
		$rows   = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT c.id, c.name, c.email, c.geaendert_am, c.team_gelesen, l.von, l.text,
					(SELECT COUNT(*) FROM {$m} u WHERE u.chat_id = c.id AND u.von = 'kunde' AND u.id > c.team_gelesen) AS neu
				FROM {$t} c
				LEFT JOIN {$m} l ON l.id = (SELECT MAX(id) FROM {$m} x WHERE x.chat_id = c.id AND x.von <> 'notiz')
				WHERE c.status = %s ORDER BY (l.von = 'kunde') DESC, c.geaendert_am DESC LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQL
				$status
			),
			ARRAY_A
		);

		return new WP_REST_Response( array( 'chats' => $rows, 'einstellungen' => ChatModule::settings(), 'online' => ChatModule::online() ) );
	}

	/**
	 * Ein Chat mit allen Nachrichten; gilt danach als gelesen.
	 *
	 * @param WP_REST_Request $request Anfrage (id).
	 * @return WP_REST_Response
	 */
	public static function verlauf( WP_REST_Request $request ) {
		global $wpdb;
		$t    = ChatModule::table();
		$m    = ChatModule::messages_table();
		$id   = (int) $request['id'];
		$chat = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, email, seite, status, kunde_gelesen, erstellt_am FROM {$t} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $chat ) {
			return new WP_REST_Response( array( 'message' => __( 'Chat nicht gefunden.', 'lindenweg16' ) ), 404 );
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, von, text, erstellt_am FROM {$m} WHERE chat_id = %d ORDER BY id LIMIT 500", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( $rows ) {
			$wpdb->update( $t, array( 'team_gelesen' => (int) end( $rows )['id'] ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
		}

		// Bestellungen zur angegebenen Adresse. Die Adresse ist nicht geprüft.
		$orders = array();
		if ( $chat['email'] && function_exists( 'wc_get_orders' ) ) {
			foreach ( wc_get_orders( array( 'billing_email' => $chat['email'], 'limit' => 5, 'type' => 'shop_order' ) ) as $o ) {
				$orders[] = array(
					'nummer' => $o->get_order_number(),
					'status' => wc_get_order_status_name( $o->get_status() ),
					'summe'  => (float) $o->get_total(),
					'datum'  => $o->get_date_created() ? $o->get_date_created()->date( 'd.m.Y' ) : '',
				);
			}
		}

		return new WP_REST_Response( array( 'chat' => $chat, 'nachrichten' => $rows, 'bestellungen' => $orders ) );
	}

	/**
	 * Antworten, Notiz, Status, Löschen, Einstellungen.
	 *
	 * @param WP_REST_Request $request Anfrage (aktion, id, text, status, einstellungen).
	 * @return WP_REST_Response
	 */
	public static function aktion( WP_REST_Request $request ) {
		global $wpdb;
		$in     = (array) $request->get_json_params();
		$aktion = (string) ( $in['aktion'] ?? '' );
		$id     = (int) ( $in['id'] ?? 0 );
		$t      = ChatModule::table();
		$ok     = static function ( $message ) {
			return new WP_REST_Response( array( 'ok' => true, 'message' => $message ) );
		};
		$fail   = static function ( $message ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => $message ), 422 );
		};

		if ( 'einstellungen' === $aktion ) {
			$new = Rules::settings( (array) ( $in['einstellungen'] ?? array() ), ChatModule::settings() );
			update_option( ChatModule::OPTION, $new );

			return $ok( __( 'Gespeichert.', 'lindenweg16' ) );
		}

		if ( $id < 1 || ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE id = %d", $id ) ) ) { // phpcs:ignore WordPress.DB
			return $fail( __( 'Chat nicht gefunden.', 'lindenweg16' ) );
		}

		switch ( $aktion ) {
			case 'antwort':
			case 'notiz':
				$text = Rules::text( $in['text'] ?? '' );
				if ( '' === $text ) {
					return $fail( __( 'Die Nachricht ist leer.', 'lindenweg16' ) );
				}
				ChatModule::add( $id, 'notiz' === $aktion ? 'notiz' : 'team', $text, get_current_user_id() );

				return $ok( 'notiz' === $aktion ? __( 'Notiz gespeichert.', 'lindenweg16' ) : __( 'Gesendet.', 'lindenweg16' ) );
			case 'status':
				$status = 'erledigt' === ( $in['status'] ?? '' ) ? 'erledigt' : 'offen';
				$wpdb->update( $t, array( 'status' => $status, 'geaendert_am' => current_time( 'mysql' ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB

				return $ok( 'erledigt' === $status ? __( 'Als erledigt markiert.', 'lindenweg16' ) : __( 'Wieder geöffnet.', 'lindenweg16' ) );
			case 'loeschen':
				ChatModule::delete( $id );

				return $ok( __( 'Chat gelöscht.', 'lindenweg16' ) );
		}

		return $fail( __( 'Unbekannte Aktion.', 'lindenweg16' ) );
	}
}
