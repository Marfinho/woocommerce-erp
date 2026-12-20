<?php
/**
 * Modul Lager-Hub: Schnittstelle zum Lager im Heimnetz.
 *
 * Die Echtzeitlogik (Platzvergabe, LEDs, Waage, Picken) läuft auf dem Hub.
 * Er baut jede Verbindung selbst auf; das ERP antwortet nur. Dieses Modul
 * ist deshalb so gebaut, dass der Shop nichts davon merkt:
 *
 * - REST-Routen und ihre Klassen laden nur bei Anfragen unter
 *   /wp-json/lw16/v1/lager/;
 * - Backend-Teile nur auf Bestellseiten und beim Formularversand;
 * - im Frontend nur drei Zuhörer, die bei einem Seitenaufruf nie feuern:
 *   Statuswechsel einer Bestellung, Bestandsbuchung, Stammdatenänderung.
 *   Sie laden ihre Klassen erst beim Feuern und lesen erst dann die
 *   Einstellungen (eine Option mit autoload = no);
 * - kein Cron, keine Assets im Shop; der Action Scheduler nur für den
 *   einmaligen Aufkleberdruck einer neu entstandenen Pickliste (Aufkleber);
 *
 * Abschaltbar unter ERP → Lager → Lager-Hub; ausgeschaltet antwortet die
 * Schnittstelle mit 503, und es entstehen keine Picklisten.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Lazy;
use Lindenweg16\Core\Log;

/**
 * Meldet die Teile des Moduls an.
 */
class LagerModule {

	/**
	 * Pfad der Schnittstelle.
	 */
	const REST_PFAD = '/lw16/v1/lager/';

	/**
	 * Status, bei denen eine Liste storniert wird.
	 */
	const STORNO = array( 'cancelled', 'refunded', 'failed' );

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		// Feuern nur bei Statuswechsel bzw. Bearbeitung einer Bestellung.
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'status_geaendert' ), 30, 3 );
		add_action( 'woocommerce_saved_order_items', array( __CLASS__, 'positionen_gespeichert' ), 30, 1 );

		// Karton-Aufkleber einer neuen Pickliste – läuft im Hintergrund (Action Scheduler).
		add_action( 'lw16_lager_aufkleber', array( Aufkleber::class, 'auto' ), 10, 1 );

		// Änderungsmarken für GET artikel – nur ein Array-Eintrag je Ereignis.
		add_action( 'lw16_betrieb_stock_booked', array( Artikel::class, 'merke' ), 10, 1 );
		add_action( 'lw16_betrieb_audit', array( Artikel::class, 'bei_audit' ), 10, 4 );

		if ( self::ist_lager_rest() ) {
			Lazy::rest( RestApi::class );
		}

		if ( is_admin() && Einstellungen::aktiv() && self::admin_gebraucht() ) {
			Lazy::instance( Admin\OrderBox::class )->register();
		}
	}

	/**
	 * Läuft gerade eine Anfrage an die Lager-Schnittstelle?
	 *
	 * Früh entschieden aus der Adresse, damit bei allen anderen REST-
	 * Aufrufen (Kasse, Warenkorb, ERP) nicht einmal die Klasse lädt.
	 *
	 * @param string|null $uri   Adresse (Test), sonst REQUEST_URI.
	 * @param string|null $route rest_route-Parameter (Test), sonst $_GET.
	 * @return bool
	 */
	public static function ist_lager_rest( $uri = null, $route = null ) {
		if ( null === $uri ) {
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		if ( null === $route ) {
			$route = isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ? (string) $_GET['rest_route'] : ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		}

		return false !== strpos( $uri, '/wp-json' . self::REST_PFAD )
			|| false !== strpos( rawurldecode( $uri ), 'rest_route=' . self::REST_PFAD )
			|| 0 === strpos( $route, self::REST_PFAD );
	}

	/**
	 * Braucht dieser Backend-Aufruf die Bestell-Teile?
	 *
	 * @return bool
	 */
	protected static function admin_gebraucht() {
		$now = Lazy::pagenow();

		if ( in_array( $now, array( 'post.php', 'admin-post.php' ), true ) ) {
			return true;
		}
		if ( 'edit.php' === $now ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return isset( $_GET['post_type'] ) && 'shop_order' === $_GET['post_type'];
		}

		return 'admin.php' === $now && 'wc-orders' === Lazy::current_page();
	}

	/**
	 * Statuswechsel: Liste anlegen bzw. stornieren.
	 *
	 * Fehler werden protokolliert, aber nie weitergereicht – eine Pickliste
	 * darf keine Bestellung und keinen Zahlungsrückruf scheitern lassen.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $from     Alter Status.
	 * @param string $to       Neuer Status.
	 */
	public static function status_geaendert( $order_id, $from, $to ) {
		try {
			if ( ! Einstellungen::aktiv() ) {
				return;
			}

			if ( in_array( (string) $to, (array) Einstellungen::get( 'ausloeser' ), true ) ) {
				$vorher = Picklisten::fuer_bestellung( (int) $order_id );
				$liste  = Picklisten::sicherstellen( (int) $order_id );

				// Nur eine neu entstandene Liste bekommt automatisch Aufkleber.
				if ( ! $vorher && $liste ) {
					Aufkleber::einplanen( $liste );
				}
			} elseif ( in_array( (string) $to, self::STORNO, true ) ) {
				Picklisten::bei_aenderung( (int) $order_id, 'storniert' );
			}
		} catch ( \Throwable $e ) {
			Log::error( 'lager', 'Lager-Hub: Pickliste zu Bestellung #' . (int) $order_id . ' fehlgeschlagen: ' . $e->getMessage(), array( 'order_id' => (int) $order_id ) );
		}
	}

	/**
	 * Positionen einer Bestellung wurden im Backend geändert.
	 *
	 * @param int $order_id Bestellung.
	 */
	public static function positionen_gespeichert( $order_id ) {
		try {
			if ( ! Einstellungen::aktiv() ) {
				return;
			}

			Picklisten::bei_aenderung( (int) $order_id, 'geaendert' );
		} catch ( \Throwable $e ) {
			Log::error( 'lager', 'Lager-Hub: Neuberechnung zu Bestellung #' . (int) $order_id . ' fehlgeschlagen: ' . $e->getMessage(), array( 'order_id' => (int) $order_id ) );
		}
	}
}
