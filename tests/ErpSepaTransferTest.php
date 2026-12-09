<?php
/**
 * SEPA-Überweisung: IBAN, BIC, Text, Betrag, Prüfung, pain.001, Empfängerprüfung.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\SepaTransfer;
use PHPUnit\Framework\TestCase;

class ErpSepaTransferTest extends TestCase {

	public function test_iban() {
		$this->assertTrue( SepaTransfer::valid_iban( 'DE89 3704 0044 0532 0130 00' ) );
		$this->assertTrue( SepaTransfer::valid_iban( 'de89370400440532013000' ) );
		$this->assertTrue( SepaTransfer::valid_iban( 'AT611904300234573201' ) );
		$this->assertTrue( SepaTransfer::valid_iban( 'NL91ABNA0417164300' ) );
		$this->assertFalse( SepaTransfer::valid_iban( 'DE89370400440532013001' ) );
		$this->assertFalse( SepaTransfer::valid_iban( 'DE8937040044053201300' ) );
		$this->assertFalse( SepaTransfer::valid_iban( 'Hallo' ) );
		$this->assertSame( 'DE89370400440532013000', SepaTransfer::clean_iban( ' de89-3704 0044 0532 0130 00 ' ) );
	}

	public function test_bic() {
		$this->assertTrue( SepaTransfer::valid_bic( '' ) );
		$this->assertTrue( SepaTransfer::valid_bic( 'COBADEFFXXX' ) );
		$this->assertTrue( SepaTransfer::valid_bic( 'cobadeff' ) );
		$this->assertFalse( SepaTransfer::valid_bic( 'COBADE' ) );
	}

	public function test_text_im_sepa_zeichensatz() {
		$this->assertSame( 'Mueller + Soehne GmbH', SepaTransfer::sepa_text( 'Müller & Söhne GmbH', 70 ) );
		$this->assertSame( 'Rechnung 12 EUR', SepaTransfer::sepa_text( "Rechnung\t12 €", 70 ) );
		$this->assertSame( 'abc', SepaTransfer::sepa_text( 'abcdef', 3 ) );
		$this->assertSame( 'a b', SepaTransfer::sepa_text( 'a<b', 10 ) );
	}

	public function test_betrag() {
		$this->assertSame( 1234.56, SepaTransfer::parse_amount( '1.234,56' ) );
		$this->assertSame( 1234.56, SepaTransfer::parse_amount( '1234,56' ) );
		$this->assertSame( 1234.56, SepaTransfer::parse_amount( '1234.56' ) );
		$this->assertSame( 12.0, SepaTransfer::parse_amount( '12 €' ) );
		$this->assertSame( 0.0, SepaTransfer::parse_amount( '12,3,4' ) );
		$this->assertSame( 0.0, SepaTransfer::parse_amount( 'zehn' ) );
	}

	private function input( array $over = array() ) {
		return array_merge(
			array(
				'payee_name' => 'Filament Werk GmbH',
				'payee_iban' => 'DE89 3704 0044 0532 0130 00',
				'payee_bic'  => '',
				'amount'     => '49,90',
				'purpose'    => 'RE-2026-117',
			),
			$over
		);
	}

	public function test_pruefung() {
		$ok = SepaTransfer::validate( $this->input() );
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( 49.9, $ok['data']['amount'] );
		$this->assertSame( 'DE89370400440532013000', $ok['data']['payee_iban'] );

		$this->assertFalse( SepaTransfer::validate( $this->input( array( 'payee_name' => '' ) ) )['ok'] );
		$this->assertFalse( SepaTransfer::validate( $this->input( array( 'payee_iban' => 'DE89370400440532013001' ) ) )['ok'] );
		$this->assertFalse( SepaTransfer::validate( $this->input( array( 'payee_bic' => 'XYZ' ) ) )['ok'] );
		$this->assertFalse( SepaTransfer::validate( $this->input( array( 'amount' => '0' ) ) )['ok'] );
		$this->assertFalse( SepaTransfer::validate( $this->input( array( 'amount' => '50.000,01' ) ) )['ok'] );
		$this->assertFalse( SepaTransfer::validate( $this->input( array( 'purpose' => ' ' ) ) )['ok'] );
	}

	public function test_format_waehlen() {
		$this->assertSame( 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09', SepaTransfer::pick_schema( array( 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.03', 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09_GBIC_4' ) ) );
		$this->assertSame( 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.03', SepaTransfer::pick_schema( array( 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.03' ) ) );
		$this->assertSame( '', SepaTransfer::pick_schema( array( 'urn:iso:std:iso:20022:tech:xsd:pain.008.001.02' ) ) );
	}

	public function test_pain_xml() {
		$t = SepaTransfer::validate( $this->input( array( 'payee_name' => 'Müller & Co' ) ) )['data'];
		$t['end_to_end'] = 'LW16-UEB-7';
		$debtor = array( 'name' => 'Lindenweg16', 'iban' => 'DE02100100100006820101', 'bic' => '' );

		foreach ( SepaTransfer::SCHEMAS as $schema ) {
			$xml = SepaTransfer::pain_xml( $schema, $debtor, $t, 'LW16-UEB-7-1', '2026-12-09T13:00:00' );
			$doc = simplexml_load_string( $xml );
			$this->assertNotFalse( $doc, $schema );
			$this->assertSame( $schema, $doc->getNamespaces()[''] );
			$this->assertSame( '1', (string) $doc->CstmrCdtTrfInitn->GrpHdr->NbOfTxs );
			$tx = $doc->CstmrCdtTrfInitn->PmtInf->CdtTrfTxInf;
			$this->assertSame( '49.90', (string) $tx->Amt->InstdAmt );
			$this->assertSame( 'Mueller + Co', (string) $tx->Cdtr->Nm );
			$this->assertSame( 'DE89370400440532013000', (string) $tx->CdtrAcct->Id->IBAN );
			$this->assertSame( 'LW16-UEB-7', (string) $tx->PmtId->EndToEndId );
			$this->assertSame( 'NOTPROVIDED', (string) $doc->CstmrCdtTrfInitn->PmtInf->DbtrAgt->FinInstnId->Othr->Id );
		}

		$v09 = simplexml_load_string( SepaTransfer::pain_xml( SepaTransfer::SCHEMAS[0], array_merge( $debtor, array( 'bic' => 'MARKDEF1100' ) ), $t, 'X', '2026-12-09T13:00:00' ) );
		$this->assertSame( '1999-01-01', (string) $v09->CstmrCdtTrfInitn->PmtInf->ReqdExctnDt->Dt );
		$this->assertSame( 'MARKDEF1100', (string) $v09->CstmrCdtTrfInitn->PmtInf->DbtrAgt->FinInstnId->BICFI );

		$v03 = simplexml_load_string( SepaTransfer::pain_xml( SepaTransfer::SCHEMAS[1], array_merge( $debtor, array( 'bic' => 'MARKDEF1100' ) ), $t, 'X', '2026-12-09T13:00:00' ) );
		$this->assertSame( '1999-01-01', (string) $v03->CstmrCdtTrfInitn->PmtInf->ReqdExctnDt );
		$this->assertSame( 'MARKDEF1100', (string) $v03->CstmrCdtTrfInitn->PmtInf->DbtrAgt->FinInstnId->BIC );
	}

	public function test_bibliothek_nimmt_die_nachricht_an() {
		if ( ! \Lindenweg16\Erp\Fints::load_library() ) {
			$this->markTestSkipped( 'Bibliothek nicht ladbar.' );
		}
		$t                 = SepaTransfer::validate( $this->input() )['data'];
		$t['end_to_end']   = 'LW16-UEB-1';
		$xml               = SepaTransfer::pain_xml( SepaTransfer::SCHEMAS[0], array( 'name' => 'Lindenweg16', 'iban' => 'DE02100100100006820101', 'bic' => '' ), $t, 'M1', '2026-12-09T13:00:00' );
		$acc               = new \Fhp\Model\SEPAAccount();
		$acc->setIban( 'DE02100100100006820101' );
		$action = \Fhp\Action\SendSEPATransfer::create( $acc, $xml );
		$this->assertInstanceOf( \Fhp\Action\SendSEPATransfer::class, $action );
		// Muss sich für den Zwischenstand serialisieren lassen.
		$this->assertInstanceOf( \Fhp\Action\SendSEPATransfer::class, unserialize( serialize( $action ) ) );
	}

	public function test_empfaengerpruefung_in_worten() {
		$this->assertSame( 'ok', SepaTransfer::vop_text( 'CompletedFullMatch' )['level'] );
		$close = SepaTransfer::vop_text( 'CompletedCloseMatch', 'Filamentwerk GmbH' );
		$this->assertSame( 'warn', $close['level'] );
		$this->assertStringContainsString( 'Filamentwerk GmbH', $close['text'] );
		$this->assertSame( 'bad', SepaTransfer::vop_text( 'CompletedNoMatch' )['level'] );
		$this->assertStringContainsString( 'Grund X', SepaTransfer::vop_text( 'NotApplicable', '', 'Grund X' )['text'] );
		$this->assertSame( 'warn', SepaTransfer::vop_text( '' )['level'] );
	}
}
