<?php
/**
 * Einstellungen, Rolle und Zugang des Lager-Hubs.
 *
 * Eine einzige Option mit autoload = no: Sie wird nur gelesen, wenn das
 * Modul wirklich etwas tut (REST-Aufruf des Hubs, Statuswechsel einer
 * Bestellung, ERP-Seite) – nie bei einem Seitenaufruf im Shop.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager;

defined( 'ABSPATH' ) || exit;

/**
 * Lesen und Schreiben der Einstellungen; Rolle und Benutzer des Hubs.
 */
class Einstellungen {

	/**
	 * Option mit allen Einstellungen (autoload = no).
	 */
	const OPTION = 'lw16_lager';

	/**
	 * Option mit dem letzten Kontakt des Hubs (autoload = no).
	 */
	const OPTION_KONTAKT = 'lw16_lager_kontakt';

	/**
	 * Rolle und Recht des Hub-Zugangs.
	 */
	const ROLE = 'lw16_lagerhub';
	const CAP  = 'lw16_lager_sync';

	/**
	 * Benutzername des Hub-Zugangs.
	 */
	const USER = 'lagerhub';

	/**
	 * Artikeltypen, die lagergeführt sein können.
	 */
	const TYPEN = array( 'fertig', 'halbzeug' );

	/**
	 * Arten einer Hub-Buchung (docs/lager-api.md, 5.6). „pick“ wird als
	 * Alias für „kommission“ angenommen.
	 */
	const ARTEN = array( 'zugang', 'entnahme', 'kommission', 'inventur', 'korrektur' );

	/**
	 * Arten, die den Bestand ändern dürfen (kommission nie – siehe Regeln).
	 */
	const BESTAND_ARTEN = array( 'zugang', 'entnahme', 'inventur', 'korrektur' );

	/**
	 * Werte pro Aufruf.
	 *
	 * @var array|null
	 */
	protected static $cache = null;

	/**
	 * Vorgaben.
	 *
	 * Wie in der Schnittstellenbeschreibung ändern zugang, entnahme,
	 * inventur und korrektur den Bestand. Achtung: Gedruckte Ware bucht das
	 * ERP schon beim Fertigmelden zu, Zukaufware beim Wareneingang. Wird
	 * beides zusätzlich im Hub als Zugang gebucht, zählt es doppelt – dann
	 * „zugang“ in den Einstellungen abwählen.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'aktiv'         => false,
			'hub_url'       => 'http://lager.local',
			'ausloeser'     => array( 'processing' ),
			'typen'         => array( 'fertig', 'halbzeug' ),
			'bestand_arten' => array( 'zugang', 'entnahme', 'inventur', 'korrektur' ),
			'aufkleber_auto' => true,
		);
	}

	/**
	 * Alle Einstellungen.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = self::clean( is_array( $stored ) ? $stored : array() );
		}

		return self::$cache;
	}

	/**
	 * Eine Einstellung.
	 *
	 * @param string $key Schlüssel.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();

		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Ist das Modul eingeschaltet?
	 *
	 * @return bool
	 */
	public static function aktiv() {
		return (bool) self::get( 'aktiv' );
	}

