<?php
/**
 * Reine Regeln des Kunden-Chats (ohne WordPress, daher testbar).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * Prüfungen und Einstellungen.
 */
class Rules {

	const MAX_TEXT      = 2000;
	const MAX_BAUSTEINE = 30;

	/**
	 * Vorgaben. Der Chat ist ab Werk aus.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'aktiv'       => false,
			'begruessung' => 'Hallo! Wie können wir dir helfen?',
			'abwesend'    => 'Wir sind gerade nicht da. Hinterlass deine E-Mail-Adresse, wir antworten dir per Mail.',
			'tage'        => array( 1, 2, 3, 4, 5 ),
			'von'         => '09:00',
			'bis'         => '18:00',
			'bausteine'   => array(),
			'bot'         => true,
			'themen'      => Bot::defaults(),
		);
	}

	/**
	 * Eingaben der Einstellungsseite auf gültige Werte bringen.
	 *
	 * @param array $in  Eingaben.
	 * @param array $alt Bisherige Werte.
	 * @return array
	 */
	public static function settings( array $in, array $alt ) {
		$out = array_merge( self::defaults(), $alt );
		if ( array_key_exists( 'aktiv', $in ) ) {
			$out['aktiv'] = (bool) $in['aktiv'];
		}
		if ( array_key_exists( 'bot', $in ) ) {
			$out['bot'] = (bool) $in['bot'];
		}
		if ( isset( $in['themen'] ) && is_array( $in['themen'] ) ) {
			$out['themen'] = Bot::clean( $in['themen'] );
		}
		foreach ( array( 'begruessung', 'abwesend' ) as $k ) {
			if ( isset( $in[ $k ] ) && '' !== trim( (string) $in[ $k ] ) ) {
				$out[ $k ] = self::cut( trim( (string) $in[ $k ] ), 300 );
			}
		}
		foreach ( array( 'von', 'bis' ) as $k ) {
			if ( isset( $in[ $k ] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $in[ $k ] ) ) {
				$out[ $k ] = (string) $in[ $k ];
			}
		}
		if ( isset( $in['tage'] ) && is_array( $in['tage'] ) ) {
			$tage = array_values( array_unique( array_filter( array_map( 'intval', $in['tage'] ), static function ( $t ) {
				return $t >= 1 && $t <= 7;
			} ) ) );
			sort( $tage );
			$out['tage'] = $tage;
		}
		if ( isset( $in['bausteine'] ) && is_array( $in['bausteine'] ) ) {
			$list = array();
			foreach ( $in['bausteine'] as $b ) {
				$b = self::cut( trim( (string) $b ), self::MAX_TEXT );
				if ( '' !== $b ) {
					$list[] = $b;
				}
			}
			$out['bausteine'] = array_slice( $list, 0, self::MAX_BAUSTEINE );
		}

		return $out;
	}

	/**
	 * Ist gerade Chat-Zeit?
	 *
	 * @param array  $s       Einstellungen.
	 * @param int    $wochentag 1 (Montag) bis 7.
	 * @param string $uhrzeit   'HH:MM'.
	 * @return bool
	 */
	public static function online( array $s, $wochentag, $uhrzeit ) {
		return in_array( (int) $wochentag, (array) $s['tage'], true ) && $uhrzeit >= $s['von'] && $uhrzeit < $s['bis'];
	}

	/**
	 * Nachricht säubern und kürzen.
	 *
	 * @param mixed $text Eingabe.
	 * @return string Leer, wenn nichts Sinnvolles drinsteht.
	 */
	public static function text( $text ) {
		if ( ! is_string( $text ) ) {
			return '';
		}
		$text = str_replace( "\r", '', $text );
		$text = trim( (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/', '', $text ) );

		return self::cut( $text, self::MAX_TEXT );
	}

	/**
	 * Zeichengenau kürzen.
	 *
	 * @param string $s   Text.
	 * @param int    $max Höchstlänge.
	 * @return string
	 */
	public static function cut( $s, $max ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
	}
}
