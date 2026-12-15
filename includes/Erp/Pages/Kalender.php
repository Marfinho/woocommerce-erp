<?php
/**
 * ERP-Seite „Kalender“: To-dos, Wiedervorlagen und Druckplatten mit Wechselzeit.
 *
 * Die Regeln stehen in Erp\Todos, Erp\Duties und Erp\CalendarFeed. Diese
 * Klasse bringt nur die Routen und holt die Daten: To-dos (Option), Wiedervorlagen
 * (Kontakte), Wartungen der Geräte und den Plattenplan (PlateQueue, mit den
 * Wechsel-Zeitfenstern). Jede Person sieht ihre eigenen To-dos und die Termine
 * ihrer Bereiche (Standard-Zuständigkeiten). Der ICS-Feed fürs Handy ist je
 * Person per geheimem Link geschützt, nicht per Login, weil Kalender-Apps sich
 * nicht anmelden können.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\Access;
use Lindenweg16\Erp\CalendarFeed;
use Lindenweg16\Erp\Duties;
use Lindenweg16\Erp\PlateQueue;
use Lindenweg16\Erp\RestApi;
use Lindenweg16\Erp\RunRepository;
use Lindenweg16\Erp\Todos;
use Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository;
use Lindenweg16\Modules\Betrieb\ContactRepository;
use Lindenweg16\Modules\Betrieb\MaintenanceChecklist;
use Lindenweg16\Modules\Betrieb\MaintenanceRepository;
use Lindenweg16\Modules\Betrieb\PrinterRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Kalender.
 */
class Kalender {

	/**
	 * Personendatum mit dem geheimen Schlüssel des ICS-Links.
	 */
	const TOKEN_META = 'lw16_erp_calendar_token';

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		$ns    = RestApi::NAMESPACE_V1;
		$needs = $api->needs( array( 'fertigung.kalender' ) );

