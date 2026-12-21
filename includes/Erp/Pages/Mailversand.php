<?php
/**
 * ERP-Seite „Shop-Mails“: über welches Postfach der Shop seine Mails sendet.
 *
 * Alle Mails über `wp_mail()` (Bestellmails, Passwort-Reset, Rechnungen, Kontaktformular …)
 * nutzen auf Wunsch den SMTP-Zugang eines ERP-Postfachs (siehe `Modules\Mailbox\ShopMail`).
 * Die Seite zeigt Auswahl, Verbindungstest, Testmail und die letzten Sendeergebnisse.
 * Recht: `verkauf.mailversand`.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Mailbox\MailCrypto;
use Lindenweg16\Modules\Mailbox\MailRepository;
use Lindenweg16\Modules\Mailbox\ShopMail;
use Lindenweg16\Modules\Mailbox\SmtpMailer;
use Lindenweg16\Modules\Newsletter\Config as NewsletterConfig;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Routen für die Seite.
 */
class Mailversand {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/mailversand',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'overview' ),
					'permission_callback' => $api->needs( array( 'verkauf.mailversand' ) ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'action' ),
					'permission_callback' => $api->needs( array( 'verkauf.mailversand' ) ),
				),
			)
		);
	}

	/**
	 * Antwort mit Meldung.
	 *
	 * @param bool   $ok      Erfolg.
	 * @param string $message Meldung.
	 * @param int    $status  HTTP-Status.
	 * @return WP_REST_Response
	 */
	protected static function reply( $ok, $message, $status = 200 ) {
		return new WP_REST_Response( array( 'ok' => $ok, 'message' => $message ), $status );
	}

	/**
	 * Einstellungen, Postfächer und letzte Ergebnisse.
	 *
	 * @return WP_REST_Response
	 */
	public static function overview() {
		$accounts = array();
		foreach ( MailRepository::all_accounts() as $a ) {
			$accounts[] = array(
				'id'       => (int) $a['id'],
				'label'    => (string) $a['label'],
				'email'    => (string) $a['email'],
				'smtp'     => (string) $a['smtp_host'] . ':' . (int) $a['smtp_port'],
				'active'   => ! empty( $a['active'] ),
				'readable' => ! empty( $a['active'] ) && null !== MailCrypto::decrypt( (string) $a['password_enc'] ),
			);
		}

		$s = ShopMail::settings();

		return new WP_REST_Response(
			array(
				'settings'       => $s,
				'usable'         => ShopMail::active(),
				'accounts'       => $accounts,
				'log'            => ShopMail::recent(),
				'wpmailsmtp'     => class_exists( '\WPMailSMTP\Core' ),
				'newsletter_smtp' => (bool) NewsletterConfig::get( 'global_smtp' ),
				'user_email'     => (string) wp_get_current_user()->user_email,
			)
		);
	}

	/**
	 * Speichern, Verbindung testen oder Testmail senden.
	 *
	 * @param WP_REST_Request $request Anfrage (aktion = speichern | testen | testmail).
	 * @return WP_REST_Response
	 */
	public static function action( WP_REST_Request $request ) {
		$in     = (array) $request->get_json_params();
		$aktion = isset( $in['aktion'] ) ? (string) $in['aktion'] : '';

		if ( 'speichern' === $aktion ) {
			$clean = ShopMail::clean( $in );
			if ( $clean['enabled'] && null === ShopMail::account( $clean['account_id'] ) ) {
				return self::reply( false, __( 'Bitte ein aktives Postfach wählen, dessen Passwort lesbar ist (Verkauf → Postfächer).', 'lindenweg16' ), 422 );
			}
			ShopMail::save( $clean );

			return self::reply( true, $clean['enabled']
				? __( 'Gespeichert. Alle Shop-Mails gehen jetzt über dieses Postfach.', 'lindenweg16' )
				: __( 'Gespeichert. Der ERP-Versand ist aus; es gilt der bisherige Weg.', 'lindenweg16' ) );
		}

		if ( 'testen' === $aktion ) {
			$a = ShopMail::account( isset( $in['account_id'] ) ? (int) $in['account_id'] : 0 );
			if ( null === $a ) {
				return self::reply( false, __( 'Kein nutzbares Postfach gewählt.', 'lindenweg16' ), 422 );
			}
			try {
				SmtpMailer::test( $a );
			} catch ( \Throwable $e ) {
				return self::reply( false, ShopMail::scrub( $e->getMessage(), $a['password'] ), 422 );
			}

			return self::reply( true, __( 'Verbindung und Anmeldung am Mailserver funktionieren.', 'lindenweg16' ) );
		}

		if ( 'testmail' === $aktion ) {
			$to = sanitize_email( isset( $in['to'] ) ? (string) $in['to'] : '' );
			if ( ! is_email( $to ) ) {
				return self::reply( false, __( 'Bitte eine gültige Empfängeradresse eintragen.', 'lindenweg16' ), 422 );
			}

			$error = '';
			$catch = static function ( $e ) use ( &$error ) {
				$error = is_wp_error( $e ) ? $e->get_error_message() : '';
			};
			add_action( 'wp_mail_failed', $catch );
			$sent = wp_mail(
				$to,
				__( 'Testmail aus dem Shop', 'lindenweg16' ),
				__( "Diese Mail zeigt, dass der Shop Mails senden kann.\n\nWenn du sie liest, funktioniert der Versand.", 'lindenweg16' )
			);
			remove_action( 'wp_mail_failed', $catch );

			if ( ! $sent ) {
				return self::reply( false, '' !== $error ? ShopMail::scrub( SmtpMailer::explain( $error ) ) : __( 'Die Mail wurde nicht gesendet.', 'lindenweg16' ), 422 );
			}

			$via = ShopMail::was_routed()
				? __( 'über das ERP-Postfach', 'lindenweg16' )
				: __( 'über den bisherigen Weg (ERP-Versand ist aus)', 'lindenweg16' );

			/* translators: 1: Empfänger, 2: Weg. */
			return self::reply( true, sprintf( __( 'Testmail an %1$s gesendet, %2$s. Prüfe den Eingang und den Spam-Ordner.', 'lindenweg16' ), $to, $via ) );
		}

		return self::reply( false, __( 'Unbekannte Aktion.', 'lindenweg16' ), 400 );
	}
}
