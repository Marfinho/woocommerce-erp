<?php
/**
 * Regeln zur Belegerkennung: bekannte Händler und Kontovorschlag.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Accounting;

defined( 'ABSPATH' ) || exit;

/**
 * Reine Funktionen ohne Datenbank, damit sie sich testen lassen.
 */
class BelegRegeln {

	/**
	 * Bekannte Händler: Name, Muster im Text, Konto.
	 *
	 * Das Muster sucht im ganzen Text, auch in Adresszeilen, Webadressen und
	 * IBAN-Hinweisen, denn der Händlername steht oft nur im Logo (kein Text).
	 *
	 * Ein vierter Wert `true` heißt: nur in den ersten Zeilen suchen. Versanddienste
	 * und Zahlungsanbieter stehen sonst auf fremden Rechnungen als Versandart oder
	 * Zahlungsart, ohne dass sie der Aussteller sind.
	 *
	 * @return array[]
	 */
	public static function haendler() {
		return array(
			array( 'Bambu Lab', '/bambu\s*lab|bambulab/iu', '3000' ),
			array( 'Amazon', '/amazon(?:\.(?:de|com))?|amzn/iu', '' ),
			array( 'IONOS', '/ionos|1&1\s*internet|1und1/iu', '4965' ),
			array( 'Anthropic (Claude)', '/anthropic|claude\.ai/iu', '4965' ),
			array( 'WordPress.com', '/automattic|wordpress\.com/iu', '4965' ),
			array( 'Google', '/google\s*(?:ireland|llc|workspace|cloud|ads)/iu', '4965', true ),
			array( 'DHL', '/dhl(?:\s*paket|\s*express)?\b|deutsche\s+post/iu', '4910', true ),
			array( 'Hermes', '/hermes\s*(?:germany|paket)?\b/iu', '4910', true ),
			array( 'DPD', '/\bdpd\b/iu', '4910', true ),
			array( 'Wir machen Druck', '/wir-?\s*machen-?\s*druck|wirmachendruck/iu', '4600' ),
			array( 'Flyeralarm', '/flyeralarm/iu', '4600' ),
			array( 'Vistaprint', '/vistaprint/iu', '4600' ),
			array( 'Hornbach', '/hornbach/iu', '4985' ),
			array( 'OBI', '/\bobi\s+(?:bau|markt)|obi\.de/iu', '4985' ),
			array( 'Bauhaus', '/bauhaus/iu', '4985' ),
			array( 'Conrad', '/conrad\s+electronic/iu', '4985' ),
			array( 'Reichelt', '/reichelt/iu', '4985' ),
			array( 'Würth', '/w[üu]rth/iu', '4985' ),
			array( 'Prusa', '/prusa/iu', '3000' ),
			array( 'Polymaker', '/polymaker/iu', '3000' ),
			array( 'SUNLU', '/sunlu/iu', '3000' ),
			array( 'eSUN', '/\besun\b/iu', '3000' ),
			array( 'SumUp', '/sumup/iu', '4970', true ),
			array( 'PayPal', '/paypal/iu', '4970', true ),
			array( 'Stripe', '/stripe\s*(?:payments|technology)?/iu', '4970', true ),
			array( 'Vivid', '/vivid\s*(?:money|business)/iu', '4970', true ),
			array( 'Packlinx', '/packlinx|kartonwelt|rajapack|raja\s*pack/iu', '4710' ),
		);
	}

	/**
	 * Bekannten Händler im Text finden.
	 *
	 * @param string $text Erkannter Text.
	 * @return array|null {name, konto} oder null.
	 */
	public static function haendler_im_text( $text ) {
		$zeilen = array_slice( array_values( array_filter( array_map( 'trim', preg_split( '/\R/u', (string) $text ) ), 'strlen' ) ), 0, 12 );
		$kopf   = implode( "\n", $zeilen );

		foreach ( self::haendler() as $h ) {
			$ziel = ! empty( $h[3] ) ? $kopf : (string) $text;
			if ( preg_match( $h[1], $ziel ) ) {
				return array(
					'name'  => $h[0],
					'konto' => $h[2],
				);
			}
		}

		return null;
	}

	/**
	 * Konto aus Händler und Text vorschlagen.
	 *
	 * Der Vorschlag ist nur eine Hilfe; der Anwender prüft ihn. Er kommt nur,
	 * wenn eine Regel klar zutrifft. Sonst bleibt das Konto leer.
	 *
	 * @param string $haendler Händlername.
	 * @param string $text     Erkannter Text.
	 * @return string Kontonummer oder ''.
	 */
	public static function konto_vorschlag( $haendler, $text ) {
		$bekannt = self::haendler_im_text( $haendler );
		if ( null === $bekannt ) {
			$bekannt = self::haendler_im_text( $text );
		}
		if ( null !== $bekannt && '' !== $bekannt['konto'] ) {
			return $bekannt['konto'];
		}

		// Schlüsselwörter, wenn der Händler nichts verrät (zum Beispiel Amazon).
		$regeln = array(
			'/filament|\bpla\b|\bpetg\b|\babs\b|\basa\b|\btpu\b|spule/iu'                 => '3000',
			'/versandkarton|faltkarton|luftpolster|klebeband|packpapier|versandtasche/iu' => '4710',
			'/porto|briefmarke|paketmarke|versandlabel/iu'                                => '4910',
			'/hosting|webspace|domain|lizenz|abonnement|subscription|software/iu'         => '4965',
			'/flyer|visitenkarte|aufkleber|banner|plakat|werbung/iu'                      => '4600',
			'/schraube|schrauben|mutter|bit\b|werkzeug|zange|bohrer|gewindeeins/iu'      => '4985',
			'/d[üu]se|hotend|heizbett|ersatzteil|lager|riemen|wartung/iu'                => '4800',
			'/b[üu]ro|papier|toner|kugelschreiber|ordner|etikett/iu'                     => '4930',
		);
		foreach ( $regeln as $muster => $konto ) {
			if ( preg_match( $muster, (string) $text ) ) {
				return $konto;
			}
		}

		return '';
	}
}
