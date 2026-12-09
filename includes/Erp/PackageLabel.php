<?php
/**
 * Verpackungsetiketten A6 für Modulkartons und Set-Boxen.
 *
 * Ein Etikett ist 105 × 148 mm groß; vier davon sitzen auf einem A4-Bogen
 * (Avery 3483 und baugleiche). Gedruckt wird nur in Schwarz, weil im
 * Betrieb ein Schwarz-Weiß-Laser steht.
 *
 * Aufbau eines Etiketts, von oben:
 *
 * - Kopf: Marke, darunter eine dicke Linie.
 * - Art (Modul, Basismodul, Set), Name, ein Satz zum Produkt.
 * - Tabelle mit Last, Inhalt und – bei Modulen – „Passt an“.
 * - Unten links der EAN-13-Strichcode, rechts die Artikelnummer.
 * - Ab 110 mm ein Siegelstreifen mit dem Namen. Er wird über die
 *   Öffnung des Kartons geklebt.
 *
 * Die Texte je Artikel sind im ERP änderbar und liegen in einer Option.
 * Was dort fehlt, kommt aus den Vorgaben unten (Stand Entwurf 07.12.2026).
 *
 * Reine Regeln oben, Speichern und PDF unten.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Pdf;
use Lindenweg16\Modules\Betrieb\LabelSheet;

/**
 * Texte, EAN und Bogen der Verpackungsetiketten.
 */
class PackageLabel {

	/**
	 * Option mit den Texten je Artikelnummer.
	 */
	const OPTION = 'lw16_package_labels';

	/**
	 * Etikett in Millimetern.
	 */
	const LABEL_W_MM = 105.0;
	const LABEL_H_MM = 148.0;

	/**
	 * Höchstens so viele Etiketten in einem Auftrag.
	 */
	const MAX_LABELS = 400;

	/**
	 * Abstand des Inhalts vom Etikettrand in Millimetern.
	 *
	 * Ein Laser druckt die äußeren 4 bis 5 mm des Blatts nicht. Die
	 * Etiketten reichen bis an den Blattrand, also bleibt der Inhalt
	 * mindestens 7 mm davon weg.
	 */
	const PAD_MM = 7.0;

	/**
	 * Shop-Kategorien, deren Produkte einen Karton mit Etikett bekommen.
	 */
	const CATEGORIES = array( 'module', 'sets' );

	/**
	 * Bekommt ein Artikel ein Verpackungsetikett? – reine Regel.
	 *
	 * Nur Artikel mit Shop-Produkt in den Kategorien Module oder Sets.
	 * Gutscheine und Kassenprodukte fallen heraus.
	 *
	 * @param array      $article Betriebsartikel.
	 * @param array|null $ids     Produkt-ID => true; null = ohne WooCommerce, dann zählt nur das Shop-Produkt.
	 * @return bool
	 */
	public static function in_range( array $article, $ids ) {
		if ( ! empty( $article['pos_only'] ) || empty( $article['wc_product_id'] ) ) {
			return false;
		}

		return null === $ids || isset( $ids[ (int) $article['wc_product_id'] ] );
	}

	/**
	 * Arten von Etiketten.
	 *
	 * @return array Kennung => Bezeichnung.
	 */
	public static function kinds() {
		return array(
			'modul' => __( 'Modul', 'lindenweg16' ),
			'basis' => __( 'Basismodul', 'lindenweg16' ),
			'set'   => __( 'Set', 'lindenweg16' ),
		);
	}

	/**
	 * Die Felder eines Etiketts.
	 *
	 * @return string[]
	 */
	public static function fields() {
		return array( 'name', 'kind', 'line', 'load', 'content', 'ean' );
	}

