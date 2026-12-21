<?php
/**
 * BambuFehlertexte: Fehlercode → Klartext.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Betrieb\Bambu\BambuFehlertexte;

class BambuFehlertexteTest extends TestCase {

	public function test_code_wird_aus_dem_gespeicherten_text_gelesen() {
		$this->assertSame( 50364422, BambuFehlertexte::code_aus_text( 'Fehlercode 50364422' ) );
		$this->assertSame( 0, BambuFehlertexte::code_aus_text( 'Filament gerissen' ) );
	}

	public function test_hms_schreibweise() {
		$this->assertSame( '0300-8006', BambuFehlertexte::hms( 50364422 ) );
	}

	public function test_text_wird_in_verschachtelter_liste_gefunden() {
		$liste = array( 'data' => array( 'device_error' => array( 'de' => array(
			array( 'ecode' => '03008006', 'intro' => 'Filament ist gerissen.' ),
		) ) ) );
		$this->assertSame( 'Filament ist gerissen.', BambuFehlertexte::in_liste( $liste, '03008006' ) );
		$this->assertSame( '', BambuFehlertexte::in_liste( $liste, '0500400E' ) );
	}

	public function test_bekannter_code_ohne_netz() {
		$this->assertSame( 'Der Druckauftrag wurde abgebrochen.', BambuFehlertexte::text( 50348044 ) );
	}
}
