<?php
/**
 * Hash-Kette: Beträge aus der Datenbank müssen zum gespeicherten Hash passen.
 *
 * Beim Anlegen geht der Betrag als PHP-Zahl in den Hash ein (84.6), die
 * Datenbank liefert ihn als Text mit zwei Nachkommastellen zurück („84.60“).
 * Vor 0.129.0 meldete die GoBD-Prüfung darum jede Zeile als verändert.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Core\HashChain;

/**
 * @covers \Lindenweg16\Core\HashChain
 */
class HashChainBetragTest extends TestCase {

	public function test_amount_text_matches_php_float_text() {
		$this->assertSame( '84.6', HashChain::amount_text( '84.60' ) );
		$this->assertSame( '84.6', HashChain::amount_text( 84.6 ) );
		$this->assertSame( '0', HashChain::amount_text( '0.00' ) );
		$this->assertSame( '0', HashChain::amount_text( 0 ) );
		$this->assertSame( '0', HashChain::amount_text( '-0.00' ) );
		$this->assertSame( '177', HashChain::amount_text( '177.00' ) );
		$this->assertSame( '0.3', HashChain::amount_text( 0.1 + 0.2 ) );
		$this->assertSame( '-12.5', HashChain::amount_text( '-12.50' ) );
	}

	public function test_amount_text_keeps_empty_values() {
		$this->assertSame( '', HashChain::amount_text( null ) );
		$this->assertSame( '', HashChain::amount_text( '' ) );
	}

	public function test_insert_and_read_back_give_same_hash() {
		$insert = array(
			'kassenbuchnummer' => 'KB-2026-0001',
			'datum'            => '2026-12-05',
			'beschreibung'     => 'Marktkasse – Tagesumsatz',
			'einnahme'         => 93.0,
			'ausgabe'          => 0,
			'saldo'            => 93.0,
			'beleg_id'         => 8,
			'erstellt_am'      => '2026-12-06 10:05:52',
			'erstellt_von'     => 4,
		);
		$hash = HashChain::compute( 'kassenbuch', $insert, '' );

		$row = array_map( 'strval', $insert );
		$row['einnahme']        = '93.00';
		$row['ausgabe']         = '0.00';
		$row['saldo']           = '93.00';
		$row['id']              = '1';
		$row['hash']            = $hash;
		$row['vorheriger_hash'] = '';

		$this->assertSame( array(), HashChain::check_rows( 'kassenbuch', array( $row ) ) );
	}

	/**
	 * Echte Rechnungszeilen aus dem Shop (14.12.2026), so wie die Datenbank sie liefert.
	 */
	public function test_live_invoice_rows_verify() {
		$rows = array(
			array(
				'id'              => '1',
				'order_id'        => '1157',
				'rechnungsnummer' => '2026-0001',
				'jahr'            => '2026',
				'laufnummer'      => '1',
				'datei_pfad'      => 'rechnung-2026-0001-w9bHXPEI.pdf',
				'betrag'          => '0.00',
				'erstellt_am'     => '2026-12-04 13:56:39',
				'hash'            => '27ddb0e9da4d6ed355c75c69f59e765f822744ab34f78c95bf4e01e3b8a60e3c',
				'vorheriger_hash' => '',
			),
			array(
				'id'              => '2',
				'order_id'        => null,
				'rechnungsnummer' => '2026-0002',
				'jahr'            => '2026',
				'laufnummer'      => '2',
				'datei_pfad'      => 'rechnung-2026-0002-XdM8GHVd.pdf',
				'betrag'          => '84.60',
				'erstellt_am'     => '2026-12-13 13:34:49',
				'hash'            => '81f03fcc425aeb2639a55bd430bdd87ff99755bc13518ccf76ac499ecc43b1a5',
				'vorheriger_hash' => '27ddb0e9da4d6ed355c75c69f59e765f822744ab34f78c95bf4e01e3b8a60e3c',
			),
		);

		$this->assertSame( array(), HashChain::check_rows( 'rechnungen', $rows ) );
	}

	public function test_changed_amount_is_still_detected() {
		$data = array(
			'order_id'        => '1157',
			'rechnungsnummer' => '2026-0001',
			'jahr'            => '2026',
			'laufnummer'      => '1',
			'datei_pfad'      => 'x.pdf',
			'betrag'          => 84.6,
			'erstellt_am'     => '2026-12-04 13:56:39',
		);
		$row                    = $data;
		$row['id']              = '1';
		$row['hash']            = HashChain::compute( 'rechnungen', $data, '' );
		$row['vorheriger_hash'] = '';
		$row['betrag']          = '84.70';

		$errors = HashChain::check_rows( 'rechnungen', array( $row ) );
		$this->assertCount( 1, $errors );
		$this->assertSame( 1, $errors[0]['id'] );
	}
}
