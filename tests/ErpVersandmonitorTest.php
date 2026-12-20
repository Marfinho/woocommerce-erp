<?php
/**
 * Versandmonitor im ERP: Labels, Tracking-Cache und Auffälligkeiten je Sendung zusammenführen.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Pages\Versandmonitor;
use PHPUnit\Framework\TestCase;

class ErpVersandmonitorTest extends TestCase {

	protected function label( $id, $order, $nr, $aktiv, $status = null ) {
		return array(
			'id'             => (string) $id,
			'order_id'       => (string) $order,
			'shipment_no'    => $nr,
			'label_status'   => $aktiv ? 'aktiv' : 'storniert',
			'sendungsstatus' => $status,
			'letzter_abruf'  => $status ? '2026-12-06 10:00:00' : null,
			'weight_g'       => '800',
			'kosten_netto'   => '5.19',
			'erstellt_am'    => '2026-12-05 09:00:00',
			'storniert_am'   => $aktiv ? null : '2026-12-05 09:05:00',
		);
	}

	protected function track( $order, $nr, $status = 'zugestellt', $events = '[]' ) {
		return array(
			'order_id'                      => (string) $order,
			'tracking_nummer'               => $nr,
			'aktueller_status'              => $status,
			'status_code'                   => '',
			'voraussichtliches_lieferdatum' => null,
			'events'                        => $events,
			'letzter_abruf'                 => '2026-12-06 10:00:00',
		);
	}

	public function test_jedes_label_wird_ein_eintrag_mit_tracking_dazu() {
		$items = Versandmonitor::merge(
			array( $this->label( 2, 10, 'A1', true, 'zugestellt' ), $this->label( 1, 10, 'A0', false ) ),
			array( $this->track( 10, 'A1' ) ),
			array()
		);

		$this->assertCount( 2, $items );
		$this->assertSame( 'l2', $items[0]['key'] );
		$this->assertTrue( $items[0]['aktiv'] );
		$this->assertTrue( $items[0]['events']['ok'] );
		$this->assertFalse( $items[1]['aktiv'] );
		$this->assertNull( $items[1]['events'] );
		$this->assertTrue( $items[1]['status']['leer'] );
	}

	public function test_sendung_nur_im_cache_kommt_ohne_label_hinten_dran() {
		$items = Versandmonitor::merge(
			array( $this->label( 1, 10, 'A1', true ) ),
			array( $this->track( 10, 'A1' ), $this->track( 11, 'B9' ) ),
			array()
		);

		$this->assertCount( 2, $items );
		$this->assertSame( 'tB9', $items[1]['key'] );
		$this->assertNull( $items[1]['label'] );
		$this->assertNull( $items[1]['aktiv'] );
	}

	public function test_auffaelligkeit_haengt_an_der_sendung_mit_dieser_nummer() {
		$items = Versandmonitor::merge(
			array( $this->label( 1, 10, 'A1', true ), $this->label( 2, 11, 'B1', true ) ),
			array(),
			array( array( 'order_id' => 11, 'referenz' => 'B1', 'text' => 'ohne Cache-Eintrag' ) )
		);

		$this->assertSame( array(), $items[0]['hinweise'] );
		$this->assertSame( array( 'ohne Cache-Eintrag' ), $items[1]['hinweise'] );
	}

	public function test_kaputte_ereignisse_werden_als_nicht_lesbar_gemeldet() {
		$items = Versandmonitor::merge( array(), array( $this->track( 10, 'A1', 'zugestellt', '{kaputt' ) ), array() );

		$this->assertFalse( $items[0]['events']['ok'] );
		$this->assertSame( array(), $items[0]['events']['list'] );
	}

	public function test_fehlermeldung_des_abrufs_ist_ein_fehlerstatus() {
		$s = Versandmonitor::status( 'API-Fehler: 500', '' );

		$this->assertTrue( $s['fehler'] );
		$this->assertFalse( $s['leer'] );
		$this->assertTrue( Versandmonitor::status( '  ', '' )['leer'] );
	}
}
