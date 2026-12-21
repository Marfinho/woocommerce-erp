<?php
/**
 * EÜR-PDF: Ausgaben ohne Erlöskonten, Belegauswahl, Belegliste, PDFs und Bilder zusammenführen.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Core\PdfMerge;
use Lindenweg16\Modules\Accounting\BelegRepository;
use Lindenweg16\Modules\Accounting\EuerPdfBelege;
use PHPUnit\Framework\TestCase;

class EuerPdfTest extends TestCase {

	/** @var string */
	protected $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/lw16-euerpdf-' . getmypid();
		@mkdir( $this->dir ); // phpcs:ignore
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->dir . '/*' ) as $f ) {
			@unlink( $f ); // phpcs:ignore
		}
		@rmdir( $this->dir ); // phpcs:ignore
	}

	protected function beleg( $id, $extra = array() ) {
		return (object) array_merge(
			array(
				'id'              => $id,
				'belegnummer'     => 'B-2026-' . sprintf( '%04d', $id ),
				'datum'           => '2026-12-0' . $id,
				'haendler'        => 'Händler ' . $id,
				'konto'           => '4930',
				'betrag'          => '10.00',
				'datei_pfad'      => '',
				'festgeschrieben' => 1,
				'storniert'       => 0,
				'quelle'          => 'manuell',
			),
			$extra
		);
	}

	/** PDF mit n Seiten (FPDF, PDF 1.3). */
	protected function pdf_datei( $name, $seiten = 1 ) {
		PdfMerge::load();
		$p = new \FPDF( 'P', 'pt', 'A4' );
		for ( $i = 1; $i <= $seiten; $i++ ) {
			$p->AddPage();
			$p->SetFont( 'Helvetica', '', 12 );
			$p->Cell( 0, 20, $name . ' Seite ' . $i );
		}
		$file = $this->dir . '/' . $name;
		file_put_contents( $file, $p->Output( 'S' ) );
		return $file;
	}

	/* ---- Ausgaben ohne Erlöskonten ---- */

	public function test_kategorien_ohne_erloeskonten() {
		$rows = array(
			(object) array( 'konto' => '8195', 'eur_kategorie' => 'Marktverkauf', 'summe' => '270.00' ),
			(object) array( 'konto' => '4930', 'eur_kategorie' => 'Bürobedarf', 'summe' => '10.00' ),
			(object) array( 'konto' => '4930', 'eur_kategorie' => 'Bürobedarf', 'summe' => '19.00' ),
		);
		$out  = BelegRepository::kategorien_aus_zeilen( $rows );
		$this->assertArrayNotHasKey( 'Marktverkauf', $out );
		$this->assertEqualsWithDelta( 29.0, $out['Bürobedarf'], 0.001 );
	}

	public function test_pdf_nutzt_ausgaben_gruppen() {
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Modules/Accounting/AccountingModule.php' );
		$this->assertStringContainsString( "\$rep['ausgaben_gruppen']", $src );
		$this->assertStringNotContainsString( "\$rep['ausgaben_kategorien']", $src );
	}

	/* ---- Auswahl und Plan ---- */

	public function test_auswahl_ohne_storniert_storno_und_offene() {
		$liste = array(
			$this->beleg( 3 ),
			$this->beleg( 1, array( 'storniert' => 1 ) ),
			$this->beleg( 2, array( 'quelle' => 'storno' ) ),
			$this->beleg( 4, array( 'festgeschrieben' => 0 ) ),
			$this->beleg( 5 ),
		);
		$ids = array_map( function ( $b ) { return $b->id; }, EuerPdfBelege::auswahl( $liste ) );
		$this->assertSame( array( 3, 5 ), $ids );
	}

	public function test_plan_meldet_jeden_beleg_mit_status() {
		$belege = array(
			$this->beleg( 1 ),
			$this->beleg( 2, array( 'datei_pfad' => 'a.pdf' ) ),
			$this->beleg( 3, array( 'datei_pfad' => 'b.pdf' ) ),
		);
		$plan = EuerPdfBelege::plan(
			$belege,
			function ( $datei ) {
				return 'a.pdf' === $datei
					? array( 'ok' => true, 'typ' => 'pdf', 'seiten' => 2, 'grund' => '', 'file' => '/x/a.pdf' )
					: array( 'ok' => false, 'typ' => 'pdf', 'seiten' => 0, 'grund' => 'PDF ist verschlüsselt', 'file' => '/x/b.pdf' );
			}
		);
		$this->assertSame( array( 'ohne_datei', 'angehaengt', 'nicht_einbettbar' ), array_column( $plan['zeilen'], 'status' ) );
		$this->assertSame( 1, $plan['zeilen'][1]['anlage'] );
		$this->assertSame( 'PDF ist verschlüsselt', $plan['zeilen'][2]['grund'] );
		$this->assertCount( 1, $plan['anlagen'] );
		$this->assertStringContainsString( 'Anlage 1 – B-2026-0002', $plan['anlagen'][0]['titel'] );
	}

	/* ---- PdfMerge ---- */

	public function test_pruefe_pdf_ok() {
		$p = PdfMerge::pruefe( $this->pdf_datei( 'beleg.pdf', 2 ) );
		$this->assertTrue( $p['ok'] );
		$this->assertSame( 'pdf', $p['typ'] );
		$this->assertSame( 2, $p['seiten'] );
	}

	public function test_pruefe_fehlende_und_kaputte_dateien() {
		$p = PdfMerge::pruefe( $this->dir . '/gibt-es-nicht.pdf' );
		$this->assertFalse( $p['ok'] );
		$this->assertNotSame( '', $p['grund'] );

		$kaputt = $this->dir . '/kaputt.pdf';
		file_put_contents( $kaputt, "%PDF-1.7\nkein gueltiger Inhalt\n" );
		$p = PdfMerge::pruefe( $kaputt );
		$this->assertFalse( $p['ok'] );
		$this->assertNotSame( '', $p['grund'] );

		$txt = $this->dir . '/x.txt';
		file_put_contents( $txt, 'hallo' );
		$this->assertFalse( PdfMerge::pruefe( $txt )['ok'] );
	}

	public function test_grund_kurz() {
		$this->assertStringContainsString( 'verschlüsselt', PdfMerge::grund_kurz( 'The document is encrypted' ) );
		$this->assertStringContainsString( 'zu neu', PdfMerge::grund_kurz( 'Compressed cross-reference streams are not supported' ) );
	}

	public function test_zusammenfuehren_pdf_jpeg_png() {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD fehlt' );
		}
		$haupt = (string) file_get_contents( $this->pdf_datei( 'haupt.pdf', 2 ) );
		$a_pdf = $this->pdf_datei( 'beleg.pdf', 3 );

		$img = imagecreatetruecolor( 120, 80 );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 200, 30, 30 ) );
		$jpg = $this->dir . '/foto.jpg';
		$png = $this->dir . '/foto.png';
		imagejpeg( $img, $jpg );
		imagepng( $img, $png );

		$ergebnis = PdfMerge::zusammenfuehren(
			$haupt,
			array(
				array( 'file' => $a_pdf, 'typ' => 'pdf', 'titel' => 'Anlage 1 – B-1' ),
				array( 'file' => $jpg, 'typ' => 'jpg', 'titel' => 'Anlage 2 – B-2' ),
				array( 'file' => $png, 'typ' => 'png', 'titel' => 'Anlage 3 – B-3' ),
			)
		);
		$this->assertSame( '%PDF', substr( $ergebnis, 0, 4 ) );

		$ziel = $this->dir . '/ergebnis.pdf';
		file_put_contents( $ziel, $ergebnis );
		$p = PdfMerge::pruefe( $ziel );
		$this->assertTrue( $p['ok'], $p['grund'] );
		$this->assertSame( 2 + 3 + 1 + 1, $p['seiten'] );
	}
}
