<?php
/**
 * Reine Regeln des Redaktionsplans (ohne WordPress-Datenbank testbar).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Redaktion;

defined( 'ABSPATH' ) || exit;

/**
 * Arten, Grenzen und Zustandswechsel.
 */
class Rules {

	const MAX_HASHTAGS = 5;
	const MAX_TEXT     = 2200;
	const MAX_KARUSSEL = 10;

	// Liegt ein Termin länger zurück (z. B. Shop war nicht erreichbar),
	// wird nicht mehr von selbst veröffentlicht.
	const VERPASST_NACH = 86400;

	/**
	 * Arten mit Anzeigename.
	 *
	 * @return array
	 */
	public static function arten() {
		return array(
			'reel'      => __( 'Reel', 'lindenweg16' ),
			'foto'      => __( 'Fotobeitrag', 'lindenweg16' ),
			'karussell' => __( 'Karussell', 'lindenweg16' ),
			'story'     => __( 'Story', 'lindenweg16' ),
		);
	}

	/**
	 * Medien-IDs aus Eingabe: nur positive Zahlen, ohne Doppelte.
	 *
	 * @param mixed $input Liste oder „1,2,3“.
	 * @return int[]
	 */
	public static function medien_ids( $input ) {
		if ( ! is_array( $input ) ) {
			$input = explode( ',', (string) $input );
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $input ), function ( $id ) {
			return $id > 0;
		} ) ) );
	}

	/**
	 * Prüft, ob ein Beitrag freigegeben werden darf.
	 *
	 * @param string   $art    Art.
	 * @param string   $text   Bildunterschrift.
	 * @param string[] $typen  MIME-Typen der Medien in Reihenfolge; '' = Datei fehlt.
	 * @param int      $termin Unix-Zeit, 0 = keiner.
	 * @param int      $jetzt  Unix-Zeit.
	 * @return string[] Fehlermeldungen, leer = in Ordnung.
	 */
	public static function pruefen( $art, $text, array $typen, $termin, $jetzt ) {
		$fehler = array();

		if ( ! isset( self::arten()[ $art ] ) ) {
			return array( __( 'Unbekannte Art.', 'lindenweg16' ) );
		}

		if ( ! $typen ) {
			$fehler[] = __( 'Lade eine Datei hoch.', 'lindenweg16' );
		} else {
			foreach ( $typen as $typ ) {
				$bild  = 'image/jpeg' === $typ;
				$video = in_array( $typ, array( 'video/mp4', 'video/quicktime' ), true );
				if ( 'reel' === $art && ! $video ) {
					$fehler[] = __( 'Ein Reel braucht ein Video (MP4 oder MOV).', 'lindenweg16' );
				} elseif ( 'foto' === $art && ! $bild ) {
					$fehler[] = __( 'Ein Fotobeitrag braucht ein Bild im Format JPEG.', 'lindenweg16' );
				} elseif ( ! $bild && ! $video ) {
					$fehler[] = __( 'Erlaubt sind JPEG, MP4 und MOV.', 'lindenweg16' );
				}
				if ( $fehler ) {
					break;
				}
			}

			$anzahl = count( $typen );
			if ( 'karussell' === $art && ( $anzahl < 2 || $anzahl > self::MAX_KARUSSEL ) ) {
				$fehler[] = __( 'Ein Karussell braucht 2 bis 10 Dateien.', 'lindenweg16' );
			} elseif ( 'karussell' !== $art && $anzahl > 1 ) {
				$fehler[] = __( 'Diese Art nimmt nur 1 Datei.', 'lindenweg16' );
			}
		}

		if ( mb_strlen( $text ) > self::MAX_TEXT ) {
			$fehler[] = __( 'Der Text ist länger als 2.200 Zeichen.', 'lindenweg16' );
		}
		if ( preg_match_all( '/#[\p{L}\p{N}_]+/u', $text ) > self::MAX_HASHTAGS ) {
			$fehler[] = __( 'Höchstens 5 Hashtags.', 'lindenweg16' );
		}

		if ( $termin <= 0 ) {
			$fehler[] = __( 'Wähle einen Termin.', 'lindenweg16' );
		} elseif ( $termin < $jetzt - self::VERPASST_NACH ) {
			$fehler[] = __( 'Der Termin liegt mehr als 1 Tag zurück.', 'lindenweg16' );
		}

		return $fehler;
	}

	/**
	 * Eingabe „JJJJ-MM-TTTHH:MM“ in der Zeitzone des Shops zu UTC.
	 *
	 * @param string        $lokal Eingabe.
	 * @param \DateTimeZone $zone  Zeitzone.
	 * @return string|null „JJJJ-MM-TT HH:MM:SS“ in UTC.
	 */
	public static function termin_utc( $lokal, \DateTimeZone $zone ) {
		$lokal = str_replace( ' ', 'T', substr( trim( (string) $lokal ), 0, 16 ) );
		$d     = \DateTime::createFromFormat( '!Y-m-d\TH:i', $lokal, $zone );

		if ( ! $d || $d->format( 'Y-m-d\TH:i' ) !== $lokal ) {
			return null;
		}

		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Was der Zeitplan mit einem freigegebenen oder laufenden Beitrag tut.
	 *
	 * @param string $status Status.
	 * @param int    $termin Unix-Zeit.
	 * @param int    $jetzt  Unix-Zeit.
	 * @return string 'start', 'pruefen', 'verpasst' oder ''.
	 */
	public static function schritt( $status, $termin, $jetzt ) {
		if ( $termin <= 0 || $termin > $jetzt ) {
			return '';
		}
		if ( 'freigegeben' === $status ) {
			return $termin < $jetzt - self::VERPASST_NACH ? 'verpasst' : 'start';
		}

		return 'laeuft' === $status ? 'pruefen' : '';
	}
}