	/**
	 * Vorgaben aus dem Etikettenentwurf.
	 *
	 * @return array Artikelnummer => Felder.
	 */
	public static function presets() {
		$modul = __( '1 Modul, Klemmring, Schrauben', 'lindenweg16' );
		$set   = __( 'Gesamtlast max. 5 kg', 'lindenweg16' );

		return array(
			'M-HMHR'       => array( 'name' => 'Helmhalter', 'kind' => 'modul', 'line' => 'Hält deinen Helm griffbereit an der Leiste.', 'load' => 'max. 0,5 kg', 'content' => $modul ),
			'M-BHR'        => array( 'name' => 'Brillenhalter', 'kind' => 'modul', 'line' => 'Brille sicher geparkt, Gläser ohne Kratzer.', 'load' => 'max. 0,5 kg', 'content' => $modul ),
			'M-FHR'        => array( 'name' => 'Flaschenhalter', 'kind' => 'modul', 'line' => 'Trinkflasche trocknet hängend und kopfüber.', 'load' => 'max. 0,8 kg', 'content' => $modul ),
			'M-MFA'        => array( 'name' => 'Multifunktionsablage', 'kind' => 'modul', 'line' => 'Ablage für Handschuhe, Licht, Schlüssel.', 'load' => 'max. 0,5 kg', 'content' => $modul ),
			'M-SHRG'       => array( 'name' => 'Schuhhalter SPD', 'kind' => 'modul', 'line' => 'Für Gravel- und MTB-Schuhe mit Zwei-Loch-Cleats.', 'load' => 'max. 1,0 kg', 'content' => $modul ),
			'M-SHR-SPDSL'  => array( 'name' => 'Schuhhalter SPD-SL', 'kind' => 'modul', 'line' => 'Für Rennradschuhe mit Drei-Loch-Cleats.', 'load' => 'max. 1,0 kg', 'content' => $modul ),
			'M-BSM'        => array( 'name' => 'Basismodul', 'kind' => 'basis', 'line' => 'Die Leiste für alle Module. Buche, 1 m, Ø 20 mm.', 'load' => $set, 'content' => 'Leiste mit 2 Haltern, 2 Wandanker, 4 Dübel, 4 Schrauben, 2 Anzeichen-Clips' ),
			'S-BASE'       => array( 'name' => 'BASE', 'kind' => 'set', 'line' => 'Der Einstieg: Leiste und Brillenhalter.', 'load' => $set, 'content' => 'Basismodul, Brillenhalter, 2er Inbus' ),
			'S-DAILY'      => array( 'name' => 'DAILY', 'kind' => 'set', 'line' => 'Für jeden Tag: Brille und Flasche.', 'load' => $set, 'content' => 'Basismodul, Brillenhalter, Flaschenhalter, 2er Inbus' ),
			'S-GARAGE'     => array( 'name' => 'GARAGE', 'kind' => 'set', 'line' => 'Für die Garage: Helm, Schuhe, Ablage.', 'load' => $set, 'content' => 'Basismodul, Helmhalter, Schuhhalter, Multifunktionsablage, 2er Inbus' ),
			'S-FULL-STACK' => array( 'name' => 'FULL STACK', 'kind' => 'set', 'line' => 'Alles an einer Leiste.', 'load' => $set, 'content' => 'Basismodul und alle 5 Module, 2er Inbus' ),
		);
	}

	/**
	 * Vorgabe für einen Artikel ohne Eintrag im Entwurf.
	 *
	 * @param string $sku  Artikelnummer.
	 * @param string $name Name im ERP.
	 * @return array
	 */
	public static function fallback( $sku, $name ) {
		$kind = 0 === strpos( (string) $sku, 'S-' ) ? 'set' : 'modul';

		return array(
			'name'    => (string) $name,
			'kind'    => $kind,
			'line'    => '',
			'load'    => '',
			'content' => '',
		);
	}

	/**
	 * Die Texte eines Artikels: gespeichert vor Vorgabe – reine Regel.
	 *
	 * @param string $sku    Artikelnummer.
	 * @param string $name   Name im ERP.
	 * @param array  $stored Gespeicherte Texte aller Artikel.
	 * @return array Felder aus fields() plus sku und custom (gespeichert?).
	 */
	public static function resolve( $sku, $name, array $stored ) {
		$presets = self::presets();
		$base    = isset( $presets[ $sku ] ) ? $presets[ $sku ] : self::fallback( $sku, $name );
		$base   += array( 'ean' => '' );
		$own     = isset( $stored[ $sku ] ) && is_array( $stored[ $sku ] ) ? $stored[ $sku ] : array();
		$out     = array();

		foreach ( self::fields() as $field ) {
			$out[ $field ] = array_key_exists( $field, $own ) ? (string) $own[ $field ] : (string) $base[ $field ];
		}

		if ( ! isset( self::kinds()[ $out['kind'] ] ) ) {
			$out['kind'] = $base['kind'];
		}

		$out['sku']    = (string) $sku;
		$out['custom'] = ! empty( $own );

		return $out;
	}

