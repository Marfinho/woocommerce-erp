<?php
/**
 * „Heute“: Restdruckzeit aus den Druckern.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\RestApi;
use PHPUnit\Framework\TestCase;

/**
 * Prüft RestApi::print_rest_minutes().
 */
class ErpHeuteTest extends TestCase {

	private function printer( $status, $minutes, $age = 0 ) {
		return (object) array(
			'status'            => $status,
			'remaining_minutes' => $minutes,
			'last_seen_at'      => gmdate( 'Y-m-d H:i:s', time() - $age ),
		);
	}

	public function test_laengste_restzeit_der_laufenden_drucke() {
		$this->assertSame(
			205,
			RestApi::print_rest_minutes( array( $this->printer( 'RUNNING', 205 ), $this->printer( 'pause', 30 ) ) )
		);
	}

	public function test_fertige_und_abgemeldete_drucker_zaehlen_nicht() {
		$this->assertSame(
			0,
			RestApi::print_rest_minutes( array( $this->printer( 'finish', 12 ), $this->printer( 'running', 90, 86400 ) ) )
		);
	}
}
