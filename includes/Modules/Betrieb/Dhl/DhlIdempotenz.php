<?php
/**
 * Schutz gegen doppelte DHL-Sendungen.
 *
 * Vor dem API-Aufruf wird eine Zeile mit Zustand `angefragt` und dem
 * Schlüssel `auftrag-paketnummer` angelegt. Der eindeutige Index auf diesem
 * Schlüssel ist die Sperre: Ein zweiter Klick scheitert daran. Der Schlüssel
 * geht als DHL-Referenz (`refNo`) mit.
 *
 * Ergebnis:
 * - `erzeugt`  Antwort ok.
 * - `fehler`   klare DHL-Ablehnung; die Zeile wird freigegeben.
 * - `unklar`   keine oder unlesbare Antwort; die Sendung ist womöglich
 *              gekauft. Neues Label gesperrt, bis abgeglichen ist.
 * - `gesperrt` ein anderer Versuch läuft oder ist unklar.
 *
 * Die Klasse kennt keine Datenbank: Der Speicher wird übergeben, damit die
 * Abläufe ohne WordPress prüfbar sind.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Dhl;

defined( 'ABSPATH' ) || exit;

/**
 * Ablauf Sperre, Aufruf, Auswertung.
 */
class DhlIdempotenz {

	const ANGEFRAGT = 'angefragt';
	const ERZEUGT   = 'erzeugt';
	const FEHLER    = 'fehler';
	const UNKLAR    = 'unklar';
	const GESPERRT  = 'gesperrt';

	/**
	 * Schlüssel eines Pakets.
	 *
	 * @param int $order_id Auftrag.
	 * @param int $nummer   Paketnummer, ab 1.
	 * @return string
	 */
	public static function key( $order_id, $nummer ) {
		return (int) $order_id . '-' . max( 1, (int) $nummer );
	}

	/**
	 * Antwort der DHL einordnen.
	 *
	 * Nur eine lesbare Ablehnung mit Meldung gibt die Sperre frei. Alles
	 * andere (kein Netz, Zeitüberschreitung, 5xx, unlesbarer Rumpf) lässt
	 * offen, ob die Sendung gebucht wurde.
	 *
	 * @param array $antwort Ergebnis von DhlClient::create().
	 * @return string erzeugt, fehler oder unklar.
	 */
	public static function classify( $antwort ) {
		if ( ! is_array( $antwort ) ) {
			return self::UNKLAR;
		}

		if ( ! empty( $antwort['ok'] ) ) {
			return self::ERZEUGT;
		}

		$http   = isset( $antwort['http'] ) ? (int) $antwort['http'] : 0;
		$klar   = ! empty( $antwort['messages'] );
		$gelesen = $http >= 200 && $http < 500;

		return ( $klar && $gelesen ) ? self::FEHLER : self::UNKLAR;
	}

	/**
	 * Label unter Sperre anfordern.
	 *
	 * Der Speicher bietet:
	 * - blockierend( $order_id ): Zeile im Zustand angefragt/unklar oder null,
	 * - reservieren( $order_id ): array{id, key} oder null, wenn der
	 *   eindeutige Schlüssel schon vergeben ist,
	 * - freigeben( $id ), unklar( $id, $info ).
	 *
	 * @param object   $store    Speicher.
	 * @param int      $order_id Auftrag.
	 * @param callable $senden   function( string $key ): array – ruft die DHL.
	 * @return array {status, id, key, antwort, message}
	 */
	public static function run( $store, $order_id, callable $senden ) {
		$block = $store->blockiert( $order_id );

		if ( $block ) {
			return self::gesperrt( $block );
		}

		$res = $store->reservieren( $order_id );

		if ( ! $res ) {
			// Der zweite Klick verliert am Index. Wer gewonnen hat, steht in der Zeile.
			return self::gesperrt( $store->blockiert( $order_id ) );
		}

		try {
			$antwort = $senden( $res['key'] );
		} catch ( \Throwable $e ) {
			$store->unklar( $res['id'], $e->getMessage() );

			return array(
				'status'  => self::UNKLAR,
				'id'      => $res['id'],
				'key'     => $res['key'],
				'antwort' => array(),
				'message' => __( 'Die Antwort der DHL fehlt. Das Label ist gesperrt, bis abgeglichen ist, ob die Sendung gebucht wurde.', 'lindenweg16' ),
			);
		}

		$status = self::classify( $antwort );

		if ( self::FEHLER === $status ) {
			$store->freigeben( $res['id'] );
		} elseif ( self::UNKLAR === $status ) {
			$store->unklar( $res['id'], is_array( $antwort ) && ! empty( $antwort['messages'] ) ? implode( ' ', (array) $antwort['messages'] ) : '' );
		}

		return array(
			'status'  => $status,
			'id'      => $res['id'],
			'key'     => $res['key'],
			'antwort' => is_array( $antwort ) ? $antwort : array(),
			'message' => self::UNKLAR === $status
				? __( 'Die Antwort der DHL fehlt oder war unlesbar. Die Sendung ist womöglich gebucht: Das Label ist gesperrt, bis abgeglichen ist.', 'lindenweg16' )
				: '',
		);
	}

	/**
	 * Ergebnis „gesperrt“.
	 *
	 * @param object|array|null $block Blockierende Zeile.
	 * @return array
	 */
	protected static function gesperrt( $block ) {
		$block  = (array) $block;
		$unklar = isset( $block['status'] ) && self::UNKLAR === $block['status'];

		return array(
			'status'  => self::GESPERRT,
			'id'      => isset( $block['id'] ) ? (int) $block['id'] : 0,
			'key'     => isset( $block['ref_key'] ) ? (string) $block['ref_key'] : '',
			'antwort' => array(),
			'message' => $unklar
				? __( 'Ein früherer Versuch blieb ohne Antwort: Die Sendung ist womöglich bei der DHL gebucht. Erst abgleichen (im DHL-Portal nach der Referenz suchen), dann freigeben.', 'lindenweg16' )
				: __( 'Für diese Bestellung läuft gerade ein Label-Auftrag. Bitte kurz warten und die Seite neu laden.', 'lindenweg16' ),
		);
	}
}
