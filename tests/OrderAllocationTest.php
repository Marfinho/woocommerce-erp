<?php
use Lindenweg16\Modules\Betrieb\OrderAllocation;
use PHPUnit\Framework\TestCase;

class OrderAllocationTest extends TestCase {
	public function test_zwei_auftraege_erhalten_nicht_denselben_bestand() {
		$lines = array(
			array( 'wc_order_id' => 20, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 4 ),
			array( 'wc_order_id' => 10, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 3 ),
		);
		$balances = array( 7 => array( 'schwarz' => array( 'lager' => 5 ) ) );
		$result = OrderAllocation::calculate( $lines, $balances );
		$this->assertEquals( 3, $result[10][7]['schwarz']['assigned'] );
		$this->assertEquals( 2, $result[20][7]['schwarz']['assigned'] );
		$this->assertEquals( 2, $result[20][7]['schwarz']['missing'] );
	}

	public function test_farben_und_negative_bestaende_bleiben_getrennt() {
		$lines = array(
			array( 'wc_order_id' => 1, 'article_id' => 7, 'color' => 'rot', 'qty' => 1 ),
			array( 'wc_order_id' => 1, 'article_id' => 7, 'color' => 'blau', 'qty' => 2 ),
		);
		$balances = array( 7 => array( 'rot' => array( 'lager' => -2 ), 'blau' => array( 'lager' => 3 ) ) );
		$result = OrderAllocation::calculate( $lines, $balances );
		$this->assertEquals( 0, $result[1][7]['rot']['assigned'] );
		$this->assertEquals( 2, $result[1][7]['blau']['assigned'] );
	}
}
