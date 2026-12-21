<?php
/**
 * Randfälle der Produktionsplanung (Prüfung 21.12.2026).
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\NightShift;
use Lindenweg16\Erp\PlateSchedule;
use Lindenweg16\Modules\Betrieb\DemandPlanner;
use PHPUnit\Framework\TestCase;

class ErpProduktionRandfaelleTest extends TestCase {

	public function test_material_vergleich_ohne_teilstrings() {
		$this->assertTrue( NightShift::same_material( 'PLA', 'PLA' ) );
		$this->assertTrue( NightShift::same_material( 'PLA', 'PLA+' ) );
		$this->assertTrue( NightShift::same_material( 'PLA BASIC', 'PLA' ) );
		$this->assertFalse( NightShift::same_material( 'PC', 'PCTG' ) );
		$this->assertFalse( NightShift::same_material( 'PETG', 'PLA' ) );
	}

	public function test_wechsel_genau_am_fensterende_ist_moeglich() {
		$intervals = array( array( 1000, 2000 ), array( 5000, 6000 ) );
		$this->assertSame( 2000, PlateSchedule::available( 2000, $intervals ) );
		$this->assertSame( 5000, PlateSchedule::available( 2001, $intervals ) );
		$this->assertSame( 1000, PlateSchedule::available( 500, $intervals ) );
	}

	public function test_acht_platten_werden_vollstaendig_durchsucht() {
		$this->assertGreaterThanOrEqual( 40320, PlateSchedule::EXHAUSTIVE_MAX );
	}

	public function test_without_entfernt_artikel_mit_sollbestand_aus_der_hochrechnung() {
		$flat = array(
			array( 'article_id' => 3, 'qty' => 1.0, 'source' => 'hochrechnung' ),
			array( 'article_id' => 4, 'qty' => 2.0, 'source' => 'hochrechnung' ),
		);
		$out  = DemandPlanner::without( $flat, array( 3 => true ) );
		$this->assertCount( 1, $out );
		$this->assertSame( 4, $out[0]['article_id'] );
	}
}