	/**
	 * Eingaben bereinigen – reine Regel.
	 *
	 * @param array $in       Eingabe.
	 * @param array $statuses Erlaubte Bestellstatus ohne „wc-“ (leer = nicht prüfen).
	 * @return array
	 */
	public static function clean( array $in, array $statuses = array() ) {
		$d   = self::defaults();
		$out = array();

		$out['aktiv'] = isset( $in['aktiv'] ) ? (bool) $in['aktiv'] : $d['aktiv'];

		$url            = isset( $in['hub_url'] ) ? trim( (string) $in['hub_url'] ) : '';
		$out['hub_url'] = preg_match( '#^https?://[^\s/$.?\#][^\s]*$#i', $url ) ? rtrim( $url, '/' ) : $d['hub_url'];

		$ausloeser = array();
		foreach ( isset( $in['ausloeser'] ) ? (array) $in['ausloeser'] : $d['ausloeser'] as $status ) {
			$status = preg_replace( '/^wc-/', '', strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $status ) ) );
			if ( '' !== $status && ( ! $statuses || in_array( $status, $statuses, true ) ) ) {
				$ausloeser[] = $status;
			}
		}
		$out['ausloeser'] = array_values( array_unique( $ausloeser ) );

		$out['typen']         = array_values( array_intersect( self::TYPEN, isset( $in['typen'] ) ? (array) $in['typen'] : $d['typen'] ) );
		$out['bestand_arten'] = array_values( array_intersect( self::BESTAND_ARTEN, isset( $in['bestand_arten'] ) ? (array) $in['bestand_arten'] : $d['bestand_arten'] ) );
		$out['aufkleber_auto'] = isset( $in['aufkleber_auto'] ) ? (bool) $in['aufkleber_auto'] : $d['aufkleber_auto'];

		return $out;
	}

	/**
	 * Speichern (autoload = no).
	 *
	 * @param array $in       Eingabe.
	 * @param array $statuses Erlaubte Bestellstatus.
	 * @return array Gespeicherte Werte.
	 */
	public static function save( array $in, array $statuses = array() ) {
		$values = self::clean( array_merge( self::all(), $in ), $statuses );

		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $values, '', 'no' );
		} else {
			update_option( self::OPTION, $values, false );
		}

		self::$cache = $values;

		return $values;
	}

	/**
	 * Cache leeren (Tests, nach Rückbau).
	 */
	public static function reset() {
		self::$cache = null;
	}

	/**
	 * Adresse im Hub.
	 *
	 * @param string $pfad Pfad ohne führenden Schrägstrich, z. B. picken/12.
	 * @return string
	 */
	public static function hub_link( $pfad ) {
		return rtrim( (string) self::get( 'hub_url' ), '/' ) . '/' . ltrim( (string) $pfad, '/' );
	}

	/**
	 * Den Kontakt des Hubs merken – höchstens einmal je Minute geschrieben.
	 */
	public static function merke_kontakt() {
		$jetzt = time();
		$alt   = (int) get_option( self::OPTION_KONTAKT, 0 );

		if ( $jetzt - $alt < 60 ) {
			return;
		}

		if ( false === get_option( self::OPTION_KONTAKT, false ) ) {
			add_option( self::OPTION_KONTAKT, $jetzt, '', 'no' );
		} else {
			update_option( self::OPTION_KONTAKT, $jetzt, false );
		}
	}

	/**
	 * Rolle des Hubs anlegen (idempotent). Genau ein Recht plus „read“.
	 */
	public static function ensure_role() {
		if ( ! function_exists( 'get_role' ) ) {
			return;
		}

		$role = get_role( self::ROLE );
		if ( ! $role ) {
			add_role( self::ROLE, __( 'Lager-Hub', 'lindenweg16' ), array( 'read' => true, self::CAP => true ) );
			return;
		}

		if ( ! $role->has_cap( self::CAP ) ) {
			$role->add_cap( self::CAP );
		}
	}

	/**
	 * Rolle entfernen; der Benutzer verliert damit jeden Zugriff.
	 */
	public static function remove_role() {
		if ( function_exists( 'remove_role' ) ) {
			remove_role( self::ROLE );
		}
	}

	/**
	 * Hub-Benutzer anlegen (falls nötig) und ein neues Anwendungspasswort ausstellen.
	 *
	 * @return array {ok, message, user?, passwort?}
	 */
	public static function zugang_anlegen() {
		self::ensure_role();

		if ( ! class_exists( '\WP_Application_Passwords' ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Diese WordPress-Version kennt keine Anwendungspasswörter.', 'lindenweg16' ),
			);
		}

		$user = get_user_by( 'login', self::USER );

		if ( ! $user ) {
			$id = wp_insert_user(
				array(
					'user_login' => self::USER,
					'user_pass'  => wp_generate_password( 40, true, true ),
					'role'       => self::ROLE,
					'display_name' => __( 'Lager-Hub', 'lindenweg16' ),
				)
			);

			if ( is_wp_error( $id ) ) {
				return array(
					'ok'      => false,
					'message' => $id->get_error_message(),
				);
			}

			$user = get_user_by( 'id', $id );
		} elseif ( ! in_array( self::ROLE, (array) $user->roles, true ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Es gibt schon einen Benutzer „lagerhub“ mit anderer Rolle. Bitte umbenennen oder ihm die Rolle „Lager-Hub“ geben.', 'lindenweg16' ),
			);
		}

		if ( function_exists( 'wp_is_application_passwords_available_for_user' ) && ! wp_is_application_passwords_available_for_user( $user ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Anwendungspasswörter sind auf dieser Website abgeschaltet (oder die Seite läuft ohne HTTPS).', 'lindenweg16' ),
			);
		}

		$result = \WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array( 'name' => 'Lager-Hub ' . gmdate( 'Y-m-d H:i' ) )
		);

		if ( is_wp_error( $result ) ) {
			return array(
				'ok'      => false,
				'message' => $result->get_error_message(),
			);
		}

		return array(
			'ok'       => true,
			'message'  => __( 'Neues Anwendungspasswort erstellt. Es wird nur jetzt angezeigt – bitte gleich im Hub eintragen.', 'lindenweg16' ),
			'user'     => self::USER,
			'passwort' => (string) $result[0],
		);
	}
}
