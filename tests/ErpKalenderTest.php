<?php
/**
 * Kalender im ERP: To-do-Regeln, Termine und ICS-Feed.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\CalendarFeed;
use Lindenweg16\Erp\Duties;
use Lindenweg16\Erp\Todos;
use PHPUnit\Framework\TestCase;

class ErpKalenderTest extends TestCase {

	private function tz() {
		return new DateTimeZone( 'Europe/Berlin' );
	}

	private function todo( array $over = array() ) {
		return array_merge(
			array(
				'id'      => 'tabc',
				'title'   => 'Etiketten bestellen',
				'note'    => '',
				'due'     => '2026-12-18',
				'time'    => '',
				'done'    => false,
				'done_at' => 0,
				'created' => 1,
				'user'    => 1,
				'by'      => 1,
			),
			$over
		);
	}

	public function test_eingabe_ohne_titel_wird_abgelehnt() {
		$r = Todos::clean_input( array( 'title' => '   ', 'due' => '2026-12-18' ) );
		$this->assertNotSame( '', $r['error'] );
	}

	public function test_ungueltiges_datum_wird_abgelehnt() {
		$r = Todos::clean_input( array( 'title' => 'X', 'due' => '2026-02-30' ) );
		$this->assertStringContainsString( 'Datum', $r['error'] );
	}

	public function test_uhrzeit_braucht_datum() {
		$r = Todos::clean_input( array( 'title' => 'X', 'due' => '', 'time' => '18:30' ) );
		$this->assertStringContainsString( 'Datum', $r['error'] );
	}

	public function test_gueltige_eingabe_wird_bereinigt() {
		$r = Todos::clean_input( array( 'title' => "  Rechnung \n prüfen ", 'due' => '2026-12-18', 'time' => '18:30', 'note' => 'n' ) );
		$this->assertSame( '', $r['error'] );
		$this->assertSame( 'Rechnung prüfen', $r['fields']['title'] );
		$this->assertSame( '18:30', $r['fields']['time'] );
	}

	public function test_todo_ohne_datum_ist_erlaubt() {
		$r = Todos::clean_input( array( 'title' => 'Irgendwann' ) );
		$this->assertSame( '', $r['error'] );
		$this->assertSame( '', $r['fields']['due'] );
	}

	public function test_anlegen_abhaken_loeschen() {
		$r    = Todos::clean_input( array( 'title' => 'A', 'due' => '2026-12-18' ) );
		$list = Todos::add( array(), $r['fields'], 'tx', 100 );
		$this->assertCount( 1, $list );
		$this->assertFalse( $list[0]['done'] );

		$list = Todos::mark( $list, 'tx', true, 200 );
		$this->assertTrue( $list[0]['done'] );
		$this->assertSame( 200, $list[0]['done_at'] );

		$this->assertNull( Todos::mark( $list, 'gibtsnicht', true, 200 ) );
		$this->assertSame( array(), Todos::remove( $list, 'tx' ) );
		$this->assertNull( Todos::remove( $list, 'gibtsnicht' ) );
	}

	public function test_sortierung_offene_zuerst_dann_nach_datum() {
		$list = Todos::sort(
			array(
				$this->todo( array( 'id' => 'c', 'due' => '' ) ),
				$this->todo( array( 'id' => 'b', 'due' => '2026-12-20' ) ),
				$this->todo( array( 'id' => 'd', 'done' => true, 'due' => '2026-12-01' ) ),
				$this->todo( array( 'id' => 'a', 'due' => '2026-12-18', 'time' => '09:00' ) ),
			)
		);
		$this->assertSame( array( 'a', 'b', 'c', 'd' ), array_column( $list, 'id' ) );
	}

	public function test_hoechstzahl_behaelt_offene() {
		$list = array();
		for ( $i = 0; $i < Todos::MAX + 5; $i++ ) {
			$list[] = $this->todo( array( 'id' => 't' . $i, 'done' => $i < 10, 'done_at' => $i ) );
		}
		$out = Todos::trim_list( $list );
		$this->assertCount( Todos::MAX, $out );
		$open = array_filter( $out, static function ( $t ) { return ! $t['done']; } );
		$this->assertCount( Todos::MAX - 5, $open );
	}

	public function test_termine_aus_todos() {
		$ev = CalendarFeed::from_todos(
			array(
				$this->todo(),
				$this->todo( array( 'id' => 'tb', 'time' => '18:30' ) ),
				$this->todo( array( 'id' => 'tc', 'due' => '' ) ),
			),
			$this->tz()
		);
		$this->assertCount( 2, $ev );
		$this->assertTrue( $ev[0]['all_day'] );
		$this->assertFalse( $ev[1]['all_day'] );
		// 18:30 Berlin im Dezember = 17:30 UTC.
		$this->assertSame( '2026-12-18 17:30', gmdate( 'Y-m-d H:i', $ev[1]['start'] ) );
	}

	public function test_platten_geben_druck_und_wechsel() {
		$start = strtotime( '2026-12-15 16:00:00 UTC' );
		$ev    = CalendarFeed::from_plates(
			array(
				array( 'run_id' => 7, 'label' => 'Charge 7', 'printer' => 'x1c_1', 'printer_name' => 'X1C-1', 'start' => $start, 'end' => $start + 3600, 'swap' => $start + 7200 ),
			),
			$this->tz()
		);
		$this->assertSame( array( 'druck', 'wechsel' ), array_column( $ev, 'kind' ) );
		$this->assertSame( '2026-12-15', $ev[0]['date'] );
		$this->assertSame( '#/platte/7', $ev[1]['href'] );
	}

	public function test_zeitraum_filtert_und_sortiert() {
		$ev = array(
			array( 'uid' => 'b', 'date' => '2026-12-02', 'all_day' => false, 'start' => 50 ),
			array( 'uid' => 'a', 'date' => '2026-12-02', 'all_day' => true, 'start' => null ),
			array( 'uid' => 'x', 'date' => '2027-01-01', 'all_day' => true, 'start' => null ),
		);
		$out = CalendarFeed::in_range( $ev, '2026-12-01', '2026-12-31' );
		$this->assertSame( array( 'a', 'b' ), array_column( $out, 'uid' ) );
	}

	public function test_ics_maskiert_und_laesst_erledigtes_weg() {
		$events = array(
			array( 'uid' => 'todo-a', 'kind' => 'todo', 'title' => 'Eins; zwei, drei', 'sub' => "Zeile 1\nZeile 2", 'all_day' => true, 'date' => '2026-12-31', 'start' => null, 'end' => null, 'done' => false ),
			array( 'uid' => 'todo-b', 'kind' => 'todo', 'title' => 'Fertig', 'sub' => '', 'all_day' => true, 'date' => '2026-12-18', 'start' => null, 'end' => null, 'done' => true ),
			array( 'uid' => 'wechsel-x', 'kind' => 'wechsel', 'title' => 'Platte wechseln', 'sub' => '', 'all_day' => false, 'date' => '2026-12-15', 'start' => 1800000000, 'end' => 1800000900, 'done' => false ),
		);
		$ics = CalendarFeed::ics( $events, 'Lindenweg16', 1700000000 );

		$this->assertStringStartsWith( "BEGIN:VCALENDAR\r\n", $ics );
		$this->assertStringContainsString( 'SUMMARY:Eins\; zwei\\, drei', $ics );
		$this->assertStringContainsString( 'DESCRIPTION:Zeile 1\\nZeile 2', $ics );
		$this->assertStringNotContainsString( 'todo-b', $ics );
		// Ganztägig: Ende ist der Folgetag, über den Jahreswechsel.
		$this->assertStringContainsString( "DTSTART;VALUE=DATE:20261231\r\nDTEND;VALUE=DATE:20270101", $ics );
		$this->assertStringContainsString( 'TRIGGER:-PT15M', $ics );
		$this->assertStringEndsWith( "END:VCALENDAR\r\n", $ics );
	}

	public function test_ics_zeilen_sind_hoechstens_75_byte() {
		$long = str_repeat( 'Überlänge ', 30 );
		$ics  = CalendarFeed::ics(
			array( array( 'uid' => 'u', 'kind' => 'todo', 'title' => $long, 'sub' => '', 'all_day' => true, 'date' => '2026-12-18', 'start' => null, 'end' => null, 'done' => false ) ),
			'K',
			1700000000
		);

		foreach ( explode( "\r\n", $ics ) as $line ) {
			$this->assertLessThanOrEqual( 75, strlen( $line ) );
		}

		// Entfaltet ergibt wieder den ganzen Titel.
		$this->assertStringContainsString( 'SUMMARY:' . trim( $long ), str_replace( "\r\n ", '', $ics ) );
	}

	public function test_todo_gehoert_der_zustaendigen_und_dem_anleger() {
		$t = $this->todo( array( 'user' => 2, 'by' => 1 ) );
		$this->assertTrue( Todos::may_touch( $t, 1 ) );
		$this->assertTrue( Todos::may_touch( $t, 2 ) );
		$this->assertFalse( Todos::may_touch( $t, 3 ) );
		$this->assertSame( array( $t ), Todos::for_user( array( $t ), 2 ) );
		$this->assertSame( array(), Todos::for_user( array( $t ), 3 ) );
	}

	public function test_neues_todo_ohne_zustaendige_gehoert_dem_anleger() {
		$list = Todos::add( array(), array( 'title' => 'A', 'note' => '', 'due' => '', 'time' => '', 'by' => 5 ), 'tx', 1 );
		$this->assertSame( 5, $list[0]['user'] );
	}

	public function test_zustaendigkeiten_nur_bekannte_bereiche_und_personen() {
		$map = Duties::clean(
			array( 'druck:x1c_1' => '2', 'nachfassen' => '3', 'unbekannt' => '2', 'wartung:1' => '99', 'wartung:2' => '0' ),
			array( 'druck:x1c_1', 'nachfassen', 'wartung:1', 'wartung:2' ),
			array( 2, 3 )
		);
		$this->assertSame( array( 'druck:x1c_1' => 2, 'nachfassen' => 3 ), $map );
		$this->assertSame( array( 2 ), Duties::users_for( $map, 'druck:x1c_1' ) );
		$this->assertSame( array(), Duties::users_for( $map, 'wartung:1' ) );
	}

	public function test_termine_je_person() {
		$start = strtotime( '2026-12-15 16:00:00 UTC' );
		$rows  = array( array( 'run_id' => 7, 'label' => 'C7', 'printer' => 'x1c_1', 'printer_name' => 'X1C-1', 'start' => $start, 'end' => $start + 3600, 'swap' => $start + 7200 ) );
		$all   = array_merge(
			CalendarFeed::from_plates( $rows, $this->tz(), array( 'druck:x1c_1' => 2 ) ),
			CalendarFeed::from_follow_ups( array( array( 'id' => 4, 'company' => 'Rad GmbH', 'follow_up_on' => '2026-12-16' ) ), array( 3 ) ),
			CalendarFeed::from_todos( array( $this->todo( array( 'user' => 2, 'by' => 1 ) ) ), $this->tz() )
		);

		$this->assertSame( array( 'druck', 'wechsel', 'todo' ), array_column( CalendarFeed::for_user( $all, 2 ), 'kind' ) );
		$this->assertSame( array( 'nachfassen' ), array_column( CalendarFeed::for_user( $all, 3 ), 'kind' ) );
		$this->assertSame( array( 'todo' ), array_column( CalendarFeed::for_user( $all, 1 ), 'kind' ) );
	}

	public function test_ohne_zustaendigkeit_sehen_alle_den_termin() {
		$ev = CalendarFeed::from_follow_ups( array( array( 'id' => 4, 'company' => 'Rad GmbH', 'follow_up_on' => '2026-12-16' ) ) );
		$this->assertCount( 1, CalendarFeed::for_user( $ev, 9 ) );
	}

	public function test_wartung_faelligkeit() {
		$this->assertSame( array( 'date' => '2026-12-15', 'overdue' => true ), CalendarFeed::maintenance_due( '', 7, '2026-12-15' ) );
		$this->assertSame( array( 'date' => '2026-12-20', 'overdue' => false ), CalendarFeed::maintenance_due( '2026-12-13', 7, '2026-12-15' ) );
		$this->assertSame( array( 'date' => '2026-12-15', 'overdue' => true ), CalendarFeed::maintenance_due( '2026-12-01', 7, '2026-12-15' ) );
		$this->assertSame( array( 'date' => '2027-01-02', 'overdue' => false ), CalendarFeed::maintenance_due( '2026-12-03', 30, '2026-12-15' ) );
	}

	public function test_termine_aus_wartung() {
		$ev = CalendarFeed::from_maintenance(
			array( array( 'printer_id' => 3, 'name' => 'P1 X1C', 'interval' => 'woechentlich', 'label' => 'wöchentlich', 'last_on' => '', 'days' => 7 ) ),
			'2026-12-15',
			array( 'wartung:3' => 2 )
		);
		$this->assertSame( 'wartung', $ev[0]['kind'] );
		$this->assertSame( 'Wartung wöchentlich: P1 X1C', $ev[0]['title'] );
		$this->assertSame( array( 2 ), $ev[0]['users'] );
		$this->assertSame( 'überfällig', $ev[0]['sub'] );
	}

	public function test_kurzfassung_fuer_die_startseite() {
		$ev = function ( $kind, $date, $start = null, $done = false ) {
			return array( 'uid' => $kind . $date, 'kind' => $kind, 'title' => $kind, 'sub' => '', 'all_day' => null === $start, 'date' => $date, 'start' => $start, 'end' => $start, 'done' => $done );
		};
		$sum = CalendarFeed::summary(
			array(
				$ev( 'todo', '2026-12-10' ),
				$ev( 'todo', '2026-12-11', null, true ),
				$ev( 'wartung', '2026-12-15' ),
				$ev( 'druck', '2026-12-15', 1000 ),
				$ev( 'wechsel', '2026-12-15', 500 ),
				$ev( 'wechsel', '2026-12-16', 2000 ),
				$ev( 'nachfassen', '2026-12-17' ),
			),
			1000,
			'2026-12-15',
			5
		);
		$this->assertSame( 1, $sum['ueberfaellig'] );
		$this->assertSame( 1, $sum['wartung'] );
		$this->assertSame( array( 'druck', 'wechsel' ), array_column( $sum['heute'], 'kind' ) );
		$this->assertSame( array( 'wechsel', 'nachfassen' ), array_column( $sum['bald'], 'kind' ) );
		$this->assertSame( 2000, $sum['wechsel']['start'] );
	}
}
