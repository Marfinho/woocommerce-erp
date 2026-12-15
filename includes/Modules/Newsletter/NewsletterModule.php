<?php
/**
 * Modul Newsletter: Versand an bestätigte Abonnenten, ohne Zusatz-Plugin.
 *
 * - Rules.php        reine Regeln (UTM-Kennung, Links, Segmente, Abmelde-Token),
 * - Config.php       Absender, Rücklaufadresse, SMTP-Zugang, Paketgröße,
 * - Schema.php       Tabellen Sendungen und Warteschlange,
 * - Store.php        Datenbankzugriff und Abonnentenliste (führt das Theme per Double-Opt-in),
 * - Mailer.php       Versand über den eigenen SMTP-Zugang (PHPMailer von WordPress),
 * - Render.php       HTML der Mail mit Abmeldelink und UTM-Links,
 * - Sender.php       Versand in Paketen, alle 5 Minuten,
 * - Report.php       Umsatz je Sendung über utm_campaign,
 * - Admin/NewsletterPage.php  Seite Verkauf → Newsletter.
 *
 * Wer „Auch für alle anderen Mails nutzen“ einschaltet, leitet zusätzlich `wp_mail()` über
 * denselben SMTP-Zugang. Dann braucht der Shop kein WP Mail SMTP mehr.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Scheduler;
use Lindenweg16\Modules\Newsletter\Admin\NewsletterPage;

/**
 * Hooks des Moduls.
 */
class NewsletterModule {

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		add_action( Scheduler::HOOK_NEWSLETTER_TICK, array( Sender::class, 'tick' ) );
		add_action( 'phpmailer_init', array( __CLASS__, 'route_wp_mail' ), 5 );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'eraser' ) );

		if ( is_admin() ) {
			( new NewsletterPage() )->register();
		}
	}

	/**
	 * Alle Mails des Shops über den eigenen SMTP-Zugang senden (nur wenn eingeschaltet).
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer von wp_mail().
	 */
	public static function route_wp_mail( $phpmailer ) {
		if ( ! Config::get( 'global_smtp' ) || ! Config::has_smtp() ) {
			return;
		}

		$c = Config::all();
		Mailer::apply( $phpmailer, $c, Config::account() );

		// Nur die Standard-Absenderadresse von WordPress ersetzen; eigene Absender der Mails bleiben.
		if ( 0 === strpos( (string) $phpmailer->From, 'wordpress@' ) ) {
			$phpmailer->setFrom( $c['from_email'], $c['from_name'], false );
		}
	}

	/**
	 * DSGVO-Löschung: Adresse aus der Warteschlange entfernen.
	 *
	 * @param array $erasers Löscher.
	 * @return array
	 */
	public static function eraser( $erasers ) {
		$erasers['lw16-newsletter-queue'] = array(
			'eraser_friendly_name' => __( 'Newsletter-Versandprotokoll', 'lindenweg16' ),
			'callback'             => static function ( $email ) {
				global $wpdb;
				$n = $wpdb->delete( Store::queue_table(), array( 'email' => strtolower( (string) $email ) ) ); // phpcs:ignore WordPress.DB

				return array(
					'items_removed'  => (bool) $n,
					'items_retained' => false,
					'messages'       => array(),
					'done'           => true,
				);
			},
		);

		return $erasers;
	}
}
