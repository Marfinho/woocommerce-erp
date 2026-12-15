<?php
/**
 * ERP-Platz „Newsletter“: Sendungen, Neue Sendung, Empfänger, Auswertung, Einstellungen.
 *
 * Gleiche Regeln wie im Modul `Modules\Newsletter` (Store, Config, Sender, Report, Render);
 * hier stehen nur die Routen für die ERP-Seiten. Jede Seite hat ein eigenes Recht (`verkauf.newsletter` und `verkauf.newsletter.*`).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Newsletter\Config;
use Lindenweg16\Modules\Newsletter\Mailer;
use Lindenweg16\Modules\Newsletter\Render;
use Lindenweg16\Modules\Newsletter\Report;
use Lindenweg16\Modules\Newsletter\Rules;
use Lindenweg16\Modules\Newsletter\Sender;
use Lindenweg16\Modules\Newsletter\Store;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Newsletter in der ERP-Oberfläche.
 */
class Newsletter {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		$ns = RestApi::NAMESPACE_V1;

		// Jede Seite hat ihr eigenes Recht; die Routen verlangen das der Seite, zu der sie gehören.
		$routes = array(
			'/erp/newsletter/sendungen'     => array( 'verkauf.newsletter', array( 'GET' => 'sendungen', 'POST' => 'paket' ) ),
			'/erp/newsletter/sendung'       => array( 'verkauf.newsletter.neu', array( 'GET' => 'sendung', 'POST' => 'sendung_aktion' ) ),
			'/erp/newsletter/vorschau'      => array( 'verkauf.newsletter.neu', array( 'POST' => 'vorschau' ) ),
			'/erp/newsletter/empfaenger'    => array( 'verkauf.newsletter.empfaenger', array( 'GET' => 'empfaenger', 'POST' => 'empfaenger_aktion' ) ),
			'/erp/newsletter/auswertung'    => array( 'verkauf.newsletter.auswertung', array( 'GET' => 'auswertung' ) ),
			'/erp/newsletter/einstellungen' => array( 'verkauf.newsletter.einstellungen', array( 'GET' => 'einstellungen', 'POST' => 'einstellungen_speichern' ) ),
		);

