<?php
/**
 * Automatisch planen: aus dem Netto-Bedarf Platten anordnen und slicen.
 *
 * Grundlage sind die Bedarfszeilen (`SupplyDemand`). Je Artikel mit Netto > 0
 * wird die Platte dynamisch angeordnet (`Workflow::preview()` → `PlateService`)
 * und freigegeben (`Workflow::release()` → Slicing in die Warteschlange des
 * Druckers). Die Auftragsmenge („gibt Kunden frei“) und die Lagermenge
 * („füllt auf“) laufen als `auftrag`/`lager` an jeder Plattenposition mit; die
 * Warteschlange (`PlateQueue`) zieht Auftragsplatten vor.
 *
 * Fehlende Druckstammdaten (keine Datei, kein Material, kein Profil, kein
 * kompatibler Drucker) blockieren den Artikel und stehen danach in der
 * Arbeitsliste „Produktion“. Der Etikettendruck ist ausdrücklich nicht Teil
 * dieses Wegs.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\Log;
use Lindenweg16\Erp\PrinterReadiness;
use Lindenweg16\Erp\RunRepository;
use Lindenweg16\Erp\Workflow;
use Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository;
use Lindenweg16\Modules\Betrieb\Nesting\SlicingProfileRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Plant Platten für den Netto-Bedarf.
 */
class AutoPlanner {

	/**
	 * Option mit den Blockaden des letzten Laufs: Artikel => Liste {code, text}.
	 */
	const BLOCKERS_OPTION = 'lw16_auto_plan_blockers';

	/**
	 * Option: warum ein Drucker gerade keine neue Platte bekommt (Drucker => {at, reason}).
	 */
	const WAIT_OPTION = 'lw16_auto_plan_wait';

	/**
	 * Cron-Ereignis: für einen Drucker neu rechnen und planen.
	 */
	const HOOK_PRINTER = 'lw16_auto_plan_printer';

	/**
	 * Option: Bedarfsstand der letzten Prüfung im festen Rhythmus ({at, needs}).
	 */
	const RHYTHM_OPTION = 'lw16_auto_plan_rhythm';

	/**
	 * Druckstammdaten eines Artikels und die daraus folgenden Blockaden.
	 *
	 * @param int    $article_id   Artikel.
	 * @param string $demand_color Bedarfsfarbe; leer = Farbe der Revision.
	 * @return array {facts, blockers, printers, revision}
	 */
	public static function master_data( $article_id, $demand_color = '' ) {
		$article  = ArticleRepository::find( (int) $article_id );
		$revision = $article ? RevisionRepository::active_for_article( (int) $article_id ) : null;
		$material = $revision ? strtoupper( (string) $revision['material'] ) : '';
		$color    = $revision && isset( $revision['color'] ) ? (string) $revision['color'] : '';
		$wanted   = '' !== (string) $demand_color ? (string) $demand_color : $color;
		$printers = array();
		$known    = 0;

		foreach ( (array) BambuPrinterRepository::all() as $printer ) {
			if ( isset( $printer->active ) && ! (int) $printer->active ) {
				continue;
			}

			if ( ! BambuPrinterRepository::effective_bed_size( $printer ) ) {
				continue;
			}

			++$known;

			if ( '' === $material || empty( $printer->printer_model ) ) {
				continue;
			}

			// Zuerst das Profil der Bedarfsfarbe, sonst das der Revision.
			$profile = SlicingProfileRepository::find_for( $material, (string) $printer->printer_model, $wanted );

			if ( ! $profile && $wanted !== $color ) {
				$profile = SlicingProfileRepository::find_for( $material, (string) $printer->printer_model, $color );
			}

			if ( $profile ) {
				$printers[] = array(
					'printer_id' => (string) $printer->printer_id,
					'name'       => (string) $printer->name,
					'model'      => (string) $printer->printer_model,
				);
			}
		}

		$facts = array(
			'has_revision'       => (bool) $revision,
			'has_model_file'     => $revision && '' !== (string) $revision['model_file'] && '' !== ModelFile::safe_path( $revision['model_file'] ),
			'material'           => $material,
			'has_profile'        => $known ? (bool) $printers : null,
			'parts_per_plate'    => $revision ? (int) $revision['parts_per_plate'] : 0,
			'compatible_printers' => count( $printers ),
		);

		return array(
			'facts'    => $facts,
			'blockers' => ProductionAllocation::blockers( $facts ),
			'printers' => $printers,
			'revision' => $revision,
		);
	}

