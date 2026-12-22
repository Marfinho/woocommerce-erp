<?php
/**
 * Qualitätsstufen (feine Schichthöhe).
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Betrieb\Nesting\ProcessOverrides;
use Lindenweg16\Modules\Betrieb\Nesting\ProcessSettings;

/**
 * Prüft Stufe „fein“ im Prozessprofil .
 */
class PrintQualityTest extends TestCase {

	/**
	 * Unbekannte oder leere Stufe zählt als Standard.
	 */
	public function test_unbekannte_stufe_ist_standard() {
		$this->assertSame( 'fein', ProcessSettings::clean_quality( 'fein' ) );
		$this->assertSame( '', ProcessSettings::clean_quality( 'ultra' ) );
		$this->assertSame( '', ProcessSettings::clean_quality( null ) );
	}

	/**
	 * Stufe fein setzt 0,12 mm; Standard lässt die Schichthöhe im Profil.
	 */
	public function test_fein_setzt_schichthoehe() {
		$json = '{"type":"process","inherits":"x","layer_height":"0.2"}';
		$fein = json_decode( ProcessOverrides::apply_to_profile( $json, 0, '', 'fein' ), true );
		$std  = json_decode( ProcessOverrides::apply_to_profile( $json, 0, '', '' ), true );

		$this->assertSame( '0.12', $fein['layer_height'] );
		$this->assertSame( '0.2', $std['layer_height'] );
		$this->assertSame( 'no_brim', $fein['brim_type'] );
	}

	/**
	 * Neue Felder für Überhänge nimmt die Prüfung an und lehnt Unsinn ab.
	 */
	public function test_ueberhang_felder() {
		$ok = ProcessSettings::clean( array( 'enable_overhang_speed' => '1', 'overhang_3_4_speed' => '25', 'bridge_speed' => '30' ) );

		$this->assertSame( array(), $ok['errors'] );
		$this->assertSame( '25', $ok['values']['overhang_3_4_speed'] );

		$bad = ProcessSettings::clean( array( 'overhang_4_4_speed' => '9999' ) );

		$this->assertNotEmpty( $bad['errors'] );
	}

	/**
	 * Eigene Werte einer Revision: prüfen, sortiert speichern, wieder lesen.
	 */
	public function test_revisionswerte() {
		$r = ProcessSettings::clean_revision( '{"wall_loops":"4","layer_height":"0,1","unbekannt":"x"}' );

		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( array( 'layer_height' => '0.1', 'wall_loops' => '4' ), ProcessSettings::decode_revision( $r['json'] ) );
		$this->assertSame( '', ProcessSettings::clean_revision( '' )['json'] );
		$this->assertNotEmpty( ProcessSettings::clean_revision( '{"layer_height":"5"}' )['errors'] );
	}

	/**
	 * Eigene Werte gewinnen zuletzt, auch gegen die Stufe.
	 */
	public function test_eigene_werte_gewinnen() {
		$json = '{"type":"process","inherits":"x","layer_height":"0.2"}';
		$data = json_decode( ProcessOverrides::apply_to_profile( $json, 0, '', 'fein', array( 'layer_height' => '0.08', 'unbekannt' => '1' ) ), true );

		$this->assertSame( '0.08', $data['layer_height'] );
		$this->assertArrayNotHasKey( 'unbekannt', $data );
	}

	/**
	 * Ein Testdruck bringt seine Werte in der Plattenanordnung mit.
	 */
	public function test_testdruck_werte_in_platte() {
		$placements = '{"items":[{"article_id":5}],"process_overrides":{"wall_loops":"6"},"test_quality":"fein"}';

		$this->assertSame( array( 'wall_loops' => '6' ), \Lindenweg16\Modules\Betrieb\Nesting\PlateQuality::settings_of_placements( $placements ) );
		$this->assertSame( 'fein', \Lindenweg16\Modules\Betrieb\Nesting\PlateQuality::of_placements( $placements ) );
	}
}
