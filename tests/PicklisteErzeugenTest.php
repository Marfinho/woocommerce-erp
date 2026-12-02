<?php
/**
 * Das ERP erzeugt Picklisten aus offenen Bestellungen selbst.
 *
 * Vorher ging das nur über den Knopf der Klassischen Ansicht; die native Seite
 * „Picklisten“ konnte Listen nur abarbeiten.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;

/**
 * Verdrahtung von Route, Recht und Oberfläche.
 */
class PicklisteErzeugenTest extends TestCase {

	/**
	 * Beide Routen hängen am Recht der klassischen Aktion.
	 */
	public function test_routen_nutzen_das_recht_der_klassischen_aktion() {
		$php = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Erp/Pages/Lager.php' );

		$this->assertStringContainsString( "'/erp/picklisten/erzeugen', 'POST', 'pickliste_erzeugen', \$api->needs( \$rules['lw16_betrieb_make_picklist'] )", $php );
		$this->assertStringContainsString( "'/erp/picklisten/bestellungen', 'GET', 'pickliste_vorschau', \$api->needs( \$rules['lw16_betrieb_make_picklist'] )", $php );
		$this->assertTrue( method_exists( \Lindenweg16\Erp\Pages\Lager::class, 'pickliste_erzeugen' ) );
		$this->assertTrue( method_exists( \Lindenweg16\Erp\Pages\Lager::class, 'pickliste_vorschau' ) );
	}

	/**
	 * Listen entstehen je Bestellung von selbst; der Knopf holt nur fehlende nach.
	 */
	public function test_seite_holt_nur_fehlende_listen_nach() {
		$js  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/erp/erp.js' );
		$php = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Erp/Pages/Lager.php' );

		$this->assertStringContainsString( "api('picklisten/erzeugen'", $js );
		$this->assertStringContainsString( 'Fehlende Pickliste anlegen', $js );
		$this->assertStringContainsString( 'if (!d.lines) { return; }', $js, 'Ohne Bestellung ohne Liste kein Kasten.' );
		$this->assertSame( 2, substr_count( $php, 'AutoPickliste::offene_zeilen_ohne_liste()' ), 'Vorschau und Erzeugen nehmen nur Bestellungen ohne Liste – sonst stünde Ware doppelt auf Listen.' );
	}
}
