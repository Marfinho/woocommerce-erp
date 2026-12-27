<?php
/**
 * Modul Chat: Kunden-Chat auf der Website (wie Chatwoot, ohne Fremddienst).
 *
 * - Besucher schreiben über eine Sprechblase unten rechts; Antworten kommen aus dem ERP (Verkauf → Chat).
 * - Der Browser bekommt ein zufälliges Token; gespeichert wird nur dessen SHA-256.
 * - Liest der Besucher eine Antwort nicht binnen 3 Minuten, geht sie per Mail an ihn.
 * - Ab Werk aus. Erledigte Chats werden nach 12 Monaten gelöscht.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Chat;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Log;
use Lindenweg16\Core\Settings;
use Lindenweg16\Modules\Kontakt\KontaktModule;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Widget, öffentliche Schnittstelle, Mails, Datenschutz.
 */
class ChatModule {

	const OPTION     = 'lw16_chat';
	const MAIL_HOOK  = 'lw16_chat_nachsenden';
	const CLEAN_HOOK = 'lw16_chat_aufraeumen';
	const MAIL_DELAY = 180;
	const MONATE     = 12;

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		add_action( self::MAIL_HOOK, array( __CLASS__, 'send_unread' ), 10, 1 );
		add_action( self::CLEAN_HOOK, array( __CLASS__, 'cleanup' ) );
		add_action( 'init', array( $this, 'schedule' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'eraser' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporter' ) );
	}

	/** @return string */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_chats';
	}

