<?php
/**
 * Etappe 2: Fehlteile, Fehlmenge, Zuteilung beim Wareneingang, Storno.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\OrderFlow;
use Lindenweg16\Erp\OrderShortage;
use Lindenweg16\Erp\OrderSupply;
use Lindenweg16\Modules\Betrieb\OrderAllocation;
use Lindenweg16\Modules\Betrieb\OrderIntake;
use PHPUnit\Framework\TestCase;

class OrderFehlteileTest extends TestCase {

	private function line( $order, $qty, $extra = array() ) {
		return array( 'wc_order_id' => $order, 'article_id' => 7, 'color' => 'schwarz', 'qty' => $qty ) + $extra;
	}

	private function balance( $qty ) {
		return array( 7 => array( 'schwarz' => array( 'lager' => $qty ) ) );
	}

	private function holds( array $state ) {
		$out = array();
		foreach ( $state as $order => $articles ) {
			foreach ( $articles as $article => $colors ) {
				foreach ( $colors as $color => $line ) {
					$out[ $order ][ $article ][ $color ] = $line['assigned'];
				}
			}
		}
		return $out;
	}

	private function open_orders( array $state ) {
		$out = array();
		foreach ( $state as $order => $articles ) {
			foreach ( $articles as $colors ) {
				foreach ( $colors as $line ) {
					if ( $line['missing'] > 0.0005 ) {
						$out[ $order ] = ( $out[ $order ] ?? 0 ) + 1;
					}
				}
			}
		}
		return $out;
	}

	/* Durchlauf 3.5: Fehlteil → Wareneingang → pickbereit ------------------ */

	public function test_fehlteil_wartet_mit_termin_und_wird_nach_dem_eingang_pickbereit() {
		$monday = strtotime( '2026-12-22 16:40:00 UTC' );
		$lines  = array( $this->line( 1002, 2 ) );

		// Eingang: 1 im Regal, 1 fehlt.
		$state = OrderAllocation::calculate( $lines, $this->balance( 1 ) );
		$this->assertEquals( 1, $state[1002][7]['schwarz']['assigned'] );
		$this->assertEquals( 1, $state[1002][7]['schwarz']['missing'] );
		$this->assertSame( OrderFlow::WARTET_TEILE, OrderFlow::state( array( 'status' => 'processing', 'reserved' => false ) ) );

		// Erwartung: Platte 5 liefert 6 Stück, fertig am Montag.
		$supplies = array( '7|schwarz' => array( array( 'id' => 'run5', 'quelle' => 'druck', 'qty' => 6, 'ts' => $monday, 'label' => 'Platte 5' ) ) );
		$plan     = OrderSupply::plan( array( array( 'order_id' => 1002, 'article_id' => 7, 'color' => 'schwarz', 'missing' => 1 ) ), $supplies );
		$this->assertSame( 'druck', $plan[0]['quelle'] );
		$this->assertSame( $monday, $plan[0]['ts'] );
		$this->assertStringContainsString( '22.12.', OrderSupply::text( $plan[0] ) );

		// Abräumen: 5 gut. Lager 1 + 5 = 6; die Zusage bleibt, der Rest wird zugeteilt.
		$before = $this->open_orders( $state );
		$after  = OrderAllocation::calculate( $lines, $this->balance( 6 ), $this->holds( $state ) );
		$this->assertEquals( 2, $after[1002][7]['schwarz']['assigned'] );
		$this->assertSame( array( 1002 ), OrderIntake::newly_complete( $before, $this->open_orders( $after ) ) );
		$this->assertSame( OrderFlow::PICKBEREIT, OrderFlow::state( array( 'status' => 'processing', 'reserved' => true ) ) );
	}

	public function test_ohne_quelle_ist_der_teil_nicht_eingeplant() {
		$plan = OrderSupply::plan( array( array( 'order_id' => 1, 'article_id' => 7, 'color' => 'schwarz', 'missing' => 1 ) ), array() );
		$this->assertSame( 'keine', $plan[0]['quelle'] );
		$this->assertSame( 'nicht eingeplant', OrderSupply::text( $plan[0] ) );
	}

	public function test_zukauf_nennt_den_liefertermin_der_bestellung_und_montage_hat_offenen_termin() {
		$friday = strtotime( '2026-12-25 12:00:00 UTC' );
		$wait   = array( array( 'order_id' => 1, 'article_id' => 9, 'color' => '', 'missing' => 3 ) );
		$buy    = OrderSupply::plan( $wait, array( '9|' => array( array( 'id' => 'po1', 'quelle' => 'zukauf', 'qty' => 10, 'ts' => $friday, 'label' => 'Bestellung 1' ) ) ) );
		$this->assertSame( 'zukauf', $buy[0]['quelle'] );
		$this->assertSame( $friday, $buy[0]['ts'] );

		$wo = OrderSupply::plan( $wait, array( '9|' => array( array( 'id' => 'wo1', 'quelle' => 'montage', 'qty' => 5, 'ts' => 0, 'label' => 'MON-1' ) ) ) );
		$this->assertSame( 'montage', $wo[0]['quelle'] );
		$this->assertSame( 0, $wo[0]['ts'] );
		$this->assertStringContainsString( 'Termin offen', OrderSupply::text( $wo[0] ) );
	}

	public function test_zu_kleine_zugaenge_decken_den_bedarf_nicht() {
		$plan = OrderSupply::plan(
			array( array( 'order_id' => 1, 'article_id' => 7, 'color' => 'schwarz', 'missing' => 3 ) ),
			array( '7|schwarz' => array( array( 'id' => 'a', 'quelle' => 'druck', 'qty' => 2, 'ts' => 100, 'label' => 'P1' ) ) )
		);
		$this->assertSame( 'keine', $plan[0]['quelle'] );
		$this->assertEquals( 1, $plan[0]['uncovered'] );
	}

	/* Zwei Aufträge konkurrieren um einen Eingang --------------------------- */

	public function test_zwei_auftraege_konkurrieren_um_einen_eingang_bezahlt_vor_unbezahlt() {
		// Auftrag 10 ist älter, aber unbezahlt (on-hold); 20 ist bezahlt. Eingang: 1 Stück.
		$lines  = array( $this->line( 10, 1, array( 'paid' => false ) ), $this->line( 20, 1, array( 'paid' => true ) ) );
		$before = OrderAllocation::calculate( $lines, $this->balance( 0 ) );
		$after  = OrderAllocation::calculate( $lines, $this->balance( 1 ), $this->holds( $before ) );

		$this->assertEquals( 1, $after[20][7]['schwarz']['assigned'] );
		$this->assertEquals( 0, $after[10][7]['schwarz']['assigned'] );
		$this->assertSame( array( 20 ), OrderIntake::newly_complete( $this->open_orders( $before ), $this->open_orders( $after ) ) );
	}

	public function test_vorgezogener_auftrag_bekommt_den_eingang_zuerst_und_bestehende_zusagen_bleiben() {
		$lines  = array( $this->line( 10, 1 ), $this->line( 20, 1 ), $this->line( 30, 1, array( 'pull' => true ) ) );
		$before = OrderAllocation::calculate( $lines, $this->balance( 0 ) );
		$after  = OrderAllocation::calculate( $lines, $this->balance( 1 ), $this->holds( $before ) );
		$this->assertEquals( 1, $after[30][7]['schwarz']['assigned'] );

		// Eine Zusage an 10 bleibt auch dann, wenn 30 später vorgezogen wird (E6 gilt für freie Ware).
		$held  = array( 10 => array( 7 => array( 'schwarz' => 1 ) ) );
		$again = OrderAllocation::calculate( $lines, $this->balance( 1 ), $held );
		$this->assertEquals( 1, $again[10][7]['schwarz']['assigned'] );
		$this->assertEquals( 0, $again[30][7]['schwarz']['assigned'] );
	}

	public function test_wartende_teilen_sich_einen_zugang_nach_vorrang() {
		$waiting  = array(
			array( 'order_id' => 20, 'article_id' => 7, 'color' => 'schwarz', 'missing' => 1 ),
			array( 'order_id' => 10, 'article_id' => 7, 'color' => 'schwarz', 'missing' => 1 ),
		);
		$supplies = array( '7|schwarz' => array(
			array( 'id' => 'a', 'quelle' => 'druck', 'qty' => 1, 'ts' => 100, 'label' => 'P1' ),
			array( 'id' => 'b', 'quelle' => 'druck', 'qty' => 1, 'ts' => 200, 'label' => 'P2' ),
		) );
		$plan = OrderSupply::plan( $waiting, $supplies );
		$this->assertSame( 100, $plan[0]['ts'] );
		$this->assertSame( 200, $plan[1]['ts'] );

		$rank = OrderSupply::rank( array( 10, 20, 30 ), array( 30 ), array( 10 ) );
		$this->assertSame( array( 30, 20, 10 ), $rank );
	}

	public function test_nur_ware_ins_lager_loest_die_zuteilung_aus() {
		$this->assertTrue( OrderIntake::is_intake( 5.0, 'lager' ) );
		$this->assertTrue( OrderIntake::is_intake( null, 'lager' ) );
		$this->assertFalse( OrderIntake::is_intake( -1.0, 'lager' ) );
		$this->assertFalse( OrderIntake::is_intake( 5.0, 'kommission' ) );
	}

	/* Fehlmenge beim Picken -------------------------------------------------- */

	public function test_fehlmenge_je_bauteil_anteilig_beim_set() {
		$lines = array( 11 => array( 'qty' => 2 ), 12 => array( 'qty' => 4 ) );
		$parts = array(
			array( 'item_id' => 11, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2 ),
			array( 'item_id' => 12, 'article_id' => 20, 'color' => 'weiss', 'qty' => 4 ),
			array( 'item_id' => 12, 'article_id' => 21, 'color' => 'weiss', 'qty' => 8 ),
		);
		$miss = OrderShortage::missing_parts( $lines, array( 11 => 2, 12 => 3 ), $parts );
		$this->assertCount( 2, $miss );
		$this->assertEquals( 1, $miss[0]['missing'] );
		$this->assertEquals( 2, $miss[1]['missing'] );
	}

	public function test_fehlmenge_ohne_anderen_freien_bestand_laesst_den_auftrag_warten_und_niemand_sonst_verliert() {
		// Bestand 3: Auftrag 10 hat 2 zugesagt, Auftrag 20 hat 1. Beim Picken findet 10 nur 1.
		$lines   = array( $this->line( 10, 2 ), $this->line( 20, 1 ) );
		$state   = OrderAllocation::calculate( $lines, $this->balance( 3 ) );
		$missing = array( array( 'article_id' => 7, 'color' => 'schwarz', 'missing' => 1.0 ) );
		$next    = OrderShortage::redistribute( $lines, $this->balance( 3 ), $this->holds( $state ), 10, $missing );

		$this->assertEquals( 1, $next[10][7]['schwarz']['assigned'] );
		$this->assertEquals( 1, $next[10][7]['schwarz']['missing'] );
		$this->assertEquals( 1, $next[20][7]['schwarz']['assigned'], 'Auftrag 20 behält seine Zusage.' );
	}

	public function test_fehlmenge_mit_freiem_bestand_anderswo_bleibt_pickbereit() {
		$lines   = array( $this->line( 10, 2 ) );
		$state   = OrderAllocation::calculate( $lines, $this->balance( 3 ) );
		$missing = array( array( 'article_id' => 7, 'color' => 'schwarz', 'missing' => 1.0 ) );
		$next    = OrderShortage::redistribute( $lines, $this->balance( 3 ), $this->holds( $state ), 10, $missing );

		$this->assertEquals( 2, $next[10][7]['schwarz']['assigned'] );
		$this->assertEquals( 0, $next[10][7]['schwarz']['missing'] );
	}

	public function test_fehlmenge_braucht_eine_zeile_unter_soll() {
		$this->assertTrue( \Lindenweg16\Modules\Lager\Regeln::fehlmenge_belegt( array( 1 => 2 ), array( 1 => 1 ) ) );
		$this->assertFalse( \Lindenweg16\Modules\Lager\Regeln::fehlmenge_belegt( array( 1 => 2 ), array( 1 => 2 ) ) );
	}

	/* Storno ----------------------------------------------------------------- */

	public function test_storno_vor_dem_pick_gibt_die_ware_frei_und_storniert_die_pickliste() {
		$plan = OrderIntake::cancel_plan( false, true, false );
		$this->assertTrue( $plan['reset_pick'] );
		$this->assertFalse( $plan['reverse'] );
		$this->assertSame( '', $plan['klaeren'] );

		// Die Reservierung ist frei: Der nächste Auftrag bekommt die Ware (die Platten bleiben geplant).
		$both  = array( $this->line( 10, 2 ), $this->line( 20, 2 ) );
		$held  = $this->holds( OrderAllocation::calculate( $both, $this->balance( 2 ) ) );
		$after = OrderAllocation::calculate( array( $this->line( 20, 2 ) ), $this->balance( 2 ), $held );
		$this->assertArrayNotHasKey( 10, $after );
		$this->assertEquals( 2, $after[20][7]['schwarz']['assigned'] );
	}

	public function test_storno_nach_dem_pick_wird_klaerfall_zuruecklegen_mit_rueckbuchung() {
		$plan = OrderIntake::cancel_plan( true, true, false );
		$this->assertTrue( $plan['reverse'] );
		$this->assertStringContainsString( 'zurücklegen', $plan['klaeren'] );

		$open = OrderFlow::state( array( 'status' => 'cancelled', 'klaeren' => $plan['klaeren'] ) );
		$this->assertSame( OrderFlow::KLAEREN, $open );
		$this->assertSame( '', OrderFlow::state( array( 'status' => 'cancelled' ) ), 'Ohne Klärfall ist ein stornierter Auftrag nicht offen.' );
	}

	public function test_versendeter_auftrag_ist_eine_retoure_und_kein_zuruecklegen() {
		$plan = OrderIntake::cancel_plan( true, true, true );
		$this->assertFalse( $plan['reverse'] );
		$this->assertSame( '', $plan['klaeren'] );
	}
}
