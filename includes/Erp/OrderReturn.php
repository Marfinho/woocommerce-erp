<?php
/**
 * Retoure am Auftrag: Wareneingang je Zeile mit Prüfung (reine Regeln).
 *
 * Je Position wird geprüft: zurück ins Lager (Zugang, die Zuteilung an wartende
 * Aufträge greift über `StockRepository::book`) oder Ausschuss. Jede Zeile wird
 * ein Fall unter „Reklamationen“; Lösung und Gutschrift laufen dort wie bisher.
 * Hier entsteht keine Buchhaltung.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Regeln der Retoure.
 */
class OrderReturn {

	const LAGER     = 'lager';
	const AUSSCHUSS = 'ausschuss';

	/**
	 * Prüfergebnisse.
	 *
	 * @return array Schlüssel => Text.
	 */
	public static function befunde() {
		return array(
			self::LAGER     => __( 'Einwandfrei – zurück ins Lager', 'lindenweg16' ),
			self::AUSSCHUSS => __( 'Defekt oder unbrauchbar – Ausschuss', 'lindenweg16' ),
		);
	}

	/**
	 * Noch retournierbare Mengen je Position.
	 *
	 * @param array $ordered  Position => bestellte Menge.
	 * @param array $shipped  Position => versendete Menge (leer = alles).
	 * @param array $returned Bisherige Retouren (Einträge mit item_id, qty).
	 * @return array Position => Menge (nur > 0).
	 */
	public static function returnable( array $ordered, array $shipped, array $returned ) {
		$back = array();

		foreach ( $returned as $r ) {
			$back[ (int) $r['item_id'] ] = ( $back[ (int) $r['item_id'] ] ?? 0.0 ) + (float) $r['qty'];
		}

		$out = array();

		foreach ( $ordered as $item => $qty ) {
			$sent = $shipped ? (float) ( $shipped[ (int) $item ] ?? 0 ) : (float) $qty;
			$left = round( min( (float) $qty, $sent ) - (float) ( $back[ (int) $item ] ?? 0 ), 3 );

			if ( $left > 0.0005 ) {
				$out[ (int) $item ] = $left;
			}
		}

		return $out;
	}

	/**
	 * Eingaben prüfen.
	 *
	 * @param array $returnable Position => Menge (returnable()).
	 * @param array $wish       Position => {qty, befund}.
	 * @return array {ok, lines, errors}; lines: Liste {item_id, qty, befund}.
	 */
	public static function validate( array $returnable, array $wish ) {
		$lines  = array();
		$errors = array();

		foreach ( $wish as $item => $w ) {
			$item = (int) $item;
			$qty  = (float) str_replace( ',', '.', (string) ( is_array( $w ) ? ( $w['qty'] ?? 0 ) : 0 ) );

			if ( $qty <= 0 ) {
				continue;
			}

			$befund = is_array( $w ) && isset( $w['befund'] ) ? (string) $w['befund'] : '';

			if ( ! isset( self::befunde()[ $befund ] ) ) {
				$errors[] = __( 'Bitte je Position das Prüfergebnis wählen.', 'lindenweg16' );
				continue;
			}

			if ( ! isset( $returnable[ $item ] ) || $qty > $returnable[ $item ] + 0.0005 ) {
				$errors[] = __( 'Es lässt sich nicht mehr zurücknehmen, als versendet und noch nicht zurückgekommen ist.', 'lindenweg16' );
				continue;
			}

			$lines[] = array( 'item_id' => $item, 'qty' => round( $qty, 3 ), 'befund' => $befund );
		}

		if ( ! $lines && ! $errors ) {
			$errors[] = __( 'Bitte mindestens eine Position mit Menge wählen.', 'lindenweg16' );
		}

		return array( 'ok' => ! $errors, 'lines' => $errors ? array() : $lines, 'errors' => array_values( array_unique( $errors ) ) );
	}

	/**
	 * Eine Auswahl auf die Lagerzeilen einer Position verteilen.
	 *
	 * @param array $snapshot Snapshot-Zeilen (item_id, article_id, color, qty).
	 * @param float $ordered  Bestellte Menge der Position.
	 * @param float $qty      Zurückgekommene Menge der Position.
	 * @param int   $item_id  Position.
	 * @return array Liste {article_id, color, qty}.
	 */
	public static function split( array $snapshot, $ordered, $qty, $item_id ) {
		$out = array();

		if ( (float) $ordered <= 0 ) {
			return $out;
		}

		foreach ( $snapshot as $line ) {
			if ( (int) ( $line['item_id'] ?? 0 ) !== (int) $item_id ) {
				continue;
			}

			$part = round( (float) $line['qty'] * (float) $qty / (float) $ordered, 3 );

			if ( $part > 0 ) {
				$out[] = array( 'article_id' => (int) $line['article_id'], 'color' => (string) $line['color'], 'qty' => $part );
			}
		}

		return $out;
	}
}
