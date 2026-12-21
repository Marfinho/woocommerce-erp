<?php
/**
 * Sperren für den automatischen Start am Drucker.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Erp\PrinterReadiness;

/**
 * Ein Drucker mit Fehler, Pause oder überfälliger Wartung bekommt keinen Job.
 */
class ErpPrinterReadinessTest extends TestCase {

	/**
	 * Gesunder Drucker.
	 *
	 * @param array $over Abweichungen.
	 * @return array
	 */
	protected function facts( array $over = array() ) {
		return array_merge(
			array(
				'enabled'    => true,
				'online'     => true,
				'status'     => 'idle',
				'last_error' => '',
				'overdue'    => array(),
			),
			$over
		);
	}

	public function test_gesunder_drucker_ist_bereit() {
		$this->assertSame( array(), PrinterReadiness::evaluate( $this->facts() ) );
	}

	public function test_fehlercode_sperrt() {
		$r = PrinterReadiness::evaluate( $this->facts( array( 'status' => 'pause', 'last_error' => 'Fehlercode 50364419' ) ) );
		$this->assertCount( 2, $r );
		$this->assertStringContainsString( '50364419', implode( ' ', $r ) );
	}

	public function test_abbruch_am_display_sperrt_nicht() {
		$this->assertSame( array(), PrinterReadiness::evaluate( $this->facts( array( 'status' => 'failed', 'last_error' => 'Fehlercode 50348044' ) ) ) );
	}

	public function test_fehlgeschlagen_ohne_code_sperrt() {
		$this->assertCount( 1, PrinterReadiness::evaluate( $this->facts( array( 'status' => 'failed' ) ) ) );
	}

	public function test_offline_aus_und_wartung_sperren() {
		$r = PrinterReadiness::evaluate( $this->facts( array( 'enabled' => false, 'online' => false, 'overdue' => array( 'Wartung Wöchentlich seit 3 Tagen fällig' ) ) ) );
		$this->assertCount( 3, $r );
	}

	public function test_alte_jobs_fliegen_raus() {
		$now  = strtotime( '2026-12-21 12:00:00 UTC' );
		$old  = (object) array( 'id' => 1, 'created_at' => '2026-12-20 11:00:00' );
		$new  = (object) array( 'id' => 2, 'created_at' => '2026-12-21 08:00:00' );
		$kept = PrinterReadiness::fresh_jobs( array( $old, $new ), $now, 24 );
		$this->assertCount( 1, $kept );
		$this->assertSame( 2, $kept[0]->id );
		$this->assertCount( 2, PrinterReadiness::fresh_jobs( array( $old, $new ), $now, 0 ) );
	}
}
