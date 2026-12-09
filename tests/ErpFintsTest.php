<?php
/**
 * FinTS: Eingaben, Zeitraum, TAN-Verfahren, MT940-Umwandlung, Fehlertexte,
 * Laden der mitgelieferten Bibliothek.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Fints;
use PHPUnit\Framework\TestCase;

class ErpFintsTest extends TestCase {

	public function test_produkt_id() {
		$this->assertTrue( Fints::looks_like_product_id( '9FA6681DEC0CF3046BFC2F8A6' ) );
		$this->assertTrue( Fints::looks_like_product_id( ' 9FA6681DEC0CF3046BFC2F8A6 ' ) );
		$this->assertFalse( Fints::looks_like_product_id( 'kurz' ) );
		$this->assertFalse( Fints::looks_like_product_id( '9FA6681DEC-0CF3046' ) );
	}

	public function test_server_und_blz() {
		$this->assertTrue( Fints::valid_url( Fints::VIVID_URL ) );
		$this->assertFalse( Fints::valid_url( 'http://api.prime.vivid.money/fints' ) );
		$this->assertFalse( Fints::valid_url( 'api.prime.vivid.money/fints' ) );
		$this->assertTrue( Fints::valid_blz( Fints::VIVID_BLZ ) );
		$this->assertFalse( Fints::valid_blz( '2022086' ) );
		$this->assertFalse( Fints::valid_blz( '2022O867' ) );
	}

	public function test_kennung() {
		$this->assertSame( '+4915112345678', Fints::clean_user( ' +49 151 1234 5678 ' ) );
		$this->assertSame( '+4915112345678', Fints::clean_user( '004915112345678' ) );
		$this->assertSame( '+49…5678', Fints::user_hint( '+4915112345678' ) );
		$this->assertSame( 'abc', Fints::user_hint( 'abc' ) );
	}

	public function test_produktversion_hoechstens_fuenf_zeichen() {
		$this->assertSame( '0.118', Fints::product_version( '0.118.0' ) );
		$this->assertSame( '1.2', Fints::product_version( '1.2.10' ) );
		$this->assertSame( '12.34', Fints::product_version( '12.345.6' ) );
		$this->assertLessThanOrEqual( 5, strlen( Fints::product_version( '123.456.7' ) ) );
	}

	public function test_zeitraum() {
		// Erster Abruf: 90 Tage.
		$this->assertSame( array( 'from' => '2026-09-11', 'to' => '2026-12-09' ), Fints::date_range( '', '2026-12-09' ) );
		// Danach: 14 Tage vor dem letzten Abruf.
		$this->assertSame( array( 'from' => '2026-11-24', 'to' => '2026-12-09' ), Fints::date_range( '2026-12-08 10:00:00', '2026-12-09' ) );
		// Lange nicht abgerufen: höchstens 90 Tage.
		$this->assertSame( '2026-09-11', Fints::date_range( '2026-01-01 10:00:00', '2026-12-09' )['from'] );
	}

	public function test_tan_verfahren_mit_app_freigabe_zuerst() {
		$modes = array(
			array( 'id' => 920, 'name' => 'smsTAN', 'decoupled' => false ),
			array( 'id' => 946, 'name' => 'Vivid App', 'decoupled' => true ),
		);
		$this->assertSame( 946, Fints::pick_tan_mode( $modes ) );
		$this->assertSame( 920, Fints::pick_tan_mode( array( $modes[0] ) ) );
		$this->assertNull( Fints::pick_tan_mode( array() ) );
	}

	public function test_mt940_zeile() {
		$row = Fints::mt940_row(
			array(
				'booked'       => true,
				'booking_date' => '2026-12-01',
				'value_date'   => '2026-12-01',
				'amount'       => 49.9,
				'debit'        => false,
				'name'         => ' Radhaus Müller ',
				'iban'         => 'de12 3456 7890 1234 5678 90',
				'purpose'      => "RE-2026-0042\n Haster Haken",
				'end_to_end'   => 'NOTPROVIDED',
			)
		);
		$this->assertSame( 49.9, $row['amount'] );
		$this->assertSame( 'Radhaus Müller', $row['counterparty'] );
		$this->assertSame( 'DE12345678901234567890', $row['counterparty_iban'] );
		$this->assertSame( 'RE-2026-0042 Haster Haken', $row['purpose'] );
		$this->assertSame( '', $row['end_to_end'] );

		$out = Fints::mt940_row( array( 'booked' => true, 'booking_date' => '2026-12-02', 'amount' => 12.5, 'debit' => true ) );
		$this->assertSame( -12.5, $out['amount'] );

		$this->assertNull( Fints::mt940_row( array( 'booked' => false, 'amount' => 1 ) ) );
	}

	public function test_fehlertexte() {
		$this->assertStringContainsString( 'gesperrt', Fints::error_text( array( 9933 ), array() ) );
		$this->assertStringContainsString( 'gelöscht', Fints::error_text( array( 9942 ), array( 'PIN ungültig' ) ) );
		$this->assertStringContainsString( 'Produkt-ID', Fints::error_text( array( 9050 ), array( 'Produkt nicht registriert' ) ) );
		$this->assertSame( 'Die Bank meldet: Auftrag abgelehnt', Fints::error_text( array( 9050 ), array( 'Auftrag abgelehnt' ) ) );
		$this->assertSame( 'Die Bank hat den Abruf abgelehnt.', Fints::error_text( array(), array() ) );
	}

	public function test_camt_ohne_buchungen_ist_kein_fehler() {
		$leer = '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.052.001.08"><BkToCstmrAcctRpt><Rpt><Id>1</Id></Rpt></BkToCstmrAcctRpt></Document>';
		$this->assertTrue( Fints::camt_is_empty( $leer ) );
		$this->assertFalse( Fints::camt_is_empty( str_replace( '<Id>1</Id>', '<Ntry><Amt Ccy="EUR">1</Amt></Ntry>', $leer ) ) );
		$this->assertFalse( Fints::camt_is_empty( 'kaputt' ) );
	}

	public function test_bibliothek_laedt() {
		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			$this->markTestSkipped( 'curl oder sodium fehlt.' );
		}
		$this->assertSame( '', Fints::missing_requirement() );
		$this->assertTrue( Fints::load_library() );
		$this->assertTrue( class_exists( '\Fhp\FinTs' ) );
		$this->assertTrue( class_exists( '\Fhp\Action\GetStatementOfAccountXML' ) );
		$this->assertTrue( interface_exists( '\Psr\Log\LoggerInterface' ) );
	}

	public function test_mt940_der_bibliothek_ergibt_zeilen() {
		if ( ! Fints::load_library() ) {
			$this->markTestSkipped( 'Bibliothek nicht ladbar.' );
		}
		$mt940 = ":20:STARTUMSE\r\n:25:20220867/1234567890\r\n:28C:00000/001\r\n:60F:C261130EUR100,00\r\n"
			. ":61:2612011201CR49,90NMSCNONREF\r\n:86:166?00GUTSCHRIFT?20EREF+E2E-1?21SVWZ+RE-2026-0042?22Haster Haken?30COBADEFFXXX?31DE12345678901234567890?32Radhaus Mueller\r\n"
			. ":62F:C261201EUR149,90\r\n-";
		$parser = new \Fhp\MT940\MT940();
		$soa    = \Fhp\Model\StatementOfAccount\StatementOfAccount::fromMT940Array( $parser->parse( $mt940 ) );
		$rows   = array();
		foreach ( $soa->getStatements() as $st ) {
			foreach ( $st->getTransactions() as $t ) {
				$rows[] = Fints::mt940_row(
					array(
						'booked'       => $t->getBooked(),
						'booking_date' => $t->getBookingDate() ? $t->getBookingDate()->format( 'Y-m-d' ) : '',
						'value_date'   => $t->getValutaDate() ? $t->getValutaDate()->format( 'Y-m-d' ) : '',
						'amount'       => $t->getAmount(),
						'debit'        => \Fhp\Model\StatementOfAccount\Transaction::CD_DEBIT === $t->getCreditDebit(),
						'name'         => $t->getName(),
						'iban'         => $t->getAccountNumber(),
						'purpose'      => $t->getMainDescription(),
						'end_to_end'   => $t->getEndToEndID(),
					)
				);
			}
		}
		$this->assertCount( 1, $rows );
		$this->assertSame( '2026-12-01', $rows[0]['booking_date'] );
		$this->assertSame( 49.9, $rows[0]['amount'] );
		$this->assertSame( 'Radhaus Mueller', $rows[0]['counterparty'] );
		$this->assertSame( 'DE12345678901234567890', $rows[0]['counterparty_iban'] );
		$this->assertStringContainsString( 'RE-2026-0042', $rows[0]['purpose'] );
		$this->assertSame( 'E2E-1', $rows[0]['end_to_end'] );
	}
}
