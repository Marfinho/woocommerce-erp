<?php
/**
 * Picklisten für den Lager-Hub: anlegen, neu berechnen, Status, Ausgabe.
 *
 * Die Listen liegen in den vorhandenen Tabellen des Moduls Betrieb
 * (lw16_picklists / lw16_picklist_items). Was dieses Modul dazugibt:
 *
 * - typ: „auftrag“ (eine Bestellung) oder „sammel“ (mehrere) – Listen ohne
 *   typ sind die bisherigen Listen (Fertigung, manuell) und gehen den Hub
 *   nichts an;
 * - version + updated_at: jede Änderung zählt hoch; der Hub erkennt damit
 *   Konflikte (409) und holt mit ?seit= nur, was sich geändert hat;
 * - flag: Hinweis, wenn sich eine Bestellung geändert hat, während die
 *   Liste schon in Arbeit war (sie wird dann nie still umgeschrieben);
 * - je Position die Herkunft („2 × aus Set GARAGE, 1 × einzeln“) und die
 *   Bestellungen mit Menge.
 *
 * Das Abhaken bucht weiterhin keinen Lagerabgang (siehe PicklistRepository).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Db;
use Lindenweg16\Core\Lock;
use Lindenweg16\Core\Log;
use Lindenweg16\Modules\Betrieb\ArticleRepository;
use Lindenweg16\Modules\Betrieb\BetriebAudit;
use Lindenweg16\Modules\Betrieb\OrderLines;
use Lindenweg16\Modules\Betrieb\PicklistRepository;

/**
 * Picklisten des Hubs.
 */
class Picklisten {

	/**
	 * Typen, die dem Hub gehören.
	 */
	const TYPEN = array( 'auftrag', 'sammel' );

	/**
	 * Tabellen.
	 *
	 * @return array {l, i, o, ort, a}
	 */
	public static function t() {
		global $wpdb;

		return array(
			'l'   => PicklistRepository::table(),
			'i'   => PicklistRepository::items_table(),
			'o'   => $wpdb->prefix . 'lw16_picklist_orders',
			'ort' => $wpdb->prefix . 'lw16_lager_ort',
			'a'   => ArticleRepository::table(),
		);
	}

	/**
	 * Jetzt in UTC.
	 *
	 * @return string
	 */
	protected static function jetzt() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/* ==================================================================
	 * Anlegen und neu berechnen
	 * ================================================================ */

	/**
	 * Positionen für Bestellungen berechnen.
	 *
	 * @param int[] $order_ids Bestellungen.
	 * @return array Positionen aus Regeln::zusammenfassen().
	 */
	public static function berechnen( array $order_ids ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return array();
		}

		$ctx    = OrderLines::context();
		$zeilen = array();

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( (int) $order_id );
			if ( ! $order ) {
				continue;
			}

