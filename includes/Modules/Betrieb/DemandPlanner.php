<?php
/**
 * Bedarfsplanung über alle Fertigungsstufen.
 *
 * Beantwortet die Frage, die man morgens hat: Was muss heute gedruckt,
 * montiert und bestellt werden?
 *
 * Gerechnet wird von oben nach unten. Aus dem Bedarf an Basismodulen wird
 * der Bedarf an Halbzeugen, daraus der an Rohlingen und Schrauben. Auf jeder
 * Stufe wird gegen den vorhandenen Bestand und gegen das, was bereits in
 * Arbeit ist, verrechnet – sonst würde für jede Bestellung neu gedruckt,
 * obwohl das Regal voll ist.
 *
 * Die Reihenfolge ist entscheidend: Ein Halbzeug darf erst aufgelöst werden,
 * wenn feststeht, wie viele davon insgesamt gebraucht werden. Sonst käme aus
 * einer zweiten Bestellung ein zweiter, überflüssiger Fertigungsauftrag.
 * Deshalb werden die Artikel zuerst nach Fertigungstiefe sortiert.
 *
 * Alle Rechenschritte hier sind ohne Datenbank – das Sammeln der Bedarfe
 * steht getrennt in collect().
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Rechnet Bedarfe über die Stückliste nach unten durch.
 */
class DemandPlanner {

	/**
	 * Größte zulässige Stücklistentiefe – wie im Auflöser.
	 */
	const MAX_DEPTH = 5;

	/**
	 * Bedarfsquellen mit ihrer Verbindlichkeit.
	 *
	 * Eine Bestellung ist verkauft, ein Sollbestand ist eine Entscheidung,
	 * ein Wunschlisteneintrag ist ein Hinweis. Sie werden getrennt
	 * ausgewiesen, damit niemand auf Verdacht die Werkstatt vollstellt.
	 *
	 * @return array
	 */
	public static function source_labels() {
		return array(
			'bestellung'  => __( 'Bestellung', 'lindenweg16' ),
			'sollbestand' => __( 'Sollbestand', 'lindenweg16' ),
			'wunschliste' => __( 'Wunschliste', 'lindenweg16' ),
			'hochrechnung' => __( 'Hochrechnung', 'lindenweg16' ),
			'warteliste'  => __( 'Warteliste', 'lindenweg16' ),
			'stueckliste' => __( 'aus Stückliste', 'lindenweg16' ),
		);
	}

	/**
	 * Fertigungstiefe je Artikel bestimmen.
	 *
	 * Tiefe 0 heißt: Der Artikel steckt in keiner Stückliste, er ist ein
	 * Endprodukt. Ein Halbzeug hat Tiefe 1, ein Rohling darunter Tiefe 2.
	 * Gerechnet wird die größte Tiefe, denn ein Rohling, der sowohl direkt
	 * als auch über ein Halbzeug gebraucht wird, muss zuletzt aufgelöst
	 * werden.
	 *
	 * @param array $bom Stückliste als parent_id => Zeilen.
	 * @return array article_id => Tiefe.
	 */
	public static function depths( array $bom ) {
		$depth = array();

		// Alle beteiligten Artikel auf Tiefe 0 setzen.
		foreach ( $bom as $parent => $rows ) {
			if ( ! isset( $depth[ (int) $parent ] ) ) {
				$depth[ (int) $parent ] = 0;
			}
			foreach ( (array) $rows as $row ) {
				$row = (array) $row;
				if ( 'artikel' === $row['child_type'] && ! isset( $depth[ (int) $row['child_id'] ] ) ) {
					$depth[ (int) $row['child_id'] ] = 0;
				}
			}
		}

		// So lange durchlaufen, bis sich nichts mehr ändert. Bei einem
		// Zirkelbezug bricht die Tiefenbegrenzung die Schleife ab.
		for ( $round = 0; $round <= self::MAX_DEPTH; $round++ ) {
			$changed = false;

			foreach ( $bom as $parent => $rows ) {
				$parent_depth = $depth[ (int) $parent ];

				foreach ( (array) $rows as $row ) {
					$row = (array) $row;
					if ( 'artikel' !== $row['child_type'] ) {
						continue;
					}
					$child = (int) $row['child_id'];
					if ( $depth[ $child ] < $parent_depth + 1 ) {
						$depth[ $child ] = $parent_depth + 1;
						$changed         = true;
					}
				}
			}

			if ( ! $changed ) {
				break;
			}
		}

		return $depth;
	}

