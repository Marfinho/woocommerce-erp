<?php
/**
 * Versandlabel der DHL erzeugen und stornieren.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Dhl;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\Installer;
use Lindenweg16\Core\Settings;
use Lindenweg16\Modules\Betrieb\ArticleRepository;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrintQueueService;
use Lindenweg16\Modules\Production\DhlTracking;

/**
 * Der Vorgang von der Bestellung bis zum abgelegten Label.
 *
 * Hier laufen die Teile zusammen: Adresse aus der Bestellung, Gewicht aus
 * dem Artikelstamm, Produkt und Abrechnungsnummer aus den Einstellungen,
 * Aufruf der Schnittstelle, Ablage des PDFs – und die Sendungsnummer
 * geht sofort in die Sendungsverfolgung, damit der Kunde sie im Konto
 * sieht, ohne dass sie jemand abtippt.
 */
class DhlShipping {

	/**
	 * Weitere Sendungsnummern (ab dem zweiten Paket) an der Bestellung.
	 */
	const META_MORE = '_lw16_dhl_weitere';

	/**
	 * Absender aus den Firmenstammdaten.
	 *
	 * @return array Anschrift in der Struktur der DHL.
	 */
	public static function shipper() {
		$strasse = DhlAddress::split_street( (string) Settings::get( 'firma_strasse', '' ) );
		$ort     = DhlAddress::split_postal_city( (string) Settings::get( 'firma_plz_ort', '' ) );

		return DhlAddress::to_dhl(
			array(
				'name1'      => (string) Settings::get( 'firma_name', '' ),
				'strasse'    => $strasse['strasse'],
				'hausnummer' => $strasse['hausnummer'],
				'plz'        => $ort['plz'],
				'ort'        => $ort['ort'],
				'land'       => (string) Settings::get( 'dhl_versand_land', 'DE' ),
				'email'      => (string) Settings::get( 'firma_email', '' ),
				'telefon'    => (string) Settings::get( 'firma_telefon', '' ),
			)
		);
	}

	/**
	 * Empfänger aus der Bestellung.
	 *
	 * Die Lieferanschrift gewinnt; fehlt sie, ist die Rechnungsanschrift
	 * gemeint – so hält es WooCommerce bei Abholung und digitalen Waren.
	 *
	 * @param \WC_Order $order Bestellung.
	 * @return array
	 */
	public static function consignee( $order ) {
		$versand = trim( (string) $order->get_shipping_address_1() );
		$nutze   = '' !== $versand ? 'shipping' : 'billing';

		$strasse = DhlAddress::split_street(
			'shipping' === $nutze ? $order->get_shipping_address_1() : $order->get_billing_address_1()
		);

		$firma = 'shipping' === $nutze ? $order->get_shipping_company() : $order->get_billing_company();
		$name  = 'shipping' === $nutze
			? trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() )
			: trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

