<?php
/**
 * Automatische Nachproduktion – reine Rechenlogik.
 *
 * Hier steht alles, was die automatische Nachproduktion entscheidet, ohne
 * Datenbank, ohne WordPress und ohne Uhrzeit: Wie viel fehlt je Artikel und
 * Farbe (Bedarfszeile), wie verteilt sich das auf die Platten (Auftrags- vor
 * Lagermenge), welche Platten werden freigegeben, was hält eine Platte auf
 * (fehlende Druckstammdaten) und in welchem Zustand steht sie gerade.
 *
 * Fachkonzept: docs/konzept/auftragssteuerung.md, Kapitel 3.2 und 3.5.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Bedarfszeile, Plattenverteilung, Freigabe, Blockaden und Plattenzustand.
 */
class ProductionAllocation {

	/**
	 * Bedarfszeile je Artikel und Farbe.
	 *
	 * Auftragsbedarf = max(0, Aufträge − Bestand)
	 * frei           = max(0, Bestand − Aufträge)
	 * Lagerbedarf    = max(0, Soll − frei), nur wenn frei < Mindestbestand
	 *                  oder Auftragsbedarf > 0
	 * Brutto         = Auftragsbedarf + Lagerbedarf
	 * Netto          = max(0, Brutto − geplant − laufend)
	 *
	 * Gerechnet wird mit DemandPlanner::net_split(), damit beide Stellen
	 * dieselben Zahlen liefern. Eingeplantes deckt zuerst den Auftragsbedarf,
	 * dann den Lagerbedarf. Weil die Zeile jedes Mal aus dem Ist-Stand neu
	 * entsteht, wird nichts doppelt eingeplant.
	 *
	 * @param float $order   Bedarf offener Aufträge.
	 * @param float $stock   Physischer Bestand.
	 * @param float $target  Sollbestand (frei).
	 * @param float $min     Mindestbestand; 0 = wie Sollbestand.
	 * @param float $planned Bereits eingeplant (Platte noch nicht im Druck).
	 * @param float $running Laufend (im Druck).
	 * @return array {auftrag, lager, brutto, geplant, laufend, netto, auftrag_net, lager_net}
	 */
	public static function demand_row( $order, $stock, $target, $min, $planned, $running ) {
		$order   = max( 0.0, (float) $order );
		$stock   = max( 0.0, (float) $stock );
		$target  = max( 0.0, (float) $target );
		$min     = max( 0.0, (float) $min );
		$planned = max( 0.0, (float) $planned );
		$running = max( 0.0, (float) $running );

		$colors = array(
			'' => array(
				'order'  => $order,
				'target' => $target,
				'min'    => $min,
			),
		);
		$split  = DemandPlanner::net_split( $colors, $order + $target, array( '' => $stock ), $stock, $planned + $running );
		$detail = $split['colors'][''];

		return array(
			'auftrag'     => round( max( 0.0, $detail['auftrag'] ), 3 ),
			'lager'       => round( max( 0.0, $detail['lager'] ), 3 ),
			'brutto'      => round( max( 0.0, $split['brutto'] ), 3 ),
			'geplant'     => round( $planned, 3 ),
			'laufend'     => round( $running, 3 ),
			'netto'       => round( max( 0.0, $split['net'] ), 3 ),
			'auftrag_net' => round( max( 0.0, $split['auftrag_net'] ), 3 ),
			'lager_net'   => round( max( 0.0, $split['lager_net'] ), 3 ),
		);
	}

