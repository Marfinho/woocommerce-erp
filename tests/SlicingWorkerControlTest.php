<?php
/**
 * Fernsteuerung des Slicing-Workers aus dem ERP: reine Regeln.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\Nesting\SlicingWorkerControl;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/Modules/Betrieb/Nesting/SlicingWorkerControl.php';

class SlicingWorkerControlTest extends TestCase {

	private function src( $path ) {
		return (string) file_get_contents( dirname( __DIR__ ) . '/' . $path );
	}

	private function code() {
		return array( 'version' => '2.0.0', 'sha256' => str_repeat( 'a', 64 ), 'size' => 10 );
	}

	public function test_worker_datei_im_plugin_hat_version_und_pruefsumme() {
		$code = $this->src( 'raspberry-pi/slicing_worker.py' );
		$info = SlicingWorkerControl::code_info_from( $code );

		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', $info['version'] );
		$this->assertSame( hash( 'sha256', $code ), $info['sha256'] );
	}

	public function test_einstellungen_leer_heisst_wert_vom_pi() {
		$r = SlicingWorkerControl::clean_settings( array( 'slicer_timeout' => '900', 'idle_poll_max' => '' ) );
		$this->assertSame( array( 'slicer_timeout' => 900 ), $r['values'] );
		$this->assertSame( array(), $r['errors'] );
	}

	public function test_einstellungen_ausserhalb_der_grenzen_werden_abgelehnt() {
		$r = SlicingWorkerControl::clean_settings( array( 'slicer_timeout' => '5', 'download_attempts' => 'drei' ) );
		$this->assertSame( array(), $r['values'] );
		$this->assertCount( 2, $r['errors'] );
	}

	public function test_grenzen_im_erp_und_im_worker_stimmen_ueberein() {
		$py = $this->src( 'raspberry-pi/slicing_worker.py' );
		foreach ( SlicingWorkerControl::fields() as $key => $def ) {
			$this->assertMatchesRegularExpression( '/"' . $key . '": \("[A-Z_]+", ' . $def['min'] . ', ' . $def['max'] . '\)/', $py, $key );
		}
	}

	public function test_lebenszeichen_wird_gekuerzt_und_geprueft() {
		$s = SlicingWorkerControl::clean_status(
			array(
				'version'     => '2.0.0',
				'sha256'      => 'KEIN-HASH',
				'code_source' => 'irgendwas',
				'last_error'  => str_repeat( 'x', 5000 ),
				'settings'    => array( 'slicer_timeout' => 900, 'fremd' => 1 ),
			),
			1000
		);
		$this->assertSame( 1000, $s['seen'] );
		$this->assertSame( '', $s['sha256'] );
		$this->assertSame( 'image', $s['code_source'] );
		$this->assertSame( 1000, strlen( $s['last_error'] ) );
		$this->assertSame( array( 'slicer_timeout' => 900 ), $s['settings'] );
	}

	public function test_befehl_gilt_erst_mit_passender_id_als_erledigt() {
		$cmd = array( 'id' => 'abc', 'type' => 'restart' );
		$this->assertNull( SlicingWorkerControl::command_result( array(), $cmd, 5 ) );
		$this->assertNull( SlicingWorkerControl::command_result( array( 'done' => array( 'id' => 'alt', 'ok' => true ) ), $cmd, 5 ) );
		$r = SlicingWorkerControl::command_result( array( 'done' => array( 'id' => 'abc', 'ok' => true, 'message' => 'ok' ) ), $cmd, 5 );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 'restart', $r['type'] );
	}

	public function test_update_nur_mit_pruefsumme_und_anderem_stand() {
		$code = $this->code();

		$cmd = SlicingWorkerControl::build_command( 'update', $code, array( 'sha256' => str_repeat( 'b', 64 ) ), 1 );
		$this->assertSame( $code['sha256'], $cmd['sha256'] );
		$this->assertSame( '2.0.0', $cmd['version'] );

		$this->assertIsString( SlicingWorkerControl::build_command( 'update', $code, array( 'sha256' => $code['sha256'] ), 1 ) );
		$this->assertIsString( SlicingWorkerControl::build_command( 'update', null, array(), 1 ) );
		$this->assertIsString( SlicingWorkerControl::build_command( 'loeschen', $code, array(), 1 ) );
	}

	public function test_antwort_traegt_pruefsumme_nur_beim_update() {
		$r = SlicingWorkerControl::heartbeat_response( array( 'slicer_timeout' => 900 ), array( 'id' => 'x', 'type' => 'restart', 'sha256' => 'egal' ) );
		$this->assertSame( array( 'id' => 'x', 'type' => 'restart' ), $r['command'] );

		$r = SlicingWorkerControl::heartbeat_response( array(), array( 'id' => 'y', 'type' => 'update', 'sha256' => 'abc', 'version' => '2' ) );
		$this->assertSame( 'abc', $r['command']['sha256'] );
		$this->assertSame( '{}', json_encode( $r['settings'] ), 'Leere Einstellungen als Objekt, nicht als Liste' );
	}

	public function test_uebersicht_erkennt_offline_und_update() {
		$code   = $this->code();
		$status = array( 'seen' => 1000, 'sha256' => str_repeat( 'b', 64 ), 'settings' => array( 'slicer_timeout' => 600 ) );

		$o = SlicingWorkerControl::overview_from( $status, array(), $code, null, null, array(), 1100 );
		$this->assertTrue( $o['online'] );
		$this->assertTrue( $o['update'] );
		$this->assertSame( '600', $o['fields'][0]['current'] );

		$o = SlicingWorkerControl::overview_from( $status, array(), $code, null, null, array(), 1000 + SlicingWorkerControl::ONLINE_SECONDS + 1 );
		$this->assertFalse( $o['online'] );

		$status['sha256'] = $code['sha256'];
		$o = SlicingWorkerControl::overview_from( $status, array(), $code, null, null, array(), 1100 );
		$this->assertFalse( $o['update'] );

		$o = SlicingWorkerControl::overview_from( array(), array(), $code, null, null, array(), 1100 );
		$this->assertFalse( $o['known'] );
		$this->assertFalse( $o['update'] );
	}

	public function test_code_nur_mit_offenem_update_befehl() {
		$php = $this->src( 'includes/Modules/Betrieb/Nesting/SlicingRestApi.php' );
		$this->assertStringContainsString( "'update' !== \$command['type']", $php );
		$this->assertStringContainsString( "\$info['sha256'] !== \$command['sha256']", $php );
	}

	public function test_erp_routen_und_rechte() {
		$php = $this->src( 'includes/Erp/Pages/BambuDruck.php' );
		$this->assertStringContainsString( "'bambu/worker', 'GET', 'worker', \$profile", $php );
		$this->assertStringContainsString( "'bambu/worker/befehl', 'POST', 'worker_command', \$edit", $php );
		$this->assertStringContainsString( "'bambu/worker/einstellungen', 'POST', 'worker_settings_save', \$edit", $php );
		$js = $this->src( 'assets/erp/pages/produktion.js' );
		$this->assertStringContainsString( "['worker', 'Slicing-Worker']", $js );
	}
}
