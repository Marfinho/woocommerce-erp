<?php
/**
 * Regeln des Kontaktformulars: Eingaben prüfen und Spam erkennen (ohne WordPress).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Kontakt;

defined( 'ABSPATH' ) || exit;

/**
 * Reine Regeln.
 */
class Rules {

	const MIN_MS      = 3000;
	const MAX_LINKS   = 2;
	const MIN_MESSAGE = 10;
	const MAX_MESSAGE = 5000;

	/**
	 * Zeilenumbrüche und Steuerzeichen aus einer einzeiligen Eingabe entfernen.
	 *
	 * @param mixed $value Eingabe.
	 * @return string
	 */
	public static function line( $value ) {
		return trim( preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', (string) $value ) );
	}

	/**
	 * Ob die Eingabe nach Spam aussieht (dann antwortet das Formular scheinbar mit Erfolg).
	 *
	 * @param array $in Rohdaten (website = Köder, ts = Ladezeit, tn = Absendezeit, in Millisekunden).
	 * @return bool
	 */
	public static function is_spam( array $in ) {
		if ( '' !== trim( (string) ( isset( $in['website'] ) ? $in['website'] : '' ) ) ) {
			return true;
		}

		$ts = isset( $in['ts'] ) ? (float) $in['ts'] : 0;
		$tn = isset( $in['tn'] ) ? (float) $in['tn'] : 0;
		if ( $ts <= 0 || $tn - $ts < self::MIN_MS ) {
			return true;
		}

		$text = (string) ( isset( $in['nachricht'] ) ? $in['nachricht'] : '' );

		return preg_match_all( '#https?://|www\.#i', $text ) > self::MAX_LINKS;
	}

	/**
	 * Eingaben prüfen und bereinigen.
	 *
	 * @param array $in Rohdaten (name, email, nachricht, einwilligung).
	 * @return array {clean: {name, email, nachricht}, errors: Feld => Meldung}
	 */
	public static function check( array $in ) {
		$name    = self::line( isset( $in['name'] ) ? $in['name'] : '' );
		$email   = self::line( isset( $in['email'] ) ? $in['email'] : '' );
		$message = str_replace( "\r\n", "\n", trim( (string) ( isset( $in['nachricht'] ) ? $in['nachricht'] : '' ) ) );
		$errors  = array();

		$len = static function ( $s ) {
			return function_exists( 'mb_strlen' ) ? mb_strlen( $s ) : strlen( $s );
		};

		if ( '' === $name || $len( $name ) > 100 ) {
			$errors['name'] = __( 'Bitte gib deinen Namen an.', 'lindenweg16' );
		}
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || $len( $email ) > 190 ) {
			$errors['email'] = __( 'Bitte gib eine gültige E-Mail-Adresse an.', 'lindenweg16' );
		}
		if ( $len( $message ) < self::MIN_MESSAGE ) {
			$errors['nachricht'] = __( 'Bitte schreib uns ein paar Worte mehr.', 'lindenweg16' );
		} elseif ( $len( $message ) > self::MAX_MESSAGE ) {
			$errors['nachricht'] = __( 'Die Nachricht ist zu lang (höchstens 5000 Zeichen).', 'lindenweg16' );
		}
		if ( empty( $in['einwilligung'] ) ) {
			$errors['einwilligung'] = __( 'Bitte stimme der Speicherung deiner Angaben zu.', 'lindenweg16' );
		}

		return array(
			'clean'  => array(
				'name'      => $name,
				'email'     => $email,
				'nachricht' => $message,
			),
			'errors' => $errors,
		);
	}
}
