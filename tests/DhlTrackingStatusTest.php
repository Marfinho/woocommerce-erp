<?php
/**
 * Lesbarer Sendungsstatus statt DHL-Kürzel.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Production\DhlTracking;
use PHPUnit\Framework\TestCase;

/**
 * Tests zu DhlTracking::parse_response(), status_label(), status_text(),
 * event_label() und step_for().
 */
class DhlTrackingStatusTest extends TestCase {

	/**
	 * Antwort der DHL, deren Status nur ein Kürzel ist, der Text in description.
	 *
	 * @return array
	 */
	private function antwort() {
		return array(
			'shipments' => array(
				array(
					'status'                  => array(
						'statusCode'  => 'transit',
						'status'      => 'AE',
						'description' => 'Die Sendung wurde im Start-Paketzentrum bearbeitet.',
					),
					'estimatedTimeOfDelivery' => '2026-12-08T12:00:00Z',
					'events'                  => array(
						array(
							'statusCode'  => 'transit',
							'status'      => 'AE',
							'description' => 'Die Sendung wurde im Start-Paketzentrum bearbeitet.',
							'timestamp'   => '2026-12-05T15:04:00',
							'location'    => array( 'address' => array( 'addressLocality' => 'Germany' ) ),
						),
						array(
							'statusCode' => 'pre-transit',
							'status'     => 'ES',
							'timestamp'  => '2026-12-04T14:50:00',
						),
					),
				),
			),
		);
	}

	public function test_parse_nimmt_text_statt_kuerzel_und_merkt_statusklasse() {
		$r = DhlTracking::parse_response( $this->antwort() );

		$this->assertSame( 'Die Sendung wurde im Start-Paketzentrum bearbeitet.', $r['status'] );
		$this->assertSame( 'transit', $r['code'] );
		$this->assertSame( '2026-12-08', $r['lieferdatum'] );
		$this->assertSame( 'Die Sendung wurde im Start-Paketzentrum bearbeitet.', $r['events'][0]['status'] );
		$this->assertSame( 'AE', $r['events'][0]['kuerzel'] );
		$this->assertSame( 'Germany', $r['events'][0]['ort'] );
		// Nur ein Kürzel geliefert: bleibt gespeichert, die Anzeige übersetzt es.
		$this->assertSame( 'ES', $r['events'][1]['status'] );
		$this->assertSame( 'pre-transit', $r['events'][1]['code'] );
	}

	public function test_parse_zugestellt_ohne_text() {
		$r = DhlTracking::parse_response( array( 'shipments' => array( array( 'status' => array( 'statusCode' => 'delivered' ) ) ) ) );

		$this->assertSame( 'zugestellt', $r['status'] );
		$this->assertSame( 'delivered', $r['code'] );
	}

	public function test_parse_leer() {
		$this->assertSame( array( 'status' => '', 'code' => '', 'lieferdatum' => null, 'events' => array() ), DhlTracking::parse_response( array() ) );
	}

	public function test_readable_from_kuerzt_auf_spaltenbreite() {
		$lang = str_repeat( 'Sehr langer Text ', 20 );
		$this->assertSame( 100, mb_strlen( DhlTracking::readable_from( array( 'description' => $lang ) ) ) );
		$this->assertSame( 'Zugestellt an Nachbar', DhlTracking::readable_from( array( 'status' => 'ZU', 'remark' => "Zugestellt \n an Nachbar" ) ) );
		$this->assertSame( 'VA', DhlTracking::readable_from( array( 'status' => 'VA' ) ) );
	}

	public function test_is_code() {
		$this->assertTrue( DhlTracking::is_code( 'AE' ) );
		$this->assertTrue( DhlTracking::is_code( ' VA ' ) );
		$this->assertFalse( DhlTracking::is_code( 'zugestellt' ) );
		$this->assertFalse( DhlTracking::is_code( 'Unterwegs' ) );
		$this->assertFalse( DhlTracking::is_code( '' ) );
	}

	public function test_status_label_uebersetzt_kuerzel_ueber_statusklasse() {
		$this->assertSame( array( 'text' => 'Unterwegs', 'kuerzel' => 'AE' ), DhlTracking::status_label( 'AE', 'transit' ) );
		$this->assertSame( array( 'text' => 'Sendungsdaten an DHL übermittelt', 'kuerzel' => 'ES' ), DhlTracking::status_label( 'ES', 'pre-transit' ) );
		$this->assertSame( 'Problem bei der Zustellung (XY)', DhlTracking::status_text( 'XY', 'failure' ) );
	}

	public function test_alte_daten_ohne_statusklasse_zeigen_kein_kuerzel_als_text() {
		$l = DhlTracking::status_label( 'AE', '' );

		$this->assertSame( 'Statusmeldung der DHL', $l['text'] );
		$this->assertSame( 'AE', $l['kuerzel'] );
		$this->assertSame( 'Statusmeldung der DHL', DhlTracking::event_label( array( 'status' => 'AE', 'ort' => 'Germany' ) ) );
	}

	public function test_klartext_und_fehler_bleiben() {
		$this->assertSame( 'Zugestellt', DhlTracking::status_text( 'zugestellt' ) );
		$this->assertSame( 'In Zustellung', DhlTracking::status_text( 'In Zustellung', 'transit' ) );
		$this->assertSame( 'API-Fehler: No shipment with given tracking number found.', DhlTracking::status_text( 'API-Fehler: No shipment with given tracking number found.' ) );
		$this->assertSame( '', DhlTracking::status_text( '' ) );
		$this->assertSame( 'Unterwegs', DhlTracking::status_text( '', 'transit' ) );
	}

	public function test_step_for_nutzt_statusklasse() {
		$this->assertSame( 4, DhlTracking::step_for( 'AE', 'delivered' ) );
		$this->assertSame( 1, DhlTracking::step_for( 'ES', 'pre-transit' ) );
		$this->assertSame( 2, DhlTracking::step_for( 'AE', 'transit' ) );
		$this->assertSame( 3, DhlTracking::step_for( 'Die Sendung ist in der Zustellung.', 'transit' ) );
		$this->assertSame( 2, DhlTracking::step_for( 'AE', 'failure' ) );
		// Ohne Statusklasse wie bisher aus dem Text.
		$this->assertSame( 4, DhlTracking::step_for( 'zugestellt', '' ) );
		$this->assertSame( 1, DhlTracking::step_for( 'AE', '' ) );
	}

	public function test_combined_step_mit_statusklasse() {
		$this->assertSame( 2, DhlTracking::combined_step( array( array( 'AE', true, 'delivered' ), array( 'AE', true, 'transit' ) ) ) );
		$this->assertSame( 4, DhlTracking::combined_step( array( array( 'X', true, 'delivered' ), array( 'zugestellt', true ) ) ) );
	}

	public function test_kunde_sieht_nie_ein_kuerzel() {
		$quelle = file_get_contents( dirname( __DIR__ ) . '/includes/Modules/Production/DhlTracking.php' );

		$this->assertStringContainsString( 'self::event_label( $ev )', $quelle );
		$this->assertStringNotContainsString( "esc_html( isset( \$ev['status'] )", $quelle );
	}

	public function test_zugestellte_pakete_werden_nicht_weiter_abgefragt() {
		// Mit Klartext steht im Status nicht mehr „zugestellt“; die Statusklasse entscheidet.
		$quelle = file_get_contents( dirname( __DIR__ ) . '/includes/Modules/Production/DhlTracking.php' );

		$this->assertStringContainsString( "( status_code IS NULL OR status_code <> 'delivered' )", $quelle );
	}
}