		foreach ( $routes as $path => $def ) {
			$needs = $api->needs( array( $def[0] ) );
			$defs  = array();
			foreach ( $def[1] as $method => $fn ) {
				$defs[] = array(
					'methods'             => $method,
					'callback'            => array( __CLASS__, $fn ),
					'permission_callback' => $needs,
				);
			}
			register_rest_route( $ns, $path, $defs );
		}
	}

	/**
	 * Antwort mit Meldung.
	 *
	 * @param bool   $ok      Erfolg.
	 * @param string $message Meldung.
	 * @param array  $extra   Weitere Felder.
	 * @param int    $status  HTTP-Status.
	 * @return WP_REST_Response
	 */
	protected static function reply( $ok, $message, array $extra = array(), $status = 200 ) {
		return new WP_REST_Response( array_merge( array( 'ok' => $ok, 'message' => $message ), $extra ), $status );
	}

	/**
	 * Segment-Bezeichnungen.
	 *
	 * @return array
	 */
	protected static function segments() {
		return array(
			'alle'      => __( 'Alle Abonnenten', 'lindenweg16' ),
			'haendler'  => __( 'Händler (Adresse steht bei den B2B-Kontakten)', 'lindenweg16' ),
			'endkunden' => __( 'Endkunden (alle übrigen)', 'lindenweg16' ),
		);
	}

	/**
	 * Eine Sendung als Zeile für die Oberfläche.
	 *
	 * @param object $s Sendung.
	 * @return array
	 */
	protected static function row( $s ) {
		return array(
			'id'       => (int) $s->id,
			'betreff'  => (string) $s->betreff,
			'segment'  => (string) $s->segment,
			'status'   => (string) $s->status,
			'total'    => (int) $s->total,
			'sent'     => (int) $s->sent,
			'failed'   => (int) $s->failed,
			'campaign' => (string) $s->utm_campaign,
			'created'  => (string) $s->created_at,
			'started'  => (string) $s->started_at,
			'finished' => (string) $s->finished_at,
		);
	}

	/**
	 * Liste der Sendungen und Zahlen zur Liste.
	 *
	 * @return WP_REST_Response
	 */
	public static function sendungen() {
		$batch = Rules::clamp_batch( Config::get( 'batch' ) );
		$rows  = array();
		$open  = 0;

		foreach ( Store::all() as $s ) {
			$r = self::row( $s );
			if ( 'laeuft' === $s->status ) {
				$left      = max( 0, (int) $s->total - (int) $s->sent - (int) $s->failed );
				$r['left'] = $left;
				$r['pakete'] = Rules::packages_left( $left, $batch );
				++$open;
			}
			$rows[] = $r;
		}

		return new WP_REST_Response(
			array(
				'sendungen' => $rows,
				'laufend'   => $open,
				'batch'     => $batch,
				'smtp'      => Config::has_smtp(),
				'segmente'  => self::segments(),
			)
		);
	}

	/**
	 * Nächstes Paket sofort senden.
	 *
	 * @return WP_REST_Response
	 */
	public static function paket() {
		$r = Sender::tick();

		return self::reply(
			0 === (int) $r['fehler'],
			sprintf(
				/* translators: 1: gesendet, 2: Fehler. */
				__( 'Paket gesendet: %1$d Mails, %2$d Fehler.', 'lindenweg16' ),
				(int) $r['gesendet'],
				(int) $r['fehler']
			) . ( '' !== $r['meldung'] ? ' ' . $r['meldung'] : '' ),
			$r
		);
	}

	/**
	 * Ein Entwurf (oder leere Vorgabe).
	 *
	 * @param WP_REST_Request $request Anfrage (id).
	 * @return WP_REST_Response
	 */
	public static function sendung( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		$s  = $id ? Store::get( $id ) : null;

		$counts = array();
		foreach ( array_keys( self::segments() ) as $seg ) {
			$counts[ $seg ] = count( Store::recipients( $seg ) );
		}

		$me = wp_get_current_user();

		return new WP_REST_Response(
			array(
				'sendung'  => $s && 'entwurf' === $s->status ? array_merge( self::row( $s ), array( 'inhalt' => (string) $s->inhalt ) ) : null,
				'segmente' => self::segments(),
				'zahlen'   => $counts,
				'test_to'  => (string) $me->user_email,
				'batch'    => Rules::clamp_batch( Config::get( 'batch' ) ),
				'smtp'     => Config::has_smtp(),
			)
		);
	}

	/**
	 * Entwurf speichern, testen, starten oder löschen.
	 *
	 * @param WP_REST_Request $request Anfrage (aktion, id, betreff, inhalt, segment, test_to).
	 * @return WP_REST_Response
	 */
	public static function sendung_aktion( WP_REST_Request $request ) {
		$aktion = sanitize_key( (string) $request->get_param( 'aktion' ) );
		$id     = (int) $request->get_param( 'id' );

		if ( 'loeschen' === $aktion ) {
			Store::delete_draft( $id );
			return self::reply( true, __( 'Entwurf gelöscht.', 'lindenweg16' ) );
		}

		$subject = sanitize_text_field( (string) $request->get_param( 'betreff' ) );
		$text    = wp_kses_post( (string) $request->get_param( 'inhalt' ) );
		$seg     = Rules::clean_segment( $request->get_param( 'segment' ) );

		if ( '' === $subject || '' === trim( wp_strip_all_tags( $text ) ) ) {
			return self::reply( false, __( 'Betreff und Text dürfen nicht leer sein.', 'lindenweg16' ), array(), 422 );
		}

		$existing = $id ? Store::get( $id ) : null;
		if ( $existing && 'entwurf' !== $existing->status ) {
			return self::reply( false, __( 'Diese Sendung läuft oder ist beendet und lässt sich nicht mehr ändern.', 'lindenweg16' ), array(), 409 );
		}

		$id = Store::save_draft( $id, $subject, $text, $seg );

		if ( 'test' === $aktion ) {
			$to = sanitize_email( (string) $request->get_param( 'test_to' ) );
			if ( ! is_email( $to ) ) {
				return self::reply( false, __( 'Bitte eine gültige Adresse für den Testversand eintragen.', 'lindenweg16' ), array( 'id' => $id ), 422 );
			}
			try {
				$send = Store::get( $id );
				Mailer::send( Mailer::create(), $to, '[Test] ' . $send->betreff, Render::html( $send, null ) );
			} catch ( \Throwable $e ) {
				return self::reply( false, $e->getMessage(), array( 'id' => $id ), 422 );
			}
			return self::reply( true, __( 'Testmail gesendet.', 'lindenweg16' ), array( 'id' => $id ) );
		}

		if ( 'start' === $aktion ) {
			if ( ! Config::has_smtp() ) {
				return self::reply( false, __( 'Trage zuerst den Mailserver unter „Einstellungen“ ein.', 'lindenweg16' ), array( 'id' => $id ), 422 );
			}
			if ( 0 === count( Store::recipients( $seg ) ) ) {
				return self::reply( false, __( 'In diesem Segment gibt es keine bestätigten Abonnenten.', 'lindenweg16' ), array( 'id' => $id ), 422 );
			}
			$n = Store::start( Store::get( $id ) );
			return self::reply(
				true,
				sprintf(
					/* translators: %d: Zahl der Empfänger. */
					__( 'Versand gestartet an %d Empfänger. Das erste Paket geht innerhalb von 5 Minuten raus.', 'lindenweg16' ),
					$n
				),
				array( 'id' => $id )
			);
		}

		return self::reply( true, __( 'Entwurf gespeichert.', 'lindenweg16' ), array( 'id' => $id ) );
	}

	/**
	 * Vorschau der fertigen Mail (HTML).
	 *
	 * @param WP_REST_Request $request Anfrage (betreff, inhalt).
	 * @return WP_REST_Response
	 */
	public static function vorschau( WP_REST_Request $request ) {
		$send = (object) array(
			'id'           => 0,
			'betreff'      => sanitize_text_field( (string) $request->get_param( 'betreff' ) ),
			'inhalt'       => wp_kses_post( (string) $request->get_param( 'inhalt' ) ),
			'utm_campaign' => '',
		);

		return new WP_REST_Response( array( 'html' => Render::html( $send, null ) ) );
	}

	/**
	 * Abonnenten mit Segment und Datum der Bestätigung.
	 *
	 * @return WP_REST_Response
	 */
	public static function empfaenger() {
		$h    = array_flip( Store::haendler_emails() );
		$rows = array();

		foreach ( Store::subscribers() as $email => $confirmed ) {
			$rows[] = array(
				'email'     => $email,
				'confirmed' => (int) $confirmed,
				'segment'   => isset( $h[ $email ] ) ? 'haendler' : 'endkunden',
			);
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['confirmed'] <=> $a['confirmed'];
			}
		);

		$counts = array();
		foreach ( array_keys( self::segments() ) as $seg ) {
			$counts[ $seg ] = count( Store::recipients( $seg ) );
		}

		return new WP_REST_Response( array( 'empfaenger' => $rows, 'zahlen' => $counts ) );
	}

	/**
	 * Abonnent von Hand abmelden.
	 *
	 * @param WP_REST_Request $request Anfrage (aktion = abmelden, email).
	 * @return WP_REST_Response
	 */
	public static function empfaenger_aktion( WP_REST_Request $request ) {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );

		if ( 'abmelden' !== $request->get_param( 'aktion' ) || ! is_email( $email ) ) {
			return self::reply( false, __( 'Ungültige Anfrage.', 'lindenweg16' ), array(), 422 );
		}

		return Store::remove_subscriber( $email )
			? self::reply( true, __( 'Abgemeldet. Die Adresse bekommt nichts mehr.', 'lindenweg16' ) )
			: self::reply( false, __( 'Diese Adresse steht nicht auf der Liste.', 'lindenweg16' ), array(), 404 );
	}

	/**
	 * Zahlen je beendeter oder laufender Sendung.
	 *
	 * @return WP_REST_Response
	 */
	public static function auswertung() {
		$rows = array();

		foreach ( Store::all() as $s ) {
			if ( 'entwurf' === $s->status ) {
				continue;
			}
			$u = Report::umsatz( $s );
			$r = self::row( $s );

			$r['abgemeldet'] = (int) Store::unsubscribed_since( $s->id );
			$r['bestellungen'] = (int) $u['anzahl'];
			$r['umsatz']       = (float) $u['summe'];
			$r['je_100']       = $s->sent > 0 ? round( (float) $u['summe'] / (int) $s->sent * 100, 2 ) : 0.0;
			$rows[]            = $r;
		}

		return new WP_REST_Response( array( 'sendungen' => $rows, 'segmente' => self::segments() ) );
	}

	/**
	 * Einstellungen (ohne Passwort).
	 *
	 * @return WP_REST_Response
	 */
	public static function einstellungen() {
		$c = Config::all();

		$c['smtp_pass_gesetzt'] = '' !== (string) $c['smtp_pass'];
		unset( $c['smtp_pass'] );

		return new WP_REST_Response(
			array(
				'config'      => $c,
				'max_batch'   => Rules::MAX_BATCH,
				'wpmailsmtp'  => class_exists( '\WPMailSMTP\Core' ),
			)
		);
	}

	/**
	 * Einstellungen speichern oder die Verbindung testen.
	 *
	 * @param WP_REST_Request $request Anfrage (aktion = speichern | testen, Felder).
	 * @return WP_REST_Response
	 */
	public static function einstellungen_speichern( WP_REST_Request $request ) {
		if ( 'testen' === $request->get_param( 'aktion' ) ) {
			try {
				Mailer::test();
			} catch ( \Throwable $e ) {
				return self::reply( false, $e->getMessage(), array(), 422 );
			}
			return self::reply( true, __( 'Verbindung und Anmeldung beim Mailserver funktionieren.', 'lindenweg16' ) );
		}

		$errors = Config::save( (array) $request->get_json_params() );

		return $errors
			? self::reply( false, implode( ' ', $errors ), array(), 422 )
			: self::reply( true, __( 'Einstellungen gespeichert.', 'lindenweg16' ) );
	}
}