		// Steht eine Firma da, gehört sie in die erste Zeile: Sie steht am
		// Klingelschild, der Name des Bestellers oft nicht.
		return DhlAddress::to_dhl(
			array(
				'name1'      => '' !== trim( (string) $firma ) ? $firma : $name,
				'name2'      => '' !== trim( (string) $firma ) ? $name : '',
				'strasse'    => $strasse['strasse'],
				'hausnummer' => $strasse['hausnummer'],
				'zusatz'     => 'shipping' === $nutze ? $order->get_shipping_address_2() : $order->get_billing_address_2(),
				'plz'        => 'shipping' === $nutze ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
				'ort'        => 'shipping' === $nutze ? $order->get_shipping_city() : $order->get_billing_city(),
				'land'       => 'shipping' === $nutze ? $order->get_shipping_country() : $order->get_billing_country(),
				'email'      => $order->get_billing_email(),
				'telefon'    => $order->get_billing_phone(),
			)
		);
	}

	/**
	 * Gewicht einer Bestellung in Gramm.
	 *
	 * Führend ist der Artikelstamm des Betriebs – dort steht das
	 * gewogene Bauteilgewicht. Erst wenn es das nicht gibt, zählt das
	 * Gewicht am Shop-Produkt. Dazu kommt der Verpackungszuschlag aus den
	 * Einstellungen: Karton und Polster wiegen mit, und ein Label, das
	 * 200 g unter dem tatsächlichen Gewicht liegt, ist eine Nachzahlung.
	 *
	 * @param \WC_Order $order Bestellung.
	 * @return float Gramm.
	 */
	public static function weight_g( $order ) {
		$gramm = 0.0;

		// Gewogenes Bauteilgewicht je Zeile des Snapshots; fehlt es bei einer
		// Position, zählt das Shop-Gewicht dieser Position.
		$lines   = \Lindenweg16\Modules\Betrieb\OrderLineRepository::lines_for_order( $order );
		$by_item = array();

		foreach ( $lines as $line ) {
			$weight = 0.0;
			$article = ArticleRepository::find( (int) $line['article_id'] );

			if ( $article && ! empty( $article['weight_g'] ) ) {
				$weight = (float) $article['weight_g'];
			}

			$by_item[ (int) $line['item_id'] ][] = $weight * (float) $line['qty'];
		}

		foreach ( $order->get_items() as $item_id => $item ) {
			$parts  = $by_item[ (int) $item_id ] ?? array();
			$summe  = array_sum( $parts );
			$einzeln = 0.0;

			if ( $parts && $summe > 0 && ! in_array( 0.0, $parts, true ) ) {
				$gramm += $summe;
				continue;
			}

			if ( function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( (int) $item->get_product_id() );

				if ( $product && $product->get_weight() ) {
					$einzeln = self::to_grams( (float) $product->get_weight() );
				}
			}

			$gramm += $einzeln > 0 ? $einzeln * (float) $item->get_quantity() : $summe;
		}

		return $gramm + (float) Settings::get( 'dhl_versand_verpackung_g', 150 );
	}

	/**
	 * Shop-Gewicht in Gramm umrechnen.
	 *
	 * @param float $wert Gewicht in der Shop-Einheit.
	 * @return float
	 */
	public static function to_grams( $wert ) {
		$einheit = function_exists( 'get_option' ) ? (string) get_option( 'woocommerce_weight_unit', 'kg' ) : 'kg';

		return self::convert_weight( $wert, $einheit );
	}

	/**
	 * Gewicht aus einer Shop-Einheit in Gramm – reine Logik.
	 *
	 * @param float  $wert    Wert.
	 * @param string $einheit kg, g, lbs oder oz.
	 * @return float
	 */
	public static function convert_weight( $wert, $einheit ) {
		$wert = (float) $wert;

		switch ( strtolower( trim( (string) $einheit ) ) ) {
			case 'g':
				return $wert;
			case 'lbs':
				return $wert * 453.59237;
			case 'oz':
				return $wert * 28.349523125;
			default:
				return $wert * 1000;
		}
	}

	/**
	 * Auftrag für eine Bestellung zusammenstellen.
	 *
	 * @param \WC_Order $order   Bestellung.
	 * @param array     $wunsch  Übersteuerungen aus dem Formular (product, weight_g, bulky).
	 * @return array
	 */
	public static function order_request( $order, array $wunsch = array() ) {
		$consignee = self::consignee( $order );
		$land      = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
		$gewicht   = isset( $wunsch['weight_g'] ) && $wunsch['weight_g'] > 0
			? (float) $wunsch['weight_g']
			: self::weight_g( $order );

		$product = isset( $wunsch['product'] ) && '' !== $wunsch['product']
			? (string) $wunsch['product']
			: DhlProduct::for_destination( $land, $gewicht, 1 === (int) Settings::get( 'dhl_versand_warenpost', 0 ) );

		// In der Sandbox bucht die DHL auf ihre eigene Testkundennummer.
		// Die echte EKP dort mitzuschicken ergäbe eine Abrechnungsnummer,
		// die es in der Testumgebung nicht gibt – die Ablehnung sähe dann
		// nach einem Adressfehler aus.
		$zugang = DhlSandbox::billing(
			DhlClient::sandbox(),
			array(
				'ekp'       => (string) Settings::get( 'dhl_versand_ekp', '' ),
				'teilnahme' => self::participation( $product ),
				'profil'    => (string) Settings::get( 'dhl_versand_profil', 'STANDARD_GRUPPENPROFIL' ),
			)
		);

		return DhlRequest::build(
			array(
				'profile'       => $zugang['profil'],
				'product'       => $product,
				'billingNumber' => DhlProduct::billing_number(
					$zugang['ekp'],
					$product,
					$zugang['teilnahme']
				),
				'refNo'         => ! empty( $wunsch['ref_no'] ) ? (string) $wunsch['ref_no'] : (string) $order->get_order_number(),
				'shipper'       => self::shipper(),
				'consignee'     => $consignee,
				'weight_g'      => $gewicht,
				'email'         => $order->get_billing_email(),
				'notify'        => 1 === (int) Settings::get( 'dhl_versand_vorabmeldung', 1 ),
				'bulky'         => ! empty( $wunsch['bulky'] ),
				'dim'           => isset( $wunsch['dim'] ) ? $wunsch['dim'] : null,
			)
		);
	}

	/**
	 * Teilnahme zu einem Produkt.
	 *
	 * Die DHL vergibt sie je Verfahren. Für die meisten Kunden ist es
	 * überall dieselbe – deshalb dient die allgemeine Teilnahme als
	 * Rückfall, wenn für dieses Produkt keine eigene gepflegt ist.
	 *
	 * @param string $product Produktschlüssel.
	 * @return string
	 */
	public static function participation( $product ) {
		$eigene = trim( (string) Settings::get( 'dhl_versand_teilnahme_' . strtolower( DhlProduct::procedure( $product ) ), '' ) );

		return '' !== $eigene ? $eigene : trim( (string) Settings::get( 'dhl_versand_teilnahme', '' ) );
	}

	/**
	 * Label erzeugen, ablegen und die Sendungsnummer weiterreichen.
	 *
	 * @param int   $order_id Bestellung.
	 * @param array $wunsch   Übersteuerungen aus dem Formular.
	 * @return array {ok, message, shipment_no}
	 */
	public static function create_label( $order_id, array $wunsch = array() ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order ) {
			return self::fehler( __( 'Bestellung nicht gefunden.', 'lindenweg16' ) );
		}

		$weiteres = ! empty( $wunsch['weiteres'] );

		if ( ! $weiteres && DhlLabelRepository::for_order( $order_id ) ) {
			return self::fehler( __( 'Für diese Bestellung gibt es schon ein Label. Für ein zweites Paket „Weiteres Label“ wählen, sonst erst stornieren.', 'lindenweg16' ) );
		}

		// Ein weiteres Paket hat sein eigenes Gewicht: Das der ganzen Bestellung wäre falsch.
		if ( $weiteres && ( ! isset( $wunsch['weight_g'] ) || (float) $wunsch['weight_g'] <= 0 ) ) {
			return self::fehler( __( 'Für ein weiteres Label bitte das Gewicht dieses Pakets in Gramm angeben.', 'lindenweg16' ) );
		}

		$fehlende_zugaenge = DhlClient::missing_credentials();

		if ( $fehlende_zugaenge ) {
			/* translators: %s: Liste fehlender Angaben. */
			return self::fehler( sprintf( __( 'Der DHL-Zugang ist unvollständig: %s.', 'lindenweg16' ), implode( ', ', $fehlende_zugaenge ) ) );
		}

		$auftrag = self::order_request( $order, $wunsch );
		$fehlt   = DhlRequest::missing( $auftrag );

		if ( $fehlt ) {
			/* translators: %s: Liste fehlender Angaben. */
			return self::fehler( sprintf( __( 'So kann kein Label entstehen – es fehlt: %s.', 'lindenweg16' ), implode( '; ', $fehlt ) ) );
		}

		// Sperre vor dem Aufruf: Zeile „angefragt“ mit eindeutigem Schlüssel
		// (Auftrag-Paketnummer), der zugleich die DHL-Referenz ist.
		$lauf = DhlIdempotenz::run(
			new DhlLabelStore(),
			(int) $order_id,
			static function ( $key ) use ( $order, $wunsch, &$auftrag ) {
				$wunsch['ref_no'] = $key;
				$auftrag          = self::order_request( $order, $wunsch );

				return DhlClient::create( $auftrag );
			}
		);

		if ( DhlIdempotenz::GESPERRT === $lauf['status'] || DhlIdempotenz::UNKLAR === $lauf['status'] ) {
			return self::fehler( $lauf['message'], $lauf['status'] );
		}

		$antwort = $lauf['antwort'];

		if ( DhlIdempotenz::FEHLER === $lauf['status'] ) {
			return self::fehler(
				$antwort['messages']
					? implode( ' ', $antwort['messages'] )
					: __( 'Die DHL hat das Label abgelehnt.', 'lindenweg16' )
			);
		}

		$datei = self::store_pdf( $order_id, $antwort );

		if ( '' === $datei ) {
			// Die Sendung ist gebucht, die Datei fehlt: nicht freigeben, sonst
			// entstünde beim nächsten Klick ein zweites, bezahltes Label.
			( new DhlLabelStore() )->unklar( $lauf['id'], 'Label gebucht (' . $antwort['shipment_no'] . '), Ablage fehlgeschlagen' );

			return self::fehler( __( 'Das Label kam an, ließ sich aber nicht ablegen. Prüfe die Schreibrechte im Dokumentenverzeichnis. Die Sendung ist bei der DHL gebucht; der Auftrag bleibt gesperrt, bis abgeglichen ist.', 'lindenweg16' ), 'unklar' );
		}

		$shipment = $auftrag['shipments'][0];

		// Porto aus den Vertragspreisen nachrechnen: Die DHL nennt beim Label keinen Preis.
		$land    = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
		$porto   = DhlCost::estimate( DhlCost::config(), (string) $shipment['product'], (string) $land, (float) $shipment['details']['weight']['value'], ! empty( $wunsch['bulky'] ), current_time( 'Y-m-d' ) );

		$label_id = DhlLabelRepository::complete(
			$lauf['id'],
			array(
				'order_id'       => (int) $order_id,
				'shipment_no'    => $antwort['shipment_no'],
				'product'        => $shipment['product'],
				'billing_number' => $shipment['billingNumber'],
				'filename'       => $datei,
				'weight_g'       => (int) $shipment['details']['weight']['value'],
				'kosten_netto'   => $porto['ok'] ? $porto['net'] : null,
				'kosten_info'    => $porto['ok'] ? DhlCost::describe( $porto['parts'] ) : $porto['message'],
			)
		);

		self::sync_tracking( (int) $order_id );
		self::sync_cost( (int) $order_id );

		// Druck-Warteschlange: erst jetzt, wo das Label wirklich erzeugt
		// UND abgelegt ist – nie bei einem DHL- oder Ablagefehler.
		PrintQueueService::maybe_enqueue_for_label( (int) $order_id, $label_id, $datei );

		AuditLog::record(
			'dhl_label_erzeugt',
			'order',
			(int) $order_id,
			array(
				'sendung' => $antwort['shipment_no'],
				'produkt' => $shipment['product'],
				'gewicht' => $shipment['details']['weight']['value'],
			)
		);

		return array(
			'ok'          => true,
			'status'      => 'erzeugt',
			'shipment_no' => $antwort['shipment_no'],
			'message'     => sprintf(
				/* translators: %s: Sendungsnummer. */
				__( 'Label erzeugt. Sendungsnummer %s – die Sendungsverfolgung kennt sie bereits.', 'lindenweg16' ),
				$antwort['shipment_no']
			),
		);
	}

	/**
	 * Unklaren Versuch freigeben (neues Label wieder möglich).
	 *
	 * Gilt nur nach dem Abgleich: Die DHL kennt zur Referenz keine Sendung.
	 *
	 * @param int $label_id Zeile im Zustand angefragt/unklar.
	 * @return array {ok, message}
	 */
	public static function release_unclear( $label_id ) {
		if ( ! DhlLabelRepository::release_unclear( (int) $label_id ) ) {
			return self::fehler( __( 'Kein offener Versuch zum Freigeben.', 'lindenweg16' ) );
		}

		AuditLog::record( 'dhl_versuch_freigegeben', 'dhl_label', (int) $label_id, array() );

		return array(
			'ok'      => true,
			'message' => __( 'Versuch freigegeben. Ein neues Label ist wieder möglich.', 'lindenweg16' ),
		);
	}

	/**
	 * Label stornieren.
	 *
	 * @param int $label_id Label.
	 * @return array {ok, message}
	 */
	public static function void_label( $label_id ) {
		$label = DhlLabelRepository::find( $label_id );

		if ( ! $label || $label->storniert ) {
			return self::fehler( __( 'Kein stornierbares Label.', 'lindenweg16' ) );
		}

		$antwort = DhlClient::void( $label->shipment_no, (string) Settings::get( 'dhl_versand_profil', 'STANDARD_GRUPPENPROFIL' ) );

		if ( ! $antwort['ok'] ) {
			$grund = $antwort['messages']
				? implode( ' ', $antwort['messages'] )
				: __( 'Die DHL hat die Stornierung abgelehnt.', 'lindenweg16' );

			return self::fehler( $grund . ' ' . __( 'Nach dem Tagesabschluss der DHL oder nach der Abholung lässt sich ein Label oft nicht mehr stornieren. Dann bleibt „Im ERP ausblenden“: Das Label verschwindet hier, bleibt bei der DHL aber gültig.', 'lindenweg16' ) );
		}

		DhlLabelRepository::mark_voided( (int) $label->id );
		self::sync_tracking( (int) $label->order_id );
		self::sync_cost( (int) $label->order_id );

		AuditLog::record( 'dhl_label_storniert', 'order', (int) $label->order_id, array( 'sendung' => $label->shipment_no ) );

		return array(
			'ok'      => true,
			'message' => __( 'Label storniert. Die Frankierung wird nicht berechnet.', 'lindenweg16' ),
		);
	}

	/**
	 * Label nur im ERP ausblenden – bei der DHL bleibt es gültig.
	 *
	 * Für Labels, die sich bei der DHL nicht mehr stornieren lassen (nach dem
	 * Tagesabschluss, nach der Abholung), damit ein neues entstehen kann. Wie
	 * ein storniertes Label zählt es danach nicht mehr für Porto und
	 * Sendungsverfolgung; es steht im Protokoll.
	 *
	 * @param int $label_id Label.
	 * @return array {ok, message}
	 */
	public static function hide_label( $label_id ) {
		$label = DhlLabelRepository::find( $label_id );

		if ( ! $label || $label->storniert ) {
			return self::fehler( __( 'Kein Label zum Ausblenden.', 'lindenweg16' ) );
		}

		DhlLabelRepository::mark_voided( (int) $label->id );
		self::sync_tracking( (int) $label->order_id );
		self::sync_cost( (int) $label->order_id );

		AuditLog::record( 'dhl_label_ausgeblendet', 'order', (int) $label->order_id, array( 'sendung' => $label->shipment_no, 'hinweis' => 'bei der DHL nicht storniert' ) );

		return array(
			'ok'      => true,
			'message' => __( 'Das Label ist im ERP ausgeblendet. Bei der DHL bleibt es gültig und ist dort nicht storniert.', 'lindenweg16' ),
		);
	}

	/**
	 * PDF ablegen und Dateinamen zurückgeben.
	 *
	 * @param int   $order_id Bestellung.
	 * @param array $antwort  Ergebnis der Schnittstelle.
	 * @return string Dateiname oder leer.
	 */
	protected static function store_pdf( $order_id, array $antwort ) {
		$inhalt = '';

		if ( '' !== $antwort['label_b64'] ) {
			$inhalt = base64_decode( $antwort['label_b64'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		} elseif ( '' !== $antwort['label_url'] ) {
			$laden = wp_remote_get( $antwort['label_url'], array( 'timeout' => 30 ) );

			if ( ! is_wp_error( $laden ) ) {
				$inhalt = wp_remote_retrieve_body( $laden );
			}
		}

		if ( ! $inhalt ) {
			return '';
		}

		Installer::ensure_docs_dir();

		$datei = DhlLabelRepository::filename( $order_id, $antwort['shipment_no'] );
		$pfad  = DhlLabelRepository::path( $datei );

		return false === file_put_contents( $pfad, $inhalt ) ? '' : $datei; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Sendungsnummern einer Bestellung in die Sendungsverfolgung übernehmen.
	 *
	 * Die erste gültige Nummer steht in der Sendungsverfolgung (dort wird der
	 * Verlauf abgerufen); jede weitere liegt an der Bestellung und erscheint
	 * mit Link im Kundenkonto. Nach dem Stornieren rückt die nächste nach.
	 *
	 * @param int $order_id Bestellung.
	 */
	public static function sync_tracking( $order_id ) {
		$numbers = array();

		foreach ( DhlLabelRepository::all_for_order( $order_id ) as $label ) {
			$numbers[] = (string) $label->shipment_no;
		}

		$split = self::split_numbers( $numbers );

		// Jedes gültige Label ist ein Paket mit eigener Zeile in der
		// Sendungsverfolgung; Nummern stornierter Labels fallen heraus.
		$plan = DhlTracking::plan_sync(
			array_map(
				function ( $row ) {
					return (string) $row->tracking_nummer;
				},
				DhlTracking::rows_for_order( (int) $order_id )
			),
			$numbers,
			DhlLabelRepository::voided_numbers( (int) $order_id )
		);

		foreach ( $plan['remove'] as $nummer ) {
			DhlTracking::remove_number( (int) $order_id, $nummer );
		}

		foreach ( $plan['add'] as $nummer ) {
			DhlTracking::add_number( (int) $order_id, $nummer );
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( $order ) {
			if ( $split['more'] ) {
				$order->update_meta_data( self::META_MORE, $split['more'] );
			} else {
				$order->delete_meta_data( self::META_MORE );
			}

			$order->save();
		}
	}

	/**
	 * Porto der gültigen Labels in die Betriebsakte der Bestellung eintragen.
	 *
	 * Das Feld „tatsächliche Versandkosten“ der Betriebsakte bekommt die
	 * berechnete Summe (netto). Ohne Preise bleibt ein von Hand eingetragener
	 * Wert unberührt.
	 *
	 * @param int $order_id Bestellung.
	 */
	public static function sync_cost( $order_id ) {
		global $wpdb;

		$sum = DhlLabelRepository::cost_for_order( $order_id );
		$row = \Lindenweg16\Modules\Betrieb\OrderOpsRepository::find_by_order( $order_id );

		if ( ! $row ) {
			return;
		}

		// Alle Labels storniert: den eingetragenen Wert leeren, sonst bliebe der alte Betrag stehen.
		if ( null === $sum && $row['shipping_cost_actual'] > 0 && ! DhlLabelRepository::all_for_order( $order_id ) ) {
			$sum = 0.0;
		}

		if ( null === $sum ) {
			return;
		}

		$wpdb->update(
			\Lindenweg16\Modules\Betrieb\OrderOpsRepository::table(),
			array( 'shipping_cost_actual' => $sum > 0 ? $sum : null ),
			array( 'id' => (int) $row['id'] )
		);
	}

	/**
	 * Erste Nummer und die übrigen trennen – reine Regel.
	 *
	 * @param string[] $numbers Nummern der gültigen Labels, älteste zuerst.
	 * @return array {primary, more}
	 */
	public static function split_numbers( array $numbers ) {
		$numbers = array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $numbers ) ), 'strlen' ) ) );

		return array(
			'primary' => $numbers ? $numbers[0] : '',
			'more'    => array_slice( $numbers, 1 ),
		);
	}

	/**
	 * Sendungsnummer in die Sendungsverfolgung schreiben.
	 *
	 * Ohne diesen Schritt müsste jemand die Nummer, die eben entstanden
	 * ist, von Hand in dasselbe Plugin eintippen, damit der Kunde sie im
	 * Konto sieht. Seit DB_VERSION 66 kommt jede Nummer als eigenes Paket
	 * dazu, statt die bisherige zu ersetzen.
	 *
	 * @param int    $order_id    Bestellung.
	 * @param string $shipment_no Sendungsnummer.
	 */
	public static function hand_over_tracking( $order_id, $shipment_no ) {
		DhlTracking::add_number( (int) $order_id, (string) $shipment_no );
	}

	/**
	 * Fehlerergebnis.
	 *
	 * @param string $message Meldung.
	 * @return array
	 */
	protected static function fehler( $message, $status = 'fehler' ) {
		return array(
			'ok'          => false,
			'status'      => $status,
			'shipment_no' => '',
			'message'     => $message,
		);
	}
}
