<?php
/**
 * Automatik: was von selbst rausgehen darf.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Automatik;
use PHPUnit\Framework\TestCase;

class ErpAutomatikTest extends TestCase {

	private function item( array $over = array() ) {
		return array_merge( array( 'next_due' => true, 'next_level' => 1, 'email' => 'a@example.org', 'value' => 49.9, 'number' => '#1042' ), $over );
	}

	public function test_faellige_erinnerung_darf_raus() {
		$this->assertTrue( Automatik::may_remind( $this->item(), array() ) );
	}

	public function test_zweite_mahnung_bleibt_handarbeit() {
		$this->assertFalse( Automatik::may_remind( $this->item( array( 'next_level' => 3 ) ), array() ) );
	}

	public function test_offener_eingang_mit_betrag_oder_nummer_haelt_zurueck() {
		$this->assertFalse( Automatik::may_remind( $this->item(), array( array( 'amount' => '49.90', 'purpose' => '' ) ) ) );
		$this->assertFalse( Automatik::may_remind( $this->item(), array( array( 'amount' => '10.00', 'purpose' => 'Rechnung 1042' ) ) ) );
	}

	public function test_schalter_sind_ab_werk_aus() {
		$this->assertSame( array( 'mahnungen' => false, 'etiketten' => false ), Automatik::settings() );
	}
}
