<?php
/**
 * AmsMapping: Fächer aus der AMS-Meldung, Fach-Namen, Material-Hinweis.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Erp\AmsMapping;

class AmsMappingTest extends TestCase {

	public function test_faecher_werden_wie_die_firmware_gezaehlt() {
		$units = array(
			array( 'id' => 0, 'trays' => array( array( 'id' => 0, 'type' => 'PETG', 'color' => '#FF0000FF', 'remain' => 80 ), array( 'id' => 3, 'type' => '', 'remain' => -1 ) ) ),
			array( 'id' => 1, 'trays' => array( array( 'id' => 2, 'type' => 'PLA', 'color' => '00ff00', 'remain' => 5 ) ) ),
		);

		$slots = AmsMapping::slots( $units );

		$this->assertSame( array( 0, 3, 6 ), array_column( $slots, 'tray' ) );
		$this->assertSame( 'AMS 2 Fach 3', $slots[2]['label'] );
		$this->assertSame( 'ff0000', $slots[0]['color'] );
		$this->assertSame( 80, $slots[0]['remain'] );
		$this->assertNull( $slots[1]['remain'] );
		$this->assertSame( '', $slots[1]['color'] );
	}

	public function test_ungueltige_eingabe_gibt_leere_liste() {
		$this->assertSame( array(), AmsMapping::slots( array() ) );
		$this->assertSame( array(), AmsMapping::slots( array( 'x', array( 'id' => 0 ) ) ) );
	}

	public function test_fachname() {
		$this->assertSame( 'AMS 1 Fach 1', AmsMapping::tray_label( 0 ) );
		$this->assertSame( 'AMS 2 Fach 1', AmsMapping::tray_label( 4 ) );
	}

	public function test_materialhinweis() {
		$this->assertSame( '', AmsMapping::material_hint( 'PETG', 'PETG' ) );
		$this->assertSame( '', AmsMapping::material_hint( 'PETG HF', 'PETG' ) );
		$this->assertSame( '', AmsMapping::material_hint( '', 'PLA' ) );
		$this->assertSame( '', AmsMapping::material_hint( 'PLA', '' ) );
		$this->assertNotSame( '', AmsMapping::material_hint( 'PLA', 'PETG' ) );
	}
}
