<?php
/**
 * Rechnung zu einem ERP-Auftrag – auch für Endkunden ohne Benutzerkonto.
 *
 * Ablauf für einen Verkauf vor Ort: Angebot ohne Kontakt schreiben
 * (Empfänger, Adresse, Positionen, Rabatt), dann „Verkaufen“. Daraus
 * entstehen in einem Schritt der Auftrag (Lagerabgang wie bei jedem
 * manuellen Auftrag) und die Rechnung. Händleraufträge mit Kontakt bekommen
 * ihre Rechnung über denselben Weg in der Auftragsliste.
 *
 * Die Rechnung läuft im selben Nummernkreis und in derselben Tabelle wie die
 * Shop-Rechnungen (`lw16_rechnungen`, Hash-Kette, Storno, Journal). Statt der
 * Shop-Bestellung steht `order_op_id` an der Rechnung. Das PDF entsteht beim
 * Anlegen einmal und liegt danach unverändert im Dokumentenordner.
 *
 * Zahlung: Bar und PayPal gelten mit dem Rechnungsdatum als bezahlt,
 * Überweisung bekommt ein Zahlungsziel und steht dann in den offenen Posten
 * (Mahnwesen). Die Einnahme wird wie bei Shop-Rechnungen mit der Rechnung
 * ins Journal gebucht.
 *
 * Reine Regeln sind getestet (tests/ErpAuftragRechnungTest.php).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\HashChain;
use Lindenweg16\Core\Installer;
use Lindenweg16\Core\Lock;
use Lindenweg16\Core\Pdf;
use Lindenweg16\Erp\Kit;
use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Accounting\BuchungRepository;
use Lindenweg16\Modules\Accounting\InvoiceGenerator;
use Lindenweg16\Modules\Betrieb\ContactRepository;
use Lindenweg16\Modules\Betrieb\OrderOpsRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Rechnung zum Auftrag.
 */
class AuftragRechnung {

	/** Zahlungsziel bei Überweisung, wenn nichts anderes gewählt ist. */
	const DEFAULT_TERMS = 14;

	/* ====================================================================
	 * Reine Regeln
	 * ================================================================== */

	/**
	 * Zahlungsarten.
	 *
	 * @return array Schlüssel => Bezeichnung.
	 */
	public static function payment_methods() {
		return array(
			'bar'          => __( 'Bar', 'lindenweg16' ),
			'paypal'       => __( 'PayPal', 'lindenweg16' ),
			'ueberweisung' => __( 'Überweisung', 'lindenweg16' ),
		);
	}

	/**
	 * Was eine Zahlungsart für den offenen Posten bedeutet.
	 *
	 * @param string   $method Zahlungsart.
	 * @param string   $date   Rechnungsdatum JJJJ-MM-TT.
	 * @param int|null $terms  Zahlungsziel in Tagen (nur Überweisung, null = Vorgabe).
	 * @return array|null {invoice_status, paid_date, terms, due} oder null bei unbekannter Art.
	 */
	public static function payment_plan( $method, $date, $terms = null ) {
		if ( 'bar' === $method || 'paypal' === $method ) {
			return array(
				'invoice_status' => 'bezahlt',
				'paid_date'      => $date,
				'terms'          => 0,
				'due'            => $date,
			);
		}

		if ( 'ueberweisung' === $method ) {
			$terms = null === $terms ? self::DEFAULT_TERMS : max( 0, min( 365, (int) $terms ) );

			return array(
				'invoice_status' => 'berechnet',
				'paid_date'      => null,
				'terms'          => $terms,
				'due'            => Kit::add_days( $date, $terms ),
			);
		}

		return null;
	}

	/**
	 * Zahlungshinweis auf der Rechnung.
	 *
	 * @param string $method Zahlungsart.
	 * @param array  $plan   Ergebnis von payment_plan().
	 * @param string $number Rechnungsnummer.
	 * @param string $iban   IBAN der Firma.
	 * @return string[] Zeilen.
	 */
	public static function payment_lines( $method, array $plan, $number, $iban ) {
		if ( 'bar' === $method ) {
			/* translators: %s: Datum. */
			return array( sprintf( __( 'Betrag am %s bar erhalten. Vielen Dank!', 'lindenweg16' ), Kit::dmy( $plan['paid_date'] ) ) );
		}
		if ( 'paypal' === $method ) {
			/* translators: %s: Datum. */
			return array( sprintf( __( 'Betrag am %s per PayPal erhalten. Vielen Dank!', 'lindenweg16' ), Kit::dmy( $plan['paid_date'] ) ) );
		}

		$lines = array(
			/* translators: %s: Datum. */
			sprintf( __( 'Bitte überweisen Sie den Betrag ohne Abzug bis zum %s.', 'lindenweg16' ), Kit::dmy( $plan['due'] ) ),
		);
		if ( '' !== trim( (string) $iban ) ) {
			/* translators: 1: IBAN, 2: Rechnungsnummer. */
			$lines[] = sprintf( __( 'IBAN %1$s · Verwendungszweck: %2$s', 'lindenweg16' ), $iban, $number );
		} else {
			/* translators: %s: Rechnungsnummer. */
			$lines[] = sprintf( __( 'Verwendungszweck: %s', 'lindenweg16' ), $number );
		}

		return $lines;
	}

