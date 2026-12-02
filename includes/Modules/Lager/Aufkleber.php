<?php
/**
 * Karton-Aufkleber in Pickreihenfolge, sobald eine Auftrags-Pickliste entsteht
 * (Lager-Hub oder automatische Pickliste je Bestellung).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\Log;
use Lindenweg16\Core\Scheduler;
use Lindenweg16\Erp\Workflow;
use Lindenweg16\Modules\Betrieb\ArticleRepository;
use Lindenweg16\Modules\Betrieb\LabelPdf;
use Lindenweg16\Modules\Betrieb\LabelSheet;
use Lindenweg16\Modules\Betrieb\PicklistRepository;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrintQueueService;

/**
 * Druckt für eine Pickliste je Stück ein Produktetikett.
 *
 * Bisher wurde jeder Modul-Aufkleber einzeln über die Produktseite
 * gedruckt. Jetzt geht beim Anlegen einer Auftrags-Pickliste ein einziger
 * Druckjob mit allen Aufklebern an den Etikettendrucker, in der
 * Reihenfolge der Liste: Was als Nächstes gepickt wird, liegt als Nächstes
 * im Ausgabefach.
 *
 * Gedruckt wird das Produktetikett, wie es die Produktseite druckt
 * (LabelPdf::product_labels(), Rolle und Drucker aus Profilmenü →
 * Etikettendrucker). Nur Artikel mit Shop-Produkt bekommen einen Aufkleber.
 *
 * Das PDF entsteht im Hintergrund (Action Scheduler), nie im Statuswechsel
 * der Bestellung selbst – der Zahlungsrückruf bleibt so schnell wie bisher.
 * Eine Marke an der Liste verhindert einen zweiten automatischen Druck;
 * nachdrucken geht von Hand über die ERP-Seite Lager-Hub.
 */
class Aufkleber {

	/**
	 * Hintergrund-Hook.
	 */
	const HOOK = 'lw16_lager_aufkleber';

	/**
	 * Höchstzahl Aufkleber je Druckjob.
	 */
	const MAX = 50;

	/**
	 * Quelle in der Druckwarteschlange.
	 */
	const QUELLE = 'pick_aufkleber';

	/**
	 * Option mit den schon automatisch bedruckten Listen (autoload = no).
	 */
	const OPTION = 'lw16_lager_aufkleber_gedruckt';

	/**
	 * Wie viele gemerkte Listen höchstens behalten werden.
	 */
	const MERKEN = 500;

	/**
	 * Reihenfolge der Aufkleber – reine Regel.
	 *
	 * Je Position so viele Aufkleber wie Stück (angefangene Stücke zählen
	 * ganz), in der Reihenfolge der Positionen. Positionen ohne Shop-Produkt
	 * fallen weg (Halbzeuge, Kleinteile).
	 *
	 * @param array $positionen [{article_id, qty_required, sort_order}].
	 * @param array $artikel    article_id => {wc_product_id}.
	 * @param int   $max        Höchstzahl.
	 * @return array {ids, gekappt}
	 */
	public static function folge( array $positionen, array $artikel, $max = self::MAX ) {
		usort(
			$positionen,
			static function ( $a, $b ) {
				return array( (int) ( isset( $a['sort_order'] ) ? $a['sort_order'] : 0 ), (int) ( isset( $a['id'] ) ? $a['id'] : 0 ) )
					<=> array( (int) ( isset( $b['sort_order'] ) ? $b['sort_order'] : 0 ), (int) ( isset( $b['id'] ) ? $b['id'] : 0 ) );
			}
		);

		$ids     = array();
		$gekappt = false;

		foreach ( $positionen as $p ) {
			$aid = (int) $p['article_id'];

			// Kleinteile tragen eine Komponenten-ID, keine Artikel-ID.
			if ( isset( $p['item_type'] ) && 'komponente' === $p['item_type'] ) {
				continue;
			}

			if ( ! isset( $artikel[ $aid ] ) || (int) $artikel[ $aid ]['wc_product_id'] < 1 ) {
				continue;
			}

			$stueck = (int) ceil( max( 0.0, (float) $p['qty_required'] ) - 0.0001 );

			for ( $i = 0; $i < $stueck; $i++ ) {
				if ( count( $ids ) >= $max ) {
					$gekappt = true;
					break 2;
				}
				$ids[] = $aid;
			}
		}

		return array(
			'ids'     => $ids,
			'gekappt' => $gekappt,
		);
	}

	/**
	 * Wurde die Liste schon automatisch bedruckt? – reine Regel.
	 *
	 * @param array $gemerkt Liste der IDs.
	 * @param int   $liste   Listen-ID.
	 * @return bool
	 */
	public static function schon( array $gemerkt, $liste ) {
		return in_array( (int) $liste, array_map( 'intval', $gemerkt ), true );
	}

	/**
	 * Liste merken, älteste zuerst vergessen – reine Regel.
	 *
	 * @param array $gemerkt Liste der IDs.
	 * @param int   $liste   Listen-ID.
	 * @param int   $max     Höchstzahl.
	 * @return int[]
	 */
	public static function merken( array $gemerkt, $liste, $max = self::MERKEN ) {
		$gemerkt   = array_values( array_diff( array_map( 'intval', $gemerkt ), array( (int) $liste ) ) );
		$gemerkt[] = (int) $liste;

		return array_slice( $gemerkt, -max( 1, (int) $max ) );
	}

