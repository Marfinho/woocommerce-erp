<?php
/**
 * ERP-Seite „Kalender“: To-dos, Wiedervorlagen und Druckplatten mit Wechselzeit.
 *
 * Die Regeln stehen in Erp\Todos und Erp\CalendarFeed. Diese Klasse bringt
 * nur die Routen und holt die Daten: eigene To-dos (Option), Wiedervorlagen
 * (Kontakte) und den Plattenplan (PlateQueue, mit Svens Wechsel-Zeitfenstern).
 * Der ICS-Feed fürs Handy ist per geheimem Link geschützt, nicht per Login,
 * weil Kalender-Apps sich nicht anmelden können.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\CalendarFeed;
use Lindenweg16\Erp\PlateQueue;
use Lindenweg16\Erp\RestApi;
use Lindenweg16\Erp\RunRepository;
use Lindenweg16\Erp\Todos;
use Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository;
use Lindenweg16\Modules\Betrieb\ContactRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Kalender.
 */
class Kalender {

	/**
	 * Option mit dem geheimen Schlüssel des ICS-Links.
	 */
	const TOKEN_OPTION = 'lw16_erp_calendar_token';

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		$ns    = RestApi::NAMESPACE_V1;
		$needs = $api->needs( array( 'fertigung.kalender' ) );

