<?php
/**
 * Druck-Warteschlange mit A4-Lieferschein (seit 0.112.0).
 *
 * Geprüft wird ohne echte Datenbank:
 * - Lebenszyklus eines Jobs: Fehler → bis zum dritten Versuch wieder
 *   wartend (mit Pause), dann endgültig; „endgültig“ vom Client und
 *   Testetiketten sofort; ein gedruckter Job bleibt gedruckt,
 * - das DHL-Label wartet auf den Lieferschein derselben Bestellung,
 *   höchstens zehn Minuten,
 * - der Lieferschein entsteht bei „Kommissioniert“ und nur, wenn
 *   eingeschaltet,
 * - die Anmeldung an der Schnittstelle: ohne, mit falschem und mit fremdem
 *   Token kein Zugang; ein gültiges Token setzt den Heartbeat.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\PrintQueue\PrintJobRepository;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrinterRepository;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrintQueueRestApi;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrintQueueService;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) { // phpcs:ignore
		return isset( $GLOBALS['lw16_test_transients'][ $key ] ) ? $GLOBALS['lw16_test_transients'][ $key ] : false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ) { // phpcs:ignore
		$GLOBALS['lw16_test_transients'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type, $gmt = 0 ) { // phpcs:ignore
		return isset( $GLOBALS['lw16_test_today'] ) ? $GLOBALS['lw16_test_today'] : '2026-10-23';
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) { // phpcs:ignore
		return $value;
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) { // phpcs:ignore
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $text ) { // phpcs:ignore
		return trim( (string) $text );
	}
}
if ( ! function_exists( 'nocache_headers' ) ) {
	function nocache_headers() { // phpcs:ignore
	}
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error { // phpcs:ignore
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
}
if ( ! class_exists( 'WP_HTTP_Response' ) ) {
	class WP_HTTP_Response { // phpcs:ignore
		public $data;
		public $status;
		public $headers = array();
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}
		public function header( $k, $v ) {
			$this->headers[ $k ] = $v;
		}
		public function get_status() {
			return $this->status;
		}
		public function get_data() {
			return $this->data;
		}
	}
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response extends WP_HTTP_Response {} // phpcs:ignore
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request implements ArrayAccess { // phpcs:ignore
		public $params  = array();
		public $headers = array();
		public function __construct( array $params = array(), array $headers = array() ) {
			$this->params  = $params;
			$this->headers = $headers;
		}
		public function get_param( $k ) {
			return isset( $this->params[ $k ] ) ? $this->params[ $k ] : null;
		}
		public function set_param( $k, $v ) {
			$this->params[ $k ] = $v;
		}
		public function get_header( $k ) {
			return isset( $this->headers[ $k ] ) ? $this->headers[ $k ] : null;
		}
		public function get_json_params() {
			return $this->params;
		}
		#[\ReturnTypeWillChange]
		public function offsetExists( $o ) {
			return isset( $this->params[ $o ] );
		}
		#[\ReturnTypeWillChange]
		public function offsetGet( $o ) {
			return $this->get_param( $o );
		}
		#[\ReturnTypeWillChange]
		public function offsetSet( $o, $v ) {
			$this->params[ $o ] = $v;
		}
		#[\ReturnTypeWillChange]
		public function offsetUnset( $o ) {
			unset( $this->params[ $o ] );
		}
	}
}

foreach ( array( 'Modules/Betrieb/DevicePoll', 'Modules/Betrieb/Doorbell', 'Modules/Betrieb/PrintQueue/PrintQueueRestApi', 'Modules/Betrieb/PrintQueue/PrintQueueService' ) as $lw16_file ) {
	require_once dirname( __DIR__ ) . '/includes/' . $lw16_file . '.php';
}

/**
 * Datenbank im Speicher: ein Job, eine Druckerliste, und jede Änderung
 * wird mit ihren Werten mitgeschrieben.
 */
class Lw16DruckDb { // phpcs:ignore
	public $prefix   = 'wp_';
	public $job      = null;
	public $printers = array();
	public $queries  = array();
	public $updates  = array();
	private $args    = array();

	public function prepare( $sql, ...$args ) {
		$this->args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
		return $sql;
	}

	public function get_row( $sql ) {
		return $this->job;
	}

	public function get_results( $sql ) {
		return false !== strpos( $sql, 'print_queue_printers' ) ? $this->printers : array();
	}

	public function get_var( $sql ) {
		return null;
	}

	public function query( $sql ) {
		$this->queries[] = array( $sql, $this->args );
		return 1;
	}

	public function update( $table, $data, $where ) {
		$this->updates[] = array( $table, $data, $where );
		return 1;
	}
}

/**
 * Tests zur Warteschlange mit Lieferschein.
 */
class PrintQueueLieferscheinTest extends TestCase {

	/** @var Lw16DruckDb */
	private $db;

