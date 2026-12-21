<?php
/**
 * OCR-Texterkennung für Belege (optional, benötigt Tesseract).
 *
 * Extrahiert automatisch Betrag, Datum und Händlername aus
 * hochgeladenen Beleg-Fotos und gibt Vorschläge zurück.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Accounting;

defined( 'ABSPATH' ) || exit;

/**
 * Optische Zeichenerkennung für Belegfotos.
 */
class BelegOcr {

	/**
	 * Sieht die Datei nach einem PDF aus?
	 *
	 * @param string $path Pfad.
	 * @return bool
	 */
	public static function looks_like_pdf( $path ) {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore

		if ( ! $handle ) {
			return false;
		}

		$head = fread( $handle, 8 );
		fclose( $handle );

		return PdfText::looks_like_pdf( (string) $head );
	}

	/**
	 * Reicht dieser Text, um etwas daraus zu lesen?
	 *
	 * Ein PDF, das nur ein Bild enthält, liefert ein paar Steuerzeichen –
	 * daraus einen Betrag zu raten wäre schlimmer als zuzugeben, dass es
	 * nicht geht.
	 *
	 * @param string $text Gelesener Text.
	 * @return bool
	 */
	public static function is_useful( $text ) {
		$text = trim( (string) $text );

		if ( mb_strlen( $text ) < 20 ) {
			return false;
		}

		// Mindestens ein paar Buchstaben – reine Zahlenkolonnen sind meist
		// Reste einer Grafik.
		return (bool) preg_match( '/\p{L}{3,}/u', $text );
	}

	/**
	 * Aus fertigem Text die Felder ziehen.
	 *
	 * @param string $text   Text.
	 * @param string $quelle pdf oder ocr.
	 * @return array
	 */
	public static function from_text( $text, $quelle = 'ocr' ) {
		return array(
			'raw_text' => $text,
			'betrag'   => self::extract_betrag( $text ),
			'datum'    => self::extract_datum( $text ),
			'haendler' => self::extract_haendler( $text ),
			'success'  => true,
			'error'    => '',
			'quelle'   => $quelle,
		);
	}

	/**
	 * Prüft, ob Tesseract auf dem Server verfügbar ist.
	 *
	 * @return bool
	 */
	public static function is_available() {
		$path = self::tesseract_path();
		return ! empty( $path );
	}

	/**
	 * Pfad zum Tesseract-Binary finden.
	 *
	 * @return string Leerer String, wenn nicht gefunden.
	 */
	protected static function tesseract_path() {
		static $path = null;
		if ( null !== $path ) {
			return $path;
		}

		// Bekannte Pfade durchprobieren.
		$candidates = array(
			'/usr/bin/tesseract',
			'/usr/local/bin/tesseract',
			'/opt/homebrew/bin/tesseract',
		);

		foreach ( $candidates as $bin ) {
			if ( file_exists( $bin ) && is_executable( $bin ) ) {
				$path = $bin;
				return $path;
			}
		}

		// which / command -v Fallback.
		$out = array();
		@exec( 'which tesseract 2>/dev/null', $out ); // phpcs:ignore
		if ( ! empty( $out[0] ) && is_executable( trim( $out[0] ) ) ) {
			$path = trim( $out[0] );
			return $path;
		}

		$path = '';
		return $path;
	}

