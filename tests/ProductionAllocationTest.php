<?php
/**
 * Automatische Nachproduktion: Bedarfszeile, Plattenverteilung, Freigabe,
 * Blockaden und Plattenzustand.
 *
 * Wichtigster Fall: Wird dieselbe Lage zweimal gerechnet, darf keine zweite
 * Platte entstehen – sonst steht am Ende doppelt so viel im Regal.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Betrieb\ProductionAllocation;

// Die Klasse steht (noch) nicht in der Liste von tests/bootstrap.php.
require_once dirname( __DIR__ ) . '/includes/Modules/Betrieb/ProductionAllocation.php';

/**
 * Prüft die reine Logik der Nachproduktion.
 */
class ProductionAllocationTest extends TestCase {

	/**
	 * Beispiel aus der Anforderung: Aufträge 3, Regal 2, Soll 5.
	 */
	public function test_beispiel_aus_der_anforderung() {
		$row = ProductionAllocation::demand_row( 3, 2, 5, 0, 0, 0 );

		$this->assertSame( 1.0, $row['auftrag'] );
		$this->assertSame( 5.0, $row['lager'] );
		$this->assertSame( 6.0, $row['brutto'] );
		$this->assertSame( 6.0, $row['netto'] );
		$this->assertSame( 1.0, $row['auftrag_net'] );
		$this->assertSame( 5.0, $row['lager_net'] );
	}

	/**
	 * Wiederholte Rechnung nach dem Einplanen erzeugt nichts Neues.
	 */
	public function test_keine_doppelplanung() {
		// 6 eingeplant: nichts mehr zu tun.
		$row = ProductionAllocation::demand_row( 3, 2, 5, 0, 6, 0 );
		$this->assertSame( 6.0, $row['brutto'] );
		$this->assertSame( 0.0, $row['netto'] );

		// Gleicher Stand noch einmal gerechnet: weiter 0.
		$this->assertSame( $row, ProductionAllocation::demand_row( 3, 2, 5, 0, 6, 0 ) );

		// Platte druckt (laufend statt geplant): weiter 0.
		$this->assertSame( 0.0, ProductionAllocation::demand_row( 3, 2, 5, 0, 0, 6 )['netto'] );

		// Ein Teil kommt anderweitig ins Regal: Bedarf sinkt, weiter 0.
		$this->assertSame( 0.0, ProductionAllocation::demand_row( 3, 3, 5, 0, 6, 0 )['netto'] );
	}

	/**
	 * Ein weiterer Auftrag erhöht nur die Bedarfszeile um das, was fehlt.
	 */
	public function test_zusaetzlicher_auftrag() {
		$row = ProductionAllocation::demand_row( 4, 2, 5, 0, 6, 0 );

		$this->assertSame( 2.0, $row['auftrag'] );
		$this->assertSame( 7.0, $row['brutto'] );
		$this->assertSame( 1.0, $row['netto'] );
		// Eingeplantes deckt zuerst die Aufträge, der Rest fehlt im Lager.
		$this->assertSame( 0.0, $row['auftrag_net'] );
		$this->assertSame( 1.0, $row['lager_net'] );
	}

	/**
	 * Platte fertig und eingebucht: alles gedeckt.
	 */
	public function test_nach_einbuchung_alles_null() {
		$row = ProductionAllocation::demand_row( 3, 8, 5, 0, 0, 0 );

		$this->assertSame( 0.0, $row['auftrag'] );
		$this->assertSame( 0.0, $row['lager'] );
		$this->assertSame( 0.0, $row['brutto'] );
		$this->assertSame( 0.0, $row['netto'] );
	}

	/**
	 * Mindestbestand: aufgefüllt wird erst, wenn er unterschritten ist.
	 */
	public function test_mindestbestand() {
		// Frei 3 ≥ Mindestbestand 2: kein Lagerbedarf.
		$row = ProductionAllocation::demand_row( 0, 3, 5, 2, 0, 0 );
		$this->assertSame( 0.0, $row['lager'] );
		$this->assertSame( 0.0, $row['netto'] );

		// Frei 1 < 2: auf Soll 5 auffüllen.
		$row = ProductionAllocation::demand_row( 0, 1, 5, 2, 0, 0 );
		$this->assertSame( 4.0, $row['lager'] );
		$this->assertSame( 4.0, $row['netto'] );

		// Auftragsbedarf vorhanden: Lager wird mit aufgefüllt.
		$row = ProductionAllocation::demand_row( 4, 3, 5, 2, 0, 0 );
		$this->assertSame( 1.0, $row['auftrag'] );
		$this->assertSame( 5.0, $row['lager'] );
		$this->assertSame( 6.0, $row['brutto'] );
	}

	/**
	 * Ohne Mindestbestand wird wie bisher jede Lücke aufgefüllt.
	 */
	public function test_ohne_mindestbestand_wie_bisher() {
		$row = ProductionAllocation::demand_row( 0, 3, 5, 0, 0, 0 );
		$this->assertSame( 2.0, $row['lager'] );
	}

