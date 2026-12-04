<?php
/**
 * Hintergrundabfragen im ERP (seit 0.111.0).
 *
 * Jede wiederkehrende Abfrage belegt auf dem Webspace einen PHP-Prozess.
 * Geprüft wird: Der WordPress-Heartbeat läuft auf ERP-Seiten jede Minute,
 * alle wiederkehrenden Abfragen der ERP-Oberfläche gehen über `poll()`
 * (Mindestabstand 60 s, Live-Seiten 20 s, Pause im verborgenen Tab).
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Heartbeat;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/Erp/Heartbeat.php';

/**
 * Tests der Hintergrundabfragen.
 */
class HintergrundAbfragenTest extends TestCase {

	/**
	 * Datei lesen.
	 *
	 * @param string $rel Pfad.
	 * @return string
	 */
	private function read( $rel ) {
		return (string) file_get_contents( dirname( __DIR__ ) . '/' . $rel );
	}

	public function test_heartbeat_auf_erp_seiten_jede_minute() {
		$this->assertTrue( Heartbeat::is_erp_page( 'lindenweg16' ) );
		$this->assertTrue( Heartbeat::is_erp_page( 'lw16-fertigung' ) );
		$this->assertTrue( Heartbeat::is_erp_page( 'lw16_mod_finanzen' ) );
		$this->assertTrue( Heartbeat::is_erp_page( '', true ), 'Seiten im Rahmen der ERP-Oberfläche' );
		$this->assertTrue( Heartbeat::is_erp_page( '', false, true ), 'die ERP-Oberfläche selbst' );
		$this->assertFalse( Heartbeat::is_erp_page( 'wc-orders' ) );
		$this->assertFalse( Heartbeat::is_erp_page( '' ) );

		$s = Heartbeat::slow( array( 'interval' => 15, 'nonce' => 'x' ) );
		$this->assertSame( 60, $s['interval'] );
		$this->assertSame( 60, $s['minimalInterval'] );
		$this->assertSame( 'x', $s['nonce'] );
		$this->assertSame( 60, Heartbeat::slow( null )['interval'] );
	}

	public function test_poll_mit_mindestabstand_und_pause() {
		$js = $this->read( 'assets/erp/erp.js' );

		$this->assertStringContainsString( 'var POLL_MIN = 60000;', $js );
		$this->assertStringContainsString( 'var POLL_MIN_LIVE = 20000;', $js );
		$this->assertStringContainsString( "document.addEventListener('visibilitychange', vis);", $js );
		$this->assertStringContainsString( 'every: function (fn, ms, live) { var p = poll(fn, ms, live);', $js );
	}

	/**
	 * Keine Seite der Oberfläche fragt den Server mehr mit eigenem
	 * setInterval ab; erlaubt sind nur reine Anzeige-Takte.
	 */
	public function test_keine_eigenen_abfrageschleifen() {
		$erlaubt = array(
			'assets/erp/erp.js'             => 1, // tickEvery() für Uhr und Zähler.
			'assets/erp/pages/stempeluhr.js' => 1, // Sekundenanzeige der Stempeluhr.
			'assets/erp/pages/touren.js'     => 1, // Markierung der Tour folgt dem Element.
		);
		$dateien = array_merge( array( 'assets/erp/erp.js' ), array_map( function ( $f ) {
			return 'assets/erp/pages/' . basename( $f );
		}, glob( dirname( __DIR__ ) . '/assets/erp/pages/*.js' ) ) );

		foreach ( $dateien as $rel ) {
			$n = substr_count( $this->read( $rel ), 'setInterval(' );
			$this->assertLessThanOrEqual( isset( $erlaubt[ $rel ] ) ? $erlaubt[ $rel ] : 0, $n, $rel . ': wiederkehrende Abfragen über ui.every() bzw. poll().' );
		}
	}

	/**
	 * Wo ui.every() mit fester Zahl aufgerufen wird, ist es mindestens eine Minute.
	 */
	public function test_abstaende_der_seiten() {
		foreach ( glob( dirname( __DIR__ ) . '/assets/erp/pages/*.js' ) as $file ) {
			$src = (string) file_get_contents( $file );

			if ( preg_match_all( '/\b(?:ui|UI|u)\.every\(.*?,\s*(\d+)\s*(?:,\s*true\s*)?\);/', $src, $m ) ) {
				foreach ( $m[1] as $ms ) {
					$this->assertGreaterThanOrEqual( 60000, (int) $ms, basename( $file ) );
				}
			}
		}

		$this->assertStringContainsString( 'data-lw16-interval="60000"', $this->read( 'includes/Modules/Betrieb/Admin/BambuPrintersPage.php' ) );
		$this->assertStringContainsString( 'Math.max( 60000,', $this->read( 'assets/js/admin.js' ) );
	}
}