	/**
	 * Netto-Mengen auf Platten verteilen.
	 *
	 * Die Auftragsmengen (Priorität „gibt Kunden frei“) gehen auf die
	 * frühesten Platten, der Rest jeder Platte ist Lagermenge („füllt auf“).
	 * Stücke über den Bedarf hinaus (Überhang durch die Anordnung) zählen
	 * ebenfalls als Lager. Je Stück gilt auftrag + lager = qty.
	 *
	 * @param array $plates Platten in Reihenfolge, je {id, counts: article_id => qty}.
	 * @param array $needs  article_id => {auftrag, lager} (Netto-Mengen).
	 * @return array Platten je {id, items: [{article_id, qty, auftrag, lager}], priority, auftrag, lager};
	 *               Platten mit Auftragsmenge zuerst, sonst Eingangsreihenfolge.
	 */
	public static function distribute( array $plates, array $needs ) {
		$open = array();
		foreach ( $needs as $article_id => $need ) {
			$need                       = (array) $need;
			$open[ (int) $article_id ] = isset( $need['auftrag'] ) ? max( 0.0, (float) $need['auftrag'] ) : 0.0;
		}

		$result = array();
		foreach ( array_values( $plates ) as $index => $plate ) {
			$plate  = (array) $plate;
			$counts = isset( $plate['counts'] ) ? (array) $plate['counts'] : array();
			$items  = array();
			$sum_a  = 0.0;
			$sum_l  = 0.0;

			foreach ( $counts as $article_id => $qty ) {
				$article_id = (int) $article_id;
				$qty        = max( 0.0, (float) $qty );
				if ( ! $article_id || $qty <= 0 ) {
					continue;
				}

				$rest    = isset( $open[ $article_id ] ) ? $open[ $article_id ] : 0.0;
				$auftrag = min( $qty, $rest );
				$lager   = $qty - $auftrag;
				if ( isset( $open[ $article_id ] ) ) {
					$open[ $article_id ] = $rest - $auftrag;
				}

				$items[] = array(
					'article_id' => $article_id,
					'qty'        => round( $qty, 3 ),
					'auftrag'    => round( $auftrag, 3 ),
					'lager'      => round( $lager, 3 ),
				);
				$sum_a  += $auftrag;
				$sum_l  += $lager;
			}

			$result[] = array(
				'id'       => isset( $plate['id'] ) ? $plate['id'] : $index,
				'items'    => $items,
				'priority' => $sum_a > 0 ? 'auftrag' : 'lager',
				'auftrag'  => round( $sum_a, 3 ),
				'lager'    => round( $sum_l, 3 ),
				'_index'   => $index,
			);
		}

		usort( $result, array( __CLASS__, 'compare_priority' ) );

		foreach ( $result as &$row ) {
			unset( $row['_index'] );
		}
		unset( $row );

		return $result;
	}

	/**
	 * Welche automatischen Platten werden jetzt freigegeben?
	 *
	 * Auftragsplatten haben Vorrang. Es werden höchstens
	 * max(0, Obergrenze − offene automatische Platten) freigegeben.
	 *
	 * @param array $plates    Platten wie aus distribute().
	 * @param int   $open_auto Bereits offene automatische Platten.
	 * @param int   $cap       Obergrenze offener automatischer Platten; 0 = unbegrenzt.
	 * @return array {release: ids in Priorität, held: ids}
	 */
	public static function select_for_release( array $plates, $open_auto, $cap ) {
		$rows = array();
		foreach ( array_values( $plates ) as $index => $plate ) {
			$plate  = (array) $plate;
			$rows[] = array(
				'id'       => isset( $plate['id'] ) ? $plate['id'] : $index,
				'priority' => self::plate_priority( $plate ),
				'_index'   => $index,
			);
		}
		usort( $rows, array( __CLASS__, 'compare_priority' ) );

		$cap   = (int) $cap;
		$slots = $cap > 0 ? max( 0, $cap - max( 0, (int) $open_auto ) ) : count( $rows );

		$out = array( 'release' => array(), 'held' => array() );
		foreach ( $rows as $i => $row ) {
			$out[ $i < $slots ? 'release' : 'held' ][] = $row['id'];
		}

		return $out;
	}

