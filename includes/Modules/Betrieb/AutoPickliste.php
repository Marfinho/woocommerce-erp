<?php
/**
 * Pickliste je Bestellung, automatisch beim Zahlungseingang.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Lock;
use Lindenweg16\Core\Log;
use Lindenweg16\Core\Settings;

/**
 * Legt für jede bezahlte Bestellung genau eine Pickliste an.
 *
 * Bisher entstand eine Pickliste nur auf Knopfdruck aus allen offenen
 * Bestellungen – ein Zwischenschritt, den jemand vergessen oder doppelt
 * machen konnte. Jetzt entsteht sie beim Wechsel auf „In Bearbeitung“
 * von selbst, sortiert nach Lagerplatz wie bisher.
 *
 * Ist der Lager-Hub eingeschaltet, legt er seine eigene Liste an
 * (LagerModule); dann tut diese Klasse nichts, damit keine Bestellung
 * zwei Listen bekommt.
 *
 * Läuft im Statuswechsel, also auch im Zahlungsrückruf: Fehler werden
 * protokolliert und nie weitergereicht. Die Klasse lädt erst, wenn der
 * Statuswechsel feuert.
 */
class AutoPickliste {

	/**
	 * Status, bei denen eine Liste entsteht.
	 */
	const AUSLOESER = array( 'processing' );

	/**
	 * Status, bei denen eine offene Liste storniert wird.
	 */
	const STORNO = array( 'cancelled', 'refunded', 'failed' );

	/**
	 * Status, bei denen die Ware geholt ist: Die Liste ist dann erledigt.
	 * Gepickt wird über die Pickliste im Auftrag (Scans an der Bestellung);
	 * ohne diesen Abschluss bliebe die Lagerliste für immer „offen“.
	 */
	const ABSCHLUSS = array( 'kommissioniert', 'completed' );

	/**
	 * Marke an der Bestellung: ID der automatisch angelegten Liste.
	 */
	const META = '_lw16_pickliste_auto';

	/**
	 * Eingeschaltet? Vorgabe: ja.
	 *
	 * @return bool
	 */
	public static function aktiv() {
		return 1 === (int) Settings::get( 'pickliste_auto', 1 );
	}

	/**
	 * Was beim Statuswechsel zu tun ist – reine Regel.
	 *
	 * @param string $to       Neuer Status.
	 * @param bool   $aktiv    Automatik eingeschaltet?
	 * @param bool   $hub      Lager-Hub eingeschaltet?
	 * @param bool   $hat      Hat die Bestellung schon eine Liste?
	 * @param bool   $gebucht  Ist der Lagerabgang schon gebucht?
	 * @return string anlegen, stornieren, abschliessen oder nichts.
	 */
	public static function entscheiden( $to, $aktiv, $hub, $hat, $gebucht ) {
		$to = preg_replace( '/^wc-/', '', (string) $to );

		if ( in_array( $to, self::STORNO, true ) ) {
			return $hat ? 'stornieren' : 'nichts';
		}

		if ( in_array( $to, self::ABSCHLUSS, true ) ) {
			return $hat ? 'abschliessen' : 'nichts';
		}

		if ( ! $aktiv || $hub || $hat || $gebucht || ! in_array( $to, self::AUSLOESER, true ) ) {
			return 'nichts';
		}

		return 'anlegen';
	}

	/**
	 * Ist der Lager-Hub eingeschaltet?
	 *
	 * @return bool
	 */
	protected static function hub_aktiv() {
		return class_exists( '\Lindenweg16\Modules\Lager\Einstellungen' ) && \Lindenweg16\Modules\Lager\Einstellungen::aktiv();
	}