		register_rest_route( $ns, '/erp/kalender', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'overview' ), 'permission_callback' => $needs ) );
		register_rest_route( $ns, '/erp/kalender/heute', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'today' ), 'permission_callback' => $needs ) );
		register_rest_route( $ns, '/erp/kalender/todos', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'create' ), 'permission_callback' => $needs ) );
		register_rest_route( $ns, '/erp/kalender/todos/(?P<id>[a-z0-9]+)', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'update' ), 'permission_callback' => $needs ) );
		register_rest_route( $ns, '/erp/kalender/todos/(?P<id>[a-z0-9]+)/loeschen', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'delete' ), 'permission_callback' => $needs ) );
		register_rest_route( $ns, '/erp/kalender/zustaendigkeiten', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'save_duties' ), 'permission_callback' => $api->needs( array( 'fertigung.kalender', 'verwaltung.rechte' ) ) ) );
		register_rest_route( $ns, '/erp/kalender/link-erneuern', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'renew_link' ), 'permission_callback' => $needs ) );

		// Feed für Kalender-Apps: der geheime Schlüssel im Link ersetzt die Anmeldung.
		register_rest_route( $ns, '/erp/kalender.ics', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'feed' ), 'permission_callback' => '__return_true' ) );
	}

	/**
	 * Geheimer Schlüssel des Links einer Person; wird beim ersten Aufruf angelegt.
	 *
	 * @param int  $user_id Person.
	 * @param bool $renew   Neuen Schlüssel erzeugen.
	 * @return string
	 */
	protected static function token( $user_id, $renew = false ) {
		$token = (string) get_user_meta( $user_id, self::TOKEN_META, true );

		if ( $renew || strlen( $token ) < 32 ) {
			$token = bin2hex( random_bytes( 20 ) );
			update_user_meta( $user_id, self::TOKEN_META, $token );
		}

		return $token;
	}

	/**
	 * Adresse des ICS-Feeds mit Schlüssel einer Person.
	 *
	 * @param int $user_id Person.
	 * @return string
	 */
	protected static function feed_url( $user_id ) {
		return add_query_arg( 'key', self::token( $user_id ), rest_url( RestApi::NAMESPACE_V1 . '/erp/kalender.ics' ) );
	}

	/**
	 * Personen mit Zugang zum Kalender.
	 *
	 * @return array Liste aus id und name.
	 */
	protected static function people() {
		$out = array();

		foreach ( get_users( array( 'fields' => array( 'ID', 'display_name' ), 'orderby' => 'display_name' ) ) as $u ) {
			if ( Access::can( 'fertigung.kalender', (int) $u->ID ) ) {
				$out[] = array( 'id' => (int) $u->ID, 'name' => (string) $u->display_name );
			}
		}

		return $out;
	}

	/**
	 * Bereiche, denen eine Person fest zugeteilt werden kann.
	 *
	 * @return array Schlüssel => Beschriftung.
	 */
	protected static function areas() {
		$out = array();

		foreach ( (array) BambuPrinterRepository::all() as $p ) {
			if ( isset( $p->active ) && ! (int) $p->active ) {
				continue;
			}

			$out[ 'druck:' . (string) $p->printer_id ] = sprintf(
				/* translators: %s: Drucker. */
				__( 'Plattenwechsel an %s', 'lindenweg16' ),
				(string) $p->name
			);
		}

		foreach ( self::maintained_printers() as $p ) {
			$out[ 'wartung:' . (int) $p['id'] ] = sprintf(
				/* translators: %s: Gerät. */
				__( 'Wartung von %s', 'lindenweg16' ),
				self::printer_name( $p )
			);
		}

		$out['nachfassen'] = __( 'Nachfassen bei Kunden (Wiedervorlagen)', 'lindenweg16' );

		return $out;
	}

	/**
	 * Geräte, die gewartet werden (nicht defekt, nicht in Reserve).
	 *
	 * @return array
	 */
	protected static function maintained_printers() {
		return array_values(
			array_filter(
				(array) PrinterRepository::all(),
				static function ( $p ) {
					return in_array( (string) $p['status'], array( 'betrieb', 'wartung' ), true );
				}
			)
		);
	}

	/**
	 * Anzeigename eines Geräts.
	 *
	 * @param array $p Gerät.
	 * @return string
	 */
	protected static function printer_name( array $p ) {
		return trim( (string) $p['code'] . ' ' . (string) $p['model'] );
	}

	/**
	 * Zeilen der regelmäßigen Wartungen für CalendarFeed::from_maintenance().
	 *
	 * @return array
	 */
	protected static function maintenance_rows() {
		$rows   = array();
		$labels = MaintenanceChecklist::periodic();
		$spans  = array( 'woechentlich' => 7, 'monatlich' => 30, 'jaehrlich' => 365 );

		foreach ( self::maintained_printers() as $p ) {
			foreach ( $spans as $interval => $days ) {
				$last   = MaintenanceRepository::last( (int) $p['id'], $interval );
				$rows[] = array(
					'printer_id' => (int) $p['id'],
					'name'       => self::printer_name( $p ),
					'interval'   => $interval,
					'label'      => $labels[ $interval ],
					'last_on'    => $last ? (string) $last['performed_on'] : '',
					'days'       => $days,
				);
			}
		}

		return $rows;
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
	 * Alle Termine einer Person zwischen zwei Tagen.
	 *
	 * @param string $from    Erster Tag.
	 * @param string $to      Letzter Tag.
	 * @param int    $user_id Person.
	 * @return array
	 */
	protected static function events( $from, $to, $user_id ) {
		$tz    = wp_timezone();
		$duty  = Duties::all();
		$today = wp_date( 'Y-m-d', null, $tz );

		return CalendarFeed::in_range(
			CalendarFeed::for_user(
				array_merge(
					CalendarFeed::from_todos( Todos::all(), $tz ),
					CalendarFeed::from_follow_ups( ContactRepository::follow_ups_between( $from, $to ), Duties::users_for( $duty, 'nachfassen' ) ),
					CalendarFeed::from_maintenance( self::maintenance_rows(), $today, $duty ),
					CalendarFeed::from_plates( self::plate_rows(), $tz, $duty )
				),
				$user_id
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
		$me   = get_current_user_id();
		$from = Todos::date( (string) $request->get_param( 'von' ) );
		$to   = Todos::date( (string) $request->get_param( 'bis' ) );

		if ( '' === $from || '' === $to || $to < $from || ( strtotime( $to ) - strtotime( $from ) ) > 100 * DAY_IN_SECONDS ) {
			$from = wp_date( 'Y-m-01', null, $tz );
			$to   = wp_date( 'Y-m-t', null, $tz );
		}

		$people = self::people();
		$names  = array();

		foreach ( $people as $p ) {
			$names[ $p['id'] ] = $p['name'];
		}

		$open = array();
		$done = array();

		foreach ( Todos::sort( Todos::for_user( Todos::all(), $me ) ) as $t ) {
			$t['user_name'] = isset( $names[ $t['user'] ] ) ? $names[ $t['user'] ] : '';
			$t['mine']      = (int) $t['user'] === $me;

			if ( $t['done'] ) {
				$done[] = $t;
			} else {
				$open[] = $t;
			}
		}

		$can_assign = Access::can( 'verwaltung.rechte' );
		$duty       = Duties::all();
		$duties     = array();

		foreach ( self::areas() as $key => $label ) {
			$duties[] = array( 'key' => $key, 'label' => $label, 'user' => isset( $duty[ $key ] ) ? (int) $duty[ $key ] : 0 );
		}

		return new WP_REST_Response(
			array(
				'von'        => $from,
				'bis'        => $to,
				'heute'      => wp_date( 'Y-m-d', null, $tz ),
				'me'         => $me,
				'events'     => self::events( $from, $to, $me ),
				'todos'      => array_merge( $open, array_slice( $done, 0, 30 ) ),
				'people'     => $people,
				'duties'     => $duties,
				'can_assign' => $can_assign,
				'feed'       => self::feed_url( $me ),
			)
		);
	}

	/**
	 * Kurzfassung für die Startseite der angemeldeten Person.
	 *
	 * @return WP_REST_Response
	 */
	public static function today() {
		$tz    = wp_timezone();
		$today = wp_date( 'Y-m-d', null, $tz );
		$from  = wp_date( 'Y-m-d', time() - 30 * DAY_IN_SECONDS, $tz );
		$to    = wp_date( 'Y-m-d', time() + 14 * DAY_IN_SECONDS, $tz );

		return new WP_REST_Response( CalendarFeed::summary( self::events( $from, $to, get_current_user_id() ), time(), $today ) );
	}

	/**
	 * Standard-Zuständigkeiten speichern.
	 *
	 * @param WP_REST_Request $request Anfrage (zustaendig: Bereich => Person).
	 * @return WP_REST_Response
	 */
	public static function save_duties( WP_REST_Request $request ) {
		$ids = array_column( self::people(), 'id' );
		$map = Duties::clean( $request->get_param( 'zustaendig' ), array_keys( self::areas() ), $ids );

		update_option( Duties::OPTION, $map, false );

		return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'Zuständigkeiten gespeichert.', 'lindenweg16' ) ) );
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
	 * Zuständige Person aus der Anfrage: leer = man selbst; nur Personen mit Kalender-Zugang.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @param int             $me      Angemeldete Person.
	 * @return int|null Person oder null, wenn sie keinen Zugang hat.
	 */
	protected static function assignee( WP_REST_Request $request, $me ) {
		$wanted = (int) $request->get_param( 'user' );

		if ( $wanted <= 0 || $wanted === $me ) {
			return $me;
		}

		return in_array( $wanted, array_column( self::people(), 'id' ), true ) ? $wanted : null;
	}

	/**
	 * To-do anlegen, auf Wunsch einer anderen Person zugeteilt.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function create( WP_REST_Request $request ) {
		$me    = get_current_user_id();
		$clean = Todos::clean_input( self::input( $request ) );

		if ( '' !== $clean['error'] ) {
			return self::fail( $clean['error'] );
		}

		$user = self::assignee( $request, $me );

		if ( null === $user ) {
			return self::fail( __( 'Diese Person hat keinen Zugang zum Kalender.', 'lindenweg16' ) );
		}

		$fields         = $clean['fields'];
		$fields['user'] = $user;
		$fields['by']   = $me;

		Todos::save( Todos::add( Todos::all(), $fields, Todos::new_id(), time() ) );

		return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'To-do gespeichert.', 'lindenweg16' ) ) );
	}

	/**
	 * Das To-do einer Anfrage, wenn die Person es anfassen darf.
	 *
	 * @param array  $list Liste.
	 * @param string $id   Kennung.
	 * @param int    $me   Angemeldete Person.
	 * @return array|null
	 */
	protected static function own( array $list, $id, $me ) {
		foreach ( $list as $t ) {
			if ( (string) $t['id'] === (string) $id ) {
				return Todos::may_touch( $t, $me ) ? $t : null;
			}
		}

		return null;
	}

	/**
	 * To-do ändern, neu zuteilen oder abhaken (Feld „erledigt“ = 1 oder 0).
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function update( WP_REST_Request $request ) {
		$id   = (string) $request['id'];
		$me   = get_current_user_id();
		$list = Todos::all();

		if ( null === self::own( $list, $id, $me ) ) {
			return self::fail( __( 'Dieses To-do gibt es nicht oder es gehört einer anderen Person. Lade die Seite neu.', 'lindenweg16' ), 404 );
		}

		if ( null !== $request->get_param( 'erledigt' ) && null === $request->get_param( 'title' ) ) {
			$new = Todos::mark( $list, $id, (bool) (int) $request->get_param( 'erledigt' ), time() );
		} else {
			$clean = Todos::clean_input( self::input( $request ) );

			if ( '' !== $clean['error'] ) {
				return self::fail( $clean['error'] );
			}

			$user = self::assignee( $request, $me );

			if ( null === $user ) {
				return self::fail( __( 'Diese Person hat keinen Zugang zum Kalender.', 'lindenweg16' ) );
			}

			$fields         = $clean['fields'];
			$fields['user'] = $user;
			$new            = Todos::change( $list, $id, $fields );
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
		$list = Todos::all();

		if ( null === self::own( $list, (string) $request['id'], get_current_user_id() ) ) {
			return self::fail( __( 'Dieses To-do gibt es nicht oder es gehört einer anderen Person. Lade die Seite neu.', 'lindenweg16' ), 404 );
		}

		Todos::save( (array) Todos::remove( $list, (string) $request['id'] ) );

		return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'To-do gelöscht.', 'lindenweg16' ) ) );
	}

	/**
	 * Neuen Schlüssel für den eigenen Link erzeugen. Der alte Link geht dann nicht mehr.
	 *
	 * @return WP_REST_Response
	 */
	public static function renew_link() {
		$me = get_current_user_id();
		self::token( $me, true );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'feed'    => self::feed_url( $me ),
				'message' => __( 'Neuer Link erzeugt. Der alte Link funktioniert nicht mehr.', 'lindenweg16' ),
			)
		);
	}

	/**
	 * Person zu einem Linkschlüssel finden.
	 *
	 * @param string $key Schlüssel aus dem Link.
	 * @return int Person oder 0.
	 */
	protected static function user_for_key( $key ) {
		if ( strlen( $key ) < 32 ) {
			return 0;
		}

		$ids = get_users( array( 'meta_key' => self::TOKEN_META, 'meta_value' => $key, 'number' => 1, 'fields' => 'ID' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery

		if ( ! $ids || ! hash_equals( (string) get_user_meta( (int) $ids[0], self::TOKEN_META, true ), $key ) ) {
			return 0;
		}

		// Wem der Zugang entzogen wurde, dessen Link liefert nichts mehr.
		return Access::can( 'fertigung.kalender', (int) $ids[0] ) ? (int) $ids[0] : 0;
	}

	/**
	 * ICS-Feed einer Person: To-dos, Wartungen, Wiedervorlagen und Druckplatten der nächsten 90 Tage.
	 *
	 * @param WP_REST_Request $request Anfrage (key).
	 * @return WP_REST_Response
	 */
	public static function feed( WP_REST_Request $request ) {
		$user = self::user_for_key( (string) $request->get_param( 'key' ) );

		if ( $user <= 0 ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => __( 'Der Link stimmt nicht. Hole den aktuellen Link im ERP unter Kalender.', 'lindenweg16' ) ), 403 );
		}

		$tz   = wp_timezone();
		$from = wp_date( 'Y-m-d', time() - 14 * DAY_IN_SECONDS, $tz );
		$to   = wp_date( 'Y-m-d', time() + 90 * DAY_IN_SECONDS, $tz );
		$body = CalendarFeed::ics( self::events( $from, $to, $user ), 'Lindenweg16', time() );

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
