<?php
/**
 * Zuteilung beim Wareneingang und Folgen von Storno und Änderung.
 *
 * Jede Buchung, die Ware ins Lager bringt (Ist-Meldung Druck, Fertigmeldung
 * Montage, Wareneingang Einkauf, Inventur), läuft über `StockRepository::book()`.
 * Dort hängt sich `collect()` ein: Am Ende der Anfrage wird die Reservierung
 * einmal neu verteilt – neue Ware geht nach Vorrang (E6) an wartende
 * Aufträge, der Rest bleibt frei im Lager. Aufträge, die damit vollständig
 * versorgt sind, werden `pickbereit` (die Pickliste entsteht aus dem
 * Snapshot und ist sofort da).
 *
 * Storno: vor dem Pick gibt die Reservierung ihre Ware frei und die
 * Pickliste verfällt; nach dem Pick bleibt ein Klärfall mit der Aufgabe
 * „Zurücklegen“, der Lagerabgang wird zurückgebucht. Geplante Platten
 * bleiben unberührt und zählen danach als Lagermenge.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Wareneingang und Storno gegenüber den Reservierungen.
 */
class OrderIntake {

	/**
	 * Artikel/Farben mit neuem Zugang in dieser Anfrage.
	 *
	 * @var array
	 */
	protected static $pending = array();

	/**
	 * Ist der Abschluss am Ende der Anfrage angemeldet?
	 *
	 * @var bool
	 */
	protected static $armed = false;

