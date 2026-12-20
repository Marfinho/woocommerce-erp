<?php
/**
 * Bedarfszeile je Artikel/Farbe und Auftrags-/Lagermenge je Platte.
 *
 * Reine Logik: `SupplyDemand::compute()`, `AutoPlanner::needs()`/`tag_items()`,
 * Mindestbestand in `Lager::validate_target()`.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\AutoPlanner;
use Lindenweg16\Modules\Betrieb\SupplyDemand;
use PHPUnit\Framework\TestCase;

class SupplyDemandTest extends TestCase {

	/**
	 * Eine Zeile aus compute() holen.
	 *
	 * @param array  $rows  Zeilen.
	 * @param int    $id    Artikel.
	 * @param string $color Farbe.
	 * @return array
	 */
	protected function row( array $rows, $id, $color = 'schwarz' ) {
		foreach ( $rows as $row ) {
			if ( $row['article_id'] === $id && $row['color'] === $color ) {
				return $row;
			}
		}

		$this->fail( 'Zeile fehlt' );
	}

	/**
	 * Eingaben für Artikel 7, Farbe schwarz.
	 *
	 * @param array $over Überschreibungen.
	 * @return array
	 */
	protected function inputs( array $over = array() ) {
		return array_merge(
			array(
				'orders'  => array( 7 => array( 'schwarz' => 3.0 ) ),
				'stock'   => array( 7 => array( 'schwarz' => 2.0 ) ),
				'targets' => array( 7 => array( 'schwarz' => array( 'target' => 5.0, 'min' => 0.0 ) ) ),
				'planned' => array(),
				'running' => array(),
			),
			$over
		);
	}

	public function test_beispiel_drei_zwei_fuenf() {
		$r = $this->row( SupplyDemand::compute( $this->inputs() ), 7 );

		$this->assertSame( 1.0, $r['order_need'] );
		$this->assertSame( 5.0, $r['stock_need'] );
		$this->assertSame( 6.0, $r['gross'] );
		$this->assertSame( 6.0, $r['net'] );
		$this->assertSame( 1.0, $r['net_order'] );
		$this->assertSame( 5.0, $r['net_stock'] );
	}

	public function test_wiederholte_bestandsaenderung_plant_nicht_doppelt() {
		// Erste Rechnung: 6 fehlen. Danach steckt eine Platte mit 6 in der Werkstatt.
		$planned = array( 7 => array( 'schwarz' => 6.0 ) );

		for ( $i = 0; $i < 3; $i++ ) {
			$r = $this->row( SupplyDemand::compute( $this->inputs( array( 'planned' => $planned ) ) ), 7 );

			$this->assertSame( 0.0, $r['net'], 'Durchlauf ' . $i );
			$this->assertSame( 6.0, $r['planned'] );
		}

		// Sie druckt: laufend statt geplant, netto bleibt 0.
		$r = $this->row( SupplyDemand::compute( $this->inputs( array( 'running' => $planned ) ) ), 7 );
		$this->assertSame( 0.0, $r['net'] );
		$this->assertSame( 6.0, $r['running'] );

		// Ein weiterer Auftrag: nur das Neue ist netto. Die eingeplanten 6 decken zuerst die
		// Aufträge (2), danach das Lager (4); fehlen noch 1 Stück fürs Lager.
		$more = $this->inputs( array( 'orders' => array( 7 => array( 'schwarz' => 4.0 ) ), 'planned' => $planned ) );
		$r    = $this->row( SupplyDemand::compute( $more ), 7 );
		$this->assertSame( 1.0, $r['net'] );
		$this->assertSame( 0.0, $r['net_order'] );
		$this->assertSame( 1.0, $r['net_stock'] );
	}

	public function test_eingebuchte_platte_beendet_den_bedarf() {
		$r = $this->row( SupplyDemand::compute( $this->inputs( array( 'stock' => array( 7 => array( 'schwarz' => 8.0 ) ) ) ) ), 7 );

		$this->assertSame( 0.0, $r['net'] );
		$this->assertSame( 0.0, $r['gross'] );
	}

	public function test_mindestbestand_loest_erst_darunter_aus() {
		$in = $this->inputs(
			array(
				'orders'  => array(),
				'stock'   => array( 7 => array( 'schwarz' => 3.0 ) ),
				'targets' => array( 7 => array( 'schwarz' => array( 'target' => 5.0, 'min' => 2.0 ) ) ),
			)
		);

		$this->assertSame( 0.0, $this->row( SupplyDemand::compute( $in ), 7 )['net'], 'frei 3 ≥ Mindest 2' );

		$in['stock'] = array( 7 => array( 'schwarz' => 1.0 ) );
		$r           = $this->row( SupplyDemand::compute( $in ), 7 );
		$this->assertSame( 4.0, $r['net_stock'], 'frei 1 < Mindest 2: bis Soll auffüllen' );
		$this->assertSame( 0.0, $r['net_order'] );

		// Ein Auftrag löst das Auffüllen auch über dem Mindestbestand aus.
		$in['stock']  = array( 7 => array( 'schwarz' => 3.0 ) );
		$in['orders'] = array( 7 => array( 'schwarz' => 4.0 ) );
		$r            = $this->row( SupplyDemand::compute( $in ), 7 );
		$this->assertSame( 1.0, $r['net_order'] );
		$this->assertSame( 5.0, $r['net_stock'] );
	}

	public function test_ohne_mindestbestand_gilt_der_sollbestand() {
		$in = $this->inputs( array( 'orders' => array(), 'stock' => array( 7 => array( 'schwarz' => 4.0 ) ) ) );
		$r  = $this->row( SupplyDemand::compute( $in ), 7 );

		$this->assertSame( 1.0, $r['net_stock'] );
	}

	public function test_geplantes_ohne_farbe_wird_auf_offene_farben_verteilt() {
		$in = array(
			'orders'  => array( 7 => array( 'schwarz' => 2.0, 'weiss' => 3.0 ) ),
			'stock'   => array(),
			'targets' => array(),
			'planned' => array( 7 => array( '' => 4.0 ) ),
			'running' => array(),
		);
		$rows = SupplyDemand::compute( $in );

		// Größter Rest zuerst: weiss (3) bekommt 3, schwarz (2) bekommt 1.
		$this->assertSame( 0.0, $this->row( $rows, 7, 'weiss' )['net'] );
		$this->assertSame( 1.0, $this->row( $rows, 7, 'schwarz' )['net'] );

		$total = array_sum( array_column( $rows, 'planned' ) );
		$this->assertSame( 4.0, $total, 'Es wird genau das Geplante abgezogen, nicht mehr.' );
	}

	public function test_geplantes_einer_farbe_deckt_keine_andere() {
		$in = array(
			'orders'  => array( 7 => array( 'schwarz' => 2.0, 'weiss' => 2.0 ) ),
			'stock'   => array(),
			'targets' => array(),
			'planned' => array( 7 => array( 'schwarz' => 5.0 ) ),
			'running' => array(),
		);
		$rows = SupplyDemand::compute( $in );

		$this->assertSame( 0.0, $this->row( $rows, 7, 'schwarz' )['net'] );
		$this->assertSame( 2.0, $this->row( $rows, 7, 'weiss' )['net'] );
	}

	public function test_nur_druckartikel_mit_netto_werden_geplant() {
		$rows = array(
			array( 'article_id' => 1, 'color' => 'schwarz', 'net' => 3.0, 'net_order' => 1.0, 'net_stock' => 2.0 ),
			array( 'article_id' => 1, 'color' => 'weiss', 'net' => 2.0, 'net_order' => 0.0, 'net_stock' => 2.0 ),
			array( 'article_id' => 2, 'color' => '', 'net' => 4.0, 'net_order' => 4.0, 'net_stock' => 0.0 ),
			array( 'article_id' => 3, 'color' => '', 'net' => 0.0, 'net_order' => 0.0, 'net_stock' => 0.0 ),
		);
		$articles = array(
			1 => array( 'sourcing_type' => 'druck' ),
			2 => array( 'sourcing_type' => 'zukauf' ),
			3 => array( 'sourcing_type' => 'druck' ),
		);

		$needs = AutoPlanner::needs( $rows, $articles );

		$this->assertSame( array( 1 ), array_keys( $needs ) );
		$this->assertSame( 1.0, $needs[1]['auftrag'] );
		$this->assertSame( 4.0, $needs[1]['lager'] );
		$this->assertSame( array( 'schwarz', 'weiss' ), $needs[1]['colors'] );
	}

	public function test_platte_traegt_auftrags_und_lagermenge() {
		$items = array( array( 'article_id' => 1, 'qty' => 5 ) );
		$plate = array( 'items' => array( array( 'article_id' => 1, 'qty' => 5, 'auftrag' => 1.0, 'lager' => 4.0 ) ) );
		$group = array( 1 => array( 'auftrag' => 1.0, 'lager' => 4.0, 'colors' => array( 'schwarz' ) ) );

		$tagged = AutoPlanner::tag_items( $items, $plate, $group );

		$this->assertSame( 1.0, $tagged[0]['auftrag'] );
		$this->assertSame( 4.0, $tagged[0]['lager'] );
		$this->assertSame( 'schwarz', $tagged[0]['stock_color'] );

		$group[1]['colors'] = array( 'schwarz', 'weiss' );
		$this->assertSame( '', AutoPlanner::tag_items( $items, $plate, $group )[0]['stock_color'] );
	}
}
