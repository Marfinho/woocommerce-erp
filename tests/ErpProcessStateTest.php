<?php
use Lindenweg16\Erp\ProcessState;
use PHPUnit\Framework\TestCase;

class ErpProcessStateTest extends TestCase {
	public function test_versand_folgt_dem_packstatus() {
		$this->assertSame( 'pick', ProcessState::shipping( 'processing', 'kommissioniert', false ) );
		$this->assertSame( 'pack', ProcessState::shipping( 'kommissioniert', 'kommissioniert', false ) );
		$this->assertSame( 'send', ProcessState::shipping( 'kommissioniert', 'kommissioniert', true ) );
		$this->assertSame( 'blocked', ProcessState::shipping( 'cancelled', 'kommissioniert', true ) );
		$this->assertSame( 'done', ProcessState::shipping( 'completed', 'kommissioniert', false ) );
	}

	public function test_klaerfall_kann_nach_abschluss_nur_wieder_geoeffnet_werden() {
		$this->assertSame( 'in_arbeit', ProcessState::case_next( 'offen', 'claim' ) );
		$this->assertSame( 'erledigt', ProcessState::case_next( 'in_arbeit', 'resolve' ) );
		$this->assertNull( ProcessState::case_next( 'erledigt', 'claim' ) );
		$this->assertSame( 'offen', ProcessState::case_next( 'erledigt', 'reopen' ) );
	}
}
