<?php
/**
 * Zeitzone: WordPress steht auf UTC, das ERP stellt sie einmal auf Europe/Berlin.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Core\Installer;

/**
 * Prüft die Erkennung einer ungesetzten Zeitzone.
 */
class ZeitzoneTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['lw16_test_options'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['lw16_test_options'] = array();
	}

	public function test_ohne_zeitzone_und_ohne_versatz_ist_leer() {
		$this->assertTrue( Installer::zeitzone_ist_leer() );
	}

	public function test_gesetzte_zeitzone_bleibt_unangetastet() {
		$GLOBALS['lw16_test_options']['timezone_string'] = 'Europe/London';
		$this->assertFalse( Installer::zeitzone_ist_leer() );
	}

	public function test_manueller_versatz_bleibt_unangetastet() {
		$GLOBALS['lw16_test_options']['gmt_offset'] = '2';
		$this->assertFalse( Installer::zeitzone_ist_leer() );
	}
}
