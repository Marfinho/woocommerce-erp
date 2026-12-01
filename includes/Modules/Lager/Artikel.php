<?php
/**
 * Artikelstamm für den Hub und Änderungsmarken.
 *
 * Der Hub fragt GET artikel?seit=… und bekommt nur, was sich seither
 * geändert hat. Grundlage ist lw16_lager_aenderung: je Artikel eine Marke,
 * die bei jeder Änderung von Artikel, Stückliste oder Bestand neu gesetzt
 * wird – gesammelt und am Ende des Aufrufs mit *einer* Anweisung
 * geschrieben. Der ETag ist MAX(geaendert) + COUNT(*) aus genau diesem
 * Index; eine 304-Antwort baut nichts weiter auf.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Betrieb\ArticleRepository;
use Lindenweg16\Modules\Betrieb\BomRepository;

/**
 * Lesen der Artikel und Pflege der Marken.
 */
class Artikel {

	/**
	 * Gesammelte Artikel-IDs dieses Aufrufs.
	 *
	 * @var array id => true
	 */
	protected static $offen = array();

	/**
	 * Ist das Schreiben am Ende schon angemeldet?
	 *
	 * @var bool
	 */
	protected static $angemeldet = false;

	/**
	 * Tabelle der Marken.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_lager_aenderung';
	}

	/**
	 * Einen Artikel als geändert merken (billig: nur ein Array-Eintrag).
	 *
	 * @param int $article_id Artikel.
	 */
	public static function merke( $article_id ) {
		$article_id = (int) $article_id;
		if ( ! $article_id ) {
			return;
		}

		self::$offen[ $article_id ] = true;

		if ( ! self::$angemeldet ) {
			self::$angemeldet = true;
			add_action( 'shutdown', array( __CLASS__, 'schreiben' ), 5 );
		}
	}

	/**
	 * Zuhörer für lw16_betrieb_audit: Artikel und Stücklisten.
	 *
	 * @param string     $table     Tabelle.
	 * @param int        $record_id Datensatz.
	 * @param array|null $before    Vorher.
	 * @param array|null $after     Nachher.
	 */
	public static function bei_audit( $table, $record_id, $before = null, $after = null ) {
		if ( 'articles' === $table ) {
			self::merke( $record_id );
			return;
		}

		if ( 'bom' === $table ) {
			foreach ( array( $before, $after ) as $row ) {
				if ( is_array( $row ) && ! empty( $row['parent_article_id'] ) ) {
					self::merke( (int) $row['parent_article_id'] );
				}
			}
		}
	}

