<?php
/**
 * Tests des Moduls Lager-Hub (Schnittstelle docs/lager-api.md, API 1.0).
 *
 * Geprüft: Set-Auflösung inkl. Verschachtelung, Idempotenz von sync, keine
 * Bestandsänderung bei „kommission“, ETag/304 ohne Datenaufbau,
 * Versionskonflikt 409, dazu die reinen Regeln.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\Variants;
use Lindenweg16\Modules\Lager\Einstellungen;
use Lindenweg16\Modules\Lager\Etiketten;
use Lindenweg16\Modules\Lager\LagerModule;
use Lindenweg16\Modules\Lager\Regeln;
use Lindenweg16\Modules\Lager\RestApi;
use Lindenweg16\Modules\Lager\Sync;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { // phpcs:ignore
		$GLOBALS['lw16_test_filters'][ $hook ][] = $cb;
		return true;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $cb, $prio = 10, $args = 1 ) { // phpcs:ignore
		return add_filter( $hook, $cb, $prio, $args );
	}
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) { // phpcs:ignore
		$GLOBALS['lw16_test_actions'][] = $hook;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { // phpcs:ignore
		return 7;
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
if ( ! defined( 'LW16_CAPABILITY' ) ) {
	define( 'LW16_CAPABILITY', 'manage_lw16' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * Datenbank im Speicher: versteht genau die Anweisungen von Sync, dem
 * ETag-Stand und dem Lesen einer Pickliste. Protokolliert jede Anweisung.
 */
class LagerHubFakeWpdb {

	public $prefix     = 'wp_';
	public $insert_id  = 0;
	public $last_error = '';
	public $log        = array();
	public $uuids      = array();
	public $artikel    = array( 812 => true, 830 => true );
	public $stand      = array( 'm' => '2026-12-01 10:00:00', 'n' => 5 );
	public $liste      = null;

	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[sdf]/',
			function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ];
				if ( '%d' === $m[0] ) {
					return (string) (int) $v;
				}
				if ( '%f' === $m[0] ) {
					return (string) (float) $v;
				}
				return "'" . addslashes( (string) $v ) . "'";
			},
			$sql
		);
	}

	public function get_charset_collate() {
		return '';
	}

	public function query( $sql ) {
		$this->log[] = $sql;
		if ( 0 === strpos( $sql, 'INSERT INTO wp_lw16_lager_buchung' ) ) {
			preg_match_all( "/\\('([0-9a-f-]{36})'/", $sql, $m );
			foreach ( $m[1] as $u ) {
				$this->uuids[ $u ] = true;
			}
			return count( $m[1] );
		}
		return true;
	}

	public function get_var( $sql ) {
		$this->log[] = $sql;
		if ( false !== strpos( $sql, 'GET_LOCK' ) || false !== strpos( $sql, 'RELEASE_LOCK' ) ) {
			return '1';
		}
		return null;
	}

	public function get_col( $sql ) {
		$this->log[] = $sql;
		preg_match( '/IN \((.*)\)/', $sql, $m );
		$werte = isset( $m[1] ) ? array_map(
			function ( $v ) {
				return trim( $v, " '" );
			},
			explode( ',', $m[1] )
		) : array();

		if ( false !== strpos( $sql, 'SELECT id FROM wp_lw16_articles' ) ) {
			return array_values( array_filter( $werte, function ( $id ) {
				return isset( $this->artikel[ (int) $id ] );
			} ) );
		}
		if ( false !== strpos( $sql, 'SELECT uuid FROM wp_lw16_lager_buchung' ) ) {
			return array_values( array_filter( $werte, function ( $u ) {
				return isset( $this->uuids[ $u ] );
			} ) );
		}
		return array();
	}

	public function get_row( $sql, $output = null ) {
		$this->log[] = $sql;
		if ( false !== strpos( $sql, 'MAX(' ) ) {
			return $this->stand;
		}
		if ( false !== strpos( $sql, 'FROM wp_lw16_picklists WHERE id' ) ) {
			return $this->liste;
		}
		return null;
	}

	public function get_results( $sql, $output = null ) {
		$this->log[] = $sql;
		return array();
	}

	public function insert( $table, $data ) {
		$this->log[] = 'INSERT ' . $table;
		return 1;
	}
}

/**
 * Tests.
 */
class LagerHubTest extends TestCase {

