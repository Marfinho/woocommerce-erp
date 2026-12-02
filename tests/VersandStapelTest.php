<?php
/**
 * Versand im Stapel, Versandmail und Karton-Aufkleber der Pickliste.
 *
 * Geprüft werden die reinen Regeln: Auswahl und Zusammenfassung eines
 * Stapels, Sendungsnummern und Platzhalter der Versandmail, Reihenfolge der
 * Aufkleber und die Marke gegen doppelten Druck.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Screens;
use Lindenweg16\Modules\Betrieb\Dhl\Versandmail;
use Lindenweg16\Modules\Lager\Aufkleber;
use Lindenweg16\Modules\Lager\Einstellungen;
use PHPUnit\Framework\TestCase;

/**
 * Tests für Versand-Stapel und Aufkleber.
 */
class VersandStapelTest extends TestCase {

	/**
	 * Karte wie aus Screens::ship_entry().
	 *
	 * @param int        $id      Bestellung.
	 * @param string     $stage   Stufe.
	 * @param array|null $vorschlag Vorschlag.
	 * @return array
	 */
	private function karte( $id, $stage, $vorschlag = null ) {
		return array(
			'id'        => $id,
			'number'    => (string) ( 1000 + $id ),
			'stage'     => $stage,
			'suggested' => $vorschlag,
		);
	}

	public function test_labels_nur_fuer_zu_packen_mit_gewicht() {
		$karten = array(
			$this->karte( 1, 'pick' ),
			$this->karte( 2, 'pack', array( 'weight' => 900, 'product' => 'V01PAK' ) ),
			$this->karte( 3, 'pack', array( 'weight' => 0, 'product' => 'V01PAK' ) ),
			$this->karte( 4, 'pack', null ),
			$this->karte( 5, 'send' ),
			$this->karte( 6, 'pack', array( 'weight' => 1200, 'product' => 'V01PAK' ) ),
		);

		$wahl = Screens::stapel_auswahl( $karten, 'labels' );

		$this->assertSame( array( 2, 6 ), $wahl['ids'] );
		$this->assertSame( array( 3 ), $wahl['ohne_gewicht'], 'Ohne Gewicht kein Label – die Karte wird gemeldet, nicht still übergangen.' );
		$this->assertSame( 0, $wahl['rest'] );
	}

	public function test_versendet_nur_mit_label() {
		$karten = array(
			$this->karte( 1, 'pack', array( 'weight' => 900, 'product' => 'V01PAK' ) ),
			$this->karte( 2, 'send' ),
			$this->karte( 3, 'done' ),
			$this->karte( 4, 'send' ),
		);

		$this->assertSame( array( 2, 4 ), Screens::stapel_auswahl( $karten, 'versendet' )['ids'] );
	}

	public function test_stapel_ist_begrenzt_und_meldet_den_rest() {
		$karten = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$karten[] = $this->karte( $i, 'send' );
		}

		$wahl = Screens::stapel_auswahl( $karten, 'versendet', 20 );

