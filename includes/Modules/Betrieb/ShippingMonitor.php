<?php
/**
 * Versandmonitor: welche DHL-Labels es gibt und was der Tracking-Cache
 * zu ihren Sendungen weiß – nur lesend.
 *
 * Die Daten kommen aus drei Quellen, die nebeneinander gepflegt werden und
 * deshalb auseinanderlaufen können:
 *
 * - `lw16_shipping_labels`: jedes Label, das dieses Plugin bei DHL gekauft
 *   (und ggf. storniert) hat,
 * - `lw16_tracking_cache`: der letzte Stand der Sendungsverfolgung je
 *   Bestellung – vom Cron oder von Hand abgerufen, **nicht live**,
 * - `woocommerce_stc_shipments`: die Sendungen von Shiptastic, falls das
 *   Plugin installiert ist.
 *
 * Die Klasse liest nur. Die Regeln für „Auffälligkeiten“ sind reine
 * Funktionen über Arrays, damit sie ohne Datenbank getestet werden können.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Liest Labels, Tracking-Cache und Shiptastic-Sendungen und bewertet sie.
 */
class ShippingMonitor {

	/**
	 * Höchstzahl Zeilen aus Tracking-Cache und Shiptastic. Die Labels werden
	 * vollständig gelesen, sonst stimmen die Kennzahlen nicht.
	 */
	const LIMIT = 200;

	/**
	 * Shiptastic-Status „versandbereit“ (ohne Präfix).
	 */
	const STC_READY = 'ready-for-shipping';

	/**
	 * Alles für die Seite auf einmal.
	 *
	 * @return array{labels: array, tracking: array, shipments: array, shiptastic: bool}
	 */
	public static function load() {
		$shiptastic = self::shiptastic_available();

		return array(
			'labels'     => self::labels(),
			'tracking'   => self::tracking(),
			'shipments'  => $shiptastic ? self::shipments() : array(),
			'shiptastic' => $shiptastic,
		);
	}

