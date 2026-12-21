<?php
/**
 * Belegerkennung: Händler, Betrag, Datum und Konto aus Text.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Accounting\BelegOcr;
use Lindenweg16\Modules\Accounting\BelegRegeln;
use PHPUnit\Framework\TestCase;

class BelegErkennungTest extends TestCase {

	public function test_bekannter_haendler_gewinnt_vor_der_ersten_zeile() {
		$text = "Rechnung\nBestellung 123\nBambu Lab Europe\nGesamtbetrag 143,53 EUR\n";
		$this->assertSame( 'Bambu Lab', BelegOcr::extract_haendler( $text ) );
		$this->assertSame( '3000', BelegRegeln::konto_vorschlag( 'Bambu Lab', $text ) );
	}

	public function test_versanddienst_in_der_fusszeile_ist_nicht_der_haendler() {
		$text = "Muster Schrauben GmbH\nHauptstraße 1\n12345 Ort\nRechnung\n" . str_repeat( "Zeile\n", 15 ) . "Versand mit DHL\n";
		$this->assertSame( 'Muster Schrauben GmbH', BelegOcr::extract_haendler( $text ) );
	}

	public function test_rechtsform_zeile_vor_adresse_und_eigenem_namen() {
		$text = "Lindenweg 16\nSven Meendermann\nWir liefern GmbH, Weg 3, 12345 Ort\nRechnung Nr. 5\n";
		$this->assertSame( 'Wir liefern GmbH', BelegOcr::extract_haendler( $text ) );
	}

	public function test_betrag_nimmt_brutto_nicht_netto() {
		$text = "Zwischensumme 100,00 EUR\nNettobetrag 100,00 EUR\nMwSt 19% 19,00 EUR\nGesamtbetrag 119,00 EUR\n";
		$this->assertSame( '119.00', BelegOcr::extract_betrag( $text ) );
		$text = "Nettosumme 84,03 €\nSumme 100,00 €\n";
		$this->assertSame( '100.00', BelegOcr::extract_betrag( $text ) );
	}

	public function test_datum_rechnungsdatum_vor_faelligkeit() {
		$text = "Fällig am 30.12.2026\nRechnungsdatum: 14.12.2026\nLieferdatum 10.12.2026\n";
		$this->assertSame( '2026-12-14', BelegOcr::extract_datum( $text ) );
		$this->assertSame( '2026-12-20', BelegOcr::extract_datum( "Datum 20. Dezember 2026" ) );
		$this->assertSame( '2026-12-05', BelegOcr::extract_datum( "Zahlbar bis 01.01.2027\n5.12.26 Kasse 1" ) );
	}

	public function test_konto_regeln() {
		$this->assertSame( '4965', BelegRegeln::konto_vorschlag( 'IONOS', '' ) );
		$this->assertSame( '3000', BelegRegeln::konto_vorschlag( 'Amazon', "PLA Filament 1kg\n" ) );
		$this->assertSame( '4710', BelegRegeln::konto_vorschlag( 'Amazon', "Versandkarton 20 Stück\n" ) );
		$this->assertSame( '', BelegRegeln::konto_vorschlag( 'Unbekannt', "Etwas\n" ) );
	}
}