	/**
	 * Mengen werden gerundet und nie negativ.
	 */
	public function test_rundung_und_nicht_negativ() {
		$row = ProductionAllocation::demand_row( 1.00049, -2, 0, 0, 10, 0 );

		$this->assertSame( 1.0, $row['auftrag'] );
		$this->assertSame( 0.0, $row['netto'] );
		foreach ( $row as $value ) {
			$this->assertGreaterThanOrEqual( 0.0, $value );
		}
	}

	/**
	 * Auftragsmengen gehen auf die frühesten Platten, Auftragsplatten zuerst.
	 */
	public function test_distribute_auftrag_zuerst() {
		$plates = array(
			array( 'id' => 'p1', 'counts' => array( 10 => 4 ) ),
			array( 'id' => 'p2', 'counts' => array( 10 => 4, 11 => 2 ) ),
			array( 'id' => 'p3', 'counts' => array( 11 => 3 ) ),
		);
		$needs  = array(
			10 => array( 'auftrag' => 5, 'lager' => 3 ),
			11 => array( 'auftrag' => 0, 'lager' => 4 ),
		);

		$out = ProductionAllocation::distribute( $plates, $needs );

		$this->assertSame( array( 'p1', 'p2', 'p3' ), array_column( $out, 'id' ) );
		$this->assertSame( 'auftrag', $out[0]['priority'] );
		$this->assertSame( 4.0, $out[0]['auftrag'] );
		$this->assertSame( 0.0, $out[0]['lager'] );

		$this->assertSame( 'auftrag', $out[1]['priority'] );
		$this->assertSame( 1.0, $out[1]['auftrag'] );
		$this->assertSame( 5.0, $out[1]['lager'] );

		$this->assertSame( 'lager', $out[2]['priority'] );
		$this->assertSame( 3.0, $out[2]['lager'] );

		foreach ( $out as $plate ) {
			foreach ( $plate['items'] as $item ) {
				$this->assertSame( $item['qty'], $item['auftrag'] + $item['lager'] );
			}
		}
	}

	/**
	 * Überhang durch die Anordnung zählt als Lager; Auftragsplatten rücken vor.
	 */
	public function test_distribute_ueberhang_und_reihenfolge() {
		$plates = array(
			array( 'id' => 7, 'counts' => array( 20 => 6 ) ),
			array( 'id' => 8, 'counts' => array( 21 => 6 ) ),
		);
		$needs  = array(
			20 => array( 'auftrag' => 0, 'lager' => 2 ),
			21 => array( 'auftrag' => 1, 'lager' => 0 ),
		);

		$out = ProductionAllocation::distribute( $plates, $needs );

		$this->assertSame( array( 8, 7 ), array_column( $out, 'id' ) );
		$this->assertSame( 1.0, $out[0]['auftrag'] );
		$this->assertSame( 5.0, $out[0]['lager'] );
		$this->assertSame( 6.0, $out[1]['lager'] );

		// Artikel ganz ohne Bedarf: alles Lager.
		$out = ProductionAllocation::distribute( array( array( 'id' => 1, 'counts' => array( 99 => 3 ) ) ), array() );
		$this->assertSame( 'lager', $out[0]['priority'] );
		$this->assertSame( 3.0, $out[0]['items'][0]['lager'] );
	}

	/**
	 * Freigabe: Auftragsplatten zuerst, Obergrenze beachten.
	 */
	public function test_select_for_release() {
		$plates = array(
			array( 'id' => 'l1', 'priority' => 'lager', 'auftrag' => 0, 'lager' => 6 ),
			array( 'id' => 'a1', 'priority' => 'auftrag', 'auftrag' => 2, 'lager' => 4 ),
			array( 'id' => 'l2', 'priority' => 'lager', 'auftrag' => 0, 'lager' => 6 ),
			array( 'id' => 'a2', 'priority' => 'auftrag', 'auftrag' => 1, 'lager' => 5 ),
		);

		$this->assertSame(
			array( 'release' => array( 'a1', 'a2', 'l1' ), 'held' => array( 'l2' ) ),
			ProductionAllocation::select_for_release( $plates, 1, 4 )
		);

		// Obergrenze erreicht oder überschritten: nichts freigeben.
		$this->assertSame( array(), ProductionAllocation::select_for_release( $plates, 5, 4 )['release'] );

		// 0 = unbegrenzt.
		$this->assertSame(
			array( 'a1', 'a2', 'l1', 'l2' ),
			ProductionAllocation::select_for_release( $plates, 10, 0 )['release']
		);
	}

