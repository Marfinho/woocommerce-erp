<?php
/**
 * Datenbank des Action Schedulers aufräumen.
 *
 * Dauerhaft: Der Action Scheduler löscht erledigte und abgebrochene Aufgaben
 * nach 30 Tagen von selbst, fehlgeschlagene aber nie. Bei lindenweg16.de lagen
 * so Tausende Fehlschläge in der Tabelle (allein 2.488 von
 * lw16_postpurchase_mails), und jede Abfrage der Warteschlange musste daran
 * vorbei. Seit 0.111.0 gehören fehlgeschlagene Aufgaben mit in die
 * regelmäßige Bereinigung.
 *
 * Einmalig (Job lw16_db_aufraeumen, angestoßen von Scheduler::migrate_schedule()):
 * - fehlgeschlagene Aufgaben älter als 30 Tage löschen,
 * - alle Aufgaben des entfernten Plugins „Pinterest for WooCommerce“ löschen
 *   (Hook-Präfix pinterest bzw. pinterest_for_woocommerce).
 * Die Arbeit läuft in Häppchen von höchstens 20 Sekunden; was übrig bleibt,
 * erledigt der nächste Lauf.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Aufräumen.
 */
class Housekeeping {

	/**
	 * Fehlschläge, die älter sind, werden gelöscht (Tage).
	 */
	const FAILED_KEEP_DAYS = 30;

	/**
	 * Aufgaben je Häppchen.
	 */
	const BATCH = 500;

	/**
	 * Höchstdauer eines Laufs (Sekunden).
	 */
	const BUDGET = 20;

	/**
	 * Hook-Präfixe entfernter Plugins, deren Aufgaben weg können. „pinterest“
	 * deckt „pinterest_for_woocommerce“ mit ab.
	 */
	const REMOVED_PREFIXES = array( 'pinterest' );

	/**
	 * Hooks registrieren.
	 */
	public static function register() {
		add_filter( 'action_scheduler_default_cleaner_statuses', array( self::class, 'cleaner_statuses' ) );
		add_action( Scheduler::HOOK_HOUSEKEEPING, array( self::class, 'run' ) );
	}

	/**
	 * Filter: Auch fehlgeschlagene Aufgaben regelmäßig bereinigen.
	 *
	 * @param mixed $statuses Status, die der Cleaner löscht.
	 * @return array
	 */
	public static function cleaner_statuses( $statuses ) {
		$statuses = is_array( $statuses ) ? $statuses : array( 'complete', 'canceled' );

		if ( ! in_array( 'failed', $statuses, true ) ) {
			$statuses[] = 'failed';
		}

		return $statuses;
	}

	/**
	 * WHERE-Bedingung der zu löschenden Aufgaben – reine Regel.
	 *
	 * @param string $cutoff GMT-Datum, ältere Fehlschläge gehen.
	 * @param object $db     Objekt mit esc_like() und prepare() (wpdb).
	 * @return string
	 */
	public static function where( $cutoff, $db ) {
		$parts = array( $db->prepare( "(status = 'failed' AND scheduled_date_gmt < %s)", $cutoff ) );

		foreach ( self::REMOVED_PREFIXES as $prefix ) {
			$parts[] = $db->prepare( 'hook LIKE %s', $db->esc_like( $prefix ) . '%' );
		}

		return implode( ' OR ', $parts );
	}

	/**
	 * Ein Lauf: Häppchen löschen, bis nichts mehr übrig ist oder die Zeit um
	 * ist. Bleibt etwas übrig, wird der nächste Lauf eingereiht.
	 *
	 * @param int|null $now Zeitpunkt.
	 * @return int Gelöschte Aufgaben.
	 */
	public static function run( $now = null ) {
		global $wpdb;

		$now     = null === $now ? time() : (int) $now;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$logs    = $wpdb->prefix . 'actionscheduler_logs';
		$where   = self::where( gmdate( 'Y-m-d H:i:s', $now - self::FAILED_KEEP_DAYS * DAY_IN_SECONDS ), $wpdb );
		$start   = microtime( true );
		$deleted = 0;
		$more    = false;

		while ( true ) {
			$ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT action_id FROM {$actions} WHERE {$where} LIMIT " . (int) self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

			if ( ! $ids ) {
				break;
			}

			$in = implode( ',', $ids );
			$wpdb->query( "DELETE FROM {$logs} WHERE action_id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$deleted += (int) $wpdb->query( "DELETE FROM {$actions} WHERE action_id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

			if ( count( $ids ) < self::BATCH ) {
				break;
			}

			if ( microtime( true ) - $start >= self::BUDGET ) {
				$more = true;
				break;
			}
		}

		if ( $more && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( Scheduler::HOOK_HOUSEKEEPING, array(), Scheduler::GROUP );
		}

		return $deleted;
	}
}