	protected function setUp(): void {
		$this->db                        = new Lw16DruckDb();
		$GLOBALS['wpdb']                 = $this->db;
		$GLOBALS['lw16_test_transients'] = array();
		$_SERVER['REMOTE_ADDR']          = '203.0.113.7';
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $_SERVER['REMOTE_ADDR'] );
		$GLOBALS['lw16_test_transients'] = array();
	}

	/**
	 * Job-Datensatz.
	 *
	 * @param array $over Abweichungen.
	 * @return object
	 */
	private function job( array $over = array() ) {
		return (object) array_merge(
			array(
				'id'         => 5,
				'printer_id' => 'a4',
				'status'     => 'printing',
				'attempts'   => 1,
				'is_test'    => 0,
			),
			$over
		);
	}

	/* ----------------------------------------------------------------
	 * Lebenszyklus nach einem Fehler – reine Regel
	 * -------------------------------------------------------------- */

	public function test_erster_und_zweiter_fehler_kommen_wieder_in_die_warteschlange() {
		$this->assertSame( 'queued', PrintJobRepository::after_failure( 1 ) );
		$this->assertSame( 'queued', PrintJobRepository::after_failure( 2 ) );
	}

	public function test_nach_dem_dritten_versuch_ist_schluss() {
		$this->assertSame( 3, PrintJobRepository::MAX_ATTEMPTS );
		$this->assertSame( 'failed', PrintJobRepository::after_failure( 3 ) );
		$this->assertSame( 'failed', PrintJobRepository::after_failure( 4 ) );
	}

	public function test_endgueltiger_fehler_und_testetikett_sofort_failed() {
		$this->assertSame( 'failed', PrintJobRepository::after_failure( 1, true ) );
		$this->assertSame( 'failed', PrintJobRepository::after_failure( 1, false, true ) );
	}

	public function test_pause_waechst_mit_den_versuchen() {
		$this->assertSame( 60, PrintJobRepository::retry_delay( 0 ) );
		$this->assertSame( 60, PrintJobRepository::retry_delay( 1 ) );
		$this->assertSame( 120, PrintJobRepository::retry_delay( 2 ) );
	}

	/* ----------------------------------------------------------------
	 * Lebenszyklus nach einem Fehler – mit Datenbank-Ersatz
	 * -------------------------------------------------------------- */

	public function test_fail_legt_job_mit_pause_wieder_hin() {
		$this->db->job = $this->job( array( 'attempts' => 1 ) );

		$this->assertSame( 'queued', PrintJobRepository::fail( 5, 'a4', 'Papier leer' ) );

		list( $sql, $args ) = end( $this->db->queries );
		$this->assertStringContainsString( 'retry_at = %s', $sql );
		$this->assertSame( 'queued', $args[0] );
		$this->assertSame( 'Papier leer', $args[1] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $args[3] );
		$this->assertEqualsWithDelta( time() + 60, strtotime( $args[3] . ' UTC' ), 5 );
	}

	public function test_fail_beim_dritten_versuch_bleibt_fehler() {
		$this->db->job = $this->job( array( 'attempts' => 3 ) );

		$this->assertSame( 'failed', PrintJobRepository::fail( 5, 'a4', 'Drucker aus' ) );

		list( $sql, $args ) = end( $this->db->queries );
		$this->assertStringContainsString( 'retry_at = NULL', $sql );
		$this->assertSame( 'failed', $args[0] );
	}

	public function test_fail_endgueltig_vom_client() {
		$this->db->job = $this->job( array( 'attempts' => 1 ) );

		$this->assertSame( 'failed', PrintJobRepository::fail( 5, 'a4', 'PDF kaputt', true ) );
	}

	public function test_gedruckter_job_wird_nicht_mehr_fehlgeschlagen() {
		$this->db->job = $this->job( array( 'status' => 'printed' ) );

		$this->assertFalse( PrintJobRepository::fail( 5, 'a4', 'zu spät' ) );
		$this->assertSame( array(), $this->db->queries );
	}

	public function test_wartender_job_kann_nicht_fehlschlagen() {
		// Wiederholter Fehler-Aufruf nach dem automatischen neuen Einreihen:
		// zählt nicht doppelt.
		$this->db->job = $this->job( array( 'status' => 'queued' ) );

		$this->assertFalse( PrintJobRepository::fail( 5, 'a4', 'nochmal' ) );
	}

	public function test_erneut_senden_zaehlt_neu_und_wartet_auf_nichts() {
		$this->db->job = $this->job( array( 'status' => 'failed' ) );

		$this->assertTrue( PrintJobRepository::requeue( 5 ) );

		list( $sql ) = $this->db->queries[0];
		foreach ( array( "status = 'queued'", 'attempts = 0', 'retry_at = NULL', 'depends_on = NULL' ) as $teil ) {
			$this->assertStringContainsString( $teil, $sql );
		}
	}

	public function test_abholbereit_ohne_laufende_pause_und_ohne_offenen_vorgaenger() {
		$quelle = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Modules/Betrieb/PrintQueue/PrintJobRepository.php' );
		$this->assertStringContainsString( 'j.retry_at IS NULL OR j.retry_at <= %s', $quelle );
		$this->assertStringContainsString( "d.status NOT IN ('queued','claimed','printing')", $quelle );
	}

	/* ----------------------------------------------------------------
	 * Reihenfolge: Label wartet auf den Lieferschein
	 * -------------------------------------------------------------- */

	public function test_label_wartet_auf_offenen_lieferschein() {
		$jetzt    = time();
		$angelegt = gmdate( 'Y-m-d H:i:s', $jetzt - 60 );

		foreach ( array( 'queued', 'claimed', 'printing' ) as $status ) {
			$this->assertTrue( PrintJobRepository::waits_for_dependency( $status, $angelegt, $jetzt ), $status );
		}
	}

	public function test_label_wartet_nicht_auf_erledigten_lieferschein() {
		$jetzt    = time();
		$angelegt = gmdate( 'Y-m-d H:i:s', $jetzt - 60 );

		foreach ( array( 'printed', 'failed', 'cancelled', '', null ) as $status ) {
			$this->assertFalse( PrintJobRepository::waits_for_dependency( $status, $angelegt, $jetzt ), var_export( $status, true ) );
		}
	}

	public function test_label_wartet_hoechstens_zehn_minuten() {
		$jetzt = time();

		$this->assertTrue( PrintJobRepository::waits_for_dependency( 'queued', gmdate( 'Y-m-d H:i:s', $jetzt - 9 * 60 ), $jetzt ) );
		$this->assertFalse( PrintJobRepository::waits_for_dependency( 'queued', gmdate( 'Y-m-d H:i:s', $jetzt - 10 * 60 ), $jetzt ) );
	}

	/* ----------------------------------------------------------------
	 * Auslöser Lieferschein
	 * -------------------------------------------------------------- */

	public function test_lieferschein_bei_kommissioniert_wenn_eingeschaltet() {
		$this->assertTrue( PrintQueueService::wants_delivery_note( 'kommissioniert', true ) );
		$this->assertTrue( PrintQueueService::wants_delivery_note( 'wc-kommissioniert', true ) );
	}

	public function test_kein_lieferschein_ausgeschaltet_oder_anderer_status() {
		$this->assertFalse( PrintQueueService::wants_delivery_note( 'kommissioniert', false ) );
		foreach ( array( 'processing', 'completed', 'on-hold', 'cancelled' ) as $status ) {
			$this->assertFalse( PrintQueueService::wants_delivery_note( $status, true ), $status );
		}
	}

	public function test_lieferschein_ist_a4_und_hat_einen_namen() {
		$this->assertSame( array( 210, 297 ), array( PrintQueueService::A4_WIDTH_MM, PrintQueueService::A4_HEIGHT_MM ) );
		$this->assertSame( 'Lieferschein', PrintQueueService::source_label( PrintQueueService::SOURCE_DELIVERY_NOTE ) );
		$this->assertSame( 'DHL-Label', PrintQueueService::source_label( 'dhl_label' ) );
		$this->assertSame( 'unbekannt', PrintQueueService::source_label( 'unbekannt' ) );
	}

	/* ----------------------------------------------------------------
	 * Versandbogen: Label + Lieferschein auf einem Klebebogen
	 * -------------------------------------------------------------- */

	public function test_erster_bogen_einer_bestellung_traegt_den_lieferschein() {
		$this->assertTrue( PrintQueueService::sheet_needs_note( null, null ) );
	}

	public function test_zweites_paket_bekommt_nur_das_label() {
		$frueher = (object) array( 'extra_path' => '/belege/lieferschein-a5-1001.pdf' );

		$this->assertFalse( PrintQueueService::sheet_needs_note( $frueher, null ) );
	}

	public function test_frueherer_bogen_ohne_lieferschein_holt_ihn_nach() {
		$frueher = (object) array( 'extra_path' => null );

		$this->assertTrue( PrintQueueService::sheet_needs_note( $frueher, null ) );
	}

	public function test_schon_gedruckter_a4_lieferschein_wird_nicht_wiederholt() {
		$this->assertFalse( PrintQueueService::sheet_needs_note( null, (object) array( 'id' => 3 ) ) );
	}

	public function test_dateiteil_waehlt_nur_aus_der_datenbank() {
		$job = (object) array( 'label_path' => '/belege/label.pdf', 'extra_path' => '/belege/ls.pdf' );

		$this->assertSame( '/belege/label.pdf', PrintJobRepository::file_for_part( $job, '' ) );
		$this->assertSame( '/belege/label.pdf', PrintJobRepository::file_for_part( $job, 'label' ) );
		$this->assertSame( '/belege/ls.pdf', PrintJobRepository::file_for_part( $job, 'lieferschein' ) );
		$this->assertSame( '', PrintJobRepository::file_for_part( $job, '../../wp-config.php' ) );
		$this->assertSame( '', PrintJobRepository::file_for_part( (object) array( 'label_path' => '/x.pdf' ), 'lieferschein' ) );
	}

	public function test_versandbogen_heisst_so_in_der_uebersicht() {
		$this->assertSame( 'Versandbogen (Label + Lieferschein)', PrintQueueService::source_label( PrintQueueService::SOURCE_SHIPPING_SHEET ) );
	}

	/* ----------------------------------------------------------------
	 * REST-Anmeldung
	 * -------------------------------------------------------------- */

	/**
	 * Zwei Drucker mit bekannten Tokens.
	 */
	private function drucker() {
		$this->db->printers = array(
			(object) array( 'id' => 1, 'printer_id' => 'eg_dhl', 'active' => 1, 'token_hash' => PrinterRepository::hash_token( str_repeat( 'a', 64 ) ) ),
			(object) array( 'id' => 2, 'printer_id' => 'a4', 'active' => 1, 'token_hash' => PrinterRepository::hash_token( str_repeat( 'b', 64 ) ) ),
			(object) array( 'id' => 3, 'printer_id' => 'alt', 'active' => 0, 'token_hash' => PrinterRepository::hash_token( str_repeat( 'c', 64 ) ) ),
		);
	}

	/**
	 * Anfrage mit Kopfzeile Authorization.
	 *
	 * @param string $auth   Kopfzeile (leer = keine).
	 * @param array  $params Parameter.
	 * @return WP_REST_Request
	 */
	private function anfrage( $auth, array $params = array() ) {
		return new WP_REST_Request( $params, '' === $auth ? array() : array( 'authorization' => $auth ) );
	}

	public function test_ohne_token_kein_zugang() {
		$this->drucker();
		$res = ( new PrintQueueRestApi() )->authenticate( $this->anfrage( '' ) );

		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 401, $res->get_error_data()['status'] );
		$this->assertSame( array(), $this->db->updates, 'kein Heartbeat ohne Anmeldung' );
	}

	public function test_falsches_token_kein_zugang_und_wird_gezaehlt() {
		$this->drucker();
		$res = ( new PrintQueueRestApi() )->authenticate( $this->anfrage( 'Bearer ' . str_repeat( 'f', 64 ) ) );

		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 401, $res->get_error_data()['status'] );
		$this->assertSame( array( 1 ), array_values( $GLOBALS['lw16_test_transients'] ) );
	}

	public function test_token_eines_abgeschalteten_druckers_gilt_nicht() {
		$this->drucker();
		$res = ( new PrintQueueRestApi() )->authenticate( $this->anfrage( 'Bearer ' . str_repeat( 'c', 64 ) ) );

		$this->assertInstanceOf( WP_Error::class, $res );
	}

	public function test_token_eines_anderen_druckers_sieht_fremde_jobs_nicht() {
		$this->drucker();
		$res = ( new PrintQueueRestApi() )->authenticate( $this->anfrage( 'Bearer ' . str_repeat( 'b', 64 ), array( 'printer_id' => 'eg_dhl' ) ) );

		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 403, $res->get_error_data()['status'] );
	}

	public function test_gueltiges_token_meldet_den_drucker_an_und_setzt_heartbeat() {
		$this->drucker();
		$anfrage = $this->anfrage( 'Bearer ' . str_repeat( 'b', 64 ) );
		$res     = ( new PrintQueueRestApi() )->authenticate( $anfrage );

		$this->assertTrue( $res );
		$this->assertSame( 'a4', $anfrage->get_param( '_dhl_printer' )->printer_id );
		$this->assertCount( 1, $this->db->updates );
		$this->assertArrayHasKey( 'last_seen_at', $this->db->updates[0][1] );
		$this->assertSame( array( 'id' => 2 ), $this->db->updates[0][2] );
	}

	public function test_zu_viele_fehlversuche_werden_gesperrt() {
		$this->drucker();
		$api = new PrintQueueRestApi();

		for ( $i = 0; $i < 30; $i++ ) {
			$api->authenticate( $this->anfrage( 'Bearer falsch' ) );
		}
		$res = $api->authenticate( $this->anfrage( 'Bearer falsch' ) );
		$this->assertSame( 429, $res->get_error_data()['status'] );

		// Ein gültiges Token wird trotzdem nie gesperrt.
		$this->assertTrue( $api->authenticate( $this->anfrage( 'Bearer ' . str_repeat( 'a', 64 ) ) ) );
	}
}
