<?php
/**
 * E-Rechnung im PDF: XML auch aus komprimierten Strömen lesen (Beleg-Upload).
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Pages\BuchBelege;
use Lindenweg16\Modules\Accounting\ERechnungImporter;
use PHPUnit\Framework\TestCase;

/**
 * Prüft ZUGFeRD-PDFs mit komprimierter und unkomprimierter XML.
 */
class ERechnungPdfTest extends TestCase {

	/**
	 * Beispiel-XML (CII).
	 *
	 * @return string
	 */
	protected function xml() {
		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"'
			. ' xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100"'
			. ' xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100">'
			. '<rsm:ExchangedDocument><ram:ID>RE-2026-123</ram:ID><ram:IssueDateTime><udt:DateTimeString format="102">20261105</udt:DateTimeString></ram:IssueDateTime></rsm:ExchangedDocument>'
			. '<rsm:SupplyChainTradeTransaction><ram:ApplicableHeaderTradeAgreement><ram:SellerTradeParty><ram:Name>Schrauben Müller GmbH</ram:Name></ram:SellerTradeParty></ram:ApplicableHeaderTradeAgreement>'
			. '<ram:ApplicableHeaderTradeSettlement><ram:SpecifiedTradeSettlementHeaderMonetarySummation><ram:GrandTotalAmount>56.50</ram:GrandTotalAmount></ram:SpecifiedTradeSettlementHeaderMonetarySummation></ram:ApplicableHeaderTradeSettlement>'
			. '</rsm:SupplyChainTradeTransaction></rsm:CrossIndustryInvoice>';
	}

	/**
	 * Kleines PDF mit einem Strom.
	 *
	 * @param string $strom Rohbytes des Stroms.
	 * @param string $dict  Zusatz im Strom-Wörterbuch.
	 * @return string
	 */
	protected function pdf( $strom, $dict ) {
		return "%PDF-1.7\n1 0 obj\n<< /Type /EmbeddedFile /Length " . strlen( $strom ) . " $dict >>\nstream\n" . $strom . "\nendstream\nendobj\ntrailer\n%%EOF";
	}

	public function test_komprimierte_xml_wird_gefunden() {
		$pdf = $this->pdf( gzcompress( $this->xml() ), '/Filter /FlateDecode' );
		$this->assertStringNotContainsString( '<?xml', $pdf );
		$xml = ERechnungImporter::xml_aus_pdf_inhalt( $pdf );
		$this->assertStringContainsString( 'CrossIndustryInvoice', $xml );
		$felder = ERechnungImporter::felder_aus_xml( $xml );
		$this->assertSame( 'RE-2026-123', $felder['rechnungsnummer_ext'] );
		$this->assertSame( '2026-11-05', $felder['datum'] );
		$this->assertSame( 56.5, $felder['betrag'] );
	}

	public function test_unkomprimierte_xml_wird_weiter_gefunden() {
		$xml = ERechnungImporter::xml_aus_pdf_inhalt( $this->pdf( $this->xml(), '' ) );
		$this->assertStringContainsString( 'Schrauben Müller GmbH', $xml );
	}

	public function test_pdf_ohne_xml_liefert_nichts() {
		$pdf = $this->pdf( gzcompress( 'BT (Hallo) Tj ET' ), '/Filter /FlateDecode' );
		$this->assertSame( '', ERechnungImporter::xml_aus_pdf_inhalt( $pdf ) );
	}

	public function test_formularfelder_aus_xml() {
		$r = BuchBelege::felder_aus_erechnung_xml( $this->xml(), '2026-12-21' );
		$this->assertSame( '56.50', $r['felder']['betrag'] );
		$this->assertSame( '2026-11-05', $r['felder']['datum'] );
		$this->assertSame( 'Schrauben Müller GmbH', $r['felder']['haendler'] );
		$this->assertSame( 'RE-2026-123', $r['felder']['externe_nr'] );
		$this->assertContains( 'betrag', $r['gefunden'] );
	}

	public function test_pdf_pfad_ohne_xml_gibt_null() {
		$this->assertNull( BuchBelege::erechnung_felder( __DIR__ . '/fixtures-beleg.pdf', '2026-12-21' ) );
	}

	public function test_pdf_pfad_mit_komprimierter_xml() {
		$tmp = tempnam( sys_get_temp_dir(), 'er' );
		file_put_contents( $tmp, $this->pdf( gzcompress( $this->xml() ), '/Filter /FlateDecode' ) );
		$r = BuchBelege::erechnung_felder( $tmp, '2026-12-21' );
		unlink( $tmp );
		$this->assertSame( '56.50', $r['felder']['betrag'] );
	}
}
