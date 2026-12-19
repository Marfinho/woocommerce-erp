<?php
/**
 * Etappe 5: Zukauf (Teilwareneingang, Verspätung), Teillieferung, Retoure, stillgelegte Pickwege.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\OrderPartial;
use Lindenweg16\Erp\OrderReturn;
use Lindenweg16\Erp\PurchaseTrail;
use Lindenweg16\Modules\Betrieb\OrderIntake;
use Lindenweg16\Modules\Betrieb\Purchase;
use Lindenweg16\Modules\Inventory\PickListGenerator;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'checkdate' ) ) {
	return;
}

/**
 * Reine Regeln der Etappe 5.
 */
class Etappe5Test extends TestCase { // phpcs:ignore

	/* ---- Zukauf: Bezug, Termin, Teileingänge ------------------------ */

	public function test_auftragsbezug_wird_gelesen_und_gespeichert() {
		$this->assertSame( array( 12, 15 ), PurchaseTrail::parse( ',15,12,12,0,' ) );
		$this->assertSame( ',12,15,', PurchaseTrail::join( array( '15', 12, 12 ) ) );
		$this->assertNull( PurchaseTrail::join( array() ) );

		$r = Purchase::validate( array( 'item_type' => 'article', 'item_id' => 3, 'qty' => 10, 'order_ids' => array( 12, 15 ) ), '2026-12-01' );
		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( ',12,15,', $r['data']['order_ids'] );
	}

	public function test_teilwareneingang_laesst_restmenge_offen_und_jeder_eingang_ist_ein_zugang() {
		$p = array( 'status' => 'bestellt', 'qty' => 10, 'received_qty' => 4 );
		$this->assertSame( 6.0, Purchase::remaining( $p ) );
		$this->assertTrue( Purchase::is_open( $p ) );

		// Jeder Teileingang läuft über StockRepository::book → OrderIntake sammelt ihn als Zugang.
		$this->assertTrue( OrderIntake::is_intake( 4.0, 'lager' ) );

		// Erster Teileingang deckt Auftrag 12 (1 Zeile fehlte), Auftrag 15 wartet weiter.
		$vorher = array( 12 => 1, 15 => 1 );
		$nachher = array( 15 => 1 );
		$this->assertSame( array( 12 ), OrderIntake::newly_complete( $vorher, $nachher ) );
	}

	public function test_verspaetung_nur_bei_offener_ware_mit_ueberschrittenem_termin() {
		$heute = '2026-12-19';
		$this->assertSame( 4, PurchaseTrail::late_days( array( 'status' => 'bestellt', 'qty' => 5, 'received_qty' => 0, 'expected_on' => '2026-12-15' ), $heute ) );
		$this->assertSame( 4, PurchaseTrail::late_days( array( 'status' => 'bestellt', 'qty' => 5, 'received_qty' => 2, 'expected_on' => '2026-12-15' ), $heute ), 'auch die Restmenge nach Teileingang' );
		$this->assertSame( 0, PurchaseTrail::late_days( array( 'status' => 'bestellt', 'qty' => 5, 'received_qty' => 5, 'expected_on' => '2026-12-15' ), $heute ) );
		$this->assertSame( 0, PurchaseTrail::late_days( array( 'status' => 'bestellt', 'qty' => 5, 'received_qty' => 0, 'expected_on' => '2026-12-19' ), $heute ) );
		$this->assertSame( 0, PurchaseTrail::late_days( array( 'status' => 'bestellt', 'qty' => 5, 'received_qty' => 0, 'expected_on' => '' ), $heute ) );
		$this->assertSame( 0, PurchaseTrail::late_days( array( 'status' => 'geliefert', 'qty' => 5, 'received_qty' => 5, 'expected_on' => '2026-12-01' ), $heute ) );
	}

