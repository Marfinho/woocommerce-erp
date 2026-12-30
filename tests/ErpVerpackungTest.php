<?php
/**
 * Verpackungsetiketten A6: Texte, EAN-13, Bogen und Seite.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Navigation;
use Lindenweg16\Erp\PackageLabel;
use PHPUnit\Framework\TestCase;

/**
 * Prüft die reinen Regeln der Verpackungsetiketten.
 */
class ErpVerpackungTest extends TestCase {

	public function test_navigation_fuehrt_die_native_seite() {
		$items = Navigation::items();

		$this->assertSame( 'native', $items['verpackung']['kind'] );
		$this->assertSame( 'fertigung.verpackung', $items['verpackung']['perm'] );
		$this->assertSame( 'produkte', Navigation::place( 'verpackung' )[0] );

		$js = file_get_contents( dirname( __DIR__ ) . '/assets/erp/pages/verpackung.js' );
		$this->assertStringContainsString( "UI.pages['verpackung']", $js );
		$this->assertStringContainsString( "ui.api('verpackungsetiketten", $js );
	}

	public function test_jede_route_zeigt_auf_eine_vorhandene_methode() {
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Erp/Pages/Verpackung.php' );
		preg_match_all( "/'(?:GET|POST)', '([a-z_]+)'/", $src, $m );

		$this->assertCount( 5, $m[1] );
		foreach ( $m[1] as $method ) {
			$this->assertTrue( method_exists( \Lindenweg16\Erp\Pages\Verpackung::class, $method ), "Route ruft fehlende Methode $method" );
		}
	}

	public function test_nur_module_und_sets_bekommen_ein_etikett() {
		$ids = array( 97 => true, 482 => true );

		$this->assertTrue( PackageLabel::in_range( array( 'wc_product_id' => 97 ), $ids ) );
		$this->assertFalse( PackageLabel::in_range( array( 'wc_product_id' => 500 ), $ids ), 'Gutschein oder andere Kategorie' );
		$this->assertFalse( PackageLabel::in_range( array( 'wc_product_id' => 97, 'pos_only' => 1 ), $ids ) );
		$this->assertFalse( PackageLabel::in_range( array( 'wc_product_id' => 0 ), null ) );
		$this->assertTrue( PackageLabel::in_range( array( 'wc_product_id' => 5 ), null ) );
		$this->assertNotContains( 'gutschein', PackageLabel::CATEGORIES );
	}

	public function test_vorgaben_decken_alle_elf_artikel() {
		$presets = PackageLabel::presets();

		foreach ( array( 'M-HMHR', 'M-BHR', 'M-FHR', 'M-MFA', 'M-SHR-SPD', 'M-SHR-SPDSL', 'M-BSM', 'S-BASE', 'S-DAILY', 'S-GARAGE', 'S-FULL-STACK' ) as $sku ) {
			$this->assertArrayHasKey( $sku, $presets );
		}

		$this->assertSame( 'Gesamtlast max. 5 kg', $presets['S-DAILY']['load'] );
		$this->assertSame( 'basis', $presets['M-BSM']['kind'] );
	}

	public function test_gespeichertes_geht_vor_vorgabe() {
		$stored = array( 'M-BHR' => array( 'load' => 'max. 0,7 kg', 'ean' => '4012345678901' ) );
		$label  = PackageLabel::resolve( 'M-BHR', 'Brillenhalter', $stored );

		$this->assertSame( 'max. 0,7 kg', $label['load'] );
		$this->assertSame( 'Brillenhalter', $label['name'] );
		$this->assertSame( '4012345678901', $label['ean'] );
		$this->assertTrue( $label['custom'] );

		$fremd = PackageLabel::resolve( 'S-NEU', 'Neues Set', array() );
		$this->assertSame( 'set', $fremd['kind'] );
		$this->assertSame( 'Neues Set', $fremd['name'] );
		$this->assertSame( '', $fremd['ean'] );
		$this->assertFalse( $fremd['custom'] );
	}

	public function test_eingaben_werden_geprueft() {
		$ok = PackageLabel::clean( array( 'name' => '  Helm  halter ', 'kind' => 'modul', 'ean' => '4012345 67890' ) );
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( 'Helm halter', $ok['data']['name'] );
		$this->assertSame( '4012345678901', $ok['data']['ean'] );

		$this->assertFalse( PackageLabel::clean( array( 'name' => 'X', 'kind' => 'stange' ) )['ok'] );
		$this->assertFalse( PackageLabel::clean( array( 'name' => '', 'kind' => 'set' ) )['ok'] );
		$this->assertFalse( PackageLabel::clean( array( 'name' => 'X', 'kind' => 'set', 'ean' => '4012345678902' ) )['ok'] );
	}

	public function test_ean13_pruefziffer_und_muster() {
		$this->assertSame( 1, PackageLabel::ean_check_digit( '401234567890' ) );
		$this->assertSame( '', PackageLabel::normalize_ean( ' ' ) );
		$this->assertNull( PackageLabel::normalize_ean( '12345' ) );
		$this->assertSame( '4006381333931', PackageLabel::normalize_ean( '4006381333931' ) );

		$mods = PackageLabel::ean_modules( '4006381333931' );
		$this->assertSame( 95, strlen( $mods ) );
		$this->assertSame( '101', substr( $mods, 0, 3 ) );
		$this->assertSame( '01010', substr( $mods, 45, 5 ) );
		$this->assertSame( '101', substr( $mods, -3 ) );
		// Erste Ziffer 4 = Parität LGLLGG; zweite Ziffer 0 in L = 0001101.
		$this->assertSame( '0001101', substr( $mods, 3, 7 ) );
		$this->assertSame( '', PackageLabel::ean_modules( '4006381333932' ) );

		$this->assertSame( array( array( 'start' => 0, 'length' => 1 ), array( 'start' => 2, 'length' => 2 ) ), PackageLabel::bar_runs( '10110' ) );
	}

