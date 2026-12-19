<?php
/**
 * Schutz gegen doppelte DHL-Sendungen: Doppelklick, Timeout, Ablehnung.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Betrieb\Dhl\DhlIdempotenz;

/**
 * Speicher im Arbeitsspeicher mit eindeutigem Schlüssel wie der Index.
 */
class DhlIdempotenzFakeStore {
	public $rows = array();
	private $next = 1;

	public function blockiert( $order_id ) {
		foreach ( $this->rows as $row ) {
			if ( (int) $row['order_id'] === (int) $order_id && in_array( $row['status'], array( 'angefragt', 'unklar' ), true ) ) {
				return $row;
			}
		}
		return null;
	}

	public function reservieren( $order_id ) {
		$n = 1;
		foreach ( $this->rows as $row ) {
			if ( (int) $row['order_id'] === (int) $order_id ) {
				++$n;
			}
		}
		$key = DhlIdempotenz::key( $order_id, $n );
		foreach ( $this->rows as $row ) {
			if ( $row['ref_key'] === $key ) {
				return null;
			}
		}
		$id              = $this->next++;
		$this->rows[ $id ] = array( 'id' => $id, 'order_id' => $order_id, 'status' => 'angefragt', 'ref_key' => $key );
		return array( 'id' => $id, 'key' => $key );
	}

	public function freigeben( $id ) {
		unset( $this->rows[ $id ] );
	}

	public function unklar( $id, $info = '' ) {
		$this->rows[ $id ]['status'] = 'unklar';
	}
}

class DhlIdempotenzTest extends TestCase {

	public function test_schluessel_ist_auftrag_und_paketnummer() {
		$this->assertSame( '123-1', DhlIdempotenz::key( 123, 1 ) );
		$this->assertSame( '123-2', DhlIdempotenz::key( 123, 2 ) );
	}

	public function test_antworten_werden_eingeordnet() {
		$this->assertSame( 'erzeugt', DhlIdempotenz::classify( array( 'ok' => true, 'http' => 200 ) ) );
		$this->assertSame( 'fehler', DhlIdempotenz::classify( array( 'ok' => false, 'http' => 400, 'messages' => array( 'PLZ ungültig' ) ) ) );
		$this->assertSame( 'unklar', DhlIdempotenz::classify( array( 'ok' => false, 'http' => 0, 'messages' => array( 'timeout' ) ) ) );
		$this->assertSame( 'unklar', DhlIdempotenz::classify( array( 'ok' => false, 'http' => 502, 'messages' => array( 'Bad Gateway' ) ) ) );
		$this->assertSame( 'unklar', DhlIdempotenz::classify( array( 'ok' => false, 'http' => 200, 'messages' => array() ) ) );
		$this->assertSame( 'unklar', DhlIdempotenz::classify( null ) );
	}

	public function test_doppelklick_zweiter_aufruf_geht_nicht_zur_dhl() {
		$store = new DhlIdempotenzFakeStore();
		$calls = 0;

		// Der erste Aufruf ist noch „unterwegs“, wenn der zweite kommt.
		$second = null;
		$first  = DhlIdempotenz::run(
			$store,
			7,
			function ( $key ) use ( $store, &$calls, &$second ) {
				++$calls;
				$second = DhlIdempotenz::run( $store, 7, function () use ( &$calls ) { ++$calls; return array( 'ok' => true ); } );
				return array( 'ok' => true, 'http' => 200, 'shipment_no' => '1' );
			}
		);

		$this->assertSame( 'erzeugt', $first['status'] );
		$this->assertSame( 'gesperrt', $second['status'] );
		$this->assertSame( 1, $calls );
	}

	public function test_referenz_ist_der_schluessel() {
		$store = new DhlIdempotenzFakeStore();
		$ref   = '';
		DhlIdempotenz::run( $store, 9, function ( $key ) use ( &$ref ) { $ref = $key; return array( 'ok' => true ); } );
		$this->assertSame( '9-1', $ref );
	}

	public function test_timeout_sperrt_neues_label() {
		$store = new DhlIdempotenzFakeStore();
		$t     = DhlIdempotenz::run( $store, 5, function () { return array( 'ok' => false, 'http' => 0, 'messages' => array( 'cURL error 28' ) ); } );
		$this->assertSame( 'unklar', $t['status'] );

		$calls = 0;
		$again = DhlIdempotenz::run( $store, 5, function () use ( &$calls ) { ++$calls; return array( 'ok' => true ); } );
		$this->assertSame( 'gesperrt', $again['status'] );
		$this->assertSame( 0, $calls );
	}

	public function test_ausnahme_beim_aufruf_wird_unklar() {
		$store = new DhlIdempotenzFakeStore();
		$r     = DhlIdempotenz::run( $store, 5, function () { throw new \RuntimeException( 'boom' ); } );
		$this->assertSame( 'unklar', $r['status'] );
		$this->assertNotNull( $store->blockiert( 5 ) );
	}

	public function test_klare_ablehnung_gibt_die_zeile_frei() {
		$store = new DhlIdempotenzFakeStore();
		$r     = DhlIdempotenz::run( $store, 5, function () { return array( 'ok' => false, 'http' => 400, 'messages' => array( 'PLZ ungültig' ) ); } );
		$this->assertSame( 'fehler', $r['status'] );
		$this->assertNull( $store->blockiert( 5 ) );
		$this->assertCount( 0, $store->rows );

		$ok = DhlIdempotenz::run( $store, 5, function () { return array( 'ok' => true ); } );
		$this->assertSame( 'erzeugt', $ok['status'] );
		$this->assertSame( '5-1', $ok['key'] );
	}
}