	/**
	 * Bedarf über alle Stufen durchrechnen – reine Logik.
	 *
	 * @param array $demands Bedarfe: article_id, qty, source, label.
	 * @param array $ctx     Kontext:
	 *                       articles  => article_id => Artikelstamm,
	 *                       bom       => article_id => Stücklistenzeilen,
	 *                       stock     => article_id => verfügbarer Bestand,
	 *                       planned   => article_id => bereits in Arbeit,
	 *                       components=> component_id => Stammsatz,
	 *                       component_stock => component_id => Bestand.
	 * @return array {articles, components, warnings}
	 */
	public static function plan( array $demands, array $ctx ) {
		$articles   = isset( $ctx['articles'] ) ? (array) $ctx['articles'] : array();
		$bom        = isset( $ctx['bom'] ) ? (array) $ctx['bom'] : array();
		$stock      = isset( $ctx['stock'] ) ? (array) $ctx['stock'] : array();
		$planned    = isset( $ctx['planned'] ) ? (array) $ctx['planned'] : array();
		$warnings   = array();

		$depth = self::depths( $bom );

		// Bruttobedarf je Artikel sammeln, Herkunft mitführen.
		$gross    = array();
		$sources  = array();
		$by_color = array();

		$add = static function ( $article_id, $qty, $source, $label, $color = '', $min = 0.0 ) use ( &$gross, &$sources, &$by_color ) {
			$article_id = (int) $article_id;
			$qty        = (float) $qty;

			if ( ! $article_id || $qty <= 0 ) {
				return;
			}

			if ( ! isset( $gross[ $article_id ] ) ) {
				$gross[ $article_id ]   = 0.0;
				$sources[ $article_id ] = array();
			}

			$gross[ $article_id ] += $qty;

			// Auftrags- und Sollbestandsbedarf je Farbe getrennt führen (Formel
			// in self::net_split()). Alles andere (Stückliste, Wunschliste)
			// hat keine Farbe und rechnet gegen den freien Rest.
			if ( 'bestellung' === $source || 'sollbestand' === $source ) {
				$key = (string) $color;
				if ( ! isset( $by_color[ $article_id ][ $key ] ) ) {
					$by_color[ $article_id ][ $key ] = array( 'order' => 0.0, 'target' => 0.0 );
				}
				$by_color[ $article_id ][ $key ]['bestellung' === $source ? 'order' : 'target'] += $qty;

				// Mindestbestand (optional): bei mehreren Angaben gilt die größte.
				if ( 'sollbestand' === $source && (float) $min > 0 ) {
					$prev = isset( $by_color[ $article_id ][ $key ]['min'] ) ? (float) $by_color[ $article_id ][ $key ]['min'] : 0.0;
					$by_color[ $article_id ][ $key ]['min'] = max( $prev, (float) $min );
				}
			}

			if ( ! isset( $sources[ $article_id ][ $source ] ) ) {
				$sources[ $article_id ][ $source ] = array(
					'qty'    => 0.0,
					'labels' => array(),
				);
			}
			$sources[ $article_id ][ $source ]['qty'] += $qty;

			if ( '' !== (string) $label && ! in_array( $label, $sources[ $article_id ][ $source ]['labels'], true ) ) {
				$sources[ $article_id ][ $source ]['labels'][] = $label;
			}
		};

		foreach ( $demands as $demand ) {
			$demand = (array) $demand;
			$add(
				isset( $demand['article_id'] ) ? $demand['article_id'] : 0,
				isset( $demand['qty'] ) ? $demand['qty'] : 0,
				isset( $demand['source'] ) ? (string) $demand['source'] : 'bestellung',
				isset( $demand['label'] ) ? (string) $demand['label'] : '',
				isset( $demand['color'] ) ? (string) $demand['color'] : '',
				isset( $demand['min'] ) ? (float) $demand['min'] : 0.0
			);
		}

		// Artikel nach Fertigungstiefe abarbeiten: Erst die Endprodukte, dann
		// das, was in ihnen steckt.
		$queue = array_keys( $gross );
		$done  = array();
		$rows  = array();
		$needed_components = array();

		for ( $pass = 0; $pass <= self::MAX_DEPTH + 1 && $queue; $pass++ ) {
			// Aus der Warteschlange die flachste Stufe herausnehmen.
			$level = null;
			foreach ( $queue as $article_id ) {
				$own = isset( $depth[ $article_id ] ) ? $depth[ $article_id ] : 0;
				if ( null === $level || $own < $level ) {
					$level = $own;
				}
			}

			$batch = array();
			foreach ( $queue as $index => $article_id ) {
				if ( ( isset( $depth[ $article_id ] ) ? $depth[ $article_id ] : 0 ) === $level ) {
					$batch[] = $article_id;
					unset( $queue[ $index ] );
				}
			}
			$queue = array_values( $queue );

			foreach ( $batch as $article_id ) {
				if ( isset( $done[ $article_id ] ) ) {
					continue;
				}
				$done[ $article_id ] = true;

				$article = isset( $articles[ $article_id ] ) ? (array) $articles[ $article_id ] : array();

				if ( ! $article ) {
					$warnings[] = sprintf(
						/* translators: %d: Artikel-ID. */
						__( 'Artikel %d steht in einer Stückliste, ist aber nicht im Stamm.', 'lindenweg16' ),
						$article_id
					);
					continue;
				}

				$have    = isset( $stock[ $article_id ] ) ? (float) $stock[ $article_id ] : 0.0;
				$in_work = isset( $planned[ $article_id ] ) ? (float) $planned[ $article_id ] : 0.0;
				$split   = self::net_split(
					isset( $by_color[ $article_id ] ) ? $by_color[ $article_id ] : array(),
					$gross[ $article_id ],
					isset( $ctx['stock_color'][ $article_id ] ) ? (array) $ctx['stock_color'][ $article_id ] : null,
					$have,
					$in_work
				);
				$need    = $split['net'];

				$rows[] = array(
					'article_id'    => $article_id,
					'sku'           => isset( $article['sku'] ) ? (string) $article['sku'] : '',
					'name'          => isset( $article['name'] ) ? (string) $article['name'] : '',
					'sourcing_type' => isset( $article['sourcing_type'] ) ? (string) $article['sourcing_type'] : 'druck',
					'action'        => self::action_for( isset( $article['sourcing_type'] ) ? $article['sourcing_type'] : 'druck' ),
					'depth'         => isset( $depth[ $article_id ] ) ? (int) $depth[ $article_id ] : 0,
					'gross'         => round( $gross[ $article_id ], 3 ),
					'stock'         => round( $have, 3 ),
					'in_work'       => round( $in_work, 3 ),
					'net'           => round( $need, 3 ),
					'brutto'        => round( $split['brutto'], 3 ),
					'auftragsmenge' => round( $split['auftrag_net'], 3 ),
					'lagermenge'    => round( $split['lager_net'], 3 ),
					'colors'        => $split['colors'],
					'sources'       => $sources[ $article_id ],
				);

				// Nur was tatsächlich gefertigt werden muss, erzeugt weiter
				// unten Bedarf. Was aus dem Regal kommt, verbraucht nichts.
				if ( $need <= 0 ) {
					continue;
				}

				$children = isset( $bom[ $article_id ] ) ? (array) $bom[ $article_id ] : array();

				foreach ( $children as $child ) {
					$child = (array) $child;
					$qty   = (float) $child['qty'] * $need;

					if ( 'komponente' === $child['child_type'] ) {
						$cid = (int) $child['child_id'];
						if ( ! isset( $needed_components[ $cid ] ) ) {
							$needed_components[ $cid ] = 0.0;
						}
						$needed_components[ $cid ] += $qty;
						continue;
					}

					$cid = (int) $child['child_id'];

					if ( isset( $done[ $cid ] ) ) {
						$warnings[] = sprintf(
							/* translators: %s: Artikelnummer. */
							__( '%s wurde bereits aufgelöst, bevor sein voller Bedarf feststand – bitte die Stücklistentiefe prüfen.', 'lindenweg16' ),
							isset( $articles[ $cid ]['sku'] ) ? $articles[ $cid ]['sku'] : $cid
						);
						continue;
					}

					$add( $cid, $qty, 'stueckliste', isset( $article['sku'] ) ? (string) $article['sku'] : '' );

					if ( ! in_array( $cid, $queue, true ) ) {
						$queue[] = $cid;
					}
				}
			}
		}

		// Kleinteile gegen ihren Bestand rechnen.
		$components       = isset( $ctx['components'] ) ? (array) $ctx['components'] : array();
		$component_stock  = isset( $ctx['component_stock'] ) ? (array) $ctx['component_stock'] : array();
		$component_rows   = array();

		foreach ( $needed_components as $cid => $qty ) {
			$component = isset( $components[ $cid ] ) ? (array) $components[ $cid ] : array();
			$have      = isset( $component_stock[ $cid ] ) ? (float) $component_stock[ $cid ] : 0.0;

			$component_rows[] = array(
				'component_id' => (int) $cid,
				'code'         => isset( $component['code'] ) ? (string) $component['code'] : '',
				'name'         => isset( $component['name'] ) ? (string) $component['name'] : '',
				'gross'        => round( $qty, 3 ),
				'stock'        => round( $have, 3 ),
				'net'          => round( max( 0.0, $qty - $have ), 3 ),
			);
		}

		// Ausgabe nach Handlung und Tiefe sortieren: Was am tiefsten liegt,
		// muss zuerst entstehen.
		usort(
			$rows,
			static function ( $a, $b ) {
				if ( $a['depth'] === $b['depth'] ) {
					return strcmp( $a['sku'], $b['sku'] );
				}
				return $b['depth'] <=> $a['depth'];
			}
		);

		usort(
			$component_rows,
			static function ( $a, $b ) {
				return $b['net'] <=> $a['net'];
			}
		);

		return array(
			'articles'   => $rows,
			'components' => $component_rows,
			'warnings'   => $warnings,
		);
	}