		register_rest_route( $ns, '/erp/kalender', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'overview' ), 'permission_callback' => $needs ) );
		register_rest_route( $ns, '/erp/kalender/todos', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'create' ), 'permission_callback' => $needs ) );
		register_rest_route( $ns, '/erp/kalender/todos/(?P<id>[a-z0-9]+)', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'update' ), 'permission_callback' => $needs ) );
		register_rest_route( $ns, '/erp/kalender/todos/(?P<id>[a-z0-9]+)/loeschen', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'delete' ), 'permission_callback' => $needs ) );
		register_rest_route( $ns, '/erp/kalender/link-erneuern', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'renew_link' ), 'permission_callback' => $needs ) );

		// Feed für Kalender-Apps: der geheime Schlüssel im Link ersetzt die Anmeldung.
		register_rest_route( $ns, '/erp/kalender.ics', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'feed' ), 'permission_callback' => '__return_true' ) );
	}

	/**
	 * Geheimer Schlüssel des Links; wird beim ersten Aufruf angelegt.
	 *
	 * @param bool $renew Neuen Schlüssel erzeugen.
	 * @return string
	 */
	protected static function token( $renew = false ) {
		$token = (string) get_option( self::TOKEN_OPTION, '' );

		if ( $renew || strlen( $token ) < 32 ) {
			$token = bin2hex( random_bytes( 20 ) );
			update_option( self::TOKEN_OPTION, $token, false );
		}

		return $token;
	}

	/**
	 * Adresse des ICS-Feeds mit Schlüssel.
	 *
	 * @return string
	 */
	protected static function feed_url() {
		return add_query_arg( 'key', self::token(), rest_url( RestApi::NAMESPACE_V1 . '/erp/kalender.ics' ) );
	}

	/**
	 * Geplante Platten als Zeilen für CalendarFeed::from_plates().
	 *
	 * @return array
	 */
	protected static function plate_rows() {
		$rows = array();

		foreach ( (array) BambuPrinterRepository::all() as $printer ) {
			if ( isset( $printer->active ) && ! (int) $printer->active ) {
				continue;
			}

			try {
				$plan = PlateQueue::schedule( (string) $printer->printer_id );
			} catch ( \Throwable $e ) {
				continue;
			}

			foreach ( (array) $plan['rows'] as $row ) {
				$run   = ! empty( $row['run_id'] ) ? RunRepository::find( (int) $row['run_id'] ) : null;
				$label = $run && '' !== (string) $run['batch'] ? (string) $run['batch'] : ( ! empty( $row['run_id'] ) ? 'Platte ' . (int) $row['run_id'] : 'Job ' . (int) $row['id'] );

				$rows[] = array(
					'run_id'       => (int) $row['run_id'],
					'label'        => $label,
					'printer'      => (string) $printer->printer_id,
					'printer_name' => (string) $printer->name,
					'start'        => (int) $row['start'],
					'end'          => (int) $row['end'],
					'swap'         => (int) $row['swap'],
				);
			}
		}

		return $rows;
	}

	/**
	 * Alle Termine, die der Kalender kennt, zwischen zwei Tagen.
	 *
	 * @param string $from Erster Tag.
	 * @param string $to   Letzter Tag.
	 * @return array
	 */
	protected static function events( $from, $to ) {
		$tz = wp_timezone();

		return CalendarFeed::in_range(
			array_merge(
				CalendarFeed::from_todos( Todos::all(), $tz ),
				CalendarFeed::from_follow_ups( ContactRepository::follow_ups_between( $from, $to ) ),
				CalendarFeed::from_plates( self::plate_rows(), $tz )
			),
			$from,
			$to
		);
	}

	/**
	 * Übersicht für einen Zeitraum.
	 *
	 * @param WP_REST_Request $request Anfrage (von, bis).
	 * @return WP_REST_Response
	 */
	public static function overview( WP_REST_Request $request ) {
		$tz   = wp_timezone();
		$from = Todos::date( (string) $request->get_param( 'von' ) );
		$to   = Todos::date( (string) $request->get_param( 'bis' ) );

		if ( '' === $from || '' === $to || $to < $from || ( strtotime( $to ) - strtotime( $from ) ) > 100 * DAY_IN_SECONDS ) {
			$from = wp_date( 'Y-m-01', null, $tz );
			$to   = wp_date( 'Y-m-t', null, $tz );
		}

		$todos = Todos::sort( Todos::all() );
		$open  = array();
		$done  = array();

		foreach ( $todos as $t ) {
			if ( $t['done'] ) {
				$done[] = $t;
			} else {
				$open[] = $t;
			}
		}

		return new WP_REST_Response(
			array(
				'von'    => $from,
				'bis'    => $to,
				'heute'  => wp_date( 'Y-m-d', null, $tz ),
				'events' => self::events( $from, $to ),
				'todos'  => array_merge( $open, array_slice( $done, 0, 30 ) ),
				'feed'   => self::feed_url(),
			)
		);
	}

	/**
	 * Eingaben aus der Anfrage.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return array
	 */
	protected static function input( WP_REST_Request $request ) {
		$in = array();

		foreach ( array( 'title', 'note', 'due', 'time' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$in[ $key ] = (string) $request->get_param( $key );
			}
		}

		return $in;
	}

	/**
	 * Fehlerantwort mit lesbarem Text.
	 *
	 * @param string $message Text.
	 * @param int    $status  HTTP-Status.
	 * @return WP_REST_Response
	 */
	protected static function fail( $message, $status = 422 ) {
		return new WP_REST_Response( array( 'ok' => false, 'message' => $message ), $status );
	}

	/**
	 * To-do anlegen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function create( WP_REST_Request $request ) {
		$clean = Todos::clean_input( self::input( $request ) );

		if ( '' !== $clean['error'] ) {
			return self::fail( $clean['error'] );
		}

		Todos::save( Todos::add( Todos::all(), $clean['fields'], Todos::new_id(), time() ) );

		return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'To-do gespeichert.', 'lindenweg16' ) ) );
	}

	/**
	 * To-do ändern oder abhaken (Feld „erledigt“ = 1 oder 0).
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function update( WP_REST_Request $request ) {
		$id   = (string) $request['id'];
		$list = Todos::all();

		if ( null !== $request->get_param( 'erledigt' ) && null === $request->get_param( 'title' ) ) {
			$new = Todos::mark( $list, $id, (bool) (int) $request->get_param( 'erledigt' ), time() );
		} else {
			$clean = Todos::clean_input( self::input( $request ) );

			if ( '' !== $clean['error'] ) {
				return self::fail( $clean['error'] );
			}

			$new = Todos::change( $list, $id, $clean['fields'] );
		}

		if ( null === $new ) {
			return self::fail( __( 'Dieses To-do gibt es nicht mehr. Lade die Seite neu.', 'lindenweg16' ), 404 );
		}

		Todos::save( $new );

		return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'To-do gespeichert.', 'lindenweg16' ) ) );
	}

	/**
	 * To-do löschen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function delete( WP_REST_Request $request ) {
		$new = Todos::remove( Todos::all(), (string) $request['id'] );

		if ( null === $new ) {
			return self::fail( __( 'Dieses To-do gibt es nicht mehr. Lade die Seite neu.', 'lindenweg16' ), 404 );
		}

		Todos::save( $new );

		return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'To-do gelöscht.', 'lindenweg16' ) ) );
	}

	/**
	 * Neuen Schlüssel für den Link erzeugen. Der alte Link geht dann nicht mehr.
	 *
	 * @return WP_REST_Response
	 */
	public static function renew_link() {
		self::token( true );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'feed'    => self::feed_url(),
				'message' => __( 'Neuer Link erzeugt. Der alte Link funktioniert nicht mehr.', 'lindenweg16' ),
			)
		);
	}

	/**
	 * ICS-Feed: To-dos, Wiedervorlagen und Druckplatten der nächsten 90 Tage.
	 *
	 * @param WP_REST_Request $request Anfrage (key).
	 * @return WP_REST_Response
	 */
	public static function feed( WP_REST_Request $request ) {
		$given = (string) $request->get_param( 'key' );

		if ( '' === $given || ! hash_equals( self::token(), $given ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => __( 'Der Link stimmt nicht. Hole den aktuellen Link im ERP unter Kalender.', 'lindenweg16' ) ), 403 );
		}

		$tz   = wp_timezone();
		$from = wp_date( 'Y-m-d', time() - 14 * DAY_IN_SECONDS, $tz );
		$to   = wp_date( 'Y-m-d', time() + 90 * DAY_IN_SECONDS, $tz );
		$body = CalendarFeed::ics( self::events( $from, $to ), 'Lindenweg16', time() );

		// Die Antwort ist eine Datei, kein JSON: Körper selbst ausgeben.
		add_filter(
			'rest_pre_serve_request',
			static function ( $served, $result ) use ( $body ) {
				if ( $result instanceof \WP_HTTP_Response && 'lw16-ics' === ( $result->get_headers()['X-LW16-Feed'] ?? '' ) ) {
					echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ICS-Text, maskiert in CalendarFeed::ics().

					return true;
				}

				return $served;
			},
			10,
			2
		);

		return new WP_REST_Response(
			null,
			200,
			array(
				'X-LW16-Feed'         => 'lw16-ics',
				'Content-Type'        => 'text/calendar; charset=utf-8',
				'Content-Disposition' => 'inline; filename="lindenweg16.ics"',
				'Cache-Control'       => 'private, max-age=300',
			)
		);
	}
}
