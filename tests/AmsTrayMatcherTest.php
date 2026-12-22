<?php
/**
 * AmsTrayMatcher: AMS-Fach zur Farbe der Revision.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Betrieb\Bambu\AmsTrayMatcher;

class AmsTrayMatcherTest extends TestCase {

	/** AMS wie am 12.12.2026 gemeldet: Grün, Beige, Lila, Weiß – drei davon mit GFA01. */
	protected function ams() {
		return array(
			array(
				'id'    => 0,
				'trays' => array(
					array( 'id' => 0, 'type' => 'PLA', 'color' => '3F8E43FF', 'remain' => 24, 'tray_info_idx' => 'GFA00' ),
					array( 'id' => 1, 'type' => 'PLA', 'color' => 'D3C5A3FF', 'remain' => -1, 'tray_info_idx' => 'GFA01' ),
					array( 'id' => 2, 'type' => 'PLA', 'color' => 'AE96D4FF', 'remain' => 8, 'tray_info_idx' => 'GFA01' ),
					array( 'id' => 3, 'type' => 'PLA', 'color' => 'FFFFFFFF', 'remain' => 85, 'tray_info_idx' => 'GFA01' ),
				),
			),
		);
	}

	public function test_weiss_findet_fach_4() {
		$r = AmsTrayMatcher::pick( 'PLA', 'weiß', $this->ams() );
		$this->assertSame( 3, $r['tray'] );
		$this->assertSame( '', $r['reason'] );
	}

	public function test_schreibweisen_und_hexwert() {
		$this->assertSame( 3, AmsTrayMatcher::pick( 'pla', 'Weiss', $this->ams() )['tray'] );
		$this->assertSame( 3, AmsTrayMatcher::pick( 'PLA', '#ffffff', $this->ams() )['tray'] );
		$this->assertSame( 1, AmsTrayMatcher::pick( 'PLA', 'beige', $this->ams() )['tray'] );
	}

	public function test_zweite_ams_einheit_zaehlt_ab_4() {
		$ams = array( array( 'id' => 1, 'trays' => array( array( 'id' => 2, 'type' => 'PLA', 'color' => 'FFFFFFFF' ) ) ) );
		$this->assertSame( 6, AmsTrayMatcher::pick( 'PLA', 'weiß', $ams )['tray'] );
	}

	public function test_ohne_farbe_kein_fach() {
		$r = AmsTrayMatcher::pick( 'PLA', '', $this->ams() );
		$this->assertNull( $r['tray'] );
		$this->assertNotSame( '', $r['reason'] );
	}

	public function test_unbekannte_farbe_kein_fach() {
		$this->assertNull( AmsTrayMatcher::pick( 'PLA', 'GFA01', $this->ams() )['tray'] );
	}

	public function test_falsches_material_kein_fach() {
		$this->assertNull( AmsTrayMatcher::pick( 'PETG', 'weiß', $this->ams() )['tray'] );
	}

	public function test_farbe_nicht_im_ams_kein_fach() {
		$this->assertNull( AmsTrayMatcher::pick( 'PLA', 'schwarz', $this->ams() )['tray'] );
	}

	public function test_zwei_weisse_rollen_erstes_fach() {
		// Stand 12.12.2026: Weiß in Fach 3 und 4 – das erste gilt, der Drucker wechselt selbst.
		$ams = $this->ams();
		$ams[0]['trays'][2]['color'] = 'FFFFFFFF';
		$this->assertSame( 2, AmsTrayMatcher::pick( 'PLA', 'weiß', $ams )['tray'] );
	}

	public function test_naeheres_aber_spaeteres_fach_verliert() {
		$ams = $this->ams();
		$ams[0]['trays'][0]['color'] = 'F0F0F0FF';
		$this->assertSame( 0, AmsTrayMatcher::pick( 'PLA', 'weiß', $ams )['tray'] );
	}

	public function test_leere_rolle_zaehlt_nicht() {
		$ams = $this->ams();
		$ams[0]['trays'][3]['remain'] = 0;
		$this->assertNull( AmsTrayMatcher::pick( 'PLA', 'weiß', $ams )['tray'] );
	}

	/** AMS wie am 22.12.2026: Beige (E8DBB7) liegt vor den beiden weißen Fächern. */
	public function test_beige_zaehlt_nicht_als_weiss(): void {
		$trays = array(
			array( 'id' => 1, 'type' => 'PLA', 'color' => 'E8DBB7FF', 'remain' => 47 ),
			array( 'id' => 2, 'type' => 'PLA', 'color' => 'FFFFFFFF', 'remain' => 82 ),
		);
		$ams   = array( array( 'id' => 0, 'trays' => $trays ) );

		$this->assertSame( 2, AmsTrayMatcher::pick( 'PLA', 'weiss', $ams )['tray'] );
		$this->assertSame( 1, AmsTrayMatcher::pick( 'PLA', 'beige', $ams )['tray'] );

		$nur_beige = array( array( 'id' => 0, 'trays' => array( $trays[0] ) ) );

		$this->assertNull( AmsTrayMatcher::pick( 'PLA', 'weiss', $nur_beige )['tray'] );
	}
}
