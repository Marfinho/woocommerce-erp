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
	public function test_bestehende_reservierung_bleibt_bis_zum_storno_beim_auftrag() {
		$older = array( 'wc_order_id' => 10, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 4 );
		$newer = array( 'wc_order_id' => 20, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 4 );
		$balances = array( 7 => array( 'schwarz' => array( 'lager' => 4 ) ) );
		$holds = array( 20 => array( 7 => array( 'schwarz' => 4 ) ) );

		$before = OrderAllocation::calculate( array( $older, $newer ), $balances, $holds );
		$this->assertEquals( 0, $before[10][7]['schwarz']['assigned'] );
		$this->assertEquals( 4, $before[20][7]['schwarz']['assigned'] );

		$after = OrderAllocation::calculate( array( $older ), $balances, $holds );
		$this->assertEquals( 4, $after[10][7]['schwarz']['assigned'] );
		$this->assertArrayNotHasKey( 20, $after );
	}

	public function test_bezahlt_geht_vor_unbezahlt_dann_nach_eingang() {
		$lines = array(
			array( 'wc_order_id' => 10, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2, 'paid' => false ),
			array( 'wc_order_id' => 20, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2, 'paid' => true ),
			array( 'wc_order_id' => 30, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2, 'paid' => true ),
		);
		$balances = array( 7 => array( 'schwarz' => array( 'lager' => 3 ) ) );
		$result = OrderAllocation::calculate( $lines, $balances );
		$this->assertEquals( 2, $result[20][7]['schwarz']['assigned'] );
		$this->assertEquals( 1, $result[30][7]['schwarz']['assigned'] );
		$this->assertEquals( 0, $result[10][7]['schwarz']['assigned'], 'unbezahlt kommt zuletzt' );
		$this->assertSame( array( 20, 30, 10 ), OrderAllocation::priority( $lines ) );
	}

	public function test_vorziehen_stellt_einen_auftrag_an_die_spitze() {
		$lines = array(
			array( 'wc_order_id' => 10, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2, 'paid' => true ),
			array( 'wc_order_id' => 20, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2, 'paid' => false, 'pull' => true ),
		);
		$result = OrderAllocation::calculate( $lines, array( 7 => array( 'schwarz' => array( 'lager' => 2 ) ) ) );
		$this->assertEquals( 2, $result[20][7]['schwarz']['assigned'] );
		$this->assertEquals( 0, $result[10][7]['schwarz']['assigned'] );
	}

	public function test_abgelaufene_vorkasse_gibt_ihre_ware_frei() {
		$lines = array(
			array( 'wc_order_id' => 10, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2, 'paid' => false, 'expired' => true ),
			array( 'wc_order_id' => 20, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2, 'paid' => true ),
		);
		$holds  = array( 10 => array( 7 => array( 'schwarz' => 2 ) ) );
		$result = OrderAllocation::calculate( $lines, array( 7 => array( 'schwarz' => array( 'lager' => 2 ) ) ), $holds );
		$this->assertArrayNotHasKey( 10, $result );
		$this->assertEquals( 2, $result[20][7]['schwarz']['assigned'] );
	}

	public function test_vorkasse_frist() {
		$now = 1000000000;
		$this->assertTrue( OrderAllocation::vorkasse_abgelaufen( 'on-hold', $now - 8 * 86400, $now, 7 ) );
		$this->assertFalse( OrderAllocation::vorkasse_abgelaufen( 'on-hold', $now - 6 * 86400, $now, 7 ) );
		$this->assertFalse( OrderAllocation::vorkasse_abgelaufen( 'processing', $now - 30 * 86400, $now, 7 ) );
		$this->assertFalse( OrderAllocation::vorkasse_abgelaufen( 'on-hold', $now - 30 * 86400, $now, 0 ), '0 = nie' );
	}

	public function test_zusagen_werden_auf_gesunkenen_bestand_gekappt() {
		$lines = array(
			array( 'wc_order_id' => 10, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2 ),
			array( 'wc_order_id' => 20, 'article_id' => 7, 'color' => 'schwarz', 'qty' => 2 ),
		);
		$balances = array( 7 => array( 'schwarz' => array( 'lager' => 3 ) ) );
		$holds = array( 10 => array( 7 => array( 'schwarz' => 2 ) ), 20 => array( 7 => array( 'schwarz' => 2 ) ) );
		$result = OrderAllocation::calculate( $lines, $balances, $holds );
		$this->assertEquals( 2, $result[10][7]['schwarz']['assigned'] );
		$this->assertEquals( 1, $result[20][7]['schwarz']['assigned'], 'nachrangig verliert zuerst' );
	}
}
