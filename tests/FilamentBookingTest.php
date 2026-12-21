<?php
/**
 * FilamentBooking: Gramm-Quelle, Fehldruck anteilig, AMS-Warnschwelle, Druckzeit ohne Pausen.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Betrieb\FilamentBooking;
use Lindenweg16\Modules\Betrieb\RollAllocator;

class FilamentBookingTest extends TestCase {

	public function test_plattengramm_aus_slice_hat_vorrang() {
		$r = FilamentBooking::plate_grams( 123.45, array( array( 'weight_g' => 10, 'qty' => 4 ) ) );
		$this->assertSame( 123.5, $r['g'] );
		$this->assertSame( 'slice', $r['source'] );
	}

	public function test_rueckfall_auf_revision_ohne_slice() {
		$r = FilamentBooking::plate_grams( null, array( array( 'weight_g' => 10, 'qty' => 4 ), array( 'weight_g' => 2.5, 'qty' => 2 ) ) );
		$this->assertSame( 45.0, $r['g'] );
		$this->assertSame( 'revision', $r['source'] );

		$r = FilamentBooking::plate_grams( 0, array( array( 'weight_g' => 10, 'qty' => 1 ) ) );
		$this->assertSame( 'revision', $r['source'] );
	}

	public function test_gemischte_platte_wird_nach_gewicht_verteilt_und_summe_stimmt() {
		$out = FilamentBooking::distribute( 100, array( 'a' => array( 'weight_g' => 10, 'qty' => 3 ), 'b' => array( 'weight_g' => 10, 'qty' => 1 ) ) );
		$this->assertSame( 75.0, $out['a'] );
		$this->assertSame( 25.0, $out['b'] );

		$out = FilamentBooking::distribute( 10, array( array( 'weight_g' => 1, 'qty' => 1 ), array( 'weight_g' => 1, 'qty' => 1 ), array( 'weight_g' => 1, 'qty' => 1 ) ) );
		$this->assertEqualsWithDelta( 10.0, array_sum( $out ), 0.0001 );
	}

	public function test_verteilung_ohne_gewicht_nach_stueckzahl() {
		$out = FilamentBooking::distribute( 30, array( array( 'weight_g' => 0, 'qty' => 2 ), array( 'weight_g' => 0, 'qty' => 1 ) ) );
		$this->assertSame( 20.0, $out[0] );
		$this->assertSame( 10.0, $out[1] );
	}

	public function test_normal_bucht_plan() {
		$this->assertSame( 80.0, FilamentBooking::actual_grams( 80, 'normal', 40 ) );
	}

	public function test_fehldruck_anteilig_nach_fortschritt() {
		$this->assertSame( 32.0, FilamentBooking::actual_grams( 80, 'fehldruck', 40 ) );
		$this->assertSame( 0.0, FilamentBooking::actual_grams( 80, 'fehldruck', 0 ) );
		$this->assertSame( 80.0, FilamentBooking::actual_grams( 80, 'fehldruck', 150 ) );
	}

	public function test_fehldruck_ohne_fortschritt_zaehlt_voll() {
		$this->assertSame( 80.0, FilamentBooking::actual_grams( 80, 'fehldruck', null ) );
		$this->assertSame( 80.0, FilamentBooking::actual_grams( 80, 'fehldruck', '' ) );
	}

	public function test_ueberverbrauch_sichtbar_statt_gekappt() {
		$this->assertSame( 20.0, FilamentBooking::overconsumption( 30, 50 ) );
		$this->assertSame( 0.0, FilamentBooking::overconsumption( 60, 50 ) );
		$this->assertSame( 0.0, FilamentBooking::overconsumption( null, 50 ) );
	}

	public function test_ams_warnung_erst_ueber_schwelle() {
		// ERP 600 von 1000 g = 60 %, AMS 35 % → 25 Punkte.
		$r = FilamentBooking::ams_compare( 600, 1000, 35, 20 );
		$this->assertTrue( $r['warn'] );
		$this->assertSame( 25.0, $r['diff_pct'] );
		$this->assertEquals( 350, $r['ams_g'] );

		$this->assertFalse( FilamentBooking::ams_compare( 600, 1000, 40, 20 )['warn'] );
		$this->assertFalse( FilamentBooking::ams_compare( 600, 1000, 35, 30 )['warn'] );
	}

	public function test_ams_vergleich_nur_mit_nennmenge_und_remain() {
		$this->assertNull( FilamentBooking::ams_compare( 600, 0, 35 ) );
		$this->assertNull( FilamentBooking::ams_compare( 600, null, 35 ) );
		$this->assertNull( FilamentBooking::ams_compare( 600, 1000, -1 ) );
		$this->assertNull( FilamentBooking::ams_compare( 600, 1000, null ) );
	}

	public function test_schwelle_wird_begrenzt() {
		$this->assertSame( 20, FilamentBooking::sanitize_threshold( 'abc' ) );
		$this->assertSame( 1, FilamentBooking::sanitize_threshold( 0 ) );
		$this->assertSame( 100, FilamentBooking::sanitize_threshold( 500 ) );
		$this->assertSame( 15, FilamentBooking::sanitize_threshold( '15' ) );
	}

	public function test_druckzeit_ohne_pausen() {
		$this->assertSame( array( 'h' => 1.5, 'source' => 'drucker' ), FilamentBooking::print_hours( 3, 90, 3600 ) );
		$this->assertSame( array( 'h' => 2.0, 'source' => 'pausen' ), FilamentBooking::print_hours( 3, null, 3600 ) );
		$this->assertSame( array( 'h' => 3.0, 'source' => 'wandzeit' ), FilamentBooking::print_hours( 3, null, 0 ) );
		$this->assertSame( 0.0, FilamentBooking::print_hours( 1, 0, 7200 )['h'] );
	}

	public function test_wiegen_liefert_vorschlag() {
		$s = FilamentBooking::weigh_suggestion( 500, 437, 37, 10 );
		$this->assertSame( 400.0, $s['measured_g'] );
		$this->assertSame( 100.0, $s['delta_g'] );
		$this->assertSame( 110.0, $s['new_corr_g'] );
	}

	public function test_fehldruck_grund_auf_fehlerursache() {
		$this->assertSame( 'abbruch', FilamentBooking::failure_reason_for( 'abbruch_manuell' ) );
		$this->assertSame( 'erste_schicht', FilamentBooking::failure_reason_for( 'erste_schicht' ) );
		$this->assertSame( 'sonstiges', FilamentBooking::failure_reason_for( 'unbekannt' ) );
	}
	protected function roll( $id, $status = 'neu' ) {
		return array( 'id' => $id, 'status' => $status, 'start_g' => 1000, 'corr_g' => 0, 'consumed_g_at_close' => 0, 'opened_ts' => $id );
	}

	public function test_direkt_gebuchte_rolle_vor_rechnerischer_verteilung() {
		// 300 g gesamt, davon 200 g direkt auf Rolle 2 – Rolle 1 bekommt nur den Rest.
		$a = RollAllocator::allocate( array( $this->roll( 1 ), $this->roll( 2 ) ), 300, array( 2 => 200 ) );
		$this->assertSame( 100.0, $a[1]['absorbed_g'] );
		$this->assertSame( 800.0, $a[2]['remaining_g'] );
		$this->assertSame( 0.0, $a[2]['over_g'] );
	}

	public function test_ueberverbrauch_einer_rolle_wird_nicht_gekappt() {
		$a = RollAllocator::allocate( array( $this->roll( 1 ), $this->roll( 2 ) ), 1100, array( 1 => 1100 ) );
		$this->assertSame( 0.0, $a[1]['remaining_g'] );
		$this->assertSame( 100.0, $a[1]['over_g'] );
		$this->assertSame( 1000.0, $a[2]['remaining_g'], 'Die andere Rolle bleibt unberührt.' );
	}

	public function test_ueberverbrauch_der_charge_bleibt_sichtbar() {
		$a = RollAllocator::allocate( array( $this->roll( 1 ) ), 1250 );
		$this->assertSame( 0.0, $a[1]['remaining_g'] );
		$this->assertSame( 250.0, $a[1]['over_g'] );
	}
}
