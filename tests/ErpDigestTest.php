<?php
/**
 * Täglicher Überblick: Zusammenstellung der Mail.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Digest;
use PHPUnit\Framework\TestCase;

class ErpDigestTest extends TestCase {

	public function test_nur_abschnitte_mit_inhalt() {
		$m = Digest::compose(
			array(
				array( 'title' => 'Mahnungen fällig', 'lines' => array( '1. Mahnung für Laden', '' ) ),
				array( 'title' => 'Angebote', 'lines' => array() ),
				array( 'title' => 'Bank', 'lines' => array( '3 Umsätze offen' ) ),
			),
			'Lindenweg16',
			'https://erp.example/',
			'2026-11-01'
		);
		$this->assertSame( 2, $m['count'] );
		$this->assertSame( 'Lindenweg16 · Heute zu tun (01.11.2026): 2 Punkte', $m['subject'] );
		$this->assertStringContainsString( "Mahnungen fällig\n– 1. Mahnung für Laden", $m['body'] );
		$this->assertStringNotContainsString( 'Angebote', $m['body'] );
		$this->assertStringEndsWith( 'https://erp.example/', $m['body'] );
	}

	public function test_nichts_zu_tun_keine_mail() {
		$m = Digest::compose( array( array( 'title' => 'X', 'lines' => array() ) ), 'L', 'u', '2026-11-01' );
		$this->assertSame( 0, $m['count'] );
		$this->assertSame( '', $m['body'] );
	}

	public function test_lange_listen_werden_gekuerzt() {
		$m = Digest::compose( array( array( 'title' => 'Viel', 'lines' => array_fill( 0, 20, 'x' ) ) ), 'L', 'u', '2026-11-01' );
		$this->assertStringContainsString( '… 5 weitere', $m['body'] );
		$this->assertSame( 20, $m['count'] );
	}

	public function test_einordnung_zaehlt_nicht_steht_aber_drin() {
		$m = Digest::compose(
			array(
				array( 'title' => 'Heute zu tun', 'lines' => array( array( 'text' => '1 Paket packen', 'href' => '#/seite/versand' ) ) ),
				array( 'title' => 'Gestern', 'info' => true, 'lines' => array( '2 Bestellungen, 40,00 €' ) ),
			),
			'L',
			'u',
			'2026-11-01'
		);
		$this->assertSame( 1, $m['count'] );
		$this->assertStringContainsString( "Heute zu tun\n– 1 Paket packen", $m['body'] );
		$this->assertStringContainsString( 'Gestern', $m['body'] );
		$this->assertLessThan( strpos( $m['body'], 'Gestern' ), strpos( $m['body'], 'Heute zu tun' ) );
	}

	public function test_nur_einordnung_ist_nichts_zu_tun() {
		$sections = array( array( 'title' => 'Gestern', 'info' => true, 'lines' => array( '0 Bestellungen' ) ) );
		$this->assertSame( 0, Digest::count( $sections ) );
		$this->assertSame( '', Digest::compose( $sections, 'L', 'u', '2026-11-01' )['body'] );
		$this->assertSame( 0, Digest::push_text( $sections )['count'] );
	}

	public function test_benachrichtigung_kurz_mit_rest_als_zahl() {
		$p = Digest::push_text(
			array(
				array( 'title' => 'Heute zu tun', 'lines' => array( '1 Paket packen', array( 'text' => '1 Drucker braucht Wartung', 'href' => '#/x' ) ) ),
				array( 'title' => 'Reklamationen', 'lines' => array_fill( 0, 30, 'Reklamation R-1 (Laden): eingegangen, seit 3 Tagen offen' ) ),
				array( 'title' => 'Gestern', 'info' => true, 'lines' => array( 'zählt nicht' ) ),
			)
		);
		$this->assertSame( 32, $p['count'] );
		$this->assertSame( 'Heute: 32 offene Punkte', $p['title'] );
		$this->assertStringStartsWith( '1 Paket packen · 1 Drucker braucht Wartung', $p['body'] );
		$this->assertMatchesRegularExpression( '/\+\d+ weitere$/', $p['body'] );
		$this->assertLessThanOrEqual( 200, mb_strlen( $p['body'] ) );
		$this->assertStringNotContainsString( 'zählt nicht', $p['body'] );

		$one = Digest::push_text( array( array( 'title' => 'X', 'lines' => array( 'Eins' ) ) ) );
		$this->assertSame( 'Heute: 1 offener Punkt', $one['title'] );
		$this->assertSame( 'Eins', $one['body'] );
	}

	public function test_einmal_am_tag_ab_der_stunde() {
		$this->assertFalse( Digest::due( 7, 6, '', '2026-12-03' ) );
		$this->assertTrue( Digest::due( 7, 7, '2026-12-02', '2026-12-03' ) );
		$this->assertTrue( Digest::due( 7, 15, '', '2026-12-03' ) );
		$this->assertFalse( Digest::due( 7, 9, '2026-12-03', '2026-12-03' ) );
	}

	public function test_zustellweg() {
		$this->assertSame( array( 'push' => true, 'mail' => false ), Digest::channels( 'push', 1 ) );
		// Ohne Gerät käme nichts an: dann doch die Mail.
		$this->assertSame( array( 'push' => true, 'mail' => true ), Digest::channels( 'push', 0 ) );
		$this->assertSame( array( 'push' => false, 'mail' => true ), Digest::channels( 'mail', 3 ) );
		$this->assertSame( array( 'push' => true, 'mail' => true ), Digest::channels( 'beides', 2 ) );
		$this->assertSame( array( 'push' => true, 'mail' => false ), Digest::channels( 'quatsch', 1 ) );
	}
}
