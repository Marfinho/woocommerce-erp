<?php
/**
 * Druckjobs der Druck-Warteschlange (Raspberry-Pi-Clients).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\PrintQueue;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Installer;

/**
 * Verwaltet die Warteschlange: anlegen, abholen, claimen, Statuswechsel.
 *
 * Der Claim ist die einzige Stelle, an der zwei Raspberry-Pi-Clients um
 * denselben Job konkurrieren könnten. Er läuft deshalb als ein einziges
 * bedingtes UPDATE (WHERE status = 'queued'): InnoDB sperrt die betroffene
 * Zeile für die Dauer der Anweisung, ein zweiter gleichzeitiger Aufruf
 * sieht entweder die schon geänderte Zeile (0 betroffene Zeilen) oder
 * wartet kurz und scheitert danach ebenfalls – nie gewinnen beide.
 */
class PrintJobRepository {

	/**
	 * Gültige Status, in der Reihenfolge des Normalablaufs.
	 */
	const STATUSES = array( 'queued', 'claimed', 'printing', 'printed', 'failed', 'cancelled' );

	/**
	 * Nach so vielen Minuten ohne Aktivität gilt ein Claim als verwaist.
	 */
	const LOCK_TIMEOUT_MINUTES = 10;

	/**
	 * So viele Versuche (Claims) bekommt ein Job, bevor ein Druckfehler
	 * endgültig ist. Bis dahin legt fail() ihn mit Pause wieder hin.
	 */
	const MAX_ATTEMPTS = 3;

	/**
	 * Pause vor dem nächsten automatischen Versuch, je bisherigem Versuch
	 * (1. Fehler → 60 s, 2. Fehler → 120 s). Zeit genug, Papier
	 * nachzulegen oder den Drucker einzuschalten.
	 */
	const RETRY_DELAY_SECONDS = 60;

	/**
	 * So lange wartet ein Job höchstens auf den Job, von dem er abhängt
	 * (DHL-Label auf den Lieferschein). Danach druckt er trotzdem – ein
	 * ausgeschalteter A4-Drucker soll den Versand nicht aufhalten.
	 */
	const DEPENDENCY_WAIT_MINUTES = 10;

