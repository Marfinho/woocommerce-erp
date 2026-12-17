<?php
/**
 * Warenkorbabbrecher-Erfassung und Erinnerungs-Mails.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Retention;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Settings;
use Lindenweg16\Core\Scheduler;
use Lindenweg16\Core\MailTemplate;

/**
 * Erfasst nur Warenkörbe mit bekannter E-Mail (kein anonymes Tracking) und
 * verschickt per Action Scheduler ein bis zwei Erinnerungen.
 */
class CartTracking {

	const CART_KEY = 'lw16_recovery_cart_key';
	const GRANT    = 'lw16_mystery_grant';
	const COUPON   = 'lw16-mystery-rabatt';

	private $restoring = false;

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		// Bei Cart-Änderungen den Snapshot aktualisieren.
		add_action( 'woocommerce_cart_updated', array( $this, 'capture' ) );
		// E-Mail-Eingabe im Checkout erfassen.
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'capture_from_checkout' ) );
		add_action( 'woocommerce_cart_emptied', array( $this, 'forget_cart' ) );
		add_action( 'woocommerce_cart_item_removed', array( $this, 'forget_empty_cart' ) );
		add_action( 'template_redirect', array( $this, 'recover_cart' ), 9 );
		add_filter( 'woocommerce_get_shop_coupon_data', array( $this, 'mystery_coupon' ), 10, 2 );
		add_filter( 'woocommerce_coupon_message', array( $this, 'mystery_coupon_message' ), 10, 3 );
		// Umwandlung bei Bestellung markieren.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'mark_converted' ), 10, 1 );
		// Die Block-Kasse löst den klassischen Haken nicht aus.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'mark_converted' ), 10, 1 );
		// Cron-Erinnerungen.
		add_action( Scheduler::HOOK_CART_REMINDERS, array( $this, 'send_reminders' ) );
	}

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_cart_tracking';
	}

	/**
	 * Aktuelle Kunden-E-Mail ermitteln (eingeloggt oder Checkout-Session).
	 *
	 * @return string
	 */
	protected function current_email() {
		if ( is_user_logged_in() ) {
			$u = wp_get_current_user();
			return $u->user_email;
		}
		if ( WC()->customer ) {
			$mail = WC()->customer->get_billing_email();
			if ( $mail ) {
				return $mail;
			}
		}
		return '';
	}

	/**
	 * Warenkorb erfassen/aktualisieren – nur mit bekannter E-Mail.
	 */
	public function capture() {
		if ( $this->restoring || is_admin() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		if ( WC()->cart->is_empty() ) {
			return;
		}
		$email = $this->current_email();
		if ( ! is_email( $email ) ) {
			return;
		}
		$this->store( $email );
	}

	/**
	 * E-Mail aus dem Checkout-Review übernehmen.
	 *
	 * @param string $post_data Serialisierte Formulardaten.
	 */
	public function capture_from_checkout( $post_data ) {
		// Dieser Haken laeuft in der AJAX-Antwort, aus der WooCommerce die
		// Bestelluebersicht samt Versandart-Auswahl neu aufbaut. Alles, was
		// hier eine Warnung oder Ausgabe erzeugt, zerstoert die Antwort - und
		// dann bleibt die Versandart ungesetzt, obwohl der Kunde alles
		// ausgefuellt hat. Deshalb hier ausdruecklich still und defensiv.
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}

		$data = array();
		parse_str( (string) $post_data, $data );

		$email = isset( $data['billing_email'] ) ? sanitize_email( $data['billing_email'] ) : $this->current_email();

		if ( is_email( $email ) ) {
			$this->store( $email );
		}
	}

	/**
	 * Snapshot speichern (ein Datensatz je Warenkorb).
	 *
	 * @param string $email Kunden-E-Mail.
	 */
	protected function store( $email ) {
		global $wpdb;

		if ( ! WC()->session || ! self::table_exists() ) {
			return;
		}

		// Datenbankfehler nie ausgeben: Im Checkout landet die Ausgabe sonst
		// mitten in der JSON-Antwort.
		$show_errors = $wpdb->hide_errors();

		$snapshot = array();
		$payload  = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$snapshot[] = array(
				'product_id'   => $item['product_id'],
				'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
				'name'         => isset( $item['data'] ) ? $item['data']->get_name() : '',
				'qty'          => $item['quantity'],
			);
			// Produktobjekte und berechnete Beträge baut WooCommerce neu auf.
			$payload[] = array_diff_key( $item, array_flip( array( 'data', 'key', 'data_hash', 'line_total', 'line_tax', 'line_subtotal', 'line_subtotal_tax', 'line_tax_data' ) ) );
		}

		$cart_key = WC()->session->get( self::CART_KEY );
		if ( ! $cart_key ) {
			$cart_key = wp_generate_uuid4();
			WC()->session->set( self::CART_KEY, $cart_key );
		}

		$cart_snapshot = wp_json_encode( $snapshot );
		$cart_payload  = wp_json_encode( $payload );
		$existing      = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE cart_key = %s', $cart_key ) ); // phpcs:ignore
		if ( ! $existing ) {
			// Übernimmt einen vorhandenen Snapshot beim nächsten Besuch des Kunden.
			$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE email = %s AND cart_key IS NULL AND umgewandelt = 0 AND cart_snapshot = %s ORDER BY id DESC LIMIT 1', $email, $cart_snapshot ) ); // phpcs:ignore
		}

		// Ein eingelöster Rabatt bleibt bei Änderungen am selben Warenkorb bestehen.
		if ( $existing && ( $existing->umgewandelt || $existing->mystery_claimed || ( $existing->erinnert_am && $existing->email === $email && $existing->cart_payload === $cart_payload ) ) ) {
			if ( $show_errors ) {
				$wpdb->show_errors();
			}
			return;
		}

		$data = array(
			'email'         => $email,
			'user_id'       => get_current_user_id() ?: null,
			'cart_snapshot' => $cart_snapshot,
			'cart_key'      => $cart_key,
			'cart_payload'  => $cart_payload ?: null,
			'erstellt_am'   => current_time( 'mysql' ),
		);

		if ( $existing ) {
			// Aktualisieren und Erinnerungs-Timer zurücksetzen.
			$where = array( 'id' => $existing->id, 'cart_key' => $existing->cart_key, 'umgewandelt' => 0, 'mystery_claimed' => 0 );
			$wpdb->update(
				self::table(),
				array_merge( $data, array( 'erinnert_am' => null, 'zweite_erinnerung_am' => null ) ),
				$where
			);
		} else {
			$wpdb->insert( self::table(), $data, array( '%s', '%d', '%s', '%s', '%s', '%s' ) );
		}

		if ( $show_errors ) {
			$wpdb->show_errors();
		}
	}

	/**
	 * Das Entfernen der letzten Position beginnt einen neuen Warenkorb.
	 */
	public function forget_empty_cart() {
		if ( WC()->cart->is_empty() ) {
			$this->forget_cart();
		}
	}

	public function forget_cart() {
		if ( $this->restoring || ! WC()->session ) {
			return;
		}

		$cart_key = WC()->session->get( self::CART_KEY );
		if ( $cart_key && self::table_exists() ) {
			global $wpdb;
			$wpdb->delete( self::table(), array( 'cart_key' => $cart_key, 'umgewandelt' => 0, 'mystery_claimed' => 0 ) );
		}
		WC()->session->set( self::CART_KEY, null );
		WC()->session->set( self::GRANT, null );
		if ( WC()->cart->has_discount( self::COUPON ) ) {
			WC()->cart->remove_coupon( self::COUPON );
		}
	}

	private function recovery_signature( $row ) {
		return hash_hmac( 'sha256', $row->cart_key . '|' . strtolower( $row->email ), wp_salt( 'auth' ) );
	}

	/**
	 * Der virtuelle Gutschein ist nur in der WooCommerce-Sitzung des
	 * aktivierten Warenkorbs gültig.
	 */
	public function mystery_coupon( $data, $code ) {
		if ( self::COUPON !== $code || ! WC()->session ) {
			return $data;
		}

		$grant = WC()->session->get( self::GRANT );
		if ( ! $grant || $grant['cart'] !== WC()->session->get( self::CART_KEY ) ) {
			return $data;
		}

		return array( 'discount_type' => 'percent', 'amount' => $grant['percent'] );
	}

	public function mystery_coupon_message( $message, $message_code, $coupon ) {
		if ( \WC_Coupon::WC_COUPON_SUCCESS !== $message_code || self::COUPON !== $coupon->get_code() || ! $coupon->get_virtual() ) {
			return $message;
		}

		/* translators: %d is the percentage discount. */
		return sprintf( __( 'Dein Mystery-Rabatt beträgt %d %% und wurde angewendet.', 'lindenweg16' ), $coupon->get_amount() );
	}

	/**
	 * Öffnet den verlinkten Warenkorb und aktiviert den Gutschein einmalig.
	 */
	public function recover_cart() {
		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		if ( ! in_array( $method, array( 'GET', 'POST' ), true ) || ! isset( $_GET['lw16_cart'], $_GET['lw16_key'] ) || ! is_cart() || ! WC()->cart || ! WC()->session ) {
			return;
		}

		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		$cart_key  = is_string( $_GET['lw16_cart'] ) ? wp_unslash( $_GET['lw16_cart'] ) : '';
		$signature = is_string( $_GET['lw16_key'] ) ? wp_unslash( $_GET['lw16_key'] ) : '';
		$cart_url  = wc_get_cart_url();
		if ( ! wp_is_uuid( $cart_key, 4 ) || ! preg_match( '/^[a-f0-9]{64}$/D', $signature ) || ! self::table_exists() ) {
			wp_safe_redirect( $cart_url );
			exit;
		}

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE cart_key = %s AND umgewandelt = 0', $cart_key ) ); // phpcs:ignore
		if ( ! $row || ! hash_equals( $this->recovery_signature( $row ), $signature ) ) {
			wp_safe_redirect( $cart_url );
			exit;
		}

		$same_cart = WC()->session->get( self::CART_KEY ) === $cart_key && ! WC()->cart->is_empty();
		$grant     = WC()->session->get( self::GRANT );
		if ( $row->mystery_claimed && $same_cart && ( $grant['cart'] ?? '' ) === $cart_key ) {
			wp_safe_redirect( $cart_url );
			exit;
		}

		$account_matches = $row->user_id ? (int) $row->user_id === get_current_user_id() : 0 === strcasecmp( $row->email, $this->current_email() );
		if ( $row->mystery_claimed || ! wc_coupons_enabled() || ( ! $same_cart && is_user_logged_in() && ! $account_matches ) ) {
			wc_add_notice( __( 'Dieser Mystery-Rabatt ist für Deinen Warenkorb nicht verfügbar.', 'lindenweg16' ), 'notice' );
		} elseif ( ! $same_cart && ! WC()->cart->is_empty() ) {
			wc_add_notice( __( 'Der Mystery-Rabatt gehört zu Deinem früheren Warenkorb. Dein aktueller Warenkorb ist noch gefüllt.', 'lindenweg16' ), 'notice' );
		} else {
			// Auf einem neuen Gerät verbrauchen Link-Vorschauen den Rabatt nicht.
			if ( ! $same_cart && 'POST' !== $method ) {
				$url = add_query_arg( array( 'lw16_cart' => $cart_key, 'lw16_key' => $signature ), $cart_url );
				wp_die(
					'<form method="post" action="' . esc_url( $url ) . '"><button type="submit">' . esc_html__( 'Warenkorb öffnen und Mystery-Rabatt entdecken', 'lindenweg16' ) . '</button></form>',
					esc_html__( 'Dein Mystery-Rabatt', 'lindenweg16' ),
					array( 'response' => 200 )
				);
			}

			$this->activate_mystery( $row, $same_cart );
		}

		wp_safe_redirect( $cart_url, 303 );
		exit;
	}

	private function activate_mystery( $row, $same_cart ) {
		global $wpdb;
		$cart    = WC()->cart;
		$session = WC()->session;

		$this->restoring = true;
		try {
			if ( ! $same_cart && ! $this->restore_items( $row ) ) {
				wc_add_notice( __( 'Dein früherer Warenkorb konnte nicht wiederhergestellt werden.', 'lindenweg16' ), 'notice' );
				return;
			}

			// Nur ein Aufruf kann den Rabatt reservieren. Der erste Wert bleibt
			// auch bei einem erneuten Versuch nach einem Gutscheinfehler erhalten.
			$percent = $row->mystery_percent ? (int) $row->mystery_percent : random_int( 5, 10 );
			$claimed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET mystery_percent = COALESCE(mystery_percent, %d), mystery_claimed = 1 WHERE id = %d AND email = %s AND umgewandelt = 0 AND mystery_claimed = 0', $percent, $row->id, $row->email ) ); // phpcs:ignore
			if ( 1 !== $claimed ) {
				if ( ! $same_cart ) {
					$cart->empty_cart( false );
				}
				return;
			}

			$percent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT mystery_percent FROM ' . self::table() . ' WHERE id = %d', $row->id ) ); // phpcs:ignore
			$old_key = $session->get( self::CART_KEY );
			$session->set( self::CART_KEY, $row->cart_key );
			$session->set( self::GRANT, array( 'cart' => $row->cart_key, 'percent' => $percent ) );
			if ( $percent < 5 || $percent > 10 || ! $cart->apply_coupon( self::COUPON ) ) {
				$session->set( self::CART_KEY, $old_key );
				$session->set( self::GRANT, null );
				$wpdb->update( self::table(), array( 'mystery_claimed' => 0 ), array( 'id' => $row->id ) );
				if ( ! $same_cart ) {
					$cart->empty_cart( false );
				}
				return;
			}

			$wpdb->update( self::table(), array( 'cart_payload' => null ), array( 'id' => $row->id ) );
			$session->set_customer_session_cookie( true );
			$cart->calculate_totals();
		} finally {
			$this->restoring = false;
		}
	}

	private function restore_items( $row ) {
		$items = json_decode( (string) $row->cart_payload, true );
		if ( empty( $items ) || ! is_array( $items ) ) {
			return false;
		}

		foreach ( $items as $item ) {
			$product_id = (int) $item['product_id'];
			$quantity   = $item['quantity'];
			$variation  = (int) $item['variation_id'];
			$attributes = $item['variation'];
			$data       = array_diff_key( $item, array_flip( array( 'product_id', 'quantity', 'variation_id', 'variation' ) ) );
			// Bereits verarbeitete Angaben wie eine personalisierte Gutschein-Nachricht wiederverwenden.
			$restore_data = static function ( $current ) use ( $data ) {
				return array_replace( $current, $data );
			};
			add_filter( 'woocommerce_add_cart_item_data', $restore_data, PHP_INT_MAX );
			try {
				$added = WC()->cart->add_to_cart( $product_id, $quantity, $variation, wp_slash( $attributes ), $data );
			} finally {
				remove_filter( 'woocommerce_add_cart_item_data', $restore_data, PHP_INT_MAX );
			}
			if ( ! $added ) {
				WC()->cart->empty_cart( false );
				return false;
			}
		}
		return true;
	}

	/**
	 * Gibt es die Tabelle überhaupt?
	 *
	 * Einmal je Aufruf geprüft und gemerkt. Ohne diese Prüfung liefe im
	 * Checkout bei jedem Tastendruck eine Abfrage gegen eine fehlende
	 * Tabelle – mit sichtbarer Fehlermeldung, sobald WP_DEBUG an ist.
	 *
	 * @return bool
	 */
	protected static function table_exists() {
		static $exists = null;

		if ( null !== $exists ) {
			return $exists;
		}

		global $wpdb;

		$table  = self::table();
		$exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return $exists;
	}

	/**
	 * Bei Bestellung den Warenkorb als umgewandelt markieren.
	 *
	 * @param int|\WC_Order $order_id Bestell-ID oder Bestellung (Block-Kasse).
	 */
	public function mark_converted( $order_id ) {
		$order = $order_id instanceof \WC_Order ? $order_id : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$email = $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			return;
		}
		global $wpdb;
		$cart_key = WC()->session ? WC()->session->get( self::CART_KEY, '' ) : '';
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET umgewandelt = 1, cart_payload = NULL WHERE umgewandelt = 0 AND (cart_key = %s OR (cart_key IS NULL AND email = %s))', $cart_key, $email ) ); // phpcs:ignore
	}

	/**
	 * Cron: fällige Erinnerungen verschicken.
	 */
	public function send_reminders() {
		global $wpdb;
		$erste_frist  = (float) Settings::get( 'cart_erinnerung_1_stunden', 3 );
		$zweite_frist = (float) Settings::get( 'cart_erinnerung_2_stunden', 48 );

		// erstellt_am steht in lokaler Zeit (store(), current_time) - die
		// Grenzen deshalb ebenfalls lokal rechnen. Mit time() (GMT) kamen
		// die Erinnerungen um den Zeitzonenversatz zu spaet.
		$jetzt = current_time( 'timestamp' );

		// Erste Erinnerung.
		$grenze1 = gmdate( 'Y-m-d H:i:s', $jetzt - $erste_frist * HOUR_IN_SECONDS );
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE umgewandelt = 0 AND mystery_claimed = 0 AND erinnert_am IS NULL AND erstellt_am <= %s LIMIT 50', $grenze1 ) ); // phpcs:ignore
		foreach ( $rows as $row ) {
			if ( $this->has_ordered_since( $row ) ) {
				$wpdb->update( self::table(), array( 'umgewandelt' => 1, 'cart_payload' => null ), array( 'id' => $row->id ) );
				continue;
			}
			$this->send_mail( $row, 1 );
			$wpdb->update( self::table(), array( 'erinnert_am' => current_time( 'mysql' ) ), array( 'id' => $row->id ) );
		}

		// Zweite Erinnerung.
		if ( $zweite_frist > 0 ) {
			$grenze2 = gmdate( 'Y-m-d H:i:s', $jetzt - $zweite_frist * HOUR_IN_SECONDS );
			$rows2   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE umgewandelt = 0 AND mystery_claimed = 0 AND erinnert_am IS NOT NULL AND zweite_erinnerung_am IS NULL AND erstellt_am <= %s LIMIT 50', $grenze2 ) ); // phpcs:ignore
			foreach ( $rows2 as $row ) {
				if ( $this->has_ordered_since( $row ) ) {
					$wpdb->update( self::table(), array( 'umgewandelt' => 1, 'cart_payload' => null ), array( 'id' => $row->id ) );
					continue;
				}
				$this->send_mail( $row, 2 );
				$wpdb->update( self::table(), array( 'zweite_erinnerung_am' => current_time( 'mysql' ) ), array( 'id' => $row->id ) );
			}
		}
	}

	/**
	 * Sicherheitsnetz: Gibt es seit dem Warenkorb schon eine Bestellung dieser E-Mail?
	 *
	 * @param object $row Datensatz.
	 * @return bool
	 */
	protected function has_ordered_since( $row ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}
		$orders = wc_get_orders(
			array(
				'billing_email' => $row->email,
				'date_created'  => '>=' . strtotime( $row->erstellt_am ),
				'limit'         => 1,
				'return'        => 'ids',
				'status'        => array( 'pending', 'on-hold', 'processing', 'kommissioniert', 'completed' ),
			)
		);
		return ! empty( $orders );
	}

	/**
	 * Erinnerungs-Mail verschicken.
	 *
	 * @param object $row   Datensatz.
	 * @param int    $stufe 1 oder 2.
	 */
	protected function send_mail( $row, $stufe ) {
		$items = json_decode( (string) $row->cart_snapshot, true );
		if ( empty( $items ) ) {
			return;
		}
		$liste   = '';
		$artikel = array();
		foreach ( $items as $it ) {
			$liste .= '- ' . $it['name'] . ' x' . $it['qty'] . "\n";
			$artikel[] = self::item_details( $it );
		}
		$template_key = 1 === $stufe ? 'cart_erinnerung_1' : 'cart_erinnerung_2';
		$recovery_url = empty( $row->cart_key ) || ! wc_coupons_enabled() ? '' : add_query_arg(
			array( 'lw16_cart' => $row->cart_key, 'lw16_key' => $this->recovery_signature( $row ) ),
			wc_get_cart_url()
		);
		MailTemplate::send(
			$row->email,
			$template_key,
			array(
				'{artikelliste}' => $liste,
				'{shop_url}'     => $recovery_url ?: wc_get_cart_url(),
			),
			array(),
			array(
				'cart_mystery_url' => $recovery_url,
				'items' => array(
					'text' => $liste,
					'list' => $artikel,
				),
			)
		);
	}

	/**
	 * Bild, Link und aktueller Preis eines Artikels aus dem Snapshot – damit das
	 * Theme die Liste als Karte wie in der Bestellübersicht zeigen kann.
	 *
	 * @param array $it Snapshot-Eintrag (product_id, name, qty).
	 * @return array{name:string,qty:int,url:string,image:string,price:float|null}
	 */
	protected static function item_details( array $it ) {
		$qty     = max( 1, (int) ( $it['qty'] ?? 1 ) );
		$details = array(
			'name'  => (string) ( $it['name'] ?? '' ),
			'qty'   => $qty,
			'url'   => '',
			'image' => '',
			'price' => null,
		);

		// Variante (Farbe …) für Bild und Preis, sonst das Produkt; ältere Snapshots haben keine Varianten-ID.
		$id      = ! empty( $it['variation_id'] ) ? (int) $it['variation_id'] : (int) ( $it['product_id'] ?? 0 );
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( ! $product ) {
			return $details;
		}

		$details['url'] = (string) $product->get_permalink();
		$image_id       = (int) $product->get_image_id();
		if ( $image_id ) {
			$details['image'] = (string) wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' );
		}
		$preis = wc_get_price_to_display( $product );
		if ( is_numeric( $preis ) && (float) $preis > 0 ) {
			$details['price'] = (float) $preis * $qty;
		}

		return $details;
	}
}