	/**
	 * Fehlende Druckstammdaten, die eine automatische Platte verhindern.
	 *
	 * Ohne Revision lassen sich Datei, Material, Profil und Teile je Platte
	 * nicht sinnvoll prüfen – dann wird nur die fehlende Revision gemeldet
	 * (der Druckerabgleich bleibt).
	 *
	 * @param array $facts {has_revision, has_model_file, material, has_profile (bool|null),
	 *                     parts_per_plate, compatible_printers}.
	 * @return array Liste von {code, text}, Reihenfolge fest.
	 */
	public static function blockers( array $facts ) {
		$out = array();

		if ( empty( $facts['has_revision'] ) ) {
			$out[] = array(
				'code' => 'keine_revision',
				'text' => 'Keine freigegebene Druckrevision – in der Produktakte anlegen',
			);
		} else {
			if ( empty( $facts['has_model_file'] ) ) {
				$out[] = array(
					'code' => 'keine_datei',
					'text' => 'Keine Druckdatei hinterlegt – in der Produktakte ergänzen',
				);
			}
			if ( ! isset( $facts['material'] ) || '' === trim( (string) $facts['material'] ) ) {
				$out[] = array(
					'code' => 'kein_material',
					'text' => 'Kein Material festgelegt – in der Produktakte ergänzen',
				);
			}
			if ( array_key_exists( 'has_profile', $facts ) && false === $facts['has_profile'] ) {
				$out[] = array(
					'code' => 'kein_profil',
					'text' => 'Kein passendes Druckprofil – Profil für Material und Drucker anlegen',
				);
			}
			if ( ! isset( $facts['parts_per_plate'] ) || (int) $facts['parts_per_plate'] < 1 ) {
				$out[] = array(
					'code' => 'keine_platte',
					'text' => 'Teile je Platte unbekannt – Platte einmal anordnen oder Anzahl eintragen',
				);
			}
		}

		if ( ! isset( $facts['compatible_printers'] ) || (int) $facts['compatible_printers'] < 1 ) {
			$out[] = array(
				'code' => 'kein_drucker',
				'text' => 'Kein passender Drucker – Drucker für dieses Material freischalten',
			);
		}

		return $out;
	}