	/**
	 * OCR auf ein Bild anwenden und strukturierte Daten extrahieren.
	 *
	 * @param string $image_path Absoluter Pfad zum Bild.
	 * @return array {
	 *     'raw_text'  => string,  // Volltext.
	 *     'betrag'    => string,  // Erkannter Betrag oder ''.
	 *     'datum'     => string,  // Erkanntes Datum (Y-m-d) oder ''.
	 *     'haendler'  => string,  // Erkannter Händlername oder ''.
	 *     'success'   => bool,
	 *     'error'     => string,
	 * }
	 */
	public static function scan( $image_path ) {
		$result = array(
			'raw_text' => '',
			'betrag'   => '',
			'datum'    => '',
			'haendler' => '',
			'success'  => false,
			'error'    => '',
		);

		if ( ! file_exists( $image_path ) ) {
			$result['error'] = __( 'Datei nicht gefunden.', 'lindenweg16' );
			return $result;
		}

		// PDFs zuerst über ihre Textschicht: Ein am Rechner erzeugter Beleg
		// enthält den Text bereits. Ihn zu lesen ist genauer als jede
		// Zeichenerkennung – es wird nichts geraten. Tesseract kann PDFs
		// ohnehin nicht lesen; bisher lief hier jede Rechnung ins Leere.
		$text = PdfText::from_file( $image_path );

		if ( self::is_useful( $text ) ) {
			return self::from_text( $text, 'pdf' );
		}

		$tesseract = self::tesseract_path();
		if ( ! $tesseract ) {
			$result['error'] = self::looks_like_pdf( $image_path )
				? __( 'Dieses PDF enthält keinen lesbaren Text – vermutlich ein Scan. Für solche Belege wird Tesseract OCR auf dem Server gebraucht.', 'lindenweg16' )
				: __( 'Für Fotos wird Tesseract OCR auf dem Server gebraucht (apt install tesseract-ocr tesseract-ocr-deu). PDFs mit Textschicht werden auch ohne gelesen.', 'lindenweg16' );

			return $result;
		}

		// Temporäre Datei für den Output.
		$tmp_base = wp_tempnam( 'lw16_ocr' );
		$tmp_out  = $tmp_base . '.txt';

		// Tesseract mit deutscher Sprache ausführen.
		$lang = self::has_language( 'deu' ) ? 'deu' : 'eng';
		$cmd  = sprintf(
			'%s %s %s -l %s 2>/dev/null',
			escapeshellcmd( $tesseract ),
			escapeshellarg( $image_path ),
			escapeshellarg( $tmp_base ),
			escapeshellarg( $lang )
		);

		@exec( $cmd, $output, $exit_code ); // phpcs:ignore

		if ( file_exists( $tmp_out ) ) {
			$text = file_get_contents( $tmp_out ); // phpcs:ignore
			@unlink( $tmp_out ); // phpcs:ignore
			@unlink( $tmp_base ); // phpcs:ignore
		} else {
			@unlink( $tmp_base ); // phpcs:ignore
			$result['error'] = __( 'OCR-Verarbeitung fehlgeschlagen.', 'lindenweg16' );
			return $result;
		}

		if ( empty( trim( $text ) ) ) {
			$result['error'] = __( 'Kein Text erkannt. Bitte ein schärferes Foto verwenden.', 'lindenweg16' );
			return $result;
		}

		$result['raw_text'] = $text;
		$result['success']  = true;

		// Strukturierte Daten extrahieren.
		$result['betrag']   = self::extract_betrag( $text );
		$result['datum']    = self::extract_datum( $text );
		$result['haendler'] = self::extract_haendler( $text );

		return $result;
	}

