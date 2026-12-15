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

	public function test_verkaufsseiten_haben_einen_platz() {
		$layout = Navigation::layout();

		foreach ( Navigation::items() as $item ) {
			if ( 'verkauf' === $item['area'] ) {
				$this->assertArrayHasKey( $item['id'], $layout, 'Seite ohne Platz im Menü: ' . $item['id'] );
			}
		}
	}
}
