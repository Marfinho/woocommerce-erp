<?php
/**
 * Etappe 4: „Platte frei“ als einmaliges Token, Farbtrennung, Ausschuss → Restbedarf.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\AutoPlanner;
use Lindenweg16\Modules\Betrieb\Bambu\BambuJobRepository;
use Lindenweg16\Modules\Betrieb\Bambu\BedReleaseRepository;
use Lindenweg16\Modules\Betrieb\OrderIntake;
use Lindenweg16\Modules\Betrieb\SupplyDemand;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type, $gmt = 0 ) { // phpcs:ignore
		return '2026-12-19 10:00:00';
	}
}

foreach ( array( 'Modules/Betrieb/Bambu/BedReleaseRepository', 'Modules/Betrieb/Bambu/BambuJobRepository' ) as $lw16_file ) {
	require_once dirname( __DIR__ ) . '/includes/' . $lw16_file . '.php';
}

/**
 * Datenbank im Speicher mit genau den Anfragen, die Freigabe und Claim stellen.
 */
class Lw16FreigabeDb { // phpcs:ignore
	public $prefix    = 'wp_';
	public $insert_id = 0;
	public $releases  = array(); // id => {printer_id, consumed_by_job, voided_at}.
	public $jobs      = array(); // id => {printer_id, status, attempts}.
	public $display   = array();

	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[dsf]/',
			static function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ];
				return '%s' === $m[0] ? "'" . $v . "'" : (string) $v;
			},
			$sql
		);
	}

	public function get_col( $sql ) {
		$out = array();
		foreach ( $this->display as $printer_id => $clear ) {
			if ( 1 === (int) $clear ) {
				$out[] = $printer_id;
			}
		}
		return $out;
	}

	public function get_row( $sql ) {
		if ( false !== strpos( $sql, 'bed_releases' ) ) {
			preg_match( "/printer_id = '([^']*)'/", $sql, $m );
			foreach ( $this->releases as $id => $r ) {
				if ( $r['printer_id'] === $m[1] && null === $r['consumed_by_job'] && null === $r['voided_at'] ) {
					return (object) ( array( 'id' => $id ) + $r );
				}
			}
		}
		return null;
	}

	public function insert( $table, $data ) {
		$this->insert_id                    = count( $this->releases ) + 1;
		$this->releases[ $this->insert_id ] = array( 'printer_id' => $data['printer_id'], 'consumed_by_job' => null, 'voided_at' => null );
		return 1;
	}

	public function update( $table, $data, $where ) {
		if ( isset( $data['bed_clear'] ) ) {
			$this->display[ $where['printer_id'] ] = $data['bed_clear'];
		}
		return 1;
	}

	public function query( $sql ) {
		// Freigabe verbrauchen.
		if ( false !== strpos( $sql, 'SET consumed_by_job' ) ) {
			preg_match( "/SET consumed_by_job = (\d+).*printer_id = '([^']*)'/s", $sql, $m );
			foreach ( $this->releases as $id => $r ) {
				if ( $r['printer_id'] === $m[2] && null === $r['consumed_by_job'] && null === $r['voided_at'] ) {
					$this->releases[ $id ]['consumed_by_job'] = (int) $m[1];
					return 1;
				}
			}
			return 0;
		}
		if ( false !== strpos( $sql, 'SET voided_at' ) ) {
			preg_match( "/printer_id = '([^']*)'/", $sql, $m );
			$n = 0;
			foreach ( $this->releases as $id => $r ) {
				if ( $r['printer_id'] === $m[1] && null === $r['consumed_by_job'] && null === $r['voided_at'] ) {
					$this->releases[ $id ]['voided_at'] = 'jetzt';
					++$n;
				}
			}
			return $n;
		}
		// Job claimen.
		if ( false !== strpos( $sql, "SET status = 'claimed'" ) ) {
			preg_match( "/id = (\d+) AND printer_id = '([^']*)' AND status = 'queued'/", $sql, $m );
			$id = (int) $m[1];
			if ( isset( $this->jobs[ $id ] ) && 'queued' === $this->jobs[ $id ]['status'] && $this->jobs[ $id ]['printer_id'] === $m[2] ) {
				$this->jobs[ $id ]['status'] = 'claimed';
				++$this->jobs[ $id ]['attempts'];
				return 1;
			}
			return 0;
		}
		// Claim zurücknehmen.
		if ( false !== strpos( $sql, "SET status = 'queued'" ) ) {
			preg_match( "/id = (\d+) AND printer_id = '([^']*)' AND status = 'claimed'/", $sql, $m );
			$id = (int) $m[1];
			if ( isset( $this->jobs[ $id ] ) && 'claimed' === $this->jobs[ $id ]['status'] ) {
				$this->jobs[ $id ]['status'] = 'queued';
				--$this->jobs[ $id ]['attempts'];
				return 1;
			}
			return 0;
		}
		return 0;
	}
}

