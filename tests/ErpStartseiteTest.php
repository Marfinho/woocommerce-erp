<?php
/**
 * Startseite: feste Reihenfolge der Karten und erhaltene Knöpfe.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;

class ErpStartseiteTest extends TestCase {

	protected function start() {
		$js = file_get_contents( dirname( __DIR__ ) . '/assets/erp/erp.js' );
		$a  = strpos( $js, 'function viewStart()' );
		$b  = strpos( $js, 'function viewArea(' );
		return substr( $js, $a, $b - $a );
	}

	public function test_reihenfolge_der_karten() {
		$s = $this->start();
		$m = array();
		preg_match( "/class: 'today' \}, (.+?)\n/", $s, $m );
		$this->assertSame( 'pills, ordersSec, printerSec, montageSec, calCard, hintsSec,', trim( $m[1] ) );
	}

	public function test_produktion_heisst_drucker_und_funktionen_bleiben() {
		$s = $this->start();
		$this->assertStringContainsString( "secHead('Drucker'", $s );
		$this->assertStringNotContainsString( "'Produktion'", $s );
		$this->assertStringContainsString( 'Dein Nächstes', $s );
		$this->assertStringContainsString( 'm.slice(0, 3)', $s );
		$this->assertStringContainsString( "' weitere'", $s );
		$this->assertStringContainsString( "'melden', 'ruesten', 'platte_raeumen'", $s );
	}
}
