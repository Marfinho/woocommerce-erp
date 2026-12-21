<?php
/**
 * GET /jobs antwortet sofort (seit 0.111.0).
 *
 * Bis 0.110.0 wartete die Job-Abfrage der Pi-Programme bis zu 30 Sekunden
 * auf einen Job und hielt so lange einen PHP-Prozess besetzt. Geprüft wird
 * hier für alle drei Warteschlangen (Etikettendrucker, Bambu, Slicing):
 * - ohne Job sofort 204, auch wenn ein alter Client wait=30 schickt,
 * - mit Job 200 und Liste,
 * - nur eine einzige Abfrage der Warteschlange (keine Schleife),
 * - verwaiste Jobs werden höchstens einmal je Minute freigegeben,
 * - ein alter Client mit wait > 0 wird für die Systemprüfung vermerkt.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\Bambu\BambuRestApi;
use Lindenweg16\Modules\Betrieb\DevicePoll;
use Lindenweg16\Modules\Betrieb\Nesting\SlicingRestApi;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrintQueueRestApi;
use PHPUnit\Framework\TestCase;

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
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $key, $value, $autoload = null ) { // phpcs:ignore
		$GLOBALS['lw16_test_options'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'current_time' ) ) {
	// Wie in KurzlinksTest: Der Wert spielt hier keine Rolle, beide Tests
	// müssen aber mit derselben Nachbildung auskommen.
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

foreach ( array( 'Modules/Betrieb/DevicePoll', 'Modules/Betrieb/Doorbell', 'Modules/Betrieb/PrintQueue/PrintQueueRestApi', 'Modules/Betrieb/Bambu/BambuRestApi', 'Modules/Betrieb/Nesting/SlicingRestApi' ) as $lw16_file ) {
	require_once dirname( __DIR__ ) . '/includes/' . $lw16_file . '.php';
}

/**
 * Datenbank im Speicher: zählt die Abfragen, liefert vorgegebene Jobs.
 */
class Lw16JobAbfrageDb { // phpcs:ignore
	public $prefix  = 'wp_';
	public $jobs    = array();
	public $selects = 0;
	public $updates = 0; // Durchgänge „verwaiste Jobs freigeben“.
	public $printer = null;

	public function prepare( $sql, ...$args ) {
		return $sql;
	}

	public function get_results( $sql ) {
		if ( false !== strpos( $sql, 'locked_at <' ) ) {
			++$this->updates;
			return array();
		}
		if ( false !== strpos( $sql, "status = 'queued'" ) ) {
			++$this->selects;
			return $this->jobs;
		}
		return array();
	}

	public function get_row( $sql ) {
		if ( false !== strpos( $sql, 'bambu_printers' ) || false !== strpos( $sql, 'WHERE id = ' ) ) {
			return $this->printer;
		}
		return null;
	}

	public function get_var( $sql ) {
		return false !== strpos( $sql, 'COUNT(*)' ) ? count( $this->jobs ) : null;
	}

	public function query( $sql ) {
		if ( 0 === strpos( $sql, 'UPDATE' ) && false !== strpos( $sql, 'locked_at <' ) ) {
			++$this->updates;
		}
		return 0;
	}

	public function update( $table, $data, $where ) {
		return 1;
	}
}

/**
 * Tests für die sofortige Antwort von GET /jobs.
 */
class JobAbfrageOhneWartenTest extends TestCase {

	/** @var Lw16JobAbfrageDb */
	private $db;

	protected function setUp(): void {
		$this->db                         = new Lw16JobAbfrageDb();
		$GLOBALS['wpdb']                  = $this->db;
		$GLOBALS['lw16_test_transients']  = array();
		unset( $GLOBALS['lw16_test_options'][ DevicePoll::LEGACY_OPTION ] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['lw16_test_options'][ DevicePoll::LEGACY_OPTION ] );
		$GLOBALS['lw16_test_transients'] = array();
	}

	/**
	 * Anfrage eines authentifizierten Geräts.
	 *
	 * @param array $params Parameter.
	 * @return WP_REST_Request
	 */
	private function request( array $params ) {
		$printer = (object) array(
			'id'         => 3,
			'printer_id' => 'drucker_1',
		);

		return new WP_REST_Request(
			array_merge(
				$params,
				array(
					'_dhl_printer'   => $printer,
					'_bambu_printer' => $printer,
				)
			)
		);
	}

	/**
	 * Druckjob-Datensatz.
	 *
	 * @return object
	 */
	private function job() {
		return (object) array(
			'id'             => 7,
			'order_id'       => 0,
			'printer_id'     => 'drucker_1',
			'label_filename' => 'a.pdf',
			'label_format'   => 'pdf',
			'width_mm'       => 100,
			'height_mm'      => 150,
			'is_test'        => 0,
			'created_at'     => gmdate( 'Y-m-d H:i:s' ),
			'file_name'      => 'a.3mf',
			'status'         => 'queued',
		);
	}

	/**
	 * Alle drei Schnittstellen.
	 *
	 * @return array
	 */
	public function apis() {
		return array(
			'etikett' => array( PrintQueueRestApi::class ),
			'bambu'   => array( BambuRestApi::class ),
			'slicing' => array( SlicingRestApi::class ),
		);
	}

