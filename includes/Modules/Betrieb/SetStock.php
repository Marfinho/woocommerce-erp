<?php
/**
 * Lagerführung eines Sets: aus Modulen oder mit eigenem Bestand.
 *
 * Ein Set (Stückliste mit verkaufsfertigen Modulen) kann auf zwei Arten im
 * Lager stehen:
 *
 * - „Aus Modulen“ (MODE_MODULES): Das Set hat keinen eigenen Bestand. Wie
 *   viele es gibt, ergibt sich aus den freien Modulen. Beim Verkauf – im
 *   Shop, im ERP-Auftrag und an der Kasse – gehen die Module einzeln ab.
 * - „Eigener Bestand“ (MODE_OWN): Das Set liegt fertig verpackt im Regal.
 *   Es entsteht über „Set packen“ (Module ab, Set zu) und geht beim Verkauf
 *   als Ganzes ab.
 *
 * Ohne Einstellung gilt die alte Regel aus Variants::packs_by_old_rule().
 *
 * Reine Regeln ohne Datenbank sind getestet (tests/BetriebSetStockTest.php).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Regeln und Buchungen rund um die Lagerführung von Sets.
 */
class SetStock {

	/** Bestand aus den Modulen, Abgang je Modul. */
	const MODE_MODULES = 'module';

	/** Fertig verpacktes Set mit eigenem Bestand. */
	const MODE_OWN = 'eigen';


	/**
	 * Bezeichnungen der Lagerführung.
	 *
	 * @return array Schlüssel => Text.
	 */
	public static function modes() {
		return array(
			self::MODE_MODULES => __( 'Aus Modulen', 'lindenweg16' ),
			self::MODE_OWN     => __( 'Eigener Bestand', 'lindenweg16' ),
		);
	}

	/**
	 * Eingestellte Lagerführung, leer wenn nichts eingestellt ist.
	 *
	 * @param int   $article_id Artikel.
	 * @param array $ctx        Kontext mit 'articles'.
	 * @return string module|eigen|''.
	 */
	public static function stored_mode( $article_id, array $ctx ) {
		$article = isset( $ctx['articles'][ (int) $article_id ] ) ? (array) $ctx['articles'][ (int) $article_id ] : array();

		return self::normalize( isset( $article['set_stock_mode'] ) ? $article['set_stock_mode'] : '' );
	}

	/**
	 * Eingabe auf einen gültigen Wert bringen.
	 *
	 * @param mixed $mode Eingabe.
	 * @return string module|eigen|''.
	 */
	public static function normalize( $mode ) {
		$mode = strtolower( trim( (string) $mode ) );

		return in_array( $mode, array( self::MODE_MODULES, self::MODE_OWN ), true ) ? $mode : '';
	}

