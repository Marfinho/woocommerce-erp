<?php
/**
 * Objektliste der zusammengesetzten Platte (Metadata/model_settings.config).
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Betrieb\Nesting\PlateComposer;

/**
 * OrcaSlicer slict nur Objekte, die in model_settings.config stehen.
 */
class PlateComposerModelSettingsTest extends TestCase {

	/**
	 * Basis-Datei wie aus Bambu Studio: ein Objekt, eine Kopie, <assemble>.
	 */
	const BASE = '<?xml version="1.0" encoding="UTF-8"?><config>'
		. '<object id="2"><metadata key="name" value="Schale.stl"/><metadata key="extruder" value="1"/><part id="1" subtype="normal_part"><metadata key="name" value="Schale.stl"/></part></object>'
		. '<plate><metadata key="plater_id" value="1"/><metadata key="filament_maps" value="1"/>'
		. '<model_instance><metadata key="object_id" value="2"/><metadata key="instance_id" value="0"/><metadata key="identify_id" value="199"/></model_instance></plate>'
		. '<assemble><assemble_item object_id="2" instance_id="0" transform="1 0 0 0 1 0 0 0 1 0 0 10" offset="0 0 0"/></assemble>'
		. '</config>';

	/**
	 * Liest Objekte und Kopien aus dem Ergebnis.
	 *
	 * @param string $xml Ergebnis.
	 * @return array {objects: id => name, instances: ["id/n"], assemble: int, plate_meta: key => value}
	 */
	private function parse( $xml ) {
		$doc = new DOMDocument();
		$this->assertTrue( $doc->loadXML( $xml ) );
		$x   = new DOMXPath( $doc );
		$out = array( 'objects' => array(), 'instances' => array(), 'assemble' => $x->query( '/config/assemble' )->length, 'plate_meta' => array() );

		foreach ( $x->query( '/config/object' ) as $o ) {
			$out['objects'][ $o->getAttribute( 'id' ) ] = $x->query( 'metadata[@key="name"]', $o )->item( 0 )->getAttribute( 'value' );
		}
		foreach ( $x->query( '/config/plate/model_instance' ) as $i ) {
			$out['instances'][] = $x->query( 'metadata[@key="object_id"]', $i )->item( 0 )->getAttribute( 'value' ) . '/' . $x->query( 'metadata[@key="instance_id"]', $i )->item( 0 )->getAttribute( 'value' );
		}
		foreach ( $x->query( '/config/plate/metadata' ) as $m ) {
			$out['plate_meta'][ $m->getAttribute( 'key' ) ] = $m->getAttribute( 'value' );
		}

		return $out;
	}

	/**
	 * Platte 29 vom 12.12.2026: 2 MFA (Basis), 1 BSM, 3 Wandanker – alle sechs Kopien stehen drin.
	 */
	public function test_alle_objekte_und_kopien_stehen_auf_platte_1() {
		$xml = PlateComposer::model_settings(
			self::BASE,
			array(
				'2' => array( 'name' => 'HZ-MFA', 'count' => 2 ),
				'3' => array( 'name' => 'HZ-BSM', 'count' => 1 ),
				'4' => array( 'name' => 'HZ-BSM-WAND', 'count' => 3 ),
			)
		);
		$r = $this->parse( $xml );

		$this->assertSame( array( '2' => 'Schale.stl', '3' => 'HZ-BSM', '4' => 'HZ-BSM-WAND' ), $r['objects'] );
		$this->assertSame( array( '2/0', '2/1', '3/0', '4/0', '4/1', '4/2' ), $r['instances'] );
		$this->assertSame( 0, $r['assemble'] );
		$this->assertSame( '1', $r['plate_meta']['filament_maps'] );
		$this->assertLessThan( strpos( $xml, '<plate' ), strrpos( $xml, '<object ' ) );
	}

	/**
	 * Ohne lesbare Basis-Datei entsteht eine vollständige neue.
	 */
	public function test_ohne_basis_neue_datei() {
		$r = $this->parse( PlateComposer::model_settings( 'kaputt', array( 7 => array( 'name' => 'HZ-FHR', 'count' => 2 ) ) ) );

		$this->assertSame( array( '7' => 'HZ-FHR' ), $r['objects'] );
		$this->assertSame( array( '7/0', '7/1' ), $r['instances'] );
		$this->assertSame( '1', $r['plate_meta']['plater_id'] );
	}

	/**
	 * Ein Objekt der Basis, das nicht mehr auf der Platte liegt, fällt weg.
	 */
	public function test_fremdes_basisobjekt_faellt_weg() {
		$r = $this->parse( PlateComposer::model_settings( self::BASE, array( 9 => array( 'name' => 'HZ-BSM', 'count' => 1 ) ) ) );

		$this->assertSame( array( '9' => 'HZ-BSM' ), $r['objects'] );
		$this->assertSame( array( '9/0' ), $r['instances'] );
	}
}
