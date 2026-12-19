<?php
/**
 * Die eine Zustandsregel für Aufträge – Durchläufe für Einzelteil, Set und Konfigurator.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\OrderFlow;
use PHPUnit\Framework\TestCase;

class OrderFlowTest extends TestCase {

	private function f( array $over = array() ) {
		return $over + array( 'status' => 'processing', 'reserved' => true );
	}

	public function test_durchlauf_einzelteil_ohne_montage() {
		$this->assertSame( OrderFlow::PICKBEREIT, OrderFlow::state( $this->f() ) );
		$this->assertSame( OrderFlow::IN_KOMMISSIONIERUNG, OrderFlow::state( $this->f( array( 'assigned_to' => 5 ) ) ) );
		$picked = array( 'status' => 'kommissioniert', 'picked' => true, 'assigned_to' => 5 );
		$this->assertSame( OrderFlow::VERSANDBEREIT, OrderFlow::state( $this->f( $picked ) ) );
		$this->assertSame( OrderFlow::WARTET_UEBERGABE, OrderFlow::state( $this->f( $picked + array( 'label' => 'erzeugt' ) ) ) );
		$this->assertSame( OrderFlow::VERSENDET, OrderFlow::state( $this->f( array( 'status' => 'completed' ) ) ) );
	}

	public function test_set_mit_fehlteil_wartet_und_wird_dann_pickbereit() {
		$this->assertSame( OrderFlow::WARTET_TEILE, OrderFlow::state( $this->f( array( 'reserved' => false ) ) ) );
		$this->assertFalse( OrderFlow::may_pick( OrderFlow::WARTET_TEILE ), 'E4: kein Picken vor Vollständigkeit' );
		$this->assertTrue( OrderFlow::may_pick( OrderFlow::state( $this->f() ) ) );
	}

	public function test_konfigurator_haken_braucht_montage_bis_sie_bestaetigt_ist() {
		$lines = array( array( 'article_id' => 3, 'konfigurator' => true ) );
		$this->assertTrue( OrderFlow::braucht_montage( $lines, array() ), 'ohne Pflege gilt die Annahme' );
		$this->assertFalse( OrderFlow::braucht_montage( $lines, array(), true ), 'in der Akte abschaltbar' );
		$this->assertFalse( OrderFlow::braucht_montage( $lines, array( 3 => array( 'assembly' => 0, 'check' => null ) ) ), 'gepflegtes Nein gewinnt' );

		$picked = array( 'status' => 'kommissioniert', 'picked' => true, 'braucht_montage' => true );
		$this->assertSame( OrderFlow::MONTAGE, OrderFlow::state( $this->f( $picked ) ) );
		$this->assertSame( OrderFlow::VERSANDBEREIT, OrderFlow::state( $this->f( $picked + array( 'montage_done' => true ) ) ) );
	}

	public function test_einzelteil_ohne_merkmal_braucht_keine_montage() {
		$this->assertFalse( OrderFlow::braucht_montage( array( array( 'article_id' => 9 ) ), array() ) );
		$this->assertTrue( OrderFlow::braucht_montage( array( array( 'article_id' => 9 ) ), array( 9 => array( 'assembly' => null, 'check' => 1 ) ) ) );
	}

	public function test_label_zustaende_und_gepackt_ohne_label() {
		$p = array( 'status' => 'kommissioniert', 'picked' => true );
		$this->assertSame( OrderFlow::LABEL_FEHLER, OrderFlow::state( $this->f( $p + array( 'label' => 'fehler' ) ) ) );
		$this->assertSame( OrderFlow::LABEL_UNKLAR, OrderFlow::state( $this->f( $p + array( 'label' => 'unklar', 'packed' => true ) ) ), 'unklar sperrt auch bei „gepackt“' );
		$this->assertSame( OrderFlow::WARTET_UEBERGABE, OrderFlow::state( $this->f( $p + array( 'packed' => true ) ) ) );
	}

	public function test_unbezahlt_wartet_und_klaert_nach_der_frist() {
		$this->assertSame( OrderFlow::WARTET_ZAHLUNG, OrderFlow::state( array( 'status' => 'on-hold', 'reserved' => true ) ) );
		$this->assertSame( OrderFlow::KLAEREN, OrderFlow::state( array( 'status' => 'on-hold', 'expired' => true ) ) );
		$this->assertSame( OrderFlow::KLAEREN, OrderFlow::state( $this->f( array( 'klaeren' => 'Änderung nach Pickbeginn' ) ) ) );
	}

	public function test_neu_und_fehlmenge_und_geschlossene_auftraege() {
		$this->assertSame( OrderFlow::NEU, OrderFlow::state( $this->f( array( 'reserved' => null ) ) ) );
		$this->assertSame( OrderFlow::FEHLMENGE, OrderFlow::state( $this->f( array( 'fehlmenge' => true ) ) ) );
		$this->assertSame( '', OrderFlow::state( array( 'status' => 'cancelled' ) ) );
		$this->assertFalse( OrderFlow::is_open( '' ) );
		$this->assertFalse( OrderFlow::is_open( OrderFlow::VERSENDET ) );
	}

	public function test_jeder_zustand_hat_beschriftung_und_zustaendigkeit() {
		$meta = OrderFlow::meta();
		foreach ( OrderFlow::all() as $state ) {
			$this->assertArrayHasKey( $state, $meta );
			$this->assertContains( $meta[ $state ]['wer'], array( 'lager', 'person', 'erp', 'inhaber' ) );
		}
		$this->assertSame( 'send', OrderFlow::legacy_stage( OrderFlow::WARTET_UEBERGABE ) );
		$this->assertSame( 'done', OrderFlow::legacy_stage( OrderFlow::VERSENDET ) );
	}
}