	/**
	 * Eingaben für ein Etikett prüfen und bereinigen – reine Regel.
	 *
	 * @param array $in Eingaben.
	 * @return array {ok, data, message}
	 */
	public static function clean( array $in ) {
		$data = array();

		foreach ( array( 'name', 'line', 'load', 'content' ) as $field ) {
			$value          = isset( $in[ $field ] ) ? trim( preg_replace( '/\s+/u', ' ', (string) $in[ $field ] ) ) : '';
			$data[ $field ] = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 160 ) : substr( $value, 0, 160 );
		}

		$kind = isset( $in['kind'] ) ? (string) $in['kind'] : '';

		if ( ! isset( self::kinds()[ $kind ] ) ) {
			return array( 'ok' => false, 'data' => array(), 'message' => __( 'Bitte wähle die Art: Modul, Basismodul oder Set.', 'lindenweg16' ) );
		}

		if ( '' === $data['name'] ) {
			return array( 'ok' => false, 'data' => array(), 'message' => __( 'Der Name fehlt. Er steht groß auf dem Etikett.', 'lindenweg16' ) );
		}

		$data['kind'] = $kind;
		$ean          = self::normalize_ean( isset( $in['ean'] ) ? $in['ean'] : '' );

		if ( null === $ean ) {
			return array( 'ok' => false, 'data' => array(), 'message' => __( 'Die EAN stimmt nicht. Gib 13 Ziffern ein, oder 12 Ziffern ohne Prüfziffer.', 'lindenweg16' ) );
		}

		$data['ean'] = $ean;