class PlattenfreigabeTest extends TestCase {

	/** @var Lw16FreigabeDb */
	private $db;

	protected function setUp(): void {
		$this->db        = new Lw16FreigabeDb();
		$GLOBALS['wpdb'] = $this->db;
		$this->db->jobs  = array(
			1 => array( 'printer_id' => 'x1c_1', 'status' => 'queued', 'attempts' => 0 ),
			2 => array( 'printer_id' => 'x1c_1', 'status' => 'queued', 'attempts' => 0 ),
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	public function test_doppelklick_legt_nur_eine_freigabe_an() {
		$a = BedReleaseRepository::issue( 'x1c_1' );
		$b = BedReleaseRepository::issue( 'x1c_1' );

		$this->assertSame( $a, $b );
		$this->assertCount( 1, $this->db->releases );
	}

	public function test_ohne_freigabe_kein_job() {
		$this->assertFalse( BambuJobRepository::claim( 1, 'x1c_1' ) );
		// Der Claim ist zurückgenommen: Job wartet unverändert, Versuche zurückgesetzt.
		$this->assertSame( 'queued', $this->db->jobs[1]['status'] );
		$this->assertSame( 0, $this->db->jobs[1]['attempts'] );
	}

	public function test_eine_freigabe_autorisiert_genau_einen_druck() {
		BedReleaseRepository::issue( 'x1c_1' );

		$this->assertTrue( BambuJobRepository::claim( 1, 'x1c_1' ) );
		$this->assertSame( 1, $this->db->releases[1]['consumed_by_job'] );

		// Zweiter Job ohne neue Freigabe: nichts.
		$this->assertFalse( BambuJobRepository::claim( 2, 'x1c_1' ) );
		$this->assertSame( 'queued', $this->db->jobs[2]['status'] );
	}

	public function test_doppelter_claim_verbraucht_keine_zweite_freigabe() {
		BedReleaseRepository::issue( 'x1c_1' );
		$this->assertTrue( BambuJobRepository::claim( 1, 'x1c_1' ) );

		// Neue Freigabe liegt bereit (z. B. zweiter Klick nach dem Verbrauch).
		BedReleaseRepository::issue( 'x1c_1' );

		// Wiederholter Request für denselben Job: scheitert am Job, die neue Freigabe bleibt offen.
		$this->assertFalse( BambuJobRepository::claim( 1, 'x1c_1' ) );
		$this->assertNotNull( BedReleaseRepository::open_for( 'x1c_1' ) );
		$this->assertSame( 1, $this->db->jobs[1]['attempts'] );
	}

	public function test_abbruch_gibt_freigabe_nicht_zurueck() {
		BedReleaseRepository::issue( 'x1c_1' );
		$this->assertTrue( BambuJobRepository::claim( 1, 'x1c_1' ) );

		// Upload bricht ab, Job endet vor dem Druckstart: die Freigabe bleibt verbraucht.
		$this->db->jobs[1]['status'] = 'queued';
		$this->assertNull( BedReleaseRepository::open_for( 'x1c_1' ) );
		$this->assertFalse( BambuJobRepository::claim( 1, 'x1c_1' ) );
	}

	public function test_druckbeginn_laesst_offene_freigabe_verfallen() {
		BedReleaseRepository::issue( 'x1c_1' );
		BedReleaseRepository::void_open( 'x1c_1' );

		$this->assertNull( BedReleaseRepository::open_for( 'x1c_1' ) );
		$this->assertFalse( BambuJobRepository::claim( 1, 'x1c_1' ) );
	}

	public function test_freigaben_gelten_je_drucker() {
		BedReleaseRepository::issue( 'x1c_2' );

		$this->assertFalse( BambuJobRepository::claim( 1, 'x1c_1' ) );
	}

	public function test_farbtrennung_je_artikel_und_farbe() {
		$rows = array(
			array( 'article_id' => 7, 'color' => 'schwarz', 'net' => 4.0, 'net_order' => 1.0, 'net_stock' => 3.0 ),
			array( 'article_id' => 7, 'color' => 'weiss', 'net' => 2.0, 'net_order' => 2.0, 'net_stock' => 0.0 ),
			array( 'article_id' => 8, 'color' => 'schwarz', 'net' => 0.0, 'net_order' => 0.0, 'net_stock' => 0.0 ),
		);
		$art  = array( 7 => array( 'sourcing_type' => 'druck' ), 8 => array( 'sourcing_type' => 'druck' ) );

		$out = AutoPlanner::needs_by_color( $rows, $art );

		$this->assertCount( 2, $out, 'Eine Zeile je Artikel und Farbe, nie gemischt.' );
		$this->assertSame( 'schwarz', $out[0]['color'] );
		$this->assertSame( 3.0, $out[0]['lager'] );
		$this->assertSame( 'weiss', $out[1]['color'] );
		$this->assertSame( 2.0, $out[1]['auftrag'] );
	}

	public function test_platte_druckt_in_der_bedarfsfarbe() {
		$items = array( array( 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2 ) );
		$plate = array( 'items' => array( array( 'article_id' => 7, 'auftrag' => 2.0, 'lager' => 0.0 ) ) );
		$group = array( 7 => array( 'colors' => array( 'weiss' ) ) );

		$out = AutoPlanner::tag_items( $items, $plate, $group, 'weiss' );

		$this->assertSame( 'weiss', $out[0]['color'] );
		$this->assertSame( 'weiss', $out[0]['stock_color'] );
	}

	/**
	 * Eingaben für Artikel 7, Farbe schwarz.
	 *
	 * @param array $over Überschreibungen.
	 * @return array
	 */
	private function inputs( array $over ) {
		return array_merge(
			array(
				'orders'  => array( 7 => array( 'schwarz' => 3.0 ) ),
				'stock'   => array(),
				'targets' => array(),
				'planned' => array(),
				'running' => array(),
			),
			$over
		);
	}

	private function net( array $rows ) {
		foreach ( $rows as $row ) {
			if ( 7 === $row['article_id'] && 'schwarz' === $row['color'] ) {
				return $row['net'];
			}
		}
		return 0.0;
	}

	public function test_ausschuss_erzeugt_restbedarf_ohne_doppelplanung() {
		// Platte mit 3 läuft: nichts fehlt mehr.
		$running = array( 7 => array( 'schwarz' => 3.0 ) );
		$this->assertSame( 0.0, $this->net( SupplyDemand::compute( $this->inputs( array( 'running' => $running ) ) ) ) );

		// Gemeldet: 2 gut, 1 Ausschuss. Platte ist erledigt, Bestand +2 → 1 fehlt, mehrfach gerechnet immer 1.
		for ( $i = 0; $i < 3; $i++ ) {
			$rows = SupplyDemand::compute( $this->inputs( array( 'stock' => array( 7 => array( 'schwarz' => 2.0 ) ) ) ) );
			$this->assertSame( 1.0, $this->net( $rows ) );
		}

		// Der Restbedarf ist als neue Platte geplant: kein zweites Mal.
		$planned = array( 7 => array( 'schwarz' => 1.0 ) );
		$rows    = SupplyDemand::compute( $this->inputs( array( 'stock' => array( 7 => array( 'schwarz' => 2.0 ) ), 'planned' => $planned ) ) );
		$this->assertSame( 0.0, $this->net( $rows ) );
	}

	public function test_fehlgeschlagener_druck_zaehlt_nicht_als_in_arbeit() {
		// Läuft die Platte noch in „running“, fehlt nichts; fällt sie weg (fehlgeschlagen), fehlen wieder 3.
		$this->assertSame( 0.0, $this->net( SupplyDemand::compute( $this->inputs( array( 'running' => array( 7 => array( 'schwarz' => 3.0 ) ) ) ) ) ) );
		$this->assertSame( 3.0, $this->net( SupplyDemand::compute( $this->inputs( array() ) ) ) );
	}

	public function test_eingang_macht_wartenden_auftrag_pickbereit() {
		// Auftrag 11 und 12 fehlten je 1; nach dem Zugang fehlt nur noch 12.
		$before = array( 11 => 1, 12 => 1 );
		$after  = array( 12 => 1 );

		$this->assertSame( array( 11 ), OrderIntake::newly_complete( $before, $after ) );
		$this->assertTrue( OrderIntake::is_intake( 4, 'lager' ) );
		$this->assertFalse( OrderIntake::is_intake( 0, 'lager' ) );
	}

	/**
	 * Nach dem Update: Ein schon als frei markierter Drucker bekommt genau
	 * eine Freigabe, ein belegter keine; ein zweiter Lauf legt nichts nach.
	 */
	public function test_update_reicht_freigabe_fuer_freie_drucker_nach() {
		$this->db->display = array( 'x1c_1' => 1, 'p1s_1' => 0 );
		$this->db->jobs[7] = array( 'printer_id' => 'x1c_1', 'status' => 'queued', 'attempts' => 0 );

		$this->assertSame( 1, BedReleaseRepository::backfill_from_display() );
		$this->assertNotNull( BedReleaseRepository::open_for( 'x1c_1' ) );
		$this->assertNull( BedReleaseRepository::open_for( 'p1s_1' ) );
		$this->assertSame( 0, BedReleaseRepository::backfill_from_display() );
		$this->assertCount( 1, $this->db->releases );
		$this->assertTrue( BambuJobRepository::claim( 7, 'x1c_1' ), 'Der wartende Druck startet wieder.' );
	}

	/**
	 * Rhythmus der Bedarfsprüfung: fällig erst nach X Stunden.
	 */
	public function test_rhythm_due() {
		$this->assertTrue( AutoPlanner::rhythm_due( 0, 1000, 24 ) );
		$this->assertTrue( AutoPlanner::rhythm_due( 500, 1000, 0 ) );
		$this->assertFalse( AutoPlanner::rhythm_due( 1000, 1000 + 24 * 3600 - 1, 24 ) );
		$this->assertTrue( AutoPlanner::rhythm_due( 1000, 1000 + 24 * 3600, 24 ) );
	}

	/**
	 * Neuer Bedarf nach der Prüfung wartet; Geplantes zählt nicht doppelt.
	 */
	public function test_limit_to_snapshot() {
		$snap  = array( '1|weiss' => array( 'auftrag' => 3.0, 'lager' => 2.0 ) );
		$needs = array(
			array( 'article_id' => 1, 'color' => 'weiss', 'auftrag' => 5.0, 'lager' => 1.0 ),
			array( 'article_id' => 2, 'color' => 'weiss', 'auftrag' => 4.0, 'lager' => 0.0 ),
		);
		$out   = AutoPlanner::limit_to_snapshot( $needs, $snap );

		$this->assertCount( 1, $out );
		$this->assertSame( 3.0, $out[0]['auftrag'] );
		$this->assertSame( 1.0, $out[0]['lager'] );
		$this->assertSame( array(), AutoPlanner::limit_to_snapshot( $needs, array() ) );
	}
}