	/**
	 * Mengenformel je Artikel und Farbe (Konzept Auftragssteuerung 3.2).
	 *
	 * Auftragsbedarf = max(0, Aufträge − physisch)
	 * frei           = max(0, physisch − Aufträge)
	 * Lagerbedarf    = max(0, Soll − frei), nur wenn frei < Mindestbestand
	 *                  oder Auftragsbedarf > 0 (sonst 0)
	 * Brutto         = Auftragsbedarf + Lagerbedarf
	 * Netto          = max(0, Brutto − geplant − laufend)
	 *
	 * Der Bestand wird genau einmal abgezogen. Farblose Restbedarfe
	 * (Stückliste, Wunschliste) rechnen gegen den Bestand, der nach Aufträgen
	 * und Sollbestand übrig bleibt. Eingeplantes deckt zuerst den
	 * Auftragsbedarf, dann den Lagerbedarf.
	 *
	 * Fehlt der Mindestbestand (oder ist er 0), gilt er als gleich dem
	 * Sollbestand – dann wird wie bisher bei jeder Lücke aufgefüllt.
	 *
	 * @param array      $colors      Farbe => {order, target, min?} (Sollbestand voll, nicht Lücke;
	 *                                min = Mindestbestand, optional).
	 * @param float      $gross       Summe aller Bedarfe des Artikels.
	 * @param array|null $stock_color Farbe => physischer Bestand; null = nur Gesamtbestand.
	 * @param float      $have        Gesamtbestand.
	 * @param float      $in_work     Bereits Eingeplantes.
	 * @return array {brutto, net, auftrag_net, lager_net, colors}
	 */
	public static function net_split( array $colors, $gross, $stock_color, $have, $in_work ) {
		if ( null === $stock_color ) {
			$sum = array( 'order' => 0.0, 'target' => 0.0, 'min' => 0.0 );
			foreach ( $colors as $c ) {
				$sum['order']  += $c['order'];
				$sum['target'] += $c['target'];
				$sum['min']    += self::min_of( $c );
			}
			$colors      = $colors ? array( '' => $sum ) : array();
			$stock_color = array( '' => (float) $have );
		}

		$demanded = 0.0;
		$auftrag  = 0.0;
		$lager    = 0.0;
		$free     = 0.0;
		$detail   = array();

		foreach ( $colors as $color => $c ) {
			$s = isset( $stock_color[ $color ] ) ? max( 0.0, (float) $stock_color[ $color ] ) : 0.0;
			$a    = max( 0.0, $c['order'] - $s );
			$frei = max( 0.0, $s - $c['order'] );
			$l    = ( $frei < self::min_of( $c ) || $a > 0 ) ? max( 0.0, $c['target'] - $frei ) : 0.0;

			$auftrag  += $a;
			$lager    += $l;
			$demanded += $c['order'] + $c['target'];
			$free     += max( 0.0, $s - $c['order'] - $c['target'] );

			$detail[ (string) $color ] = array(
				'stock'   => round( $s, 3 ),
				'auftrag' => round( $a, 3 ),
				'lager'   => round( $l, 3 ),
			);
		}

		// Farben ohne eigenen Bedarf liefern freien Bestand für Farblose.
		foreach ( $stock_color as $color => $s ) {
			if ( ! isset( $colors[ $color ] ) ) {
				$free += max( 0.0, (float) $s );
			}
		}

		$other_need = max( 0.0, ( $gross - $demanded ) - $free );
		$brutto     = $auftrag + $lager + $other_need;

		$rest      = max( 0.0, (float) $in_work );
		$auftrag_n = max( 0.0, $auftrag - $rest );
		$rest      = max( 0.0, $rest - $auftrag );
		$lager_n   = max( 0.0, $lager - $rest );
		$rest      = max( 0.0, $rest - $lager );
		$other_n   = max( 0.0, $other_need - $rest );

		return array(
			'brutto'      => $brutto,
			'net'         => $auftrag_n + $lager_n + $other_n,
			'auftrag_net' => $auftrag_n,
			'lager_net'   => $lager_n,
			'colors'      => $detail,
		);
	}

