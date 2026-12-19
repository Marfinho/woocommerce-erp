<?php
/**
 * Teillieferung (E5): reine Regeln.
 *
 * Standard ist kein Teilversand; er geschieht nur auf Knopfdruck als Ausnahme.
 * Gewählt wird je Auftragsposition (Positions-ID) eine Menge. Jede Teilsendung
 * steht als Eintrag am Auftrag: Positionen, die dazugehörigen Lagerzeilen,
 * Gewicht und Label. Der Rest bleibt reserviert und offen; der Auftrag ist erst
 * abgeschlossen, wenn auch der Rest versendet ist (normaler Weg, dann mit
 * dem weiteren Label).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Regeln der Teillieferung.
 */
class OrderPartial {

	/**
	 * Noch nicht versendete Mengen je Position.
	 *
	 * @param array $ordered Position => bestellte Menge.
	 * @param array $records Bisherige Teilsendungen (Eintrag mit items: Position => Menge).
	 * @return array Position => Restmenge (nur > 0).
	 */
	public static function remaining( array $ordered, array $records ) {
		$gone = self::shipped( $records );
		$out  = array();

		foreach ( $ordered as $item => $qty ) {
			$rest = round( (float) $qty - (float) ( $gone[ (int) $item ] ?? 0 ), 3 );

			if ( $rest > 0.0005 ) {
				$out[ (int) $item ] = $rest;
			}
		}

		return $out;
	}

	/**
	 * Summe aller Teilsendungen je Position.
	 *
	 * @param array $records Teilsendungen.
	 * @return array Position => Menge.
	 */
	public static function shipped( array $records ) {
		$out = array();

		foreach ( $records as $r ) {
			foreach ( (array) ( $r['items'] ?? array() ) as $item => $qty ) {
				$out[ (int) $item ] = ( $out[ (int) $item ] ?? 0.0 ) + (float) $qty;
			}
		}

		return $out;
	}

	/**
	 * Gewicht aller bisherigen Teilsendungen in Gramm.
	 *
	 * @param array $records Teilsendungen.
	 * @return int
	 */
	public static function weight( array $records ) {
		$sum = 0;

		foreach ( $records as $r ) {
			$sum += (int) ( $r['weight_g'] ?? 0 );
		}

		return $sum;
	}

	/**
	 * Auswahl prüfen.
	 *
	 * Mengen sind ganze Stück, nie mehr als der Rest, mindestens eine Position,
	 * und es muss etwas übrig bleiben – sonst ist es kein Teilversand, sondern
	 * der normale Versand des ganzen Rests.
	 *
	 * @param array $remaining Position => Rest (remaining()).
	 * @param array $wish      Position => gewünschte Menge.
	 * @return array {ok, items, errors}
	 */
	public static function validate( array $remaining, array $wish ) {
		$items  = array();
		$errors = array();

		foreach ( $wish as $item => $qty ) {
			$item = (int) $item;
			$qty  = (float) str_replace( ',', '.', (string) $qty );

			if ( $qty <= 0 ) {
				continue;
			}

			if ( ! isset( $remaining[ $item ] ) ) {
				$errors[] = __( 'Eine gewählte Position gibt es nicht (mehr) im Rest dieses Auftrags.', 'lindenweg16' );
				continue;
			}

			if ( abs( $qty - round( $qty ) ) > 0.0005 ) {
				$errors[] = __( 'Mengen bitte als ganze Stück eintragen.', 'lindenweg16' );
				continue;
			}

			if ( $qty > $remaining[ $item ] + 0.0005 ) {
				$errors[] = __( 'Es lässt sich nicht mehr versenden, als noch offen ist.', 'lindenweg16' );
				continue;
			}

			$items[ $item ] = round( $qty, 3 );
		}

		if ( ! $items && ! $errors ) {
			$errors[] = __( 'Bitte mindestens eine Position mit Menge wählen.', 'lindenweg16' );
		}

		if ( $items && ! $errors && self::is_everything( $remaining, $items ) ) {
			$errors[] = __( 'Das ist der ganze Rest. Dafür gibt es den normalen Versand; „Teilweise versenden“ lässt immer etwas offen.', 'lindenweg16' );
		}

		return array( 'ok' => ! $errors, 'items' => $errors ? array() : $items, 'errors' => array_values( array_unique( $errors ) ) );
	}