	/**
	 * Hat die Stückliste Artikel als Positionen?
	 *
	 * @param int   $article_id Artikel.
	 * @param array $ctx        Kontext mit 'bom'.
	 * @return bool
	 */
	public static function has_article_rows( $article_id, array $ctx ) {
		foreach ( self::article_rows( $article_id, $ctx ) as $row ) {
			if ( (float) $row['qty'] > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Ist der Artikel ein Set?
	 *
	 * Ein Set enthält mindestens einen Artikel, der selbst im Shop verkauft
	 * wird (ein Modul). Ein Modul aus gedruckten Halbzeugen ist kein Set.
	 *
	 * @param int   $article_id Artikel.
	 * @param array $ctx        Kontext mit 'articles' und 'bom'.
	 * @return bool
	 */
	public static function is_set( $article_id, array $ctx ) {
		foreach ( self::article_rows( $article_id, $ctx ) as $row ) {
			$child = isset( $ctx['articles'][ (int) $row['child_id'] ] ) ? (array) $ctx['articles'][ (int) $row['child_id'] ] : array();

			if ( (int) $row['child_id'] !== (int) $article_id && ! empty( $child['wc_product_id'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Wirksame Lagerführung: eingestellt oder nach der alten Regel.
	 *
	 * @param int   $article_id Artikel.
	 * @param array $ctx        Kontext (Variants::context()).
	 * @return string module|eigen.
	 */
	public static function effective_mode( $article_id, array $ctx ) {
		return Variants::packs_at_sale( (int) $article_id, $ctx ) ? self::MODE_MODULES : self::MODE_OWN;
	}

	/**
	 * Lagerzeilen für einen Verkauf ohne Shop-Variante – reine Logik.
	 *
	 * Für ERP-Auftrag und Kasse: Ein Set „aus Modulen“ wird in seine
	 * Module zerlegt (Stückliste, wie sie steht). Alles andere bleibt eine
	 * Zeile.
	 *
	 * @param int    $article_id Artikel.
	 * @param float  $qty        Menge.
	 * @param string $color      Farbe.
	 * @param array  $ctx        Kontext (Variants::context()).
	 * @return array Zeilen {article_id, color, qty, set_id, components}.
	 */
	public static function lines( $article_id, $qty, $color, array $ctx ) {
		$article_id = (int) $article_id;

		if ( ! Variants::packs_at_sale( $article_id, $ctx ) ) {
			return array(
				array(
					'article_id' => $article_id,
					'color'      => (string) $color,
					'qty'        => (float) $qty,
					'set_id'     => 0,
					'components' => array(),
				),
			);
		}

		$packed = Variants::pack( $article_id, (float) $qty, array(), $ctx );
		$out    = array();
		$first  = true;

		foreach ( $packed['articles'] as $child => $need ) {
			$out[] = array(
				'article_id' => (int) $child,
				'color'      => (string) $color,
				'qty'        => (float) $need,
				'set_id'     => $article_id,
				// Kleinteile des Sets selbst genau einmal, an der ersten Zeile.
				'components' => $first ? $packed['components'] : array(),
			);
			$first = false;
		}

		return $out;
	}

	/**
	 * Buchungstext einer Modulzeile aus einem Set.
	 *
	 * @param int   $set_id Set.
	 * @param array $ctx    Kontext.
	 * @return string
	 */
	public static function note( $set_id, array $ctx ) {
		$set = isset( $ctx['articles'][ (int) $set_id ] ) ? (array) $ctx['articles'][ (int) $set_id ] : array();

		return sprintf(
			/* translators: %s: Artikelnummer des Sets. */
			__( 'aus Set %s gepackt', 'lindenweg16' ),
			! empty( $set['sku'] ) ? $set['sku'] : '#' . (int) $set_id
		);
	}

	/**
	 * Welche Verkaufsbuchungen am Set gehören auf die Module? – reine Logik.
	 *
	 * Gemeint sind Abgänge aus ERP-Aufträgen, die das Set selbst gebucht
	 * haben, obwohl es aus Modulen geführt wird. Schon stornierte Buchungen
	 * bleiben außen vor. Kassenverkäufe nicht: Ihr Storno bucht als
	 * Retoure zurück, nicht als Gegenbuchung – beide müssten mit.
	 *
	 * @param array $movements Bewegungen (Zeilen aus lw16_stock_movements).
	 * @param array $voided    id => true für schon stornierte Bewegungen.
	 * @param array $ctx       Kontext (Variants::context()).
	 * @return array Bewegungen, die umgebucht werden.
	 */
	public static function to_repack( array $movements, array $voided, array $ctx ) {
		$out = array();

		foreach ( $movements as $m ) {
			$m = (array) $m;

			if ( 'verkauf' !== (string) $m['movement_type']
				|| (float) $m['qty'] >= 0
				|| ! empty( $m['reverses_id'] )
				|| isset( $voided[ (int) $m['id'] ] )
				|| 'order_ops' !== (string) $m['ref_type']
				|| self::MODE_MODULES !== self::stored_mode( (int) $m['article_id'], $ctx )
				|| ! self::has_article_rows( (int) $m['article_id'], $ctx ) ) {
				continue;
			}

			$out[] = $m;
		}

		return $out;
	}

	/**
	 * Begründung der Umbuchung alter Verkäufe.
	 *
	 * @return string
	 */
	public static function repack_note() {
		return __( 'Umbuchung: Set wird aus Modulen geführt', 'lindenweg16' );
	}

	/**
	 * Direkte Stücklistenzeilen vom Typ Artikel.
	 *
	 * @param int   $article_id Artikel.
	 * @param array $ctx        Kontext mit 'bom'.
	 * @return array
	 */
	protected static function article_rows( $article_id, array $ctx ) {
		$out = array();

		foreach ( isset( $ctx['bom'][ (int) $article_id ] ) ? (array) $ctx['bom'][ (int) $article_id ] : array() as $row ) {
			$row = (array) $row;

			if ( 'artikel' === ( isset( $row['child_type'] ) ? $row['child_type'] : '' ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	/* ====================================================================
	 * Mit Datenbank
	 * ================================================================== */

	/**
	 * Lagerführung eines Artikels speichern.
	 *
	 * @param int    $article_id Artikel.
	 * @param string $mode       module|eigen.
	 * @return array {success, message}
	 */
	public static function save_mode( $article_id, $mode ) {
		global $wpdb;

		$mode   = self::normalize( $mode );
		$before = ArticleRepository::find( (int) $article_id );

		if ( ! $before ) {
			return array( 'success' => false, 'message' => __( 'Artikel nicht gefunden.', 'lindenweg16' ) );
		}

		if ( '' === $mode ) {
			return array( 'success' => false, 'message' => __( 'Bitte „Aus Modulen“ oder „Eigener Bestand“ wählen.', 'lindenweg16' ) );
		}

		$data = array(
			'set_stock_mode' => $mode,
			'updated_at'     => current_time( 'mysql', true ),
		);

		$wpdb->update( ArticleRepository::table(), $data, array( 'id' => (int) $article_id ) );
		BetriebAudit::record( 'update', 'articles', (int) $article_id, $before, $data, __( 'Lagerführung des Sets geändert', 'lindenweg16' ) );

		// Shop-Bestand sofort neu rechnen: Set und Module.
		WooStockSync::queue( (int) $article_id );
		foreach ( BomRepository::for_article( (int) $article_id ) as $row ) {
			if ( 'artikel' === $row['child_type'] ) {
				WooStockSync::queue( (int) $row['child_id'] );
			}
		}

		$labels = self::modes();

		return array(
			'success' => true,
			'message' => sprintf(
				/* translators: %s: Lagerführung. */
				__( 'Lagerführung gespeichert: %s.', 'lindenweg16' ),
				$labels[ $mode ]
			),
		);
	}

	/**
	 * Fertige Sets packen: Module ab, Set zu.
	 *
	 * Nur bei „Eigener Bestand“. Gebucht wird über einen sofort
	 * fertiggemeldeten Fertigungsauftrag – dieselbe Buchungsregel wie bei
	 * jeder Montage, mit Protokoll.
	 *
	 * @param int    $article_id Set.
	 * @param float  $qty        Stück.
	 * @param string $color      Farbe (leer = Standardfarbe).
	 * @return array {success, message}
	 */
	public static function pack_sets( $article_id, $qty, $color = '' ) {
		$ctx = OrderLines::context();

		if ( ! self::is_set( (int) $article_id, $ctx ) ) {
			return array( 'success' => false, 'message' => __( 'Dieser Artikel ist kein Set mit Modulen.', 'lindenweg16' ) );
		}

		if ( self::MODE_OWN !== self::effective_mode( (int) $article_id, $ctx ) ) {
			return array( 'success' => false, 'message' => __( 'Set packen geht nur bei Lagerführung „Eigener Bestand“. Bei „Aus Modulen“ gibt es keinen eigenen Set-Bestand.', 'lindenweg16' ) );
		}

		$check = WorkOrderRepository::validate(
			array(
				'kind'        => 'montage',
				'article_id'  => (int) $article_id,
				'qty_planned' => (float) $qty,
				'color'       => (string) $color,
				'note'        => __( 'Set packen', 'lindenweg16' ),
			)
		);

		if ( $check['errors'] ) {
			return array( 'success' => false, 'message' => implode( ' ', $check['errors'] ) );
		}

		$id = WorkOrderRepository::insert( $check['data'] );

		if ( ! $id ) {
			return array( 'success' => false, 'message' => __( 'Der Vorgang konnte nicht gespeichert werden. Bitte noch einmal versuchen.', 'lindenweg16' ) );
		}

		return WorkOrderRepository::complete( $id, (float) $qty );
	}

	/**
	 * Lagerführung beim Update festschreiben und alte Verkäufe umbuchen.
	 *
	 * Einmalig: Jedes Set ohne Einstellung bekommt die Lagerführung, die
	 * bisher still galt. Danach werden Abgänge aus ERP-Aufträgen,
	 * die ein Set „aus Modulen“ als Ganzes gebucht haben, storniert und auf
	 * die Module gebucht.
	 *
	 * @return array {gesetzt, umgebucht}
	 */
	public static function migrate() {
		global $wpdb;

		$result = array( 'gesetzt' => 0, 'umgebucht' => 0 );
		$ctx    = OrderLines::context();

		foreach ( array_keys( $ctx['articles'] ) as $id ) {
			if ( '' !== self::stored_mode( (int) $id, $ctx ) || ! self::is_set( (int) $id, $ctx ) ) {
				continue;
			}

			$mode = Variants::packs_by_old_rule( (int) $id, $ctx ) ? self::MODE_MODULES : self::MODE_OWN;
			$wpdb->update( ArticleRepository::table(), array( 'set_stock_mode' => $mode ), array( 'id' => (int) $id ) );
			BetriebAudit::record( 'update', 'articles', (int) $id, null, array( 'set_stock_mode' => $mode ), __( 'Lagerführung beim Update festgeschrieben', 'lindenweg16' ) );
			$result['gesetzt']++;
		}

		$result['umgebucht'] = self::repack_sales();

		return $result;
	}

	/**
	 * Abgänge am Set auf die Module umbuchen.
	 *
	 * @return int Anzahl umgebuchter Set-Buchungen.
	 */
	public static function repack_sales() {
		global $wpdb;

		$ctx = OrderLines::context();
		$ids = array();

		foreach ( array_keys( $ctx['articles'] ) as $id ) {
			if ( self::MODE_MODULES === self::stored_mode( (int) $id, $ctx ) ) {
				$ids[] = (int) $id;
			}
		}

		if ( ! $ids ) {
			return 0;
		}

		$table     = StockRepository::table();
		$movements = $wpdb->get_results(
			"SELECT * FROM {$table} WHERE movement_type = 'verkauf' AND article_id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ") AND ref_type = 'order_ops'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$voided    = StockRepository::voided_among( wp_list_pluck( (array) $movements, 'id' ) );
		$count     = 0;

		foreach ( self::to_repack( (array) $movements, $voided, $ctx ) as $m ) {
			$void = StockRepository::void( (int) $m['id'], self::repack_note() );

			if ( empty( $void['success'] ) ) {
				continue;
			}

			foreach ( self::lines( (int) $m['article_id'], abs( (float) $m['qty'] ), (string) $m['color'], $ctx ) as $line ) {
				StockRepository::book(
					array(
						'article_id'    => (int) $line['article_id'],
						'color'         => $line['color'],
						'qty'           => -1 * (float) $line['qty'],
						'movement_type' => 'verkauf',
						'location'      => (string) $m['location'],
						'ref_type'      => (string) $m['ref_type'],
						'ref_id'        => (int) $m['ref_id'],
						'moved_at'      => (string) $m['moved_at'],
						'note'          => self::note( (int) $m['article_id'], $ctx ) . ' · ' . self::repack_note(),
					)
				);
			}

			$count++;
		}

		return $count;
	}
}
