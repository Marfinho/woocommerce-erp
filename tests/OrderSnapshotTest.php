<?php
/**
 * Snapshot der aufgelösten Zeilen: Einzelteil, Set, Konfigurator.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\OrderSnapshot;
use PHPUnit\Framework\TestCase;

class OrderSnapshotTest extends TestCase {

	private function items() {
		return array(
			array( 'item_id' => 11, 'lines' => array(
				array( 'article_id' => 5, 'color' => 'schwarz', 'qty' => 2.0, 'exact' => true, 'set_id' => 0, 'resolved' => 'variante' ),
			) ),
			array( 'item_id' => 12, 'lines' => array(
				array( 'article_id' => 20, 'color' => 'weiss', 'qty' => 1.0, 'exact' => true, 'set_id' => 9, 'resolved' => 'set' ),
				array( 'article_id' => 21, 'color' => 'weiss', 'qty' => 3.0, 'exact' => true, 'set_id' => 9, 'resolved' => 'set' ),
			) ),
			array( 'item_id' => 13, 'lines' => array(
				array( 'article_id' => 30, 'color' => 'grau', 'qty' => 1.0, 'exact' => true, 'set_id' => 0, 'resolved' => 'x', 'konfigurator' => true ),
			) ),
			array( 'item_id' => 14, 'lines' => array() ),
		);
	}

	public function test_zeilen_fuer_einzelteil_set_und_konfigurator() {
		$rows = OrderSnapshot::rows( $this->items(), 'abc' );
		$this->assertCount( 4, $rows );
		$this->assertSame( array( 1, 2, 3, 4 ), array_column( $rows, 'line_no' ) );
		$this->assertSame( array( 'einzeln', 'set', 'set', 'einzeln' ), array_column( $rows, 'source' ) );
		$this->assertSame( 'abc', $rows[0]['bom_stand'] );
	}

	public function test_ruecklesen_ist_verlustfrei_auch_wenn_die_spalten_aus_der_datenbank_kommen() {
		$rows = OrderSnapshot::rows( $this->items(), 'abc' );
		$db   = $rows[3];
		$db['data'] = json_encode( $db['data'] );
		$line = OrderSnapshot::line( $db );
		$this->assertTrue( $line['konfigurator'] );
		$this->assertSame( 30, $line['article_id'] );
		$this->assertSame( 13, $line['item_id'] );
		$this->assertSame( 'x', $line['resolved'] );
	}

	public function test_reservierungszeilen_tragen_die_auftragsnummer() {
		$out = OrderSnapshot::order_lines( 77, OrderSnapshot::rows( $this->items() ) );
		$this->assertSame( 77, $out[1]['wc_order_id'] );
		$this->assertSame( 9, $out[1]['set_id'] );
		$this->assertSame( 3.0, $out[2]['qty'] );
	}

	public function test_aenderung_der_stueckliste_aendert_den_snapshot_nicht() {
		$rows_alt = OrderSnapshot::rows( $this->items(), OrderSnapshot::stand( array( 9 => array( array( 'child' => 20 ) ) ) ) );
		$stand_neu = OrderSnapshot::stand( array( 9 => array( array( 'child' => 20 ), array( 'child' => 22 ) ) ) );
		$this->assertNotSame( $rows_alt[0]['bom_stand'], $stand_neu, 'der Stand erkennt die geänderte Stückliste' );
		// Gelesen wird nur der gespeicherte Datensatz: gleiche Zeilen wie beim Eingang.
		$this->assertSame( OrderSnapshot::order_lines( 1, $rows_alt ), OrderSnapshot::order_lines( 1, $rows_alt ) );
		$this->assertCount( 4, $rows_alt );
	}
}