	/**
	 * Alle gemerkten Marken in einer Anweisung schreiben.
	 */
	public static function schreiben() {
		global $wpdb;

		// Nur wenn das Modul an ist: Ausgeschaltet (oder zurückgebaut) gibt
		// es nichts zu schreiben. Beim Einschalten markiert alle_markieren()
		// alles neu.
		if ( ! self::$offen || ! Einstellungen::aktiv() ) {
			self::$offen = array();
			return;
		}

		$jetzt = gmdate( 'Y-m-d H:i:s' );
		$werte = array();
		foreach ( array_keys( self::$offen ) as $id ) {
			$werte[] = '(' . (int) $id . ", '" . $jetzt . "')";
		}
		self::$offen = array();

		$table = self::table();
		$wpdb->query( "INSERT INTO {$table} (artikel_id, geaendert) VALUES " . implode( ',', $werte ) . ' ON DUPLICATE KEY UPDATE geaendert = VALUES(geaendert)' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Stand für den ETag: eine Abfrage über den Index.
	 *
	 * @return array {max, n}
	 */
	public static function stand() {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( "SELECT MAX(geaendert) AS m, COUNT(*) AS n FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array(
			'max' => $row ? (string) $row['m'] : '',
			'n'   => $row ? (int) $row['n'] : 0,
		);
	}

	/**
	 * Alle Artikel als geändert markieren (beim Einschalten des Moduls):
	 * Während es aus war, wurden keine Marken geschrieben.
	 */
	public static function alle_markieren() {
		global $wpdb;
		$m = self::table();
		$a = ArticleRepository::table();

		$wpdb->query( "INSERT INTO {$m} (artikel_id, geaendert) SELECT id, UTC_TIMESTAMP() FROM {$a} ON DUPLICATE KEY UPDATE geaendert = VALUES(geaendert)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Artikel für GET artikel (docs/lager-api.md, 5.2).
	 *
	 * Ohne `seit` alle Artikel, mit `seit` die seither geänderten
	 * (einschließlich – lieber einmal doppelt als einmal verpasst).
	 * Seiten über `nach` = letzte ID der vorigen Seite.
	 *
	 * Über den Vertrag hinaus (optional): erp_bestand_farben je Farbe,
	 * geloescht = true für gelöschte Artikel (nur mit `seit`).
	 *
	 * @param string|null $seit  MySQL-Zeit (UTC).
	 * @param int         $nach  Letzte ID der vorigen Seite.
	 * @param int         $limit Höchstzahl.
	 * @return array {artikel, naechste_seite, stand}
	 */
	public static function liste( $seit, $nach, $limit ) {
		global $wpdb;

		$stand = Regeln::jetzt_iso();
		$m     = self::table();
		$a     = ArticleRepository::table();
		$cols  = 'a.id AS aid, a.sku, a.name, a.status, a.sellable, a.sourcing_type, a.wc_product_id';

		if ( $seit ) {
			// Index geaendert (geaendert, artikel_id) filtert.
			$sql = $wpdb->prepare(
				"SELECT m.artikel_id AS id, m.geaendert, {$cols} FROM {$m} m LEFT JOIN {$a} a ON a.id = m.artikel_id WHERE m.geaendert >= %s AND m.artikel_id > %d ORDER BY m.artikel_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$seit,
				(int) $nach,
				(int) $limit + 1
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT a.id AS id, COALESCE(m.geaendert, a.updated_at, a.created_at) AS geaendert, {$cols} FROM {$a} a LEFT JOIN {$m} m ON m.artikel_id = a.id WHERE a.id > %d ORDER BY a.id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $nach,
				(int) $limit + 1
			);
		}

		$rows   = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$weiter = count( $rows ) > $limit;
		if ( $weiter ) {
			array_pop( $rows );
		}

		$ids = array();
		foreach ( $rows as $r ) {
			if ( $r['aid'] ) {
				$ids[] = (int) $r['aid'];
			}
		}

		$komponenten = self::set_komponenten( $ids );
		$bestand     = self::bestand( $ids );
		$woo         = self::woo_bestand( $rows );
		$typen       = (array) Einstellungen::get( 'typen' );

		$out = array();
		foreach ( $rows as $r ) {
			$id = (int) $r['id'];

			if ( ! $r['aid'] ) {
				$out[] = array(
					'id'        => $id,
					'geloescht' => true,
					'geaendert' => Regeln::mysql_zu_iso( $r['geaendert'] ),
				);
				continue;
			}

			$r['id']  = $id;
			$kinder   = isset( $komponenten[ $id ] ) ? $komponenten[ $id ] : array();
			$typ      = Regeln::typ( $r, (bool) $kinder );
			$farben   = isset( $bestand[ $id ] ) ? $bestand[ $id ] : array();
			$woo_id   = $r['wc_product_id'] ? (int) $r['wc_product_id'] : null;

			$out[] = array(
				'id'                 => $id,
				'sku'                => (string) $r['sku'],
				'name'               => (string) $r['name'],
				'typ'                => $typ,
				'lagergefuehrt'      => Regeln::lagergefuehrt( $r, $typen, (bool) $kinder ),
				'aktiv'              => 'aktiv' === $r['status'],
				'woo_produkt_id'     => $woo_id,
				'woo_bestand'        => $woo_id && isset( $woo[ $woo_id ] ) && null !== $woo[ $woo_id ] ? Regeln::menge( $woo[ $woo_id ] ) : null,
				'erp_bestand'        => 'set' === $typ ? null : Regeln::menge( array_sum( $farben ) ),
				'set_komponenten'    => $kinder ? $kinder : null,
				'geaendert'          => Regeln::mysql_zu_iso( $r['geaendert'] ),
				'erp_bestand_farben' => 'set' === $typ ? null : (object) array_map( array( Regeln::class, 'menge' ), $farben ),
			);
		}

		$letzte = $rows ? end( $rows ) : null;

		return array(
			'artikel'        => $out,
			'naechste_seite' => $weiter && $letzte ? (int) $letzte['id'] : null,
			'stand'          => $stand,
		);
	}

	/**
	 * Direkte Artikel-Kinder der Stückliste (Sets) – eine Abfrage.
	 *
	 * @param int[] $ids Artikel.
	 * @return array id => [{artikel_id, sku, menge}]
	 */
	protected static function set_komponenten( array $ids ) {
		global $wpdb;

		if ( ! $ids ) {
			return array();
		}

		$b    = BomRepository::table();
		$a    = ArticleRepository::table();
		$rows = (array) $wpdb->get_results( "SELECT b.parent_article_id, b.child_id, b.qty, a.sku FROM {$b} b JOIN {$a} a ON a.id = b.child_id WHERE b.child_type = 'artikel' AND b.parent_article_id IN (" . implode( ',', $ids ) . ') ORDER BY b.position, b.id', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$out = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['parent_article_id'] ][] = array(
				'artikel_id' => (int) $r['child_id'],
				'sku'        => (string) $r['sku'],
				'menge'      => Regeln::menge( $r['qty'] ),
			);
		}

		return $out;
	}

	/**
	 * ERP-Lagerbestand je Farbe (Ort „lager“) – eine Abfrage.
	 *
	 * @param int[] $ids Artikel.
	 * @return array id => {farbe: menge}
	 */
	protected static function bestand( array $ids ) {
		global $wpdb;

		if ( ! $ids ) {
			return array();
		}

		$t    = $wpdb->prefix . 'lw16_stock_balance';
		$rows = (array) $wpdb->get_results( "SELECT article_id, color, qty FROM {$t} WHERE location = 'lager' AND article_id IN (" . implode( ',', $ids ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$out = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['article_id'] ][ (string) $r['color'] ] = (float) $r['qty'];
		}

		return $out;
	}

	/**
	 * Bestand im Shop aus wc_product_meta_lookup – eine Abfrage, ohne
	 * wc_get_product() je Zeile.
	 *
	 * @param array $rows Zeilen mit wc_product_id.
	 * @return array product_id => Menge oder null.
	 */
	protected static function woo_bestand( array $rows ) {
		global $wpdb;
		$ids = array();

		foreach ( $rows as $r ) {
			if ( ! empty( $r['wc_product_id'] ) ) {
				$ids[ (int) $r['wc_product_id'] ] = true;
			}
		}

		if ( ! $ids ) {
			return array();
		}

		$t    = $wpdb->prefix . 'wc_product_meta_lookup';
		$rows = (array) $wpdb->get_results( "SELECT product_id, stock_quantity FROM {$t} WHERE product_id IN (" . implode( ',', array_keys( $ids ) ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$out = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['product_id'] ] = null === $r['stock_quantity'] ? null : (float) $r['stock_quantity'];
		}

		return $out;
	}
}
