<?php
/**
 * „Heute“: feste Reihenfolge der Gruppen, Zahlen und Handgriffe.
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

	public function test_reihenfolge_der_gruppen() {
		preg_match_all( "/groups\.appendChild\(group\('[a-z]+', '([^']+)'/", $this->start(), $m );
		$this->assertSame( array( 'Versenden', 'Drucker', 'Montage' ), $m[1] );
		$this->assertStringContainsString( "group('geld', 'Büro'", $this->start() );
	}

	public function test_sechs_handgriffe_und_vier_zahlen() {
		$s = $this->start();

		foreach ( array( 'Platte frei', 'Druck starten', 'Etikett drucken', 'Montage melden', 'Spule scannen', 'Beleg fotografieren' ) as $label ) {
			$this->assertStringContainsString( "add('" . $label . "'", $s );
		}
		foreach ( array( 'offene Aufträge', 'Restdruckzeit', 'Umsatz Monat', 'Kontostand' ) as $label ) {
			$this->assertStringContainsString( "'" . $label . "'", $s );
		}
	}
}
