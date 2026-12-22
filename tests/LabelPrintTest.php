<?php
/**
 * Tests: Lager-Etiketten direkt drucken.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Erp\LabelPrint;

class LabelPrintTest extends TestCase {

	public function test_filter_ohne_code_liefert_alle() {
		$labels = array( array( 'code' => 'A' ), array( 'code' => 'B' ) );
		$this->assertCount( 2, LabelPrint::filter( $labels, '' ) );
	}

	public function test_filter_mit_code_liefert_eines() {
		$labels = array( array( 'code' => 'A' ), array( 'code' => 'B' ) );
		$this->assertSame( array( array( 'code' => 'B' ) ), LabelPrint::filter( $labels, 'B' ) );
		$this->assertSame( array(), LabelPrint::filter( $labels, 'X' ) );
	}

	public function test_route_ist_mit_recht_etikettendrucker_gesichert() {
		$api = file_get_contents( dirname( __DIR__ ) . '/includes/Erp/RestApi.php' );
		$this->assertMatchesRegularExpression( "#/erp/etiketten/drucken'.*?'verwaltung\.etiketten'#s", $api );
	}
}