	/**
	 * Deckt die Auswahl den ganzen Rest ab?
	 *
	 * @param array $remaining Position => Rest.
	 * @param array $items     Position => Menge.
	 * @return bool
	 */
	public static function is_everything( array $remaining, array $items ) {
		foreach ( $remaining as $item => $rest ) {
			if ( (float) ( $items[ $item ] ?? 0 ) + 0.0005 < (float) $rest ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Lagerzeilen zu einer Auswahl: Anteil der Zeile gemäß gewählter Menge der Position.
	 *
	 * @param array $lines   Snapshot-Zeilen (item_id, article_id, color, qty, …).
	 * @param array $ordered Position => bestellte Menge.
	 * @param array $items   Position => gewählte Menge.
	 * @return array Liste {item_id, article_id, color, qty} (qty = Teilmenge der Zeile).
	 */
	public static function lines_for( array $lines, array $ordered, array $items ) {
		$out = array();

		foreach ( $lines as $line ) {
			$item = (int) ( $line['item_id'] ?? 0 );

			if ( empty( $items[ $item ] ) || empty( $ordered[ $item ] ) ) {
				continue;
			}

			$part = round( (float) $line['qty'] * (float) $items[ $item ] / (float) $ordered[ $item ], 3 );

			if ( $part > 0 ) {
				$out[] = array(
					'item_id'    => $item,
					'article_id' => (int) $line['article_id'],
					'color'      => (string) $line['color'],
					'qty'        => $part,
				);
			}
		}

		return $out;
	}

	/**
	 * Reservierungs- und Pickzeilen ohne das bereits Versendete.
	 *
	 * @param array $lines   Zeilen (item_id, article_id, color, qty).
	 * @param array $records Teilsendungen (lines: Liste {item_id, article_id, color, qty}).
	 * @return array Zeilen mit verminderter Menge; leere Zeilen entfallen.
	 */
	public static function reduce_lines( array $lines, array $records ) {
		$gone = array();

		foreach ( $records as $r ) {
			foreach ( (array) ( $r['lines'] ?? array() ) as $l ) {
				$key          = (int) $l['item_id'] . '|' . (int) $l['article_id'] . '|' . (string) $l['color'];
				$gone[ $key ] = ( $gone[ $key ] ?? 0.0 ) + (float) $l['qty'];
			}
		}

		if ( ! $gone ) {
			return $lines;
		}

		$out = array();

		foreach ( $lines as $line ) {
			$key  = (int) ( $line['item_id'] ?? 0 ) . '|' . (int) $line['article_id'] . '|' . (string) $line['color'];
			$take = min( (float) ( $gone[ $key ] ?? 0 ), (float) $line['qty'] );

			if ( $take > 0 ) {
				$gone[ $key ] -= $take;
				$line['qty']   = round( (float) $line['qty'] - $take, 3 );
			}

			if ( $line['qty'] > 0.0005 ) {
				$out[] = $line;
			}
		}

		return $out;
	}

	/**
	 * Pickpositionen (Auftragspositionen) ohne das bereits Versendete.
	 *
	 * @param array $pick    Liste {id, qty, …} wie OrderPicking::lines().
	 * @param array $records Teilsendungen.
	 * @return array
	 */
	public static function reduce_items( array $pick, array $records ) {
		$gone = self::shipped( $records );
		$out  = array();

		foreach ( $pick as $line ) {
			$rest = (int) $line['qty'] - (int) round( (float) ( $gone[ (int) $line['id'] ] ?? 0 ) );

			if ( $rest <= 0 ) {
				continue;
			}

			$line['qty']     = $rest;
			$line['scanned'] = min( $rest, (int) ( $line['scanned'] ?? 0 ) );
			$out[]           = $line;
		}

		return $out;
	}

	/**
	 * Eintrag für eine Teilsendung.
	 *
	 * @param array  $items    Position => Menge.
	 * @param array  $lines    lines_for().
	 * @param int    $weight_g Gewicht.
	 * @param string $shipment Sendungsnummer (leer, wenn kein Label).
	 * @param int    $user_id  Person.
	 * @param string $at       Zeitpunkt (MySQL, UTC).
	 * @return array
	 */
	public static function record( array $items, array $lines, $weight_g, $shipment, $user_id, $at ) {
		return array(
			'at'       => (string) $at,
			'by'       => (int) $user_id,
			'items'    => $items,
			'lines'    => $lines,
			'weight_g' => (int) $weight_g,
			'sendung'  => (string) $shipment,
		);
	}

	/**
	 * Darf der Auftrag in diesem Zustand teilweise versendet werden?
	 *
	 * Vor dem Kommissionieren: Der Lagerabgang ist noch nicht gebucht und
	 * lässt sich auf das Versendete beschränken.
	 *
	 * @param string $state Zustand (OrderFlow).
	 * @return bool
	 */
	public static function may( $state ) {
		return in_array( $state, array( OrderFlow::WARTET_TEILE, OrderFlow::PICKBEREIT, OrderFlow::IN_KOMMISSIONIERUNG ), true );
	}

	/**
	 * Zählt das Label als das des Rests? – Label der Teilsendungen sind keine Versandfreigabe.
	 *
	 * @param int $labels Gültige Labels am Auftrag.
	 * @param int $teil   Teilsendungen.
	 * @return bool Wahr, wenn über die Teilsendungen hinaus ein Label existiert.
	 */
	public static function has_final_label( $labels, $teil ) {
		return (int) $labels > (int) $teil;
	}
}
