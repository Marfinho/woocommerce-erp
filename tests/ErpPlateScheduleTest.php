<?php
/**
 * Nächste Druckplatte nach den Zeitfenstern zum Plattenwechsel.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Erp\PlateSchedule;

/**
 * Wer die Platte nur morgens und abends wechseln kann, braucht eine
 * Reihenfolge, bei der der Drucker möglichst wenig auf ihn wartet.
 */
class ErpPlateScheduleTest extends TestCase {

	/**
	 * Zeitzone des Shops.
	 *
	 * @return DateTimeZone
	 */
	protected function tz() {
		return new DateTimeZone( 'Europe/Berlin' );
	}

	/**
	 * Zeitpunkt in Berliner Zeit.
	 *
	 * @param string $text Datum und Uhrzeit.
	 * @return int
	 */
	protected function berlin( $text ) {
		return ( new DateTimeImmutable( $text, $this->tz() ) )->getTimestamp();
	}

	/**
	 * Zeiträume ab einem Zeitpunkt mit der Vorgabe.
	 *
	 * @param int $from   Ab.
	 * @param int $buffer Puffer.
	 * @return array
	 */
	protected function iv( $from, $buffer = 0 ) {
		return PlateSchedule::intervals( PlateSchedule::default_windows(), $from, 14, $this->tz(), $buffer );
	}

	/**
	 * Die Warteschlange vom 14.12.2026 (Platte 29 endet gegen 20:10 Uhr).
	 *
	 * @return array
	 */
	protected function queue() {
		return array(
			array( 'id' => 33, 'minutes' => 80 ),
			array( 'id' => 34, 'minutes' => 478 ),
			array( 'id' => 35, 'minutes' => 470 ),
			array( 'id' => 36, 'minutes' => 294 ),
			array( 'id' => 37, 'minutes' => 526 ),
			array( 'id' => 41, 'minutes' => 134 ),
		);
	}

	/**
	 * Zeitfenster lesen und schreiben.
	 */
	public function test_zeitfenster_lesen() {
		$this->assertSame( array( array( 360, 420 ), array( 1020, 1380 ) ), PlateSchedule::parse_day( '17-23, 6:00 - 7:00' ) );
		$this->assertSame( array( array( 600, 1440 ) ), PlateSchedule::parse_day( '10:00-24:00' ) );
		$this->assertSame( array(), PlateSchedule::parse_day( 'abends, 23:00-22:00' ) );
		$this->assertSame( '06:00-07:00, 17:00-23:00', PlateSchedule::sanitize_windows( array( 1 => '17-23,6-7' ) )[1] );
		$this->assertSame( '10:00-23:00', PlateSchedule::sanitize_windows( array() )[6] );
	}

	/**
	 * Wochenende und Puffer vor Fensterende.
	 */
	public function test_zeitraeume_mit_puffer() {
		$iv = $this->iv( $this->berlin( '2026-12-19 08:00' ), 15 );

		$this->assertSame( $this->berlin( '2026-12-19 10:00' ), $iv[0][0] );
		$this->assertSame( $this->berlin( '2026-12-19 22:45' ), $iv[0][1] );
		// 22:50 liegt im Puffer: Der nächste Wechsel ist Sonntag um 10 Uhr.
		$this->assertSame( $this->berlin( '2026-12-20 10:00' ), PlateSchedule::available( $this->berlin( '2026-12-19 22:50' ), $iv ) );
	}

	/**
	 * Ganz ohne Zeitfenster kann jederzeit gewechselt werden.
	 */
	public function test_ohne_zeitfenster_jederzeit() {
		$now = $this->berlin( '2026-12-15 03:00' );
		$iv  = PlateSchedule::intervals( array_fill( 1, 7, '' ), $now, 3, $this->tz(), 15 );

		$this->assertSame( array( array( $now, $now + 3 * 86400 ) ), $iv );
		$this->assertSame( $now + 3600, PlateSchedule::available( $now + 3600, $iv ) );
	}