	/**
	 * Hooks anmelden.
	 */
	public static function register() {
		add_action( 'lw16_betrieb_stock_booked', array( __CLASS__, 'collect' ), 20, 4 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_cancelled' ), 25, 1 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'on_cancelled' ), 25, 1 );
	}

	/**
	 * Eine Lagerbuchung vormerken, wenn sie Ware zubucht.
	 *
	 * @param int    $article_id Artikel.
	 * @param string $color      Farbe.
	 * @param float  $qty        Menge der Buchung (null = unbekannt, gilt als Zugang).
	 * @param string $location   Ort der Buchung.
	 */
	public static function collect( $article_id, $color, $qty = null, $location = 'lager' ) {
		if ( ! self::is_intake( $qty, $location ) ) {
			return;
		}

		self::$pending[ (int) $article_id . '|' . (string) $color ] = true;

		if ( ! self::$armed ) {
			self::$armed = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
		}
	}

	/**
	 * Bringt eine Buchung Ware ins Lager?
	 *
	 * @param float|null $qty      Menge.
	 * @param string     $location Ort.
	 * @return bool
	 */
	public static function is_intake( $qty, $location ) {
		return 'lager' === $location && ( null === $qty || (float) $qty > 0 );
	}

	/**
	 * Aufträge, die zuvor etwas erwarteten und jetzt vollständig versorgt sind.
	 *
	 * @param array $before Auftrag => Anzahl fehlender Zeilen vor der Verteilung.
	 * @param array $after  Dasselbe danach.
	 * @return int[] Aufträge in Vorrangfolge (Bestellnummer).
	 */
	public static function newly_complete( array $before, array $after ) {
		$ids = array_map( 'intval', array_keys( array_diff_key( $before, $after ) ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Vorgemerkte Zugänge verteilen. Ruft sich am Ende der Anfrage selbst auf.
	 *
	 * @return int[] Aufträge, die dadurch pickbereit wurden.
	 */
	public static function flush() {
		$todo          = self::$pending;
		self::$pending = array();

		if ( ! $todo || ! StockOwnership::is_active() || ! function_exists( 'wc_get_order' ) ) {
			return array();
		}

		try {
			$before = OrderReservationRepository::waiting_orders();

			if ( ! $before ) {
				return array();
			}

			OrderAllocation::refresh();

			$ready = self::newly_complete( $before, OrderReservationRepository::waiting_orders() );
		} catch ( \Throwable $e ) {
			Log::error( 'lager', 'Zuteilung beim Wareneingang fehlgeschlagen: ' . $e->getMessage() );

			return array();
		}

		foreach ( $ready as $order_id ) {
			$order = wc_get_order( $order_id );

			if ( ! $order || ! in_array( $order->get_status(), array( 'processing', 'on-hold' ), true ) ) {
				continue;
			}

			AuditLog::record( 'erp_auftrag_pickbereit', 'order', $order_id, array( 'quelle' => 'wareneingang' ) );
			Log::normal( 'lager', 'Bestellung #' . $order_id . ' ist nach dem Wareneingang vollständig versorgt.', array( 'order_id' => $order_id ) );
			$order->add_order_note( __( 'Betrieb: Alle Teile sind zugeteilt – der Auftrag ist pickbereit.', 'lindenweg16' ) );
			do_action( 'lw16_order_ready_to_pick', $order_id );
		}

		return $ready;
	}

	/**
	 * Was passiert mit einem stornierten Auftrag? – reine Regel.
	 *
	 * @param bool $booked  Lagerabgang ist gebucht (Pick abgeschlossen).
	 * @param bool $started Es gibt gescannte Positionen oder eine Übernahme.
	 * @param bool $shipped Schon als versendet markiert (dann ist es eine Retoure, Etappe 5).
	 * @return array {reset_pick, reverse, klaeren}
	 */
	public static function cancel_plan( $booked, $started, $shipped ) {
		if ( $shipped ) {
			return array( 'reset_pick' => false, 'reverse' => false, 'klaeren' => '' );
		}

		if ( $booked ) {
			return array(
				'reset_pick' => false,
				'reverse'    => true,
				'klaeren'    => __( 'Storniert nach dem Picken: Ware zurücklegen', 'lindenweg16' ),
			);
		}

		return array( 'reset_pick' => (bool) $started, 'reverse' => false, 'klaeren' => '' );
	}

	/**
	 * Storno oder Erstattung: Pickliste verfällt, Gepicktes wird ein Klärfall.
	 *
	 * Läuft vor `reverse_stock` (Priorität 30), damit „gebucht?“ noch gilt.
	 *
	 * @param int $order_id Auftrag.
	 */
	public static function on_cancelled( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order || ! StockOwnership::is_active() ) {
			return;
		}

		$flow    = OrderFlowRepository::get( (int) $order_id );
		$booked  = (bool) $order->get_meta( WooIntegration::META_BOOKED );
		$started = (int) $flow['assigned_to'] > 0 || (bool) OrderPicking::scans( $order );
		$plan    = self::cancel_plan( $booked, $started, ! empty( $flow['shipped_at'] ) );

		try {
			if ( $plan['reverse'] ) {
				// Die Ware liegt noch am Packplatz; sie geht rechnerisch sofort zurück, die Aufgabe „Zurücklegen“ bleibt.
				( new WooIntegration() )->reverse_stock( (int) $order_id, true );
			}

			if ( $plan['reset_pick'] || $plan['reverse'] ) {
				OrderPicking::save_scans( $order, array() );
			}

			if ( $plan['reset_pick'] ) {
				AuditLog::record( 'erp_pickliste_storniert', 'order', (int) $order_id, array() );
			}

			OrderFlowRepository::update(
				(int) $order_id,
				array( 'assigned_to' => null, 'assigned_at' => null, 'klaeren' => $plan['klaeren'] )
			);

			if ( '' !== $plan['klaeren'] ) {
				Log::attention( 'lager', 'Bestellung #' . (int) $order_id . ': ' . $plan['klaeren'], array( 'order_id' => (int) $order_id ) );
				AuditLog::record( 'erp_zuruecklegen', 'order', (int) $order_id, array() );
			}
		} catch ( \Throwable $e ) {
			Log::error( 'lager', 'Storno der Pickliste fehlgeschlagen: ' . $e->getMessage(), array( 'order_id' => (int) $order_id ) );
		}
	}
}
