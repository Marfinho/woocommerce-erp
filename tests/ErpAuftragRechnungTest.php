<?php
/**
 * Rechnung zum ERP-Auftrag: Zahlungsarten, Zahlungshinweis, Positionen, Mailtext.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Pages\Angebote;
use Lindenweg16\Erp\Pages\AuftragRechnung;
use Lindenweg16\Modules\Accounting\InvoiceGenerator;
use PHPUnit\Framework\TestCase;

class ErpAuftragRechnungTest extends TestCase {

	public function test_bar_und_paypal_sind_sofort_bezahlt() {
		foreach ( array( 'bar', 'paypal' ) as $m ) {
			$p = AuftragRechnung::payment_plan( $m, '2026-12-13', 30 );
			$this->assertSame( 'bezahlt', $p['invoice_status'] );
			$this->assertSame( '2026-12-13', $p['paid_date'] );
			$this->assertSame( 0, $p['terms'] );
		}
	}

	public function test_ueberweisung_bekommt_zahlungsziel() {
		$p = AuftragRechnung::payment_plan( 'ueberweisung', '2026-12-13' );
		$this->assertSame( 'berechnet', $p['invoice_status'] );
		$this->assertNull( $p['paid_date'] );
		$this->assertSame( 14, $p['terms'] );
		$this->assertSame( '2026-12-27', $p['due'] );
		$this->assertSame( 7, AuftragRechnung::payment_plan( 'ueberweisung', '2026-12-13', 7 )['terms'] );
		$this->assertSame( 365, AuftragRechnung::payment_plan( 'ueberweisung', '2026-12-13', 999 )['terms'] );
		$this->assertNull( AuftragRechnung::payment_plan( 'scheck', '2026-12-13' ) );
	}

	public function test_zahlungshinweis() {
		$bar = AuftragRechnung::payment_lines( 'bar', AuftragRechnung::payment_plan( 'bar', '2026-12-13' ), '2026-0042', 'DE00 1234' );
		$this->assertSame( array( 'Betrag am 13.12.2026 bar erhalten. Vielen Dank!' ), $bar );

		$ue = AuftragRechnung::payment_lines( 'ueberweisung', AuftragRechnung::payment_plan( 'ueberweisung', '2026-12-13' ), '2026-0042', 'DE00 1234' );
		$this->assertStringContainsString( '27.12.2026', $ue[0] );
		$this->assertSame( 'IBAN DE00 1234 · Verwendungszweck: 2026-0042', $ue[1] );

		$ohne = AuftragRechnung::payment_lines( 'ueberweisung', AuftragRechnung::payment_plan( 'ueberweisung', '2026-12-13' ), '2026-0042', '' );
		$this->assertSame( 'Verwendungszweck: 2026-0042', $ohne[1] );
	}

	public function test_positionen_ohne_angebot_treffen_den_auftragswert() {
		$pos = AuftragRechnung::positions_from_items(
			array(
				array( 'article_id' => 5, 'color' => 'schwarz', 'qty' => 2, 'unit_price_gross' => 18.7 ),
				array( 'article_id' => 9, 'color' => '', 'qty' => 1, 'unit_price_gross' => 22 ),
			),
			array( 5 => 'Helmhalter' ),
			64.4
		);
		$this->assertCount( 3, $pos );
		$this->assertSame( 'Helmhalter (schwarz)', $pos[0]['title'] );
		$this->assertSame( 'Artikel 9', $pos[1]['title'] );
		$this->assertSame( 5.0, $pos[2]['unit_price_gross'] );
		$this->assertSame( 64.4, Angebote::totals( $pos, 0, 0, true )['total'] );

		$genau = AuftragRechnung::positions_from_items( array( array( 'article_id' => 5, 'qty' => 1, 'unit_price_gross' => 15 ) ), array( 5 => 'Helmhalter' ), 15 );
		$this->assertCount( 1, $genau );
	}

	public function test_staffelrabatt_des_haendlerauftrags_steht_auf_der_rechnung() {
		$items = array(
			array( 'article_id' => 5, 'color' => '', 'qty' => 10, 'unit_price_gross' => 18.49, 'discountable' => 1 ),
			array( 'article_id' => 6, 'color' => '', 'qty' => 1, 'unit_price_gross' => 5, 'discountable' => 0 ),
		);
		// 10 × 18,49 mit 15 % = 157,17; dazu 5 € ohne Rabatt.
		$pos = AuftragRechnung::positions_from_items( $items, array( 5 => 'Brillenhalter', 6 => 'Versandkarton' ), 162.17, 15 );
		$this->assertCount( 2, $pos );
		$this->assertSame( 15.0, $pos[0]['discount_pct'] );
		$this->assertSame( 0.0, $pos[1]['discount_pct'] );
		$this->assertSame( 162.17, Angebote::totals( $pos, 0, 0, true )['total'] );

		// Rundungsdifferenz nach unten wird als Ausgleich ausgewiesen, nie überberechnet.
		$pos = AuftragRechnung::positions_from_items( $items, array(), 162.0, 15 );
		$this->assertSame( 'Ausgleich laut Auftrag', $pos[2]['title'] );
		$this->assertSame( 162.0, Angebote::totals( $pos, 0, 0, true )['total'] );
	}

	public function test_anschrift_ohne_doppelten_namen_und_leerzeilen() {
		$this->assertSame(
			array( 'Max Muster', 'Lindenweg 1', '12345 Ort' ),
			AuftragRechnung::address_lines( 'Max Muster', "Max Muster\n\nLindenweg 1\r\n12345 Ort\n" )
		);
		$this->assertSame( array( 'Barverkauf' ), AuftragRechnung::address_lines( 'Barverkauf', '' ) );
	}

	public function test_gespeicherter_zahlungsplan() {
		$p = AuftragRechnung::stored_plan( 'bar', '2026-12-13', 0, '2026-12-14' );
		$this->assertSame( '2026-12-14', $p['paid_date'] );
		$p = AuftragRechnung::stored_plan( 'ueberweisung', '2026-12-13', 30, '' );
		$this->assertSame( '2027-01-12', $p['due'] );
		$this->assertNull( AuftragRechnung::stored_plan( '', '2026-12-13', 14, '' ) );
	}

	public function test_bankverbindung() {
		$c = array( 'name' => 'Lindenweg 16', 'bank' => 'Vivid', 'iban' => 'DE00 1234', 'bic' => 'TRZODEB2' );
		$this->assertSame( array( 'Kontoinhaber: Lindenweg 16', 'Bank: Vivid', 'IBAN: DE00 1234', 'BIC: TRZODEB2' ), \Lindenweg16\Erp\Kit::bank_lines( $c ) );
		$this->assertSame( array( 'Kontoinhaber: Lindenweg 16', 'IBAN: DE00 1234' ), \Lindenweg16\Erp\Kit::bank_lines( array( 'name' => 'Lindenweg 16', 'iban' => 'DE00 1234', 'bic' => '' ) ) );
		$this->assertSame( array(), \Lindenweg16\Erp\Kit::bank_lines( array( 'name' => 'X', 'bank' => 'Vivid', 'iban' => ' ', 'bic' => 'B' ) ) );
	}

	public function test_mailtext() {
		$t = AuftragRechnung::mail_text( 'Max', '2026-0042', true, 'Lindenweg 16' );
		$this->assertSame( 'Rechnung 2026-0042 von Lindenweg 16', $t['subject'] );
		$this->assertStringContainsString( 'Hallo Max,', $t['body'] );
		$this->assertStringContainsString( 'bereits bezahlt', $t['body'] );
		$this->assertStringContainsString( 'Zahlungsdaten', AuftragRechnung::mail_text( '', 'X', false, 'L' )['body'] );
	}

	public function test_bezug_der_rechnung() {
		$this->assertSame( 'A-12', InvoiceGenerator::reference_label( (object) array( 'order_id' => null, 'order_op_id' => 12 ) ) );
		$this->assertSame( '#345', InvoiceGenerator::reference_label( array( 'order_id' => 345, 'order_op_id' => null ) ) );
		$this->assertSame( '#345', InvoiceGenerator::reference_label( (object) array( 'order_id' => 345 ) ) );
	}

	public function test_direktverkauf_ist_endkunde() {
		$f = Angebote::direct_sale_fields();
		$this->assertSame( 'B2C', $f['customer_type'] );
		$this->assertSame( 'Direktverkauf', $f['channel'] );
		$this->assertSame( 'uvp', $f['price_level'] );
	}
}
