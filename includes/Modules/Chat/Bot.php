<?php
/**
 * Chatbot mit festen Antworten: ohne KI, ohne Fremddienst (reine Regeln, testbar).
 *
 * Er antwortet nur, wenn er ein Stichwort sicher erkennt. Sonst bleibt er still
 * und ein Mensch antwortet. Nach der ersten Antwort aus dem ERP schweigt er.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * Themen erkennen.
 */
class Bot {

	const STATUS_TITEL = 'Bestellstatus';
	const FRAGE        = 'Für den Bestellstatus schick mir bitte deine Bestellnummer';
	const NICHT        = 'Ich finde keine Bestellung zu dieser Nummer und E-Mail-Adresse. Prüf beides. Sonst schreib einfach weiter, wir schauen selbst nach.';

	/**
	 * Vorgaben. Die Texte stammen aus der FAQ der Website.
	 *
	 * @return array Liste aus titel, stichworte, antwort.
	 */
	public static function defaults() {
		return array(
			array(
				'titel'      => 'Versand',
				'stichworte' => 'versand, lieferzeit, lieferung, liefert, wie lange dauert',
				'antwort'    => 'Die Lieferzeit steht auf jeder Produktseite direkt unter dem Preis. Sobald dein Paket unterwegs ist, bekommst du eine Sendungsverfolgung per E-Mail.',
			),
			array(
				'titel'      => 'Montage',
				'stichworte' => 'montage, montier, anbringen, dübel, bohren, rigips, gipskarton',
				'antwort'    => 'Zwei Wandanker schraubst du an die Wand, die Holzstange klickst du ein, die Module klemmst du fest. Für Beton und Mauerwerk passen Universaldübel, für Gipskarton brauchst du Hohlraumdübel.',
			),
		);
	}

	/**
	 * Steht eines der Stichworte am Anfang eines Worts im Text?
	 *
	 * @param string $text       Nachricht.
	 * @param string $stichworte Mit Komma getrennt.
	 * @return bool
	 */
	public static function matches( $text, $stichworte ) {
		foreach ( explode( ',', (string) $stichworte ) as $wort ) {
			$wort = trim( $wort );
			if ( '' !== $wort && preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $wort, '/' ) . '/iu', $text ) ) {
				return true;
			}
		}

		return false;
	}

	/** Fragt die Nachricht nach dem Stand einer Bestellung? */
	public static function asks_status( $text ) {
		return self::matches( $text, 'bestellstatus, sendungsverfolgung, wo ist meine bestellung, wo ist mein paket, wo bleibt, status meiner bestellung' );
	}

	/** Bestellnummer im Text, sonst 0. Mailadressen zählen nicht mit. */
	public static function order_number( $text ) {
		$text = (string) preg_replace( '/\S+@\S+/', ' ', $text );

		return preg_match( '/(?<![\p{L}\p{N}.,])#?(\d{1,10})(?![\p{L}\p{N}]|[.,]\d)/u', $text, $m ) ? (int) $m[1] : 0;
	}

	/** Mailadresse im Text, sonst leer. */
	public static function email( $text ) {
		return preg_match( '/[^\s<>,;:()]+@[^\s<>,;:()]+\.[a-z]{2,}/iu', $text, $m ) ? $m[0] : '';
	}

	/**
	 * Feste Antwort zum ersten passenden Thema.
	 *
	 * @param string $text   Nachricht.
	 * @param array  $themen Themen.
	 * @return string Leer, wenn nichts passt.
	 */
	public static function answer( $text, array $themen ) {
		foreach ( $themen as $t ) {
			// Der Titel selbst zählt auch: die Knöpfe im Chat senden ihn.
			if ( self::matches( $text, $t['titel'] . ',' . $t['stichworte'] ) ) {
				return (string) $t['antwort'];
			}
		}

		return '';
	}

	/**
	 * Zeilen „Titel | Stichworte | Antwort“ aus den Einstellungen lesen.
	 *
	 * @param array $themen Eingabe.
	 * @return array
	 */
	public static function clean( array $themen ) {
		$out = array();
		foreach ( $themen as $t ) {
			if ( ! is_array( $t ) ) {
				continue;
			}
			$titel   = Rules::cut( trim( (string) ( $t['titel'] ?? '' ) ), 30 );
			$antwort = Rules::cut( trim( (string) ( $t['antwort'] ?? '' ) ), 600 );
			if ( '' !== $titel && '' !== $antwort ) {
				$out[] = array( 'titel' => $titel, 'stichworte' => Rules::cut( trim( (string) ( $t['stichworte'] ?? '' ) ), 300 ), 'antwort' => $antwort );
			}
		}

		return array_slice( $out, 0, 10 );
	}
}