		$this->assertCount( 20, $wahl['ids'] );
		$this->assertSame( 1, $wahl['ids'][0], 'Älteste zuerst, wie die Spalte.' );
		$this->assertSame( 5, $wahl['rest'] );
	}

	public function test_stapel_text_nennt_fehler_mit_bestellnummer() {
		$text = Screens::stapel_text( 'labels', 2, array( array( 'number' => '1007', 'message' => 'Adresse unvollständig.' ) ), 1, 3 );

		$this->assertStringContainsString( '2 Labels erzeugt.', $text );
		$this->assertStringContainsString( '#1007: Adresse unvollständig.', $text );
		$this->assertStringContainsString( 'ohne Gewicht', $text );
		$this->assertStringContainsString( '3 weitere', $text );

		$this->assertSame( '1 Bestellung versendet. 1 Versandmail geschickt.', Screens::stapel_text( 'versendet', 1, array(), 0, 0, 1 ) );
	}

	public function test_sendungsnummern_ohne_leere_und_doppelte() {
		$this->assertSame(
			array( '00340434161094042557', '00340434161094042558' ),
			Versandmail::nummern( array( '00340434161094042557', '', ' 0034 0434 1610 9404 2557 ', '00340434161094042558', null ) )
		);
	}

	public function test_platzhalter_mit_link_je_paket() {
		$p = Versandmail::platzhalter( 'Celine', '1157', array( 'A1', 'B2' ) );

		$this->assertSame( 'Celine', $p['{vorname}'] );
		$this->assertSame( '1157', $p['{bestellnummer}'] );
		$this->assertSame( '2', $p['{pakete}'] );
		$this->assertStringContainsString( 'A1' . "\n" . Versandmail::DHL_URL . '?piececode=A1', $p['{sendungsnummern}'] );
		$this->assertStringContainsString( 'piececode=B2', $p['{sendungsnummern}'] );
		$this->assertNotSame( '', Versandmail::platzhalter( '  ', '1', array( 'A1' ) )['{vorname}'], 'Ohne Vorname eine allgemeine Anrede.' );
	}

	public function test_mark_shipped_schickt_die_mail_erst_nach_dem_abschluss() {
		$src   = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Erp/Screens.php' );
		$body  = substr( $src, strpos( $src, 'function mark_shipped' ) );
		$state = strpos( $body, "update_status( 'completed'" );
		$mail  = strpos( $body, 'Versandmail::nach_versand(' );

		$this->assertNotFalse( $mail );
		$this->assertLessThan( $mail, $state, 'Erst abschließen, dann die Mail – nie eine Mail für eine nicht versendete Bestellung.' );
	}

	public function test_aufkleber_in_pickreihenfolge_je_stueck() {
		$positionen = array(
			array( 'id' => 11, 'article_id' => 5, 'qty_required' => 1, 'sort_order' => 1 ),
			array( 'id' => 10, 'article_id' => 3, 'qty_required' => 2, 'sort_order' => 0 ),
			array( 'id' => 12, 'article_id' => 9, 'qty_required' => 4, 'sort_order' => 2 ),
			array( 'id' => 13, 'article_id' => 1, 'qty_required' => 1.5, 'sort_order' => 3 ),
		);
		$artikel    = array(
			3 => array( 'wc_product_id' => 481 ),
			5 => array( 'wc_product_id' => 94 ),
			9 => array( 'wc_product_id' => 0 ),
			1 => array( 'wc_product_id' => 97 ),
		);

		$folge = Aufkleber::folge( $positionen, $artikel );

		$this->assertSame( array( 3, 3, 5, 1, 1 ), $folge['ids'], 'Reihenfolge der Liste, je Stück ein Aufkleber, Halbzeuge ohne Shop-Produkt fallen weg, angefangene Stücke zählen ganz.' );
		$this->assertFalse( $folge['gekappt'] );
	}

	public function test_aufkleber_sind_gekappt() {
		$folge = Aufkleber::folge( array( array( 'article_id' => 3, 'qty_required' => 60, 'sort_order' => 0 ) ), array( 3 => array( 'wc_product_id' => 481 ) ), 50 );

		$this->assertCount( 50, $folge['ids'] );
		$this->assertTrue( $folge['gekappt'] );
	}

	public function test_marke_gegen_doppelten_druck() {
		$this->assertFalse( Aufkleber::schon( array( 1, 2 ), 3 ) );
		$this->assertTrue( Aufkleber::schon( array( '1', '3' ), 3 ) );

		$this->assertSame( array( 2, 3, 4 ), Aufkleber::merken( array( 1, 2, 3 ), 4, 3 ), 'Die älteste Marke fällt heraus.' );
		$this->assertSame( array( 1, 3, 2 ), Aufkleber::merken( array( 1, 2, 3 ), 2, 3 ), 'Eine Liste steht nur einmal drin.' );
	}

	public function test_aufkleber_automatik_ist_vorgabe_und_abschaltbar() {
		$this->assertTrue( Einstellungen::defaults()['aufkleber_auto'] );
		$this->assertFalse( Einstellungen::clean( array( 'aufkleber_auto' => false ) )['aufkleber_auto'] );
		$this->assertTrue( Einstellungen::clean( array() )['aufkleber_auto'] );
	}
}