	/**
	 * Positionen eines Auftrags ohne Angebot (Händlerauftrag von Hand).
	 *
	 * Der festgeschriebene Rabatt des Auftrags (Staffel oder Händlerrabatt)
	 * gilt für Positionen mit `discountable`; Aufträge aus einem Angebot
	 * haben den Rabatt schon im Einzelpreis (`discountable` = 0). Weicht der
	 * Auftragswert davon ab (freie Positionen, Rundung), steht der Rest als
	 * eigene Zeile, damit die Rechnung den Auftragswert trifft.
	 *
	 * @param array $items    Auftragspositionen {article_id, color, qty, unit_price_gross, discountable}.
	 * @param array $names    Artikel-ID => Bezeichnung.
	 * @param float $value    Auftragswert.
	 * @param float $discount Festgeschriebener Rabatt in Prozent.
	 * @return array Positionen wie am Angebot.
	 */
	public static function positions_from_items( array $items, array $names, $value, $discount = 0.0 ) {
		$out = array();
		$sum = 0.0;

		foreach ( $items as $item ) {
			$id    = (int) $item['article_id'];
			$title = isset( $names[ $id ] ) ? (string) $names[ $id ] : sprintf( /* translators: %d: Artikel. */ __( 'Artikel %d', 'lindenweg16' ), $id );
			$color = isset( $item['color'] ) ? trim( (string) $item['color'] ) : '';
			$qty   = (float) $item['qty'];
			$price = (float) $item['unit_price_gross'];
			$pct   = ! isset( $item['discountable'] ) || (int) $item['discountable'] ? max( 0, min( 100, (float) $discount ) ) : 0.0;

			$out[] = array(
				'title'            => '' !== $color ? $title . ' (' . $color . ')' : $title,
				'description'      => '',
				'qty'              => $qty,
				'unit_price_gross' => $price,
				'discount_pct'     => $pct,
			);
			$sum += round( $qty * $price * ( 1 - $pct / 100 ), 2 );
		}

		$rest = round( (float) $value - $sum, 2 );
		if ( abs( $rest ) > 0.004 ) {
			$out[] = array(
				'title'            => $rest > 0 ? __( 'Weitere Positionen laut Auftrag', 'lindenweg16' ) : __( 'Ausgleich laut Auftrag', 'lindenweg16' ),
				'description'      => '',
				'qty'              => 1,
				'unit_price_gross' => $rest,
				'discount_pct'     => 0,
			);
		}

		return $out;
	}

	/**
	 * Anschrift aus Name und mehrzeiliger Adresse.
	 *
	 * @param string $name    Name oder Firma.
	 * @param string $address Adresse (mehrzeilig).
	 * @return string[]
	 */
	public static function address_lines( $name, $address ) {
		$lines = array( trim( (string) $name ) );

		foreach ( preg_split( '/\r\n|\r|\n/', (string) $address ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line && $line !== $lines[0] ) {
				$lines[] = $line;
			}
		}

		return array_values( array_filter( $lines, 'strlen' ) );
	}

	/**
	 * Mailtext zur Rechnung.
	 *
	 * @param string $name    Empfänger.
	 * @param string $number  Rechnungsnummer.
	 * @param bool   $paid    Schon bezahlt.
	 * @param string $company Firma.
	 * @return array {subject, body}
	 */
	public static function mail_text( $name, $number, $paid, $company ) {
		$name = trim( (string) $name );

		return array(
			/* translators: 1: Nummer, 2: Firma. */
			'subject' => sprintf( __( 'Rechnung %1$s von %2$s', 'lindenweg16' ), $number, $company ),
			'body'    => ( '' !== $name ? sprintf( /* translators: %s: Name. */ __( 'Hallo %s,', 'lindenweg16' ), $name ) : __( 'Hallo,', 'lindenweg16' ) ) . "\n\n"
				. ( $paid
					? __( 'vielen Dank für Ihren Einkauf. Anbei die Rechnung, der Betrag ist bereits bezahlt.', 'lindenweg16' )
					: __( 'vielen Dank für Ihren Einkauf. Anbei die Rechnung mit den Zahlungsdaten.', 'lindenweg16' ) )
				. "\n\n" . __( 'Viele Grüße', 'lindenweg16' ) . "\n" . $company,
		);
	}