		return array( 'ok' => true, 'data' => $data, 'message' => '' );
	}

	/* ====================================================================
	 * EAN-13
	 * ================================================================== */

	/**
	 * Prüfziffer zu 12 Ziffern – reine Regel.
	 *
	 * @param string $twelve 12 Ziffern.
	 * @return int
	 */
	public static function ean_check_digit( $twelve ) {
		$sum = 0;

		for ( $i = 0; $i < 12; $i++ ) {
			$sum += (int) $twelve[ $i ] * ( 0 === $i % 2 ? 1 : 3 );
		}

		return ( 10 - $sum % 10 ) % 10;
	}

	/**
	 * EAN lesen: leer bleibt leer, 12 Ziffern bekommen die Prüfziffer.
	 *
	 * @param mixed $raw Eingabe, Leerzeichen und Bindestriche erlaubt.
	 * @return string|null Leer, 13 Ziffern, oder null bei Fehler.
	 */
	public static function normalize_ean( $raw ) {
		$digits = preg_replace( '/[\s\-]/', '', (string) $raw );

		if ( '' === $digits ) {
			return '';
		}

		if ( ! preg_match( '/^\d{12,13}$/', $digits ) ) {
			return null;
		}

		if ( 12 === strlen( $digits ) ) {
			return $digits . self::ean_check_digit( $digits );
		}

		return (int) $digits[12] === self::ean_check_digit( substr( $digits, 0, 12 ) ) ? $digits : null;
	}

	/**
	 * Die 95 Module eines EAN-13-Codes als Folge aus 0 und 1 – reine Regel.
	 *
	 * @param string $ean 13 Ziffern mit gültiger Prüfziffer.
	 * @return string Leer bei ungültiger EAN.
	 */
	public static function ean_modules( $ean ) {
		if ( ! preg_match( '/^\d{13}$/', (string) $ean ) || null === self::normalize_ean( $ean ) ) {
			return '';
		}

		$l      = array( '0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011' );
		$g      = array( '0100111', '0110011', '0011011', '0100001', '0011101', '0111001', '0000101', '0010001', '0001001', '0010111' );
		$r      = array( '1110010', '1100110', '1101100', '1000010', '1011100', '1001110', '1010000', '1000100', '1001000', '1110100' );
		$parity = array( 'LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL' );
		$p      = $parity[ (int) $ean[0] ];
		$out    = '101';

		for ( $i = 1; $i <= 6; $i++ ) {
			$d    = (int) $ean[ $i ];
			$out .= 'L' === $p[ $i - 1 ] ? $l[ $d ] : $g[ $d ];
		}

		$out .= '01010';

		for ( $i = 7; $i <= 12; $i++ ) {
			$out .= $r[ (int) $ean[ $i ] ];
		}

		return $out . '101';
	}

	/**
	 * Schwarze Balken als Läufe – reine Regel.
	 *
	 * @param string $modules Folge aus 0 und 1.
	 * @return array Liste aus start, length (in Modulen).
	 */
	public static function bar_runs( $modules ) {
		$runs  = array();
		$start = null;
		$len   = strlen( (string) $modules );

		for ( $i = 0; $i <= $len; $i++ ) {
			$on = $i < $len && '1' === $modules[ $i ];

			if ( $on && null === $start ) {
				$start = $i;
			}

			if ( ! $on && null !== $start ) {
				$runs[] = array( 'start' => $start, 'length' => $i - $start );
				$start  = null;
			}
		}

		return $runs;
	}

	/* ====================================================================
	 * Bogen
	 * ================================================================== */

	/**
	 * Aufteilung des Bogens: 2 × 2 Etiketten zu 105 × 148 mm.
	 *
	 * @return array Aufteilung im Format von LabelSheet::layouts().
	 */
	public static function layout() {
		return array(
			'cols'    => 2,
			'rows'    => 2,
			'label_w' => self::LABEL_W_MM * LabelSheet::MM,
			'label_h' => self::LABEL_H_MM * LabelSheet::MM,
		);
	}

	/**
	 * Gewünschte Stückzahlen bereinigen – reine Regel.
	 *
	 * @param mixed $items Liste aus sku, qty.
	 * @return array Artikelnummer => Stückzahl (> 0), Reihenfolge wie eingegeben.
	 */
	public static function clean_items( $items ) {
		$out = array();

		foreach ( (array) $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['sku'] ) ) {
				continue;
			}

			$sku = strtoupper( preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) $item['sku'] ) );
			$qty = isset( $item['qty'] ) ? (int) $item['qty'] : 0;

			if ( '' === $sku || $qty < 1 ) {
				continue;
			}

			$out[ $sku ] = ( isset( $out[ $sku ] ) ? $out[ $sku ] : 0 ) + $qty;
		}

		return $out;
	}

	/**
	 * Startfeld auf dem ersten Bogen: 1 bis 4.
	 *
	 * @param mixed $start Eingabe.
	 * @return int
	 */
	public static function clean_start( $start ) {
		$start = (int) $start;

		return $start >= 1 && $start <= 4 ? $start : 1;
	}

	/**
	 * Etiketten auf Bogen verteilen – reine Regel.
	 *
	 * Auf dem ersten Bogen bleiben die Felder vor dem Startfeld frei. So
	 * lässt sich ein angebrochener Bogen aufbrauchen.
	 *
	 * @param array $labels Etiketten in Druckreihenfolge.
	 * @param int   $start  Startfeld 1 bis 4.
	 * @return array Liste von Bogen; je Bogen 4 Felder mit Etikett oder null.
	 */
	public static function sheets( array $labels, $start = 1 ) {
		if ( ! $labels ) {
			return array();
		}

		$slots = array_merge( array_fill( 0, self::clean_start( $start ) - 1, null ), array_values( $labels ) );
		$pages = array_chunk( $slots, 4 );
		$last  = count( $pages ) - 1;

		$pages[ $last ] = array_pad( $pages[ $last ], 4, null );

		return $pages;
	}

	/**
	 * Breite eines Texts in Helvetica, in pt – reine Regel.
	 *
	 * Genauer als Pdf::text_width(): Die Werte stammen aus den
	 * Schriftmetriken. Das braucht der Zeilenumbruch auf 91 mm Breite.
	 *
	 * @param string $text     Text (UTF-8).
	 * @param float  $size     Schriftgröße.
	 * @param bool   $bold     Fett.
	 * @param float  $tracking Sperrung je Zeichen in pt.
	 * @return float
	 */
	public static function text_width( $text, $size, $bold = false, $tracking = 0.0 ) {
		static $regular = null, $heavy = null;

		if ( null === $regular ) {
			$ascii   = ' !"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';
			$reg_w   = array( 278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584 );
			$bold_w  = array( 278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584 );
			$regular = array();
			$heavy   = array();

			foreach ( str_split( $ascii ) as $i => $c ) {
				$regular[ $c ] = $reg_w[ $i ];
				$heavy[ $c ]   = $bold_w[ $i ];
			}

			$extra = array( 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'é' => 'e', 'Ø' => 'O', 'ø' => 'o' );

			foreach ( $extra as $c => $like ) {
				$regular[ $c ] = $regular[ $like ];
				$heavy[ $c ]   = $heavy[ $like ];
			}

			$regular += array( 'ß' => 611, '·' => 278, '–' => 556, '„' => 333, '“' => 333, '×' => 584 );
			$heavy   += array( 'ß' => 611, '·' => 278, '–' => 556, '„' => 500, '“' => 500, '×' => 584 );
		}

		$table = $bold ? $heavy : $regular;
		$chars = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		$sum   = 0;

		foreach ( $chars as $c ) {
			$sum += isset( $table[ $c ] ) ? $table[ $c ] : 556;
		}

		return $sum * (float) $size / 1000 + count( $chars ) * (float) $tracking;
	}

	/**
	 * Text in Zeilen umbrechen – reine Regel.
	 *
	 * @param string $text  Text.
	 * @param float  $width Verfügbare Breite in pt.
	 * @param float  $size  Schriftgröße.
	 * @param bool   $bold  Fett.
	 * @return string[]
	 */
	public static function wrap( $text, $width, $size, $bold = false ) {
		$words = preg_split( '/\s+/u', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
		$lines = array();
		$line  = '';

		foreach ( $words as $word ) {
			$try = '' === $line ? $word : $line . ' ' . $word;

			if ( '' !== $line && self::text_width( $try, $size, $bold ) > $width ) {
				$lines[] = $line;
				$line    = $word;
			} else {
				$line = $try;
			}
		}

		if ( '' !== $line ) {
			$lines[] = $line;
		}

		return $lines;
	}

	/**
	 * Größte Schrift bis $max, bei der ein Text in eine Zeile passt.
	 *
	 * @param string $text  Text.
	 * @param float  $width Breite in pt.
	 * @param float  $max   Größte Schrift.
	 * @param float  $min   Kleinste Schrift.
	 * @return float
	 */
	public static function fit_size( $text, $width, $max, $min ) {
		$size = (float) $max;

		while ( $size > $min && self::text_width( $text, $size, true ) > $width ) {
			$size -= 0.5;
		}

		return $size;
	}

	/* ====================================================================
	 * Speichern und Lesen
	 * ================================================================== */

	/**
	 * Gespeicherte Texte aller Artikel.
	 *
	 * @return array
	 */
	public static function stored() {
		$value = get_option( self::OPTION, array() );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Texte eines Artikels speichern.
	 *
	 * @param string $sku  Artikelnummer.
	 * @param array  $data Bereinigte Felder aus clean().
	 */
	public static function save( $sku, array $data ) {
		$all         = self::stored();
		$all[ $sku ] = $data;

		update_option( self::OPTION, $all, false );
	}

	/**
	 * Gespeicherte Texte eines Artikels löschen: Es gilt wieder die Vorgabe.
	 *
	 * @param string $sku Artikelnummer.
	 */
	public static function reset( $sku ) {
		$all = self::stored();
		unset( $all[ $sku ] );

		update_option( self::OPTION, $all, false );
	}

	/* ====================================================================
	 * PDF
	 * ================================================================== */

	/**
	 * Bogen als PDF bauen.
	 *
	 * @param array $labels Etiketten (Ergebnis von resolve()) in Druckreihenfolge.
	 * @param int   $start  Startfeld 1 bis 4 auf dem ersten Bogen.
	 * @return string PDF.
	 */
	public static function build( array $labels, $start = 1 ) {
		$pdf    = new Pdf( LabelSheet::PAGE_WIDTH, LabelSheet::PAGE_HEIGHT, 0 );
		$cells  = LabelSheet::cells( self::layout() );
		$sheets = self::sheets( $labels, $start );

		$pdf->set_color( '#000000' );
		$pdf->set_draw_color( '#000000' );

		foreach ( $sheets as $i => $sheet ) {
			if ( $i > 0 ) {
				$pdf->add_page();
			}

			foreach ( $sheet as $n => $label ) {
				if ( null !== $label ) {
					self::render( $pdf, $cells[ $n ], $label );
				}
			}
		}

		return $pdf->output();
	}

	/**
	 * Ein Etikett zeichnen.
	 *
	 * @param Pdf   $pdf   Dokument.
	 * @param array $cell  Feld mit x, y, w, h in pt (y von oben).
	 * @param array $label Felder aus resolve().
	 */
	protected static function render( Pdf $pdf, array $cell, array $label ) {
		$mm    = LabelSheet::MM;
		$pad   = self::PAD_MM * $mm;
		$x     = $cell['x'] + $pad;
		$y     = $cell['y'];
		$w     = $cell['w'] - 2 * $pad;
		$kinds = self::kinds();
		$kind  = isset( $kinds[ $label['kind'] ] ) ? $kinds[ $label['kind'] ] : $kinds['modul'];
		$name  = (string) $label['name'];

		// Kopf: Haken-Zeichen, Marke, Unterzeile, Linie bei 21 mm.
		$ix = $x;
		$iy = $y + 6.5 * $mm;
		$pdf->line( $ix + 2 * $mm, $iy, $ix + 2 * $mm, $iy + 5.5 * $mm, 1.9 );
		$pdf->line( $ix + 2 * $mm, $iy + 5.5 * $mm, $ix + 6.8 * $mm, $iy + 5.5 * $mm, 1.9 );
		$pdf->line( $ix + 5.2 * $mm, $iy + 3.9 * $mm, $ix + 7 * $mm, $iy + 5.5 * $mm, 1.9 );
		$pdf->line( $ix + 7 * $mm, $iy + 5.5 * $mm, $ix + 5.2 * $mm, $iy + 7.1 * $mm, 1.9 );

		$tx = $x + 11 * $mm;
		$pdf->text_xy( 'HASTER HAKEN', $tx, $y + 7.6 * $mm, 15, true, 0.9 );
		$pdf->text_xy( 'LINDENWEG 16 · HANDGEMACHT IN HASTE', $tx, $y + 14.2 * $mm, 5.6, false, 0.9 );
		$pdf->rect( $cell['x'] + $pad, $y + 21 * $mm, $w, 0.6 * $mm );

		// Art, Name, Satz.
		$cy = $y + 26 * $mm;
		$pdf->text_xy( strtoupper( $kind ), $x, $cy, 6.5, false, 1.3 );
		$cy += 4 * $mm;

		$size = self::fit_size( $name, $w, 21, 12 );
		$pdf->text_xy( $name, $x, $cy, $size, true );
		$cy += $size * 1.1;

		if ( '' !== trim( (string) $label['line'] ) ) {
			$cy += 2 * $mm;
			foreach ( self::wrap( $label['line'], $w, 8.2 ) as $text ) {
				$pdf->text_xy( $text, $x, $cy, 8.2 );
				$cy += 8.2 * 1.35;
			}
		}

		// Tabelle.
		$rows = array();
		if ( 'set' === $label['kind'] ) {
			$rows[] = array( __( 'Inhalt', 'lindenweg16' ), $label['content'] );
			$rows[] = array( __( 'Last', 'lindenweg16' ), $label['load'] );
		} else {
			$rows[] = array( __( 'Last', 'lindenweg16' ), $label['load'] );
			$rows[] = array( __( 'Inhalt', 'lindenweg16' ), $label['content'] );
		}
		if ( 'modul' === $label['kind'] ) {
			$rows[] = array( __( 'Passt an', 'lindenweg16' ), __( 'Haster-Haken-Leiste, Rundstab Ø 20 mm', 'lindenweg16' ) );
		}

		$cy   += 3.5 * $mm;
		$key_w = 17 * $mm;

		foreach ( $rows as $row ) {
			if ( '' === trim( (string) $row[1] ) ) {
				continue;
			}

			$pdf->rect( $x, $cy, $w, 0.2 * $mm );
			$cy += 1.4 * $mm;
			$pdf->text_xy( strtoupper( $row[0] ), $x, $cy + 0.4, 6, false, 0.7 );

			foreach ( self::wrap( $row[1], $w - $key_w, 7.4 ) as $text ) {
				$pdf->text_xy( $text, $x + $key_w, $cy, 7.4 );
				$cy += 7.4 * 1.3;
			}

			$cy += 1.2 * $mm;
		}

		// Fuß: EAN links, Artikelnummer rechts. Unterkante bei 106 mm.
		$foot = $y + 106 * $mm;
		$ean  = (string) $label['ean'];

		if ( '' !== $ean && '' !== self::ean_modules( $ean ) ) {
			self::render_ean( $pdf, $x, $foot, $ean );
		}

		$right = $x + $w;
		$pdf->text_xy_right( 'lindenweg16.de', $right, $foot - 6.5, 6 );
		self::text_right_exact( $pdf, 'Art.-Nr. ' . $label['sku'], $right, $foot - 15, 6 );

		// Siegelstreifen ab 110 mm.
		$sy = $y + 110 * $mm;
		$pdf->rect( $cell['x'] + $pad, $sy, $w, 1.6 * $mm );
		$sy += 4.6 * $mm;
		$pdf->text_xy( strtoupper( 'Haster Haken · ' . $kind ), $x, $sy, 6, false, 1.2 );
		$sy += 3.4 * $mm;
		$strip = self::fit_size( $name, $w, 17, 10 );
		$pdf->text_xy( $name, $x, $sy, $strip, true );
		$sy += $strip * 1.05 + 1.8 * $mm;
		$pdf->text_xy( __( 'Siegel: Hier öffnen. Montageanleitung liegt bei.', 'lindenweg16' ), $x, $sy, 6.8 );
	}

	/**
	 * Rechtsbündig mit genauer Breite.
	 *
	 * @param Pdf    $pdf   Dokument.
	 * @param string $text  Text.
	 * @param float  $right Rechte Kante.
	 * @param float  $y_top Oberkante.
	 * @param float  $size  Schriftgröße.
	 */
	protected static function text_right_exact( Pdf $pdf, $text, $right, $y_top, $size ) {
		$pdf->text_xy( $text, $right - self::text_width( $text, $size ), $y_top, $size );
	}

	/**
	 * EAN-13 zeichnen: Unterkante der Ziffern bei $bottom.
	 *
	 * Modulbreite 0,33 mm (Nenngröße 100 %), Balken 15 mm hoch – gut
	 * lesbar mit jedem Handscanner. Links bleiben 11 Module Ruhezone frei,
	 * dort steht die erste Ziffer.
	 *
	 * @param Pdf    $pdf    Dokument.
	 * @param float  $x      Linke Kante der Ruhezone.
	 * @param float  $bottom Unterkante.
	 * @param string $ean    13 Ziffern.
	 */
	protected static function render_ean( Pdf $pdf, $x, $bottom, $ean ) {
		$mm     = LabelSheet::MM;
		$module = 0.33 * $mm;
		$bars   = 15 * $mm;
		$digit  = 8.0;
		$left   = $x + 11 * $module;
		$top    = $bottom - $digit - 1 * $mm - $bars;
		$mods   = self::ean_modules( $ean );

		foreach ( self::bar_runs( $mods ) as $run ) {
			$guard = $run['start'] < 3 || ( $run['start'] >= 45 && $run['start'] < 50 ) || $run['start'] >= 92;
			$pdf->rect( $left + $run['start'] * $module, $top, $run['length'] * $module, $bars + ( $guard ? 1.6 * $mm : 0 ) );
		}

		$ty = $bottom - $digit;
		$pdf->text_xy( $ean[0], $x + 2 * $module, $ty, $digit );

		foreach ( array( array( 1, 3 ), array( 7, 50 ) ) as $part ) {
			$chunk = substr( $ean, $part[0], 6 );
			$span  = 42 * $module;
			$pdf->text_xy( $chunk, $left + $part[1] * $module + ( $span - self::text_width( $chunk, $digit ) ) / 2, $ty, $digit );
		}
	}
}