	/**
	 * Auftragspriorität aus Items, ältere Items über die Auftragsartikel.
	 */
	public function test_is_order_plate() {
		$this->assertTrue(
			ProductionAllocation::is_order_plate(
				array( array( 'article_id' => 1, 'qty' => 6, 'auftrag' => 1, 'lager' => 5 ) ),
				array()
			)
		);

		// Neue Items entscheiden selbst – auch wenn der Artikel Aufträge hat.
		$this->assertFalse(
			ProductionAllocation::is_order_plate(
				array( array( 'article_id' => 1, 'qty' => 6, 'auftrag' => 0, 'lager' => 6 ) ),
				array( 1 => true )
			)
		);

		// Ältere Items ohne Aufteilung: Rückfall auf die Auftragsartikel.
		$old = array( array( 'article_id' => 2, 'qty' => 4 ) );
		$this->assertTrue( ProductionAllocation::is_order_plate( $old, array( 2 => true ) ) );
		$this->assertFalse( ProductionAllocation::is_order_plate( $old, array( 3 => true ) ) );
	}

	/**
	 * Fehlende Druckstammdaten werden in fester Reihenfolge gemeldet.
	 */
	public function test_blockers() {
		$ok = array(
			'has_revision'        => true,
			'has_model_file'      => true,
			'material'            => 'PLA',
			'has_profile'         => true,
			'parts_per_plate'     => 6,
			'compatible_printers' => 2,
		);
		$this->assertSame( array(), ProductionAllocation::blockers( $ok ) );

		// Profil nicht prüfbar: kein Fehler.
		$this->assertSame( array(), ProductionAllocation::blockers( array_merge( $ok, array( 'has_profile' => null ) ) ) );

		$all = ProductionAllocation::blockers(
			array(
				'has_revision'        => true,
				'has_model_file'      => false,
				'material'            => ' ',
				'has_profile'         => false,
				'parts_per_plate'     => 0,
				'compatible_printers' => 0,
			)
		);
		$this->assertSame(
			array( 'keine_datei', 'kein_material', 'kein_profil', 'keine_platte', 'kein_drucker' ),
			array_column( $all, 'code' )
		);
		foreach ( $all as $blocker ) {
			$this->assertNotSame( '', $blocker['text'] );
		}

		// Ohne Revision nur Revision (und Drucker) melden.
		$codes = array_column(
			ProductionAllocation::blockers(
				array(
					'has_revision'        => false,
					'has_model_file'      => false,
					'material'            => '',
					'has_profile'         => false,
					'parts_per_plate'     => 0,
					'compatible_printers' => 0,
				)
			),
			'code'
		);
		$this->assertSame( array( 'keine_revision', 'kein_drucker' ), $codes );
		$this->assertSame(
			array( 'keine_revision' ),
			array_column( ProductionAllocation::blockers( array_merge( $ok, array( 'has_revision' => false ) ) ), 'code' )
		);
	}

	/**
	 * Plattenzustand aus Lauf, Plattendatei und Bambu-Auftrag.
	 */
	public function test_stage() {
		$cases = array(
			array( array( 'freigegeben', 'entworfen', null, '' ), 'geplant', false ),
			array( array( 'freigegeben', 'wird_geslict', null, '' ), 'slicing', false ),
			array( array( 'freigegeben', 'fehlgeschlagen', null, 'Profil fehlt' ), 'slice_fehler', true ),
			array( array( 'freigegeben', 'entworfen', null, 'Datei kaputt' ), 'slice_fehler', true ),
			array( array( 'freigegeben', 'geslict', 'queued', '' ), 'bereit', false ),
			array( array( 'freigegeben', 'geslict', null, '' ), 'bereit', false ),
			array( array( 'freigegeben', 'geslict', 'uploading', '' ), 'druckt', false ),
			array( array( 'druckt', 'geslict', 'printing', '' ), 'druckt', false ),
			array( array( 'druckt', 'geslict', 'unklar', '' ), 'unklar', true ),
			array( array( 'freigegeben', 'geslict', 'failed', '' ), 'fehlgeschlagen', false ),
			array( array( 'abgebrochen', 'geslict', null, '' ), 'fehlgeschlagen', false ),
			array( array( 'druckt', 'geslict', 'completed', '' ), 'abraeumen', false ),
			array( array( 'zu_melden', 'geslict', 'completed', '' ), 'abraeumen', false ),
			array( array( 'erledigt', 'geslict', 'completed', '' ), 'fertig', false ),
		);

		foreach ( $cases as $case ) {
			list( $args, $state, $blocked ) = $case;
			$stage = ProductionAllocation::stage( ...$args );
			$this->assertSame( $state, $stage['state'], implode( '/', array_map( 'strval', $args ) ) );
			$this->assertSame( $blocked, $stage['blocked'] );
			$this->assertNotSame( '', $stage['next'] );
		}

		$this->assertSame( 'Platte frei melden', ProductionAllocation::stage( 'freigegeben', 'geslict', 'queued', '' )['next'] );
		$this->assertSame( 'Profil/Datei prüfen', ProductionAllocation::stage( 'freigegeben', 'fehlgeschlagen', null, '' )['next'] );
	}
}
