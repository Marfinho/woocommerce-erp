<?php
/**
 * Pickliste je Bestellung automatisch beim Zahlungseingang.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\AutoPickliste;
use Lindenweg16\Modules\Lager\Aufkleber;
use PHPUnit\Framework\TestCase;

/**
 * Tests für AutoPickliste.
 */
class AutoPicklisteTest extends TestCase {

	public function test_bezahlt_ergibt_eine_liste() {
		$this->assertSame( 'anlegen', AutoPickliste::entscheiden( 'processing', true, false, false, false ) );
		$this->assertSame( 'anlegen', AutoPickliste::entscheiden( 'wc-processing', true, false, false, false ) );
	}

	public function test_keine_zweite_liste_und_nicht_bei_hub() {
		$this->assertSame( 'nichts', AutoPickliste::entscheiden( 'processing', true, false, true, false ), 'Hat schon eine Liste.' );
		$this->assertSame( 'nichts', AutoPickliste::entscheiden( 'processing', true, true, false, false ), 'Der Lager-Hub legt seine eigene Liste an.' );
		$this->assertSame( 'nichts', AutoPickliste::entscheiden( 'processing', false, false, false, false ), 'Abgeschaltet.' );
		$this->assertSame( 'nichts', AutoPickliste::entscheiden( 'processing', true, false, false, true ), 'Lagerabgang schon gebucht.' );
	}

	public function test_unbezahlt_und_andere_status_ergeben_nichts() {
		foreach ( array( 'on-hold', 'pending', 'completed', 'kommissioniert' ) as $status ) {
			$this->assertSame( 'nichts', AutoPickliste::entscheiden( $status, true, false, false, false ), $status );
		}
	}

	public function test_storno_storniert_nur_vorhandene_liste() {
		$this->assertSame( 'stornieren', AutoPickliste::entscheiden( 'cancelled', true, false, true, false ) );
		$this->assertSame( 'stornieren', AutoPickliste::entscheiden( 'refunded', false, false, true, false ), 'Auch bei abgeschalteter Automatik bleibt keine offene Liste einer stornierten Bestellung stehen.' );
		$this->assertSame( 'nichts', AutoPickliste::entscheiden( 'failed', true, false, false, false ) );
	}

	public function test_nachholen_nimmt_nur_bestellungen_ohne_liste() {
		$lines = array(
			array( 'wc_order_id' => 1, 'article_id' => 3, 'qty' => 1 ),
			array( 'wc_order_id' => 2, 'article_id' => 3, 'qty' => 1 ),
			array( 'wc_order_id' => 2, 'article_id' => 5, 'qty' => 2 ),
		);

		$this->assertSame( array( $lines[1], $lines[2] ), AutoPickliste::ohne_liste( $lines, array( 1 => true ) ) );
		$this->assertSame( array(), AutoPickliste::ohne_liste( $lines, array( 1 => true, 2 => true ) ) );
	}

	public function test_kleinteile_bekommen_keinen_aufkleber() {
		$folge = Aufkleber::folge(
			array(
				array( 'item_type' => 'komponente', 'article_id' => 3, 'qty_required' => 4, 'sort_order' => 0 ),
				array( 'item_type' => 'artikel', 'article_id' => 3, 'qty_required' => 1, 'sort_order' => 1 ),
			),
			array( 3 => array( 'wc_product_id' => 481 ) )
		);

		$this->assertSame( array( 3 ), $folge['ids'], 'Komponente 3 ist nicht Artikel 3.' );
	}

	public function test_abschluss_beim_kommissionieren_und_versenden() {
		$this->assertSame( 'abschliessen', AutoPickliste::entscheiden( 'kommissioniert', true, false, true, true ) );
		$this->assertSame( 'abschliessen', AutoPickliste::entscheiden( 'wc-completed', true, false, true, true ) );
		$this->assertSame( 'nichts', AutoPickliste::entscheiden( 'completed', true, false, false, true ), 'Ohne Liste nichts zu tun.' );
	}
}