			foreach ( $order->get_items() as $item ) {
				$zeilen = array_merge( $zeilen, Regeln::aufloesen( OrderLines::for_item( $item, $ctx ), $ctx, (int) $order_id ) );
			}
		}

		return Regeln::zusammenfassen( $zeilen, $ctx, (array) Einstellungen::get( 'typen' ) );
	}

	/**
	 * Aktive (nicht stornierte) Hub-Listen einer Bestellung.
	 *
	 * @param int $order_id Bestellung.
	 * @return array Zeilen der Listen.
	 */
	public static function fuer_bestellung( $order_id ) {
		global $wpdb;
		$t = self::t();

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.* FROM {$t['o']} o JOIN {$t['l']} l ON l.id = o.picklist_id WHERE o.wc_order_id = %d AND l.status <> 'storniert' ORDER BY l.id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id
			),
			ARRAY_A
		);
	}

	/**
	 * Für eine Bestellung genau einmal eine Liste anlegen.
	 *
	 * @param int $order_id Bestellung.
	 * @return int Listen-ID (vorhandene oder neue), 0 wenn nichts zu picken ist.
	 */
	public static function sicherstellen( $order_id ) {
		// Stillgelegt (E14): Den Pickweg des Betriebs gibt es nur einmal. Der Hub legt nur
		// dann Listen an, wenn er ausdrücklich eingeschaltet ist; bestehende Listen bleiben lesbar.
		if ( ! Einstellungen::aktiv() ) {
			return 0;
		}

		$order_id = (int) $order_id;
		$key      = 'lager_pl_' . $order_id;

		if ( ! Lock::acquire( $key, 5 ) ) {
			return 0;
		}

		try {
			$vorhanden = self::fuer_bestellung( $order_id );
			if ( $vorhanden ) {
				return (int) $vorhanden[0]['id'];
			}

			$rows = self::berechnen( array( $order_id ) );
			if ( ! $rows ) {
				return 0;
			}

			$id = self::anlegen( 'auftrag', array( $order_id ), $rows );
			if ( $id ) {
				Log::normal( 'lager', 'Pickliste #' . $id . ' für Bestellung #' . $order_id . ' angelegt', array( 'order_id' => $order_id ) );
			}

			return $id;
		} finally {
			Lock::release( $key );
		}
	}

	/**
	 * Liste mit Positionen und Bestellzuordnung anlegen.
	 *
	 * @param string $typ       auftrag oder sammel.
	 * @param int[]  $order_ids Bestellungen.
	 * @param array  $rows      Positionen.
	 * @param string $note      Notiz.
	 * @return int
	 */
	public static function anlegen( $typ, array $order_ids, array $rows, $note = '' ) {
		global $wpdb;
		$t = self::t();

		return (int) Db::transaction(
			function () use ( $wpdb, $t, $typ, $order_ids, $rows, $note ) {
				$jetzt = self::jetzt();
				$list  = array(
					'code'        => PicklistRepository::next_code(),
					'status'      => 'offen',
					'source'      => 'bestellungen',
					'note'        => '' !== $note ? $note : null,
					'created_at'  => $jetzt,
					'created_by'  => get_current_user_id(),
					'wc_order_id' => 'auftrag' === $typ ? (int) $order_ids[0] : null,
					'typ'         => $typ,
					'version'     => 1,
					'updated_at'  => $jetzt,
				);

				if ( false === $wpdb->insert( $t['l'], $list ) ) {
					throw new \RuntimeException( 'Pickliste konnte nicht angelegt werden: ' . $wpdb->last_error );
				}

				$id = (int) $wpdb->insert_id;

				foreach ( array_unique( array_map( 'intval', $order_ids ) ) as $o ) {
					$wpdb->insert( $t['o'], array_merge( array( 'picklist_id' => $id, 'wc_order_id' => $o ), self::bestell_kopf( $o ) ) );
				}

				self::positionen_schreiben( $id, $typ, $rows );
				BetriebAudit::record( 'create', 'picklists', $id, null, $list );

				return $id;
			}
		);
	}

	/**
	 * Bestellnummer und Kunde, einmal beim Anlegen gemerkt.
	 *
	 * @param int $order_id Bestellung.
	 * @return array {nummer, kunde}
	 */
	protected static function bestell_kopf( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order ) {
			return array(
				'nummer' => (string) (int) $order_id,
				'kunde'  => '',
			);
		}

		$vorname = (string) $order->get_billing_first_name();
		$name    = trim( ( '' !== $vorname ? mb_substr( $vorname, 0, 1 ) . '. ' : '' ) . $order->get_billing_last_name() );
		if ( '' === $name ) {
			$name = (string) $order->get_billing_company();
		}

		return array(
			'nummer' => substr( (string) $order->get_order_number(), 0, 40 ),
			'kunde'  => mb_substr( $name, 0, 190 ),
		);
	}

	/**
	 * Positionen einer Liste ersetzen.
	 *
	 * @param int    $id   Liste.
	 * @param string $typ  Typ.
	 * @param array  $rows Positionen.
	 */
	protected static function positionen_schreiben( $id, $typ, array $rows ) {
		global $wpdb;
		$t = self::t();

		$wpdb->delete( $t['i'], array( 'picklist_id' => (int) $id ) );

		foreach ( array_values( $rows ) as $index => $row ) {
			$orders = array();
			foreach ( $row['herkunft'] as $h ) {
				$orders[ (int) $h['order_id'] ] = true;
			}
			$wpdb->insert(
				$t['i'],
				array(
					'picklist_id'  => (int) $id,
					'item_type'    => 'artikel',
					'article_id'   => (int) $row['article_id'],
					'color'        => (string) $row['color'],
					'bin_id'       => null,
					// Auftragsliste: Bestellung an der Position wie bisher, damit
					// der Bestellabschluss den Platz findet (bins_for_order).
					'wc_order_id'  => 'auftrag' === $typ && 1 === count( $orders ) ? (int) key( $orders ) : null,
					'qty_required' => (float) $row['qty_required'],
					'qty_picked'   => 0,
					'sort_order'   => (int) $index,
					'origin'       => substr( Regeln::herkunft_text( $row['herkunft'] ), 0, 255 ),
					'orders_json'  => Regeln::json( $row['herkunft'] ),
				)
			);
		}
	}

	/**
	 * Version hochzählen und Zeitstempel setzen.
	 *
	 * @param int   $id     Liste.
	 * @param array $fields Weitere Felder.
	 */
	public static function beruehren( $id, array $fields = array() ) {
		global $wpdb;
		$t = self::t();

		$set  = array( 'version = version + 1', 'updated_at = %s' );
		$args = array( self::jetzt() );

		foreach ( $fields as $col => $val ) {
			$set[]  = '`' . preg_replace( '/[^a-z_]/', '', $col ) . '` = ' . ( null === $val ? 'NULL' : '%s' );
			if ( null !== $val ) {
				$args[] = $val;
			}
		}

		$args[] = (int) $id;
		$wpdb->query( $wpdb->prepare( "UPDATE {$t['l']} SET " . implode( ', ', $set ) . ' WHERE id = %d', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Eine Bestellung hat sich geändert oder ist storniert.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $ereignis geaendert oder storniert.
	 * @return array Was mit welcher Liste passiert ist (id => Reaktion).
	 */
	public static function bei_aenderung( $order_id, $ereignis ) {
		$order_id = (int) $order_id;
		$key      = 'lager_pl_' . $order_id;
		$out      = array();

		if ( ! Lock::acquire( $key, 5 ) ) {
			return $out;
		}

		try {
			foreach ( self::fuer_bestellung( $order_id ) as $list ) {
				if ( ! in_array( (string) $list['typ'], self::TYPEN, true ) ) {
					continue;
				}

				$id       = (int) $list['id'];
				$reaktion = Regeln::reaktion( Regeln::status_api( $list['status'] ), $ereignis );
				$out[ $id ] = $reaktion;

				self::reagieren( $list, $order_id, $reaktion, $ereignis );
			}
		} finally {
			Lock::release( $key );
		}

		return $out;
	}

	/**
	 * Reaktion ausführen.
	 *
	 * @param array  $list     Liste.
	 * @param int    $order_id Auslösende Bestellung.
	 * @param string $reaktion Aus Regeln::reaktion().
	 * @param string $ereignis geaendert oder storniert.
	 */
	protected static function reagieren( array $list, $order_id, $reaktion, $ereignis ) {
		global $wpdb;
		$t      = self::t();
		$id     = (int) $list['id'];
		$sammel = 'sammel' === $list['typ'];

		Db::transaction(
			function () use ( $wpdb, $t, $id, $sammel, $order_id, $reaktion, $ereignis ) {
				switch ( $reaktion ) {
					case 'neu_berechnen':
						self::positionen_schreiben( $id, $sammel ? 'sammel' : 'auftrag', self::berechnen( self::bestellungen( $id ) ) );
						self::beruehren( $id );
						break;

					case 'stornieren':
						if ( $sammel ) {
							// Nur diese Bestellung fällt heraus; die Liste bleibt
							// für die übrigen stehen, solange es welche gibt.
							$wpdb->delete( $t['o'], array( 'picklist_id' => $id, 'wc_order_id' => (int) $order_id ) );
							$rest = self::bestellungen( $id );
							if ( $rest ) {
								self::positionen_schreiben( $id, 'sammel', self::berechnen( $rest ) );
								self::beruehren( $id );
								break;
							}
						}
						self::beruehren( $id, array( 'status' => 'storniert', 'flag' => null ) );
						break;

					case 'stornieren_markieren':
						if ( $sammel ) {
							// Eine Sammelliste in Arbeit wird nicht als Ganzes
							// storniert, wenn eine von mehreren Bestellungen wegfällt.
							self::beruehren( $id, array( 'flag' => 'bestellung_storniert:' . (int) $order_id ) );
							break;
						}
						self::beruehren( $id, array( 'status' => 'storniert', 'flag' => 'storniert_in_arbeit' ) );
						break;

					case 'markieren':
						self::beruehren( $id, array( 'flag' => 'bestellung_geaendert:' . (int) $order_id ) );
						break;
				}
			}
		);

		if ( 'nichts' !== $reaktion ) {
			BetriebAudit::record( 'update', 'picklists', $id, null, array( 'lager_hub' => $reaktion, 'ereignis' => $ereignis, 'order_id' => (int) $order_id ) );
		}
	}

	/**
	 * Bestellungen einer Liste.
	 *
	 * @param int $id Liste.
	 * @return int[]
	 */
	public static function bestellungen( $id ) {
		global $wpdb;
		$t = self::t();

		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT wc_order_id FROM {$t['o']} WHERE picklist_id = %d ORDER BY wc_order_id", (int) $id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Sammelliste aus mehreren Bestellungen.
	 *
	 * Offene Auftragslisten dieser Bestellungen gehen in der Sammelliste auf
	 * (storniert mit Hinweis), sonst stünde dieselbe Ware zweimal auf Listen.
	 * Ist eine Bestellung schon in Arbeit oder fertig gepickt, wird nichts
	 * angelegt.
	 *
	 * @param int[] $order_ids Bestellungen.
	 * @return array {ok, message, id?}
	 */
	public static function sammel_anlegen( array $order_ids ) {
		if ( ! Einstellungen::aktiv() ) {
			return array(
				'ok'      => false,
				'message' => __( 'Der Pickweg des Lager-Hubs ist stillgelegt. Gepickt wird im Betrieb (Versand → Pickliste).', 'lindenweg16' ),
			);
		}

		$order_ids = array_values( array_unique( array_filter( array_map( 'intval', $order_ids ) ) ) );

		if ( count( $order_ids ) < 2 ) {
			return array(
				'ok'      => false,
				'message' => __( 'Für eine Sammelpickliste bitte mindestens zwei Bestellungen markieren.', 'lindenweg16' ),
			);
		}

		$abloesen = array();
		foreach ( $order_ids as $o ) {
			foreach ( self::fuer_bestellung( $o ) as $list ) {
				if ( 'offen' !== $list['status'] || 'auftrag' !== $list['typ'] ) {
					return array(
						'ok'      => false,
						/* translators: %d: Bestellnummer. */
						'message' => sprintf( __( 'Bestellung #%d steht schon auf einer Liste, die gepickt wird oder eine Sammelliste ist. Nichts angelegt.', 'lindenweg16' ), $o ),
					);
				}
				$abloesen[] = (int) $list['id'];
			}
		}

		$rows = self::berechnen( $order_ids );
		if ( ! $rows ) {
			return array(
				'ok'      => false,
				'message' => __( 'In diesen Bestellungen ist nichts Lagergeführtes zu picken.', 'lindenweg16' ),
			);
		}

		$id = (int) Db::transaction(
			function () use ( $order_ids, $rows, $abloesen ) {
				$id = self::anlegen( 'sammel', $order_ids, $rows );
				foreach ( $abloesen as $alt ) {
					self::beruehren( $alt, array( 'status' => 'storniert', 'flag' => 'in_sammelliste:' . $id ) );
				}
				return $id;
			}
		);

		return array(
			'ok'      => (bool) $id,
			'id'      => $id,
			/* translators: 1: Listen-ID, 2: Anzahl Bestellungen. */
			'message' => $id ? sprintf( __( 'Sammelpickliste #%1$d mit %2$d Bestellungen angelegt.', 'lindenweg16' ), $id, count( $order_ids ) ) : __( 'Die Sammelpickliste konnte nicht angelegt werden.', 'lindenweg16' ),
		);
	}

	/**
	 * Status setzen (POST picklisten/{id}/status) – nur mit passender Version.
	 *
	 * Erlaubt sind „in_arbeit“ (Start) und „offen“ (Abbruch). Ist die Liste
	 * storniert, ist das ein Konflikt: Der Hub bricht ab.
	 *
	 * @param int    $id      Liste.
	 * @param string $status  Status (Schnittstelle).
	 * @param int    $version Version, die der Aufrufer kennt.
	 * @return array {ergebnis: ok|konflikt|storniert|ungueltig|nicht_gefunden, liste?}
	 */
	public static function status_setzen( $id, $status, $version ) {
		global $wpdb;
		$t    = self::t();
		$list = self::finden( $id );

		if ( ! $list ) {
			return array( 'ergebnis' => 'nicht_gefunden' );
		}
		if ( 'storniert' === $list['status'] ) {
			return array(
				'ergebnis' => 'storniert',
				'liste'    => $list,
			);
		}
		if ( (int) $version !== (int) $list['version'] ) {
			return array(
				'ergebnis' => 'konflikt',
				'liste'    => $list,
			);
		}
		if ( ! in_array( $status, Regeln::STATUS_ENDPUNKT, true ) || ! Regeln::uebergang_erlaubt( Regeln::status_api( $list['status'] ), $status ) ) {
			return array(
				'ergebnis' => 'ungueltig',
				'liste'    => $list,
			);
		}

		$intern = Regeln::status_intern( $status );
		$felder = array( 'status = %s', 'version = version + 1', 'updated_at = %s' );
		$args   = array( $intern, self::jetzt() );
		if ( 'in_arbeit' === $intern && empty( $list['started_at'] ) ) {
			$felder[] = 'started_at = %s';
			$args[]   = self::jetzt();
		}
		$args[] = (int) $id;
		$args[] = (int) $version;

		// Ein UPDATE mit Versionsbedingung: Zwei gleichzeitige Änderungen
		// können sich nicht gegenseitig überschreiben.
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t['l']} SET " . implode( ', ', $felder ) . ' WHERE id = %d AND version = %d', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		if ( ! $n ) {
			$neu = self::finden( $id );
			return array(
				'ergebnis' => $neu && 'storniert' === $neu['status'] ? 'storniert' : 'konflikt',
				'liste'    => $neu,
			);
		}

		BetriebAudit::record( 'update', 'picklists', (int) $id, array( 'status' => $list['status'] ), array( 'status' => $intern, 'quelle' => 'lager_hub' ) );

		return array(
			'ergebnis' => 'ok',
			'liste'    => self::finden( $id ),
		);
	}

	/**
	 * Eine Hub-Liste.
	 *
	 * @param int $id Liste.
	 * @return array|null
	 */
	public static function finden( $id ) {
		global $wpdb;
		$t = self::t();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['l']} WHERE id = %d AND typ IN ('auftrag','sammel')", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ? $row : null;
	}

	/* ==================================================================
	 * Lesen für Schnittstelle und Anzeige
	 * ================================================================ */

	/**
	 * Stand für den ETag: eine Abfrage über den Index typ_updated.
	 *
	 * @return array {max, n}
	 */
	public static function stand() {
		global $wpdb;
		$t   = self::t();
		$row = $wpdb->get_row( "SELECT MAX(updated_at) AS m, COUNT(*) AS n FROM {$t['l']} WHERE typ IN ('auftrag','sammel')", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array(
			'max' => $row ? (string) $row['m'] : '',
			'n'   => $row ? (int) $row['n'] : 0,
		);
	}

	/**
	 * Listen nach Status, optional seit einem Zeitpunkt (einschließlich).
	 *
	 * @param string[]    $status Interne Status.
	 * @param string|null $seit   MySQL-Zeit (UTC) oder null.
	 * @param int         $limit  Höchstzahl.
	 * @return array Listen inkl. Positionen (Schnittstellenform).
	 */
	public static function liste( array $status, $seit, $limit ) {
		global $wpdb;
		$t = self::t();

		$where = array( "typ IN ('auftrag','sammel')", 'status IN (' . implode( ',', array_fill( 0, count( $status ), '%s' ) ) . ')' );
		$args  = $status;

		if ( $seit ) {
			$where[] = 'updated_at >= %s';
			$args[]  = $seit;
		}

		$args[] = (int) $limit;

		$lists = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$t['l']} WHERE " . implode( ' AND ', $where ) . ' ORDER BY updated_at ASC, id ASC LIMIT %d', $args ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		return self::ausgeben( $lists );
	}

	/**
	 * Listen in die Schnittstellenform bringen (docs/lager-api.md, 5.3) –
	 * drei Abfragen für alle Listen zusammen, keine Bestellung wird geladen.
	 *
	 * Über den Vertrag hinaus (optional, abwärtskompatibel): code, hinweis,
	 * je Position farbe, herkunft_text, lagerort und orte.
	 *
	 * @param array $lists Listenzeilen.
	 * @return array
	 */
	public static function ausgeben( array $lists ) {
		global $wpdb;
		$t = self::t();

		if ( ! $lists ) {
			return array();
		}

		$ids = array_map(
			static function ( $l ) {
				return (int) $l['id'];
			},
			$lists
		);
		$in  = implode( ',', $ids );

		$items = (array) $wpdb->get_results( "SELECT i.*, a.sku, a.name FROM {$t['i']} i LEFT JOIN {$t['a']} a ON a.id = i.article_id WHERE i.picklist_id IN ({$in}) ORDER BY i.picklist_id, i.sort_order, i.id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ords  = (array) $wpdb->get_results( "SELECT picklist_id, wc_order_id, nummer, kunde FROM {$t['o']} WHERE picklist_id IN ({$in}) ORDER BY wc_order_id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$orte  = self::orte_fuer( $items );

		$by_list = array();
		foreach ( $items as $i ) {
			$key      = (int) $i['article_id'] . '|' . (string) $i['color'];
			$herkunft = array();
			foreach ( (array) json_decode( (string) $i['orders_json'], true ) as $h ) {
				if ( is_array( $h ) && isset( $h['order_id'] ) ) {
					$herkunft[] = array(
						'order_id' => (int) $h['order_id'],
						'menge'    => Regeln::menge( isset( $h['menge'] ) ? $h['menge'] : 0 ),
						'aus'      => isset( $h['aus'] ) ? (string) $h['aus'] : 'einzeln',
					);
				}
			}

			$by_list[ (int) $i['picklist_id'] ][] = array(
				'id'            => (int) $i['id'],
				'artikel_id'    => (int) $i['article_id'],
				'sku'           => (string) $i['sku'],
				'bezeichnung'   => (string) $i['name'],
				'menge_soll'    => Regeln::menge( $i['qty_required'] ),
				'menge_ist'     => null === $i['picked_at'] ? null : Regeln::menge( $i['qty_picked'] ),
				'herkunft'      => $herkunft,
				'farbe'         => (string) $i['color'],
				'herkunft_text' => (string) $i['origin'],
				'lagerort'      => isset( $orte[ $key ] ) ? $orte[ $key ]['text'] : '',
				'orte'          => isset( $orte[ $key ] ) ? $orte[ $key ]['orte'] : array(),
			);
		}

		$order_map = array();
		foreach ( $ords as $o ) {
			$order_map[ (int) $o['picklist_id'] ][] = array(
				'order_id' => (int) $o['wc_order_id'],
				'nummer'   => null !== $o['nummer'] && '' !== $o['nummer'] ? (string) $o['nummer'] : (string) (int) $o['wc_order_id'],
				'kunde'    => (string) $o['kunde'],
			);
		}

		$out = array();
		foreach ( $lists as $l ) {
			$id    = (int) $l['id'];
			$out[] = array(
				'id'           => $id,
				'typ'          => (string) $l['typ'],
				'status'       => Regeln::status_api( $l['status'] ),
				'version'      => (int) $l['version'],
				'bestellungen' => isset( $order_map[ $id ] ) ? $order_map[ $id ] : array(),
				'erstellt'     => Regeln::mysql_zu_iso( $l['created_at'] ),
				'geaendert'    => Regeln::mysql_zu_iso( $l['updated_at'] ),
				'positionen'   => isset( $by_list[ $id ] ) ? $by_list[ $id ] : array(),
				'code'         => (string) $l['code'],
				'hinweis'      => (string) $l['flag'],
			);
		}

		return $out;
	}

	/**
	 * Lagerorte der Positionen in einer Abfrage.
	 *
	 * Fehlt der Ort in der Farbe der Position, gilt der Ort ohne Farbe (der
	 * Hub darf die Farbe weglassen – sie ist ein optionales Feld).
	 *
	 * @param array $items Positionen mit article_id und color.
	 * @return array "id|farbe" => {text, orte}
	 */
	public static function orte_fuer( array $items ) {
		global $wpdb;
		$t   = self::t();
		$ids = array();

		foreach ( $items as $i ) {
			$ids[ (int) $i['article_id'] ] = true;
		}

		if ( ! $ids ) {
			return array();
		}

		$rows = (array) $wpdb->get_results( "SELECT artikel_id, farbe, orte_json FROM {$t['ort']} WHERE artikel_id IN (" . implode( ',', array_keys( $ids ) ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$roh  = array();

		foreach ( $rows as $r ) {
			$orte = (array) json_decode( (string) $r['orte_json'], true );
			$roh[ (int) $r['artikel_id'] . '|' . (string) $r['farbe'] ] = array(
				'text' => Regeln::ort_text( $orte ),
				'orte' => $orte,
			);
		}

		$out = array();
		foreach ( $items as $i ) {
			$key   = (int) $i['article_id'] . '|' . (string) $i['color'];
			$ohne  = (int) $i['article_id'] . '|';
			if ( isset( $roh[ $key ] ) ) {
				$out[ $key ] = $roh[ $key ];
			} elseif ( isset( $roh[ $ohne ] ) ) {
				$out[ $key ] = $roh[ $ohne ];
			}
		}

		return $out;
	}

	/**
	 * Übersicht fürs Backend: Listen nach Status (ohne Positionen).
	 *
	 * @param string $status Interner Status oder leer für alle.
	 * @param int    $limit  Höchstzahl.
	 * @return array
	 */
	public static function uebersicht( $status = '', $limit = 200 ) {
		global $wpdb;
		$t = self::t();

		$sql = "SELECT l.*, (SELECT COUNT(*) FROM {$t['i']} i WHERE i.picklist_id = l.id) AS positionen FROM {$t['l']} l WHERE l.typ IN ('auftrag','sammel')";
		if ( '' !== $status ) {
			$sql .= $wpdb->prepare( ' AND l.status = %s', $status );
		}
		$sql .= $wpdb->prepare( ' ORDER BY l.updated_at DESC, l.id DESC LIMIT %d', (int) $limit );

		$rows = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();

		foreach ( $rows as $l ) {
			$out[] = array(
				'id'         => (int) $l['id'],
				'code'       => (string) $l['code'],
				'typ'        => (string) $l['typ'],
				'status'     => Regeln::status_api( $l['status'] ),
				'version'    => (int) $l['version'],
				'order_id'   => $l['wc_order_id'] ? (int) $l['wc_order_id'] : null,
				'hinweis'    => (string) $l['flag'],
				'positionen' => (int) $l['positionen'],
				'geaendert'  => Regeln::mysql_zu_iso( $l['updated_at'] ),
				'hub_link'   => Einstellungen::hub_link( 'picken/' . (int) $l['id'] ),
			);
		}

		return $out;
	}

	/**
	 * Pick-Ergebnis vom Hub übernehmen (aus POST sync).
	 *
	 * Erlaubt sind „fertig“ und „fehlmenge“; „fehlmenge“ nur mit mindestens
	 * einer Position unter Soll. Die Version muss stimmen.
	 *
	 * @param array $p Eingabe {id, version, status, positionen: [{id, menge_ist}]}.
	 * @return array {ok: bool, code?, message?, liste?: {id, status, version}}
	 */
	public static function ergebnis( array $p ) {
		global $wpdb;
		$t    = self::t();
		$id   = isset( $p['id'] ) && is_numeric( $p['id'] ) ? (int) $p['id'] : 0;
		$list = $id ? self::finden( $id ) : null;

		if ( ! $list ) {
			return self::nein( 'lager_nicht_gefunden', 'Pickliste ' . $id . ' unbekannt' );
		}
		if ( 'storniert' === $list['status'] ) {
			return self::nein( 'lager_version_konflikt', 'Pickliste ' . $id . ' ist storniert' );
		}
		if ( ! isset( $p['version'] ) || (int) $p['version'] !== (int) $list['version'] ) {
			return self::nein( 'lager_version_konflikt', sprintf( 'Pickliste %d hat Version %d, gesendet wurde %s.', $id, (int) $list['version'], isset( $p['version'] ) && is_scalar( $p['version'] ) ? (string) $p['version'] : '–' ) );
		}

		$status = isset( $p['status'] ) ? (string) $p['status'] : '';
		if ( ! in_array( $status, Regeln::STATUS_SYNC, true ) || ! Regeln::uebergang_erlaubt( Regeln::status_api( $list['status'] ), $status ) ) {
			return self::nein( 'lager_ungueltig', 'status muss fertig oder fehlmenge sein (Liste ist ' . Regeln::status_api( $list['status'] ) . ')' );
		}

		$soll = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, qty_required FROM {$t['i']} WHERE picklist_id = %d", $id ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$soll[ (int) $r['id'] ] = (float) $r['qty_required'];
		}

		$ist = array();
		foreach ( isset( $p['positionen'] ) && is_array( $p['positionen'] ) ? $p['positionen'] : array() as $pos ) {
			if ( ! is_array( $pos ) || empty( $pos['id'] ) || ! isset( $soll[ (int) $pos['id'] ] ) || ! isset( $pos['menge_ist'] ) || ! is_numeric( $pos['menge_ist'] ) || (float) $pos['menge_ist'] < 0 ) {
				return self::nein( 'lager_ungueltig', 'Position ' . ( is_array( $pos ) && isset( $pos['id'] ) && is_scalar( $pos['id'] ) ? $pos['id'] : '?' ) . ' gehört nicht zu Pickliste ' . $id . ' oder menge_ist fehlt' );
			}
			$ist[ (int) $pos['id'] ] = (float) $pos['menge_ist'];
		}

		if ( 'fehlmenge' === $status && ! Regeln::fehlmenge_belegt( $soll, $ist ) ) {
			return self::nein( 'lager_ungueltig', 'fehlmenge braucht mindestens eine Position mit menge_ist < menge_soll' );
		}

		$jetzt = self::jetzt();
		foreach ( $ist as $pid => $menge ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t['i']} SET qty_picked = %f, picked_at = %s, picked_by = %d WHERE id = %d AND picklist_id = %d", $menge, $jetzt, get_current_user_id(), $pid, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$felder = array( 'status' => Regeln::status_intern( $status ) );
		if ( 'fertig' === $status ) {
			$felder['finished_at'] = $jetzt;
		}
		self::beruehren( $id, $felder );
		BetriebAudit::record( 'update', 'picklists', $id, array( 'status' => $list['status'] ), array( 'status' => $felder['status'], 'quelle' => 'lager_hub' ) );

		if ( 'fehlmenge' === $status ) {
			Log::attention( 'lager', 'Pickliste ' . $list['code'] . ' mit Fehlmenge abgeschlossen – bitte nachsehen.', array( 'picklist_id' => $id ) );
		}

		return array(
			'ok'    => true,
			'liste' => array(
				'id'      => $id,
				'status'  => $status,
				'version' => (int) $list['version'] + 1,
			),
		);
	}

	/**
	 * Fehler eines Ergebnisses.
	 *
	 * @param string $code    Code.
	 * @param string $message Text.
	 * @return array
	 */
	protected static function nein( $code, $message ) {
		return array(
			'ok'      => false,
			'code'    => $code,
			'message' => $message,
		);
	}

	/**
	 * Listen einer Bestellung für die Anzeige (Metabox, ERP-Bestellung).
	 *
	 * @param int $order_id Bestellung.
	 * @return array
	 */
	public static function anzeige_fuer_bestellung( $order_id ) {
		global $wpdb;
		$t = self::t();

		$lists = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT l.* FROM {$t['o']} o JOIN {$t['l']} l ON l.id = o.picklist_id WHERE o.wc_order_id = %d ORDER BY l.id DESC", (int) $order_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$out = self::ausgeben( $lists );
		foreach ( $out as &$l ) {
			$l['hub_link'] = Einstellungen::hub_link( 'picken/' . $l['id'] );
		}

		return $out;
	}
}
