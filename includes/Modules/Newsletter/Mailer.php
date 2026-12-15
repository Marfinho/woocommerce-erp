<?php
/**
 * Versand über den eigenen SMTP-Zugang des Plugins (kein WP Mail SMTP nötig).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Mailbox\SmtpMailer;

/**
 * Baut PHPMailer aus den Newsletter-Einstellungen.
 */
class Mailer {

	/**
	 * Konfigurierter PHPMailer.
	 *
	 * @param bool $keep_alive Verbindung für mehrere Mails offen halten.
	 * @return \PHPMailer\PHPMailer\PHPMailer
	 * @throws \RuntimeException Ohne SMTP-Zugang.
	 */
	public static function create( $keep_alive = false ) {
		if ( ! Config::has_smtp() ) {
			throw new \RuntimeException( __( 'Kein SMTP-Zugang eingetragen (Verkauf → Newsletter → Einstellungen).', 'lindenweg16' ) );
		}

		SmtpMailer::load();
		$c = Config::all();
		$a = Config::account();

		$m = new \PHPMailer\PHPMailer\PHPMailer( true );
		self::apply( $m, $c, $a );
		$m->SMTPKeepAlive = (bool) $keep_alive;

		return $m;
	}

	/**
	 * SMTP-Werte, Absender und Rücklaufadresse auf ein PHPMailer-Objekt anwenden.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $m PHPMailer.
	 * @param array                          $c Einstellungen.
	 * @param array                          $a Zugangsdaten.
	 */
	public static function apply( $m, array $c, array $a ) {
		$m->isSMTP();
		$m->Host        = $a['smtp_host'];
		$m->Port        = $a['smtp_port'];
		$m->SMTPAuth    = true;
		$m->Username    = $a['username'];
		$m->Password    = $a['password'];
		$m->CharSet     = 'UTF-8';
		$m->Timeout     = 25;
		$m->SMTPDebug   = 0;
		$m->SMTPAutoTLS = false;

		if ( 'ssl' === $a['smtp_secure'] ) {
			$m->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
		} elseif ( 'tls' === $a['smtp_secure'] ) {
			$m->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
		} else {
			$m->SMTPSecure = '';
		}

		// Rücklaufadresse (Return-Path): dorthin gehen Fehlermeldungen unzustellbarer Mails.
		$m->Sender = '' !== $c['bounce'] ? $c['bounce'] : $c['from_email'];
	}

	/**
	 * Verbindung und Anmeldung prüfen.
	 *
	 * @throws \RuntimeException Mit lesbarer Meldung.
	 */
	public static function test() {
		if ( ! Config::has_smtp() ) {
			throw new \RuntimeException( __( 'Bitte zuerst Server, Benutzer und Passwort eintragen und speichern.', 'lindenweg16' ) );
		}
		SmtpMailer::test( Config::account() );
	}

	/**
	 * Eine Mail senden.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $m       Aus create().
	 * @param string                         $to      Empfänger.
	 * @param string                         $subject Betreff.
	 * @param string                         $html    HTML.
	 * @param string                         $unsub   Abmeldelink (leer bei Testmails).
	 * @throws \RuntimeException Bei Fehlern.
	 */
	public static function send( $m, $to, $subject, $html, $unsub = '' ) {
		$c = Config::all();

		try {
			$m->clearAddresses();
			$m->clearReplyTos();
			$m->clearCustomHeaders();
			$m->setFrom( $c['from_email'], $c['from_name'], false );
			if ( '' !== $c['reply_to'] ) {
				$m->addReplyTo( $c['reply_to'] );
			}
			$m->addAddress( $to );
			$m->Subject = $subject;
			$m->isHTML( true );
			$m->Body    = $html;
			$m->AltBody = Rules::plain_text( $html );

			if ( '' !== $unsub ) {
				$m->addCustomHeader( 'List-Unsubscribe', '<' . $unsub . '>' );
				$m->addCustomHeader( 'List-Unsubscribe-Post', 'List-Unsubscribe=One-Click' );
				$m->addCustomHeader( 'Precedence', 'bulk' );
			}

			$m->send();
		} catch ( \PHPMailer\PHPMailer\Exception $e ) {
			throw new \RuntimeException( $e->getMessage(), 0, $e );
		}
	}
}