	public function test_akte_zeigt_bestellung_termin_und_teilmengen_und_blockade_text() {
		$p = array( 'id' => 7, 'status' => 'bestellt', 'qty' => 10, 'received_qty' => 4, 'expected_on' => '2026-12-10', 'supplier' => 'Acme', 'label' => 'S-1' );
		$e = PurchaseTrail::entries( array( $p ), array( 7 => array( array( 'qty' => 4.0, 'received_on' => '2026-12-08' ) ) ), '2026-12-19' );

		$this->assertSame( 6.0, $e[0]['remaining'] );
		$this->assertSame( 9, $e[0]['late'] );
		$this->assertSame( 4.0, $e[0]['eingaenge'][0]['qty'] );
		$this->assertStringContainsString( '#7', PurchaseTrail::late_text( $e ) );
		$this->assertStringContainsString( 'Acme', PurchaseTrail::late_text( $e ) );
		$this->assertSame( '', PurchaseTrail::late_text( PurchaseTrail::entries( array( $p ), array(), '2026-12-09' ) ) );
	}

	public function test_termin_pflegen() {
		$this->assertSame( '2026-12-24', PurchaseTrail::clean_date( '2026-12-24', '2026-12-01' )['value'] );
		$this->assertNull( PurchaseTrail::clean_date( '', '2026-12-01' )['value'] );
		$this->assertFalse( PurchaseTrail::clean_date( '2026-11-30', '2026-12-01' )['ok'] );
		$this->assertFalse( PurchaseTrail::clean_date( '31.12.', '2026-12-01' )['ok'] );
	}

	/* ---- Teillieferung ---------------------------------------------- */

	public function test_teillieferung_rest_bleibt_offen() {
		$ordered = array( 100 => 3.0, 101 => 2.0 );
		$rec     = array( array( 'items' => array( 100 => 1.0 ) ) );

		$this->assertSame( array( 100 => 2.0, 101 => 2.0 ), OrderPartial::remaining( $ordered, $rec ) );
		$ok = OrderPartial::validate( OrderPartial::remaining( $ordered, $rec ), array( 100 => '2', 101 => '0' ) );
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( array( 100 => 2.0 ), $ok['items'] );
	}

	public function test_teillieferung_lehnt_zuviel_leer_und_alles_ab() {
		$rest = array( 100 => 2.0, 101 => 1.0 );

		$this->assertFalse( OrderPartial::validate( $rest, array( 100 => 3 ) )['ok'] );
		$this->assertFalse( OrderPartial::validate( $rest, array() )['ok'] );
		$this->assertFalse( OrderPartial::validate( $rest, array( 100 => 1.5 ) )['ok'] );
		$this->assertFalse( OrderPartial::validate( $rest, array( 999 => 1 ) )['ok'] );
		$alles = OrderPartial::validate( $rest, array( 100 => 2, 101 => 1 ) );
		$this->assertFalse( $alles['ok'], 'alles auf einmal ist der normale Versand' );
	}

	public function test_lagerabgang_nur_fuer_versendetes_und_rest_bleibt_reserviert() {
		$snapshot = array(
			array( 'item_id' => 100, 'article_id' => 5, 'color' => 'rot', 'qty' => 6.0 ),   // Position 100: 3 Stück à 2 Teile.
			array( 'item_id' => 101, 'article_id' => 6, 'color' => '', 'qty' => 2.0 ),
		);
		$ordered = array( 100 => 3.0, 101 => 2.0 );
		$teil    = OrderPartial::lines_for( $snapshot, $ordered, array( 100 => 1.0 ) );

		$this->assertCount( 1, $teil );
		$this->assertSame( 2.0, $teil[0]['qty'], 'nur der Anteil der versendeten Position geht aus dem Lager' );

		$rec     = array( OrderPartial::record( array( 100 => 1.0 ), $teil, 400, 'JVGL1', 3, '2026-12-19 10:00:00' ) );
		$reduced = OrderPartial::reduce_lines( $snapshot, $rec );
		$this->assertSame( 4.0, $reduced[0]['qty'], 'Reservierung und Pickliste führen nur noch den Rest' );
		$this->assertSame( 2.0, $reduced[1]['qty'] );
		$this->assertSame( 400, OrderPartial::weight( $rec ) );
	}