	public function test_bogen_mit_startfeld() {
		$labels = array( 'a', 'b', 'c', 'd', 'e' );

		$this->assertSame( array( array( 'a', 'b', 'c', 'd' ), array( 'e', null, null, null ) ), PackageLabel::sheets( $labels, 1 ) );
		$this->assertSame( array( array( null, null, 'a', 'b' ), array( 'c', 'd', 'e', null ) ), PackageLabel::sheets( $labels, 3 ) );
		$this->assertSame( array(), PackageLabel::sheets( array(), 2 ) );
		$this->assertSame( 1, PackageLabel::clean_start( 9 ) );
		$this->assertSame( 4, PackageLabel::clean_start( '4' ) );
	}

	public function test_stueckzahlen_werden_bereinigt() {
		$items = PackageLabel::clean_items(
			array(
				array( 'sku' => 'm-bhr', 'qty' => '3' ),
				array( 'sku' => 'M-FHR', 'qty' => 0 ),
				array( 'sku' => 'M-BHR', 'qty' => 2 ),
				'kaputt',
			)
		);

		$this->assertSame( array( 'M-BHR' => 5 ), $items );
	}

	public function test_bogen_sitzt_genau_auf_a4() {
		$cells = \Lindenweg16\Modules\Betrieb\LabelSheet::cells( PackageLabel::layout() );
		$mm    = \Lindenweg16\Modules\Betrieb\LabelSheet::MM;

		$this->assertCount( 4, $cells );
		$this->assertEqualsWithDelta( 0.0, $cells[0]['x'], 0.01 );
		$this->assertEqualsWithDelta( 0.5 * $mm, $cells[0]['y'], 0.01 );
		$this->assertEqualsWithDelta( 105 * $mm, $cells[1]['x'], 0.01 );
		$this->assertEqualsWithDelta( 148.5 * $mm, $cells[2]['y'], 0.01 );
	}

	public function test_umbruch_und_schriftgroesse() {
		$lines = PackageLabel::wrap( 'Leiste mit 2 Haltern, 2 Wandanker, 4 Dübel, 4 Schrauben, 2 Anzeichen-Clips', 210, 7.4 );
		$this->assertGreaterThan( 1, count( $lines ) );

		foreach ( $lines as $line ) {
			$this->assertLessThanOrEqual( 210, PackageLabel::text_width( $line, 7.4 ) );
		}

		$this->assertLessThan( 21, PackageLabel::fit_size( 'Multifunktionsablage mit Extra', 258, 21, 12 ) );
		$this->assertSame( 21.0, PackageLabel::fit_size( 'BASE', 258, 21, 12 ) );
	}

	public function test_pdf_hat_eine_seite_je_bogen() {
		$label = PackageLabel::resolve( 'M-BHR', 'Brillenhalter', array( 'M-BHR' => array( 'ean' => '4006381333931' ) ) );
		$pdf   = PackageLabel::build( array_fill( 0, 5, $label ), 1 );

		$this->assertStringStartsWith( '%PDF', $pdf );
		$this->assertSame( 2, preg_match_all( '#/Type\s*/Page\b#', $pdf ) );
	}

	public function test_schriften_der_marke_sind_eingebettet() {
		$label = PackageLabel::resolve( 'M-BHR', 'Brillenhalter', array() );
		$pdf   = PackageLabel::build( array( $label ), 1 );

		foreach ( array( 'BricolageGrotesque-ExtraBold', 'Inter-Regular', 'DMMono-Regular', 'DMMono-Medium' ) as $name ) {
			$this->assertStringContainsString( '/BaseFont /' . $name, $pdf );
		}
		$this->assertStringContainsString( '/FontFile2', $pdf );
	}

	public function test_truetype_breiten_aus_der_datei() {
		$font = \Lindenweg16\Core\PdfFont::load( dirname( __DIR__ ) . '/assets/fonts/pdf/dm-mono-400.ttf', 'DMMono-Regular' );

		$this->assertNotNull( $font );
		$this->assertCount( 224, $font->widths );
		// DM Mono: alle Zeichen gleich breit.
		$this->assertSame( $font->widths[ ord( 'M' ) - 32 ], $font->widths[ ord( 'i' ) - 32 ] );
		// Zehn Zeichen in 10 pt: zehnmal die Breite je 1000 Einheiten.
		$this->assertEqualsWithDelta( $font->widths[ ord( 'M' ) - 32 ] / 10, $font->width( 'MMMMMMMMMM', 10 ), 0.001 );
		$this->assertNull( \Lindenweg16\Core\PdfFont::parse( 'kein ttf', 'X' ) );
	}

	public function test_ohne_schriftdatei_bleibt_helvetica() {
		$pdf = new \Lindenweg16\Core\Pdf( 300, 300, 0 );

		$this->assertFalse( $pdf->add_font( 'marke', '/gibt/es/nicht.ttf', 'X' ) );
		$this->assertFalse( $pdf->has_font( 'marke' ) );
		$pdf->text_xy( 'Haster Haken', 10, 10, 10, 'marke' );
		$this->assertStringContainsString( '/F2 10.00 Tf', $pdf->output() );
	}
}
