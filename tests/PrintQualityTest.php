<?php
/**
 * Qualitätsstufen (feine Schichthöhe) und Stichtag der Druckplanung.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Betrieb\AutoPlanner;
use Lindenweg16\Modules\Betrieb\Nesting\ProcessOverrides;
use Lindenweg16\Modules\Betrieb\Nesting\ProcessSettings;

/**
 * Prüft Stufe „fein“ im Prozessprofil und die Begrenzung auf den Stichtag.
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
	 * Stichtag: Neuer Bedarf wartet, gedeckter fällt weg, Mengen sinken nur.
	 */
	public function test_stichtag_begrenzt_bedarf() {
		$snapshot = array(
			'5|weiß' => array( 'auftrag' => 2.0, 'lager' => 3.0 ),
			'6|weiß' => array( 'auftrag' => 1.0, 'lager' => 0.0 ),
		);
		$needs    = array(
			array( 'article_id' => 5, 'color' => 'weiß', 'auftrag' => 2.0, 'lager' => 8.0 ),
			array( 'article_id' => 6, 'color' => 'weiß', 'auftrag' => 0.0, 'lager' => 0.0 ),
			array( 'article_id' => 7, 'color' => 'weiß', 'auftrag' => 4.0, 'lager' => 0.0 ),
		);

		$out = AutoPlanner::limit_to_snapshot( $needs, $snapshot );

		$this->assertCount( 1, $out );
		$this->assertSame( 5, $out[0]['article_id'] );
		$this->assertSame( 3.0, $out[0]['lager'] );
	}
}
