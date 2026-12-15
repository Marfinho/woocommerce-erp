<?php
/**
 * Einstellungen des Newsletters: Absender, Rücklaufadresse, SMTP-Zugang, Paketgröße.
 *
 * Das SMTP-Passwort liegt verschlüsselt in der Option (siehe Mailbox\MailCrypto).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Settings;
use Lindenweg16\Modules\Mailbox\MailCrypto;

/**
 * Lesen und Speichern.
 */
class Config {

	const OPTION = 'lw16_newsletter_config';

	/**
	 * Vorgaben.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'from_name'   => (string) Settings::get( 'email_absender_name', get_bloginfo( 'name' ) ),
			'from_email'  => (string) Settings::get( 'firma_email', get_bloginfo( 'admin_email' ) ),
			'reply_to'    => '',
			'bounce'      => '',
			'smtp_host'   => '',
			'smtp_port'   => 587,
			'smtp_secure' => 'tls',
			'smtp_user'   => '',
			'smtp_pass'   => '',
			'batch'       => Rules::DEFAULT_BATCH,
			'global_smtp' => 0,
			'footer'      => trim(
				implode(
					"\n",
					array_filter(
						array(
							(string) Settings::get( 'firma_name', get_bloginfo( 'name' ) ),
							(string) Settings::get( 'firma_strasse', '' ),
							(string) Settings::get( 'firma_plz_ort', '' ),
						)
					)
				)
			),
		);
	}

	/**
	 * Alle Werte (gespeichert über Vorgaben gelegt).
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );

		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Ein Wert.
	 *
	 * @param string $key Schlüssel.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();

		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Ob ein SMTP-Zugang eingetragen ist.
	 *
	 * @return bool
	 */
	public static function has_smtp() {
		$c = self::all();

		return '' !== trim( (string) $c['smtp_host'] ) && '' !== (string) $c['smtp_user'] && '' !== (string) $c['smtp_pass'];
	}

	/**
	 * Zugangsdaten im Format, das PHPMailer-Aufbau braucht.
	 *
	 * @return array
	 */
	public static function account() {
		$c    = self::all();
		$pass = MailCrypto::decrypt( (string) $c['smtp_pass'] );

		return array(
			'smtp_host'   => (string) $c['smtp_host'],
			'smtp_port'   => (int) $c['smtp_port'],
			'smtp_secure' => (string) $c['smtp_secure'],
			'username'    => (string) $c['smtp_user'],
			'password'    => null === $pass ? '' : $pass,
			'email'       => (string) $c['from_email'],
			'from_name'   => (string) $c['from_name'],
		);
	}

	/**
	 * Eingaben prüfen und speichern.
	 *
	 * @param array $in Rohdaten (ohne Slashes).
	 * @return string[] Fehlermeldungen (leer = gespeichert).
	 */
	public static function save( array $in ) {
		$old    = self::all();
		$errors = array();

		$from = sanitize_email( isset( $in['from_email'] ) ? $in['from_email'] : '' );
		if ( ! is_email( $from ) ) {
			$errors[] = __( 'Bitte eine gültige Absenderadresse eintragen.', 'lindenweg16' );
		}

		$reply = sanitize_email( isset( $in['reply_to'] ) ? $in['reply_to'] : '' );
		if ( '' !== $reply && ! is_email( $reply ) ) {
			$errors[] = __( 'Die Antwortadresse ist keine gültige E-Mail-Adresse.', 'lindenweg16' );
		}

		$bounce = sanitize_email( isset( $in['bounce'] ) ? $in['bounce'] : '' );
		if ( '' !== $bounce && ! is_email( $bounce ) ) {
			$errors[] = __( 'Die Rücklaufadresse ist keine gültige E-Mail-Adresse.', 'lindenweg16' );
		}

		$secure = isset( $in['smtp_secure'] ) && in_array( $in['smtp_secure'], array( 'tls', 'ssl', 'none' ), true ) ? $in['smtp_secure'] : 'tls';
		$pass   = isset( $in['smtp_pass'] ) ? (string) $in['smtp_pass'] : '';
		$stored = $old['smtp_pass'];
		if ( '' !== $pass ) {
			$stored = MailCrypto::encrypt( $pass );
			if ( '' === $stored ) {
				$errors[] = __( 'Das Passwort lässt sich auf diesem Server nicht verschlüsselt speichern (libsodium fehlt).', 'lindenweg16' );
				$stored   = $old['smtp_pass'];
			}
		}

		if ( $errors ) {
			return $errors;
		}

		update_option(
			self::OPTION,
			array(
				'from_name'   => sanitize_text_field( isset( $in['from_name'] ) ? $in['from_name'] : '' ),
				'from_email'  => $from,
				'reply_to'    => $reply,
				'bounce'      => $bounce,
				'smtp_host'   => preg_replace( '/[^a-z0-9.\-]/i', '', isset( $in['smtp_host'] ) ? (string) $in['smtp_host'] : '' ),
				'smtp_port'   => max( 1, min( 65535, (int) ( isset( $in['smtp_port'] ) ? $in['smtp_port'] : 587 ) ) ),
				'smtp_secure' => $secure,
				'smtp_user'   => sanitize_text_field( isset( $in['smtp_user'] ) ? $in['smtp_user'] : '' ),
				'smtp_pass'   => $stored,
				'batch'       => Rules::clamp_batch( isset( $in['batch'] ) ? $in['batch'] : Rules::DEFAULT_BATCH ),
				'global_smtp' => empty( $in['global_smtp'] ) ? 0 : 1,
				'footer'      => sanitize_textarea_field( isset( $in['footer'] ) ? $in['footer'] : '' ),
			),
			false
		);

		return array();
	}
}