	/**
	 * Wirksamer Mindestbestand einer Farbe: fehlt er oder ist er 0, gilt der
	 * Sollbestand.
	 *
	 * @param array $c Farbe {order, target, min?}.
	 * @return float
	 */
	protected static function min_of( array $c ) {
		$min = isset( $c['min'] ) ? (float) $c['min'] : 0.0;
		return $min > 0 ? $min : (float) $c['target'];
	}

	/**
	 * Welche Handlung folgt aus dem Beschaffungsweg?
	 *
	 * @param string $sourcing Beschaffungsweg.
	 * @return string drucken, montieren oder bestellen.
	 */
	public static function action_for( $sourcing ) {
		if ( 'druck' === $sourcing ) {
			return 'drucken';
		}

		if ( in_array( $sourcing, array( 'montage', 'hybrid' ), true ) ) {
			return 'montieren';
		}

		return 'bestellen';
	}

	/**
	 * Bezeichnungen der Handlungen.
	 *
	 * @return array
	 */
	public static function action_labels() {
		return array(
			'drucken'   => __( 'drucken', 'lindenweg16' ),
			'montieren' => __( 'montieren', 'lindenweg16' ),
			'bestellen' => __( 'bestellen', 'lindenweg16' ),
		);
	}

	/**
	 * Bedarfe aus dem laufenden System sammeln.
	 *
	 * Getrennt von plan() gehalten, weil hier die Datenbank ins Spiel kommt
	 * und die Rechnung darüber prüfbar bleiben soll.
	 *
	 * @param bool $with_soft Wunsch- und Warteliste einbeziehen.
	 * @return array
	 */
	public static function collect( $with_soft = true ) {
		$demands = array();

		// Ausgelaufene Artikel erzeugen keinen Bedarf mehr - ausser aus
		// einer Bestellung. Wer vor der Stilllegung bestellt hat, bekommt
		// seine Ware; auf Vorrat wird dafuer nichts mehr gebaut.
		$aktiv = array();
		foreach ( ArticleRepository::all() as $article ) {
			$aktiv[ (int) $article['id'] ] = ArticleRepository::is_active( $article );
		}

		// Kassenprodukte erzeugen keinen Bedarf, wenn das so eingestellt ist.
		$skip = self::skipped_articles();

		$noch_aktiv = static function ( $article_id ) use ( $aktiv ) {
			return ! isset( $aktiv[ (int) $article_id ] ) || $aktiv[ (int) $article_id ];
		};

		// 1. Offene Bestellungen – das Verbindlichste, was es gibt.
		foreach ( WooIntegration::open_order_lines() as $line ) {
			if ( isset( $skip[ (int) $line['article_id'] ] ) ) {
				continue;
			}

			$demands[] = array(
				'article_id' => (int) $line['article_id'],
				'qty'        => (float) $line['qty'],
				'source'     => 'bestellung',
				'label'      => '#' . (int) $line['wc_order_id'],
				'color'      => isset( $line['color'] ) ? (string) $line['color'] : '',
			);
		}

		// 2. Unterdeckung gegenüber dem Sollbestand.
		$balances = StockRepository::balances();

		// Der volle Sollbestand geht als Bedarf hinein; der physische Bestand
		// wird erst in plan()/net_split() abgezogen, und zwar genau einmal.
		foreach ( StockRepository::targets() as $target ) {
			if ( (float) $target['target_qty'] > 0 && $noch_aktiv( $target['article_id'] ) && ! isset( $skip[ (int) $target['article_id'] ] ) ) {
				$demands[] = array(
					'article_id' => (int) $target['article_id'],
					'qty'        => (float) $target['target_qty'],
					'source'     => 'sollbestand',
					'label'      => (string) $target['color'],
					'color'      => (string) $target['color'],
					'min'        => isset( $target['min_qty'] ) ? (float) $target['min_qty'] : 0.0,
				);
			}
		}

		if ( ! $with_soft ) {
			return $demands;
		}

		// 3. Wunschliste – ein Hinweis, keine Bestellung. Sie wird getrennt
		// ausgewiesen, damit niemand auf Verdacht die Werkstatt vollstellt.
		foreach ( self::wishlist_demand() as $article_id => $count ) {
			if ( ! $noch_aktiv( $article_id ) || isset( $skip[ (int) $article_id ] ) ) {
				continue;
			}

			$demands[] = array(
				'article_id' => (int) $article_id,
				'qty'        => (float) $count,
				'source'     => 'wunschliste',
				'label'      => sprintf(
					/* translators: %d: Anzahl Merkungen. */
					__( '%d Merkungen', 'lindenweg16' ),
					(int) $count
				),
			);
		}

		return $demands;
	}

