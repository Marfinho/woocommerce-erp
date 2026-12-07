<?php
/**
 * „Heute“: Karte „Platte/Montage planen“ aus dem Bedarf und das
 * Ausklammern von in der Kasse angelegten Produkten.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Tasks;
use Lindenweg16\Erp\Workflow;
use Lindenweg16\Modules\Betrieb\DemandPlanner;
use PHPUnit\Framework\TestCase;

class ErpKassenprodukteAusklammernTest extends TestCase {

	private function row( $name, $action, $net, array $sources ) {
		$src = array();
		foreach ( $sources as $s ) {
			$src[ $s ] = array( 'qty' => $net, 'labels' => array() );
		}

		return array( 'article_id' => crc32( $name ), 'name' => $name, 'action' => $action, 'net' => $net, 'sources' => $src );
	}

	public function test_ohne_bedarf_keine_karte() {
		$this->assertSame( array(), Tasks::plan_tasks( array() ) );
	}

	public function test_zukauf_gehoert_nicht_in_planen() {
		$this->assertSame( array(), Tasks::plan_tasks( array( $this->row( 'Schraube', 'bestellen', 5, array( 'sollbestand' ) ) ) ) );
	}

	public function test_drucken_und_montieren_getrennt() {
		$tasks = Tasks::plan_tasks(
			array(
				$this->row( 'Vase', 'drucken', 4.2, array( 'sollbestand' ) ),
				$this->row( 'Lampe', 'montieren', 1, array( 'bestellung' ) ),
				$this->row( 'Schale', 'drucken', 2, array( 'sollbestand' ) ),
			)
		);

		$this->assertCount( 2, $tasks );
		$this->assertSame( array( 'planen', 'planen' ), array_column( $tasks, 'kind' ) );
		$this->assertSame( '2 Artikel fehlen – Platten planen', $tasks[0]['title'] );
		$this->assertSame( '2× Schale (unter Soll), 5× Vase (unter Soll)', $tasks[0]['sub'] );
		$this->assertSame( '1 Artikel fehlt – Montage planen', $tasks[1]['title'] );
		$this->assertSame( '1× Lampe (bestellt)', $tasks[1]['sub'] );
		$this->assertSame( '#/seite/workflow', $tasks[0]['href'] );
	}

	public function test_bestelltes_zuerst_und_hoechstens_zwei_namen() {
		$tasks = Tasks::plan_tasks(
			array(
				$this->row( 'A', 'drucken', 1, array( 'sollbestand' ) ),
				$this->row( 'B', 'drucken', 1, array( 'sollbestand' ) ),
				$this->row( 'Z', 'drucken', 3, array( 'bestellung', 'sollbestand' ) ),
			)
		);

		$this->assertSame( '3× Z (bestellt, unter Soll), 1× A (unter Soll) …', $tasks[0]['sub'] );
	}

	public function test_planen_steht_nach_wartung_vor_bestellen() {
		$sorted = Tasks::sort( array( array( 'kind' => 'bestellen' ), array( 'kind' => 'planen' ), array( 'kind' => 'wartung' ), array( 'kind' => 'montage' ) ) );

		$this->assertSame( array( 'montage', 'wartung', 'planen', 'bestellen' ), array_column( $sorted, 'kind' ) );
	}

	public function test_kassenprodukte_erkennen() {
		$ids = DemandPlanner::pos_only_ids(
			array(
				array( 'id' => 1, 'pos_only' => 0 ),
				array( 'id' => 2, 'pos_only' => 1 ),
				array( 'id' => 3 ),
				array( 'id' => '4', 'pos_only' => '1' ),
			)
		);

		$this->assertSame( array( 2 => true, 4 => true ), $ids );
	}

	public function test_bedarf_ohne_kassenprodukte() {
		$demands = array(
			array( 'article_id' => 1, 'qty' => 2 ),
			array( 'article_id' => 2, 'qty' => 5 ),
		);

		$this->assertSame( array( array( 'article_id' => 1, 'qty' => 2 ) ), DemandPlanner::without( $demands, array( 2 => true ) ) );
		$this->assertSame( $demands, DemandPlanner::without( $demands, array() ) );
	}

	public function test_schalter_ist_standardmaessig_an() {
		$this->assertSame( 1, Workflow::defaults()['skip_pos'] );
		$this->assertSame( 1, Workflow::sanitize_settings( array() )['skip_pos'] );
		$this->assertSame( 0, Workflow::sanitize_settings( array( 'skip_pos' => 0 ) )['skip_pos'] );
		$this->assertSame( 1, Workflow::sanitize_settings( array( 'skip_pos' => '1' ) )['skip_pos'] );
	}

	public function test_ausklammern_wirkt_an_allen_stellen() {
		$root = dirname( __DIR__ );

		$this->assertStringContainsString( 'self::skipped_articles()', file_get_contents( $root . '/includes/Modules/Betrieb/DemandPlanner.php' ) );
		$this->assertStringContainsString( 'DemandPlanner::skipped_articles()', file_get_contents( $root . '/includes/Modules/Betrieb/ProcurementAlert.php' ) );
		$this->assertStringContainsString( 'DemandPlanner::without( $flat, DemandPlanner::skipped_articles() )', file_get_contents( $root . '/includes/Erp/Workflow.php' ) );
		$this->assertStringContainsString( "skip_pos: skipPos.checked ? 1 : 0", file_get_contents( $root . '/assets/erp/erp.js' ) );
	}
}
