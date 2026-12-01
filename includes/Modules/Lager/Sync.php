<?php
/**
 * POST sync: das Bündel des Hubs in einer Transaktion verarbeiten.
 *
 * Inhalt (docs/lager-api.md, 5.6): {hub_zeit, buchungen, orte, picklisten}.
 *
 * - Buchungen sind idempotent: eindeutiger Index auf uuid. Was schon da
 *   ist, kommt als „doppelt“ zurück und wirkt kein zweites Mal.
 * - Bestand ändern nur die Arten, die in den Einstellungen dafür
 *   freigegeben sind – nie „kommission“ und nie eine Buchung mit Bestellung
 *   (den Abgang bucht das ERP beim Kommissionieren/Abschließen genau
 *   einmal). Je Artikel, Farbe und Sync entsteht eine Bewegung im Konto;
 *   den Shop-Bestand zieht WooStockSync am Ende des Aufrufs einmal je
 *   Artikel nach.
 * - Orte ersetzen den Schnappschuss eines Artikels vollständig.
 * - Picklisten: Ergebnis (fertig/fehlmenge) mit menge_ist.
 * - Teilfehler landen in „fehler“, der Rest wird gebucht. Scheitert die
 *   Datenbank, wird alles zurückgerollt (500).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Db;
use Lindenweg16\Core\Lock;
use Lindenweg16\Modules\Betrieb\ArticleRepository;
use Lindenweg16\Modules\Betrieb\StockRepository;

/**
 * Verarbeitung eines Sync-Bündels.
 */
class Sync {

	/**
	 * Bündel verarbeiten.
	 *
	 * @param array $body Eingabe (Größe schon geprüft, siehe Regeln::zu_gross).
	 * @return array {ok, doppelt, fehler, picklisten, stand}
	 * @throws \RuntimeException Wenn die Transaktion scheitert (alles wird zurückgerollt).
	 */
	public static function verarbeiten( array $body ) {
		$buchungen  = isset( $body['buchungen'] ) && is_array( $body['buchungen'] ) ? $body['buchungen'] : array();
		$orte       = isset( $body['orte'] ) && is_array( $body['orte'] ) ? $body['orte'] : array();
		$picklisten = isset( $body['picklisten'] ) && is_array( $body['picklisten'] ) ? $body['picklisten'] : array();

		// Zwei Syncs gleichzeitig (Wiederholung nach Timeout) laufen nacheinander.
		if ( ! Lock::acquire( 'lager_sync', 5 ) ) {
			throw new \RuntimeException( 'sync_belegt' );
		}

		try {
			return Db::transaction(
				function () use ( $buchungen, $orte, $picklisten ) {
					$antwort = self::buchungen( $buchungen );
					self::orte( $orte );
					$antwort['picklisten'] = array();

					foreach ( $picklisten as $p ) {
						$r = is_array( $p ) ? Picklisten::ergebnis( $p ) : array(
							'ok'      => false,
							'code'    => 'lager_ungueltig',
							'message' => 'Pickliste ist kein Objekt',
						);
						if ( $r['ok'] ) {
							$antwort['picklisten'][] = $r['liste'];
						} else {
							$antwort['fehler'][] = array(
								'pickliste_id' => is_array( $p ) && isset( $p['id'] ) && is_numeric( $p['id'] ) ? (int) $p['id'] : null,
								'code'         => $r['code'],
								'message'      => $r['message'],
							);
						}
					}

					$antwort['stand'] = Regeln::jetzt_iso();

					return $antwort;
				}
			);
		} finally {
			Lock::release( 'lager_sync' );
		}
	}