	/**
	 * Artikel, die keinen Bedarf erzeugen sollen: in der Kasse angelegte
	 * Produkte (pos_only), solange der Schalter in den Workflow-Einstellungen
	 * an ist.
	 *
	 * @return array article_id => true.
	 */
	public static function skipped_articles() {
		if ( ! class_exists( 'Lindenweg16\\Erp\\Workflow' ) || ! \Lindenweg16\Erp\Workflow::settings()['skip_pos'] ) {
			return array();
		}

		return self::pos_only_ids( ArticleRepository::all() );
	}

	/**
	 * Die Kassenprodukte unter den Artikeln – reine Regel.
	 *
	 * @param array $articles Artikelstamm.
	 * @return array article_id => true.
	 */
	public static function pos_only_ids( array $articles ) {
		$out = array();

		foreach ( $articles as $article ) {
			$article = (array) $article;

			if ( ! empty( $article['pos_only'] ) && isset( $article['id'] ) ) {
				$out[ (int) $article['id'] ] = true;
			}
		}

		return $out;
	}

	/**
	 * Bedarfe ohne die genannten Artikel – reine Regel.
	 *
	 * @param array $demands Bedarfe mit article_id.
	 * @param array $skip    article_id => true.
	 * @return array
	 */
	public static function without( array $demands, array $skip ) {
		if ( ! $skip ) {
			return $demands;
		}

		return array_values(
			array_filter(
				$demands,
				static function ( $demand ) use ( $skip ) {
					$demand = (array) $demand;

					return ! isset( $skip[ (int) ( isset( $demand['article_id'] ) ? $demand['article_id'] : 0 ) ] );
				}
			)
		);
	}