	/**
	 * Nach dem Anlegen einer Auftrags-Pickliste: Druck im Hintergrund einplanen.
	 *
	 * @param int $liste Listen-ID.
	 */
	public static function einplanen( $liste ) {
		if ( ! Einstellungen::get( 'aufkleber_auto' ) || $liste < 1 ) {
			return;
		}

		Scheduler::enqueue_async( self::HOOK, array( 'liste' => (int) $liste ) );
	}

	/**
	 * Hintergrund-Job: automatisch drucken, höchstens einmal je Liste.
	 *
	 * @param int $liste Listen-ID.
	 */
	public static function auto( $liste ) {
		$liste   = (int) $liste;
		$gemerkt = get_option( self::OPTION, array() );
		$gemerkt = is_array( $gemerkt ) ? $gemerkt : array();

		if ( self::schon( $gemerkt, $liste ) ) {
			return;
		}

		$r = self::drucken( $liste );

		// Auch „nichts zu drucken“ merken: Ein zweiter Lauf fände dasselbe.
		if ( $r['ok'] || 'nichts' === $r['grund'] ) {
			$neu = self::merken( $gemerkt, $liste );
			if ( false === get_option( self::OPTION, false ) ) {
				add_option( self::OPTION, $neu, '', 'no' );
			} else {
				update_option( self::OPTION, $neu, false );
			}
		}

		if ( ! $r['ok'] && 'nichts' !== $r['grund'] ) {
			Log::error( 'lager', 'Aufkleber zu Pickliste #' . $liste . ' nicht gedruckt: ' . $r['message'], array( 'liste' => $liste ) );
		}
	}

	/**
	 * Alle Aufkleber einer Liste als einen Druckjob an den Etikettendrucker.
	 *
	 * @param int $liste Listen-ID.
	 * @return array {ok, grund, message, anzahl?, job_id?}
	 */
	public static function drucken( $liste ) {
		$settings = Workflow::settings();

		if ( '' === (string) $settings['label_printer'] ) {
			return self::nein( 'kein_drucker', __( 'Kein Etikettendrucker eingestellt (Profilmenü → Etikettendrucker).', 'lindenweg16' ) );
		}

		$positionen = PicklistRepository::items( (int) $liste );
		$artikel    = array();

		foreach ( $positionen as $p ) {
			$aid = (int) $p['article_id'];
			if ( $aid > 0 && ! isset( $artikel[ $aid ] ) && ( ! isset( $p['item_type'] ) || 'komponente' !== $p['item_type'] ) ) {
				$a               = ArticleRepository::find( $aid );
				$artikel[ $aid ] = $a ? array( 'wc_product_id' => (int) $a['wc_product_id'] ) : array( 'wc_product_id' => 0 );
			}
		}

		$folge = self::folge( $positionen, $artikel );

		if ( ! $folge['ids'] ) {
			return self::nein( 'nichts', __( 'Die Liste enthält kein Shop-Produkt – es gibt keinen Aufkleber zu drucken.', 'lindenweg16' ) );
		}

		// Je Stück neu holen: Ein umgewandeltes Produktfoto wird nach dem Einbetten gelöscht.
		$labels = array();
		foreach ( $folge['ids'] as $aid ) {
			$l = LabelPdf::product_labels( array( $aid ) );
			if ( $l ) {
				$labels[] = $l[0];
			}
		}

		$pdf = $labels ? LabelPdf::build_roll( $labels, $settings['label_roll'] ) : null;

		if ( ! $pdf ) {
			return self::nein( 'nichts', __( 'Für die Artikel der Liste gibt es kein Shop-Produkt mehr.', 'lindenweg16' ) );
		}

		$roll   = LabelSheet::roll( $settings['label_roll'] );
		$quer   = LabelSheet::is_landscape( $roll );
		$breite = $quer ? (float) $roll['h'] : (float) $roll['w'];
		$hoehe  = $quer ? (float) $roll['w'] : (float) $roll['h'];
		$job    = PrintQueueService::enqueue_pdf_labels( $settings['label_printer'], $pdf->output(), self::QUELLE, $breite, $hoehe, $settings['label_roll'] );

		if ( ! $job ) {
			return self::nein( 'druckjob', __( 'Der Druckjob konnte nicht angelegt werden – ist der Etikettendrucker richtig eingestellt?', 'lindenweg16' ) );
		}

		AuditLog::record( 'pick_aufkleber_gedruckt', 'picklist', (int) $liste, array( 'anzahl' => count( $labels ), 'job_id' => (int) $job ) );

		$text = sprintf(
			/* translators: %d: Anzahl Aufkleber. */
			_n( '%d Aufkleber geht an den Etikettendrucker.', '%d Aufkleber gehen an den Etikettendrucker.', count( $labels ), 'lindenweg16' ),
			count( $labels )
		);

		if ( $folge['gekappt'] ) {
			/* translators: %d: Höchstzahl. */
			$text .= ' ' . sprintf( __( 'Mehr als %d Stück: Den Rest bitte von der Produktseite drucken.', 'lindenweg16' ), self::MAX );
		}

		return array(
			'ok'      => true,
			'grund'   => '',
			'message' => $text,
			'anzahl'  => count( $labels ),
			'job_id'  => (int) $job,
		);
	}

	/**
	 * Ergebnis ohne Druck.
	 *
	 * @param string $grund   Kennung.
	 * @param string $message Text.
	 * @return array
	 */
	protected static function nein( $grund, $message ) {
		return array(
			'ok'      => false,
			'grund'   => $grund,
			'message' => $message,
		);
	}
}
