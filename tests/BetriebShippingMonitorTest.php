<?php
/**
 * Versandmonitor: Ereignisse lesen, Kennzahlen, Filter und Auffälligkeiten.
 *
 * Die Daten sind der Testbestellung 1157 nachgebildet (zwei aktive Labels,
 * eines mit Status AE, eines ohne Cache-Eintrag, fünf stornierte) und den
 * Testbestellungen 1082/1071/1069 mit API-Fehler im Cache.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\ShippingMonitor;
use PHPUnit\Framework\TestCase;

/**
 * Versandmonitor-Tests.
 */
class BetriebShippingMonitorTest extends TestCase {

	/**
	 * Labelzeile wie aus ShippingMonitor::labels().
	 */
	protected function label( $id, $order, $nr, $aktiv, $tracking_id = null, $status = null, $kosten = '5.19' ) {
		return array(
			'id'             => (string) $id,
			'order_id'       => (string) $order,
			'shipment_no'    => $nr,
			'label_status'   => $aktiv ? 'aktiv' : 'storniert',
			'tracking_id'    => $tracking_id,
			'sendungsstatus' => $status,
			'letzter_abruf'  => $status ? '2026-12-06 10:00:00' : null,
			'weight_g'       => '800',
			'kosten_netto'   => $kosten,
			'erstellt_am'    => '2026-12-05 09:00:00',
			'storniert_am'   => $aktiv ? null : '2026-12-05 09:05:00',
		);
	}

	/**
	 * Bestellung 1157: zwei aktive, fünf stornierte Labels.
	 */
	protected function labels_1157() {
		$labels = array(
			$this->label( 7, 1157, '00340434161094100043', true ),
			$this->label( 6, 1157, '00340434161094100036', true, 3, 'AE' ),
		);
		for ( $i = 1; $i <= 5; $i++ ) {
			$labels[] = $this->label( 6 - $i, 1157, '0034043416109410001' . $i, false );
		}

		return $labels;
	}

	/**
	 * Cache-Zeile.
	 */
	protected function cache( $order, $nr, $status, $events = '[]', $abruf = '2026-12-06 10:00:00' ) {
		return array(
			'id'                            => (string) $order,
			'order_id'                      => (string) $order,
			'tracking_nummer'               => $nr,
			'aktueller_status'              => $status,
			'voraussichtliches_lieferdatum' => null,
			'events'                        => $events,
			'letzter_abruf'                 => $abruf,
		);
	}

	/**
	 * Shiptastic-Zeile.
	 */
	protected function shipment( $id, $order, $status, $tracking, $bestellstatus, $type = 'simple' ) {
		return array(
			'shipment_id'                => (string) $id,
			'shipment_order_id'          => (string) $order,
			'shipment_status'            => $status,
			'shipment_type'              => $type,
			'shipment_tracking_id'       => $tracking,
			'shipment_shipping_provider' => 'dhl',
			'shipment_country'           => 'DE',
			'shipment_date_created'      => '2026-12-05 09:00:00',
			'shipment_date_sent'         => null,
			'bestellstatus'              => $bestellstatus,
		);
	}

	// ------------------------------------------------------------ Ereignisse

	public function test_ereignisse_neueste_zuerst() {
		$json = '[{"status":"VA","ort":"Bremen","zeitstempel":"2026-12-05T08:00:00+01:00"},'
			. '{"status":"AE","ort":"Hamburg","zeitstempel":"2026-12-06T09:30:00+01:00"},'
			. '{"status":"ES","ort":"","zeitstempel":"2026-12-05T18:00:00+01:00"}]';

		$r = ShippingMonitor::parse_events( $json );

		$this->assertTrue( $r['ok'] );
		$this->assertSame( array( 'AE', 'ES', 'VA' ), array_column( $r['events'], 'status' ) );
		$this->assertSame( 'Hamburg', $r['events'][0]['ort'] );
	}

	public function test_leeres_events_json_ist_keine_stoerung() {
		foreach ( array( null, '', '   ', '[]' ) as $leer ) {
			$r = ShippingMonitor::parse_events( $leer );
			$this->assertTrue( $r['ok'], var_export( $leer, true ) );
			$this->assertSame( array(), $r['events'] );
		}
	}

	public function test_kaputtes_events_json_wird_abgefangen() {
		foreach ( array( '[{"status":"AE"', 'kein json', '"nur ein text"', '42' ) as $kaputt ) {
			$r = ShippingMonitor::parse_events( $kaputt );
			$this->assertFalse( $r['ok'], $kaputt );
			$this->assertSame( array(), $r['events'] );
		}
	}

