<?php
/**
 * Lagerführung eines Sets: aus Modulen oder eigener Bestand.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\OrderOpsRepository;
use Lindenweg16\Modules\Betrieb\SetStock;
use Lindenweg16\Modules\Betrieb\ShopStock;
use Lindenweg16\Modules\Betrieb\Variants;
use PHPUnit\Framework\TestCase;

/**
 * Prüft SetStock und die Weiche in Variants::packs_at_sale().
 */
class BetriebSetStockTest extends TestCase {

	/**
	 * Set FULL STACK (22) aus BSM (3, Holz-Variante), BHR (1) und dem
	 * Modul HMHR (5), das selbst aus dem Halbzeug HZ-HMHR (30) besteht.
	 * Set BASE (20) aus BHR (1) und HMHR (5) – ohne wählbares Modul.
	 *
	 * @param array $modes article_id => set_stock_mode.
	 * @return array
	 */
	protected function ctx( array $modes = array() ) {
		$articles = array(
			1  => array( 'id' => 1, 'sku' => 'M-BHR', 'wc_product_id' => 97, 'wc_variant' => '', 'status' => 'aktiv' ),
			3  => array( 'id' => 3, 'sku' => 'M-BSM', 'wc_product_id' => 481, 'wc_variant' => 'pa_holz=buche', 'status' => 'aktiv' ),
			5  => array( 'id' => 5, 'sku' => 'M-HMHR', 'wc_product_id' => 94, 'wc_variant' => '', 'status' => 'aktiv' ),
			20 => array( 'id' => 20, 'sku' => 'S-BASE', 'wc_product_id' => 482, 'wc_variant' => '', 'status' => 'aktiv' ),
			22 => array( 'id' => 22, 'sku' => 'S-FULL-STACK', 'wc_product_id' => 486, 'wc_variant' => '', 'status' => 'aktiv' ),
			30 => array( 'id' => 30, 'sku' => 'HZ-HMHR', 'wc_product_id' => null, 'wc_variant' => '', 'status' => 'aktiv' ),
		);

		foreach ( $modes as $id => $mode ) {
			$articles[ $id ]['set_stock_mode'] = $mode;
		}

		$bom = array(
			22 => array(
				array( 'child_type' => 'artikel', 'child_id' => 3, 'qty' => 1 ),
				array( 'child_type' => 'artikel', 'child_id' => 1, 'qty' => 1 ),
				array( 'child_type' => 'artikel', 'child_id' => 5, 'qty' => 1 ),
				array( 'child_type' => 'komponente', 'child_id' => 7, 'qty' => 1 ),
			),
			20 => array(
				array( 'child_type' => 'artikel', 'child_id' => 1, 'qty' => 1 ),
				array( 'child_type' => 'artikel', 'child_id' => 5, 'qty' => 1 ),
			),
			5  => array(
				array( 'child_type' => 'artikel', 'child_id' => 30, 'qty' => 1 ),
			),
		);

		return Variants::context( $articles, $bom );
	}

	public function test_set_is_recognised_by_shop_modules_not_by_halfproducts() {
		$ctx = $this->ctx();

		$this->assertTrue( SetStock::is_set( 22, $ctx ) );
		$this->assertTrue( SetStock::is_set( 20, $ctx ) );
		$this->assertFalse( SetStock::is_set( 5, $ctx ), 'Ein Modul aus Halbzeugen ist kein Set.' );
		$this->assertFalse( SetStock::is_set( 1, $ctx ) );
	}

	public function test_without_setting_the_old_rule_applies() {
		$ctx = $this->ctx();

		$this->assertTrue( Variants::packs_at_sale( 22, $ctx ), 'BSM hat Varianten, also aus Modulen.' );
		$this->assertFalse( Variants::packs_at_sale( 20, $ctx ), 'Kein wählbares Modul, also bisher eigener Bestand.' );
		$this->assertSame( SetStock::MODE_OWN, SetStock::effective_mode( 20, $ctx ) );
	}

	public function test_setting_wins_over_old_rule() {
		$ctx = $this->ctx( array( 22 => 'eigen', 20 => 'module' ) );

		$this->assertFalse( Variants::packs_at_sale( 22, $ctx ) );
		$this->assertTrue( Variants::packs_at_sale( 20, $ctx ) );
		$this->assertSame( SetStock::MODE_MODULES, SetStock::effective_mode( 20, $ctx ) );
	}

