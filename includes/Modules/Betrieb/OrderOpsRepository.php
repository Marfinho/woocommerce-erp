<?php
/**
 * Betriebliche Zusatzdaten zu Bestellungen.
 *
 * Warenkorbwert, Datum, PLZ und Positionen werden nicht dupliziert – die
 * kommen aus WooCommerce. Hier steht nur, was WooCommerce nicht kennt.
 * Bestellungen außerhalb des Shops (Fachhandel, Barverkauf) tragen stattdessen
 * eigene Werte und eigene Positionen.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Lesen und Schreiben der Bestelldaten.
 */
class OrderOpsRepository {

	use SanitizesInput;

	const CUSTOMER_TYPES  = array( 'B2C', 'B2B', 'Verein', 'Presse' );
	const CHANNELS        = array( 'Shop', 'Etsy', 'Fachhandel', 'vor Ort', 'Verein', 'Sonstiges' );
	const PRICE_LEVELS    = array( 'uvp', 'haendler', 'verein', 'muster' );
	const INVOICE_STATUS  = array( 'offen', 'berechnet', 'bezahlt', 'storniert' );
	const ORDER_STATUS    = array( 'entwurf', 'bestaetigt', 'storniert' );

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_order_ops';
	}

	/**
	 * Tabellenname der Positionen.
	 *
	 * @return string
	 */
	public static function items_table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_order_op_items';
	}

	/**
	 * Bestellungen holen.
	 *
	 * @param array $args Filter.
	 * @return array
	 */
	public static function all( array $args = array() ) {
		global $wpdb;

		$table  = self::table();
		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['contact_id'] ) ) {
			$where[]  = 'contact_id = %d';
			$params[] = (int) $args['contact_id'];
		}
		// Nur Bestellungen, die einem Kontakt zugeordnet sind (Händler-Kennzahlen):
		// Die Shop-Bestellungen ohne Kontakt müssen dafür nicht geladen werden.
		if ( ! empty( $args['with_contact'] ) ) {
			$where[] = 'contact_id IS NOT NULL AND contact_id > 0';
		}
		if ( ! empty( $args['invoice_status'] ) ) {
			$where[]  = 'invoice_status = %s';
			$params[] = (string) $args['invoice_status'];
		}
		if ( ! empty( $args['order_status'] ) ) {
			$where[]  = 'order_status = %s';
			$params[] = (string) $args['order_status'];
		}

		$sql      = "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d';
		$params[] = isset( $args['limit'] ) ? (int) $args['limit'] : 200;

		return $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Eine Bestellung holen.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function find( $id ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Datensatz zu einer WooCommerce-Bestellung.
	 *
	 * @param int $wc_order_id Bestellung.
	 * @return array|null
	 */
	public static function find_by_order( $wc_order_id ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE wc_order_id = %d", (int) $wc_order_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Positionen einer manuellen Bestellung.
	 *
	 * @param int $order_op_id Bestellung.
	 * @return array
	 */
	public static function items( $order_op_id ) {
		global $wpdb;
		$table = self::items_table();
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE order_op_id = %d ORDER BY id ASC", (int) $order_op_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Datensatz zu einer WooCommerce-Bestellung sicherstellen.
	 *
	 * @param int $wc_order_id Bestellung.
	 * @return int ID.
	 */
	public static function ensure_for_order( $wc_order_id ) {
		global $wpdb;

		$existing = self::find_by_order( $wc_order_id );
		if ( $existing ) {
			return (int) $existing['id'];
		}

		$data = array(
			'wc_order_id'    => (int) $wc_order_id,
			'customer_type'  => 'B2C',
			'channel'        => 'Shop',
			'price_level'    => 'uvp',
			'invoice_status' => 'bezahlt',
			'order_status'   => 'bestaetigt',
			'created_at'     => current_time( 'mysql', true ),
			'created_by'     => get_current_user_id(),
		);

		if ( false === $wpdb->insert( self::table(), $data ) ) {
			return 0;
		}

		$id = (int) $wpdb->insert_id;
		BetriebAudit::record( 'create', 'order_ops', $id, null, $data );

		return $id;
	}

	/**
	 * Betriebsfelder einer Bestellung speichern.
	 *
	 * @param int    $id     ID.
	 * @param array  $input  Eingaben.
	 * @param string $reason Begründung.
	 * @return bool
	 */
	public static function update_fields( $id, array $input, $reason = '' ) {
		global $wpdb;

		$before = self::find( $id );
		if ( ! $before ) {
			return false;
		}

		$data = array(
			'handling_minutes'     => self::decimal( $input, 'handling_minutes' ),
			'personalized'         => self::flag( $input, 'personalized' ),
			'shipping_method'      => self::text( $input, 'shipping_method' ),
			'shipping_cost_actual' => self::decimal( $input, 'shipping_cost_actual' ),
			'returned'             => self::flag( $input, 'returned' ),
			'complaint'            => self::flag( $input, 'complaint' ),
			'review_received'      => self::enum( $input, 'review_received', array( 'ja', 'nein', 'offen' ), 'offen' ),
			'customer_type'        => in_array( isset( $input['customer_type'] ) ? $input['customer_type'] : '', self::CUSTOMER_TYPES, true ) ? $input['customer_type'] : $before['customer_type'],
			'channel'              => in_array( isset( $input['channel'] ) ? $input['channel'] : '', self::CHANNELS, true ) ? $input['channel'] : $before['channel'],
			'price_level'          => self::enum( $input, 'price_level', self::PRICE_LEVELS, $before['price_level'] ),
			'payment_terms_days'   => self::int_or( $input, 'payment_terms_days', 0 ),
			'invoice_status'       => self::enum( $input, 'invoice_status', self::INVOICE_STATUS, $before['invoice_status'] ),
			'invoice_date'         => self::date( $input, 'invoice_date' ),
			'paid_date'            => self::date( $input, 'paid_date' ),
			'note'                 => isset( $input['note'] ) ? sanitize_textarea_field( $input['note'] ) : null,
			'contact_id'           => self::int_or( $input, 'contact_id', 0 ) ? self::int_or( $input, 'contact_id', 0 ) : null,
			'updated_at'           => current_time( 'mysql', true ),
		);

		// Ein Geschäftskunde ohne Kontakt lässt sich später keiner Akte
		// zuordnen – dann ist die B2B-Auswertung wertlos.
		if ( 'B2C' !== $data['customer_type'] && ! $data['contact_id'] ) {
			return false;
		}

		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
		BetriebAudit::record( 'update', 'order_ops', (int) $id, $before, $data, $reason );

		// Von Hand auf „bezahlt“ gesetzt: Zahlungseingang der Auftragsrechnung buchen.
		if ( 'bezahlt' === $data['invoice_status'] && ! empty( $data['paid_date'] ) ) {
			\Lindenweg16\Modules\Accounting\BuchungRepository::create_from_auftrag_zahlung( (int) $id, (string) $data['paid_date'] );
		}

		return true;
	}

	/**
	 * Manuelle Bestellung anlegen (Fachhandel, Barverkauf, Nachbestellung).
	 *
	 * @param array $data       Kopfdaten.
	 * @param array $items      Positionen mit article_id, qty, unit_price_gross.
	 * @param bool  $book_stock Lagerabgänge mitbuchen. Bei der Kommissions-
	 *                          abrechnung ist die Ware bereits ausgebucht –
	 *                          dann würde ein zweiter Abgang entstehen.
	 * @return int
	 */
	public static function create_manual( array $data, array $items, $book_stock = true ) {
		global $wpdb;

		$row = array_merge(
			array(
				'wc_order_id'        => null,
				'manual_order_date'  => gmdate( 'Y-m-d' ),
				'manual_order_value' => 0,
				'customer_type'      => 'B2B',
				'channel'            => 'Fachhandel',
				'price_level'        => 'haendler',
				'invoice_status'     => 'offen',
				'order_status'       => 'bestaetigt',
			),
			$data
		);

		$row['created_at'] = current_time( 'mysql', true );
		$row['created_by'] = get_current_user_id();

		if ( false === $wpdb->insert( self::table(), $row ) ) {
			return 0;
		}

		$id = (int) $wpdb->insert_id;

		foreach ( $items as $item ) {
			$wpdb->insert(
				self::items_table(),
				array(
					'order_op_id'      => $id,
					'article_id'       => (int) $item['article_id'],
					'color'            => isset( $item['color'] ) ? ColorRegistry::normalize( $item['color'] ) : ColorRegistry::default_color(),
					'qty'              => (float) $item['qty'],
					'unit_price_gross' => isset( $item['unit_price_gross'] ) ? (float) $item['unit_price_gross'] : 0.0,
					'discountable'     => isset( $item['discountable'] ) ? (int) $item['discountable'] : 1,
					'created_at'       => current_time( 'mysql', true ),
				)
			);
		}

		BetriebAudit::record( 'create', 'order_ops', $id, null, array_merge( $row, array( 'items' => $items ) ) );

		// Lagerabgänge und Komponentenverbrauch nur bei bestätigten
		// Bestellungen – ein Entwurf aus dem Nachbestell-Link darf nichts
		// bewegen, bevor er geprüft ist.
		if ( $book_stock && 'bestaetigt' === $row['order_status'] ) {
			self::book_stock( $id );
		}

		return $id;
	}

	/**
	 * Lagerabgänge einer manuellen Bestellung buchen.
	 *
	 * @param int $id Bestellung.
	 * @return int Anzahl gebuchter Positionen.
	 */
	public static function book_stock( $id ) {
		$count = 0;

		// Ein Set „aus Modulen“ geht als Module ab, wie im Shop.
		$ctx = OrderLines::context();

		foreach ( self::items( $id ) as $item ) {
			$color = $item['color'];

			foreach ( SetStock::lines( (int) $item['article_id'], (float) $item['qty'], $color, $ctx ) as $line ) {
				StockRepository::book(
					array(
						'article_id'    => (int) $line['article_id'],
						'color'         => $color,
						'qty'           => -1 * (float) $line['qty'],
						'movement_type' => 'verkauf',
						'location'      => 'lager',
						'ref_type'      => 'order_ops',
						'ref_id'        => (int) $id,
						'note'          => $line['set_id'] ? SetStock::note( (int) $line['set_id'], $ctx ) : null,
					)
				);

				ComponentConsumption::consume_for_sale( (int) $line['article_id'], (float) $line['qty'], 'order_ops', (int) $id );

				// Kleinteile, die direkt im Set liegen.
				if ( ! empty( $line['components'] ) ) {
					ComponentConsumption::book_components( $line['components'], 'order_ops', (int) $id );
				}

				// Eingebaute Unterbaugruppen verlassen mit dem Artikel das Lager.
				ComponentConsumption::book_assemblies(
					ComponentConsumption::assemblies_at_sale( (int) $line['article_id'], (float) $line['qty'], $ctx ),
					$color,
					'order_ops',
					(int) $id
				);
			}

			$count++;
		}

		ComponentConsumption::consume_supplies( $id );

		return $count;
	}

	/**
	 * Entwurf bestätigen: Erst dadurch entstehen Lagerabgang und offener Posten.
	 *
	 * @param int $id Bestellung.
	 * @return bool
	 */
	public static function confirm( $id ) {
		global $wpdb;

		$before = self::find( $id );
		if ( ! $before || 'entwurf' !== $before['order_status'] ) {
			return false;
		}

		$data = array(
			'order_status' => 'bestaetigt',
			'updated_at'   => current_time( 'mysql', true ),
		);

		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
		BetriebAudit::record( 'update', 'order_ops', (int) $id, $before, $data, __( 'Entwurf bestätigt.', 'lindenweg16' ) );

		self::book_stock( $id );

		return true;
	}

	/**
	 * Offene Posten mit Fälligkeit.
	 *
	 * @return array
	 */
	public static function open_invoices() {
		global $wpdb;

		$table = self::table();

		return $wpdb->get_results(
			"SELECT * FROM {$table}
			 WHERE invoice_status IN ( 'offen', 'berechnet' ) AND order_status = 'bestaetigt'
			 ORDER BY invoice_date ASC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Ist ein offener Posten überfällig?
	 *
	 * @param array $order Bestellung.
	 * @return bool
	 */
	public static function is_overdue( array $order ) {
		if ( 'bezahlt' === $order['invoice_status'] || 'storniert' === $order['invoice_status'] ) {
			return false;
		}
		if ( empty( $order['invoice_date'] ) ) {
			return false;
		}

		$due = strtotime( $order['invoice_date'] . ' 12:00:00 UTC' ) + (int) $order['payment_terms_days'] * DAY_IN_SECONDS;

		return $due < time();
	}

	/**
	 * Zwischenspeicher für geladene WooCommerce-Bestellungen.
	 *
	 * Wert und Datum werden je Bestellung mehrfach abgefragt – Dashboard und
	 * Berichte laufen über hunderte Sätze. Ohne diesen Speicher lädt jede
	 * Auswertung dieselbe Bestellung mehrfach aus der Datenbank.
	 *
	 * @var array
	 */
	protected static $wc_cache = array();

	/**
	 * WooCommerce-Bestellung einmalig laden.
	 *
	 * @param int $wc_order_id Bestellung.
	 * @return \WC_Order|null
	 */
	protected static function wc_order( $wc_order_id ) {
		$wc_order_id = (int) $wc_order_id;

		if ( ! $wc_order_id || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		if ( ! array_key_exists( $wc_order_id, self::$wc_cache ) ) {
			$order = wc_get_order( $wc_order_id );
			self::$wc_cache[ $wc_order_id ] = $order ? $order : null;
		}

		return self::$wc_cache[ $wc_order_id ];
	}

	/**
	 * Bestellzeilen, deren WooCommerce-Bestellung es nicht mehr gibt.
	 *
	 * Wird eine Bestellung im Shop endgültig gelöscht, hält OrderMirror Wert
	 * und Datum fest. Für alles, was vor dieser Fassung gelöscht wurde – und
	 * für Löschungen an den Hooks vorbei –, bleibt nur der Abgleich: Zeile
	 * zeigt auf eine Bestellnummer, die sich nicht mehr laden lässt.
	 *
	 * Papierkorb zählt nicht: Eine Bestellung im Papierkorb lädt weiterhin
	 * und kann zurückgeholt werden.
	 *
	 * @return array
	 */
	public static function orphaned() {
		// Ohne WooCommerce laesst sich keine Bestellung laden – dann waere
		// jede Zeile verwaist, und das Aufraeumen loeschte den ganzen
		// Bestand. Lieber gar nichts melden.
		if ( ! function_exists( 'wc_get_order' ) ) {
			return array();
		}

		$out = array();

		foreach ( self::all( array( 'limit' => 5000 ) ) as $row ) {
			if ( ! OrderSource::from_shop( $row ) ) {
				continue;
			}

			if ( self::wc_order( (int) $row['wc_order_id'] ) ) {
				continue;
			}

			$out[] = $row;
		}

		return $out;
	}

	/**
	 * Eine verwaiste Bestellzeile stornieren.
	 *
	 * Storniert, nicht gelöscht: Die Zeile bleibt mit ihrem Protokoll
	 * stehen und zählt in keiner Kennzahl mehr – `Reporting` sieht nur
	 * bestätigte Bestellungen an.
	 *
	 * Zurückgenommen werden die Lagerbewegungen, und zwar als
	 * Gegenbuchungen; gelöscht wird keine. Was **nicht** zurückgeht, ist der
	 * Verbrauch an Kleinteilen und Verpackung: Der wird als Feld
	 * fortgeschrieben, nicht als Bewegung, und wie viel damals verbraucht
	 * wurde, steht nirgends nachrechenbar. Aus der heutigen Stückliste
	 * zurückzurechnen ergäbe eine Zahl, die nur zufällig stimmt. Wer eine
	 * Testanlage wirklich leeren will, nimmt das Rücksetz-Werkzeug.
	 *
	 * @param int    $id     Bestellzeile.
	 * @param string $reason Begründung.
	 * @return array {success, message, reversed}
	 */
	public static function cancel_orphaned( $id, $reason = '' ) {
		global $wpdb;

		$row = self::find( $id );

		if ( ! $row ) {
			return array( 'success' => false, 'message' => __( 'Diese Bestellung gibt es nicht.', 'lindenweg16' ), 'reversed' => 0 );
		}

		if ( 'storniert' === $row['order_status'] ) {
			return array( 'success' => false, 'message' => __( 'Diese Bestellung ist bereits storniert.', 'lindenweg16' ), 'reversed' => 0 );
		}

		$reason = trim( (string) $reason );

		if ( '' === $reason ) {
			$reason = __( 'Zugehörige WooCommerce-Bestellung wurde gelöscht.', 'lindenweg16' );
		}

		$zurueck = 0;

		foreach ( StockRepository::by_ref( 'wc_order', (int) $row['wc_order_id'] ) as $movement ) {
			$ergebnis = StockRepository::void( (int) $movement['id'], $reason );

			if ( $ergebnis['success'] ) {
				$zurueck++;
			}
		}

		$daten = array(
			'order_status' => 'storniert',
			'updated_at'   => current_time( 'mysql', true ),
		);

		if ( empty( $row['source_deleted_at'] ) ) {
			$daten['source_deleted_at'] = current_time( 'mysql', true );
		}

		$wpdb->update( self::table(), $daten, array( 'id' => (int) $row['id'] ) );
		BetriebAudit::record( 'update', 'order_ops', (int) $row['id'], $row, $daten, $reason );

		return array(
			'success'  => true,
			'reversed' => $zurueck,
			'message'  => sprintf(
				/* translators: %d: Anzahl zurückgenommener Bewegungen. */
				_n(
					'Bestellung storniert, %d Lagerbewegung zurückgenommen.',
					'Bestellung storniert, %d Lagerbewegungen zurückgenommen.',
					$zurueck,
					'lindenweg16'
				),
				$zurueck
			),
		);
	}

	/**
	 * Darf ein ERP-Auftrag storniert werden? – reine Logik.
	 *
	 * @param array|null $order      Auftrag.
	 * @param bool       $has_invoice Gibt es eine gültige Rechnung?
	 * @return string Leer, wenn ja; sonst der Grund.
	 */
	public static function cancel_blocker( $order, $has_invoice ) {
		if ( ! $order ) {
			return __( 'Diesen Auftrag gibt es nicht.', 'lindenweg16' );
		}

		if ( (int) $order['wc_order_id'] ) {
			return __( 'Eine Shop-Bestellung wird in WooCommerce storniert, nicht hier.', 'lindenweg16' );
		}

		if ( 'storniert' === (string) $order['order_status'] ) {
			return __( 'Dieser Auftrag ist bereits storniert.', 'lindenweg16' );
		}

		if ( $has_invoice ) {
			return __( 'Dieser Auftrag hat eine Rechnung. Bitte zuerst die Rechnung stornieren (Zahlen → Rechnungen).', 'lindenweg16' );
		}

		return '';
	}

	/**
	 * ERP-Auftrag stornieren: Lagerabgänge zurückbuchen.
	 *
	 * Zurück geht, was der Auftrag gebucht hat – bei einem Set „aus
	 * Modulen“ also die Module. Kleinteile und Verpackung bleiben verbraucht,
	 * wie beim Storno einer Shop-Bestellung.
	 *
	 * @param int    $id     Auftrag.
	 * @param string $reason Begründung.
	 * @return array {success, message, reversed}
	 */
	public static function cancel_manual( $id, $reason ) {
		global $wpdb;

		$row     = self::find( $id );
		$invoice = $row ? \Lindenweg16\Modules\Accounting\InvoiceGenerator::get_by_order_op( (int) $id ) : null;
		$blocker = self::cancel_blocker( $row, (bool) $invoice );

		if ( '' !== $blocker ) {
			return array( 'success' => false, 'message' => $blocker, 'reversed' => 0 );
		}

		$reason = trim( (string) $reason );

		if ( '' === $reason ) {
			return array( 'success' => false, 'message' => __( 'Bitte einen Grund für das Storno angeben.', 'lindenweg16' ), 'reversed' => 0 );
		}

		$zurueck = 0;

		foreach ( StockRepository::by_ref( 'order_ops', (int) $id ) as $movement ) {
			$ergebnis = StockRepository::void( (int) $movement['id'], $reason );

			if ( $ergebnis['success'] ) {
				$zurueck++;
			}
		}

		$daten = array(
			'order_status' => 'storniert',
			'updated_at'   => current_time( 'mysql', true ),
		);

		$wpdb->update( self::table(), $daten, array( 'id' => (int) $id ) );
		BetriebAudit::record( 'update', 'order_ops', (int) $id, $row, $daten, $reason );

		return array(
			'success'  => true,
			'reversed' => $zurueck,
			'message'  => sprintf(
				/* translators: %d: Anzahl zurückgenommener Bewegungen. */
				_n(
					'Auftrag storniert, %d Lagerbewegung zurückgebucht.',
					'Auftrag storniert, %d Lagerbewegungen zurückgebucht.',
					$zurueck,
					'lindenweg16'
				),
				$zurueck
			),
		);
	}

	/**
	 * Bestellwert – aus WooCommerce oder aus dem manuellen Feld.
	 *
	 * @param array $order Bestellung.
	 * @return float
	 */
	public static function order_value( array $order ) {
		$wc = self::wc_order( isset( $order['wc_order_id'] ) ? $order['wc_order_id'] : 0 );

		if ( $wc ) {
			return (float) $wc->get_total();
		}

		return (float) $order['manual_order_value'];
	}

	/**
	 * Bestelldatum – aus WooCommerce oder aus dem manuellen Feld.
	 *
	 * @param array $order Bestellung.
	 * @return string
	 */
	public static function order_date( array $order ) {
		$wc = self::wc_order( isset( $order['wc_order_id'] ) ? $order['wc_order_id'] : 0 );

		if ( $wc && $wc->get_date_created() ) {
			return $wc->get_date_created()->date( 'Y-m-d' );
		}

		return (string) $order['manual_order_date'];
	}
}
