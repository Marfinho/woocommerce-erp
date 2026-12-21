<?php
/**
 * Belegerkennung lernt pro Händler aus Korrekturen.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Pages\BuchBelege;
use Lindenweg16\Modules\Accounting\BelegLernen;
use PHPUnit\Framework\TestCase;

class BelegLernenTest extends TestCase {

	protected function beleg1() {
		return "Schraubenwelt Meier GmbH\nMusterweg 1, 12345 Ort\nwww.schraubenwelt-meier.de\nUSt-IdNr. DE123456789\n"
			. "Rechnung\nRechnungs-Nr.: RE-2026-0042\nBelegdatum: 03.12.2026\nPosition 1 Schrauben 12,00 €\nPosition 2 Muttern 12,00 €\n"
			. "Endsumme inkl. MwSt 24,00 €\n";
	}

	protected function beleg2() {
		return "Schraubenwelt Meier GmbH\nMusterweg 1, 12345 Ort\nwww.schraubenwelt-meier.de\nUSt-IdNr. DE123456789\n"
			. "Rechnung\nRechnungs-Nr.: RE-2026-0077\nBelegdatum: 15.12.2026\nPosition 1 Schrauben 30,00 €\n"
			. "Lieferdatum 16.12.2026\nEndsumme inkl. MwSt 1.234,56 €\nSumme 30,00 €\n";
	}

	protected function gelernt() {
		$neu = BelegLernen::profil_lernen(
			$this->beleg1(),
			array(
				'haendler'   => 'Schraubenwelt Meier',
				'betrag'     => '24.00',
				'datum'      => '2026-12-03',
				'externe_nr' => 'RE-2026-0042',
				'konto'      => '4985',
			)
		);

		return BelegLernen::zusammenfuehren( null, $neu );
	}

	public function test_profil_merkt_stichwort_kennung_und_konto() {
		$p = $this->gelernt();
		$this->assertSame( 'endsumme inkl. mwst', $p['felder']['betrag']['label'] );
		$this->assertSame( 'belegdatum', $p['felder']['datum']['label'] );
		$this->assertSame( 'rechnungs-nr', $p['felder']['externe_nr']['label'] );
		$this->assertSame( '4985', $p['konto'] );
		$this->assertContains( 'ust:DE123456789', $p['kennung'] );
		$this->assertContains( 'web:schraubenwelt-meier.de', $p['kennung'] );
		$this->assertContains( 'name:schraubenwelt meier', $p['kennung'] );
		$this->assertSame( 1, $p['anzahl'] );
	}

	public function test_zweiter_beleg_nimmt_die_gelernten_felder_vor_den_allgemeinen_regeln() {
		$p = $this->gelernt();

		
		$mit  = BuchBelege::ocr_felder( $this->beleg2(), '2026-12-21', array( $p ) );

		$this->assertSame( '1234.56', $mit['felder']['betrag'] );
		$this->assertSame( '2026-12-15', $mit['felder']['datum'] );
		$this->assertSame( 'RE-2026-0077', $mit['felder']['externe_nr'] );
		$this->assertSame( 'Schraubenwelt Meier', $mit['felder']['haendler'] );
		$this->assertSame( '4985', $mit['felder']['konto'] );
		$this->assertNotEmpty( $mit['hinweise'] );
	}

	public function test_fremder_haendler_bleibt_bei_den_allgemeinen_regeln() {
		$p     = $this->gelernt();
		$fremd = "Bambu Lab Europe\nGesamtbetrag 143,53 EUR\nRechnungsdatum: 14.12.2026\n";
		$r     = BuchBelege::ocr_felder( $fremd, '2026-12-21', array( $p ) );

		$this->assertSame( 'Bambu Lab', $r['felder']['haendler'] );
		$this->assertSame( '143.53', $r['felder']['betrag'] );
		$this->assertSame( '3000', $r['felder']['konto'] );
	}

	public function test_kennung_bei_zwei_haendlern_zaehlt_nicht() {
		$a = array(
			'haendler' => 'A',
			'konto'    => '4985',
			'kennung'  => array( 'web:gemeinsam.de' ),
			'felder'   => array(),
			'anzahl'   => 1,
		);
		$b = $a;
		$b['haendler'] = 'B';
		$this->assertNull( BelegLernen::finden( array( $a, $b ), "Rechnung\nwww.gemeinsam.de\n" ) );
		$this->assertSame( 'A', BelegLernen::finden( array( $a ), "Rechnung\nwww.gemeinsam.de\n" )['haendler'] );
	}

	public function test_stichwort_in_vorzeile() {
		$text = "Muster AG\nRechnungsnummer\nR-99887\nGesamtbetrag\n45,90 €\n";
		$p    = BelegLernen::profil_lernen(
			$text,
			array(
				'haendler'   => 'Muster AG',
				'betrag'     => '45.90',
				'datum'      => '',
				'externe_nr' => 'R-99887',
				'konto'      => '',
			)
		);
		$this->assertSame( 'folgende', $p['felder']['externe_nr']['lage'] );
		$neu = "Muster AG\nRechnungsnummer\nR-11223\nGesamtbetrag\n7,50 €\n";
		$w   = BelegLernen::anwenden( BelegLernen::zusammenfuehren( null, $p ), $neu, '2026-12-21' );
		$this->assertSame( 'R-11223', $w['externe_nr'] );
		$this->assertSame( '7.50', $w['betrag'] );
	}

	public function test_zusammenfuehren_zaehlt_und_ueberschreibt_konto_und_stichwort() {
		$alt = $this->gelernt();
		$neu = BelegLernen::profil_lernen(
			$this->beleg2(),
			array(
				'haendler'   => 'Schraubenwelt Meier',
				'betrag'     => '1234.56',
				'datum'      => '2026-12-15',
				'externe_nr' => '',
				'konto'      => '4800',
			)
		);
		$m = BelegLernen::zusammenfuehren( $alt, $neu );
		$this->assertSame( 2, $m['anzahl'] );
		$this->assertSame( '4800', $m['konto'] );
		$this->assertArrayHasKey( 'externe_nr', $m['felder'] );
	}

	public function test_datum_in_der_zukunft_wird_nicht_uebernommen() {
		$p = $this->gelernt();
		$w = BelegLernen::anwenden( $p, "Belegdatum: 15.12.2026\n", '2026-12-10' );
		$this->assertArrayNotHasKey( 'datum', $w );
	}

	public function test_ohne_haendler_oder_text_wird_nichts_gelernt() {
		$this->assertNull( BelegLernen::profil_lernen( 'Text', array( 'haendler' => '' ) ) );
		$this->assertNull( BelegLernen::profil_lernen( '', array( 'haendler' => 'X Y Z' ) ) );
	}
}