	public function test_modules_mode_without_article_rows_does_not_pack() {
		$ctx = $this->ctx( array( 1 => 'module' ) );

		$this->assertFalse( Variants::packs_at_sale( 1, $ctx ) );
	}

	public function test_normalize_rejects_unknown_values() {
		$this->assertSame( 'module', SetStock::normalize( ' Module ' ) );
		$this->assertSame( 'eigen', SetStock::normalize( 'eigen' ) );
		$this->assertSame( '', SetStock::normalize( 'auto' ) );
	}

	public function test_lines_split_set_into_modules_with_components_once() {
		$ctx   = $this->ctx( array( 22 => 'module' ) );
		$lines = SetStock::lines( 22, 2, 'weiss', $ctx );

		$this->assertCount( 3, $lines );
		$this->assertSame( array( 3, 1, 5 ), array_column( $lines, 'article_id' ) );
		$this->assertSame( array( 2.0, 2.0, 2.0 ), array_column( $lines, 'qty' ) );
		$this->assertSame( array( 22, 22, 22 ), array_column( $lines, 'set_id' ) );
		$this->assertSame( array( 7 => 2.0 ), $lines[0]['components'] );
		$this->assertSame( array(), $lines[1]['components'] );
	}

	public function test_lines_keep_set_with_own_stock_whole() {
		$ctx   = $this->ctx( array( 22 => 'eigen' ) );
		$lines = SetStock::lines( 22, 1, 'weiss', $ctx );

		$this->assertCount( 1, $lines );
		$this->assertSame( 22, $lines[0]['article_id'] );
		$this->assertSame( 0, $lines[0]['set_id'] );
	}

	public function test_shop_quantity_follows_setting() {
		$free = array(
			1  => array( 'weiss' => 3.0 ),
			3  => array( 'weiss' => 2.0 ),
			5  => array( 'weiss' => 4.0 ),
			22 => array( 'weiss' => 1.0 ),
		);

		$this->assertSame( 2, ShopStock::simple_units( $free, 22, $this->ctx( array( 22 => 'module' ) ) ), 'Aus Modulen: das knappste Modul zählt.' );
		$this->assertSame( 1, ShopStock::simple_units( $free, 22, $this->ctx( array( 22 => 'eigen' ) ) ), 'Eigener Bestand: der Set-Bestand zählt.' );
	}

	public function test_only_open_set_sales_from_erp_orders_are_repacked() {
		$ctx = $this->ctx( array( 22 => 'module', 20 => 'eigen' ) );
		$m   = static function ( $id, $article, $type, $qty, $ref ) {
			return array( 'id' => $id, 'article_id' => $article, 'movement_type' => $type, 'qty' => $qty, 'ref_type' => $ref, 'reverses_id' => null );
		};

		$movements = array(
			$m( 1, 22, 'verkauf', -1, 'order_ops' ),
			$m( 2, 22, 'verkauf', -1, 'kasse' ),
			$m( 3, 22, 'verkauf', -1, 'wc_order' ),
			$m( 4, 20, 'verkauf', -1, 'order_ops' ),
			$m( 5, 22, 'korrektur', -1, 'order_ops' ),
			$m( 6, 22, 'verkauf', -1, 'order_ops' ),
		);

		$ids = array_column( SetStock::to_repack( $movements, array( 6 => true ), $ctx ), 'id' );

		$this->assertSame( array( 1 ), $ids );
	}

	public function test_erp_order_cancel_rules() {
		$order = array( 'wc_order_id' => 0, 'order_status' => 'bestaetigt' );

		$this->assertSame( '', OrderOpsRepository::cancel_blocker( $order, false ) );
		$this->assertNotSame( '', OrderOpsRepository::cancel_blocker( $order, true ), 'Mit Rechnung erst die Rechnung stornieren.' );
		$this->assertNotSame( '', OrderOpsRepository::cancel_blocker( array( 'wc_order_id' => 5, 'order_status' => 'bestaetigt' ), false ) );
		$this->assertNotSame( '', OrderOpsRepository::cancel_blocker( array( 'wc_order_id' => 0, 'order_status' => 'storniert' ), false ) );
		$this->assertNotSame( '', OrderOpsRepository::cancel_blocker( null, false ) );
	}
}
