<?php
/**
 * Preise je Zeile auf der Nachbestellseite.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\ReorderPage;
use PHPUnit\Framework\TestCase;

/**
 * Jede Zeile zeigt UVP, Händlerpreis und rabattierten Preis wie die Preisliste.
 */
class ReorderPricesTest extends TestCase {

	/**
	 * Händlerrabatt wirkt auf den Händlerpreis.
	 */
	public function test_haendlerrabatt_auf_haendlerpreis() {
		$p = ReorderPage::row_prices(
			array( 'price_gross' => 18.4874, 'uvp' => 22.0, 'discountable' => true ),
			30
		);
		$this->assertSame( 22.0, $p['uvp'] );
		$this->assertSame( 18.49, $p['list'] );
		$this->assertSame( 12.94, $p['own'] );
		$this->assertSame( 30.0, $p['pct'] );
	}

	/**
	 * Nicht rabattfähige Artikel behalten den Händlerpreis.
	 */
	public function test_nicht_rabattfaehig_ohne_rabatt() {
		$p = ReorderPage::row_prices(
			array( 'price_gross' => 18.4874, 'uvp' => 22.0, 'discountable' => false ),
			30
		);
		$this->assertSame( 0.0, $p['pct'] );
		$this->assertSame( 18.49, $p['own'] );
	}

	/**
	 * Ohne Händlerrabatt ist der eigene Preis der Händlerpreis.
	 */
	public function test_ohne_rabatt() {
		$p = ReorderPage::row_prices( array( 'price_gross' => 25.21, 'discountable' => true ), 0 );
		$this->assertSame( 25.21, $p['uvp'] );
		$this->assertSame( 25.21, $p['own'] );
	}
}
