<?php
/**
 * Feste Vorgaben für das Prozessprofil (Brim aus).
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Betrieb\Nesting\ProcessOverrides;

/**
 * Prüft, dass das ausgelieferte Prozessprofil keinen Brim mehr hat.
 */
class ProcessOverridesTest extends TestCase {

	/**
	 * Ein Benutzerprofil mit Vererbung bekommt brim_type no_brim, der Rest bleibt.
	 */
	public function test_schaltet_brim_ab() {
		$json = '{"type":"process","from":"User","inherits":"0.20mm Standard @BBL X1C","brim_type":"auto_brim","brim_width":"5","wall_loops":"3"}';
		$data = json_decode( ProcessOverrides::apply_to_profile( $json ), true );

		$this->assertSame( 'no_brim', $data['brim_type'] );
		$this->assertSame( '0.20mm Standard @BBL X1C', $data['inherits'] );
		$this->assertSame( '3', $data['wall_loops'] );
	}

	/**
	 * Fehlt brim_type im Profil (erbt vom Systemprofil), wird er gesetzt.
	 */
	public function test_setzt_fehlenden_brim_type() {
		$data = json_decode( ProcessOverrides::apply_to_profile( '{"type":"process","inherits":"x"}' ), true );

		$this->assertSame( 'no_brim', $data['brim_type'] );
	}

	/**
	 * Schon ohne Brim oder kein JSON-Objekt: Text bleibt unverändert.
	 */
	public function test_laesst_passendes_und_kaputtes_profil_unveraendert() {
		$ok = '{"brim_type":"no_brim"}';
		$this->assertSame( $ok, ProcessOverrides::apply_to_profile( $ok ) );
		$this->assertSame( 'kein json', ProcessOverrides::apply_to_profile( 'kein json' ) );
		$this->assertSame( '[1,2]', ProcessOverrides::apply_to_profile( '[1,2]' ) );
	}
}
