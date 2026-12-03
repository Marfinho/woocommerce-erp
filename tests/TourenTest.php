<?php
/**
 * Geführte Touren: Aufbau der Definitionen, Anker im Code, Stand je Person.
 *
 * Der wichtigste Test ist `test_jeder_anker_steht_im_code`: Eine Tour zeigt auf
 * `data-tour="…"` in assets/erp. Wird ein Knopf umgebaut und der Anker geht
 * verloren, bricht die Tour sonst leise – hier fällt es im CI auf.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Navigation;
use Lindenweg16\Erp\Tours;
use PHPUnit\Framework\TestCase;

/**
 * Tests für Tours.
 */
class TourenTest extends TestCase {

	/**
	 * Alle Anker, die im JavaScript der Oberfläche gesetzt werden.
	 *
	 * @return array<int, string>
	 */
	private function anchors_in_code() {
		$root  = dirname( __DIR__ ) . '/assets/erp/';
		$files = array_merge( (array) glob( $root . '*.js' ), (array) glob( $root . 'pages/*.js' ) );
		$found = array();

		foreach ( $files as $file ) {
			$code = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			// 'data-tour': 'x'  oder  'data-tour': bedingung ? null : 'x'
			preg_match_all( "/'data-tour':\s*([^,}]+)/", $code, $m );
			foreach ( $m[1] as $expr ) {
				preg_match_all( "/'([a-z0-9-]+)'/", $expr, $names );
				$found = array_merge( $found, $names[1] );
			}
		}

		return array_values( array_unique( $found ) );
	}

	public function test_jeder_anker_steht_im_code() {
		$code = $this->anchors_in_code();

		foreach ( Tours::anchors() as $anchor ) {
			$this->assertContains( $anchor, $code, 'Anker „' . $anchor . '“ fehlt in assets/erp – die Tour zeigt ins Leere.' );
		}
	}

	public function test_aufbau_der_touren() {
		$ids = array();

		foreach ( Tours::definitions() as $tour ) {
			$this->assertMatchesRegularExpression( '/^[a-z0-9-]+$/', $tour['id'] );
			$this->assertNotContains( $tour['id'], $ids, 'Kennung doppelt: ' . $tour['id'] );
			$ids[] = $tour['id'];

			foreach ( array( 'titel', 'kurz', 'start' ) as $key ) {
				$this->assertNotSame( '', trim( (string) $tour[ $key ] ), $tour['id'] . ': ' . $key . ' fehlt.' );
			}
			$this->assertGreaterThan( 0, $tour['minuten'] );
			$this->assertNotEmpty( $tour['schritte'], $tour['id'] . ' hat keine Schritte.' );
			$this->assertDoesNotMatchRegularExpression( '/\*$/', $tour['start'], 'Der Start braucht eine feste Adresse.' );

			if ( '' !== $tour['recht_seite'] ) {
				$this->assertNotNull( Navigation::find( $tour['recht_seite'] ), $tour['id'] . ': Seite „' . $tour['recht_seite'] . '“ gibt es nicht.' );
				$this->assertSame( 'seite/' . $tour['recht_seite'], $tour['start'], $tour['id'] . ': Die Tour beginnt auf ihrer Seite.' );
			}

			foreach ( $tour['schritte'] as $k => $step ) {
				$where = $tour['id'] . ' Schritt ' . ( $k + 1 );
				$this->assertIsArray( $step['ziel'], $where );
				$this->assertNotSame( '', trim( $step['titel'] ), $where );
				$this->assertNotSame( '', trim( $step['text'] ), $where );
				$this->assertContains( isset( $step['art'] ) ? $step['art'] : 'zeigen', Tours::ARTEN, $where );

				if ( isset( $step['art'] ) && 'zeigen' !== $step['art'] ) {
					$this->assertNotEmpty( $step['ziel'], $where . ': „' . $step['art'] . '“ braucht ein Ziel.' );
				}
				if ( isset( $step['art'] ) && 'tun' === $step['art'] ) {
					$this->assertLessThan( count( $tour['schritte'] ) - 1, $k, $where . ': „tun“ darf nicht der letzte Schritt sein.' );
				}
			}
		}
	}

	public function test_kapitel_gibt_es_in_der_anleitung() {
		$doc = (string) file_get_contents( dirname( __DIR__ ) . '/docs/betriebsanleitung.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		foreach ( Tours::definitions() as $tour ) {
			$this->assertStringContainsString( 'id="' . $tour['kapitel'] . '"', $doc, $tour['id'] . ': Kapitel „' . $tour['kapitel'] . '“ fehlt.' );
		}
	}

	public function test_stand_fertig_und_abbruch() {
		$s = Tours::update_state( '', 'picken', 'abgebrochen', 2, 100 );
		$this->assertSame( array( 'status' => 'abgebrochen', 'at' => 100, 'schritt' => 2 ), $s['picken'] );

		$s = Tours::update_state( $s, 'picken', 'fertig', 5, 200 );
		$this->assertSame( 'fertig', $s['picken']['status'] );

		$s = Tours::update_state( $s, 'picken', 'abgebrochen', 1, 300 );
		$this->assertSame( 'fertig', $s['picken']['status'], 'Erledigt bleibt erledigt.' );
		$this->assertSame( 200, $s['picken']['at'] );
	}

	public function test_stand_neu_loescht_und_grenzen() {
		$s = Tours::update_state( array(), 'versand', 'ausgeblendet', 99, 1 );
		$tour = Tours::find( 'versand' );
		$this->assertSame( count( $tour['schritte'] ) - 1, $s['versand']['schritt'], 'Schritt wird begrenzt.' );

		$s = Tours::update_state( $s, 'versand', 'neu', 0, 2 );
		$this->assertArrayNotHasKey( 'versand', $s );

		$this->assertNull( Tours::update_state( array(), 'gibtsnicht', 'fertig', 0, 1 ) );
		$this->assertNull( Tours::update_state( array(), 'picken', 'quatsch', 0, 1 ) );
	}

	public function test_stand_bereinigen() {
		$raw = array(
			'picken'     => array( 'status' => 'fertig', 'at' => '5', 'schritt' => '3' ),
			'unbekannt'  => array( 'status' => 'fertig' ),
			'versand'    => array( 'status' => 'kaputt' ),
			'oberflaeche' => 'kein array',
		);

		$this->assertSame( array( 'picken' => array( 'status' => 'fertig', 'at' => 5, 'schritt' => 3 ) ), Tours::clean_state( $raw ) );
		$this->assertSame( array(), Tours::clean_state( false ) );
	}
}