	/**
	 * Prüfen, ob eine Tesseract-Sprache installiert ist.
	 *
	 * @param string $lang Sprachcode (z. B. 'deu').
	 * @return bool
	 */
	protected static function has_language( $lang ) {
		$tesseract = self::tesseract_path();
		if ( ! $tesseract ) {
			return false;
		}
		$out = array();
		@exec( escapeshellcmd( $tesseract ) . ' --list-langs 2>/dev/null', $out ); // phpcs:ignore
		foreach ( $out as $line ) {
			if ( trim( $line ) === $lang ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Betrag aus OCR-Text extrahieren.
	 *
	 * Sucht nach typischen Muster wie „12,50 €", „EUR 12.50", „SUMME: 12,50",
	 * „GESAMT 12,50", „TOTAL 12.50" usw.
	 *
	 * @param string $text OCR-Volltext.
	 * @return string Betrag oder ''.
	 */
	/**
	 * Eine gefundene Zahl in einen Betrag verwandeln.
	 *
	 * Deutsche Belege schreiben 1.234,56, englische 1,234.56. Wer stur
	 * das Komma durch einen Punkt ersetzt, macht aus 1.234,56 die Zahl
	 * 1.23456 – und bucht 1,23 € statt 1234,56 €.
	 *
	 * @param string $roh Gefundene Zeichenkette.
	 * @return float
	 */
	public static function to_amount( $roh ) {
		$roh = trim( (string) $roh );

		// Das letzte Trennzeichen trennt die Nachkommastellen; alles
		// davor ist Tausendergruppierung.
		$komma = strrpos( $roh, ',' );
		$punkt = strrpos( $roh, '.' );

		if ( false !== $komma && ( false === $punkt || $komma > $punkt ) ) {
			$roh = str_replace( '.', '', $roh );
			$roh = str_replace( ',', '.', $roh );
		} else {
			$roh = str_replace( ',', '', $roh );
		}

		return (float) $roh;
	}

	public static function extract_betrag( $text ) {
		$zahl = '(\d{1,3}(?:[.\s]\d{3})*[.,]\d{2}|\d{1,6}[.,]\d{2})';

		// Reihenfolge ist Verlässlichkeit, nicht Vorkommen: Ein Betrag
		// hinter dem Wort „Summe" ist die Summe. Ein Betrag irgendwo auf
		// dem Zettel ist eine Zahl.
		// Vor dem Schlüsselwort darf kein „Netto", „Zwischen", „Steuer" o. ä.
		// stehen: Der Nettobetrag ist nicht der Betrag, der bezahlt wird.
		$nicht = '(?<!netto)(?<!zwischen)(?<!sub)(?<!steuer)(?<!mwst)(?<!ust)(?<!rest)(?<!teil)';
		$patterns = array(
			// Eindeutige Wörter für den Betrag, der bezahlt wird.
			'/' . $nicht . '(?:GESAMTBETRAG|RECHNUNGSBETRAG|ENDBETRAG|ZAHLBETRAG|ZAHLUNGSBETRAG|BRUTTOBETRAG|GESAMTSUMME|ZU\s*ZAHLEN|ZAHLBAR|SUMME\s*BRUTTO|GESAMT\s*BRUTTO|BRUTTO\s*GESAMT|AMOUNT\s*DUE|TOTAL\s*DUE|GRAND\s*TOTAL|ORDER\s*TOTAL|BALANCE\s*DUE|BRUTTO)\s*(?:EUR|€)?\s*[:\s]*' . $zahl . '\s*(?:€|EUR)?/iu',
			// Schwächere Schlüsselwörter.
			'/' . $nicht . '(?:SUMME|GESAMT|TOTAL|BETRAG)\s*(?:EUR|€)?\s*[:\s]*' . $zahl . '\s*(?:€|EUR)?/iu',
			// Betrag mit Währung dahinter – die deutsche Schreibweise.
			'/' . $zahl . '\s*(?:€|EUR)\b/iu',
			// Währung davor.
			'/(?:€|EUR)\s*' . $zahl . '/iu',
			// Letzter Betrag einer Zeile.
			'/' . $zahl . '\s*$/m',
		);

		$candidates = array();
		foreach ( $patterns as $priority => $pattern ) {
			if ( preg_match_all( $pattern, $text, $matches ) ) {
				foreach ( $matches[1] as $match ) {
					$betrag = self::to_amount( $match );

					if ( $betrag > 0 && $betrag < 999999 ) {
						$candidates[] = array(
							'betrag'   => $betrag,
							'priority' => $priority,
						);
					}
				}
			}
		}

		if ( empty( $candidates ) ) {
			return '';
		}

		// Erst die verlässlichste Fundart, dann innerhalb dieser der größte
		// Betrag: Auf einem Beleg stehen viele Zahlen, aber keine Position
		// ist größer als die Summe. Nur den ersten Treffer zu nehmen, holte
		// bei „12,00 € / 12,00 € / Summe 24,00 €" die falsche Zahl.
		usort(
			$candidates,
			static function ( $a, $b ) {
				if ( $a['priority'] !== $b['priority'] ) {
					return $a['priority'] - $b['priority'];
				}

				return $b['betrag'] <=> $a['betrag'];
			}
		);

		return number_format( $candidates[0]['betrag'], 2, '.', '' );
	}

	/**
	 * Datum aus OCR-Text extrahieren.
	 *
	 * @param string $text OCR-Volltext.
	 * @return string Datum (Y-m-d) oder ''.
	 */
	public static function extract_datum( $text ) {
		$text = (string) $text;

		// 1. Datum hinter einem Wort wie „Rechnungsdatum“: das ist das Datum
		// des Belegs, nicht Fälligkeit oder Lieferung.
		$label = '/(?:Rechnungs\s*-?\s*datum|Beleg\s*-?\s*datum|Ausstellungsdatum|Rechnung\s+vom|Rechnungsdatum|Invoice\s*date|Datum|Date|Bon\s*-?\s*datum|Bestell\s*-?\s*datum|Order\s*date|Kaufdatum)\b[^\d\n]{0,25}(\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}|\d{4}-\d{2}-\d{2}|\d{1,2}\.?\s*(?:Jan|Feb|M[aä]r|Apr|Mai|May|Jun|Jul|Aug|Sep|Okt|Oct|Nov|Dez|Dec)[a-zäé]*\.?\s*\d{4})/iu';
		if ( preg_match_all( $label, $text, $matches ) ) {
			foreach ( $matches[1] as $roh ) {
				$datum = self::parse_datum( $roh );
				if ( '' !== $datum ) {
					return $datum;
				}
			}
		}

		// 2. Erstes sonstiges Datum, aber nicht aus Zeilen über Fälligkeit,
		// Lieferung oder Leistungszeitraum.
		$zeilen = array();
		foreach ( preg_split( '/\R/u', $text ) as $zeile ) {
			if ( ! preg_match( '/f[äa]llig|zahlbar\s+bis|zahlungsziel|liefer|leistungs|zeitraum|g[üu]ltig\s+bis|bis\s+zum|due\s+date/iu', $zeile ) ) {
				$zeilen[] = $zeile;
			}
		}
		$rest = implode( "\n", $zeilen );

		$treffer = array();
		if ( preg_match_all( '/(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{2,4})|(\d{4})-(\d{2})-(\d{2})|\d{1,2}\.?\s*(?:Jan|Feb|M[aä]r|Apr|Mai|May|Jun|Jul|Aug|Sep|Okt|Oct|Nov|Dez|Dec)[a-zäé]*\.?\s*\d{4}/iu', $rest, $matches ) ) {
			$treffer = $matches[0];
		}
		foreach ( $treffer as $roh ) {
			$datum = self::parse_datum( $roh );
			if ( '' !== $datum ) {
				return $datum;
			}
		}

		return '';
	}

	/**
	 * Ein Datum in den Schreibweisen von Belegen lesen.
	 *
	 * @param string $roh 14.08.2026, 14.8.26, 2026-08-14 oder „14. August 2026“.
	 * @return string Y-m-d oder ''.
	 */
	public static function parse_datum( $roh ) {
		$roh = trim( (string) $roh );

		if ( preg_match( '/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{2,4})$/', $roh, $m ) ) {
			$d  = (int) $m[1];
			$mo = (int) $m[2];
			$y  = (int) $m[3];
			if ( strlen( $m[3] ) === 2 ) {
				$y += 2000;
			} elseif ( strlen( $m[3] ) !== 4 ) {
				return '';
			}
		} elseif ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $roh, $m ) ) {
			$y  = (int) $m[1];
			$mo = (int) $m[2];
			$d  = (int) $m[3];
		} elseif ( preg_match( '/^(\d{1,2})\.?\s*([A-Za-zäÄéÉ]+)\.?\s*(\d{4})$/u', $roh, $m ) ) {
			$monate = array(
				'jan' => 1, 'feb' => 2, 'mar' => 3, 'mär' => 3, 'apr' => 4, 'mai' => 5, 'may' => 5,
				'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10,
				'nov' => 11, 'dez' => 12, 'dec' => 12,
			);
			$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( mb_substr( $m[2], 0, 3 ) ) : strtolower( substr( $m[2], 0, 3 ) );
			if ( ! isset( $monate[ $key ] ) ) {
				return '';
			}
			$d  = (int) $m[1];
			$mo = $monate[ $key ];
			$y  = (int) $m[3];
		} else {
			return '';
		}

		if ( checkdate( $mo, $d, $y ) && $y >= 2020 && $y <= 2099 ) {
			return sprintf( '%d-%02d-%02d', $y, $mo, $d );
		}

		return '';
	}

	/**
	 * Händlernamen aus OCR-Text extrahieren.
	 *
	 * Heuristik: Erste nicht-leere Zeile, die kein reiner Zahlenwert,
	 * kein Datum und kein bekanntes Schlüsselwort ist.
	 *
	 * @param string $text OCR-Volltext.
	 * @return string Händlername oder ''.
	 */
	public static function extract_haendler( $text ) {
		// 1. Bekannter Händler: sicherer als jede Zeile zu raten.
		$bekannt = BelegRegeln::haendler_im_text( $text );
		if ( null !== $bekannt ) {
			return $bekannt['name'];
		}

		$lines      = explode( "\n", (string) $text );
		$skip_words = array(
			'RECHNUNG', 'QUITTUNG', 'KASSENBON', 'BELEG', 'SUMME',
			'TOTAL', 'GESAMT', 'DATUM', 'NR', 'MWST', 'UST',
			'NETTO', 'BRUTTO', 'EUR', 'STEUER', 'BETRAG',
			'SEITE', 'KUNDE', 'TEL', 'FAX', 'WWW', 'HTTP', 'E-MAIL', 'EMAIL',
			'IBAN', 'BIC', 'USTID', 'UST-ID', 'STEUERNUMMER', 'AMTSGERICHT',
			'BESTELL', 'LIEFER', 'ZAHLUNG', 'ANSCHRIFT', 'RECHNUNGSADRESSE',
			'INVOICE', 'ORDER', 'PAGE', 'DATE',
		);

		$kandidaten = array();
		foreach ( $lines as $nr => $line ) {
			$line = trim( $line );
			if ( mb_strlen( $line ) < 3 || mb_strlen( $line ) > 60 ) {
				continue;
			}
			// Reine Zahlenzeile überspringen.
			if ( preg_match( '/^[\d.,€\s%\-\/]+$/', $line ) ) {
				continue;
			}
			// Eigene Anschrift und Adresszeilen überspringen.
			if ( preg_match( '/lindenweg|meendermann|haster\s*haken/iu', $line ) ) {
				continue;
			}
			if ( ! preg_match( '/\b(?:GmbH|UG|AG|KG|OHG|GbR)\b/u', $line ) && preg_match( '/^\d{5}\s|\b(?:stra(?:ß|ss)e|str\.|weg|platz|allee)\s*\d|@|https?:|www\./iu', $line ) ) {
				continue;
			}
			// Schlüsselwort-Zeile überspringen.
			$upper      = mb_strtoupper( $line );
			$is_keyword = false;
			foreach ( $skip_words as $kw ) {
				if ( strpos( $upper, $kw ) === 0 ) {
					$is_keyword = true;
					break;
				}
			}
			if ( $is_keyword ) {
				continue;
			}
			// Zeile mit Datum überspringen.
			if ( preg_match( '/^\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}/', $line ) ) {
				continue;
			}
			// Nur Buchstaben zählen: „A4“ oder „12-3“ ist kein Name.
			if ( ! preg_match( '/\p{L}{3,}/u', $line ) ) {
				continue;
			}

			$kandidaten[] = array( $nr, $line );
		}

		if ( empty( $kandidaten ) ) {
			return '';
		}

		// 2. Eine Zeile mit Rechtsform (GmbH, UG, e.K. …) weit oben ist der Aussteller.
		foreach ( $kandidaten as $k ) {
			if ( $k[0] > 25 ) {
				break;
			}
			if ( preg_match( '/\b(?:GmbH|UG|AG|KG|OHG|GbR|e\.\s?K\.|e\.\s?Kfm\.|Ltd|Inc|B\.V\.|S\.A\.|SE|Co\.)(?:\b|\s|$)/u', $k[1] ) ) {
				// Absenderzeile „Firma · Straße · Ort“: nur der Name davor.
				$teile = preg_split( '/\s[·|•\-–]\s|\s*,\s*/u', $k[1] );

				return trim( $teile[0] );
			}
		}

		// 3. Erste brauchbare Zeile.
		return $kandidaten[0][1];
	}
}
