<?php
/**
 * Mehrere Pakete je Bestellung: Abgleich mit den Labels und Gesamtstand.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Production\DhlTracking;
use PHPUnit\Framework\TestCase;

/**
 * Tests zu DhlTracking::plan_sync() und combined_step().
 */
class DhlTrackingPaketeTest extends TestCase {

	public function test_zweites_label_bekommt_eine_eigene_zeile() {
		// Bestellung 1157 vor dem Update: nur …036 im Cache.
		$plan = DhlTracking::plan_sync( array( '00340434161094100036' ), array( '00340434161094100036', '00340434161094100043' ), array() );

		$this->assertSame( array( '00340434161094100043' ), $plan['add'] );
		$this->assertSame( array(), $plan['remove'] );
	}

	public function test_storniertes_label_faellt_aus_der_verfolgung() {
		$plan = DhlTracking::plan_sync( array( 'A', 'B' ), array( 'A' ), array( 'B', 'C' ) );

		$this->assertSame( array(), $plan['add'] );
		$this->assertSame( array( 'B' ), $plan['remove'] );
	}

	public function test_von_hand_eingetragene_nummer_bleibt() {
		// „X“ gehört zu keinem Label – ein Paket, das woanders frankiert wurde.
		$plan = DhlTracking::plan_sync( array( 'X', 'A' ), array( 'A', 'B' ), array() );

		$this->assertSame( array( 'B' ), $plan['add'] );
		$this->assertSame( array(), $plan['remove'] );
	}

	public function test_gleiche_nummer_aktiv_und_storniert_wird_nicht_entfernt() {
		// Dieselbe Nummer erneut gültig (z. B. ausgeblendet und wieder angelegt).
		$plan = DhlTracking::plan_sync( array( 'A' ), array( 'A' ), array( 'A' ) );

		$this->assertSame( array( 'add' => array(), 'remove' => array() ), $plan );
	}

	public function test_leerzeichen_und_doppelte_werden_bereinigt() {
		$plan = DhlTracking::plan_sync( array( ' A ' ), array( 'A', 'A', ' ', 'B ' ), array( '' ) );

		$this->assertSame( array( 'B' ), $plan['add'] );
	}

	public function test_ohne_labels_passiert_nichts() {
		$this->assertSame( array( 'add' => array(), 'remove' => array() ), DhlTracking::plan_sync( array(), array(), array() ) );
	}

	public function test_gesamtstand_ist_der_des_langsamsten_pakets() {
		$this->assertSame( 4, DhlTracking::combined_step( array( array( 'zugestellt', true ), array( 'delivered', true ) ) ) );
		$this->assertSame( 2, DhlTracking::combined_step( array( array( 'zugestellt', true ), array( 'in transit', true ) ) ) );
		// Ein Paket ohne Verlauf zählt als „Versendet“.
		$this->assertSame( 1, DhlTracking::combined_step( array( array( 'zugestellt', true ), array( '', false ) ) ) );
		$this->assertSame( 4, DhlTracking::combined_step( array( array( 'zugestellt', true ) ) ) );
		$this->assertSame( 1, DhlTracking::combined_step( array() ) );
	}

	public function test_tabelle_erlaubt_mehrere_sendungen_je_bestellung() {
		$sql = file_get_contents( dirname( __DIR__ ) . '/includes/Core/Installer.php' );

		preg_match( '/CREATE TABLE \{\$p\}tracking_cache \((.*?)\) \{\$charset_collate\}/s', $sql, $m );
		$this->assertNotEmpty( $m );
		$this->assertStringContainsString( 'UNIQUE KEY order_nummer (order_id,tracking_nummer)', $m[1] );
		$this->assertStringNotContainsString( 'UNIQUE KEY order_id', $m[1] );
	}

	public function test_kein_lesen_mehr_mit_nur_einer_zeile_je_bestellung() {
		// Wer eine Zeile per order_id ohne Reihenfolge liest, bekäme bei zwei
		// Paketen ein zufälliges. Erlaubt sind nur die Helfer in DhlTracking.
		$dateien = array(
			'includes/Modules/Production/DhlTracking.php',
			'includes/Modules/Betrieb/Admin/ShippingPage.php',
			'includes/Modules/Betrieb/Dhl/Versandmail.php',
			'includes/Modules/Betrieb/Dhl/DhlShipping.php',
			'includes/Erp/Screens.php',
		);

		foreach ( $dateien as $datei ) {
			$quelle = file_get_contents( dirname( __DIR__ ) . '/' . $datei );
			$this->assertDoesNotMatchRegularExpression( "/table\(\) \. ' WHERE order_id = %d'/", $quelle, $datei );
		}
	}
}