	/**
	 * Wunschlisteneinträge auf Betrieb-Artikel abbilden.
	 *
	 * Die Wunschliste kennt WooCommerce-Produkte; das Modul Betrieb kennt
	 * Artikel. Was sich nicht zuordnen lässt, wird stillschweigend
	 * übergangen – ein gemerktes Produkt ohne eigenen Artikel wird hier
	 * nicht gefertigt.
	 *
	 * @return array article_id => Anzahl.
	 */
	protected static function wishlist_demand() {
		if ( ! class_exists( 'Lindenweg16\\Modules\\Retention\\Wishlist' ) ) {
			return array();
		}

		$out = array();

		foreach ( \Lindenweg16\Modules\Retention\Wishlist::most_wished( 30 ) as $product_id => $count ) {
			$article_id = StockOwnership::article_for_product( (int) $product_id );

			if ( ! $article_id ) {
				continue;
			}

			if ( ! isset( $out[ $article_id ] ) ) {
				$out[ $article_id ] = 0;
			}
			$out[ $article_id ] += (int) $count;
		}

		return $out;
	}

	/**
	 * Kontext für plan() aus der Datenbank aufbauen.
	 *
	 * @return array
	 */
	public static function context() {
		$balances = StockRepository::balances();

		$stock       = array();
		$stock_color = array();
		foreach ( $balances as $article_id => $colors ) {
			$sum = 0.0;
			foreach ( $colors as $color => $locations ) {
				$qty = isset( $locations['lager'] ) ? (float) $locations['lager'] : 0.0;
				$sum += $qty;
				$stock_color[ (int) $article_id ][ (string) $color ] = $qty;
			}
			$stock[ (int) $article_id ] = $sum;
		}

		$components      = array();
		$component_stock = array();
		foreach ( ComponentRepository::all() as $component ) {
			$components[ (int) $component['id'] ]      = $component;
			$component_stock[ (int) $component['id'] ] = (float) $component['stock_qty'];
		}

		return array(
			'articles'        => ArticleRepository::all_by_id(),
			'bom'             => BomRepository::all_by_parent(),
			'stock'           => $stock,
			'stock_color'     => $stock_color,
			'planned'         => self::in_work(),
			'components'      => $components,
			'component_stock' => $component_stock,
		);
	}