	public function test_unvollstaendige_ereignisse_bekommen_leere_felder() {
		$r = ShippingMonitor::parse_events( '[{"status":"AE"},"quatsch",{"ort":{"x":1},"zeitstempel":"unlesbar"}]' );

		$this->assertTrue( $r['ok'] );
		$this->assertCount( 2, $r['events'] );
		$this->assertSame( array( 'status' => 'AE', 'kuerzel' => '', 'code' => '', 'ort' => '', 'zeitstempel' => '' ), $r['events'][0] );
		$this->assertSame( '', $r['events'][1]['ort'] );
	}

	// ------------------------------------------------------------ Status

	public function test_api_fehler_wird_erkannt() {
		$this->assertTrue( ShippingMonitor::is_error_status( 'API-Fehler: No shipment with given tracking number found.' ) );
		$this->assertTrue( ShippingMonitor::is_error_status( 'Fehler: cURL error 28' ) );
		$this->assertFalse( ShippingMonitor::is_error_status( 'AE' ) );
		$this->assertFalse( ShippingMonitor::is_error_status( '' ) );
		$this->assertFalse( ShippingMonitor::is_error_status( null ) );
	}

	public function test_kuerzel_werden_nicht_gedeutet() {
		// Kein Mapping: Was im Cache steht, ist der Status.
		$this->assertTrue( ShippingMonitor::has_status( $this->label( 1, 1, 'x', true, 1, 'AE' ) ) );
		$this->assertFalse( ShippingMonitor::has_status( $this->label( 1, 1, 'x', true, 1, '  ' ) ) );
	}

	// ------------------------------------------------------------ Kennzahlen und Filter

	public function test_kennzahlen_bestellung_1157() {
		$k = ShippingMonitor::kpis( $this->labels_1157(), array( array(), array() ) );

		$this->assertSame( 2, $k['aktiv'] );
		$this->assertSame( 5, $k['storniert'] );
		$this->assertSame( 1, $k['mit_status'] );
		$this->assertSame( 1, $k['ohne_status'] );
		$this->assertSame( 10.38, $k['kosten_netto'] );
		$this->assertSame( 2, $k['auffaellig'] );
	}

	public function test_leere_tabellen() {
		$this->assertSame(
			array( 'aktiv' => 0, 'storniert' => 0, 'mit_status' => 0, 'ohne_status' => 0, 'kosten_netto' => 0.0, 'auffaellig' => 0 ),
			ShippingMonitor::kpis( array(), array() )
		);
		$this->assertSame( array(), ShippingMonitor::anomalies( array(), array(), array() ) );
		$this->assertSame( '', ShippingMonitor::latest_fetch( array() ) );
		$this->assertSame( array(), ShippingMonitor::filter_labels( array(), true ) );
	}

	public function test_kosten_null_zaehlt_als_null() {
		$k = ShippingMonitor::kpis( array( $this->label( 1, 1, 'x', true, null, null, null ) ), array() );

		$this->assertSame( 0.0, $k['kosten_netto'] );
	}

	public function test_stornierte_ausblenden() {
		$alle = $this->labels_1157();

		$this->assertCount( 7, ShippingMonitor::filter_labels( $alle, false ) );

		$aktiv = ShippingMonitor::filter_labels( $alle, true );
		$this->assertCount( 2, $aktiv );
		$this->assertSame( array( '7', '6' ), array_column( $aktiv, 'id' ) );
	}

	public function test_doppelte_cache_zeile_vervielfacht_kein_label() {
		$l = $this->label( 6, 1157, 'n', true, 3, 'AE' );

		$this->assertCount( 1, ShippingMonitor::unique_by_id( array( $l, $l ) ) );
	}

	public function test_letzter_abruf_ist_der_juengste() {
		$tracking = array(
			$this->cache( 1, 'a', 'AE', '[]', '2026-12-05 08:00:00' ),
			$this->cache( 2, 'b', 'AE', '[]', null ),
			$this->cache( 3, 'c', 'AE', '[]', '2026-12-06 11:15:00' ),
		);

		$this->assertSame( '2026-12-06 11:15:00', ShippingMonitor::latest_fetch( $tracking ) );
	}

	// ------------------------------------------------------------ Auffälligkeiten

	public function test_aktives_label_ohne_cache_eintrag() {
		$a = ShippingMonitor::anomalies( $this->labels_1157(), array(), array() );

		$this->assertCount( 1, $a );
		$this->assertSame( 'ohne_cache', $a[0]['regel'] );
		$this->assertSame( 1157, $a[0]['order_id'] );
		$this->assertSame( '00340434161094100043', $a[0]['referenz'] );
	}

	public function test_storniertes_label_ohne_cache_ist_unauffaellig() {
		$this->assertSame( array(), ShippingMonitor::anomalies( array( $this->label( 1, 5, 'x', false ) ), array(), array() ) );
	}

