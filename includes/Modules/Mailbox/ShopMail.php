<?php
/**
 * Versand aller Shop-Mails (`wp_mail()`) über ein ERP-Postfach.
 *
 * Bestellmails, Passwort-Reset, Rechnungen, Mahnungen, Kontaktformular und alle anderen Mails
 * des Shops laufen über `wp_mail()`. Ist der ERP-Versand eingeschaltet, setzt dieses Modul die
 * SMTP-Zugangsdaten des gewählten ERP-Postfachs (Verkauf → Postfächer) auf den PHPMailer.
 * Das Passwort liegt nur dort, nicht doppelt. WP Mail SMTP ist dann nicht mehr nötig.
 *
 * Außerdem führt das Modul eine kurze Liste der letzten Sendeergebnisse (gesendet, fehlgeschlagen).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Mailbox;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks, Einstellungen und Sendeprotokoll.
 */
class ShopMail {

	const OPTION     = 'lw16_shopmail';
	const LOG_OPTION = 'lw16_shopmail_log';
	const MAX_LOG    = 50;

	/**
	 * Ob die letzte Mail über den ERP-Versand ging (für den Testversand).
	 *
	 * @var bool
	 */
	protected static $routed = false;

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		// Spät, damit der ERP-Versand vor WP Mail SMTP und dem Newsletter-Schalter gewinnt.
		// Die Rücklaufadresse der Newsletter-Anmeldung (PHP_INT_MAX) bleibt danach wirksam.
		add_action( 'phpmailer_init', array( __CLASS__, 'route' ), 1000 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'on_failed' ), 10, 1 );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'on_succeeded' ), 10, 1 );
	}

	/* ====================================================================
	 * Reine Regeln
	 * ================================================================== */

	/**
	 * Eingaben bereinigen.
	 *
	 * @param array $in Rohdaten.
	 * @return array {enabled: bool, account_id: int}
	 */
	public static function clean( array $in ) {
		return array(
			'enabled'    => ! empty( $in['enabled'] ),
			'account_id' => isset( $in['account_id'] ) ? max( 0, (int) $in['account_id'] ) : 0,
		);
	}

	/**
	 * Eintrag an die Liste hängen und auf die letzten Einträge kürzen (neueste zuerst).
	 *
	 * @param array $log   Bisherige Liste.
	 * @param array $entry Neuer Eintrag.
	 * @param int   $max   Höchstzahl.
	 * @return array
	 */
	public static function push( array $log, array $entry, $max = self::MAX_LOG ) {
		array_unshift( $log, $entry );

		return array_slice( $log, 0, max( 1, (int) $max ) );
	}

	/**
	 * Passwort und lange Texte aus einer Fehlermeldung entfernen.
	 *
	 * @param string $text   Meldung.
	 * @param string $secret Passwort.
	 * @return string
	 */
	public static function scrub( $text, $secret = '' ) {
		$text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );
		if ( '' !== (string) $secret ) {
			$text = str_replace( (string) $secret, '***', $text );
		}

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 300 ) : substr( $text, 0, 300 );
	}

	/**
	 * Empfänger aus den Mail-Daten als kurzer Text.
	 *
	 * @param mixed $to Adresse oder Liste.
	 * @return string
	 */
	public static function recipients( $to ) {
		$list = is_array( $to ) ? $to : array( $to );
		$list = array_filter( array_map( 'strval', $list ) );

		return implode( ', ', array_slice( $list, 0, 3 ) );
	}

	/* ====================================================================
	 * Einstellungen und Zugang
	 * ================================================================== */

	/**
	 * Gespeicherte Einstellungen.
	 *
	 * @return array {enabled: bool, account_id: int}
	 */
	public static function settings() {
		$saved = get_option( self::OPTION, array() );

		return self::clean( is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Einstellungen speichern.
	 *
	 * @param array $in Rohdaten.
	 */
	public static function save( array $in ) {
		update_option( self::OPTION, self::clean( $in ), false );
	}

	/**
	 * SMTP-Zugang des gewählten Postfachs im Format von SmtpMailer.
	 *
	 * @param int $account_id Postfach (0 = das in den Einstellungen gewählte).
	 * @return array|null Null, wenn Postfach fehlt, aus ist oder das Passwort nicht lesbar ist.
	 */
	public static function account( $account_id = 0 ) {
		$id = $account_id ? (int) $account_id : self::settings()['account_id'];
		if ( $id < 1 ) {
			return null;
		}

		$row = MailRepository::get_account( $id );
		if ( ! $row || empty( $row['active'] ) || '' === (string) $row['smtp_host'] ) {
			return null;
		}

		$pass = MailCrypto::decrypt( (string) $row['password_enc'] );
		if ( null === $pass || '' === $pass ) {
			return null;
		}

		return array(
			'smtp_host'   => (string) $row['smtp_host'],
			'smtp_port'   => (int) $row['smtp_port'],
			'smtp_secure' => (string) $row['smtp_secure'],
			'username'    => '' !== (string) $row['username'] ? (string) $row['username'] : (string) $row['email'],
			'password'    => $pass,
			'email'       => (string) $row['email'],
			'from_name'   => '' !== (string) $row['from_name'] ? (string) $row['from_name'] : (string) get_bloginfo( 'name' ),
		);
	}

	/**
	 * Ob der ERP-Versand eingeschaltet und das Postfach nutzbar ist.
	 *
	 * @return bool
	 */
	public static function active() {
		$s = self::settings();

		return $s['enabled'] && null !== self::account( $s['account_id'] );
	}

	/**
	 * Ob die letzte Mail über den ERP-Versand ging.
	 *
	 * @return bool
	 */
	public static function was_routed() {
		return self::$routed;
	}

	/**
	 * Zugang auf den PHPMailer von wp_mail() anwenden.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer.
	 */
	public static function route( $phpmailer ) {
		self::$routed = false;

		$s = self::settings();
		if ( ! $s['enabled'] ) {
			return;
		}

		$a = self::account( $s['account_id'] );
		if ( null === $a ) {
			// Ohne lesbares Postfach bleibt der bisherige Weg (kein Ausfall); der Fehler steht auf der Seite.
			self::log( false, '', '', __( 'ERP-Versand ist eingeschaltet, aber das Postfach fehlt, ist aus oder sein Passwort ist nicht lesbar. Die Mail ging über den bisherigen Weg.', 'lindenweg16' ) );
			return;
		}

		$phpmailer->isSMTP();
		$phpmailer->Host        = $a['smtp_host'];
		$phpmailer->Port        = $a['smtp_port'];
		$phpmailer->SMTPAuth    = true;
		$phpmailer->Username    = $a['username'];
		$phpmailer->Password    = $a['password'];
		$phpmailer->CharSet     = 'UTF-8';
		$phpmailer->Timeout     = 25;
		$phpmailer->SMTPDebug   = 0;
		$phpmailer->SMTPAutoTLS = false;
		$phpmailer->SMTPOptions = array();

		if ( 'ssl' === $a['smtp_secure'] ) {
			$phpmailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
		} elseif ( 'tls' === $a['smtp_secure'] ) {
			$phpmailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
		} else {
			$phpmailer->SMTPSecure = '';
		}

		// Rücklaufadresse = Postfach (IONOS lehnt fremde Absender im Umschlag ab).
		$phpmailer->Sender = $a['email'];

		// Nur die Standard-Absenderadresse von WordPress ersetzen; eigene Absender (Reply-To usw.) bleiben.
		if ( 0 === strpos( (string) $phpmailer->From, 'wordpress@' ) ) {
			$phpmailer->setFrom( $a['email'], $a['from_name'], false );
		}

		self::$routed = true;
	}

	/* ====================================================================
	 * Sendeprotokoll
	 * ================================================================== */

	/**
	 * Eintrag speichern.
	 *
	 * @param bool   $ok      Gesendet?
	 * @param string $to      Empfänger.
	 * @param string $subject Betreff.
	 * @param string $message Fehlertext.
	 */
	protected static function log( $ok, $to, $subject, $message = '' ) {
		$log = get_option( self::LOG_OPTION, array() );
		$log = self::push(
			is_array( $log ) ? $log : array(),
			array(
				'time'    => current_time( 'mysql' ),
				'ok'      => (bool) $ok,
				'route'   => self::$routed ? 'erp' : 'other',
				'to'      => self::scrub( $to ),
				'subject' => self::scrub( $subject ),
				'message' => self::scrub( $message ),
			)
		);
		update_option( self::LOG_OPTION, $log, false );
	}

	/**
	 * Letzte Sendeergebnisse (neueste zuerst).
	 *
	 * @return array
	 */
	public static function recent() {
		$log = get_option( self::LOG_OPTION, array() );

		return is_array( $log ) ? $log : array();
	}

	/**
	 * Mail fehlgeschlagen.
	 *
	 * @param \WP_Error $error Fehler von wp_mail().
	 */
	public static function on_failed( $error ) {
		$data = is_wp_error( $error ) ? (array) $error->get_error_data() : array();
		$msg  = is_wp_error( $error ) ? SmtpMailer::explain( $error->get_error_message() ) : '';
		self::log(
			false,
			self::recipients( isset( $data['to'] ) ? $data['to'] : '' ),
			isset( $data['subject'] ) ? (string) $data['subject'] : '',
			$msg
		);
	}

	/**
	 * Mail gesendet (an den Mailserver übergeben).
	 *
	 * @param array $data Mail-Daten von wp_mail().
	 */
	public static function on_succeeded( $data ) {
		$data = (array) $data;
		self::log( true, self::recipients( isset( $data['to'] ) ? $data['to'] : '' ), isset( $data['subject'] ) ? (string) $data['subject'] : '' );
	}
}