	/**
	 * Mengen, die bereits in noch nicht abgeschlossenen Aufträgen stecken.
	 *
	 * Ohne diese Verrechnung entstünde bei jedem Aufruf ein neuer Vorschlag
	 * für dasselbe Teil, obwohl der Auftrag längst auf der Werkbank liegt.
	 *
	 * @return array article_id => Menge.
	 */
	public static function in_work() {
		$out = array();

		foreach ( WorkOrderRepository::unfinished() as $order ) {
			$id = (int) $order['article_id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = 0.0;
			}
			$out[ $id ] += (float) $order['qty_planned'];
		}

		// Platten aus dem ERP-Workflow stecken ebenfalls schon in Arbeit.
		foreach ( \Lindenweg16\Erp\RunRepository::in_work() as $id => $qty ) {
			$out[ (int) $id ] = ( isset( $out[ (int) $id ] ) ? $out[ (int) $id ] : 0.0 ) + (float) $qty;
		}

		return $out;
	}

	/**
	 * Nur die Zeilen, bei denen tatsächlich etwas zu tun ist.
	 *
	 * @param array $rows Ergebniszeilen.
	 * @return array
	 */
	public static function actionable( array $rows ) {
		return array_values(
			array_filter(
				$rows,
				static function ( $row ) {
					return $row['net'] > 0.0005;
				}
			)
		);
	}
}