	/**
	 * Mit der Warteschlange vom 14.12. ist alles 12 Stunden früher fertig.
	 */
	public function test_warteschlange_vom_14_12() {
		$start = $this->berlin( '2026-12-14 20:10' );
		$iv    = $this->iv( $start );

		$fifo = PlateSchedule::simulate( $this->sorted( array( 33, 36, 34, 35, 37, 41 ) ), $start, false, $iv );
		$this->assertSame( $this->berlin( '2026-12-16 19:14' ), $fifo['key'][1] );

		$plan = PlateSchedule::plan( $this->queue(), $start, false, $iv );
		$this->assertSame( $this->berlin( '2026-12-16 07:20' ), $plan['finish'] );
		$this->assertSame( 41, $plan['rows'][0]['id'] );
	}

	/**
	 * Platten für Bestellungen kommen zuerst, auch wenn es länger dauert.
	 */
	public function test_bestellungen_zuerst() {
		$queue = $this->queue();
		$queue[0]['order'] = true; // Platte 33.
		$queue[4]['order'] = true; // Platte 37.

		$plan = PlateSchedule::plan( $queue, $this->berlin( '2026-12-14 20:10' ), false, $this->iv( $this->berlin( '2026-12-14 20:10' ) ) );
		$ids  = array_column( $plan['rows'], 'id' );

		$first = array_slice( $ids, 0, 2 );
		sort( $first );
		$this->assertSame( array( 33, 37 ), $first );
		$this->assertTrue( $plan['rows'][0]['order'] );
	}

	/**
	 * Eine von Hand gewählte Platte schlägt alles.
	 */
	public function test_von_hand_zuerst() {
		$queue = $this->queue();
		$queue[2]['pinned'] = true; // Platte 35.
		$queue[0]['order']  = true;

		$plan = PlateSchedule::plan( $queue, $this->berlin( '2026-12-14 20:10' ), false, $this->iv( $this->berlin( '2026-12-14 20:10' ) ) );

		$this->assertSame( 35, $plan['rows'][0]['id'] );
		$this->assertSame( 33, $plan['rows'][1]['id'] );
	}

	/**
	 * Gerade frei gemeldet: Die erste Platte startet sofort, auch außerhalb
	 * eines Fensters.
	 */
	public function test_sofort_starten() {
		$now  = $this->berlin( '2026-12-15 07:30' );
		$plan = PlateSchedule::plan( array( array( 'id' => 1, 'minutes' => 60 ) ), $now, true, $this->iv( $now ) );

		$this->assertSame( $now, $plan['rows'][0]['start'] );
		$this->assertSame( $this->berlin( '2026-12-15 17:00' ), $plan['rows'][0]['swap'] );
	}

	/**
	 * Viele Platten: Die Näherung bleibt schnell und nicht schlechter als
	 * die Reihenfolge nach Nummer.
	 */
	public function test_viele_platten() {
		$queue = array();
		foreach ( array( 80, 478, 470, 294, 526, 134, 60, 300, 420, 90, 240, 600 ) as $i => $m ) {
			$queue[] = array( 'id' => $i + 1, 'minutes' => $m );
		}

		$start = $this->berlin( '2026-12-14 20:10' );
		$iv    = $this->iv( $start );
		$t0    = microtime( true );
		$plan  = PlateSchedule::plan( $queue, $start, false, $iv );
		$fifo  = PlateSchedule::simulate( $queue, $start, false, $iv );

		$this->assertLessThan( 2.0, microtime( true ) - $t0 );
		$this->assertCount( 12, $plan['rows'] );
		$this->assertLessThanOrEqual( $fifo['key'][1], $plan['finish'] );
	}

	/**
	 * Die Warteschlange des Druckers fragt den Plan, nicht mehr die Nummer.
	 */
	public function test_warteschlange_fragt_den_plan() {
		$root = dirname( __DIR__ );
		$api  = file_get_contents( $root . '/includes/Modules/Betrieb/Bambu/BambuRestApi.php' );
		$rest = file_get_contents( $root . '/includes/Erp/RestApi.php' );

		$this->assertStringContainsString( 'PlateQueue::next_job( $printer->printer_id )', $api );
		$this->assertStringContainsString( '|als-naechstes|trotzdem-starten)', $rest );
	}

	/**
	 * Platten in fester Reihenfolge.
	 *
	 * @param array $ids Reihenfolge.
	 * @return array
	 */
	protected function sorted( array $ids ) {
		$by = array();
		foreach ( $this->queue() as $p ) {
			$by[ $p['id'] ] = $p;
		}

		return array_map(
			static function ( $id ) use ( $by ) {
				return $by[ $id ];
			},
			$ids
		);
	}
}
