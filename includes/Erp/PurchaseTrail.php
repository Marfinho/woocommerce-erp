<?php
/**
 * Lieferantenbestellung und Kundenauftrag: Bezug, Termin, Teileingänge, Verspätung.
 *
 * Reine Regeln ohne Datenbankzugriff (Etappe 5, Zukauf). Eine Bestellung kann für
 * mehrere Kundenaufträge bestellt sein; die Aufträge stehen als Liste „,12,15,“
 * in `purchases.order_ids` (mit Kommas an beiden Enden, damit sich ein einzelner
 * Auftrag exakt suchen lässt). Jeder Teileingang steht als Zeile in
 * `purchase_receipts`; die Auftragsakte zeigt daraus, welche Bestellung, welcher
 * Termin und welche Teilmengen kamen.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Regeln rund um den Zukauf für Kundenaufträge.
 */
class PurchaseTrail {

	/**
	 * Auftragsnummern aus Liste oder Text lesen.
	 *
	 * @param array|string|null $raw Liste oder „,12,15,“ / „12, 15“.
	 * @return int[] Eindeutige, aufsteigende Auftrags-IDs.
	 */
	public static function parse( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[^0-9]+/', $raw );
		}

		$ids = array();

		foreach ( (array) $raw as $v ) {
			$v = (int) $v;

			if ( $v > 0 ) {
				$ids[ $v ] = $v;
			}
		}

		sort( $ids );

		return array_values( $ids );
	}

	/**
	 * Aufträge als Speicherwert („,12,15,“) oder null, wenn keine.
	 *
	 * @param array|string|null $raw Aufträge.
	 * @return string|null
	 */
	public static function join( $raw ) {
		$ids = self::parse( $raw );

		return $ids ? ',' . implode( ',', $ids ) . ',' : null;
	}

	/**
	 * Verspätung einer Bestellung in Tagen (0 = nicht verspätet).
	 *
	 * Verspätet ist, was noch offen ist, einen Termin hat und diesen überschritten hat –
	 * auch die Restmenge nach einem Teileingang.
	 *
	 * @param array  $p     Bestellung (status, expected_on, qty, received_qty).
	 * @param string $today Heute (Y-m-d).
	 * @return int
	 */
	public static function late_days( array $p, $today ) {
		if ( 'bestellt' !== ( $p['status'] ?? '' ) ) {
			return 0;
		}

		$rest = (float) $p['qty'] - (float) ( $p['received_qty'] ?? 0 );
		$due  = (string) ( $p['expected_on'] ?? '' );

		if ( $rest <= 0.0005 || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due ) || $due >= $today ) {
			return 0;
		}

		return (int) floor( ( strtotime( $today . ' UTC' ) - strtotime( $due . ' UTC' ) ) / 86400 );
	}

	/**
	 * Bestellungen eines Auftrags für die Akte, mit Teileingängen.
	 *
	 * @param array  $purchases Bestellungen, die den Auftrag nennen.
	 * @param array  $receipts  Purchase-ID => Liste {qty, received_on}.
	 * @param string $today     Heute.
	 * @return array Liste {id, label, supplier, qty, received, remaining, expected_on, late, status, eingaenge[]}.
	 */
	public static function entries( array $purchases, array $receipts, $today ) {
		$out = array();

		foreach ( $purchases as $p ) {
			if ( 'storniert' === ( $p['status'] ?? '' ) ) {
				continue;
			}

			$id       = (int) $p['id'];
			$received = (float) ( $p['received_qty'] ?? 0 );
			$rest     = 'bestellt' === $p['status'] ? max( 0.0, round( (float) $p['qty'] - $received, 3 ) ) : 0.0;

			$out[] = array(
				'id'          => $id,
				'label'       => (string) ( $p['label'] ?? ( '#' . $id ) ),
				'supplier'    => (string) ( $p['supplier'] ?? '' ),
				'qty'         => (float) $p['qty'],
				'received'    => $received,
				'remaining'   => $rest,
				'expected_on' => (string) ( $p['expected_on'] ?? '' ),
				'late'        => self::late_days( $p, $today ),
				'status'      => (string) $p['status'],
				'eingaenge'   => array_values( (array) ( $receipts[ $id ] ?? array() ) ),
			);
		}

		return $out;
	}

	/**
	 * Blockadetext der Arbeitsliste, wenn eine bestellte Lieferung verspätet ist.
	 *
	 * @param array $entries Ergebnis von entries().
	 * @return string Leer, wenn nichts verspätet ist.
	 */
	public static function late_text( array $entries ) {
		$worst = null;

		foreach ( $entries as $e ) {
			if ( $e['late'] > 0 && ( null === $worst || $e['late'] > $worst['late'] ) ) {
				$worst = $e;
			}
		}

		if ( ! $worst ) {
			return '';
		}

		return sprintf(
			/* translators: 1: Tage, 2: Bestellung, 3: Lieferant. */
			_n( 'Lieferung %2$s%3$s ist %1$d Tag überfällig', 'Lieferung %2$s%3$s ist %1$d Tage überfällig', $worst['late'], 'lindenweg16' ),
			$worst['late'],
			'#' . $worst['id'],
			'' !== $worst['supplier'] ? ' (' . $worst['supplier'] . ')' : ''
		);
	}

	/**
	 * Termin prüfen und normieren.
	 *
	 * @param string $date  Eingabe (Y-m-d) oder leer (Termin entfernen).
	 * @param string $since Bestelldatum; ein Termin davor ist ein Tippfehler.
	 * @return array {ok, value|null, error}
	 */
	public static function clean_date( $date, $since ) {
		$date = trim( (string) $date );

		if ( '' === $date ) {
			return array( 'ok' => true, 'value' => null, 'error' => '' );
		}

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) ) ) {
			return array( 'ok' => false, 'value' => null, 'error' => __( 'Bitte ein gültiges Datum eintragen.', 'lindenweg16' ) );
		}

		if ( '' !== (string) $since && $date < (string) $since ) {
			return array( 'ok' => false, 'value' => null, 'error' => __( 'Der Liefertermin liegt vor dem Bestelldatum.', 'lindenweg16' ) );
		}

		return array( 'ok' => true, 'value' => $date, 'error' => '' );
	}
}
