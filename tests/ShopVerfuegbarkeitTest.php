<?php
/**
 * Testkauf-Befunde: Lieferzeit bei Nachbestellung, Gutschein nur mit Wert.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Betrieb\ForecastHooks;
use Lindenweg16\Modules\Betrieb\Promise;
use Lindenweg16\Modules\Gutschein\WertPflicht;

/**
 * Reine Regeln hinter Lagertext, Warenkorb-Lieferzeit und Gutschein-Sperre.
 */
class ShopVerfuegbarkeitTest extends TestCase {

	/**
	 * Nachbestellbare Ware heißt „Wird für dich gefertigt“ und nennt immer eine Lieferzeit.
	 */
	public function test_nachbestellbar_nennt_immer_lieferzeit() {
		$this->assertSame( 'Wird für dich gefertigt – Versand in ca. 7 Tagen', Promise::shop_text( 0, null, 3, true ) );
		$this->assertSame( Promise::made_to_order_text( Promise::days_for_weeks( 1.0 ) ), Promise::shop_text( 0, array( 'weeks' => 1.0, 'date_to' => 'x' ), 3, true ) );
	}

	/**
	 * Was am Lager ist, bleibt beim gewohnten Text.
	 */
	public function test_lagerware_bleibt_beim_alten_text() {
		$this->assertSame( 'Nur noch 1 auf Lager', Promise::shop_text( 1, null, 3, true ) );
		$this->assertSame( 'Auf Lager', Promise::shop_text( 9, null, 3, true ) );
		$this->assertSame( 'Zurzeit nicht auf Lager', Promise::shop_text( 0, null ) );
	}

	/**
	 * Tage aus Wochen: späte Zusage, ohne Schätzung die Vorgabe.
	 */
	public function test_tage_aus_wochen() {
		$this->assertSame( Promise::DEFAULT_MADE_TO_ORDER_DAYS, Promise::days_for_weeks( null ) );
		$this->assertSame( 12, Promise::days_for_weeks( 1.0 ) );
		$this->assertSame( 2, Promise::days_for_weeks( 0.0 ) );
	}

	/**
	 * Warenkorb: Lieferzeit erst, wenn die Menge über den Bestand geht.
	 */
	public function test_warenkorb_lieferzeit() {
		$this->assertSame( '', ForecastHooks::item_delivery_text( 1, 1, 7 ) );
		$this->assertSame( 'Wird für dich gefertigt – Versand in ca. 7 Tagen', ForecastHooks::item_delivery_text( 2, 0, 7 ) );
		$this->assertSame( '1 sofort, der Rest: Wird für dich gefertigt – Versand in ca. 7 Tagen', ForecastHooks::item_delivery_text( 5, 1, 7 ) );
	}

	/**
	 * Ein Gutscheinwert muss eine positive Zahl sein.
	 */
	public function test_gutscheinwert() {
		$this->assertTrue( WertPflicht::wert_gewaehlt( '25' ) );
		$this->assertTrue( WertPflicht::wert_gewaehlt( 50 ) );
		$this->assertFalse( WertPflicht::wert_gewaehlt( '' ) );
		$this->assertFalse( WertPflicht::wert_gewaehlt( null ) );
		$this->assertFalse( WertPflicht::wert_gewaehlt( '0' ) );
		$this->assertFalse( WertPflicht::wert_gewaehlt( 'abc' ) );
		$this->assertFalse( WertPflicht::wert_gewaehlt( array( 25 ) ) );
	}

	/**
	 * Eine variable Elternseite ohne eigenen Bestand gilt als nachbestellbar, wenn eine veröffentlichte Variante es ist.
	 */
	public function test_variable_elternseite_folgt_ihren_varianten() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			// phpcs:ignore
			eval( 'function wc_get_product( $id ) { return isset( $GLOBALS["lw16_test_produkte"][ $id ] ) ? $GLOBALS["lw16_test_produkte"][ $id ] : null; }' );
		}

		$variante = function ( $status, $manage, $backorders ) {
			return new class( $status, $manage, $backorders ) {
				public function __construct( private $status, private $manage, private $backorders ) {}
				public function get_status() { return $this->status; }
				public function managing_stock() { return $this->manage; }
				public function backorders_allowed() { return $this->backorders; }
			};
		};
		$eltern   = function ( $id, $kinder ) {
			return new class( $id, $kinder ) {
				public function __construct( private $id, private $kinder ) {}
				public function is_type( $t ) { return 'variable' === $t; }
				public function get_id() { return $this->id; }
				public function get_children() { return $this->kinder; }
			};
		};

		$GLOBALS['lw16_test_produkte'] = array(
			9001 => $variante( 'private', true, true ),
			9002 => $variante( 'publish', true, true ),
			9003 => $variante( 'publish', true, false ),
		);

		$this->assertTrue( ForecastHooks::made_to_order( $eltern( 801, array( 9002 ) ) ) );
		$this->assertFalse( ForecastHooks::made_to_order( $eltern( 802, array( 9001 ) ) ), 'private Variante zählt nicht' );
		$this->assertFalse( ForecastHooks::made_to_order( $eltern( 803, array( 9003 ) ) ) );
	}
}