	/**
	 * Ohne Job: sofort 204, auch wenn der Client 30 Sekunden warten will,
	 * und die Warteschlange wird genau einmal gelesen.
	 *
	 * @dataProvider apis
	 * @param string $class Schnittstelle.
	 */
	public function test_ohne_job_sofort_204( $class ) {
		$api   = new $class();
		$start = microtime( true );
		$res   = $api->get_jobs( $this->request( array( 'wait' => 30 ) ) );
		$dauer = microtime( true ) - $start;

		$this->assertSame( 204, $res->get_status() );
		$this->assertLessThan( 0.5, $dauer, 'GET /jobs darf nicht warten.' );
		$this->assertLessThanOrEqual( 1, $this->db->selects );
	}

	/**
	 * Mit Job: 200 und die Liste (Etikett und Slicing; Bambu braucht
	 * zusätzlich eine bestätigt leere Platte).
	 */
	public function test_mit_job_200() {
		$this->db->jobs = array( $this->job() );

		$res = ( new PrintQueueRestApi() )->get_jobs( $this->request( array() ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 7, $res->get_data()['jobs'][0]['id'] );

		$this->db->printer = (object) array(
			'id'         => 3,
			'printer_id' => 'drucker_1',
			'bed_clear'  => 1,
			// Gesunder, erreichbarer Drucker (sonst sperrt Erp\PrinterReadiness den Start).
			'last_seen_at' => gmdate( 'Y-m-d H:i:s' ),
			'status'       => 'idle',
			'last_error'   => null,
		);
		$res = ( new BambuRestApi() )->get_jobs( $this->request( array() ) );
		$this->assertSame( 200, $res->get_status() );
	}

	/**
	 * Bambu: Liegt der letzte Druck noch auf der Platte, sofort 204 – ohne
	 * die Warteschlange überhaupt zu lesen.
	 */
	public function test_bambu_belegte_platte_204() {
		$this->db->jobs    = array( $this->job() );
		$this->db->printer = (object) array(
			'id'        => 3,
			'bed_clear' => 0,
		);

		$res = ( new BambuRestApi() )->get_jobs( $this->request( array( 'wait' => 25 ) ) );

		$this->assertSame( 204, $res->get_status() );
		$this->assertSame( 0, $this->db->selects );
		// Aufträge warten: Die Bridge soll im kurzen Takt weiterfragen.
		$this->assertSame( '1', $res->headers['X-LW16-Erwartet'] );

		$this->db->jobs = array();
		$res            = ( new BambuRestApi() )->get_jobs( $this->request( array() ) );
		$this->assertArrayNotHasKey( 'X-LW16-Erwartet', $res->headers );
	}

	/**
	 * Verwaiste Jobs werden höchstens einmal je Minute freigegeben.
	 *
	 * @dataProvider apis
	 * @param string $class Schnittstelle.
	 */
	public function test_freigabe_hoechstens_einmal_je_minute( $class ) {
		$api = new $class();

		$api->get_jobs( $this->request( array() ) );
		$api->get_jobs( $this->request( array() ) );
		$api->get_jobs( $this->request( array() ) );

		$this->assertSame( 1, $this->db->updates );

		// Sperre abgelaufen → nächster Lauf.
		$GLOBALS['lw16_test_transients'] = array();
		$api->get_jobs( $this->request( array() ) );
		$this->assertSame( 2, $this->db->updates );
	}

	/**
	 * Ein Client mit wait > 0 wird vermerkt, einer ohne nicht.
	 */
	public function test_alter_client_wird_vermerkt() {
		( new PrintQueueRestApi() )->get_jobs( $this->request( array( 'wait' => 0 ) ) );
		( new SlicingRestApi() )->get_jobs( $this->request( array() ) );
		$this->assertSame( array(), DevicePoll::legacy_clients() );

		( new PrintQueueRestApi() )->get_jobs( $this->request( array( 'wait' => 25 ) ) );
		$alt = DevicePoll::legacy_clients();

		$this->assertArrayHasKey( 'etikett|drucker_1', $alt );
		$this->assertSame( 25, $alt['etikett|drucker_1']['wait'] );
	}

	/**
	 * Vermerke älter als zwei Tage verfallen.
	 */
	public function test_vermerk_verfaellt() {
		$now = 1800000000;
		DevicePoll::note_wait( 'bambu', 'p1s', 30, $now );

		$this->assertCount( 1, DevicePoll::legacy_clients( $now + DAY_IN_SECONDS ) );
		$this->assertCount( 0, DevicePoll::legacy_clients( $now + 3 * DAY_IN_SECONDS ) );
	}

	/**
	 * Im Quelltext der drei Handler steht keine Warteschleife mehr.
	 */
	public function test_kein_usleep_in_den_handlern() {
		foreach ( array( 'PrintQueue/PrintQueueRestApi', 'Bambu/BambuRestApi', 'Nesting/SlicingRestApi' ) as $file ) {
			$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Modules/Betrieb/' . $file . '.php' );

			$this->assertStringNotContainsString( 'usleep(', $src, $file );
			$this->assertStringNotContainsString( 'set_time_limit(', $src, $file );
		}
	}
}
