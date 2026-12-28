<?php
/**
 * Slicer-Einstellungen je Slicing-Profil.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Erp\Pages\BambuDruck;
use Lindenweg16\Modules\Betrieb\Nesting\ProcessOverrides;
use Lindenweg16\Modules\Betrieb\Nesting\ProcessSettings;

/**
 * Prüft Eingabeprüfung, Speicherform und das Einsetzen ins Prozessprofil.
 */
class ProcessSettingsTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['lw16_test_options'][ ProcessSettings::OPTION ] );
	}

	public function test_bringt_werte_in_die_textform_von_orcaslicer() {
		$r = ProcessSettings::clean(
			array(
				'brim_type'             => 'outer_only',
				'brim_width'            => '3,50',
				'sparse_infill_density' => '25 %',
				'sparse_infill_pattern' => 'gyroid',
				'wall_loops'            => '3',
				'layer_height'          => '0.20',
				'enable_support'        => '1',
				'support_type'          => 'tree(auto)',
				'top_shell_layers'      => '',
				'unbekannt'             => '5',
			)
		);

		$this->assertSame( array(), $r['errors'] );
		$this->assertSame(
			array(
				'brim_type'             => 'outer_only',
				'brim_width'            => '3.5',
				'sparse_infill_density' => '25%',
				'sparse_infill_pattern' => 'gyroid',
				'wall_loops'            => '3',
				'layer_height'          => '0.2',
				'enable_support'        => '1',
				'support_type'          => 'tree(auto)',
			),
			$r['values']
		);
	}

	public function test_glaetten_werte_in_textform() {
		$r = ProcessSettings::clean(
			array(
				'ironing_flow'    => '15 %',
				'ironing_spacing' => '0,10',
				'ironing_speed'   => '30',
				'ironing_angle'   => '90',
			)
		);

		$this->assertSame( array(), $r['errors'] );
		$this->assertEquals(
			array(
				'ironing_flow'    => '15%',
				'ironing_spacing' => '0.1',
				'ironing_speed'   => '30',
				'ironing_angle'   => '90',
			),
			$r['values']
		);
	}

	public function test_lehnt_falsche_werte_ab() {
		$r = ProcessSettings::clean(
			array(
				'brim_type'             => 'irgendwas',
				'sparse_infill_density' => '120',
				'wall_loops'            => '2.5',
				'layer_height'          => '0.5',
				'bottom_shell_layers'   => '-1',
			)
		);

		$this->assertSame( array(), $r['values'] );
		$this->assertCount( 5, $r['errors'] );
	}

	public function test_erp_werte_kommen_ins_prozessprofil_und_schlagen_die_brim_vorgabe() {
		$GLOBALS['lw16_test_options'][ ProcessSettings::OPTION ] = array(
			7 => array( 'brim_type' => 'auto_brim', 'sparse_infill_density' => '30%', 'fremd' => 'x' ),
		);
		$json = '{"type":"process","inherits":"0.20mm Standard @BBL X1C","sparse_infill_density":"15%","wall_loops":"2"}';

		$data = json_decode( ProcessOverrides::apply_to_profile( $json, 7 ), true );
		$this->assertSame( 'auto_brim', $data['brim_type'] );
		$this->assertSame( '30%', $data['sparse_infill_density'] );
		$this->assertSame( '2', $data['wall_loops'] );
		$this->assertArrayNotHasKey( 'fremd', $data );

		// Anderes Profil ohne ERP-Werte: nur die feste Vorgabe.
		$other = json_decode( ProcessOverrides::apply_to_profile( $json, 8 ), true );
		$this->assertSame( 'no_brim', $other['brim_type'] );
		$this->assertSame( '15%', $other['sparse_infill_density'] );
	}

	public function test_z_contouring_wird_pro_profil_an_orca_uebergeben() {
		$source = '{"type":"process","zaa_enabled":"1"}';
		foreach ( array( '0', '1' ) as $value ) {
			$clean = ProcessSettings::clean( array( 'zaa_enabled' => $value ) );
			$this->assertSame( array( 'zaa_enabled' => $value ), $clean['values'] );
			$this->assertSame( array(), $clean['errors'] );
			ProcessSettings::save( 7, $clean['values'] );

			$data = json_decode( ProcessOverrides::apply_to_profile( $source, 7 ), true );
			$this->assertSame( $value, $data['zaa_enabled'] );
		}

		$inherit = ProcessSettings::clean( array( 'zaa_enabled' => '' ) );
		$this->assertSame( array(), $inherit['values'] );
		ProcessSettings::save( 7, $inherit['values'] );
		$this->assertSame( '1', json_decode( ProcessOverrides::apply_to_profile( $source, 7 ), true )['zaa_enabled'] );
		$this->assertCount( 1, ProcessSettings::clean( array( 'zaa_enabled' => '2' ) )['errors'] );
	}

	public function test_werte_aus_der_profildatei() {
		$this->assertSame(
			array( 'brim_type' => 'auto_brim', 'wall_loops' => '3' ),
			ProcessSettings::file_values( '{"brim_type":"auto_brim","wall_loops":"3","name":"x"}' )
		);
		$this->assertSame( array(), ProcessSettings::file_values( 'kein json' ) );
	}

	public function test_maske_zeigt_brim_vorgabe_und_gespeicherte_werte() {
		$profile = (object) array( 'id' => 7, 'material' => 'PLA', 'printer_model' => 'X1C' );
		$payload = BambuDruck::settings_payload( $profile, array( 'brim_type' => 'auto_brim', 'sparse_infill_density' => '15%' ), array( 'sparse_infill_density' => '30%' ) );
		$by_key  = array();
		foreach ( $payload['fields'] as $f ) {
			$by_key[ $f['key'] ] = $f;
		}

		$this->assertSame( 'PLA · X1C', $payload['title'] );
		$this->assertSame( 'no_brim', $by_key['brim_type']['base'] );
		$this->assertSame( '15', $by_key['sparse_infill_density']['base'] );
		$this->assertSame( '30', $by_key['sparse_infill_density']['value'] );
		$this->assertSame( '', $by_key['wall_loops']['base'] );
	}

	public function test_drucker_einstellungen_gewinnen_gegen_profil() {
		ProcessSettings::save( 7, array( 'sparse_infill_density' => '15%', 'wall_loops' => '3' ) );
		ProcessSettings::save_printer( 'x1c_1', array( 'sparse_infill_density' => '40%', 'seam_position' => 'back' ) );

		$source = '{"type":"process","sparse_infill_density":"10%"}';
		$x1c    = json_decode( ProcessOverrides::apply_to_profile( $source, 7, 'x1c_1' ), true );
		$other  = json_decode( ProcessOverrides::apply_to_profile( $source, 7, 'p1s_2' ), true );

		$this->assertSame( '40%', $x1c['sparse_infill_density'] );
		$this->assertSame( 'back', $x1c['seam_position'] );
		$this->assertSame( '3', $x1c['wall_loops'] );
		$this->assertSame( '15%', $other['sparse_infill_density'] );
		$this->assertArrayNotHasKey( 'seam_position', $other );

		ProcessSettings::save_printer( 'x1c_1', array() );
		$this->assertSame( array(), ProcessSettings::for_printer( 'x1c_1' ) );
	}

	public function test_maske_fuer_drucker() {
		$payload = BambuDruck::printer_settings_payload( (object) array( 'printer_id' => 'x1c_1', 'name' => 'X1C-1', 'printer_model' => 'X1C' ), array( 'wall_loops' => '4' ) );
		$by_key  = array();
		foreach ( $payload['fields'] as $f ) {
			$by_key[ $f['key'] ] = $f;
		}

		$this->assertSame( 'x1c_1', $payload['printer_id'] );
		$this->assertSame( 'X1C-1', $payload['title'] );
		$this->assertSame( '4', $by_key['wall_loops']['value'] );
		$this->assertSame( '', $by_key['sparse_infill_density']['base'] );
	}
}