	public function test_pickpositionen_ohne_das_versendete() {
		$pick = array(
			array( 'id' => 100, 'qty' => 3, 'scanned' => 3 ),
			array( 'id' => 101, 'qty' => 1, 'scanned' => 0 ),
		);
		$out = OrderPartial::reduce_items( $pick, array( array( 'items' => array( 100 => 2.0, 101 => 1.0 ) ) ) );

		$this->assertCount( 1, $out, 'die ganz versendete Position entfällt' );
		$this->assertSame( 1, $out[0]['qty'] );
		$this->assertSame( 1, $out[0]['scanned'] );
	}

	public function test_teilversand_nur_vor_dem_kommissionieren_und_label_der_teilsendung_zaehlt_nicht() {
		$this->assertTrue( OrderPartial::may( 'pickbereit' ) );
		$this->assertTrue( OrderPartial::may( 'wartet_teile' ) );
		$this->assertFalse( OrderPartial::may( 'versandbereit' ) );
		$this->assertFalse( OrderPartial::may( 'versendet' ) );
		$this->assertFalse( OrderPartial::has_final_label( 1, 1 ), 'ein Label für eine Teilsendung ist kein Label für den Rest' );
		$this->assertTrue( OrderPartial::has_final_label( 2, 1 ) );
	}

	/* ---- Retoure ----------------------------------------------------- */

	public function test_retoure_menge_begrenzt_auf_versendetes_abzueglich_zurueckgekommenes() {
		$ordered  = array( 100 => 3.0 );
		$returned = array( array( 'item_id' => 100, 'qty' => 1.0 ) );

		$this->assertSame( array( 100 => 2.0 ), OrderReturn::returnable( $ordered, array(), $returned ) );
		$this->assertSame( array( 100 => 1.0 ), OrderReturn::returnable( $ordered, array( 100 => 2.0 ), $returned ), 'nach Teillieferung zählt nur das Versendete' );
		$this->assertSame( array(), OrderReturn::returnable( $ordered, array(), array( array( 'item_id' => 100, 'qty' => 3.0 ) ) ) );
	}

	public function test_retoure_pruefung_lager_oder_ausschuss() {
		$ret = array( 100 => 2.0 );

		$ins_lager = OrderReturn::validate( $ret, array( 100 => array( 'qty' => '1', 'befund' => 'lager' ) ) );
		$this->assertTrue( $ins_lager['ok'] );
		$this->assertSame( 'lager', $ins_lager['lines'][0]['befund'] );

		$ausschuss = OrderReturn::validate( $ret, array( 100 => array( 'qty' => '2', 'befund' => 'ausschuss' ) ) );
		$this->assertTrue( $ausschuss['ok'] );

		$this->assertFalse( OrderReturn::validate( $ret, array( 100 => array( 'qty' => '3', 'befund' => 'lager' ) ) )['ok'] );
		$this->assertFalse( OrderReturn::validate( $ret, array( 100 => array( 'qty' => '1', 'befund' => '' ) ) )['ok'], 'ohne Prüfergebnis keine Buchung' );
		$this->assertFalse( OrderReturn::validate( $ret, array() )['ok'] );
	}

	public function test_retoure_verteilt_menge_auf_die_lagerzeilen_der_position() {
		$snapshot = array(
			array( 'item_id' => 100, 'article_id' => 5, 'color' => 'rot', 'qty' => 6.0 ),
			array( 'item_id' => 100, 'article_id' => 9, 'color' => '', 'qty' => 3.0 ),
			array( 'item_id' => 101, 'article_id' => 6, 'color' => '', 'qty' => 2.0 ),
		);
		$split = OrderReturn::split( $snapshot, 3.0, 1.0, 100 );

		$this->assertSame( array( array( 'article_id' => 5, 'color' => 'rot', 'qty' => 2.0 ), array( 'article_id' => 9, 'color' => '', 'qty' => 1.0 ) ), $split );
	}

	/* ---- Aufräumen (E14) ------------------------------------------- */

	public function test_alter_inventory_pickweg_ist_stillgelegt() {
		$this->assertFalse( PickListGenerator::aktiv() );
		$this->assertFalse( PickListGenerator::generate( 1 ) );
	}
}