	/**
	 * Warum bekommt ein Drucker keine neue Platte? Drucker => {at, reason}.
	 *
	 * @return array
	 */
	public static function waiting() {
		$saved = get_option( self::WAIT_OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Planung für einen Drucker anstoßen (im Hintergrund, nicht in der Anfrage der Bridge).
	 *
	 * Gedrosselt auf einmal je 5 Minuten; „Platte frei“ umgeht die Drossel.
	 *
	 * @param string $printer_id Bambu-Drucker.
	 * @param bool   $force      Drossel ignorieren.
	 */
	public static function kick( $printer_id, $force = false ) {
		if ( empty( Workflow::settings()['auto_plan'] ) || empty( Workflow::settings()['auto_plan_jit'] ) || empty( Workflow::settings()['auto_start'] ) ) {
			return;
		}

		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}

		$key = 'lw16_jit_' . md5( (string) $printer_id );

		if ( ! $force && get_transient( $key ) ) {
			return;
		}

		set_transient( $key, 1, 5 * MINUTE_IN_SECONDS );

		if ( function_exists( 'wp_schedule_single_event' ) && ! wp_next_scheduled( self::HOOK_PRINTER, array( (string) $printer_id ) ) ) {
			wp_schedule_single_event( time(), self::HOOK_PRINTER, array( (string) $printer_id ) );

			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
		}
	}

	/**
	 * Blockaden des letzten Laufs.
	 *
	 * @return array Artikel => Liste {code, text}.
	 */
	public static function blockers() {
		$saved = get_option( self::BLOCKERS_OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Offene automatische Platten.
	 *
	 * @return int
	 */
	public static function open_auto() {
		$n = 0;

		foreach ( RunRepository::active() as $run ) {
			if ( isset( $run['origin'] ) && 'auto' === $run['origin'] ) {
				++$n;
			}
		}

		return $n;
	}

	/**
	 * Netto-Bedarf je druckbarem Artikel aus den gespeicherten Bedarfszeilen.
	 *
	 * @param array $rows Zeilen aus SupplyDemand::all().
	 * @param array $articles article_id => Artikelstamm.
	 * @return array article_id => {auftrag, lager, color}.
	 */
	public static function needs( array $rows, array $articles ) {
		$out = array();

		foreach ( $rows as $row ) {
			$id = (int) $row['article_id'];

			if ( $row['net'] <= 0.0005 || ! isset( $articles[ $id ] ) || 'druck' !== $articles[ $id ]['sourcing_type'] ) {
				continue;
			}

			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array( 'auftrag' => 0.0, 'lager' => 0.0, 'colors' => array() );
			}

			$out[ $id ]['auftrag']  += $row['net_order'];
			$out[ $id ]['lager']    += $row['net_stock'];
			$out[ $id ]['colors'][]  = (string) $row['color'];
		}

		return $out;
	}

	/**
	 * Netto-Bedarf je Artikel **und Farbe**. Eine Platte druckt ein Filament:
	 * Der Bedarf in verschiedenen Farben wird nie auf einer Platte gemischt
	 * (kein AMS-Mehrfarbdruck in den Druckstammdaten vorgesehen).
	 *
	 * @param array $rows     Zeilen aus SupplyDemand::all().
	 * @param array $articles article_id => Artikelstamm.
	 * @return array Liste {article_id, color, auftrag, lager}.
	 */
	public static function needs_by_color( array $rows, array $articles ) {
		$out = array();

		foreach ( $rows as $row ) {
			$id = (int) $row['article_id'];

			if ( $row['net'] <= 0.0005 || ! isset( $articles[ $id ] ) || 'druck' !== $articles[ $id ]['sourcing_type'] ) {
				continue;
			}

			$key = $id . '|' . (string) $row['color'];

			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array( 'article_id' => $id, 'color' => (string) $row['color'], 'auftrag' => 0.0, 'lager' => 0.0 );
			}

			$out[ $key ]['auftrag'] += $row['net_order'];
			$out[ $key ]['lager']   += $row['net_stock'];
		}

		return array_values( $out );
	}

	/**
	 * Ist eine neue Bedarfsprüfung fällig?
	 *
	 * @param int $last  Zeitpunkt der letzten Prüfung (0 = nie).
	 * @param int $now   Jetzt.
	 * @param int $hours Rhythmus in Stunden (0 = immer).
	 * @return bool
	 */
	public static function rhythm_due( $last, $now, $hours ) {
		if ( (int) $hours <= 0 || (int) $last <= 0 ) {
			return true;
		}

		return (int) $now - (int) $last >= (int) $hours * 3600;
	}

	/**
	 * Bedarf auf den Stand der letzten Prüfung begrenzen.
	 *
	 * Neuer Bedarf nach der Prüfung zählt erst bei der nächsten. Was seit der
	 * Prüfung schon geplant wurde, ist im aktuellen Netto-Bedarf abgezogen.
	 *
	 * @param array $needs    Aktueller Bedarf (needs_by_color).
	 * @param array $snapshot Bedarf der letzten Prüfung (Schlüssel Artikel|Farbe => {auftrag, lager}).
	 * @return array
	 */
	public static function limit_to_snapshot( array $needs, array $snapshot ) {
		$out = array();

		foreach ( $needs as $need ) {
			$key = (int) $need['article_id'] . '|' . (string) $need['color'];

			if ( ! isset( $snapshot[ $key ] ) ) {
				continue;
			}

			$need['auftrag'] = min( (float) $need['auftrag'], (float) $snapshot[ $key ]['auftrag'] );
			$need['lager']   = min( (float) $need['lager'], (float) $snapshot[ $key ]['lager'] );

			if ( $need['auftrag'] + $need['lager'] > 0.0005 ) {
				$out[] = $need;
			}
		}

		return $out;
	}

	/**
	 * Rhythmus anwenden: nur alle X Stunden zählt ein neuer Bedarf.
	 *
	 * @param array $needs Aktueller Bedarf (needs_by_color).
	 * @return array Bedarf, der jetzt geplant werden darf.
	 */
	public static function apply_rhythm( array $needs ) {
		$hours = (int) Workflow::settings()['auto_plan_interval_h'];

		if ( $hours <= 0 ) {
			return $needs;
		}

		$saved = get_option( self::RHYTHM_OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$last  = isset( $saved['at'] ) ? (int) $saved['at'] : 0;

		if ( self::rhythm_due( $last, time(), $hours ) ) {
			$snapshot = array();

			foreach ( $needs as $need ) {
				$snapshot[ (int) $need['article_id'] . '|' . (string) $need['color'] ] = array(
					'auftrag' => (float) $need['auftrag'],
					'lager'   => (float) $need['lager'],
				);
			}

			update_option( self::RHYTHM_OPTION, array( 'at' => time(), 'needs' => $snapshot ), false );

			return $needs;
		}

		return self::limit_to_snapshot( $needs, isset( $saved['needs'] ) ? (array) $saved['needs'] : array() );
	}

	/**
	 * Zeitpunkt der letzten Bedarfsprüfung (0 = nie).
	 *
	 * @return int
	 */
	public static function rhythm_last() {
		$saved = get_option( self::RHYTHM_OPTION, array() );

		return is_array( $saved ) && isset( $saved['at'] ) ? (int) $saved['at'] : 0;
	}

	/**
	 * Planen: Platten für alles, was netto fehlt.
	 *
	 * @return array {released, held, blocked, message}
	 */
	public static function run( $only_printer = '' ) {
		$out = array( 'released' => 0, 'held' => 0, 'blocked' => 0, 'message' => '' );
		$jit = ! empty( Workflow::settings()['auto_plan_jit'] ) && ! empty( Workflow::settings()['auto_start'] );
		$wait = (array) get_option( self::WAIT_OPTION, array() );
		$used = array();

		$articles = ArticleRepository::all_by_id();
		$needs    = self::apply_rhythm( self::needs_by_color( SupplyDemand::all(), $articles ) );
		$blocked  = array();

		if ( ! $needs ) {
			update_option( self::BLOCKERS_OPTION, array(), false );

			return $out;
		}

		// Je Drucker und Farbe die Artikel sammeln: eine Platte = ein Filament.
		$by_printer = array();

		foreach ( $needs as $need ) {
			$article_id = (int) $need['article_id'];
			$data       = self::master_data( $article_id, $need['color'] );

			if ( $data['blockers'] ) {
				$blocked[ $article_id ] = $data['blockers'];
				continue;
			}

			// Eine Platte = ein Filament und eine Qualitätsstufe (Schichthöhe).
			$quality = \Lindenweg16\Modules\Betrieb\Nesting\PlateQuality::of_article( $article_id );

			$by_printer[ $data['printers'][0]['printer_id'] . '|' . $quality . '|' . $need['color'] ][ $article_id ] = array(
				'auftrag' => $need['auftrag'],
				'lager'   => $need['lager'],
				'colors'  => array( $need['color'] ),
			);
		}

		$cap   = (int) Workflow::settings()['auto_plan_cap'];
		$slots = $cap > 0 ? max( 0, $cap - self::open_auto() ) : PHP_INT_MAX;

		// Nicht auf Vorrat: Gruppen mit Auftragsbedarf zuerst, je Drucker höchstens eine Platte.
		if ( $jit ) {
			uasort(
				$by_printer,
				static function ( $a, $b ) {
					$sa = array_sum( array_column( $a, 'auftrag' ) );
					$sb = array_sum( array_column( $b, 'auftrag' ) );

					return $sb <=> $sa;
				}
			);
		}

		foreach ( $by_printer as $group_key => $group ) {
			list( $printer_id, , $group_color ) = array_pad( explode( '|', (string) $group_key, 3 ), 3, '' );

			if ( $jit ) {
				if ( '' !== (string) $only_printer && (string) $only_printer !== $printer_id ) {
					continue;
				}

				if ( isset( $used[ $printer_id ] ) ) {
					continue;
				}

				$bambu = BambuPrinterRepository::find_by_printer_id( $printer_id );
				$gate  = $bambu ? PrinterReadiness::gate_for( $bambu ) : array( 'go' => false, 'reason' => __( 'Drucker unbekannt.', 'lindenweg16' ) );

				if ( empty( $gate['go'] ) ) {
					$wait[ $printer_id ] = array( 'at' => time(), 'reason' => (string) $gate['reason'] );
					continue;
				}

				unset( $wait[ $printer_id ] );
			} elseif ( $slots <= 0 ) {
				$out['message'] = __( 'Obergrenze offener automatischer Platten erreicht.', 'lindenweg16' );
				break;
			}

			$items = array();
			foreach ( $group as $article_id => $need ) {
				$qty = (int) ceil( $need['auftrag'] + $need['lager'] - 0.0005 );

				if ( $qty > 0 ) {
					$items[] = array( 'article_id' => $article_id, 'qty' => $qty );
				}
			}

			$preview = Workflow::preview( $items, $printer_id );

			if ( empty( $preview['ok'] ) ) {
				foreach ( array_keys( $group ) as $article_id ) {
					$blocked[ $article_id ][] = array(
						'code' => 'anordnen',
						'text' => '' !== (string) $preview['error'] ? (string) $preview['error'] : __( 'Platte konnte nicht angeordnet werden.', 'lindenweg16' ),
					);
				}
				continue;
			}

			$plates = array();
			foreach ( $preview['plates'] as $plate ) {
				$counts = array();
				foreach ( $plate['items'] as $item ) {
					$counts[ (int) $item['article_id'] ] = ( isset( $counts[ (int) $item['article_id'] ] ) ? $counts[ (int) $item['article_id'] ] : 0 ) + (int) $item['qty'];
				}
				$plates[] = array( 'id' => (int) $plate['plate_id'], 'counts' => $counts );
			}

			$needs_by_article = array();
			foreach ( $group as $article_id => $need ) {
				$needs_by_article[ $article_id ] = array( 'auftrag' => $need['auftrag'], 'lager' => $need['lager'] );
			}

			$split = ProductionAllocation::distribute( $plates, $needs_by_article );
			$pick  = ProductionAllocation::select_for_release( $split, self::open_auto(), $cap );
			$ids   = array_slice( $pick['release'], 0, $jit ? 1 : $slots );

			$out['held'] += count( $pick['held'] ) + max( 0, count( $pick['release'] ) - count( $ids ) );

			if ( ! $ids ) {
				continue;
			}

			$released = Workflow::release( $ids, false, true );

			if ( empty( $released['ok'] ) ) {
				Log::attention( 'lager', 'Automatisches Planen: ' . (string) $released['error'] );
				continue;
			}

			$by_id = array();
			foreach ( $split as $plate ) {
				$by_id[ (int) $plate['id'] ] = $plate;
			}

			foreach ( $ids as $plate_id ) {
				$run = RunRepository::find_by_plate( (int) $plate_id );

				if ( ! $run || ! isset( $by_id[ $plate_id ] ) ) {
					continue;
				}

				RunRepository::update(
					(int) $run['id'],
					array(
						'origin' => 'auto',
						'items'  => self::tag_items( (array) $run['items'], $by_id[ $plate_id ], $group, $group_color ),
					)
				);

				AuditLog::record(
					'erp_platte_automatisch_geplant',
					'run',
					(int) $run['id'],
					array( 'platte' => (int) $plate_id, 'prioritaet' => $by_id[ $plate_id ]['priority'] )
				);

				--$slots;
				++$out['released'];
				$used[ $printer_id ] = true;
			}
		}

		$out['blocked'] = count( $blocked );
		update_option( self::BLOCKERS_OPTION, $blocked, false );
		update_option( self::WAIT_OPTION, $jit ? $wait : array(), false );

		return $out;
	}

	/**
	 * Auftrags- und Lagermenge sowie Bedarfsfarbe an die Plattenpositionen schreiben.
	 *
	 * @param array $items Positionen der Platte.
	 * @param array $plate Verteilung aus ProductionAllocation::distribute().
	 * @param array  $group Netto-Bedarf der Artikel (mit Farben).
	 * @param string $color Filamentfarbe der Platte (leer = Revisionsfarbe bleibt).
	 * @return array
	 */
	public static function tag_items( array $items, array $plate, array $group, $color = '' ) {
		$split = array();

		foreach ( (array) $plate['items'] as $row ) {
			$split[ (int) $row['article_id'] ] = $row;
		}

		foreach ( $items as $i => $item ) {
			$id = (int) $item['article_id'];

			if ( isset( $split[ $id ] ) ) {
				$items[ $i ]['auftrag'] = (float) $split[ $id ]['auftrag'];
				$items[ $i ]['lager']   = (float) $split[ $id ]['lager'];
			}

			$colors = isset( $group[ $id ]['colors'] ) ? array_values( array_unique( (array) $group[ $id ]['colors'] ) ) : array();

			// Bei mehreren Bedarfsfarben bleibt die Farbe offen; SupplyDemand::compute() verteilt dann nach Rest.
			$items[ $i ]['stock_color'] = 1 === count( $colors ) ? (string) $colors[0] : '';

			// Die Platte druckt in der Bedarfsfarbe (ein Filament je Platte).
			if ( '' !== (string) $color ) {
				$items[ $i ]['color'] = (string) $color;
			}
		}

		return $items;
	}
}