	/**
	 * @var LagerHubFakeWpdb
	 */
	protected $db;

	protected function setUp(): void {
		$this->db                               = new LagerHubFakeWpdb();
		$GLOBALS['wpdb']                        = $this->db;
		$GLOBALS['lw16_test_options']['lw16_lager'] = array(
			'aktiv'         => true,
			'hub_url'       => 'http://lager.local',
			'ausloeser'     => array( 'processing' ),
			'typen'         => array( 'fertig', 'halbzeug' ),
			'bestand_arten' => array( 'zugang', 'entnahme', 'inventur', 'korrektur' ),
		);
		$GLOBALS['lw16_test_caps']    = array( 'lw16_lager_sync' );
		$GLOBALS['lw16_test_actions'] = array();
		Einstellungen::reset();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['lw16_test_options']['lw16_lager'], $GLOBALS['lw16_test_caps'] );
		Einstellungen::reset();
	}

	/* ------------------------------------------------------------------
	 * Set-Auflösung
	 * ---------------------------------------------------------------- */

	/**
	 * Wie BetriebVariantsTest, dazu ein Set DOPPEL (30, Produkt 490), das
	 * das Set GARAGE (23) enthält – ein Set im Set.
	 *
	 * @return array
	 */
	protected function ctx() {
		$a = function ( $id, $sku, $name, $wc, $variant, $sellable, $sourcing ) {
			return array( 'id' => $id, 'sku' => $sku, 'name' => $name, 'wc_product_id' => $wc, 'wc_variant' => $variant, 'status' => 'aktiv', 'sellable' => $sellable, 'sourcing_type' => $sourcing );
		};
		$articles = array(
			1  => $a( 1, 'M-BHR', 'Brillenhalter', 97, '', 1, 'druck' ),
			3  => $a( 3, 'M-BSM-FICHTE', 'Basismodul Fichte', 481, 'pa_holz=fichte', 1, 'montage' ),
			12 => $a( 12, 'M-BSM-WALNUSS', 'Basismodul Walnuss', 481, 'pa_holz=walnuss', 1, 'montage' ),
			10 => $a( 10, 'M-SHR-SPD', 'Schuhhalter SPD', 95, 'pa_schuhsystem=spd', 1, 'montage' ),
			11 => $a( 11, 'M-SHR-SPDSL', 'Schuhhalter SPD-SL', 95, 'pa_schuhsystem=spd-sl', 1, 'montage' ),
			23 => $a( 23, 'S-GARAGE', 'GARAGE', 485, '', 1, 'zukauf' ),
			27 => $a( 27, 'HZ-SHR-SPD', 'Schuhhalter-Grundkörper', null, '', 0, 'druck' ),
			30 => $a( 30, 'S-DOPPEL', 'DOPPEL', 490, '', 1, 'zukauf' ),
		);
		$bom = array(
			23 => array(
				array( 'child_type' => 'artikel', 'child_id' => 3, 'qty' => 1 ),
				array( 'child_type' => 'artikel', 'child_id' => 10, 'qty' => 1 ),
				array( 'child_type' => 'artikel', 'child_id' => 1, 'qty' => 2 ),
				array( 'child_type' => 'komponente', 'child_id' => 7, 'qty' => 1 ),
			),
			10 => array( array( 'child_type' => 'artikel', 'child_id' => 27, 'qty' => 1 ) ),
			30 => array(
				array( 'child_type' => 'artikel', 'child_id' => 23, 'qty' => 1 ),
				array( 'child_type' => 'artikel', 'child_id' => 10, 'qty' => 1 ),
				array( 'child_type' => 'artikel', 'child_id' => 1, 'qty' => 1 ),
			),
		);

		return Variants::context( $articles, $bom );
	}

	/**
	 * Positionen einer Bestellung wie Picklisten::berechnen, ohne WooCommerce.
	 *
	 * @param array $posten [[produkt, menge], …].
	 * @param array $ctx    Kontext.
	 * @return array
	 */
	protected function positionen( array $posten, array $ctx ) {
		$zeilen = array();
		foreach ( $posten as $p ) {
			$erste  = Variants::lines( $p[0], array(), 'anthrazit', 'test', $p[1], $ctx );
			$zeilen = array_merge( $zeilen, Regeln::aufloesen( $erste, $ctx, 5021 ) );
		}
		$out = array();
		foreach ( Regeln::zusammenfassen( $zeilen, $ctx, array( 'fertig', 'halbzeug' ) ) as $r ) {
			$out[ $ctx['articles'][ $r['article_id'] ]['sku'] ] = $r;
		}
		return $out;
	}

	public function test_set_wird_in_einzelartikel_aufgeloest_und_zusammengefasst() {
		// 1 × Set GARAGE und 1 × Brillenhalter einzeln.
		$pos = $this->positionen( array( array( 485, 1 ), array( 97, 1 ) ), $this->ctx() );

		$this->assertSame( array( 'M-BHR', 'M-BSM-FICHTE', 'M-SHR-SPD' ), array_keys( $pos ) );
		$this->assertSame( 3.0, $pos['M-BHR']['qty_required'] );
		$this->assertSame(
			array(
				array( 'order_id' => 5021, 'menge' => 2.0, 'aus' => 'Set GARAGE' ),
				array( 'order_id' => 5021, 'menge' => 1.0, 'aus' => 'einzeln' ),
			),
			$pos['M-BHR']['herkunft']
		);
		$this->assertSame( '2 × aus Set GARAGE, 1 × einzeln', Regeln::herkunft_text( $pos['M-BHR']['herkunft'] ) );
		$this->assertSame( 'anthrazit', $pos['M-BSM-FICHTE']['color'] );
	}

	public function test_set_im_set_wird_rekursiv_aufgeloest() {
		// DOPPEL = GARAGE (BSM, SHR, 2 × BHR) + SHR + BHR.
		$pos = $this->positionen( array( array( 490, 1 ) ), $this->ctx() );

		$this->assertArrayNotHasKey( 'S-GARAGE', $pos, 'Das innere Set ist kein Lagerartikel' );
		$this->assertSame( 1.0, $pos['M-BSM-FICHTE']['qty_required'] );
		$this->assertSame( 2.0, $pos['M-SHR-SPD']['qty_required'] );
		$this->assertSame( 3.0, $pos['M-BHR']['qty_required'] );
		// Herkunft bleibt das äußere Set: das hat der Kunde bestellt.
		$this->assertSame( '3 × aus Set DOPPEL', Regeln::herkunft_text( $pos['M-BHR']['herkunft'] ) );
	}

	public function test_zyklus_in_sets_bricht_ab() {
		$ctx               = $this->ctx();
		$ctx['bom'][23][]  = array( 'child_type' => 'artikel', 'child_id' => 30, 'qty' => 1 );

		$this->expectException( RuntimeException::class );
		Regeln::aufloesen( Variants::lines( 490, array(), '', 'test', 1, $ctx ), $ctx, 1 );
	}

	public function test_nicht_lagergefuehrte_typen_fallen_weg() {
		$ctx    = $this->ctx();
		$zeilen = Regeln::aufloesen( Variants::lines( 485, array(), '', 'test', 1, $ctx ), $ctx, 1 );
		$nur    = Regeln::zusammenfassen( $zeilen, $ctx, array( 'halbzeug' ) );

		$this->assertSame( array(), $nur, 'Module sind verkaufbar = fertig, also nicht dabei' );
	}

	public function test_typ_set_fertig_halbzeug() {
		$ctx = $this->ctx();
		$this->assertSame( 'set', Regeln::typ( $ctx['articles'][23], true ) );
		$this->assertSame( 'fertig', Regeln::typ( $ctx['articles'][10], true ), 'Montiert = eigener Bestand, kein Set' );
		$this->assertSame( 'halbzeug', Regeln::typ( $ctx['articles'][27], false ) );
		$this->assertFalse( Regeln::lagergefuehrt( $ctx['articles'][23], array( 'fertig', 'halbzeug' ), true ) );
	}

	/* ------------------------------------------------------------------
	 * Sync: Idempotenz und Bestand
	 * ---------------------------------------------------------------- */

	protected function buchung( $uuid, $art, $menge, $order = null ) {
		return array(
			'uuid'         => $uuid,
			'zeit'         => '2026-12-01T13:07:41Z',
			'artikel_id'   => 812,
			'menge_delta'  => $menge,
			'art'          => $art,
			'behaelter_id' => 'L16-B-000123',
			'pickliste_id' => $order ? 123 : null,
			'order_id'     => $order,
			'quelle'       => 'station',
		);
	}

	public function test_sync_ist_idempotent() {
		$body = array(
			'buchungen' => array(
				$this->buchung( '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33', 'kommission', -2, 5021 ),
				$this->buchung( '0b7d5f2e-1c3a-4e9b-8f6d-2a4c6e8b0d1f', 'kommission', -1, 5021 ),
			),
		);

		$erst = Sync::verarbeiten( $body );
		$this->assertSame( array( '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33', '0b7d5f2e-1c3a-4e9b-8f6d-2a4c6e8b0d1f' ), $erst['ok'] );
		$this->assertSame( array(), $erst['doppelt'] );

		$inserts    = count( preg_grep( '/^INSERT INTO wp_lw16_lager_buchung/', $this->db->log ) );
		$this->db->log = array();

		$zweit = Sync::verarbeiten( $body );
		$this->assertSame( array(), $zweit['ok'] );
		$this->assertEqualsCanonicalizing( array( '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33', '0b7d5f2e-1c3a-4e9b-8f6d-2a4c6e8b0d1f' ), $zweit['doppelt'] );
		$this->assertSame( 1, $inserts );
		$this->assertSame( array(), preg_grep( '/^INSERT INTO wp_lw16_lager_buchung/', $this->db->log ), 'Zweiter Sync schreibt nichts' );
		$this->assertArrayHasKey( 'stand', $zweit );
	}

	public function test_doppelte_uuid_im_selben_buendel_zaehlt_einmal() {
		$u = '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33';
		$r = Sync::verarbeiten( array( 'buchungen' => array( $this->buchung( $u, 'kommission', -1, 5021 ), $this->buchung( $u, 'kommission', -1, 5021 ) ) ) );

		$this->assertSame( array( $u ), $r['ok'] );
		$this->assertSame( array( $u ), $r['doppelt'] );
	}

	public function test_kommission_aendert_keinen_bestand() {
		$r = Sync::verarbeiten( array( 'buchungen' => array( $this->buchung( '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33', 'kommission', -2, 5021 ) ) ) );

		$this->assertCount( 1, $r['ok'] );
		foreach ( $this->db->log as $sql ) {
			$this->assertStringNotContainsString( 'stock_movements', $sql, 'Kein Eintrag im Bewegungskonto' );
			$this->assertStringNotContainsString( 'stock_balance', $sql );
		}
		$this->assertNotContains( 'lw16_betrieb_stock_booked', $GLOBALS['lw16_test_actions'], 'Shop-Bestand wird nicht angestoßen' );
	}

	public function test_bestandsregeln() {
		$arten = array( 'zugang', 'entnahme', 'inventur', 'korrektur' );
		$b     = function ( $art, $menge, $order = null, $farbe = '' ) {
			return array( 'uuid' => uniqid(), 'artikel_id' => 812, 'farbe' => $farbe, 'art' => Regeln::art( $art ), 'menge_delta' => $menge, 'order_id' => $order );
		};

		$this->assertFalse( Regeln::aendert_bestand( $b( 'kommission', -2, 5021 ), $arten ) );
		$this->assertFalse( Regeln::aendert_bestand( $b( 'pick', -2, 5021 ), $arten ), 'pick ist Alias für kommission' );
		$this->assertFalse( Regeln::aendert_bestand( $b( 'entnahme', -1, 5021 ), $arten ), 'Mit Bestellung bucht das ERP selbst' );
		$this->assertTrue( Regeln::aendert_bestand( $b( 'zugang', 150 ), $arten ) );
		$this->assertFalse( Regeln::aendert_bestand( $b( 'zugang', 150 ), array( 'inventur' ) ), 'Abgewählte Art bucht nicht' );

		// Einmal je Artikel und Farbe, Summe der Deltas.
		$m = Regeln::bewegungen( array( $b( 'zugang', 10 ), $b( 'inventur', -3 ), $b( 'kommission', -2, 5021 ), $b( 'korrektur', 1, null, 'weiss' ) ), $arten );
		$this->assertSame( 7.0, $m['812|']['qty'] );
		$this->assertSame( array( 'zugang', 'inventur' ), $m['812|']['arten'] );
		$this->assertSame( 1.0, $m['812|weiss']['qty'] );
		$this->assertCount( 2, $m );
	}

	public function test_buchung_pruefen() {
		$ok = Regeln::buchung_pruefen( $this->buchung( '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33', 'kommission', -2, 5021 ), array( 812 => true ) );
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( '2026-12-01 13:07:41', $ok['buchung']['zeit'] );
		$this->assertSame( 'station', $ok['buchung']['quelle'] );

		$ohne_order = Regeln::buchung_pruefen( $this->buchung( '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33', 'kommission', -2 ), array( 812 => true ) );
		$this->assertSame( 'lager_ungueltig', $ohne_order['code'] );

		$unbekannt = Regeln::buchung_pruefen( $this->buchung( '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33', 'zugang', 1 ), array() );
		$this->assertSame( 'lager_nicht_gefunden', $unbekannt['code'] );
		$this->assertSame( 'Artikel 812 unbekannt', $unbekannt['message'] );

		$bruch = Regeln::buchung_pruefen( $this->buchung( '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33', 'zugang', 1.5 ), array( 812 => true ) );
		$this->assertSame( 'lager_ungueltig', $bruch['code'], 'Mengen sind Stück' );

		$this->assertFalse( Regeln::buchung_pruefen( array( 'uuid' => 'x' ), array() )['ok'] );
	}

	public function test_fehlerhafte_buchungen_landen_in_fehler_der_rest_wird_gebucht() {
		$r = Sync::verarbeiten(
			array(
				'buchungen' => array(
					$this->buchung( '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33', 'kommission', -2, 5021 ),
					array_merge( $this->buchung( '0b7d5f2e-1c3a-4e9b-8f6d-2a4c6e8b0d1f', 'kommission', -1, 5021 ), array( 'artikel_id' => 999 ) ),
				),
			)
		);

		$this->assertSame( array( '6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33' ), $r['ok'] );
		$this->assertSame( array( array( 'uuid' => '0b7d5f2e-1c3a-4e9b-8f6d-2a4c6e8b0d1f', 'code' => 'lager_nicht_gefunden', 'message' => 'Artikel 999 unbekannt' ) ), $r['fehler'] );
	}

	public function test_zu_grosses_buendel() {
		$this->assertSame( array( 'buchungen' ), Regeln::zu_gross( array( 'buchungen' => array_fill( 0, 201, array() ) ) ) );
		$this->assertSame( array(), Regeln::zu_gross( array( 'buchungen' => array_fill( 0, 200, array() ), 'picklisten' => array_fill( 0, 20, array() ) ) ) );

		$res = RestApi::sync( new WP_REST_Request( array( 'picklisten' => array_fill( 0, 21, array() ) ) ) );
		$this->assertSame( 413, $res->get_status() );
		$this->assertSame( 'lager_zu_gross', $res->get_data()['code'] );
	}

	/* ------------------------------------------------------------------
	 * ETag / 304
	 * ---------------------------------------------------------------- */

	public function test_etag_304_ohne_datenaufbau() {
		$etag = Regeln::etag( array( 'artikel', array( 'max' => '2026-12-01 10:00:00', 'n' => 5 ), null, 0, 500, array( 'fertig', 'halbzeug' ) ) );

		$res = RestApi::artikel( new WP_REST_Request( array(), array( 'if_none_match' => $etag ) ) );

		$this->assertSame( 304, $res->get_status() );
		$this->assertNull( $res->get_data() );
		$this->assertSame( $etag, $res->headers['ETag'] );
		$this->assertCount( 1, $this->db->log, 'Genau eine Abfrage: der Stand' );
		$this->assertStringContainsString( 'MAX(geaendert)', $this->db->log[0] );
		$this->assertArrayHasKey( 'Server-Timing', $res->headers );
	}

	public function test_etag_aendert_sich_mit_stand_und_parametern() {
		$a = Regeln::etag( array( 'artikel', array( 'max' => '2026-12-01 10:00:00', 'n' => 5 ), null ) );
		$b = Regeln::etag( array( 'artikel', array( 'max' => '2026-12-01 10:00:01', 'n' => 5 ), null ) );
		$c = Regeln::etag( array( 'artikel', array( 'max' => '2026-12-01 10:00:00', 'n' => 6 ), null ) );
		$d = Regeln::etag( array( 'artikel', array( 'max' => '2026-12-01 10:00:00', 'n' => 5 ), '2026-11-01 00:00:00' ) );

		$this->assertCount( 4, array_unique( array( $a, $b, $c, $d ) ) );
		$this->assertTrue( Regeln::etag_passt( 'W/' . $a, $a ) );
		$this->assertTrue( Regeln::etag_passt( '"x", ' . $a, $a ) );
		$this->assertFalse( Regeln::etag_passt( '', $a ) );
		$this->assertFalse( Regeln::etag_passt( $b, $a ) );
	}

	/* ------------------------------------------------------------------
	 * Versionskonflikt und Status
	 * ---------------------------------------------------------------- */

	protected function liste( $status, $version ) {
		return array( 'id' => 123, 'code' => 'PL261201-01', 'typ' => 'auftrag', 'status' => $status, 'version' => $version, 'started_at' => null, 'updated_at' => '2026-12-01 12:58:10', 'created_at' => '2026-12-01 12:58:10', 'wc_order_id' => 5021, 'flag' => null );
	}

	public function test_falsche_version_ergibt_409() {
		$this->db->liste = $this->liste( 'offen', 4 );

		$res = RestApi::pickliste_status( new WP_REST_Request( array( 'id' => 123, 'status' => 'in_arbeit', 'version' => 3 ) ) );

		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'lager_version_konflikt', $res->get_data()['code'] );
		$this->assertSame( 'Pickliste 123 hat Version 4, gesendet wurde 3.', $res->get_data()['message'] );
		$this->assertSame( 409, $res->get_data()['data']['status'] );
		$this->assertSame( array(), preg_grep( '/^UPDATE/', $this->db->log ), 'Nichts geändert' );
	}

	public function test_stornierte_liste_ergibt_409_mit_status_storniert() {
		$this->db->liste = $this->liste( 'storniert', 2 );

		$res = RestApi::pickliste_status( new WP_REST_Request( array( 'id' => 123, 'status' => 'in_arbeit', 'version' => 2 ) ) );

		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'storniert', $res->get_data()['data']['status'] );
	}

	public function test_status_endpunkt_erlaubt_nur_start_und_abbruch() {
		$this->db->liste = $this->liste( 'offen', 1 );

		$res = RestApi::pickliste_status( new WP_REST_Request( array( 'id' => 123, 'status' => 'fertig', 'version' => 1 ) ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( array( 'status' ), $res->get_data()['data']['felder'] );
	}

	public function test_uebergaenge_und_reaktionen() {
		$this->assertTrue( Regeln::uebergang_erlaubt( 'offen', 'in_arbeit' ) );
		$this->assertTrue( Regeln::uebergang_erlaubt( 'in_arbeit', 'offen' ) );
		$this->assertTrue( Regeln::uebergang_erlaubt( 'in_arbeit', 'fertig' ) );
		$this->assertTrue( Regeln::uebergang_erlaubt( 'in_arbeit', 'in_arbeit' ), 'Wiederholung nach Timeout' );
		$this->assertFalse( Regeln::uebergang_erlaubt( 'fertig', 'in_arbeit' ) );
		$this->assertFalse( Regeln::uebergang_erlaubt( 'storniert', 'offen' ) );

		$this->assertSame( 'neu_berechnen', Regeln::reaktion( 'offen', 'geaendert' ) );
		$this->assertSame( 'stornieren', Regeln::reaktion( 'offen', 'storniert' ) );
		$this->assertSame( 'markieren', Regeln::reaktion( 'in_arbeit', 'geaendert' ), 'In Arbeit nie still ändern' );
		$this->assertSame( 'stornieren_markieren', Regeln::reaktion( 'in_arbeit', 'storniert' ) );
		$this->assertSame( 'nichts', Regeln::reaktion( 'fertig', 'storniert' ) );

		$this->assertSame( 'fertig', Regeln::status_api( 'erledigt' ) );
		$this->assertSame( 'erledigt', Regeln::status_intern( 'fertig' ) );
		$this->assertSame( array( 'offen', 'in_arbeit' ), Regeln::status_filter( '' ) );
		$this->assertSame( array( 'erledigt', 'storniert' ), Regeln::status_filter( 'fertig,storniert,quatsch' ) );

		$this->assertTrue( Regeln::fehlmenge_belegt( array( 9001 => 1, 9004 => 2 ), array( 9001 => 1, 9004 => 1 ) ) );
		$this->assertFalse( Regeln::fehlmenge_belegt( array( 9001 => 1 ), array( 9001 => 1 ) ) );
	}

	/* ------------------------------------------------------------------
	 * Sonstiges
	 * ---------------------------------------------------------------- */

	public function test_ort_text() {
		$this->assertSame(
			'A3 · 420 mm, Karton L16-B-000123 (4); A5 · 110 mm, L16-B-000131 (7)',
			Regeln::ort_text(
				Regeln::orte_bereinigen(
					array(
						array( 'behaelter_id' => 'L16-B-000123', 'boden' => 'A3', 'start_mm' => 420, 'menge' => 4, 'behaelter_art' => 'Karton' ),
						array( 'behaelter_id' => 'L16-B-000131', 'boden' => 'A5', 'start_mm' => 110, 'menge' => 7, 'boese' => '<script>' ),
					)
				)
			)
		);
	}

	public function test_zeiten() {
		$this->assertSame( '2026-12-01 12:05:22', Regeln::iso_zu_mysql( '2026-12-01T13:05:22+01:00' ) );
		$this->assertSame( '2026-12-01 13:05:22', Regeln::iso_zu_mysql( '2026-12-01T13:05:22Z' ) );
		$this->assertNull( Regeln::iso_zu_mysql( 'gestern' ) );
		$this->assertSame( '2026-12-01T13:05:22Z', Regeln::mysql_zu_iso( '2026-12-01 13:05:22' ) );
		$this->assertSame( 500, Regeln::limit( 9999 ) );
		$this->assertSame( 1, Regeln::limit( 0 ) );
	}

	public function test_nur_lager_rest_laedt_das_modul() {
		$this->assertTrue( LagerModule::ist_lager_rest( '/wp-json/lw16/v1/lager/status', '' ) );
		$this->assertTrue( LagerModule::ist_lager_rest( '/?rest_route=/lw16/v1/lager/sync', '' ) );
		$this->assertTrue( LagerModule::ist_lager_rest( '/index.php', '/lw16/v1/lager/artikel' ) );
		$this->assertFalse( LagerModule::ist_lager_rest( '/wp-json/wc/store/v1/cart', '' ) );
		$this->assertFalse( LagerModule::ist_lager_rest( '/wp-json/lw16/v1/erp/lager', '' ) );
		$this->assertFalse( LagerModule::ist_lager_rest( '/produkt/garage/', '' ) );
	}

	public function test_einstellungen_bereinigen() {
		$e = Einstellungen::clean( array( 'hub_url' => 'javascript:alert(1)', 'ausloeser' => array( 'wc-processing', 'erfunden' ), 'typen' => array( 'fertig', 'quatsch' ), 'bestand_arten' => array( 'kommission', 'inventur' ) ), array( 'processing', 'completed' ) );

		$this->assertSame( 'http://lager.local', $e['hub_url'] );
		$this->assertSame( array( 'processing' ), $e['ausloeser'] );
		$this->assertSame( array( 'fertig' ), $e['typen'] );
		$this->assertSame( array( 'inventur' ), $e['bestand_arten'], 'kommission kann nie Bestand buchen' );
		$this->assertFalse( $e['aktiv'] );
	}

	public function test_etiketten_pruefen_und_lage() {
		$this->assertSame( 'zu_viele', Etiketten::pruefen( array_fill( 0, 51, array( 'behaelter_id' => 'L16-B-1' ) ) )['grund'] );
		$this->assertSame( 'behaelter_id_ungueltig', Etiketten::pruefen( array( array( 'artikel_sku' => 'MFA' ) ) )['grund'] );
		$ok = Etiketten::pruefen( array( array( 'behaelter_id' => 'L16-B-000123', 'artikel_sku' => 'MFA', 'artikel_name' => 'Multifunktionsablage' ) ) );
		$this->assertTrue( $ok['ok'] );

		// 22 mm Code, mittig auf 29 mm, Ruhezone ≥ 2 mm plus Rand des Druckkopfs.
		$lage = Etiketten::qr_lage( 25 );
		$this->assertSame( 3.5, $lage['y'] );
		$this->assertGreaterThanOrEqual( 2.0 + 1.5, $lage['x'] );
		$this->assertEqualsWithDelta( 22.0, $lage['module'] * 25, 0.0001 );
	}
}