	/** @return string */
	public static function messages_table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_chat_nachrichten';
	}

	/** @return array */
	public static function settings() {
		return array_merge( Rules::defaults(), (array) get_option( self::OPTION, array() ) );
	}

	/** @return bool */
	public static function online() {
		return Rules::online( self::settings(), (int) current_time( 'N' ), (string) current_time( 'H:i' ) );
	}

	/**
	 * Täglich aufräumen.
	 */
	public function schedule() {
		if ( ! wp_next_scheduled( self::CLEAN_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEAN_HOOK );
		}
	}

	/**
	 * Widget auf der Website laden.
	 */
	public function assets() {
		$s = self::settings();
		if ( ! $s['aktiv'] ) {
			return;
		}
		wp_enqueue_style( 'lw16-chat', LW16_PLUGIN_URL . 'assets/css/chat-widget.css', array(), (string) filemtime( LW16_PLUGIN_DIR . 'assets/css/chat-widget.css' ) );
		wp_enqueue_script( 'lw16-chat', LW16_PLUGIN_URL . 'assets/js/chat-widget.js', array(), (string) filemtime( LW16_PLUGIN_DIR . 'assets/js/chat-widget.js' ), true );
		wp_localize_script(
			'lw16-chat',
			'LW16Chat',
			array(
				'url'         => esc_url_raw( rest_url( 'lw16/v1/chat/' ) ),
				'datenschutz' => function_exists( 'get_privacy_policy_url' ) ? esc_url_raw( get_privacy_policy_url() ) : '',
			)
		);
	}

	/**
	 * Öffentliche Routen. Zugriff auf einen Chat nur mit dessen Token.
	 */
	public function routes() {
		$open = '__return_true';
		register_rest_route( 'lw16/v1', '/chat/status', array( 'methods' => 'GET', 'callback' => array( $this, 'status' ), 'permission_callback' => $open ) );
		register_rest_route( 'lw16/v1', '/chat/start', array( 'methods' => 'POST', 'callback' => array( $this, 'start' ), 'permission_callback' => $open ) );
		register_rest_route( 'lw16/v1', '/chat/nachricht', array( 'methods' => 'POST', 'callback' => array( $this, 'message' ), 'permission_callback' => $open ) );
		register_rest_route( 'lw16/v1', '/chat/verlauf', array( 'methods' => 'GET', 'callback' => array( $this, 'history' ), 'permission_callback' => $open ) );
	}

	/**
	 * Antwort, die kein Cache speichern darf.
	 *
	 * @param array $data   Daten.
	 * @param int   $status HTTP-Status.
	 * @return WP_REST_Response
	 */
	protected function reply( array $data, $status = 200 ) {
		$res = new WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store, private' );

		return $res;
	}

	/** @return WP_REST_Response */
	protected function fail( $message, $status = 422 ) {
		return $this->reply( array( 'message' => $message ), $status );
	}

	/**
	 * Zähler je Schlüssel.
	 *
	 * @param string $key    Schlüssel.
	 * @param int    $max    Höchstzahl.
	 * @param int    $window Sekunden.
	 * @return bool true, wenn noch erlaubt.
	 */
	protected function allow( $key, $max, $window ) {
		$k = 'lw16_chat_rate_' . md5( $key . wp_salt() );
		$n = (int) get_transient( $k );
		if ( $n >= $max ) {
			return false;
		}
		set_transient( $k, $n + 1, $window );

		return true;
	}

	/**
	 * Chat zum Token im Kopf der Anfrage.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return array|null
	 */
	protected function chat( WP_REST_Request $request ) {
		global $wpdb;
		$token = (string) $request->get_header( 'x_lw16_chat' );
		if ( ! preg_match( '/^[A-Za-z0-9]{40}$/', $token ) || ! self::settings()['aktiv'] ) {
			return null;
		}
		$t = self::table();

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE token_hash = %s", hash( 'sha256', $token ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	/** @return WP_REST_Response */
	public function status() {
		$s = self::settings();

		return $this->reply(
			array(
				'aktiv'       => (bool) $s['aktiv'],
				'online'      => self::online(),
				'begruessung' => $s['begruessung'],
				'abwesend'    => $s['abwesend'],
				'themen'      => $s['bot'] ? array_merge( array_column( $s['themen'], 'titel' ), array( Bot::STATUS_TITEL ) ) : array(),
			)
		);
	}

	/**
	 * Neuen Chat anlegen.
	 *
	 * @param WP_REST_Request $request Anfrage (name, email, text, einwilligung, website, seite).
	 * @return WP_REST_Response
	 */
	public function start( WP_REST_Request $request ) {
		global $wpdb;
		if ( ! self::settings()['aktiv'] ) {
			return $this->fail( __( 'Der Chat ist ausgeschaltet.', 'lindenweg16' ), 403 );
		}
		$in = (array) $request->get_json_params();
		if ( ! empty( $in['website'] ) ) { // Köderfeld.
			return $this->fail( __( 'Senden nicht möglich.', 'lindenweg16' ) );
		}
		$text  = Rules::text( $in['text'] ?? '' );
		$name  = Rules::cut( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 100 );
		$email = sanitize_email( (string) ( $in['email'] ?? '' ) );
		if ( '' === $text ) {
			return $this->fail( __( 'Bitte schreib eine Nachricht.', 'lindenweg16' ) );
		}
		if ( ! empty( $in['email'] ) && ! is_email( $email ) ) {
			return $this->fail( __( 'Bitte prüfe deine E-Mail-Adresse.', 'lindenweg16' ) );
		}
		if ( ! self::online() && '' === $email ) {
			return $this->fail( __( 'Bitte gib deine E-Mail-Adresse an, damit wir antworten können.', 'lindenweg16' ) );
		}
		if ( empty( $in['einwilligung'] ) ) {
			return $this->fail( __( 'Bitte stimme der Speicherung zu.', 'lindenweg16' ) );
		}
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore
		if ( ! $this->allow( 'start' . $ip, 5, HOUR_IN_SECONDS ) ) {
			return $this->fail( __( 'Zu viele neue Chats. Bitte versuche es später.', 'lindenweg16' ), 429 );
		}

		$token = wp_generate_password( 40, false );
		$now   = current_time( 'mysql' );
		$wpdb->insert( // phpcs:ignore WordPress.DB
			self::table(),
			array(
				'token_hash'      => hash( 'sha256', $token ),
				'name'            => $name,
				'email'           => $email,
				'seite'           => Rules::cut( esc_url_raw( (string) ( $in['seite'] ?? '' ) ), 255 ),
				'status'          => 'offen',
				'einwilligung_am' => $now,
				'erstellt_am'     => $now,
				'geaendert_am'    => $now,
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return $this->fail( __( 'Speichern fehlgeschlagen.', 'lindenweg16' ), 500 );
		}
		self::add( $id, 'kunde', $text );

		$headers = $email ? array( 'Reply-To: ' . $email ) : array();
		$sent    = wp_mail(
			KontaktModule::recipient(),
			__( 'Neuer Chat auf der Website', 'lindenweg16' ),
			sprintf( "%s\n%s\n\n%s\n\nAntworten im ERP unter Verkauf → Chat (Nr. %d).", $name ? $name : 'Ohne Namen', $email, $text, $id ),
			$headers
		);
		if ( ! $sent ) {
			Log::attention( 'chat', 'Chat #' . $id . ' gespeichert, aber die Benachrichtigung per Mail ging nicht raus.' );
		}
		do_action( 'lw16_chat_message', $id, $name, $text );
		$this->bot( $id, $email, $text, $ip );

		return $this->reply( array( 'token' => $token ) );
	}

	/**
	 * Weitere Nachricht des Besuchers.
	 *
	 * @param WP_REST_Request $request Anfrage (text).
	 * @return WP_REST_Response
	 */
	public function message( WP_REST_Request $request ) {
		$chat = $this->chat( $request );
		if ( ! $chat ) {
			return $this->fail( __( 'Dieser Chat ist nicht mehr da.', 'lindenweg16' ), 404 );
		}
		$in   = (array) $request->get_json_params();
		$text = Rules::text( $in['text'] ?? '' );
		if ( '' === $text ) {
			return $this->fail( __( 'Bitte schreib eine Nachricht.', 'lindenweg16' ) );
		}
		if ( ! $this->allow( 'msg' . $chat['id'], 30, 10 * MINUTE_IN_SECONDS ) ) {
			return $this->fail( __( 'Bitte warte kurz.', 'lindenweg16' ), 429 );
		}
		self::add( (int) $chat['id'], 'kunde', $text );
		do_action( 'lw16_chat_message', (int) $chat['id'], (string) $chat['name'], $text );
		$this->bot( (int) $chat['id'], (string) $chat['email'], $text, isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '' ); // phpcs:ignore

		return $this->reply( array( 'ok' => true ) );
	}

	/**
	 * Feste Antwort des Chatbots, falls eine passt.
	 *
	 * @param int    $chat_id Chat.
	 * @param string $email   Adresse aus dem Chat.
	 * @param string $text    Nachricht des Besuchers.
	 * @param string $ip      IP für die Begrenzung der Abfragen.
	 */
	protected function bot( $chat_id, $email, $text, $ip ) {
		global $wpdb;
		$s = self::settings();
		if ( ! $s['bot'] ) {
			return;
		}
		$m = self::messages_table();
		// Sobald ein Mensch geantwortet hat, schweigt der Bot.
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$m} WHERE chat_id = %d AND von = 'team' LIMIT 1", $chat_id ) ) ) { // phpcs:ignore WordPress.DB
			return;
		}
		$last  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT text FROM {$m} WHERE chat_id = %d AND von = 'bot' ORDER BY id DESC LIMIT 1", $chat_id ) ); // phpcs:ignore WordPress.DB
		$nummer = Bot::order_number( $text );
		$mail   = Bot::email( $text );
		$folge  = 0 === strpos( $last, Bot::FRAGE ) || Bot::NICHT === $last;

		if ( Bot::asks_status( $text ) || Bot::matches( $text, Bot::STATUS_TITEL ) || ( $folge && ( $nummer || $mail ) ) ) {
			// Nummer und Adresse dürfen aus früheren Nachrichten dieses Chats kommen.
			$alle = (array) $wpdb->get_col( $wpdb->prepare( "SELECT text FROM {$m} WHERE chat_id = %d AND von = 'kunde' ORDER BY id DESC LIMIT 6", $chat_id ) ); // phpcs:ignore WordPress.DB
			foreach ( $alle as $alt ) {
				$nummer = $nummer ? $nummer : Bot::order_number( $alt );
				$mail   = $mail ? $mail : Bot::email( $alt );
			}
			$mail = $mail ? $mail : $email;
			if ( ! $nummer || ! $mail ) {
				self::add( $chat_id, 'bot', Bot::FRAGE . ( $mail ? '.' : ' und die E-Mail-Adresse der Bestellung.' ) );
				return;
			}
			if ( ! $this->allow( 'status' . $ip, 10, HOUR_IN_SECONDS ) ) {
				return;
			}
			self::add( $chat_id, 'bot', self::order_status( $nummer, $mail ) );
			return;
		}

		$antwort = Bot::answer( $text, $s['themen'] );
		// Dieselbe Antwort nicht zweimal: dann hat sie nicht geholfen.
		if ( '' !== $antwort && ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$m} WHERE chat_id = %d AND von = 'bot' AND text = %s LIMIT 1", $chat_id, $antwort ) ) ) { // phpcs:ignore WordPress.DB
			self::add( $chat_id, 'bot', $antwort );
		}
	}

	/**
	 * Stand einer Bestellung, nur wenn Nummer und Adresse zusammenpassen.
	 *
	 * @param int    $nummer Bestellnummer.
	 * @param string $email  Rechnungsadresse.
	 * @return string
	 */
	protected static function order_status( $nummer, $email ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $nummer ) : false;
		if ( ! $order || ! method_exists( $order, 'get_billing_email' ) || 0 !== strcasecmp( (string) $order->get_billing_email(), $email ) ) {
			return Bot::NICHT;
		}

		return sprintf( 'Deine Bestellung #%1$s hat den Status „%2$s“. Wenn du mehr wissen willst, schreib einfach weiter.', $order->get_order_number(), wc_get_order_status_name( $order->get_status() ) );
	}

	/**
	 * Nachrichten ab einer Nummer. Interne Notizen bleiben im ERP.
	 *
	 * @param WP_REST_Request $request Anfrage (nach, gelesen).
	 * @return WP_REST_Response
	 */
	public function history( WP_REST_Request $request ) {
		global $wpdb;
		$chat = $this->chat( $request );
		if ( ! $chat ) {
			return $this->fail( __( 'Dieser Chat ist nicht mehr da.', 'lindenweg16' ), 404 );
		}
		$m    = self::messages_table();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, von, text, erstellt_am FROM {$m} WHERE chat_id = %d AND id > %d AND von <> 'notiz' ORDER BY id LIMIT 200", $chat['id'], (int) $request->get_param( 'nach' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$last = $rows ? (int) end( $rows )['id'] : 0;
		if ( $request->get_param( 'gelesen' ) && $last > (int) $chat['kunde_gelesen'] ) {
			$wpdb->update( self::table(), array( 'kunde_gelesen' => $last ), array( 'id' => $chat['id'] ) ); // phpcs:ignore WordPress.DB
		}

		return $this->reply( array( 'nachrichten' => $rows, 'gelesen' => (int) $chat['kunde_gelesen'], 'online' => self::online() ) );
	}

	/**
	 * Nachricht speichern. Eine Kundennachricht öffnet den Chat wieder.
	 *
	 * @param int    $chat_id Chat.
	 * @param string $von     kunde | team | notiz.
	 * @param string $text    Geprüfter Text.
	 * @param int    $user_id Person im ERP.
	 * @return int Nummer der Nachricht.
	 */
	public static function add( $chat_id, $von, $text, $user_id = 0 ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->insert( self::messages_table(), array( 'chat_id' => $chat_id, 'von' => $von, 'text' => $text, 'user_id' => $user_id, 'erstellt_am' => $now ) ); // phpcs:ignore WordPress.DB
		$id = (int) $wpdb->insert_id;

		$update = array( 'geaendert_am' => $now );
		if ( 'kunde' === $von ) {
			$update['status'] = 'offen';
		}
		$wpdb->update( self::table(), $update, array( 'id' => $chat_id ) ); // phpcs:ignore WordPress.DB
		if ( 'team' === $von ) {
			wp_schedule_single_event( time() + self::MAIL_DELAY, self::MAIL_HOOK, array( $id ) );
		}

		return $id;
	}

	/**
	 * Ungelesene Antwort per Mail nachschicken.
	 *
	 * @param int $message_id Nachricht.
	 */
	public static function send_unread( $message_id ) {
		global $wpdb;
		$m   = self::messages_table();
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT m.id, m.text, c.email, c.kunde_gelesen FROM {$m} m JOIN {$t} c ON c.id = m.chat_id WHERE m.id = %d AND m.von = 'team'", $message_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row || ! is_email( $row['email'] ) || (int) $row['kunde_gelesen'] >= (int) $row['id'] ) {
			return;
		}
		$firma = (string) Settings::get( 'firma_name', '' );
		$firma = $firma ? $firma : (string) get_bloginfo( 'name' );
		$sent  = wp_mail(
			$row['email'],
			sprintf( __( 'Antwort auf deinen Chat bei %s', 'lindenweg16' ), $firma ),
			$row['text'] . "\n\n–\n" . __( 'Du kannst direkt auf diese Mail antworten.', 'lindenweg16' ) . "\n" . $firma . "\n" . home_url( '/' ),
			array( 'Reply-To: ' . KontaktModule::recipient() )
		);
		if ( ! $sent ) {
			Log::attention( 'chat', 'Chat-Antwort #' . (int) $row['id'] . ' ging nicht per Mail raus.' );
		}
	}

	/**
	 * Chat samt Nachrichten löschen.
	 *
	 * @param int $id Chat.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( self::messages_table(), array( 'chat_id' => (int) $id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Alte erledigte Chats entfernen.
	 */
	public static function cleanup() {
		global $wpdb;
		$t     = self::table();
		$limit = gmdate( 'Y-m-d H:i:s', strtotime( '-' . self::MONATE . ' months', current_time( 'timestamp' ) ) ); // phpcs:ignore WordPress.DateTime
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'erledigt' AND geaendert_am < %s LIMIT 500", $limit ) ) as $id ) { // phpcs:ignore WordPress.DB
			self::delete( $id );
		}
	}

	/**
	 * Chats einer Adresse.
	 *
	 * @param string $email Adresse.
	 * @return int[]
	 */
	protected static function ids_for( $email ) {
		global $wpdb;
		$email = sanitize_email( (string) $email );
		if ( '' === $email ) {
			return array();
		}
		$t = self::table();

		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE email = %s", $email ) ) ); // phpcs:ignore WordPress.DB
	}

	/** DSGVO-Löschung. */
	public static function eraser( $erasers ) {
		$erasers['lw16-chat'] = array(
			'eraser_friendly_name' => __( 'Chats', 'lindenweg16' ),
			'callback'             => static function ( $email ) {
				$ids = self::ids_for( $email );
				array_map( array( __CLASS__, 'delete' ), $ids );

				return array( 'items_removed' => (bool) $ids, 'items_retained' => false, 'messages' => array(), 'done' => true );
			},
		);

		return $erasers;
	}

	/** DSGVO-Auskunft. */
	public static function exporter( $exporters ) {
		$exporters['lw16-chat'] = array(
			'exporter_friendly_name' => __( 'Chats', 'lindenweg16' ),
			'callback'               => static function ( $email ) {
				global $wpdb;
				$m    = self::messages_table();
				$data = array();
				foreach ( self::ids_for( $email ) as $id ) {
					$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT von, text, erstellt_am FROM {$m} WHERE chat_id = %d AND von <> 'notiz' ORDER BY id", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
					$data[] = array(
						'group_id'    => 'lw16-chat',
						'group_label' => __( 'Chats', 'lindenweg16' ),
						'item_id'     => 'chat-' . $id,
						'data'        => array_map(
							static function ( $r ) {
								return array( 'name' => $r['erstellt_am'] . ' ' . $r['von'], 'value' => $r['text'] );
							},
							$rows
						),
					);
				}

				return array( 'data' => $data, 'done' => true );
			},
		);

		return $exporters;
	}
}
