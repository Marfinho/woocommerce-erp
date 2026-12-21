<?php
/**
 * Pausenuhr: Pausen zählen nicht als Druckzeit.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\PauseClock;
use Lindenweg16\Erp\Variance;
use Lindenweg16\Modules\Betrieb\Bambu\BambuJobRepository;
use PHPUnit\Framework\TestCase;

/**
 * Tests für PauseClock und die Ist-Dauer.
 */
class ErpPauseClockTest extends TestCase {

	public function test_pause_und_fehler_gelten_als_pause() {
		$this->assertTrue( PauseClock::is_paused( 'pause' ) );
		$this->assertTrue( PauseClock::is_paused( 'PAUSE', '' ) );
		$this->assertTrue( PauseClock::is_paused( 'running', 'Fehlercode 50364419' ) );
		$this->assertFalse( PauseClock::is_paused( 'running', '' ) );
		$this->assertFalse( PauseClock::is_paused( 'idle', 'Fehlercode 1' ) );
		$this->assertFalse( PauseClock::is_paused( 'finish' ) );
	}

	public function test_einmal_pausieren() {
		$a = PauseClock::step( 0, null, true, '2026-12-21 05:00:00' );
		$this->assertSame( '2026-12-21 05:00:00', $a['pause_at'] );
		$b = PauseClock::step( $a['paused_s'], $a['pause_at'], false, '2026-12-21 05:30:00' );
		$this->assertSame( 1800, $b['paused_s'] );
		$this->assertNull( $b['pause_at'] );
	}

	public function test_dauerhafte_pause_behaelt_den_beginn() {
		$a = PauseClock::step( 0, null, true, '2026-12-21 05:00:00' );
		$b = PauseClock::step( $a['paused_s'], $a['pause_at'], true, '2026-12-21 09:00:00' );
		$this->assertSame( '2026-12-21 05:00:00', $b['pause_at'] );
		$this->assertSame( 0, $b['paused_s'] );
		$this->assertSame( 4 * 3600, PauseClock::total( $b['paused_s'], $b['pause_at'], '2026-12-21 09:00:00' ) );
	}

	public function test_mehrfach_pausieren_summiert() {
		$s = array( 'paused_s' => 0, 'pause_at' => null );
		$s = PauseClock::step( $s['paused_s'], $s['pause_at'], true, '2026-12-21 05:00:00' );
		$s = PauseClock::step( $s['paused_s'], $s['pause_at'], false, '2026-12-21 05:10:00' );
		$s = PauseClock::step( $s['paused_s'], $s['pause_at'], false, '2026-12-21 05:20:00' );
		$s = PauseClock::step( $s['paused_s'], $s['pause_at'], true, '2026-12-21 06:00:00' );
		$s = PauseClock::step( $s['paused_s'], $s['pause_at'], false, '2026-12-21 06:20:00' );
		$this->assertSame( 1800, $s['paused_s'] );
	}

	public function test_abbruch_waehrend_pause_schliesst_die_pause_am_ende() {
		$this->assertSame( 600 + 1200, PauseClock::total( 600, '2026-12-21 06:00:00', '2026-12-21 06:20:00' ) );
		// Ende vor dem Beginn der Pause: nichts dazurechnen.
		$this->assertSame( 600, PauseClock::total( 600, '2026-12-21 07:00:00', '2026-12-21 06:20:00' ) );
	}

	public function test_nettozeit_nie_negativ() {
		$this->assertSame( 90.0, PauseClock::net_minutes( '2026-12-21 05:00:00', '2026-12-21 07:00:00', 1800 ) );
		$this->assertSame( 0.0, PauseClock::net_minutes( '2026-12-21 05:00:00', '2026-12-21 05:10:00', 3600 ) );
	}

	public function test_ist_dauer_des_jobs_ohne_pause() {
		$this->assertSame( 120.0, BambuJobRepository::actual_minutes( '2026-12-21 05:00:00', '2026-12-21 07:00:00' ) );
		$this->assertSame( 90.0, BambuJobRepository::actual_minutes( '2026-12-21 05:00:00', '2026-12-21 07:00:00', 1800 ) );
	}

	public function test_soll_ist_zieht_pausen_ab() {
		$run = array(
			'print_at'       => '2026-10-19 08:00:00',
			'print_end_at'   => '2026-10-19 11:00:00',
			'print_paused_s' => 3600,
		);
		$this->assertSame( 120.0, Variance::run_minutes( $run )['print'] );
		$this->assertSame( 120.0, Variance::measure( $run )['print'] );
		// Offene Pause bis zum Ende zählt ebenfalls nicht.
		$run['print_paused_s'] = 0;
		$run['print_pause_at'] = '2026-10-19 10:00:00';
		$this->assertSame( 120.0, Variance::measure( $run )['print'] );
		// Alte Platten ohne Pausenfelder bleiben unverändert.
		$this->assertSame( 180.0, Variance::measure( array( 'print_at' => '2026-10-19 08:00:00', 'print_end_at' => '2026-10-19 11:00:00' ) )['print'] );
	}
}