	/**
	 * Hat die Platte Auftragspriorität („gibt Kunden frei“)?
	 *
	 * Items mit `auftrag`/`lager` entscheiden selbst (auftrag > 0). Ältere
	 * Items ohne diese Schlüssel zählen als Auftrag, wenn ihr Artikel in
	 * $order_articles steht.
	 *
	 * @param array $items          Items je {article_id, qty, auftrag?, lager?}.
	 * @param array $order_articles article_id => true für Artikel mit offenem Auftragsbedarf.
	 * @return bool
	 */
	public static function is_order_plate( array $items, array $order_articles ) {
		foreach ( $items as $item ) {
			$item = (array) $item;

			if ( array_key_exists( 'auftrag', $item ) || array_key_exists( 'lager', $item ) ) {
				if ( isset( $item['auftrag'] ) && (float) $item['auftrag'] > 0 ) {
					return true;
				}
				continue;
			}

			$article_id = isset( $item['article_id'] ) ? (int) $item['article_id'] : 0;
			if ( $article_id && ! empty( $order_articles[ $article_id ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Zustand einer automatischen Platte und nächster Schritt.
	 *
	 * Zustände: geplant, slicing, slice_fehler, bereit, druckt, unklar,
	 * fehlgeschlagen, abraeumen, fertig. `blocked` heißt: Es geht erst
	 * weiter, wenn jemand ein Problem behebt (slice_fehler, unklar).
	 * „Platte frei melden“ und das Abräumen folgen in Etappe 4; hier werden
	 * die Zustände nur benannt.
	 *
	 * @param string      $run_status   Zustand des Laufs (RunFlow: freigegeben, ruesten, druckt, zu_melden, erledigt, abgebrochen).
	 * @param string      $plate_status Plattendatei (PlateJobRepository: entworfen, wird_geslict, geslict, fehlgeschlagen).
	 * @param string|null $job_status   Bambu-Auftrag (BambuJobRepository::STATUSES) oder null.
	 * @param string|null $slice_error  Fehlermeldung des letzten Slicing-Laufs oder leer.
	 * @return array {state, next, blocked}
	 */
	public static function stage( $run_status, $plate_status, $job_status, $slice_error ) {
		$run   = (string) $run_status;
		$plate = (string) $plate_status;
		$job   = (string) $job_status;
		$error = trim( (string) $slice_error );

		if ( 'erledigt' === $run ) {
			return self::stage_row( 'fertig', 'Nichts zu tun' );
		}
		if ( 'abgebrochen' === $run ) {
			return self::stage_row( 'fehlgeschlagen', 'Restbedarf wird neu gerechnet' );
		}
		if ( 'zu_melden' === $run ) {
			return self::stage_row( 'abraeumen', 'Platte abräumen und Gutteile zählen' );
		}

		switch ( $job ) {
			case 'claimed':
			case 'uploading':
				return self::stage_row( 'druckt', 'Wird an den Drucker übertragen' );
			case 'printing':
				return self::stage_row( 'druckt', 'Druck läuft' );
			case 'unklar':
				return self::stage_row( 'unklar', 'Am Drucker nachsehen und von Hand klären', true );
			case 'completed':
				return self::stage_row( 'abraeumen', 'Platte abräumen und Gutteile zählen' );
			case 'failed':
			case 'cancelled':
				return self::stage_row( 'fehlgeschlagen', 'Restbedarf neu gerechnet – Platte abräumen und mit 0 gut melden' );
		}

		if ( 'druckt' === $run ) {
			return self::stage_row( 'druckt', 'Druck läuft' );
		}
		if ( 'wird_geslict' === $plate ) {
			return self::stage_row( 'slicing', 'Slicing läuft' );
		}
		if ( 'fehlgeschlagen' === $plate || ( '' !== $error && 'geslict' !== $plate ) ) {
			return self::stage_row( 'slice_fehler', 'Profil/Datei prüfen', true );
		}
		if ( 'geslict' === $plate ) {
			return self::stage_row( 'bereit', 'Platte frei melden' );
		}

		return self::stage_row( 'geplant', 'Anordnen und slicen' );
	}

	/**
	 * Zeile für stage().
	 *
	 * @param string $state   Zustand.
	 * @param string $next    Nächster Schritt.
	 * @param bool   $blocked Wartet auf Problemlösung.
	 * @return array
	 */
	protected static function stage_row( $state, $next, $blocked = false ) {
		return array(
			'state'   => $state,
			'next'    => $next,
			'blocked' => (bool) $blocked,
		);
	}

	/**
	 * Priorität einer Platte: Feld `priority`, sonst Auftragsmenge > 0.
	 *
	 * @param array $plate Platte.
	 * @return string auftrag oder lager.
	 */
	protected static function plate_priority( array $plate ) {
		if ( isset( $plate['priority'] ) && in_array( $plate['priority'], array( 'auftrag', 'lager' ), true ) ) {
			return $plate['priority'];
		}
		if ( isset( $plate['auftrag'] ) && (float) $plate['auftrag'] > 0 ) {
			return 'auftrag';
		}
		if ( isset( $plate['items'] ) && self::is_order_plate( (array) $plate['items'], array() ) ) {
			return 'auftrag';
		}
		return 'lager';
	}

	/**
	 * Sortierung: Auftragsplatten zuerst, sonst stabil nach Eingang.
	 *
	 * @param array $a Platte mit priority und _index.
	 * @param array $b Platte mit priority und _index.
	 * @return int
	 */
	protected static function compare_priority( $a, $b ) {
		$pa = 'auftrag' === $a['priority'] ? 0 : 1;
		$pb = 'auftrag' === $b['priority'] ? 0 : 1;
		if ( $pa !== $pb ) {
			return $pa - $pb;
		}
		return $a['_index'] - $b['_index'];
	}
}
