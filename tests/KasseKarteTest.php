<?php
/**
 * Kartenzahlung an der Kasse und Zuordnung der Gutschrift im Bankabgleich.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Pages\Bank;
use Lindenweg16\Erp\Pages\Kasse;
use Lindenweg16\Modules\POS\POSModule;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Lindenweg16\Modules\POS\POSModule
 * @covers \Lindenweg16\Erp\Pages\Bank
 */
class KasseKarteTest extends TestCase {

	public function test_umsatz_nach_zahlungsart() {
		$pos = array(
			(object) array( 'betrag' => '20.00', 'storniert' => 0, 'zahlungsart' => 'bar' ),
			(object) array( 'betrag' => '35.50', 'storniert' => 0, 'zahlungsart' => 'karte' ),
			(object) array( 'betrag' => '10.00', 'storniert' => 1, 'zahlungsart' => 'karte' ),
			(object) array( 'betrag' => '0.10', 'storniert' => 0, 'zahlungsart' => 'karte' ),
			(object) array( 'betrag' => '0.20', 'storniert' => 0, 'zahlungsart' => 'karte' ),
		);

		$this->assertSame( array( 'bar' => 20.0, 'karte' => 35.8 ), POSModule::sum_by_payment( $pos ) );
	}

	public function test_positionen_ohne_zahlungsart_zaehlen_als_bar() {
		$pos = array( (object) array( 'betrag' => '93.00', 'storniert' => 0 ) );

		$this->assertSame( array( 'bar' => 93.0, 'karte' => 0.0 ), POSModule::sum_by_payment( $pos ) );
	}

	public function test_zahlungsart_eingabe() {
		$this->assertSame( 'karte', POSModule::payment_method( 'karte' ) );
		$this->assertSame( 'bar', POSModule::payment_method( '' ) );
		$this->assertSame( 'bar', POSModule::payment_method( 'KARTE; drop' ) );
	}

	public function test_differenz_zaehlt_nur_bargeld() {
		// 50 € Wechselgeld, 100 € Umsatz, davon 40 € Karte: In der Kasse liegen 110 €.
		$this->assertSame( 0.0, Kasse::difference( 50, 110, 100, 40 ) );
		$this->assertSame( -40.0, Kasse::difference( 50, 110, 100, 0 ) );
	}

	public function test_gutschrift_mit_gebuehr() {
		$plan = Bank::card_plan( 117.66, array( 80.0, 40.0 ) );

		$this->assertTrue( $plan['ok'] );
		$this->assertSame( 120.0, $plan['karte'] );
		$this->assertSame( 2.34, $plan['gebuehr'] );
	}

	public function test_gutschrift_ohne_gebuehr() {
		$plan = Bank::card_plan( 35.8, array( 35.8 ) );

		$this->assertTrue( $plan['ok'] );
		$this->assertSame( 0.0, $plan['gebuehr'] );
	}

	public function test_gutschrift_hoeher_als_kartenumsatz_wird_abgelehnt() {
		$plan = Bank::card_plan( 50.01, array( 50.0 ) );

		$this->assertFalse( $plan['ok'] );
		$this->assertNotSame( '', $plan['fehler'] );
	}

	public function test_fremdgeld_erhoeht_die_erlaubte_gutschrift() {
		$plan = Bank::card_plan( 186.38, array( 43.0, 86.0 ), 60.0 );

		$this->assertTrue( $plan['ok'] );
		$this->assertSame( 60.0, $plan['fremd'] );
		$this->assertSame( 2.62, $plan['gebuehr'] );
	}

	public function test_gutschrift_ueber_karte_plus_fremdgeld_wird_abgelehnt() {
		$this->assertFalse( Bank::card_plan( 186.38, array( 43.0, 86.0 ), 50.0 )['ok'] );
		$this->assertFalse( Bank::card_plan( 186.38, array( 43.0, 86.0 ) )['ok'] );
	}

	public function test_lastschrift_und_leere_auswahl_werden_abgelehnt() {
		$this->assertFalse( Bank::card_plan( -10, array( 10.0 ) )['ok'] );
		$this->assertFalse( Bank::card_plan( 10, array() )['ok'] );
		$this->assertFalse( Bank::card_plan( 10, array( 0.0 ) )['ok'] );
	}

	public function test_oberflaeche_hat_beide_zahlungsarten_und_den_dialog() {
		$root  = dirname( __DIR__ );
		$kasse = file_get_contents( $root . '/assets/erp/pages/kasse.js' );
		$bank  = file_get_contents( $root . '/assets/erp/pages/bank.js' );

		$this->assertStringContainsString( "zahlungsart: art", $kasse );
		$this->assertStringContainsString( "'Mit Karte'", $kasse );
		$this->assertStringContainsString( "'/kassentage'", $bank );
	}
}