	/**
	 * Nicht stornierte Listen, die Positionen dieser Bestellung tragen.
	 *
	 * @param int $order_id Bestellung.
	 * @return array Zeilen {id, status}.
	 */
	public static function listen_der_bestellung( $order_id ) {
		global $wpdb;

		$l = PicklistRepository::table();
		$i = PicklistRepository::items_table();

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT l.id, l.status FROM {$i} i JOIN {$l} l ON l.id = i.picklist_id WHERE i.wc_order_id = %d AND l.status <> 'storniert'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id
			),
			ARRAY_A
		);
	}

	/**
	 * Bestellungen, die schon in einer nicht stornierten Liste stehen.
	 *
	 * Eine Abfrage für alle: Grundlage für „Fehlende Listen nachholen“.
	 *
	 * @param int[] $order_ids Bestellungen.
	 * @return array order_id => true
	 */
	public static function mit_liste( array $order_ids ) {
		global $wpdb;

		$order_ids = array_values( array_filter( array_unique( array_map( 'intval', $order_ids ) ) ) );

		if ( ! $order_ids ) {
			return array();
		}

		$l   = PicklistRepository::table();
		$i   = PicklistRepository::items_table();
		$ids = implode( ',', $order_ids );
		$out = array();

		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT i.wc_order_id FROM {$i} i JOIN {$l} l ON l.id = i.picklist_id WHERE l.status <> 'storniert' AND i.wc_order_id IN ({$ids})" ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out[ (int) $id ] = true;
		}

		return $out;
	}

	/**
	 * Zeilen ohne Liste – reine Regel.
	 *
	 * @param array $lines     Zeilen aus WooIntegration::open_order_lines().
	 * @param array $mit_liste order_id => true.
	 * @return array
	 */
	public static function ohne_liste( array $lines, array $mit_liste ) {
		return array_values(
			array_filter(
				$lines,
				static function ( $line ) use ( $mit_liste ) {
					return empty( $mit_liste[ (int) $line['wc_order_id'] ] );
				}
			)
		);
	}

	/**
	 * Offene Bestellzeilen, die noch in keiner Liste stehen.
	 *
	 * @return array
	 */
	public static function offene_zeilen_ohne_liste() {
		$lines = WooIntegration::open_order_lines();
		$ids   = array();

		foreach ( $lines as $line ) {
			$ids[] = (int) $line['wc_order_id'];
		}

		return self::ohne_liste( $lines, self::mit_liste( $ids ) );
	}

	/**
	 * Hook: Statuswechsel einer Bestellung.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $from     Alter Status.
	 * @param string $to       Neuer Status.
	 */
	public static function bei_statuswechsel( $order_id, $from, $to ) {
		try {
			$order_id = (int) $order_id;
			$order    = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

			if ( ! $order ) {
				return;
			}

			$listen = self::listen_der_bestellung( $order_id );
			$was    = self::entscheiden( $to, self::aktiv(), self::hub_aktiv(), (bool) $listen, (bool) $order->get_meta( WooIntegration::META_BOOKED ) );

			if ( 'anlegen' === $was ) {
				self::anlegen( $order );
			} elseif ( 'stornieren' === $was ) {
				self::stornieren( $order, $listen );
			} elseif ( 'abschliessen' === $was ) {
				self::abschliessen( $order, $listen );
			}
		} catch ( \Throwable $e ) {
			Log::error( 'betrieb', 'Automatische Pickliste zu Bestellung #' . (int) $order_id . ' fehlgeschlagen: ' . $e->getMessage(), array( 'order_id' => (int) $order_id ) );
		}
	}

	/**
	 * Liste für eine Bestellung anlegen (genau einmal, mit Sperre).
	 *
	 * @param \WC_Order $order Bestellung.
	 * @return int Listen-ID, 0 wenn nichts zu picken ist.
	 */
	public static function anlegen( $order ) {
		$order_id = (int) $order->get_id();
		$key      = 'betrieb_pl_' . $order_id;

		if ( ! Lock::acquire( $key, 5 ) ) {
			return 0;
		}

		try {
			// Nach der Sperre noch einmal prüfen: Zwei Rückrufe derselben Zahlung kommen oft gleichzeitig.
			if ( self::listen_der_bestellung( $order_id ) ) {
				return 0;
			}

			$lines = WooIntegration::order_lines( $order, OrderLines::context() );
			$rows  = PicklistRepository::condense( $lines, BinRepository::article_hints(), BinRepository::component_hints() );
			$id    = PicklistRepository::create( $rows, sprintf( /* translators: %s: Bestellnummer. */ __( 'Automatisch zu Bestellung #%s', 'lindenweg16' ), $order->get_order_number() ) );

			if ( ! $id ) {
				return 0;
			}

			$order->update_meta_data( self::META, $id );
			$order->save();

			$liste = PicklistRepository::find( $id );
			$order->add_order_note(
				/* translators: %s: Listencode. */
				sprintf( __( 'Pickliste %s automatisch angelegt.', 'lindenweg16' ), $liste ? $liste['code'] : '#' . $id )
			);

			Log::normal( 'betrieb', 'Pickliste #' . $id . ' für Bestellung #' . $order_id . ' automatisch angelegt', array( 'order_id' => $order_id ) );

			// Karton-Aufkleber in Pickreihenfolge, im Hintergrund.
			if ( class_exists( '\Lindenweg16\Modules\Lager\Aufkleber' ) ) {
				\Lindenweg16\Modules\Lager\Aufkleber::einplanen( $id );
			}

			return $id;
		} finally {
			Lock::release( $key );
		}
	}

	/**
	 * Offene Listen dieser Bestellung stornieren.
	 *
	 * Nur Listen, die allein dieser Bestellung gehören und noch offen sind;
	 * eine Liste in Arbeit oder mit mehreren Bestellungen bleibt, damit
	 * niemandem eine halb gepickte Liste unter der Hand verschwindet.
	 *
	 * @param \WC_Order $order  Bestellung.
	 * @param array     $listen Zeilen {id, status}.
	 */
	protected static function stornieren( $order, array $listen ) {
		global $wpdb;

		$i = PicklistRepository::items_table();

		foreach ( $listen as $l ) {
			if ( 'offen' !== $l['status'] ) {
				continue;
			}

			$fremde = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$i} WHERE picklist_id = %d AND ( wc_order_id IS NULL OR wc_order_id <> %d )", (int) $l['id'], (int) $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$gepickt = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(qty_picked),0) FROM {$i} WHERE picklist_id = %d", (int) $l['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( $fremde > 0 || $gepickt > 0 ) {
				continue;
			}

			$wpdb->update( PicklistRepository::table(), array( 'status' => 'storniert' ), array( 'id' => (int) $l['id'] ) );
			BetriebAudit::record( 'update', 'picklists', (int) $l['id'], null, array( 'status' => 'storniert' ) );
		}
	}

	/**
	 * Offene Listen der Bestellung als erledigt kennzeichnen.
	 *
	 * Nur Listen, die allein dieser Bestellung gehören: Eine Sammelliste mit
	 * anderen Bestellungen bleibt offen, bis auch deren Ware geholt ist.
	 *
	 * @param \WC_Order $order  Bestellung.
	 * @param array     $listen Listen der Bestellung.
	 */
	protected static function abschliessen( $order, array $listen ) {
		global $wpdb;

		$i = PicklistRepository::items_table();

		foreach ( $listen as $l ) {
			if ( 'offen' !== $l['status'] ) {
				continue;
			}

			$fremde = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$i} WHERE picklist_id = %d AND ( wc_order_id IS NULL OR wc_order_id <> %d )", (int) $l['id'], (int) $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( $fremde > 0 ) {
				continue;
			}

			$wpdb->update( PicklistRepository::table(), array( 'status' => 'erledigt' ), array( 'id' => (int) $l['id'] ) );
			BetriebAudit::record( 'update', 'picklists', (int) $l['id'], null, array( 'status' => 'erledigt' ) );
		}
	}
}