	/* ====================================================================
	 * Schnittstelle
	 * ================================================================== */

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		$ns     = RestApi::NAMESPACE_V1;
		$orders = $api->needs( array( 'verkauf.orders' ) );
		$sell   = $api->needs( array( 'verkauf.angebote', 'verkauf.orders' ) );

		register_rest_route( $ns, '/erp/angebote/(?P<id>\d+)/verkauf', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'sell' ), 'permission_callback' => $sell ) );
		register_rest_route( $ns, '/erp/auftraege/(?P<id>\d+)/rechnung', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'create' ), 'permission_callback' => $orders ) );
		register_rest_route( $ns, '/erp/auftraege/(?P<id>\d+)/rechnung/pdf', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'pdf' ), 'permission_callback' => $orders ) );
		register_rest_route( $ns, '/erp/auftraege/(?P<id>\d+)/rechnung/mail', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'mail_draft' ), 'permission_callback' => $orders ) );
		register_rest_route( $ns, '/erp/auftraege/(?P<id>\d+)/rechnung/neu', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'regenerate' ), 'permission_callback' => $orders ) );
		register_rest_route( $ns, '/erp/auftraege/drucker', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'printers' ), 'permission_callback' => $orders ) );
		register_rest_route( $ns, '/erp/auftraege/(?P<id>\d+)/rechnung/drucken', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'print_invoice' ), 'permission_callback' => $orders ) );
		register_rest_route( $ns, '/erp/auftraege/(?P<id>\d+)/rechnung/senden', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'send' ), 'permission_callback' => $orders ) );
	}

	/**
	 * Angebot, aus dem der Auftrag entstanden ist.
	 *
	 * @param int $order_op_id Auftrag.
	 * @return array|null
	 */
	public static function quote_for( $order_op_id ) {
		global $wpdb;

		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Kit::table( 'quotes' ) . ' WHERE order_op_id = %d ORDER BY id DESC LIMIT 1', (int) $order_op_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		return $id ? Angebote::find( $id ) : null;
	}

	/**
	 * Kunde eines Auftrags: Kontakt oder Empfänger des Angebots.
	 *
	 * @param array      $order Auftrag.
	 * @param array|null $quote Angebot (null = nachschlagen).
	 * @return array {name, lines, email}
	 */
	public static function customer( array $order, $quote = null ) {
		$quote = null === $quote ? self::quote_for( (int) $order['id'] ) : $quote;

		if ( $quote && '' !== trim( (string) $quote['recipient'] ) ) {
			return array(
				'name'  => (string) $quote['recipient'],
				'lines' => self::address_lines( $quote['recipient'], $quote['recipient_address'] ),
				'email' => (string) $quote['recipient_email'],
			);
		}

		$contact = ! empty( $order['contact_id'] ) ? ContactRepository::find( (int) $order['contact_id'] ) : null;
		if ( $contact ) {
			$profile = ContactRepository::profile( (int) $contact['id'] );
			$address = $profile && $profile['billing_address']
				? (string) $profile['billing_address']
				: trim( ( $contact['contact_person'] ? $contact['contact_person'] . "\n" : '' ) . $contact['street'] . "\n" . trim( $contact['zip'] . ' ' . $contact['city'] ) );

			return array(
				'name'  => (string) $contact['company'],
				'lines' => self::address_lines( $contact['company'], $address ),
				'email' => $profile && is_email( (string) $profile['billing_email'] ) ? (string) $profile['billing_email'] : (string) $contact['email'],
			);
		}

		return array( 'name' => '', 'lines' => array(), 'email' => '' );
	}

	/**
	 * Verkaufen: Angebot → Auftrag → Rechnung in einem Schritt.
	 *
	 * @param WP_REST_Request $request Anfrage {payment_method, date, terms}.
	 * @return WP_REST_Response
	 */
	public static function sell( WP_REST_Request $request ) {
		$in     = Kit::input( $request );
		$method = sanitize_key( isset( $in['payment_method'] ) ? (string) $in['payment_method'] : '' );

		if ( ! isset( self::payment_methods()[ $method ] ) ) {
			return Kit::fail( __( 'Bitte eine Zahlungsart wählen.', 'lindenweg16' ) );
		}

		$converted = Angebote::convert( Angebote::find( (int) $request['id'] ) );
		if ( ! $converted['ok'] ) {
			return Kit::fail( $converted['message'], $converted['status'] );
		}

		$result = self::issue( (int) $converted['order_op_id'], $in );
		if ( ! $result['ok'] ) {
			// Der Auftrag steht, nur die Rechnung fehlt – sie lässt sich in der Auftragsliste nachholen.
			return Kit::fail( $converted['message'] . ' ' . $result['message'] . ' ' . __( 'Die Rechnung kannst du unter Verkauf → Aufträge nachholen.', 'lindenweg16' ), $result['status'] );
		}

		return new WP_REST_Response(
			array(
				'ok'          => true,
				/* translators: 1: Rechnungsnummer, 2: Betrag. */
				'message'     => sprintf( __( 'Verkauft. Rechnung %1$s über %2$s ist angelegt, die Ware ist ausgebucht.', 'lindenweg16' ), $result['number'], Kit::eur( $result['total'] ) ) . self::bank_hint(),
				'order_op_id' => (int) $converted['order_op_id'],
				'invoice'     => $result,
			),
			201
		);
	}

	/**
	 * Hinweis, wenn die Rechnung ohne Bankverbindung entstand.
	 *
	 * @return string
	 */
	protected static function bank_hint() {
		return Kit::bank_lines( Kit::company() ) ? '' : ' ' . __( 'Achtung: In den Firmendaten fehlt die IBAN, die Rechnung zeigt keine Bankverbindung. Trage sie unter Profilmenü → Einstellungen → Plugin → Firmendaten ein.', 'lindenweg16' );
	}

	/**
	 * Rechnung zu einem bestehenden Auftrag.
	 *
	 * @param WP_REST_Request $request Anfrage {payment_method, date, terms}.
	 * @return WP_REST_Response
	 */
	public static function create( WP_REST_Request $request ) {
		$result = self::issue( (int) $request['id'], Kit::input( $request ) );

		if ( ! $result['ok'] ) {
			return Kit::fail( $result['message'], $result['status'] );
		}

		$result['message'] = sprintf( /* translators: %s: Nummer. */ __( 'Rechnung %s angelegt.', 'lindenweg16' ), $result['number'] ) . self::bank_hint();

		return new WP_REST_Response( $result, 201 );
	}

	/**
	 * Rechnung schreiben: Nummer, PDF, Journal, offener Posten.
	 *
	 * @param int   $order_op_id Auftrag.
	 * @param array $in          {payment_method, date, terms}.
	 * @return array {ok, message, status, id, number, total, paid}
	 */
	public static function issue( $order_op_id, array $in ) {
		global $wpdb;

		$no = function ( $message, $status = 422 ) {
			return array( 'ok' => false, 'message' => $message, 'status' => $status );
		};

		$order  = OrderOpsRepository::find( (int) $order_op_id );
		$method = sanitize_key( isset( $in['payment_method'] ) ? (string) $in['payment_method'] : '' );
		$date   = Kit::date( isset( $in['date'] ) ? $in['date'] : '' );
		$date   = '' !== $date ? $date : current_time( 'Y-m-d' );
		$terms  = isset( $in['terms'] ) && is_numeric( $in['terms'] ) ? (int) $in['terms'] : null;
		$plan   = self::payment_plan( $method, $date, $terms );

		if ( ! $order ) {
			return $no( __( 'Diesen Auftrag gibt es nicht (mehr).', 'lindenweg16' ), 404 );
		}
		if ( (int) $order['wc_order_id'] ) {
			return $no( __( 'Shop-Bestellungen bekommen ihre Rechnung im Shop.', 'lindenweg16' ), 409 );
		}
		if ( 'bestaetigt' !== (string) $order['order_status'] ) {
			return $no( __( 'Nur bestätigte Aufträge bekommen eine Rechnung.', 'lindenweg16' ), 409 );
		}
		if ( ! $plan ) {
			return $no( __( 'Bitte eine Zahlungsart wählen.', 'lindenweg16' ) );
		}
		if ( $date > current_time( 'Y-m-d' ) ) {
			return $no( __( 'Das Rechnungsdatum darf nicht in der Zukunft liegen.', 'lindenweg16' ) );
		}

		$locked = Lock::acquire( 'auftrag_rechnung_' . (int) $order['id'] );
		if ( ! $locked ) {
			return $no( __( 'Die Rechnung wird gerade geschrieben – bitte kurz warten.', 'lindenweg16' ), 409 );
		}

		try {
			if ( InvoiceGenerator::get_by_order_op( (int) $order['id'] ) ) {
				return $no( __( 'Dieser Auftrag hat schon eine Rechnung. Für eine neue die alte erst stornieren (Zahlen → Rechnungen).', 'lindenweg16' ), 409 );
			}

			$content  = self::content( $order );
			$customer = $content['customer'];

			if ( ! $customer['lines'] ) {
				return $no( __( 'Für die Rechnung fehlt der Name des Kunden.', 'lindenweg16' ) );
			}

			$totals = Angebote::totals( $content['positions'], $content['discount'], $content['shipping'], Kit::company()['kleinunternehmer'] );
			$jahr   = (int) substr( $date, 0, 4 );

			list( $laufnummer, $number ) = InvoiceGenerator::next_number( $jahr );

			$filename = 'rechnung-' . $number . '-' . wp_generate_password( 8, false ) . '.pdf';
			$doc      = self::document( $order, $content, $number, $date, $method, $plan );

			$dir = Installer::docs_dir();
			wp_mkdir_p( $dir );
			if ( false === file_put_contents( trailingslashit( $dir ) . $filename, self::build_pdf( $doc ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				return $no( __( 'Das Rechnungs-PDF ließ sich nicht speichern.', 'lindenweg16' ), 500 );
			}

			$id = HashChain::insert(
				'rechnungen',
				array(
					'order_id'        => null,
					'rechnungsnummer' => $number,
					'jahr'            => $jahr,
					'laufnummer'      => $laufnummer,
					'datei_pfad'      => $filename,
					'betrag'          => $totals['total'],
					'erstellt_am'     => current_time( 'mysql' ),
				),
				array( 'order_op_id' => (int) $order['id'] )
			);

			if ( ! $id ) {
				return $no( __( 'Die Rechnung ließ sich nicht speichern. Ist das Plugin-Update vollständig gelaufen (Datenbank)?', 'lindenweg16' ), 500 );
			}

			BuchungRepository::create(
				array(
					'jahr'          => $jahr,
					'buchungsdatum' => $date,
					'typ'           => 'einnahme',
					'betrag'        => abs( $totals['total'] ),
					'kategorie'     => 'Einnahmen',
					'beschreibung'  => sprintf( 'Rechnung %s / Auftrag A-%d', $number, (int) $order['id'] ),
					'referenz_typ'  => 'rechnung',
					'referenz_id'   => (int) $id,
				)
			);

			$change = array(
				'invoice_status'     => $plan['invoice_status'],
				'invoice_date'       => $date,
				'paid_date'          => $plan['paid_date'],
				'payment_terms_days' => $plan['terms'],
				'payment_method'     => $method,
				'updated_at'         => current_time( 'mysql', true ),
			);
			$wpdb->update( OrderOpsRepository::table(), $change, array( 'id' => (int) $order['id'] ) );
			\Lindenweg16\Modules\Betrieb\BetriebAudit::record( 'update', 'order_ops', (int) $order['id'], $order, $change, __( 'Rechnung geschrieben', 'lindenweg16' ) );

			AuditLog::record( 'rechnung_erstellt', 'rechnung', $id, array( 'rechnungsnummer' => $number, 'betrag' => $totals['total'], 'auftrag' => (int) $order['id'], 'zahlungsart' => $method ) );

			return array(
				'ok'     => true,
				'status' => 201,
				'id'     => (int) $id,
				'number' => $number,
				'total'  => $totals['total'],
				'paid'   => 'bezahlt' === $plan['invoice_status'],
				'email'  => $customer['email'],
			);
		} finally {
			Lock::release( 'auftrag_rechnung_' . (int) $order['id'] );
		}
	}

	/**
	 * Inhalt der Rechnung eines Auftrags: Kunde und Positionen.
	 *
	 * Aus dem Angebot, wenn der Auftrag daraus entstand, sonst aus den
	 * Auftragspositionen mit dem festgeschriebenen Rabatt.
	 *
	 * @param array $order Auftrag.
	 * @return array {customer, positions, discount, shipping}
	 */
	protected static function content( array $order ) {
		$quote = self::quote_for( (int) $order['id'] );

		if ( $quote ) {
			return array(
				'customer'  => self::customer( $order, $quote ),
				'positions' => $quote['items'],
				'discount'  => (float) $quote['discount_pct'],
				'shipping'  => (float) $quote['shipping_gross'],
			);
		}

		$items = OrderOpsRepository::items( (int) $order['id'] );
		$names = array();
		foreach ( $items as $item ) {
			$a = \Lindenweg16\Modules\Betrieb\ArticleRepository::find( (int) $item['article_id'] );
			$names[ (int) $item['article_id'] ] = $a ? (string) $a['name'] : '';
		}

		return array(
			'customer'  => self::customer( $order, false ),
			'positions' => self::positions_from_items( $items, $names, OrderOpsRepository::order_value( $order ), (float) $order['applied_discount_pct'] ),
			'discount'  => 0.0,
			'shipping'  => 0.0,
		);
	}

	/**
	 * Daten für build_pdf().
	 *
	 * @param array  $order   Auftrag.
	 * @param array  $content Ergebnis von content().
	 * @param string $number  Rechnungsnummer.
	 * @param string $date    Rechnungsdatum.
	 * @param string $method  Zahlungsart.
	 * @param array  $plan    Ergebnis von payment_plan().
	 * @return array
	 */
	protected static function document( array $order, array $content, $number, $date, $method, array $plan ) {
		return array(
			'number'    => $number,
			'date'      => $date,
			'order'     => 'A-' . (int) $order['id'],
			'customer'  => $content['customer']['lines'],
			'positions' => $content['positions'],
			'discount'  => $content['discount'],
			'shipping'  => $content['shipping'],
			'method'    => $method,
			'plan'      => $plan,
		);
	}

	/**
	 * Zahlungsplan einer schon geschriebenen Rechnung aus dem Auftrag.
	 *
	 * @param string $method   Zahlungsart.
	 * @param string $date     Rechnungsdatum.
	 * @param int    $terms    Zahlungsziel in Tagen.
	 * @param string $paid     Bezahlt am (leer = offen).
	 * @return array|null
	 */
	public static function stored_plan( $method, $date, $terms, $paid ) {
		$plan = self::payment_plan( $method, $date, $terms );

		if ( $plan && 'bezahlt' === $plan['invoice_status'] && '' !== (string) $paid ) {
			$plan['paid_date'] = (string) $paid;
		}

		return $plan;
	}

	/**
	 * PDF einer geschriebenen Rechnung neu erzeugen (z. B. mit neuer Bankverbindung).
	 *
	 * Nummer, Datum, Positionen und Betrag bleiben gleich; ändert sich der
	 * Betrag, bricht es ab. Die bisherige Datei bleibt daneben als Kopie
	 * liegen, der Dateiname in der Hash-Kette ändert sich nicht.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function regenerate( WP_REST_Request $request ) {
		$order = OrderOpsRepository::find( (int) $request['id'] );
		$r     = $order ? InvoiceGenerator::get_by_order_op( (int) $order['id'] ) : null;

		if ( ! $r || empty( $r->datei_pfad ) || false !== strpos( (string) $r->datei_pfad, '/' ) ) {
			return Kit::fail( __( 'Zu diesem Auftrag gibt es keine Rechnung.', 'lindenweg16' ), 404 );
		}

		$date = substr( (string) $order['invoice_date'], 0, 10 );
		$date = '' !== $date ? $date : substr( (string) $r->erstellt_am, 0, 10 );
		$plan = self::stored_plan( (string) $order['payment_method'], $date, (int) $order['payment_terms_days'], (string) $order['paid_date'] );

		if ( ! $plan ) {
			return Kit::fail( __( 'Die Zahlungsart des Auftrags fehlt, das PDF lässt sich nicht neu erzeugen.', 'lindenweg16' ) );
		}

		$content = self::content( $order );
		$totals  = Angebote::totals( $content['positions'], $content['discount'], $content['shipping'], Kit::company()['kleinunternehmer'] );

		if ( abs( $totals['total'] - (float) $r->betrag ) > 0.004 ) {
			/* translators: 1: neuer Betrag, 2: Rechnungsbetrag. */
			return Kit::fail( sprintf( __( 'Der Betrag wäre jetzt %1$s statt %2$s. Das PDF bleibt, wie es ist – bitte stornieren und neu schreiben.', 'lindenweg16' ), Kit::eur( $totals['total'] ), Kit::eur( $r->betrag ) ), 409 );
		}

		$dir  = trailingslashit( Installer::docs_dir() );
		$file = $dir . $r->datei_pfad;
		$copy = '';

		if ( is_file( $file ) ) {
			$copy = preg_replace( '/\.pdf$/', '', (string) $r->datei_pfad ) . '-bis-' . gmdate( 'Ymd-His' ) . '.pdf';
			if ( ! copy( $file, $dir . $copy ) ) {
				return Kit::fail( __( 'Die Kopie des bisherigen PDFs ließ sich nicht anlegen. Nichts geändert.', 'lindenweg16' ), 500 );
			}
		}

		$doc = self::document( $order, $content, (string) $r->rechnungsnummer, $date, (string) $order['payment_method'], $plan );
		if ( false === file_put_contents( $file, self::build_pdf( $doc ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return Kit::fail( __( 'Das Rechnungs-PDF ließ sich nicht speichern.', 'lindenweg16' ), 500 );
		}

		AuditLog::record( 'rechnung_pdf_neu', 'rechnung', (int) $r->id, array( 'rechnungsnummer' => $r->rechnungsnummer, 'kopie' => $copy ) );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				/* translators: %s: Nummer. */
				'message' => sprintf( __( 'PDF der Rechnung %s neu erstellt. Das bisherige liegt als Kopie im Archiv.', 'lindenweg16' ), $r->rechnungsnummer ) . self::bank_hint(),
			)
		);
	}

	/**
	 * Rechnungs-PDF bauen.
	 *
	 * @param array $doc {number, date, order, customer, positions, discount, shipping, method, plan}.
	 * @return string
	 */
	public static function build_pdf( array $doc ) {
		$c      = Kit::company();
		$totals = Angebote::totals( $doc['positions'], $doc['discount'], $doc['shipping'], $c['kleinunternehmer'] );
		$pdf    = new Pdf();
		$widths = array( 30, 245, 45, 75, 85 );
		$aligns = array( 'l', 'l', 'r', 'r', 'r' );

		Kit::letter_head(
			$pdf,
			$doc['customer'],
			__( 'Rechnung', 'lindenweg16' ),
			array(
				__( 'Rechnungsnummer', 'lindenweg16' ) => $doc['number'],
				__( 'Rechnungsdatum', 'lindenweg16' )  => Kit::dmy( $doc['date'] ),
				__( 'Lieferdatum', 'lindenweg16' )     => Kit::dmy( $doc['date'] ),
				__( 'Auftrag', 'lindenweg16' )         => $doc['order'],
			)
		);

		$pdf->hr();
		$pdf->table_cols( array( __( 'Pos.', 'lindenweg16' ), __( 'Bezeichnung', 'lindenweg16' ), __( 'Menge', 'lindenweg16' ), __( 'Einzelpreis', 'lindenweg16' ), __( 'Gesamt', 'lindenweg16' ) ), $widths, $aligns, 9, true );
		$pdf->hr( 0.3 );

		foreach ( array_values( $doc['positions'] ) as $i => $item ) {
			$title = (string) $item['title'];
			if ( (float) $item['discount_pct'] > 0 ) {
				$title .= ' (-' . str_replace( '.', ',', (string) ( 0 + (float) $item['discount_pct'] ) ) . ' %)';
			}
			$pdf->table_cols( array( (string) ( $i + 1 ), Kit::cut( $title, 58 ), str_replace( '.', ',', (string) ( 0 + (float) $item['qty'] ) ), Kit::eur( $item['unit_price_gross'] ), Kit::eur( $totals['lines'][ $i ] ) ), $widths, $aligns, 9 );
			if ( '' !== trim( (string) $item['description'] ) ) {
				$pdf->text( Kit::cut( (string) $item['description'], 110 ), 8, false, 30 );
			}
		}

		$pdf->hr( 0.3 );
		$pdf->space( 4 );
		$pdf->row( __( 'Zwischensumme', 'lindenweg16' ), Kit::eur( $totals['subtotal'] ), 10 );
		if ( $totals['discount'] > 0 ) {
			/* translators: %s: Prozent. */
			$pdf->row( sprintf( __( 'Rabatt %s %%', 'lindenweg16' ), str_replace( '.', ',', (string) ( 0 + (float) $doc['discount'] ) ) ), '-' . Kit::eur( $totals['discount'] ), 10 );
		}
		if ( $totals['shipping'] > 0 ) {
			$pdf->row( __( 'Versand', 'lindenweg16' ), Kit::eur( $totals['shipping'] ), 10 );
		}
		$pdf->row( __( 'Gesamtbetrag', 'lindenweg16' ), Kit::eur( $totals['total'] ), 12, true );
		if ( ! $c['kleinunternehmer'] ) {
			$pdf->row( __( 'darin enthaltene Umsatzsteuer 19 %', 'lindenweg16' ), Kit::eur( $totals['vat'] ), 9 );
		}

		$pdf->space( 12 );
		foreach ( self::payment_lines( $doc['method'], $doc['plan'], $doc['number'], $c['iban'] ) as $line ) {
			$pdf->text( $line, 10 );
		}

		Kit::letter_foot( $pdf, true );

		return $pdf->output();
	}

	/**
	 * Gespeichertes PDF einer Rechnung lesen.
	 *
	 * @param object $r Rechnung.
	 * @return string|null
	 */
	protected static function stored_pdf( $r ) {
		if ( empty( $r->datei_pfad ) ) {
			return null;
		}

		$base = realpath( Installer::docs_dir() );
		$file = realpath( trailingslashit( Installer::docs_dir() ) . $r->datei_pfad );

		if ( ! $base || ! $file || 0 !== strpos( $file, rtrim( $base, '/\\' ) . DIRECTORY_SEPARATOR ) || ! is_file( $file ) ) {
			return null;
		}

		$content = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		return false === $content ? null : $content;
	}

	/**
	 * Rechnungs-PDF herunterladen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function pdf( WP_REST_Request $request ) {
		$r       = InvoiceGenerator::get_by_order_op( (int) $request['id'] );
		$content = $r ? self::stored_pdf( $r ) : null;

		if ( null === $content ) {
			return Kit::fail( __( 'Zu diesem Auftrag gibt es keine Rechnung.', 'lindenweg16' ), 404 );
		}

		return Kit::file_response( 'Rechnung-' . $r->rechnungsnummer . '.pdf', 'application/pdf', $content );
	}

	/**
	 * ERP-Drucker für A4 (voreingestellter zuerst).
	 *
	 * @return WP_REST_Response
	 */
	public static function printers() {
		return new WP_REST_Response( array( 'printers' => Verkauf::a4_printers() ) );
	}

	/**
	 * Rechnungs-PDF an einen ERP-Drucker schicken (A4, Druckwarteschlange).
	 *
	 * @param WP_REST_Request $request Anfrage {printer}.
	 * @return WP_REST_Response
	 */
	public static function print_invoice( WP_REST_Request $request ) {
		$r       = InvoiceGenerator::get_by_order_op( (int) $request['id'] );
		$content = $r ? self::stored_pdf( $r ) : null;
		$in      = Kit::input( $request );

		if ( null === $content ) {
			return Kit::fail( __( 'Zu diesem Auftrag gibt es keine Rechnung.', 'lindenweg16' ), 404 );
		}

		$printer = isset( $in['printer'] ) ? sanitize_key( (string) $in['printer'] ) : '';
		if ( '' === $printer ) {
			$printer = sanitize_key( (string) \Lindenweg16\Core\Settings::get( 'lieferschein_druck_drucker', 'a4' ) );
		}
		if ( ! \Lindenweg16\Modules\Betrieb\PrintQueue\PrinterRepository::find_by_printer_id( $printer ) ) {
			return Kit::fail( __( 'Diesen Drucker gibt es nicht. Bitte wähle einen aus der Liste.', 'lindenweg16' ) );
		}

		$job = \Lindenweg16\Modules\Betrieb\PrintQueue\PrintQueueService::enqueue_pdf_labels( $printer, $content, 'rechnung', 210, 297, 'A4' );

		if ( ! $job ) {
			return Kit::fail( __( 'Der Druckauftrag ließ sich nicht anlegen. Bitte noch einmal versuchen.', 'lindenweg16' ), 500 );
		}

		AuditLog::record( 'rechnung_gedruckt', 'rechnung', (int) $r->id, array( 'drucker' => $printer, 'job' => $job ) );

		return new WP_REST_Response( array( 'ok' => true, 'job' => $job, 'message' => __( 'Rechnung ist in der Druckwarteschlange.', 'lindenweg16' ) ), 201 );
	}

	/**
	 * Mailentwurf zur Rechnung.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function mail_draft( WP_REST_Request $request ) {
		$order = OrderOpsRepository::find( (int) $request['id'] );
		$r     = $order ? InvoiceGenerator::get_by_order_op( (int) $order['id'] ) : null;

		if ( ! $r ) {
			return Kit::fail( __( 'Zu diesem Auftrag gibt es keine Rechnung.', 'lindenweg16' ), 404 );
		}

		$customer = self::customer( $order );
		$text     = self::mail_text( $customer['name'], $r->rechnungsnummer, 'bezahlt' === (string) $order['invoice_status'], Kit::company()['name'] );

		return new WP_REST_Response( array( 'to' => $customer['email'], 'subject' => $text['subject'], 'body' => $text['body'], 'number' => (string) $r->rechnungsnummer ) );
	}

	/**
	 * Rechnung per Mail mit PDF schicken.
	 *
	 * @param WP_REST_Request $request Anfrage {to, subject, body}.
	 * @return WP_REST_Response
	 */
	public static function send( WP_REST_Request $request ) {
		$r       = InvoiceGenerator::get_by_order_op( (int) $request['id'] );
		$content = $r ? self::stored_pdf( $r ) : null;
		$in      = Kit::input( $request );

		if ( null === $content ) {
			return Kit::fail( __( 'Zu diesem Auftrag gibt es keine Rechnung.', 'lindenweg16' ), 404 );
		}

		$to      = trim( (string) ( isset( $in['to'] ) ? $in['to'] : '' ) );
		$subject = sanitize_text_field( (string) ( isset( $in['subject'] ) ? $in['subject'] : '' ) );
		$body    = sanitize_textarea_field( (string) ( isset( $in['body'] ) ? $in['body'] : '' ) );

		if ( ! is_email( $to ) ) {
			return Kit::fail( __( 'Die E-Mail-Adresse stimmt nicht.', 'lindenweg16' ) );
		}
		if ( '' === $subject || '' === trim( $body ) ) {
			return Kit::fail( __( 'Betreff und Text dürfen nicht leer sein.', 'lindenweg16' ) );
		}
		if ( ! Kit::mail( $to, $subject, $body, 'Rechnung-' . $r->rechnungsnummer . '.pdf', $content ) ) {
			return Kit::fail( __( 'Die Mail konnte nicht verschickt werden. Bitte die Mail-Einstellungen der Website prüfen.', 'lindenweg16' ), 502 );
		}

		AuditLog::record( 'rechnung_versendet', 'rechnung', (int) $r->id, array( 'an' => $to ) );

		return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'Rechnung verschickt.', 'lindenweg16' ) ) );
	}
}
