<?php
/**
 * WooCommerce-Anbindung.
 *
 * Grundsatz: **Keine Änderung am Kernverhalten.** Scheitert die Zuordnung von
 * Artikel oder Farbe, wird die Bewegung als „ungeklärt" protokolliert und im
 * Dashboard gemeldet – sie darf niemals stillschweigend verschwinden und
 * niemals die Bestellabwicklung blockieren.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Db;
use Lindenweg16\Core\Lock;
use Lindenweg16\Core\Log;
use Lindenweg16\Core\Roles;
use Lindenweg16\Core\Settings;


/**
 * Verbindet Bestellungen mit dem Bewegungskonto und der Betriebsakte.
 */
class WooIntegration {

	/**
	 * Meta-Schlüssel, der doppelte Buchungen verhindert.
	 */
	const META_BOOKED = '_lw16_betrieb_stock_booked';

	/**
	 * Vorgezogene Aufträge, während open_order_lines() läuft.
	 *
	 * @var int[]|null
	 */
	protected static $pulled = null;

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		add_action( 'woocommerce_order_status_processing', array( $this, 'capture_snapshot' ), 5, 1 );
		add_action( 'woocommerce_order_status_on-hold', array( $this, 'capture_snapshot' ), 5, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'ensure_record' ), 20, 1 );
		// Der Lagerabgang passiert beim Kommissionieren; „abgeschlossen“ bucht nur nach,
		// wenn jemand im Shop ohne Kommissionieren abschließt (die Marke verhindert Doppelbuchung).
		add_action( 'woocommerce_order_status_' . OrderPicking::STATUS, array( $this, 'book_stock' ), 30, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'book_stock' ), 30, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'refresh_reservations' ), 40, 0 );
		add_action( 'woocommerce_saved_order_items', array( $this, 'items_changed' ), 20, 1 );
		( new OrderPicking() )->register();
		OrderIntake::register();
		SupplyDemand::register();
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'reverse_stock' ), 30, 1 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'reverse_stock' ), 30, 1 );

		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
			add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_meta_box' ), 20, 1 );
			add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ), 20 );
			add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_column' ), 20 );
			add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column' ), 20, 2 );
			add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_column' ), 20, 2 );
		}
	}

	/**
	 * Betriebsdatensatz beim Statuswechsel auf „in Bearbeitung" anlegen.
	 *
	 * @param int $order_id Bestellung.
	 */
	public function ensure_record( $order_id ) {
		OrderOpsRepository::ensure_for_order( (int) $order_id );
	}

	public function refresh_reservations() {
		try {
			OrderAllocation::refresh();
		} catch ( \Throwable $e ) {
			Log::error( 'lager', 'Reservierungen konnten nicht aktualisiert werden: ' . $e->getMessage() );
		}
	}

	/**
	 * Lagerabgänge beim Abschluss buchen.
	 *
	 * @param int $order_id Bestellung.
	 */
	public function book_stock( $order_id ) {
		if ( ! StockOwnership::is_active() ) {
			return true;
		}

		if ( ! function_exists( 'wc_get_order' ) ) {
			return false;
		}

		// Erst die Sperre, dann die Prüfung. „Gebucht?" zu fragen und danach
		// zu buchen genügt nicht: Ein wiederholter Webhook, ein Doppelklick
		// oder eine Sammelaktion neben einem Webhook laufen gleichzeitig,
		// beide sehen die Bestellung als ungebucht und beide ziehen den
		// Bestand ab. Bekommen wir die Sperre nicht, bucht gerade ein
		// anderer Lauf – dann ist Nichtstun genau richtig.
		if ( ! Lock::acquire( 'wc_stock_' . (int) $order_id, 10 ) ) {
			return false;
		}

		try {
			// Alles oder nichts: Bricht die Buchung mittendrin ab, bleibt
			// die Bestellung ungebucht und der nächste Versuch beginnt sauber.
			Db::transaction(
				function () use ( $order_id ) {
					$this->book_stock_locked( (int) $order_id );
				}
			);
			return true;
		} catch ( \Throwable $e ) {
			// Die Bestellabwicklung darf daran nicht scheitern - aber es muss auffallen.
			Log::error( 'lager', 'Lagerbuchung einer Bestellung fehlgeschlagen: ' . $e->getMessage(), array( 'order_id' => (int) $order_id ) );

			$order = wc_get_order( (int) $order_id );
			if ( $order ) {
				$order->add_order_note( __( 'Betrieb: Lagerbuchung fehlgeschlagen und zurückgerollt - bitte den Status erneut auf „abgeschlossen" setzen oder die Bestellung im Lager prüfen.', 'lindenweg16' ) );
				$order->save();
			}
			return false;
		} finally {
			Lock::release( 'wc_stock_' . (int) $order_id );
		}
	}

	/**
	 * Lagerabgang nur für den versendeten Teil einer Bestellung (Teillieferung).
	 *
	 * Wie `book_stock()`, aber für Teilmengen der Zeilen; das Kennzeichen „gebucht“
	 * bleibt aus. Der spätere Abgang des Rests rechnet gegen das Lagerjournal
	 * (`StockLedger::unbooked`) und bucht deshalb nur noch, was nicht schon
	 * hinausgegangen ist. Die Reservierung wird danach vom Aufrufer neu verteilt.
	 *
	 * @param int   $order_id Bestellung.
	 * @param array $parts    Liste {item_id, article_id, color, qty} (OrderPartial::lines_for()).
	 * @return bool
	 */
	public function book_partial( $order_id, array $parts ) {
		if ( ! StockOwnership::is_active() ) {
			return true;
		}

		if ( ! function_exists( 'wc_get_order' ) || ! Lock::acquire( 'wc_stock_' . (int) $order_id, 10 ) ) {
			return false;
		}

		try {
			Db::transaction(
				function () use ( $order_id, $parts ) {
					$previous = OrderAllocation::lock();
					$order    = wc_get_order( (int) $order_id );

					if ( ! $order || $order->get_meta( self::META_BOOKED ) || ! in_array( $order->get_status(), array( 'processing', 'on-hold' ), true ) ) {
						throw new \RuntimeException( 'Bestellung ist für einen Teilabgang nicht offen.' );
					}

					$ctx      = OrderLines::context();
					$bins     = PicklistRepository::bins_for_order( (int) $order_id );
					$state    = OrderAllocation::state_locked( $previous, $order );
					$assigned = $state[ (int) $order_id ] ?? array();
					$balances = StockRepository::balances( 0, true );
					$need     = array();
					$full     = array();

					foreach ( OrderLineRepository::lines_for_order( $order, $ctx ) as $line ) {
						$full[ (int) $line['item_id'] . '|' . (int) $line['article_id'] . '|' . (string) $line['color'] ] = $line;
					}

					foreach ( $parts as $part ) {
						$need[ (int) $part['article_id'] ][ (string) $part['color'] ] = ( $need[ (int) $part['article_id'] ][ (string) $part['color'] ] ?? 0.0 ) + (float) $part['qty'];
					}

					foreach ( $need as $article => $colors ) {
						foreach ( $colors as $color => $qty ) {
							$held    = (float) ( $assigned[ $article ][ $color ]['assigned'] ?? 0 );
							$on_hand = (float) ( $balances[ $article ][ $color ]['lager'] ?? 0 );
							$other   = OrderAllocation::other_holds( $state, $article, $color, (int) $order_id );

							if ( min( $held, $on_hand - $other ) + 0.0005 < $qty ) {
								throw new \RuntimeException( 'Teilmenge ist nicht reserviert oder nicht im Lager (Artikel ' . (int) $article . ').' );
							}
						}
					}

					foreach ( $parts as $part ) {
						$article_id = (int) $part['article_id'];
						$qty        = (float) $part['qty'];
						$key        = (int) $part['item_id'] . '|' . $article_id . '|' . (string) $part['color'];
						$line       = $full[ $key ] ?? array( 'qty' => $qty, 'components' => array(), 'color' => $part['color'], 'resolved' => '' );

						$id = StockRepository::book(
							array(
								'article_id'    => $article_id,
								'color'         => (string) $part['color'],
								'qty'           => -1 * $qty,
								'movement_type' => 'verkauf',
								'location'      => 'lager',
								'bin_id'        => isset( $bins[ $article_id ] ) ? $bins[ $article_id ] : 0,
								'ref_type'      => 'wc_order',
								'ref_id'        => (int) $order_id,
								'note'          => __( 'Teillieferung', 'lindenweg16' ) . ' · ' . self::line_note( $line + array( 'resolved' => '' ), $ctx ),
							),
							true
						);

						if ( ! $id ) {
							throw new \RuntimeException( 'Bewegung konnte nicht geschrieben werden (Artikel ' . $article_id . ').' );
						}

						ComponentConsumption::consume_for_sale( $article_id, $qty, 'wc_order', (int) $order_id );

						if ( ! empty( $line['components'] ) && (float) $line['qty'] > 0 ) {
							$share = $qty / (float) $line['qty'];
							$comps = array();
							foreach ( $line['components'] as $component_id => $need_qty ) {
								$comps[ (int) $component_id ] = (float) $need_qty * $share;
							}
							ComponentConsumption::book_components( $comps, 'wc_order', (int) $order_id );
						}

						ComponentConsumption::book_assemblies(
							ComponentConsumption::assemblies_at_sale( $article_id, $qty, $ctx ),
							(string) $part['color'],
							'wc_order',
							(int) $order_id
						);
					}
				}
			);

			return true;
		} catch ( \Throwable $e ) {
			Log::error( 'lager', 'Teilabgang einer Bestellung fehlgeschlagen: ' . $e->getMessage(), array( 'order_id' => (int) $order_id ) );

			return false;
		} finally {
			Lock::release( 'wc_stock_' . (int) $order_id );
		}
	}

	/**
	 * Lagerabgang einer stornierten oder erstatteten Bestellung zurücknehmen.
	 *
	 * Als Gegenbuchung je Bewegung, nie durch Löschen. Nur Bestellungen, für
	 * die der Abgang überhaupt gebucht wurde. Danach fällt die Marke weg,
	 * damit eine später wieder abgeschlossene Bestellung neu bucht. Der
	 * Verbrauch an Kleinteilen und Verpackung geht bewusst nicht zurück
	 * (siehe `OrderOpsRepository::cancel_orphaned()`).
	 *
	 * Abschaltbar, weil eine versandte und dann stornierte Bestellung erst
	 * mit der Retoure wieder im Lager liegt.
	 *
	 * @param int  $order_id Bestellung.
	 * @param bool $force    Auch bei abgeschalteter Storno-Rückbuchung (das Zurücknehmen
	 *                       des Kommissionierens ist keine Retoure, die Ware liegt noch da).
	 */
	public function reverse_stock( $order_id, $force = false ) {
		if ( ! StockOwnership::is_active() || ( true !== $force && ! (int) Settings::get( 'betrieb_storno_lager', 1 ) ) || ! function_exists( 'wc_get_order' ) ) {
			return true;
		}

		if ( ! Lock::acquire( 'wc_stock_' . (int) $order_id, 10 ) ) {
			return false;
		}

		try {
			$order = wc_get_order( (int) $order_id );

			if ( ! $order || ! $order->get_meta( self::META_BOOKED ) ) {
				return (bool) $order;
			}

			$reason = sprintf(
				/* translators: %s: Bestellstatus. */
				__( 'Bestellung %s (automatisch)', 'lindenweg16' ),
				wc_get_order_status_name( $order->get_status() )
			);

			if ( true === $force ) {
				$reason = __( 'Kommissionieren zurückgenommen', 'lindenweg16' );
			}
			$zurueck = Db::transaction(
				static function () use ( $order, $order_id, $reason ) {
					$count = 0;
					$movements = StockRepository::active_by_ref( 'wc_order', (int) $order_id );
					if ( ! is_array( $movements ) ) {
						throw new \RuntimeException( 'Lagerbewegungen konnten nicht gelesen werden.' );
					}
					foreach ( $movements as $movement ) {
						$result = StockRepository::void( (int) $movement['id'], $reason );
						if ( ! $result['success'] ) {
							throw new \RuntimeException( $result['message'] );
						}
						++$count;
					}
					$order->delete_meta_data( self::META_BOOKED );
					$order->save_meta_data();

					return $count;
				}
			);

			Log::attention( 'lager', 'Lagerabgänge zurückgebucht.', array( 'order_id' => (int) $order_id, 'anzahl' => $zurueck ) );
			$order->add_order_note(
				sprintf(
					/* translators: %d: Anzahl Bewegungen. */
					_n( 'Betrieb: %d Lagerbewegung zurückgebucht.', 'Betrieb: %d Lagerbewegungen zurückgebucht.', $zurueck, 'lindenweg16' ),
					$zurueck
				)
			);
			return true;
		} catch ( \Throwable $e ) {
			Log::critical( 'lager', 'Lagerstorno nicht abgeschlossen: ' . $e->getMessage(), array( 'order_id' => (int) $order_id ) );
			return false;
		} finally {
			Lock::release( 'wc_stock_' . (int) $order_id );
		}
	}

	/**
	 * Der eigentliche Lagerabgang, unter Sperre.
	 *
	 * @param int $order_id Bestellung.
	 */
	protected function book_stock_locked( $order_id ) {
		$previous = OrderAllocation::lock();

		// Frisch laden: Die Prüfung muss den Stand nach der Sperre sehen,
		// nicht den davor zwischengespeicherten.
		$order = wc_get_order( $order_id );

		if ( ! $order || ! in_array( $order->get_status(), array( 'processing', 'on-hold', OrderPicking::STATUS, 'completed' ), true ) ) {
			throw new \RuntimeException( 'Bestellung ist nicht mehr für einen Lagerabgang offen.' );
		}

		// Doppelbuchung verhindern – HPOS-kompatibel über Order-Meta.
		if ( $order->get_meta( self::META_BOOKED ) ) {
			return;
		}

		$order_op_id = OrderOpsRepository::ensure_for_order( (int) $order_id );
		$unresolved  = 0;

		// Einmal laden statt je Position: Beide Tabellen sind klein, die
		// Auflösung läuft aber je Position mehrfach durch sie hindurch.
		// Dazu die Gruppen der Shop-Varianten: Welcher Artikel hinter welcher
		// Variante steht und welche Sets aus ihren Modulen gepackt werden.
		$ctx = OrderLines::context();

		// Wurde die Bestellung gepickt, ist bekannt, aus welchem Fach die Ware
		// kam. Ohne diese Zuordnung bliebe der Abgang platzlos und der
		// Fachbestand stünde dauerhaft zu hoch.
		$bins = PicklistRepository::bins_for_order( (int) $order_id );

		// Erst alle Positionen sammeln, dann gegen das Konto rechnen: Was für
		// diese Bestellung schon als Verkauf gebucht ist, wird nicht noch
		// einmal gebucht (Wiederaufnahme nach einem abgebrochenen Lauf).
		$lines = array();

		$unclear = 0;

		// Aus dem Snapshot beim Eingang: Ein Set mit wählbaren Modulen ergibt
		// eine Zeile je Modul, ein Nicht-Betrieb-Artikel keine.
		foreach ( OrderLineRepository::lines_for_order( $order, $ctx ) as $line ) {
			$lines[] = $line;

			if ( empty( $line['exact'] ) ) {
				$unclear++;
			}
		}

		$open = StockLedger::unbooked( StockRepository::active_by_ref( 'wc_order', (int) $order_id ), $lines );

		$state = OrderAllocation::state_locked( $previous, $order );
		$assigned = $state[ $order_id ] ?? array();
		$balances = StockRepository::balances( 0, true );
		$required = array();
		foreach ( $lines as $i => $line ) {
			if ( $open[ $i ] <= 0 ) {
				continue;
			}
			$id = (int) $line['article_id'];
			$color = $line['color'];
			$required[ $id ][ $color ] = ( $required[ $id ][ $color ] ?? 0 ) + $open[ $i ];
		}
		foreach ( $required as $id => $colors ) {
			foreach ( $colors as $color => $qty ) {
				$held = (float) ( $assigned[ $id ][ $color ]['assigned'] ?? 0 );
				$on_hand = (float) ( $balances[ $id ][ $color ]['lager'] ?? 0 );
				$other = OrderAllocation::other_holds( $state, $id, $color, $order_id );
				if ( min( $held, $on_hand - $other ) + 0.0005 < $qty ) {
					throw new \RuntimeException( 'Bestand fehlt oder ist nicht eindeutig zugeordnet (Artikel ' . $id . ', ' . $color . ').' );
				}
			}
		}

		foreach ( $lines as $i => $line ) {
			$article_id = $line['article_id'];
			$qty        = $open[ $i ];

			if ( $qty <= 0 ) {
				continue;
			}

			if ( ColorRegistry::UNRESOLVED === $line['color'] ) {
				$unresolved++;
			}

			$id = StockRepository::book(
				array(
					'article_id'    => $article_id,
					'color'         => $line['color'],
					'qty'           => -1 * $qty,
					'movement_type' => 'verkauf',
					'location'      => 'lager',
					'bin_id'        => isset( $bins[ $article_id ] ) ? $bins[ $article_id ] : 0,
					'ref_type'      => 'wc_order',
					'ref_id'        => (int) $order_id,
					'note'          => self::line_note( $line, $ctx ),
				),
				true
			);

			if ( ! $id ) {
				throw new \RuntimeException( 'Bewegung konnte nicht geschrieben werden (Artikel ' . (int) $article_id . ').' );
			}

			ComponentConsumption::consume_for_sale( $article_id, $qty, 'wc_order', (int) $order_id );

			// Kleinteile, die direkt im Set liegen (gepacktes Set), anteilig
			// zur noch offenen Menge.
			if ( ! empty( $line['components'] ) && $line['qty'] > 0 ) {
				$share = $qty / (float) $line['qty'];
				$parts = array();
				foreach ( $line['components'] as $component_id => $need ) {
					$parts[ (int) $component_id ] = (float) $need * $share;
				}
				ComponentConsumption::book_components( $parts, 'wc_order', (int) $order_id );
			}

			ComponentConsumption::book_assemblies(
				ComponentConsumption::assemblies_at_sale( $article_id, $qty, $ctx ),
				$line['color'],
				'wc_order',
				(int) $order_id
			);
		}

		ComponentConsumption::consume_supplies( $order_op_id );

		$order->update_meta_data( self::META_BOOKED, current_time( 'mysql' ) );
		Log::normal( 'lager', 'Bestellung #' . (int) $order_id . ' ins Lager gebucht (' . count( $lines ) . ' Positionen)', array( 'order_id' => (int) $order_id ) );
		if ( $unclear ) {
			Log::attention( 'lager', 'Bestellung #' . (int) $order_id . ': ' . $unclear . ' Position(en) ohne passende Shop-Variante - auf den ersten Artikel des Produkts gebucht', array( 'order_id' => (int) $order_id ) );
		}
		if ( $unresolved ) {
			Log::attention( 'lager', 'Bestellung #' . (int) $order_id . ': ' . $unresolved . ' Position(en) ohne eindeutige Farbe gebucht', array( 'order_id' => (int) $order_id ) );
			$order->add_order_note(
				sprintf(
					/* translators: %d: Anzahl Positionen. */
					__( 'Betrieb: %d Position(en) ohne eindeutige Farbe gebucht – im Betrieb-Dashboard als ungeklärt gemeldet.', 'lindenweg16' ),
					$unresolved
				)
			);
		}
		$order->save();
		OrderAllocation::state_locked( OrderAllocation::lock(), null, $order_id );
	}

	/**
	 * Buchungstext einer Lagerzeile.
	 *
	 * @param array $line Zeile aus OrderLines::for_item().
	 * @param array $ctx  Kontext.
	 * @return string
	 */
	protected static function line_note( array $line, array $ctx ) {
		$note = sprintf(
			/* translators: %s: Quelle der Farbzuordnung. */
			__( 'Farbe ermittelt aus: %s', 'lindenweg16' ),
			$line['resolved']
		);

		if ( ! empty( $line['set_id'] ) ) {
			$set   = isset( $ctx['articles'][ (int) $line['set_id'] ] ) ? (array) $ctx['articles'][ (int) $line['set_id'] ] : array();
			$note .= ' · ' . sprintf(
				/* translators: %s: Artikelnummer des Sets. */
				__( 'aus Set %s gepackt', 'lindenweg16' ),
				isset( $set['sku'] ) ? $set['sku'] : '#' . (int) $line['set_id']
			);
		}

		if ( empty( $line['exact'] ) ) {
			$note .= ' · ' . __( 'Shop-Variante ohne passenden Artikel', 'lindenweg16' );
		}

		return $note;
	}

	/**
	 * Positionen aller noch nicht gebuchten Bestellungen.
	 *
	 * Grundlage der Pickliste. Bereits gebuchte Bestellungen bleiben außen
	 * vor – was das Lager schon verlassen hat, muss niemand mehr holen.
	 *
	 * @return array Zeilen mit article_id, color, qty und wc_order_id.
	 */
	public static function open_order_lines() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		// In Seiten, damit auch bei vielen offenen Bestellungen keine fehlt:
		// Eine übersehene Bestellung reserviert nichts und der Shop verkauft
		// ihre Ware ein zweites Mal.
		$orders = array();
		$page   = 1;

		do {
			$batch = wc_get_orders(
				array(
					'status' => array( 'processing', 'on-hold' ),
					'orderby' => 'ID',
					'order'   => 'ASC',
					'limit'  => 200,
					'paged'  => $page,
					'return' => 'objects',
				)
			);

			$orders = array_merge( $orders, (array) $batch );
			$page++;
		} while ( count( (array) $batch ) >= 200 );

		$lines = array();

		// Einmal die Zuordnung Produkt zu Artikel, statt je Position eine
		// Abfrage: Bei zweihundert offenen Bestellungen waren das schnell
		// mehrere hundert Abfragen für eine einzige Pickliste. Die Variante
		// entscheidet den Artikel, ein Set mit wählbaren Modulen reserviert
		// und pickt seine Module.
		$ctx          = OrderLines::context();
		self::$pulled = OrderFlowRepository::pulled_ids();

		foreach ( (array) $orders as $order ) {
			if ( $order->get_meta( self::META_BOOKED ) ) {
				continue;
			}

			foreach ( self::order_lines( $order, $ctx ) as $line ) {
				// Abgelaufene unbezahlte Vorkasse hält keine Ware mehr und steht nicht auf der Pickliste.
				if ( empty( $line['expired'] ) ) {
					$lines[] = $line;
				}
			}
		}

		self::$pulled = null;

		return $lines;
	}

	/**
	 * Pickzeilen einer einzelnen Bestellung.
	 *
	 * Dieselbe Auflösung wie für alle offenen Bestellungen (Variante, Set
	 * mit wählbaren Modulen); Grundlage der automatischen Pickliste.
	 *
	 * @param \WC_Order $order Bestellung.
	 * @param array     $ctx   Kontext aus OrderLines::context().
	 * @return array Zeilen mit article_id, color, qty, wc_order_id, set_id.
	 */
	public static function order_lines( $order, array $ctx ) {
		// Aus dem Snapshot beim Eingang, nicht aus dem heutigen Katalog.
		$lines = OrderSnapshot::order_lines( (int) $order->get_id(), self::snapshot_rows( $order, $ctx ) );

		// Teillieferung: Das Versendete ist weder reserviert noch zu picken.
		$lines = \Lindenweg16\Erp\OrderPartial::reduce_lines( $lines, \Lindenweg16\Erp\OrderPartialService::records( $order ) );

		return self::mark_priority( $lines, $order, in_array( (int) $order->get_id(), null !== self::$pulled ? self::$pulled : OrderFlowRepository::pulled_ids(), true ) );
	}

	/**
	 * Zeilen mit den Angaben für die Rangfolge versehen (E6).
	 *
	 * @param array     $lines  Zeilen.
	 * @param \WC_Order $order  Bestellung.
	 * @param bool      $pulled Ob der Auftrag vorgezogen ist.
	 * @return array
	 */
	protected static function mark_priority( array $lines, $order, $pulled ) {
		$status  = (string) $order->get_status();
		$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
		$expired = OrderAllocation::vorkasse_abgelaufen( $status, $created, time(), OrderAllocation::vorkasse_tage() );

		foreach ( $lines as $i => $line ) {
			$lines[ $i ]['paid']    = 'on-hold' !== $status;
			$lines[ $i ]['pull']    = $pulled;
			$lines[ $i ]['expired'] = $expired;
		}

		return $lines;
	}

	/**
	 * Datensätze des Snapshots; Altaufträge werden beim ersten Zugriff nachgezogen.
	 *
	 * @param \WC_Order $order Bestellung.
	 * @param array|null $ctx   Kontext.
	 * @return array
	 */
	public static function snapshot_rows( $order, $ctx = null ) {
		$rows = OrderLineRepository::rows( (int) $order->get_id() );

		return $rows ? $rows : OrderLineRepository::capture( $order, $ctx );
	}

	/**
	 * Snapshot beim Eingang schreiben (nur wenn es noch keinen gibt).
	 *
	 * @param int $order_id Bestellung.
	 */
	public function capture_snapshot( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order || OrderLineRepository::rows( (int) $order_id ) ) {
			return;
		}

		try {
			OrderLineRepository::capture( $order );
		} catch ( \Throwable $e ) {
			Log::error( 'lager', 'Auftragszeilen konnten nicht festgehalten werden: ' . $e->getMessage() );
		}
	}

	/**
	 * Positionen einer offenen Bestellung geändert (E2): vor dem Picken Snapshot neu und neu reservieren,
	 * danach den Inhaber fragen (`klaeren`).
	 *
	 * @param int $order_id Bestellung.
	 */
	public function items_changed( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;

		if ( ! $order || ! in_array( $order->get_status(), array( 'processing', 'on-hold', 'kommissioniert' ), true ) || ! OrderLineRepository::rows( (int) $order_id ) ) {
			return;
		}

		try {
			$flow    = OrderFlowRepository::get( (int) $order_id );
			$started = (int) $flow['assigned_to'] > 0 || (bool) OrderPicking::scans( $order );

			// Nach Pickbeginn nie still umschreiben (E2): Klärfall. Die Klärung baut die Pickliste neu.
			if ( $order->get_meta( self::META_BOOKED ) || 'kommissioniert' === $order->get_status() || $started ) {
				OrderFlowRepository::update( (int) $order_id, array( 'klaeren' => __( 'Positionen nach Pickbeginn geändert', 'lindenweg16' ) ) );
				return;
			}

			OrderLineRepository::capture( $order );
			OrderAllocation::refresh();
		} catch ( \Throwable $e ) {
			Log::error( 'lager', 'Geänderte Positionen nicht übernommen: ' . $e->getMessage() );
		}
	}

	/**
	 * Metabox „Betriebsdaten" registrieren.
	 */
	public function add_meta_box() {
		$screens = array( 'shop_order', 'woocommerce_page_wc-orders' );

		foreach ( $screens as $screen ) {
			add_meta_box(
				'lw16-betrieb',
				__( 'Betriebsdaten', 'lindenweg16' ),
				array( $this, 'render_meta_box' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	/**
	 * Metabox ausgeben.
	 *
	 * @param mixed $post_or_order Beitrag oder Bestellung.
	 */
	public function render_meta_box( $post_or_order ) {
		if ( ! Roles::current_user_can_betrieb( 'lw16_manage_production' ) ) {
			echo '<p>' . esc_html__( 'Keine Berechtigung.', 'lindenweg16' ) . '</p>';
			return;
		}

		$order_id = is_object( $post_or_order ) && method_exists( $post_or_order, 'get_id' )
			? $post_or_order->get_id()
			: (int) $post_or_order->ID;

		$id     = OrderOpsRepository::ensure_for_order( $order_id );
		$record = OrderOpsRepository::find( $id );

		wp_nonce_field( 'lw16_betrieb_order', 'lw16_betrieb_order_nonce' );

		printf(
			'<p><label>%s<br /><input type="number" name="lw16_handling_minutes" value="%s" min="0" step="1" class="widefat" /></label></p>',
			esc_html__( 'Handlingzeit (min)', 'lindenweg16' ),
			esc_attr( null === $record['handling_minutes'] ? '' : $record['handling_minutes'] )
		);

		printf(
			'<p><label><input type="checkbox" name="lw16_personalized" value="1"%s /> %s</label></p>',
			checked( $record['personalized'], 1, false ),
			esc_html__( 'Personalisiert', 'lindenweg16' )
		);

		printf(
			'<p><label><input type="checkbox" name="lw16_returned" value="1"%s /> %s</label></p>',
			checked( $record['returned'], 1, false ),
			esc_html__( 'Retoure', 'lindenweg16' )
		);

		printf(
			'<p><label><input type="checkbox" name="lw16_complaint" value="1"%s /> %s</label></p>',
			checked( $record['complaint'], 1, false ),
			esc_html__( 'Reklamation', 'lindenweg16' )
		);

		// Chargen der gebuchten Positionen – die Rückverfolgung im Ernstfall.
		$batches = self::batches_for_order( $order_id );
		if ( $batches ) {
			echo '<p><strong>' . esc_html__( 'Chargen', 'lindenweg16' ) . '</strong><br />';
			foreach ( $batches as $batch ) {
				printf( '<code>%s</code><br />', esc_html( $batch ) );
			}
			echo '</p>';
		}
	}

	/**
	 * Metabox speichern.
	 *
	 * @param int $order_id Bestellung.
	 */
	public function save_meta_box( $order_id ) {
		if ( ! isset( $_POST['lw16_betrieb_order_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lw16_betrieb_order_nonce'] ) ), 'lw16_betrieb_order' ) ) {
			return;
		}
		if ( ! Roles::current_user_can_betrieb( 'lw16_manage_production' ) ) {
			return;
		}

		$id     = OrderOpsRepository::ensure_for_order( (int) $order_id );
		$record = OrderOpsRepository::find( $id );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- oben geprüft.
		$input = array(
			'handling_minutes' => isset( $_POST['lw16_handling_minutes'] ) ? sanitize_text_field( wp_unslash( $_POST['lw16_handling_minutes'] ) ) : '',
			'personalized'     => isset( $_POST['lw16_personalized'] ) ? 1 : 0,
			'returned'         => isset( $_POST['lw16_returned'] ) ? 1 : 0,
			'complaint'        => isset( $_POST['lw16_complaint'] ) ? 1 : 0,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// Bestehende Werte erhalten, die die Metabox nicht anzeigt.
		foreach ( array( 'shipping_method', 'shipping_cost_actual', 'review_received', 'customer_type', 'channel', 'price_level', 'payment_terms_days', 'invoice_status', 'invoice_date', 'paid_date', 'note', 'contact_id' ) as $field ) {
			$input[ $field ] = $record[ $field ];
		}

		$saved = OrderOpsRepository::update_fields( $id, $input, __( 'Über die Bestellansicht geändert.', 'lindenweg16' ) );

		// Ein stiller Fehlschlag wäre hier besonders tückisch: Die Maske sähe
		// gespeichert aus, die Handlingzeit fehlte aber weiterhin.
		if ( ! $saved ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->add_order_note( __( 'Betrieb: Betriebsdaten nicht gespeichert – ein Geschäftskunde braucht einen zugeordneten Kontakt.', 'lindenweg16' ) );
				$order->save();
			}
		}
	}

	/**
	 * Spalte „Handlingzeit" in der Bestellliste.
	 *
	 * @param array $columns Spalten.
	 * @return array
	 */
	public function add_column( $columns ) {
		$new = array();

		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$new['lw16_handling'] = __( 'Handling', 'lindenweg16' );
			}
		}

		if ( ! isset( $new['lw16_handling'] ) ) {
			$new['lw16_handling'] = __( 'Handling', 'lindenweg16' );
		}

		return $new;
	}

	/**
	 * Spalteninhalt ausgeben.
	 *
	 * @param string $column        Spalte.
	 * @param mixed  $post_or_order Beitrag oder Bestellung.
	 */
	public function render_column( $column, $post_or_order ) {
		if ( 'lw16_handling' !== $column ) {
			return;
		}

		$order_id = is_object( $post_or_order ) && method_exists( $post_or_order, 'get_id' )
			? $post_or_order->get_id()
			: (int) $post_or_order;

		$record = OrderOpsRepository::find_by_order( $order_id );

		if ( ! $record || null === $record['handling_minutes'] ) {
			// Fehlende Werte sollen auffallen – das ist der Zweck der Spalte.
			echo '<span class="lw16-ampel lw16-ampel--gelb">' . esc_html__( 'fehlt', 'lindenweg16' ) . '</span>';
			return;
		}

		$minutes = (float) $record['handling_minutes'];
		printf(
			'<span class="lw16-ampel lw16-ampel--%s">%s min</span>',
			esc_attr( $minutes > 12 ? 'rot' : ( $minutes > 9 ? 'gelb' : 'gruen' ) ),
			esc_html( number_format_i18n( $minutes, 0 ) )
		);
	}

	/**
	 * Chargencodes zu einer Bestellung – über die gebuchten Artikel.
	 *
	 * @param int $order_id Bestellung.
	 * @return string[]
	 */
	public static function batches_for_order( $order_id ) {
		global $wpdb;

		$stock   = StockRepository::table();
		$batches = BatchRepository::table();

		$codes = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT b.batch_code
				 FROM {$stock} s
				 INNER JOIN {$batches} b ON b.article_id = s.article_id
				 WHERE s.ref_type = 'wc_order' AND s.ref_id = %d
				 AND b.produced_on <= DATE( s.moved_at )
				 ORDER BY b.produced_on DESC
				 LIMIT 10", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $order_id
			)
		);

		return $codes ? $codes : array();
	}
}