	/**
	 * Buchungen prüfen, ins Journal schreiben, bestandswirksame ins Konto.
	 *
	 * @param array $roh Eingabe.
	 * @return array {ok, doppelt, fehler}
	 * @throws \RuntimeException Bei Datenbankfehlern.
	 */
	protected static function buchungen( array $roh ) {
		global $wpdb;

		$ok      = array();
		$doppelt = array();
		$fehler  = array();

		if ( ! $roh ) {
			return compact( 'ok', 'doppelt', 'fehler' );
		}

		$artikel = self::artikel_ids( $roh );
		$gueltig = array();

		foreach ( $roh as $b ) {
			$r = Regeln::buchung_pruefen( $b, $artikel );
			if ( ! $r['ok'] ) {
				$fehler[] = array(
					'uuid'    => is_array( $b ) && isset( $b['uuid'] ) && is_scalar( $b['uuid'] ) ? (string) $b['uuid'] : '',
					'code'    => $r['code'],
					'message' => $r['message'],
				);
				continue;
			}
			// Dieselbe UUID zweimal im selben Bündel: nur die erste zählt.
			if ( isset( $gueltig[ $r['buchung']['uuid'] ] ) ) {
				$doppelt[] = $r['buchung']['uuid'];
				continue;
			}
			$gueltig[ $r['buchung']['uuid'] ] = $r['buchung'];
		}

		if ( ! $gueltig ) {
			return compact( 'ok', 'doppelt', 'fehler' );
		}

		$table = $wpdb->prefix . 'lw16_lager_buchung';
		$uuids = array_keys( $gueltig );
		$ph    = implode( ',', array_fill( 0, count( $uuids ), '%s' ) );

		// Eine Abfrage über den eindeutigen Index: welche UUIDs sind schon verarbeitet?
		$schon = (array) $wpdb->get_col( $wpdb->prepare( "SELECT uuid FROM {$table} WHERE uuid IN ({$ph})", $uuids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $schon as $u ) {
			$doppelt[] = $u;
			unset( $gueltig[ $u ] );
		}

		if ( ! $gueltig ) {
			return compact( 'ok', 'doppelt', 'fehler' );
		}

		// Bestandswirksame Buchungen zusammengefasst ins Konto.
		$bewegung_je_uuid = array();
		foreach ( Regeln::bewegungen( array_values( $gueltig ), (array) Einstellungen::get( 'bestand_arten' ) ) as $m ) {
			$id = StockRepository::book(
				array(
					'article_id'    => $m['article_id'],
					'color'         => $m['color'],
					'qty'           => $m['qty'],
					'movement_type' => 'korrektur',
					'location'      => 'lager',
					'ref_type'      => 'lager_hub',
					'note'          => sprintf( 'Lager-Hub: %d Buchung(en) (%s)', count( $m['uuids'] ), implode( ', ', $m['arten'] ) ),
				)
			);
			if ( ! $id ) {
				throw new \RuntimeException( 'Bewegung für Artikel ' . (int) $m['article_id'] . ' konnte nicht gebucht werden' );
			}
			foreach ( $m['uuids'] as $u ) {
				$bewegung_je_uuid[ $u ] = $id;
			}
		}

		// Journal: eine Anweisung für alle Zeilen. NULL steht direkt im SQL,
		// prepare() kennt keinen Platzhalter dafür.
		$jetzt = gmdate( 'Y-m-d H:i:s' );
		$werte = array();
		$args  = array();
		foreach ( $gueltig as $u => $b ) {
			$bew     = isset( $bewegung_je_uuid[ $u ] ) ? (int) $bewegung_je_uuid[ $u ] : 0;
			$werte[] = '(%s, %s, %d, %s, %f, %s, '
				. ( null === $b['behaelter_id'] ? 'NULL' : '%s' ) . ', '
				. ( $b['pickliste_id'] ? '%d' : 'NULL' ) . ', '
				. ( $b['order_id'] ? '%d' : 'NULL' ) . ', %s, '
				. ( $bew ? '%d' : 'NULL' ) . ', %s)';
			array_push( $args, $u, $b['zeit'], $b['artikel_id'], $b['farbe'], $b['menge_delta'], $b['art'] );
			if ( null !== $b['behaelter_id'] ) {
				$args[] = $b['behaelter_id'];
			}
			if ( $b['pickliste_id'] ) {
				$args[] = (int) $b['pickliste_id'];
			}
			if ( $b['order_id'] ) {
				$args[] = (int) $b['order_id'];
			}
			$args[] = $b['quelle'];
			if ( $bew ) {
				$args[] = $bew;
			}
			$args[] = $jetzt;
		}

		$sql = "INSERT INTO {$table} (uuid, zeit, artikel_id, farbe, menge_delta, art, behaelter_id, pickliste_id, order_id, quelle, bewegung_id, verarbeitet) VALUES " . implode( ',', $werte );
		if ( false === $wpdb->query( $wpdb->prepare( $sql, $args ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			throw new \RuntimeException( 'Journal konnte nicht geschrieben werden: ' . $wpdb->last_error );
		}

		$ok = array_keys( $gueltig );

		return compact( 'ok', 'doppelt', 'fehler' );
	}

	/**
	 * Bekannte Artikel-IDs aus den Buchungen – eine Abfrage.
	 *
	 * @param array $roh Buchungen.
	 * @return array id => true
	 */
	protected static function artikel_ids( array $roh ) {
		global $wpdb;
		$ids = array();

		foreach ( $roh as $b ) {
			if ( is_array( $b ) && ! empty( $b['artikel_id'] ) && is_numeric( $b['artikel_id'] ) ) {
				$ids[ (int) $b['artikel_id'] ] = true;
			}
		}

		if ( ! $ids ) {
			return array();
		}

		$table = ArticleRepository::table();
		$found = (array) $wpdb->get_col( "SELECT id FROM {$table} WHERE id IN (" . implode( ',', array_keys( $ids ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_fill_keys( array_map( 'intval', $found ), true );
	}

	/**
	 * Orte-Schnappschuss schreiben: je Artikel vollständig ersetzen.
	 *
	 * Zwei Anweisungen für das ganze Bündel (DELETE der genannten Artikel,
	 * ein INSERT). Artikel, die nicht im Bündel stehen, bleiben, wie sie sind.
	 *
	 * @param array $roh [{artikel_id, farbe?, orte: [...], menge_physisch}].
	 * @return int Anzahl geschriebener Einträge.
	 * @throws \RuntimeException Bei Datenbankfehlern.
	 */
	protected static function orte( array $roh ) {
		global $wpdb;

		$werte   = array();
		$args    = array();
		$jetzt   = gmdate( 'Y-m-d H:i:s' );
		$seen    = array();
		$artikel = array();

		foreach ( $roh as $o ) {
			if ( ! is_array( $o ) || empty( $o['artikel_id'] ) || ! is_numeric( $o['artikel_id'] ) ) {
				continue;
			}
			$farbe = isset( $o['farbe'] ) && is_scalar( $o['farbe'] ) ? substr( Regeln::text( (string) $o['farbe'] ), 0, 50 ) : '';
			$key   = (int) $o['artikel_id'] . '|' . $farbe;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ]                       = true;
			$artikel[ (int) $o['artikel_id'] ] = true;

			$werte[] = '(%d, %s, %s, %f, %s)';
			array_push(
				$args,
				(int) $o['artikel_id'],
				$farbe,
				Regeln::json( Regeln::orte_bereinigen( isset( $o['orte'] ) ? $o['orte'] : array() ) ),
				isset( $o['menge_physisch'] ) && is_numeric( $o['menge_physisch'] ) ? (float) $o['menge_physisch'] : 0.0,
				$jetzt
			);
		}

		if ( ! $werte ) {
			return 0;
		}

		$table = $wpdb->prefix . 'lw16_lager_ort';

		$wpdb->query( "DELETE FROM {$table} WHERE artikel_id IN (" . implode( ',', array_keys( $artikel ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$sql = "INSERT INTO {$table} (artikel_id, farbe, orte_json, menge_physisch, aktualisiert) VALUES " . implode( ',', $werte );
		if ( false === $wpdb->query( $wpdb->prepare( $sql, $args ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			throw new \RuntimeException( 'Orte konnten nicht geschrieben werden: ' . $wpdb->last_error );
		}

		return count( $werte );
	}
}
