<?php
/**
 * Zugriff auf Sendungen, Warteschlange und die Abonnentenliste.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * Datenbankzugriff.
 */
class Store {

	// Die Liste der bestätigten Adressen führt das Theme (Double-Opt-in).
	const SUBSCRIBERS_OPTION = 'lindenweg16_newsletter_subscribers';

	/**
	 * @return string
	 */
	public static function sends_table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_newsletter_sends';
	}

	/**
	 * @return string
	 */
	public static function queue_table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_newsletter_queue';
	}

	/**
	 * Bestätigte Abonnenten: Adresse (klein) => Zeitpunkt der Bestätigung.
	 *
	 * @return array
	 */
	public static function subscribers() {
		$rows = get_option( self::SUBSCRIBERS_OPTION, array() );
		$out  = array();

		foreach ( is_array( $rows ) ? $rows : array() as $key => $row ) {
			if ( is_array( $row ) && ! empty( $row['email'] ) ) {
				$out[ strtolower( (string) $row['email'] ) ] = isset( $row['confirmed'] ) ? (int) $row['confirmed'] : 0;
			}
		}

		return $out;
	}

	/**
	 * Abonnent von Hand abmelden (aus der Liste entfernen).
	 *
	 * @param string $email Adresse.
	 * @return bool Ob die Adresse auf der Liste stand.
	 */
	public static function remove_subscriber( $email ) {
		$rows = get_option( self::SUBSCRIBERS_OPTION, array() );
		$key  = strtolower( (string) $email );

		if ( ! is_array( $rows ) || ! isset( $rows[ $key ] ) ) {
			return false;
		}

		unset( $rows[ $key ] );
		update_option( self::SUBSCRIBERS_OPTION, $rows, false );

		return true;
	}

	/**
	 * Adressen der B2B-Kontakte (für das Segment Händler).
	 *
	 * @return string[]
	 */
	public static function haendler_emails() {
		global $wpdb;
		$t = $wpdb->prefix . 'lw16_contacts';

		if ( $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return array();
		}

		$list = $wpdb->get_col( "SELECT DISTINCT email FROM {$t} WHERE email IS NOT NULL AND email <> ''" ); // phpcs:ignore WordPress.DB

		return array_map( 'strtolower', (array) $list );
	}

	/**
	 * Empfänger eines Segments.
	 *
	 * @param string $segment Segment.
	 * @return string[]
	 */
	public static function recipients( $segment ) {
		return Rules::recipients( array_keys( self::subscribers() ), self::haendler_emails(), $segment );
	}

	/**
	 * Eine Sendung.
	 *
	 * @param int $id Nummer.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = self::sends_table();

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Alle Sendungen, neueste zuerst.
	 *
	 * @return array
	 */
	public static function all() {
		global $wpdb;
		$t = self::sends_table();

		return (array) $wpdb->get_results( "SELECT * FROM {$t} ORDER BY id DESC LIMIT 200" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Entwurf anlegen oder ändern.
	 *
	 * @param int    $id      0 = neu.
	 * @param string $betreff Betreff.
	 * @param string $inhalt  Text (HTML erlaubt).
	 * @param string $segment Segment.
	 * @return int Nummer.
	 */
	public static function save_draft( $id, $betreff, $inhalt, $segment ) {
		global $wpdb;
		$t = self::sends_table();

		$data = array(
			'betreff' => mb_substr( $betreff, 0, 190 ),
			'inhalt'  => $inhalt,
			'segment' => Rules::clean_segment( $segment ),
		);

		if ( $id > 0 ) {
			$wpdb->update( $t, $data, array( 'id' => (int) $id, 'status' => 'entwurf' ) ); // phpcs:ignore WordPress.DB
			return (int) $id;
		}

		$data['created_at'] = current_time( 'mysql', true );
		$wpdb->insert( $t, $data ); // phpcs:ignore WordPress.DB

		return (int) $wpdb->insert_id;
	}

	/**
	 * Entwurf löschen (nur Entwürfe).
	 *
	 * @param int $id Nummer.
	 */
	public static function delete_draft( $id ) {
		global $wpdb;
		$wpdb->delete( self::sends_table(), array( 'id' => (int) $id, 'status' => 'entwurf' ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Sendung starten: Empfänger in die Warteschlange legen, Kennung vergeben.
	 *
	 * @param object $send Sendung (Entwurf).
	 * @return int Zahl der Empfänger.
	 */
	public static function start( $send ) {
		global $wpdb;
		$q = self::queue_table();

		$emails = self::recipients( $send->segment );
		foreach ( array_chunk( $emails, 200 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $email ) {
				$values[] = $wpdb->prepare( '(%d, %s, %s)', (int) $send->id, $email, 'offen' );
			}
			$wpdb->query( "INSERT IGNORE INTO {$q} (send_id, email, status) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
		}

		$wpdb->update( // phpcs:ignore WordPress.DB
			self::sends_table(),
			array(
				'status'       => 'laeuft',
				'total'        => count( $emails ),
				'utm_campaign' => Rules::campaign( $send->id, $send->betreff, gmdate( 'Y-m-d' ) ),
				'started_at'   => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $send->id, 'status' => 'entwurf' )
		);

		return count( $emails );
	}

	/**
	 * Nächste offene Empfänger einer Sendung.
	 *
	 * @param int $send_id Nummer.
	 * @param int $limit   Anzahl.
	 * @return string[]
	 */
	public static function next_open( $send_id, $limit ) {
		global $wpdb;
		$q = self::queue_table();

		return (array) $wpdb->get_col( $wpdb->prepare( "SELECT email FROM {$q} WHERE send_id = %d AND status = 'offen' ORDER BY email LIMIT %d", (int) $send_id, (int) $limit ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Ergebnis einer Adresse festhalten.
	 *
	 * @param int    $send_id Nummer.
	 * @param string $email   Adresse.
	 * @param string $status  gesendet | fehler | uebersprungen.
	 * @param string $fehler  Meldung.
	 */
	public static function mark( $send_id, $email, $status, $fehler = '' ) {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB
			self::queue_table(),
			array(
				'status'  => $status,
				'sent_at' => current_time( 'mysql', true ),
				'fehler'  => mb_substr( $fehler, 0, 190 ),
			),
			array( 'send_id' => (int) $send_id, 'email' => $email )
		);
	}

	/**
	 * Zähler neu aus der Warteschlange berechnen; fertig, wenn nichts mehr offen ist.
	 *
	 * @param int $send_id Nummer.
	 * @return int Noch offene Empfänger.
	 */
	public static function recount( $send_id ) {
		global $wpdb;
		$q = self::queue_table();

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$q} WHERE send_id = %d GROUP BY status", (int) $send_id ), OBJECT_K ); // phpcs:ignore WordPress.DB
		$n    = function ( $s ) use ( $rows ) {
			return isset( $rows[ $s ] ) ? (int) $rows[ $s ]->n : 0;
		};

		$data = array(
			'sent'   => $n( 'gesendet' ),
			'failed' => $n( 'fehler' ),
		);
		if ( 0 === $n( 'offen' ) ) {
			$data['status']      = 'fertig';
			$data['finished_at'] = current_time( 'mysql', true );
		}
		$wpdb->update( self::sends_table(), $data, array( 'id' => (int) $send_id ) ); // phpcs:ignore WordPress.DB

		return $n( 'offen' );
	}

	/**
	 * Gesendete Adressen einer Sendung, die inzwischen nicht mehr auf der Liste stehen.
	 *
	 * @param int $send_id Nummer.
	 * @return int
	 */
	public static function unsubscribed_since( $send_id ) {
		global $wpdb;
		$q = self::queue_table();

		$sent = (array) $wpdb->get_col( $wpdb->prepare( "SELECT email FROM {$q} WHERE send_id = %d AND status = 'gesendet'", (int) $send_id ) ); // phpcs:ignore WordPress.DB
		$subs = self::subscribers();

		return count( array_filter( $sent, function ( $e ) use ( $subs ) {
			return ! isset( $subs[ strtolower( $e ) ] );
		} ) );
	}

	/**
	 * Warteschlangen-Zeilen beendeter Sendungen nach 90 Tagen löschen.
	 */
	public static function cleanup() {
		global $wpdb;
		$s = self::sends_table();
		$q = self::queue_table();

		$wpdb->query( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"DELETE q FROM {$q} q INNER JOIN {$s} s ON s.id = q.send_id WHERE s.status = 'fertig' AND s.finished_at < %s",
				gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS )
			)
		);
	}
}