	/**
	 * Labels mit Label- und Sendungsstatus, neueste zuerst.
	 *
	 * `tracking_id` ist nur gesetzt, wenn es im Cache eine Zeile mit genau
	 * dieser Sendungsnummer gibt – daran hängt die Regel „ohne Cache-Eintrag“.
	 *
	 * @return array[]
	 */
	public static function labels() {
		global $wpdb;

		$l = $wpdb->prefix . 'lw16_shipping_labels';
		$t = $wpdb->prefix . 'lw16_tracking_cache';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nur Tabellennamen.
		$rows = $wpdb->get_results(
			"SELECT l.id, l.order_id, l.shipment_no,
			        IF(l.storniert = 1, 'storniert', 'aktiv') AS label_status,
			        t.id AS tracking_id, t.aktueller_status AS sendungsstatus, t.status_code AS sendungsstatus_code, t.letzter_abruf,
			        l.weight_g, l.kosten_netto, l.erstellt_am, l.storniert_am
			 FROM {$l} l
			 LEFT JOIN {$t} t ON t.tracking_nummer = l.shipment_no
			 WHERE l.status = 'erzeugt'
			 ORDER BY l.id DESC",
			ARRAY_A
		);

		return self::unique_by_id( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Tracking-Cache, neueste Abrufe zuerst (nie abgerufene am Ende).
	 *
	 * @return array[]
	 */
	public static function tracking() {
		global $wpdb;

		$t = $wpdb->prefix . 'lw16_tracking_cache';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nur Tabellenname.
				"SELECT id, order_id, tracking_nummer, aktueller_status, status_code, voraussichtliches_lieferdatum, events, letzter_abruf
				 FROM {$t}
				 ORDER BY letzter_abruf IS NULL, letzter_abruf DESC, id DESC
				 LIMIT %d",
				self::LIMIT
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Gibt es die Tabelle von Shiptastic?
	 *
	 * @return bool
	 */
	public static function shiptastic_available() {
		global $wpdb;

		$table = $wpdb->prefix . 'woocommerce_stc_shipments';

		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Werden Bestellungen in den HPOS-Tabellen gespeichert?
	 *
	 * @return bool
	 */
	public static function hpos() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Shiptastic-Sendungen mit Bestellstatus, neueste zuerst.
	 *
	 * Mit HPOS steht der Bestellstatus in `wc_orders.status`, ohne in
	 * `posts.post_status` (Beitragstyp shop_order).
	 *
	 * @return array[]
	 */
	public static function shipments() {
		global $wpdb;

		$s = $wpdb->prefix . 'woocommerce_stc_shipments';

		if ( self::hpos() ) {
			$join   = "LEFT JOIN {$wpdb->prefix}wc_orders o ON o.id = s.shipment_order_id";
			$status = 'o.status';
		} else {
			$join   = "LEFT JOIN {$wpdb->posts} o ON o.ID = s.shipment_order_id AND o.post_type = 'shop_order'";
			$status = 'o.post_status';
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nur Tabellen- und Spaltennamen aus festem Code.
				"SELECT s.shipment_id, s.shipment_order_id, s.shipment_status, s.shipment_type,
				        s.shipment_tracking_id, s.shipment_shipping_provider, s.shipment_country,
				        s.shipment_date_created, s.shipment_date_sent, {$status} AS bestellstatus
				 FROM {$s} s
				 {$join}
				 ORDER BY s.shipment_id DESC
				 LIMIT %d",
				self::LIMIT
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Eine Zeile je Label – falls dieselbe Sendungsnummer zweimal im Cache
	 * steht, vervielfacht der JOIN sonst die Zeile.
	 *
	 * @param array[] $rows Zeilen.
	 * @return array[]
	 */
	public static function unique_by_id( array $rows ) {
		$out = array();
		foreach ( $rows as $row ) {
			$id = isset( $row['id'] ) ? (string) $row['id'] : '';
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = $row;
			}
		}

		return array_values( $out );
	}

	/**
	 * Ist das Label aktiv (nicht storniert)?
	 *
	 * @param array $label Labelzeile.
	 * @return bool
	 */
	public static function is_active( array $label ) {
		return isset( $label['label_status'] ) && 'aktiv' === $label['label_status'];
	}

	/**
	 * Hat das Label einen Sendungsstatus aus dem Cache?
	 *
	 * @param array $label Labelzeile.
	 * @return bool
	 */
	public static function has_status( array $label ) {
		return isset( $label['sendungsstatus'] ) && '' !== trim( (string) $label['sendungsstatus'] );
	}

	/**
	 * Ist der zwischengespeicherte Status eine Fehlermeldung des Abrufs?
	 *
	 * DhlTracking schreibt „API-Fehler: …“ (DHL antwortet nicht mit 200)
	 * oder „Fehler: …“ (Verbindung gescheitert) in das Statusfeld.
	 *
	 * @param string|null $status Status.
	 * @return bool
	 */
	public static function is_error_status( $status ) {
		$status = ltrim( (string) $status );

		return 0 === strpos( $status, 'API-Fehler' ) || 0 === strpos( $status, 'Fehler:' );
	}

	/**
	 * Stornierte Labels ausblenden.
	 *
	 * @param array[] $labels    Labels.
	 * @param bool    $hide      Ausblenden?
	 * @return array[]
	 */
	public static function filter_labels( array $labels, $hide ) {
		if ( ! $hide ) {
			return $labels;
		}

		return array_values( array_filter( $labels, array( __CLASS__, 'is_active' ) ) );
	}

	/**
	 * Ereignisse aus dem JSON-Text des Caches, neueste zuerst.
	 *
	 * Kaputtes JSON führt nicht zum Abbruch: `ok` ist dann false und die
	 * Liste leer. Einträge ohne Felder bekommen leere Texte.
	 *
	 * @param string|null $json JSON-Text.
	 * @return array{ok: bool, events: array[]}
	 */
	public static function parse_events( $json ) {
		$json = trim( (string) $json );

		if ( '' === $json ) {
			return array( 'ok' => true, 'events' => array() );
		}

		$data = json_decode( $json, true );

		if ( ! is_array( $data ) ) {
			return array( 'ok' => false, 'events' => array() );
		}

		$events = array();
		foreach ( $data as $ev ) {
			if ( ! is_array( $ev ) ) {
				continue;
			}
			$events[] = array(
				'status'      => isset( $ev['status'] ) && is_scalar( $ev['status'] ) ? (string) $ev['status'] : '',
				'kuerzel'     => isset( $ev['kuerzel'] ) && is_scalar( $ev['kuerzel'] ) ? (string) $ev['kuerzel'] : '',
				'code'        => isset( $ev['code'] ) && is_scalar( $ev['code'] ) ? (string) $ev['code'] : '',
				'ort'         => isset( $ev['ort'] ) && is_scalar( $ev['ort'] ) ? (string) $ev['ort'] : '',
				'zeitstempel' => isset( $ev['zeitstempel'] ) && is_scalar( $ev['zeitstempel'] ) ? (string) $ev['zeitstempel'] : '',
			);
		}

		// Neueste zuerst; ohne lesbare Zeit ans Ende, Reihenfolge sonst stabil.
		$keyed = array();
		foreach ( $events as $i => $ev ) {
			$ts      = '' !== $ev['zeitstempel'] ? strtotime( $ev['zeitstempel'] ) : false;
			$keyed[] = array( false === $ts ? PHP_INT_MIN : $ts, $i, $ev );
		}
		usort(
			$keyed,
			function ( $a, $b ) {
				return $b[0] <=> $a[0] ?: $a[1] <=> $b[1];
			}
		);

		return array(
			'ok'     => true,
			'events' => array_map(
				function ( $k ) {
					return $k[2];
				},
				$keyed
			),
		);
	}

	/**
	 * Jüngster Abruf im Cache.
	 *
	 * @param array[] $tracking Cache-Zeilen.
	 * @return string Leer, wenn noch nie abgerufen wurde.
	 */
	public static function latest_fetch( array $tracking ) {
		$max = '';
		foreach ( $tracking as $row ) {
			$v = isset( $row['letzter_abruf'] ) ? (string) $row['letzter_abruf'] : '';
			// DATETIME im Format Y-m-d H:i:s lässt sich als Text vergleichen.
			if ( '' !== $v && $v > $max ) {
				$max = $v;
			}
		}

		return $max;
	}

	/**
	 * Status ohne Präfix (wc-, gzd-, stc-), klein geschrieben.
	 *
	 * @param string|null $status Status.
	 * @return string
	 */
	public static function bare_status( $status ) {
		return (string) preg_replace( '/^(wc|gzd|stc)-/', '', strtolower( trim( (string) $status ) ) );
	}

	/**
	 * Auffälligkeiten nach den festen Regeln.
	 *
	 * 1. Aktives Label ohne Eintrag im Tracking-Cache.
	 * 2. Trackingstatus ist eine Fehlermeldung des Abrufs.
	 * 3. Shiptastic-Sendung „ready-for-shipping“, Bestellung aber abgeschlossen.
	 * 4. Shiptastic-Trackingnummer passt zu keinem aktiven Label derselben
	 *    Bestellung – nur, wenn die Bestellung aktive Labels hat und die
	 *    Sendung eine Nummer trägt; Retouren sind ausgenommen.
	 *
	 * @param array[] $labels    Labels (aus labels()).
	 * @param array[] $tracking  Tracking-Cache (aus tracking()).
	 * @param array[] $shipments Shiptastic-Sendungen (aus shipments()).
	 * @return array[] Je Eintrag: regel, order_id, referenz, text.
	 */
	public static function anomalies( array $labels, array $tracking, array $shipments ) {
		$out    = array();
		$aktive = array();

		foreach ( $labels as $label ) {
			if ( ! self::is_active( $label ) ) {
				continue;
			}

			$order = (int) $label['order_id'];
			$nr    = trim( (string) $label['shipment_no'] );

			$aktive[ $order ][] = $nr;

			if ( empty( $label['tracking_id'] ) ) {
				$out[] = array(
					'regel'    => 'ohne_cache',
					'order_id' => $order,
					'referenz' => $nr,
					'text'     => __( 'Aktives Label ohne Eintrag im Tracking-Cache – diese Sendung wird nicht verfolgt. In der Bestellung unter „DHL Sendungsverfolgung“ als weiteres Paket eintragen.', 'lindenweg16' ),
				);
			}
		}

		foreach ( $tracking as $row ) {
			if ( self::is_error_status( isset( $row['aktueller_status'] ) ? $row['aktueller_status'] : '' ) ) {
				$out[] = array(
					'regel'    => 'abruf_fehler',
					'order_id' => (int) $row['order_id'],
					'referenz' => (string) $row['tracking_nummer'],
					'text'     => __( 'Der letzte Abruf des Trackingstatus ist mit einem Fehler geendet.', 'lindenweg16' ),
				);
			}
		}

		foreach ( $shipments as $s ) {
			$order = (int) $s['shipment_order_id'];
			$ref   = '#' . (int) $s['shipment_id'];

			if ( self::STC_READY === self::bare_status( $s['shipment_status'] ) && 'completed' === self::bare_status( isset( $s['bestellstatus'] ) ? $s['bestellstatus'] : '' ) ) {
				$out[] = array(
					'regel'    => 'stc_bereit_aber_abgeschlossen',
					'order_id' => $order,
					'referenz' => $ref,
					'text'     => __( 'Shiptastic-Sendung steht auf „ready-for-shipping“, die Bestellung ist aber schon abgeschlossen.', 'lindenweg16' ),
				);
			}

			$tid = trim( (string) $s['shipment_tracking_id'] );

			if ( '' === $tid || empty( $aktive[ $order ] ) || 'return' === strtolower( (string) $s['shipment_type'] ) ) {
				continue;
			}

			if ( ! in_array( $tid, $aktive[ $order ], true ) ) {
				$out[] = array(
					'regel'    => 'stc_nummer_fremd',
					'order_id' => $order,
					'referenz' => $ref . ' · ' . $tid,
					'text'     => __( 'Die Trackingnummer der Shiptastic-Sendung gehört zu keinem aktiven Label dieser Bestellung.', 'lindenweg16' ),
				);
			}
		}

		return $out;
	}

	/**
	 * Kennzahlen für den Kopf der Seite.
	 *
	 * @param array[] $labels    Labels.
	 * @param array[] $anomalies Auffälligkeiten.
	 * @return array
	 */
	public static function kpis( array $labels, array $anomalies ) {
		$k = array(
			'aktiv'        => 0,
			'storniert'    => 0,
			'mit_status'   => 0,
			'ohne_status'  => 0,
			'kosten_netto' => 0.0,
			'auffaellig'   => count( $anomalies ),
		);

		foreach ( $labels as $label ) {
			if ( ! self::is_active( $label ) ) {
				++$k['storniert'];
				continue;
			}

			++$k['aktiv'];
			++$k[ self::has_status( $label ) ? 'mit_status' : 'ohne_status' ];
			$k['kosten_netto'] += isset( $label['kosten_netto'] ) ? (float) $label['kosten_netto'] : 0.0;
		}

		$k['kosten_netto'] = round( $k['kosten_netto'], 2 );

		return $k;
	}
}
