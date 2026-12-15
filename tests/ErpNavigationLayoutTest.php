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

	public function test_newsletter_hat_einen_eigenen_platz_mit_fuenf_seiten() {
		$this->assertArrayHasKey( 'newsletter', Navigation::sections() );

		$ids = array( 'newsletter', 'newsletter-neu', 'newsletter-empfaenger', 'newsletter-auswertung', 'newsletter-einstellungen' );
		$tabs = array();
		foreach ( $ids as $id ) {
			list( $section, $tab ) = Navigation::place( $id );
			$this->assertSame( 'newsletter', $section, $id );
			$tabs[] = $tab;
		}
		$this->assertCount( 5, array_unique( $tabs ), 'Jede Newsletter-Seite hat ihren eigenen Reiter' );
	}
}
