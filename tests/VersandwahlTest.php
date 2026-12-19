<?php
/**
 * Etappe 1b: Versandwahl, Label-Wirkung, Abgleich-Antwort, Abnahme-Durchläufe.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\OrderFlow;
use Lindenweg16\Erp\Versandwahl;
use Lindenweg16\Modules\Betrieb\Dhl\DhlIdempotenz;
use Lindenweg16\Modules\Betrieb\Dhl\DhlRequest;
use Lindenweg16\Modules\Betrieb\Dhl\DhlResponse;
use PHPUnit\Framework\TestCase;

class VersandwahlTest extends TestCase {

	private $kartons = "Klein;200;150;80;60;400\nGross;400;300;200;180;3000\nMittel;300;200;120;100;1200\nkaputt;1;2";

	public function test_versandart_je_land() {
		$text = "at = v54epak\nCH=V53WPAK\nunsinn";
		$this->assertSame( 'V54EPAK', Versandwahl::versandart( 'at', $text ) );
		$this->assertSame( '', Versandwahl::versandart( 'DE', $text ), 'ohne Eintrag entscheidet DhlProduct' );
	}

	public function test_karton_nach_inhalt_und_gewicht() {
		$k = Versandwahl::kartons( $this->kartons );
		$this->assertCount( 3, $k, 'Zeile ohne alle Felder fällt weg' );
		$this->assertSame( 'Klein', Versandwahl::karton( $k, 300 )['name'] );
		$this->assertSame( 'Mittel', Versandwahl::karton( $k, 900 )['name'] );
		$this->assertSame( 'Gross', Versandwahl::karton( $k, 9000 )['name'], 'zu schwer: der größte' );
		$this->assertNull( Versandwahl::karton( array(), 100 ) );
		$this->assertSame( 160.0, Versandwahl::gewicht( 100, $k[0], 150 ) );
		$this->assertSame( 250.0, Versandwahl::gewicht( 100, null, 150 ) );
	}

	public function test_dhl_request_traegt_massen_nur_wenn_vollstaendig() {
		$mit = DhlRequest::build( array( 'weight_g' => 500, 'dim' => array( 'l' => 300, 'b' => 200, 'h' => 120 ) ) );
		$this->assertSame( 300, $mit['shipments'][0]['details']['dim']['length'] );
		$ohne = DhlRequest::build( array( 'weight_g' => 500, 'dim' => array( 'l' => 300 ) ) );
		$this->assertArrayNotHasKey( 'dim', $ohne['shipments'][0]['details'] );
	}

	public function test_label_wirkung() {
		$this->assertSame( '', Versandwahl::label_wirkung( array( 'ok' => true ) )['label_fehler'] );
		$this->assertSame( 'Adresse fehlt', Versandwahl::label_wirkung( array( 'ok' => false, 'status' => 'fehler', 'message' => 'Adresse fehlt' ) )['label_fehler'] );
		$this->assertNull( Versandwahl::label_wirkung( array( 'ok' => false, 'status' => 'unklar', 'message' => 'x' ) )['label_fehler'] );
		$this->assertNull( Versandwahl::label_wirkung( array( 'ok' => false, 'status' => 'gesperrt', 'message' => 'x' ) )['label_fehler'] );
	}

	public function test_abgleich_antwort_wird_vorsichtig_eingeordnet() {
		$this->assertSame( 'gefunden', DhlResponse::lookup( '{"items":[{"shipmentNo":"00340434"}]}', 200 )['status'] );
		$this->assertSame( 'keine', DhlResponse::lookup( '{"items":[]}', 200 )['status'] );
		$this->assertSame( 'unbekannt', DhlResponse::lookup( '{"items":[]}', 404 )['status'], '404 kann „Filter unbekannt“ heißen' );
		$this->assertSame( 'unbekannt', DhlResponse::lookup( 'kein json', 200 )['status'] );
		$this->assertSame( 'unbekannt', DhlResponse::lookup( '{"items":[{"x":1}]}', 200 )['status'] );
	}

	private function f( array $over ) {
		return $over + array( 'status' => 'kommissioniert', 'picked' => true, 'reserved' => true );
	}

	/**
	 * Einzelteil, Set und Konfigurator laufen dieselbe Kette; der Konfigurator
	 * hängt die Montage davor. Ein Label allein schließt nichts ab.
	 */
	public function test_abnahme_durchlauf_bis_versendet() {
		foreach ( array( 'einzelteil' => false, 'set' => false, 'konfigurator' => true ) as $name => $montage ) {
			$pre = array( 'braucht_montage' => $montage );

			if ( $montage ) {
				$this->assertSame( OrderFlow::MONTAGE, OrderFlow::state( $this->f( $pre ) ), $name );
				$pre['montage_done'] = true;
			}

			$this->assertSame( OrderFlow::VERSANDBEREIT, OrderFlow::state( $this->f( $pre ) ), $name );
			$this->assertSame( OrderFlow::LABEL_FEHLER, OrderFlow::state( $this->f( $pre + array( 'label' => 'fehler' ) ) ), $name );
			$this->assertSame( OrderFlow::LABEL_UNKLAR, OrderFlow::state( $this->f( $pre + array( 'label' => 'unklar' ) ) ), $name );
			$this->assertSame( OrderFlow::WARTET_UEBERGABE, OrderFlow::state( $this->f( $pre + array( 'label' => 'erzeugt' ) ) ), $name . ': Label ohne „versendet“' );
			$this->assertSame( OrderFlow::VERSENDET, OrderFlow::state( $this->f( array( 'status' => 'completed' ) ) ), $name );
		}
	}

	public function test_doppelklick_und_timeout_beim_label() {
		$store = new DhlIdempotenzFakeStore();
		$calls = 0;
		$tout  = static function () use ( &$calls ) {
			++$calls;
			return array( 'ok' => false, 'http' => 0, 'messages' => array() );
		};

		$this->assertSame( DhlIdempotenz::UNKLAR, DhlIdempotenz::run( $store, 5, $tout )['status'] );
		$this->assertSame( DhlIdempotenz::GESPERRT, DhlIdempotenz::run( $store, 5, $tout )['status'], 'zweiter Klick' );
		$this->assertSame( 1, $calls, 'nur ein Aufruf bei der DHL' );
	}
}