	public function test_api_fehler_im_cache_ist_auffaellig() {
		$tracking = array(
			$this->cache( 1082, 'a', 'API-Fehler: Not Found' ),
			$this->cache( 1071, 'b', 'API-Fehler: Not Found' ),
			$this->cache( 1069, 'c', 'API-Fehler: Unauthorized' ),
			$this->cache( 1157, '00340434161094100036', 'AE' ),
		);

		$a = ShippingMonitor::anomalies( array(), $tracking, array() );

		$this->assertSame( array( 'abruf_fehler', 'abruf_fehler', 'abruf_fehler' ), array_column( $a, 'regel' ) );
		$this->assertSame( array( 1082, 1071, 1069 ), array_column( $a, 'order_id' ) );
	}

	public function test_shiptastic_versandbereit_aber_bestellung_abgeschlossen() {
		$ships = array(
			$this->shipment( 10, 2000, 'ready-for-shipping', '', 'wc-completed' ),
			$this->shipment( 11, 2001, 'ready-for-shipping', '', 'wc-processing' ),
			$this->shipment( 12, 2002, 'shipped', '', 'wc-completed' ),
			$this->shipment( 13, 2003, 'gzd-ready-for-shipping', '', 'completed' ),
		);

		$a = ShippingMonitor::anomalies( array(), array(), $ships );

		$this->assertSame( array( 'stc_bereit_aber_abgeschlossen', 'stc_bereit_aber_abgeschlossen' ), array_column( $a, 'regel' ) );
		$this->assertSame( array( 2000, 2003 ), array_column( $a, 'order_id' ) );
	}

	public function test_shiptastic_nummer_passt_zu_keinem_aktiven_label() {
		$labels = $this->labels_1157();
		$ships  = array(
			// Passt zum aktiven Label …036.
			$this->shipment( 20, 1157, 'shipped', '00340434161094100036', 'wc-completed' ),
			// Gehört zu einem stornierten Label – fremd.
			$this->shipment( 21, 1157, 'shipped', '00340434161094100011', 'wc-completed' ),
			// Retoure: andere Nummer ist normal.
			$this->shipment( 22, 1157, 'shipped', 'RET123', 'wc-completed', 'return' ),
			// Ohne Nummer: nichts zu vergleichen.
			$this->shipment( 23, 1157, 'processing', '', 'wc-completed' ),
			// Bestellung ohne aktive Labels: Regel greift nicht.
			$this->shipment( 24, 3000, 'shipped', 'IRGENDWAS', 'wc-completed' ),
		);

		$a = array_values(
			array_filter(
				ShippingMonitor::anomalies( $labels, array( $this->cache( 1157, '00340434161094100036', 'AE' ) ), $ships ),
				function ( $x ) {
					return 'stc_nummer_fremd' === $x['regel'];
				}
			)
		);

		$this->assertCount( 1, $a );
		$this->assertSame( '#21 · 00340434161094100011', $a[0]['referenz'] );
	}

	public function test_bare_status() {
		$this->assertSame( 'completed', ShippingMonitor::bare_status( 'wc-completed' ) );
		$this->assertSame( 'ready-for-shipping', ShippingMonitor::bare_status( ' GZD-Ready-For-Shipping ' ) );
		$this->assertSame( '', ShippingMonitor::bare_status( null ) );
	}

	// ------------------------------------------------------------ Seite

	public function test_seite_ist_nur_lesend_und_escaped() {
		$quelle = file_get_contents( dirname( __DIR__ ) . '/includes/Modules/Betrieb/Admin/ShippingMonitorPage.php' );

		// Keine eigenen Handler, keine Formulare mit POST, keine Mails, keine DHL-Aufrufe.
		$this->assertStringNotContainsString( 'admin_post_', $quelle );
		$this->assertStringNotContainsString( 'method="post"', $quelle );
		$this->assertStringNotContainsString( 'wp_mail', $quelle );
		$this->assertStringNotContainsString( 'DhlShipping', $quelle );
		$this->assertStringNotContainsString( '$wpdb->update', $quelle );
		$this->assertStringNotContainsString( '$wpdb->delete', $quelle );

		// Der einzige Abruf ist der vorhandene, mit Nonce.
		$this->assertStringContainsString( "'lw16_refresh_tracking_' . (int) \$order_id", $quelle );

		$logik = file_get_contents( dirname( __DIR__ ) . '/includes/Modules/Betrieb/ShippingMonitor.php' );
		foreach ( array( '->update(', '->insert(', '->delete(', '->query(', 'wp_remote_' ) as $schreibend ) {
			$this->assertStringNotContainsString( $schreibend, $logik );
		}
	}
}
