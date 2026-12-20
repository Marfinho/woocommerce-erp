<?php
/**
 * Lagerliste: Sets „aus Modulen“ mit packbarer Menge.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Pages\Lager;
use Lindenweg16\Modules\Betrieb\ShopStock;
use Lindenweg16\Modules\Betrieb\Variants;
use PHPUnit\Framework\TestCase;

/**
 * Prüft Lager::set_rows() und Lager::without_empty_sets().
 */
class LagerSetRowsTest extends TestCase {

	/**
	 * FULL STACK (22): 2× BHR (1) und HMHR (5), aus Modulen.
	 * DAILY (21): BHR (1), aus Modulen. BASE (20): gesperrt.
	 * GARAGE (23): eigener Bestand.
	 *
	 * @return array
	 */
	protected function ctx() {
		$set      = static function ( $id, $sku, $mode, $status = 'aktiv' ) {
			return array( 'id' => $id, 'sku' => $sku, 'name' => $sku, 'wc_product_id' => 400 + $id, 'wc_variant' => '', 'status' => $status, 'set_stock_mode' => $mode );
		};
		$articles = array(
			1  => array( 'id' => 1, 'sku' => 'M-BHR', 'name' => 'Brillenhalter', 'wc_product_id' => 97, 'wc_variant' => '', 'status' => 'aktiv' ),
			5  => array( 'id' => 5, 'sku' => 'M-HMHR', 'name' => 'Helmhalter', 'wc_product_id' => 94, 'wc_variant' => '', 'status' => 'aktiv' ),
			20 => $set( 20, 'S-BASE', 'module', 'gesperrt' ),
			21 => $set( 21, 'S-DAILY', 'module' ),
			22 => $set( 22, 'S-FULL-STACK', 'module' ),
			23 => $set( 23, 'S-GARAGE', 'eigen' ),
		);
		$bom      = array(
			20 => array( array( 'child_type' => 'artikel', 'child_id' => 1, 'qty' => 1 ) ),
			21 => array( array( 'child_type' => 'artikel', 'child_id' => 1, 'qty' => 1 ) ),
			22 => array(
				array( 'child_type' => 'artikel', 'child_id' => 1, 'qty' => 2 ),
				array( 'child_type' => 'artikel', 'child_id' => 5, 'qty' => 1 ),
			),
			23 => array( array( 'child_type' => 'artikel', 'child_id' => 5, 'qty' => 1 ) ),
		);

		return Variants::context( $articles, $bom );
	}

	public function test_packbar_nach_knappstem_modul_wie_im_shop() {
		$ctx  = $this->ctx();
		$free = array(
			1 => array( 'weiss' => 5.0 ),
			5 => array( 'weiss' => 4.0 ),
		);
		$rows = Lager::set_rows( $free, $ctx );

		$this->assertSame( array( 'S-DAILY', 'S-FULL-STACK' ), array_column( $rows, 'sku' ), 'Gesperrte Sets und Sets mit eigenem Bestand fehlen.' );
		$this->assertSame( 5, $rows[0]['packbar'] );
		$this->assertSame( 2, $rows[1]['packbar'], '5 BHR reichen bei 2 je Set für 2 Sets.' );
		$this->assertSame( 'M-BHR', $rows[1]['engpass']['sku'] );
		$this->assertSame( ShopStock::simple_units( $free, 22, $ctx ), $rows[1]['packbar'], 'Dieselbe Zahl wie im Shop.' );
	}

	public function test_fehlendes_oder_negatives_modul_ergibt_null() {
		$rows = Lager::set_rows( array( 1 => array( 'weiss' => -2.0 ) ), $this->ctx() );

		$this->assertSame( 0, $rows[0]['packbar'] );
		$this->assertSame( 0, $rows[1]['packbar'] );
		$this->assertSame( 'M-BHR', $rows[1]['engpass']['sku'] );
	}

	public function test_leere_setzeilen_fallen_aus_der_lagerliste() {
		$sets = array( array( 'article_id' => 22 ) );
		$rows = array(
			array( 'article_id' => 22, 'gesamt' => 0 ),
			array( 'article_id' => 1, 'gesamt' => 0 ),
			array( 'article_id' => 22, 'gesamt' => 1 ),
		);

		$this->assertSame(
			array( array( 'article_id' => 1, 'gesamt' => 0 ), array( 'article_id' => 22, 'gesamt' => 1 ) ),
			Lager::without_empty_sets( $rows, $sets )
		);
	}
}
