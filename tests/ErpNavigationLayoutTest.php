<?php
/**
 * ERP-Menü: jede Seite hat einen festen Platz (sonst landet sie im Profilmenü).
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Navigation;
use PHPUnit\Framework\TestCase;

/**
 * Prüft Navigation::layout() gegen Navigation::items().
 */
class ErpNavigationLayoutTest extends TestCase {

	public function test_jede_seite_hat_einen_platz() {
		$layout = Navigation::layout();

		foreach ( array_keys( Navigation::items() ) as $id ) {
			// „rechte“ und die übrigen Einstellungen stehen ausdrücklich unter „Mehr“.
			$this->assertArrayHasKey( $id, $layout, 'Seite ohne Platz im Menü: ' . $id );
		}
	}

	public function test_jeder_platz_im_layout_ist_bekannt() {
		$sections = Navigation::sections();

		foreach ( Navigation::layout() as $id => $place ) {
			$this->assertArrayHasKey( $place[0], $sections, $id );
			$this->assertNotNull( Navigation::find( $id ), 'Unbekannte Seite im Layout: ' . $id );
		}
	}

	public function test_vier_bereiche_in_der_leiste() {
		$rail = array_keys(
			array_filter(
				Navigation::sections(),
				function ( $s ) {
					return $s[3];
				}
			)
		);

		$this->assertSame( array( 'verkauf', 'werkstatt', 'produkte', 'geld' ), $rail );
	}
}
