<?php
/**
 * Belegerkennung lernt pro Händler aus den Korrekturen im Belegformular.
 *
 * Beim Speichern eines Belegs, der aus einem Foto oder PDF vorausgefüllt wurde, merkt sich das ERP
 * je Händler: woran der Händler im Text zu erkennen ist (Name, USt-IdNr., Webadresse), welches
 * Stichwort vor Betrag, Datum und Rechnungsnummer steht und welches Konto gebucht wurde. Ab dem
 * zweiten Beleg desselben Händlers gelten diese Stichwörter vor den allgemeinen Regeln.
 * Der erkannte Text selbst wird nicht gespeichert.
 *
 * Die Funktionen für Text und Profile sind rein (ohne Datenbank), damit sie sich testen lassen.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Accounting;

use Lindenweg16\Erp\Pages\BuchBelege;

defined( 'ABSPATH' ) || exit;

class BelegLernen {

	/**
	 * Felder, für die ein Stichwort gelernt wird.
	 */
	const FELDER = array( 'betrag', 'datum', 'externe_nr' );

	/**
	 * Eigene und allgemeine Domains, die nichts über den Händler sagen.
	 */
	const DOMAINS_IGNORIEREN = array( 'lindenweg16.de', 'gmail.com', 'googlemail.com', 'web.de', 'gmx.de', 'gmx.net', 't-online.de', 'outlook.com', 'outlook.de', 'icloud.com', 'hotmail.com', 'yahoo.de', 'yahoo.com' );

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_beleg_lernen';
	}

	/* ------------------------------------------------------------------ */
	/* Reine Funktionen                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Nicht leere, gekürzte Zeilen des Textes.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	protected static function zeilen( $text ) {
		$zeilen = array();
		foreach ( preg_split( '/\R/u', (string) $text ) as $z ) {
			$z = trim( preg_replace( '/[ \t]+/u', ' ', $z ) );
			if ( '' !== $z ) {
				$zeilen[] = $z;
			}
		}

		return $zeilen;
	}

	/**
	 * Woran ein Händler im Text zu erkennen ist.
	 *
	 * @param string $text     Erkannter Text.
	 * @param string $haendler Händlername, wie ihn der Anwender gespeichert hat.
	 * @return string[] Kennungen wie `name:bambu lab`, `ust:DE123456789`, `web:example.de`.
	 */
	public static function kennungen( $text, $haendler ) {
		$text   = (string) $text;
		$kennen = array();

		$key = BuchBelege::haendler_key( $haendler );
		if ( mb_strlen( $key ) >= 3 ) {
			$kopf = BuchBelege::haendler_key( implode( ' ', array_slice( self::zeilen( $text ), 0, 15 ) ) );
			if ( false !== strpos( ' ' . $kopf . ' ', ' ' . $key . ' ' ) ) {
				$kennen[] = 'name:' . $key;
			}
		}

		if ( preg_match_all( '/\bDE\s?(\d{3})\s?(\d{3})\s?(\d{3})\b/', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $t ) {
				$kennen[] = 'ust:DE' . $t[1] . $t[2] . $t[3];
			}
		}

		if ( preg_match_all( '/\b((?:[a-z0-9][a-z0-9-]*\.)+(?:de|com|net|eu|org|shop|io|at|ch|nl|fr|it|es|pl|cz|co\.uk))\b/iu', $text, $m ) ) {
			foreach ( $m[1] as $domain ) {
				$domain = strtolower( preg_replace( '/^www\./i', '', $domain ) );
				if ( ! in_array( $domain, self::DOMAINS_IGNORIEREN, true ) ) {
					$kennen[] = 'web:' . $domain;
				}
			}
		}

		return array_slice( array_values( array_unique( $kennen ) ), 0, 12 );
	}

	/**
	 * Schreibweisen eines Wertes, wie sie auf Belegen vorkommen.
	 *
	 * @param string $feld Feld.
	 * @param string $wert Wert (Betrag 12.50, Datum Y-m-d, Nummer).
	 * @return string[]
	 */
	protected static function schreibweisen( $feld, $wert ) {
		$wert = (string) $wert;
		if ( 'betrag' === $feld ) {
			$f = (float) $wert;
			return array_values( array_unique( array(
				number_format( $f, 2, ',', '.' ),
				number_format( $f, 2, ',', '' ),
				number_format( $f, 2, '.', '' ),
				number_format( $f, 2, '.', ',' ),
			) ) );
		}
		if ( 'datum' === $feld ) {
			if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $wert, $m ) ) {
				return array();
			}
			return array_values( array_unique( array(
				$m[3] . '.' . $m[2] . '.' . $m[1],
				(int) $m[3] . '.' . (int) $m[2] . '.' . $m[1],
				$m[3] . '.' . $m[2] . '.' . substr( $m[1], 2 ),
				$m[3] . '/' . $m[2] . '/' . $m[1],
				$wert,
			) ) );
		}

		return '' === trim( $wert ) ? array() : array( trim( $wert ) );
	}

	/**
	 * Muster, das eine Schreibweise im Text findet, ohne Teil einer längeren Zahl zu sein.
	 *
	 * @param string $feld Feld.
	 * @param string $s    Schreibweise.
	 * @return string
	 */
	protected static function muster( $feld, $s ) {
		if ( 'betrag' === $feld ) {
			return '/(?<![\d.,])' . preg_quote( $s, '/' ) . '(?!\d)/u';
		}
		if ( 'datum' === $feld ) {
			return '/(?<!\d)' . preg_quote( $s, '/' ) . '(?!\d)/u';
		}

		return '/(?<![\p{L}\p{N}])' . preg_quote( $s, '/' ) . '(?![\p{L}\p{N}])/u';
	}

	/**
	 * Stichwort aus einer Zeile (Text vor dem Wert) oder null, wenn dort keines steht.
	 *
	 * @param string $text Text vor dem Wert.
	 * @return string|null
	 */
	protected static function stichwort( $text ) {
		$text = trim( preg_replace( '/[\s:#=€.\-–]+$/u', '', trim( (string) $text ) ) );
		$text = mb_strtolower( preg_replace( '/\s+/u', ' ', $text ) );
		if ( preg_match( '/^\p{L}[\p{L}\s.\/\-()]{2,39}$/u', $text ) ) {
			return $text;
		}

		return null;
	}

	/**
	 * Wo steht der Wert im Text, und welches Stichwort steht davor?
	 *
	 * @param string[] $zeilen Zeilen.
	 * @param string   $feld   Feld.
	 * @param string   $wert   Wert.
	 * @return array|null {label, lage (gleiche|folgende|''), zeile}
	 */
	protected static function fundstelle( array $zeilen, $feld, $wert ) {
		$treffer = array();
		foreach ( self::schreibweisen( $feld, $wert ) as $s ) {
			$muster = self::muster( $feld, $s );
			foreach ( $zeilen as $i => $zeile ) {
				if ( ! preg_match( $muster, $zeile, $m, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				$vor   = substr( $zeile, 0, $m[0][1] );
				$label = self::stichwort( $vor );
				$lage  = 'gleiche';
				if ( null === $label && '' === trim( $vor ) && $i > 0 ) {
					$label = self::stichwort( $zeilen[ $i - 1 ] );
					$lage  = 'folgende';
				}
				$treffer[ $i ] = array(
					'label' => null === $label ? '' : $label,
					'lage'  => null === $label ? '' : $lage,
					'zeile' => $i,
				);
			}
		}
		if ( ! $treffer ) {
			return null;
		}
		ksort( $treffer );
		$mit = array_values( array_filter( $treffer, static function ( $t ) {
			return '' !== $t['label'];
		} ) );
		$pool = $mit ? $mit : array_values( $treffer );

		// Die Summe steht unten, Datum und Nummer oben.
		return 'betrag' === $feld ? end( $pool ) : reset( $pool );
	}

	/**
	 * Profil aus einem Beleg lernen: was wurde gespeichert, und wo stand es im Text?
	 *
	 * @param string $text  Erkannter Text.
	 * @param array  $werte haendler, betrag (12.50), datum (Y-m-d), externe_nr, konto.
	 * @return array|null {haendler, konto, kennung[], felder{}} oder null ohne Händler.
	 */
	public static function profil_lernen( $text, array $werte ) {
		$haendler = isset( $werte['haendler'] ) ? trim( (string) $werte['haendler'] ) : '';
		if ( '' === $haendler || '' === BuchBelege::haendler_key( $haendler ) || '' === trim( (string) $text ) ) {
			return null;
		}

		$zeilen = self::zeilen( $text );
		$felder = array();
		foreach ( self::FELDER as $feld ) {
			$wert = isset( $werte[ $feld ] ) ? (string) $werte[ $feld ] : '';
			if ( '' === $wert ) {
				continue;
			}
			$stelle = self::fundstelle( $zeilen, $feld, $wert );
			if ( null !== $stelle ) {
				$felder[ $feld ] = $stelle;
			}
		}

		return array(
			'haendler' => $haendler,
			'konto'    => isset( $werte['konto'] ) ? (string) $werte['konto'] : '',
			'kennung'  => self::kennungen( $text, $haendler ),
			'felder'   => $felder,
		);
	}

	/**
	 * Neues Wissen in ein vorhandenes Profil einarbeiten.
	 *
	 * @param array|null $alt Gespeichertes Profil (mit anzahl) oder null.
	 * @param array      $neu Profil aus profil_lernen().
	 * @return array
	 */
	public static function zusammenfuehren( $alt, array $neu ) {
		if ( ! is_array( $alt ) ) {
			$neu['anzahl'] = 1;
			return $neu;
		}

		$felder = isset( $alt['felder'] ) && is_array( $alt['felder'] ) ? $alt['felder'] : array();
		foreach ( $neu['felder'] as $feld => $stelle ) {
			$felder[ $feld ] = $stelle;
		}
		$kennung = array_values( array_unique( array_merge( $neu['kennung'], isset( $alt['kennung'] ) ? (array) $alt['kennung'] : array() ) ) );

		return array(
			'haendler' => $neu['haendler'],
			'konto'    => '' !== $neu['konto'] ? $neu['konto'] : ( isset( $alt['konto'] ) ? (string) $alt['konto'] : '' ),
			'kennung'  => array_slice( $kennung, 0, 12 ),
			'felder'   => $felder,
			'anzahl'   => (int) ( isset( $alt['anzahl'] ) ? $alt['anzahl'] : 0 ) + 1,
		);
	}

	/**
	 * Gelerntes Profil zum Text finden.
	 *
	 * Eine Kennung zählt nur, wenn sie zu genau einem Händler gehört. Steht dieselbe Webadresse
	 * bei zwei Händlern, sagt sie nichts aus.
	 *
	 * @param array[] $profile Gespeicherte Profile.
	 * @param string  $text    Erkannter Text.
	 * @return array|null
	 */
	public static function finden( array $profile, $text ) {
		$haeufig = array();
		foreach ( $profile as $p ) {
			foreach ( array_unique( (array) ( isset( $p['kennung'] ) ? $p['kennung'] : array() ) ) as $k ) {
				$haeufig[ $k ] = ( isset( $haeufig[ $k ] ) ? $haeufig[ $k ] : 0 ) + 1;
			}
		}

		$beste = null;
		$punkt = 0;
		foreach ( $profile as $p ) {
			$score = 0;
			foreach ( (array) ( isset( $p['kennung'] ) ? $p['kennung'] : array() ) as $k ) {
				if ( 1 !== $haeufig[ $k ] ) {
					continue;
				}
				$art = substr( $k, 0, strpos( $k, ':' ) );
				if ( 'name' === $art ) {
					$gefunden = in_array( $k, self::kennungen( $text, substr( $k, 5 ) ), true );
				} else {
					$gefunden = in_array( $k, self::kennungen( $text, '' ), true );
				}
				if ( $gefunden ) {
					$score += 'web' === $art ? 1 : 3;
				}
			}
			$p_anzahl = isset( $p['anzahl'] ) ? (int) $p['anzahl'] : 0;
			if ( $score > 0 && ( $score > $punkt || ( $score === $punkt && null !== $beste && $p_anzahl > (int) $beste['anzahl'] ) ) ) {
				$beste = $p;
				$punkt = $score;
			}
		}

		return $beste;
	}

	/**
	 * Wert aus dem Rest einer Zeile lesen.
	 *
	 * @param string $feld Feld.
	 * @param string $rest Text hinter dem Stichwort.
	 * @return string Wert (Betrag 12.50, Datum Y-m-d, Nummer) oder ''.
	 */
	protected static function wert_lesen( $feld, $rest ) {
		$rest = (string) $rest;
		if ( 'betrag' === $feld ) {
			if ( preg_match( '/(\d{1,3}(?:[.\s]\d{3})*[.,]\d{2}|\d{1,6}[.,]\d{2})(?!\d)/u', $rest, $m ) ) {
				$b = BelegOcr::to_amount( $m[1] );
				return ( $b > 0 && $b < 1000000 ) ? number_format( $b, 2, '.', '' ) : '';
			}
			return '';
		}
		if ( 'datum' === $feld ) {
			if ( preg_match( '/(\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}|\d{4}-\d{2}-\d{2})/', $rest, $m ) ) {
				return BelegOcr::parse_datum( $m[1] );
			}
			return '';
		}
		if ( preg_match( '/^[\s:#.\-]*([A-Z0-9][A-Z0-9\/\-_.]{2,29})/iu', $rest, $m ) ) {
			return rtrim( $m[1], '.-/' );
		}

		return '';
	}

	/**
	 * Felder mit den gelernten Stichwörtern lesen.
	 *
	 * @param array  $profil Profil.
	 * @param string $text   Erkannter Text.
	 * @param string $heute  Heutiges Datum Y-m-d.
	 * @return array Nur die gefundenen Felder (haendler, konto, betrag, datum, externe_nr).
	 */
	public static function anwenden( array $profil, $text, $heute ) {
		$zeilen = self::zeilen( $text );
		$out    = array();

		if ( ! empty( $profil['haendler'] ) ) {
			$out['haendler'] = (string) $profil['haendler'];
		}
		if ( ! empty( $profil['konto'] ) ) {
			$out['konto'] = (string) $profil['konto'];
		}

		$felder = isset( $profil['felder'] ) && is_array( $profil['felder'] ) ? $profil['felder'] : array();
		foreach ( self::FELDER as $feld ) {
			if ( empty( $felder[ $feld ] ) ) {
				continue;
			}
			$st    = $felder[ $feld ];
			$label = isset( $st['label'] ) ? (string) $st['label'] : '';
			$lage  = isset( $st['lage'] ) ? (string) $st['lage'] : '';
			$wert  = '';

			if ( '' !== $label ) {
				$treffer = array();
				foreach ( $zeilen as $i => $zeile ) {
					$pos = mb_stripos( $zeile, $label );
					if ( false === $pos ) {
						continue;
					}
					if ( 'folgende' === $lage ) {
						$rest = isset( $zeilen[ $i + 1 ] ) ? $zeilen[ $i + 1 ] : '';
					} else {
						$rest = mb_substr( $zeile, $pos + mb_strlen( $label ) );
					}
					$gelesen = self::wert_lesen( $feld, $rest );
					if ( '' !== $gelesen ) {
						$treffer[] = $gelesen;
					}
				}
				if ( $treffer ) {
					$wert = 'betrag' === $feld ? end( $treffer ) : reset( $treffer );
				}
			} elseif ( 'betrag' !== $feld && isset( $st['zeile'] ) && isset( $zeilen[ (int) $st['zeile'] ] ) ) {
				// Ohne Stichwort bleibt nur die Zeile von oben; für den Betrag ist das zu unsicher.
				$wert = self::wert_lesen( $feld, $zeilen[ (int) $st['zeile'] ] );
			}

			if ( 'datum' === $feld && '' !== $wert && $wert > $heute ) {
				$wert = '';
			}
			if ( '' !== $wert ) {
				$out[ $feld ] = $wert;
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Datenbank                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Zeile der Tabelle als Profil.
	 *
	 * @param object $row Zeile.
	 * @return array
	 */
	protected static function profil_aus_zeile( $row ) {
		$kennung = json_decode( (string) $row->kennung, true );
		$felder  = json_decode( (string) $row->felder, true );

		return array(
			'id'       => (int) $row->id,
			'haendler' => (string) $row->haendler,
			'konto'    => (string) $row->konto,
			'kennung'  => is_array( $kennung ) ? $kennung : array(),
			'felder'   => is_array( $felder ) ? $felder : array(),
			'anzahl'   => (int) $row->anzahl,
		);
	}

	/**
	 * Ist eine Datenbank da (nicht in Tests ohne WordPress)?
	 *
	 * @return bool
	 */
	protected static function db_da() {
		global $wpdb;
		return isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_results' );
	}

	/**
	 * Alle gelernten Profile.
	 *
	 * @return array[] Leer ohne Datenbank oder wenn die Tabelle noch fehlt.
	 */
	public static function alle() {
		if ( ! self::db_da() ) {
			return array();
		}
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( "SELECT * FROM {$t} ORDER BY id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? array_map( array( __CLASS__, 'profil_aus_zeile' ), $rows ) : array();
	}

	/**
	 * Aus einem gespeicherten Beleg lernen.
	 *
	 * @param string $text  Erkannter Text aus dem Formular.
	 * @param array  $werte haendler, betrag, datum, externe_nr, konto – so, wie gespeichert.
	 * @return bool Ob etwas gespeichert wurde.
	 */
	public static function speichern( $text, array $werte ) {
		if ( ! self::db_da() ) {
			return false;
		}
		$neu = self::profil_lernen( $text, $werte );
		if ( null === $neu ) {
			return false;
		}

		global $wpdb;
		$t   = self::table();
		$key = BuchBelege::haendler_key( $neu['haendler'] );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE haendler_key = %s", $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$alt = $row ? self::profil_aus_zeile( $row ) : null;
		$neu = self::zusammenfuehren( $alt, $neu );

		$daten = array(
			'haendler'        => mb_substr( $neu['haendler'], 0, 255 ),
			'konto'           => $neu['konto'],
			'kennung'         => wp_json_encode( $neu['kennung'] ),
			'felder'          => wp_json_encode( $neu['felder'] ),
			'anzahl'          => $neu['anzahl'],
			'aktualisiert_am' => current_time( 'mysql', true ),
		);

		if ( $row ) {
			return false !== $wpdb->update( $t, $daten, array( 'id' => (int) $row->id ) );
		}
		$daten['haendler_key'] = mb_substr( $key, 0, 120 );

		return false !== $wpdb->insert( $t, $daten );
	}

	/**
	 * Gelernte Profile für die Anzeige im ERP.
	 *
	 * @return array[] {id, haendler, konto, anzahl, kennung[], stichwoerter{betrag,datum,externe_nr}}
	 */
	public static function anzeige() {
		$out = array();
		foreach ( self::alle() as $p ) {
			$sw = array();
			foreach ( self::FELDER as $feld ) {
				$sw[ $feld ] = isset( $p['felder'][ $feld ]['label'] ) ? (string) $p['felder'][ $feld ]['label'] : '';
			}
			$out[] = array(
				'id'          => $p['id'],
				'haendler'    => $p['haendler'],
				'konto'       => $p['konto'],
				'anzahl'      => $p['anzahl'],
				'kennung'     => $p['kennung'],
				'stichwoerter' => $sw,
			);
		}
		usort( $out, static function ( $a, $b ) {
			return strcasecmp( $a['haendler'], $b['haendler'] );
		} );

		return $out;
	}

	/**
	 * Ein gelerntes Profil löschen. Der Händler wird beim nächsten Beleg neu gelernt.
	 *
	 * @param int $id Profil.
	 * @return bool
	 */
	public static function loeschen( $id ) {
		if ( ! self::db_da() ) {
			return false;
		}
		global $wpdb;

		return (bool) $wpdb->delete( self::table(), array( 'id' => (int) $id ) );
	}
}