	/**
	 * Status, in denen ein Job noch nicht fertig ist.
	 */
	const OPEN_STATUSES = array( 'queued', 'claimed', 'printing' );

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_print_queue_jobs';
	}

	/* -----------------------------------------------------------------
	 * Reine Logik – ohne Datenbank, deshalb ohne WordPress testbar.
	 * ------------------------------------------------------------- */

	/**
	 * Ist ein Lock (locked_at) abgelaufen?
	 *
	 * @param string|null $locked_at MySQL-Datetime (GMT) oder leer.
	 * @param int         $now       Aktueller Unix-Zeitstempel (GMT).
	 * @param int         $timeout_minutes Lease-Dauer in Minuten.
	 * @return bool
	 */
	public static function is_lock_expired( $locked_at, $now, $timeout_minutes = self::LOCK_TIMEOUT_MINUTES ) {
		if ( empty( $locked_at ) ) {
			return true;
		}

		$locked = strtotime( $locked_at . ' UTC' );

		if ( ! $locked ) {
			return true;
		}

		return ( (int) $now - $locked ) > ( (int) $timeout_minutes * 60 );
	}

	/**
	 * Vom Client angeforderte Long-Poll-Wartezeit lesen und begrenzen.
	 *
	 * Seit 0.111.0 wartet der Server nie mehr (PrintQueueRestApi::get_jobs()
	 * antwortet sofort). Der Wert dient nur noch dazu, veraltete Pi-Clients
	 * zu erkennen, die weiterhin `wait` > 0 schicken (Systemprüfung). Ohne
	 * Angabe, bei 0 und bei Unsinn ist das Ergebnis deshalb 0 („will nicht
	 * warten“); nur ein positiver Wert wird in [$min, $max] begrenzt.
	 *
	 * @param mixed $requested Angeforderte Sekunden (aus der Anfrage).
	 * @param int   $min       Untergrenze für einen positiven Wert.
	 * @param int   $max       Obergrenze.
	 * @param int   $default   Ergebnis ohne Angabe (Vorgabe 0).
	 * @return int
	 */
	public static function clamp_wait( $requested, $min = 5, $max = 30, $default = 0 ) {
		if ( '' === $requested || null === $requested || is_array( $requested ) ) {
			return max( 0, (int) $default );
		}

		$wert = (int) $requested;

		if ( $wert <= 0 ) {
			return 0;
		}

		return max( (int) $min, min( (int) $max, $wert ) );
	}

	/**
	 * Darf ein Job aus dem gegebenen Ausgangsstatus geclaimt werden?
	 *
	 * @param string $status Aktueller Status.
	 * @return bool
	 */
	public static function can_claim( $status ) {
		return 'queued' === (string) $status;
	}

	/**
	 * Darf aus dem gegebenen Status nach "printing" gewechselt werden?
	 *
	 * @param string $status Aktueller Status.
	 * @return bool
	 */
	public static function can_start_printing( $status ) {
		return in_array( (string) $status, array( 'claimed', 'printing' ), true );
	}

	/**
	 * Darf aus dem gegebenen Status abgeschlossen ("printed") werden?
	 * "printed" selbst ist erlaubt (Idempotenz: ein wiederholter Aufruf
	 * ändert nichts, meldet aber weiterhin Erfolg).
	 *
	 * @param string $status Aktueller Status.
	 * @return bool
	 */
	public static function can_complete( $status ) {
		return in_array( (string) $status, array( 'claimed', 'printing', 'printed' ), true );
	}

	/**
	 * Darf aus dem gegebenen Status als "failed" markiert werden?
	 * Ein bereits gedruckter Job darf nicht nachträglich als
	 * fehlgeschlagen gelten – das PDF hat den Drucker schon verlassen.
	 *
	 * @param string $status Aktueller Status.
	 * @return bool
	 */
	public static function can_fail( $status ) {
		return in_array( (string) $status, array( 'claimed', 'printing', 'failed' ), true );
	}

	/**
	 * Wohin ein Job nach einem gemeldeten Druckfehler geht – reine Regel.
	 *
	 * Ein Fehler wie „Papier leer“ oder „Drucker aus“ ist meist nach einer
	 * Minute behoben. Deshalb kommt der Job wieder in die Warteschlange,
	 * bis er MAX_ATTEMPTS-mal abgeholt wurde. Endgültig ist der Fehler
	 * sofort, wenn der Client ihn so meldet (kaputtes PDF, falsches Format)
	 * oder bei einem Testetikett – dort will man den Fehler sehen.
	 *
	 * @param int  $attempts Bisherige Versuche (Claims, inkl. des aktuellen).
	 * @param bool $final    Hat der Client den Fehler als endgültig gemeldet?
	 * @param bool $is_test  Testetikett?
	 * @param int  $max      Höchstzahl Versuche.
	 * @return string queued oder failed.
	 */
	public static function after_failure( $attempts, $final = false, $is_test = false, $max = self::MAX_ATTEMPTS ) {
		if ( $final || $is_test || (int) $attempts >= (int) $max ) {
			return 'failed';
		}

		return 'queued';
	}

	/**
	 * Pause in Sekunden bis zum nächsten automatischen Versuch.
	 *
	 * @param int $attempts Bisherige Versuche.
	 * @return int
	 */
	public static function retry_delay( $attempts ) {
		return self::RETRY_DELAY_SECONDS * max( 1, (int) $attempts );
	}

	/**
	 * Muss ein Job noch auf den Job warten, von dem er abhängt? – reine Regel.
	 *
	 * Er wartet, solange der andere Job offen ist (wartend, abgeholt, im
	 * Druck), aber höchstens DEPENDENCY_WAIT_MINUTES ab seiner eigenen
	 * Anlage. Ist der andere Job gedruckt, fehlgeschlagen, abgebrochen oder
	 * gelöscht ($dep_status leer), wartet er nicht.
	 *
	 * @param string|null $dep_status Status des anderen Jobs (leer = keiner).
	 * @param string      $created_at Anlage dieses Jobs (MySQL-Datetime, GMT).
	 * @param int         $now        Aktueller Unix-Zeitstempel.
	 * @param int         $minutes    Höchste Wartezeit.
	 * @return bool
	 */
	public static function waits_for_dependency( $dep_status, $created_at, $now, $minutes = self::DEPENDENCY_WAIT_MINUTES ) {
		if ( ! in_array( (string) $dep_status, self::OPEN_STATUSES, true ) ) {
			return false;
		}

		$created = strtotime( (string) $created_at . ' UTC' );

		if ( ! $created ) {
			return false;
		}

		return ( (int) $now - $created ) < (int) $minutes * 60;
	}

	/**
	 * Welche Datei gehört zu einem Teil eines Jobs? – reine Regel.
	 *
	 * Ein Job hat seine Hauptdatei (label_path) und beim Versandbogen eine
	 * zweite (extra_path, der A5-Lieferschein). Der Client nennt nur den
	 * Teil, nie einen Pfad.
	 *
	 * @param object $job  Datensatz.
	 * @param string $part Leer/„label“ = Hauptdatei, „lieferschein“ = zweite Datei.
	 * @return string Pfad, leer wenn es den Teil nicht gibt.
	 */
	public static function file_for_part( $job, $part ) {
		$part = (string) $part;

		if ( '' === $part || 'label' === $part ) {
			return isset( $job->label_path ) ? (string) $job->label_path : '';
		}

		if ( 'lieferschein' === $part ) {
			return isset( $job->extra_path ) ? (string) $job->extra_path : '';
		}

		return '';
	}

	/* -----------------------------------------------------------------
	 * Datenbank
	 * ------------------------------------------------------------- */

	/**
	 * Job anlegen (status = queued).
	 *
	 * @param array $data {order_id, label_id, source, label_path, label_filename, label_format, width_mm, height_mm, printer_id, is_test, depends_on, extra_path}
	 * @return int Neue ID.
	 */
	public static function create( array $data ) {
		global $wpdb;

		$zeile = array(
			'order_id'       => isset( $data['order_id'] ) && $data['order_id'] ? (int) $data['order_id'] : null,
			'label_id'       => isset( $data['label_id'] ) && $data['label_id'] ? (int) $data['label_id'] : null,
			'source'         => isset( $data['source'] ) ? sanitize_key( (string) $data['source'] ) : 'dhl_label',
			'label_path'     => (string) $data['label_path'],
			'label_filename' => (string) $data['label_filename'],
			// Spalte ist VARCHAR(20) - ein zu langer Wert lässt den Insert
			// unter strict SQL mode fehlschlagen statt nur zu kürzen.
			'label_format'   => isset( $data['label_format'] ) ? substr( (string) $data['label_format'], 0, 20 ) : '910-300-610',
			'width_mm'       => isset( $data['width_mm'] ) ? (int) $data['width_mm'] : 103,
			'height_mm'      => isset( $data['height_mm'] ) ? (int) $data['height_mm'] : 199,
			'status'         => 'queued',
			'printer_id'     => sanitize_key( (string) $data['printer_id'] ),
			'is_test'        => ! empty( $data['is_test'] ) ? 1 : 0,
			'attempts'       => 0,
			'created_at'     => current_time( 'mysql', true ),
		);
		$formate = array( '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%s' );

		// Nur mitschicken, wenn gesetzt: So bleibt der Insert auch vor dem
		// Schema-Update (DB_VERSION 64) gültig.
		if ( ! empty( $data['depends_on'] ) ) {
			$zeile['depends_on'] = (int) $data['depends_on'];
			$formate[]           = '%d';
		}

		if ( ! empty( $data['extra_path'] ) ) {
			$zeile['extra_path'] = (string) $data['extra_path'];
			$formate[]           = '%s';
		}

		$wpdb->insert( self::table(), $zeile, $formate );

		\Lindenweg16\Modules\Betrieb\Doorbell::ring( 'etikett', (string) $data['printer_id'] );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Einzelner Job.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function find( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Job eines bestimmten Druckers (Zugriffsschutz: ein Pi darf nur seine
	 * eigenen Jobs sehen).
	 *
	 * @param int    $id         Job-ID.
	 * @param string $printer_id Drucker.
	 * @return object|null
	 */
	public static function find_for_printer( $id, $printer_id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE id = %d AND printer_id = %s', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $id,
				(string) $printer_id
			)
		);
	}

	/**
	 * Abholbereite Jobs eines Druckers, älteste zuerst.
	 *
	 * Nicht dabei: Jobs, deren Pause nach einem Fehler (retry_at) noch
	 * läuft, und Jobs, die noch auf einen anderen Job warten (depends_on,
	 * Regel in waits_for_dependency()).
	 *
	 * @param string $printer_id Drucker.
	 * @param int    $limit      Höchstzahl.
	 * @return array
	 */
	public static function queued_for_printer( $printer_id, $limit = 20 ) {
		global $wpdb;

		$t     = self::table();
		$jetzt = current_time( 'mysql', true );
		$frist = gmdate( 'Y-m-d H:i:s', time() - self::DEPENDENCY_WAIT_MINUTES * 60 );

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT j.* FROM {$t} j LEFT JOIN {$t} d ON d.id = j.depends_on" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				. " WHERE j.printer_id = %s AND j.status = 'queued'"
				. ' AND ( j.retry_at IS NULL OR j.retry_at <= %s )'
				. " AND ( d.id IS NULL OR d.status NOT IN ('queued','claimed','printing') OR j.created_at < %s )"
				. ' ORDER BY j.id ASC LIMIT %d',
				(string) $printer_id,
				$jetzt,
				$frist,
				(int) $limit
			)
		);
	}

	/**
	 * Jüngster Job einer Bestellung aus einer bestimmten Quelle (z. B. der
	 * automatische Lieferschein), gleich in welchem Status.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $source   Quelle.
	 * @return object|null
	 */
	public static function latest_for_order( $order_id, $source ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE order_id = %d AND source = %s ORDER BY id DESC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id,
				sanitize_key( (string) $source )
			)
		);
	}

	/**
	 * Anzahl wartender Jobs eines Druckers (für /status).
	 *
	 * @param string $printer_id Drucker.
	 * @return int
	 */
	public static function count_queued( $printer_id ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . self::table() . " WHERE printer_id = %s AND status = 'queued'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(string) $printer_id
			)
		);
	}

	/**
	 * Job claimen: queued → claimed, mit Lock-Zeitstempel.
	 *
	 * Ein einziges bedingtes UPDATE ist der ganze Schutz gegen doppeltes
	 * Claimen (siehe Klassendoku). $wpdb->rows_affected ist 0, wenn ein
	 * anderer Pi schneller war oder der Job nicht mehr wartet.
	 *
	 * @param int    $id         Job-ID.
	 * @param string $printer_id Anfragender Drucker.
	 * @return bool Erfolg.
	 */
	public static function claim( $id, $printer_id ) {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = 'claimed', locked_at = %s, attempts = attempts + 1, updated_at = %s" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				. ' WHERE id = %d AND printer_id = %s AND status = %s',
				current_time( 'mysql', true ),
				current_time( 'mysql', true ),
				(int) $id,
				(string) $printer_id,
				'queued'
			)
		);

		return (int) $updated > 0;
	}

	/**
	 * Druckvorgang starten: claimed/printing → printing. Erneuert außerdem
	 * das Lease, damit ein langer Druck nicht mitten im Vorgang als
	 * verwaist gilt.
	 *
	 * @param int    $id         Job-ID.
	 * @param string $printer_id Anfragender Drucker.
	 * @return bool
	 */
	public static function mark_printing( $id, $printer_id ) {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = 'printing', locked_at = %s, updated_at = %s" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				. " WHERE id = %d AND printer_id = %s AND status IN ('claimed','printing')",
				current_time( 'mysql', true ),
				current_time( 'mysql', true ),
				(int) $id,
				(string) $printer_id
			)
		);

		return (int) $updated > 0;
	}

	/**
	 * Druck abschließen: claimed/printing → printed. Idempotent – ein
	 * bereits gedruckter Job bleibt unverändert und meldet trotzdem
	 * Erfolg, damit ein wiederholter Aufruf (Netzwerk-Timeout auf dem
	 * Rückweg) keinen Fehler auslöst.
	 *
	 * @param int    $id         Job-ID.
	 * @param string $printer_id Anfragender Drucker.
	 * @return array {ok, already} already = true, wenn schon vorher gedruckt.
	 */
	public static function complete( $id, $printer_id ) {
		$job = self::find_for_printer( $id, $printer_id );

		if ( ! $job ) {
			return array( 'ok' => false, 'already' => false );
		}

		if ( 'printed' === $job->status ) {
			return array( 'ok' => true, 'already' => true );
		}

		if ( ! self::can_complete( $job->status ) ) {
			return array( 'ok' => false, 'already' => false );
		}

		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = 'printed', printed_at = %s, updated_at = %s, locked_at = NULL, error_message = NULL" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				. " WHERE id = %d AND printer_id = %s AND status IN ('claimed','printing')",
				current_time( 'mysql', true ),
				current_time( 'mysql', true ),
				(int) $id,
				(string) $printer_id
			)
		);

		return array( 'ok' => (int) $updated > 0, 'already' => false );
	}

	/**
	 * Druckfehler melden. Solange der Job weniger als MAX_ATTEMPTS
	 * Versuche hat, kommt er mit Pause (retry_at) wieder in die
	 * Warteschlange; sonst – oder wenn der Client den Fehler als
	 * endgültig meldet – ist er „failed“ (Regel: after_failure()).
	 *
	 * Idempotent wie complete(): ein wiederholter Aufruf für einen schon
	 * fehlgeschlagenen Job bleibt ohne Fehler, ein bereits gedruckter Job
	 * wird nicht mehr angetastet.
	 *
	 * @param int    $id         Job-ID.
	 * @param string $printer_id Anfragender Drucker.
	 * @param string $message    Fehlermeldung (z. B. von CUPS).
	 * @param bool   $final      Fehler ist endgültig (kein neuer Versuch).
	 * @return string|false Neuer Status (queued oder failed), false bei ungültigem Wechsel.
	 */
	public static function fail( $id, $printer_id, $message, $final = false ) {
		$job = self::find_for_printer( $id, $printer_id );

		if ( ! $job || ! self::can_fail( $job->status ) ) {
			return false;
		}

		global $wpdb;

		$neu      = 'failed' === $job->status ? 'failed' : self::after_failure( (int) $job->attempts, $final, (bool) (int) $job->is_test );
		$retry_at = 'queued' === $neu ? gmdate( 'Y-m-d H:i:s', time() + self::retry_delay( (int) $job->attempts ) ) : null;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET status = %s, error_message = %s, updated_at = %s, locked_at = NULL, retry_at = ' . ( $retry_at ? '%s' : 'NULL' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				. " WHERE id = %d AND printer_id = %s AND status IN ('claimed','printing','failed')",
				array_merge(
					array( $neu, sanitize_textarea_field( (string) $message ), current_time( 'mysql', true ) ),
					$retry_at ? array( $retry_at ) : array(),
					array( (int) $id, (string) $printer_id )
				)
			)
		);

		return (int) $updated > 0 ? $neu : false;
	}

	/**
	 * Job von Hand erneut in die Warteschlange legen (ERP: „Erneut senden“).
	 * Zählt die Versuche neu und wartet weder auf eine Pause noch auf einen
	 * anderen Job.
	 *
	 * @param int $id Job-ID.
	 * @return bool
	 */
	public static function requeue( $id ) {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = 'queued', error_message = NULL, locked_at = NULL, retry_at = NULL, depends_on = NULL, attempts = 0, updated_at = %s" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				. " WHERE id = %d AND status IN ('failed','cancelled','printed')",
				current_time( 'mysql', true ),
				(int) $id
			)
		);

		$job = (int) $updated > 0 ? self::find( $id ) : null;

		if ( $job ) {
			\Lindenweg16\Modules\Betrieb\Doorbell::ring( 'etikett', (string) $job->printer_id );
		}

		return (int) $updated > 0;
	}

	/**
	 * Verwaiste Claims freigeben: claimed/printing → queued, wenn der
	 * Lock älter als LOCK_TIMEOUT_MINUTES ist. Wird sowohl vor jeder
	 * Job-Abfrage als auch aus dem Wartungs-Cronjob aufgerufen.
	 *
	 * @return int Anzahl freigegebener Jobs.
	 */
	public static function release_stale_locks() {
		global $wpdb;

		$grenze = gmdate( 'Y-m-d H:i:s', time() - self::LOCK_TIMEOUT_MINUTES * 60 );

		$count = (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = 'queued', locked_at = NULL, updated_at = %s" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				. " WHERE status IN ('claimed','printing') AND locked_at IS NOT NULL AND locked_at < %s",
				current_time( 'mysql', true ),
				$grenze
			)
		);

		if ( $count > 0 ) {
			\Lindenweg16\Modules\Betrieb\Doorbell::ring( 'etikett' );
		}

		return $count;
	}

	/**
	 * Liste für die Admin-Übersicht, mit Filter und einfacher Paginierung.
	 *
	 * @param string $status Filter (leer = alle).
	 * @param int    $limit  Höchstzahl.
	 * @return array
	 */
	public static function list_for_admin( $status = '', $limit = 100 ) {
		global $wpdb;

		if ( $status && in_array( $status, self::STATUSES, true ) ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM ' . self::table() . ' WHERE status = %s ORDER BY id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$status,
					(int) $limit
				)
			);
		}

		return $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', (int) $limit ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Alte, abgeschlossene Job-Einträge nach Aufbewahrungsfrist entfernen.
	 * Betrifft ausdrücklich nur die Zeilen dieser Warteschlange – die
	 * echten DHL-Labels im Belegarchiv (wp_lw16_shipping_labels) bleiben
	 * unangetastet, sie sind Kostenbelege und müssen erhalten bleiben.
	 * Nur Testlabel-Dateien werden mit entfernt, da sie kein Beleg sind.
	 *
	 * @param int $tage 0 = unbegrenzt (keine Löschung).
	 * @return int Anzahl gelöschter Zeilen.
	 */
	public static function cleanup_retention( $tage ) {
		global $wpdb;

		$tage = (int) $tage;

		if ( $tage <= 0 ) {
			return 0;
		}

		$grenze = gmdate( 'Y-m-d H:i:s', time() - $tage * DAY_IN_SECONDS );

		$alte = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . " WHERE status IN ('printed','failed','cancelled') AND created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$grenze
			)
		);

		foreach ( $alte as $job ) {
			if ( $job->is_test ) {
				$pfad = trailingslashit( Installer::docs_dir() ) . $job->label_filename;
				if ( is_file( $pfad ) ) {
					wp_delete_file( $pfad );
				}
			}
			$wpdb->delete( self::table(), array( 'id' => (int) $job->id ) );
		}

		return count( $alte );
	}
}
