<?php
/**
 * EÜR-PDF: Ausgaben ohne Erlöskonten, Belegauswahl, Belegliste, PDFs und Bilder zusammenführen.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Core\PdfMerge;
use Lindenweg16\Core\ZipMini;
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
		PdfMerge::$runner = null;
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

	/** Ergebnis-Stub für plan(). */
	protected function stub( $ok, $extra = array() ) {
		return array_merge(
			array( 'ok' => $ok, 'typ' => 'pdf', 'seiten' => 2, 'grund' => '', 'teile' => $ok ? array( array( 'file' => '/x/a.pdf', 'typ' => 'pdf', 'tmp' => false ) ) : array(), 'via' => 'direkt', 'lesbar' => true, 'groesse' => 1000, 'file' => '/x/orig.pdf' ),
			$extra
		);
	}

	public function test_plan_gibt_jedem_beleg_genau_einen_verbleib() {
		$belege = array(
			$this->beleg( 1 ),
			$this->beleg( 2, array( 'datei_pfad' => 'ok.pdf' ) ),
			$this->beleg( 3, array( 'datei_pfad' => 'neu.pdf' ) ),
			$this->beleg( 4, array( 'datei_pfad' => 'weg.pdf' ) ),
			$this->beleg( 5, array( 'datei_pfad' => 'riesig.pdf' ) ),
			$this->beleg( 6, array( 'datei_pfad' => 'kaputt.pdf' ) ),
		);
		$map  = array(
			'ok.pdf'     => $this->stub( true, array( 'via' => 'qpdf' ) ),
			'neu.pdf'    => $this->stub( false, array( 'grund' => 'PDF-Format zu neu', 'file' => '/x/neu.pdf' ) ),
			'weg.pdf'    => $this->stub( false, array( 'grund' => 'Datei fehlt auf dem Server', 'lesbar' => false, 'groesse' => 0 ) ),
			'riesig.pdf' => $this->stub( false, array( 'grund' => 'zu groß', 'groesse' => PdfMerge::MAX_ZIP_DATEI + 1 ) ),
			'kaputt.pdf' => $this->stub( false, array( 'grund' => 'PDF nicht lesbar', 'file' => '/x/kaputt.pdf' ) ),
		);
		$plan = EuerPdfBelege::plan( $belege, function ( $d ) use ( $map ) { return $map[ $d ]; } );

		$this->assertSame( array( 'ohne_datei', 'angehaengt', 'im_zip', 'fehlt', 'nicht_verfuegbar', 'im_zip' ), array_column( $plan['zeilen'], 'status' ) );
		$this->assertSame( 'qpdf', $plan['zeilen'][1]['via'] );
		$this->assertSame( 1, $plan['zeilen'][1]['anlage'] );
		$this->assertCount( 1, $plan['anlagen'] );
		$this->assertStringContainsString( 'Anlage 1 – B-2026-0002', $plan['anlagen'][0]['titel'] );
		$this->assertSame( array( 'belege-nicht-eingebettet/B-2026-0003.pdf' => '/x/neu.pdf', 'belege-nicht-eingebettet/B-2026-0006.pdf' => '/x/kaputt.pdf' ), $plan['zip'] );
		foreach ( $plan['zeilen'] as $z ) {
			if ( in_array( $z['status'], array( 'fehlt', 'nicht_verfuegbar', 'im_zip' ), true ) ) {
				$this->assertNotSame( '', $z['grund'], 'Jede Ausnahme nennt einen Grund' );
			}
		}
	}

	public function test_plan_zip_gesamtgrenze() {
		$belege = array( $this->beleg( 1, array( 'datei_pfad' => 'a.pdf' ) ), $this->beleg( 2, array( 'datei_pfad' => 'b.pdf' ) ) );
		$gross  = PdfMerge::MAX_ZIP_DATEI - 1000;
		$plan   = EuerPdfBelege::plan( $belege, function () use ( $gross ) { return $this->stub( false, array( 'groesse' => $gross, 'grund' => 'zu neu' ) ); } );
		$this->assertSame( array( 'im_zip', 'nicht_verfuegbar' ), array_column( $plan['zeilen'], 'status' ) );
	}

	public function test_plan_zip_namen_sind_eindeutig() {
		$a = $this->beleg( 1, array( 'belegnummer' => 'X', 'datei_pfad' => 'a.pdf' ) );
		$b = $this->beleg( 2, array( 'belegnummer' => 'X', 'datei_pfad' => 'b.pdf' ) );
		$plan = EuerPdfBelege::plan( array( $a, $b ), function ( $d ) { return $this->stub( false, array( 'grund' => 'zu neu', 'file' => '/x/' . $d ) ); } );
		$this->assertCount( 2, $plan['zip'] );
	}

	/* ---- vorbereiten: jeder Fall ---- */

	public function test_vorbereiten_normales_pdf_direkt() {
		$v = PdfMerge::vorbereiten( $this->pdf_datei( 'beleg.pdf', 2 ) );
		$this->assertTrue( $v['ok'] );
		$this->assertSame( 'direkt', $v['via'] );
		$this->assertSame( 2, $v['seiten'] );
	}

	public function test_vorbereiten_datei_fehlt() {
		$v = PdfMerge::vorbereiten( $this->dir . '/gibt-es-nicht.pdf' );
		$this->assertFalse( $v['ok'] );
		$this->assertFalse( $v['lesbar'] );
		$this->assertStringContainsString( 'fehlt', $v['grund'] );
	}

	public function test_vorbereiten_leere_datei() {
		file_put_contents( $this->dir . '/leer.pdf', '' );
		$v = PdfMerge::vorbereiten( $this->dir . '/leer.pdf' );
		$this->assertFalse( $v['ok'] );
		$this->assertFalse( $v['lesbar'] );
		$this->assertStringContainsString( 'leer', $v['grund'] );
	}

	public function test_vorbereiten_beschaedigt_geht_ins_zip() {
		file_put_contents( $this->dir . '/kaputt.pdf', "%PDF-1.7\nkein gueltiger Inhalt\n" );
		PdfMerge::$runner = function () { return array( 127, '' ); };
		$v = PdfMerge::vorbereiten( $this->dir . '/kaputt.pdf' );
		$this->assertFalse( $v['ok'] );
		$this->assertTrue( $v['lesbar'] );
		$this->assertNotSame( '', $v['grund'] );

		file_put_contents( $this->dir . '/x.jpg', 'kein bild' );
		$v = PdfMerge::vorbereiten( $this->dir . '/x.jpg' );
		$this->assertFalse( $v['ok'] );
		$this->assertTrue( $v['lesbar'] );
	}

	public function test_vorbereiten_zu_gross() {
		$f = $this->dir . '/gross.pdf';
		file_put_contents( $f, '%PDF-1.4' . str_repeat( ' ', PdfMerge::MAX_EINBETTEN ) );
		$v = PdfMerge::vorbereiten( $f );
		$this->assertFalse( $v['ok'] );
		$this->assertTrue( $v['lesbar'] );
		$this->assertStringContainsString( 'zu groß', $v['grund'] );
	}

	public function test_vorbereiten_pdf15_ohne_werkzeuge_geht_ins_zip() {
		PdfMerge::$runner = function () { return array( 127, '' ); };
		$v = PdfMerge::vorbereiten( __DIR__ . '/fixtures-euerpdf/pdf15-objektstroeme.pdf' );
		$this->assertFalse( $v['ok'] );
		$this->assertTrue( $v['lesbar'] );
		$this->assertStringContainsString( 'zu neu', $v['grund'] );
	}

	public function test_vorbereiten_ghostscript_als_zweiter_schritt() {
		$gut = $this->pdf_datei( 'gut.pdf', 2 );
		$befehle = array();
		PdfMerge::$runner = function ( $cmd ) use ( $gut, &$befehle ) {
			$befehle[] = $cmd;
			if ( 0 === strpos( $cmd, 'gs ' ) ) {
				preg_match( "/-sOutputFile='([^']+)'/", $cmd, $m );
				copy( $gut, $m[1] );
				return array( 0, '' );
			}
			return array( 127, '' ); // qpdf fehlt.
		};
		$v = PdfMerge::vorbereiten( __DIR__ . '/fixtures-euerpdf/pdf15-objektstroeme.pdf' );
		$this->assertTrue( $v['ok'] );
		$this->assertSame( 'ghostscript', $v['via'] );
		$this->assertCount( 2, $befehle );
		PdfMerge::aufraeumen( $v['teile'] );
		$this->assertFileDoesNotExist( $v['teile'][0]['file'] );
	}

	public function test_vorbereiten_ghostscript_fehlertext_zaehlt_als_misserfolg() {
		$gut = $this->pdf_datei( 'leer.pdf', 1 );
		PdfMerge::$runner = function ( $cmd ) use ( $gut ) {
			if ( 0 === strpos( $cmd, 'gs ' ) ) {
				preg_match( "/-sOutputFile='([^']+)'/", $cmd, $m );
				copy( $gut, $m[1] );
				return array( 0, "   **** This file requires a password for access.\n   **** Error: Couldn't initialise file." );
			}
			return array( 127, '' );
		};
		$v = PdfMerge::vorbereiten( __DIR__ . '/fixtures-euerpdf/pdf15-objektstroeme.pdf' );
		$this->assertFalse( $v['ok'], 'Eine leere Ersatzseite darf nie als Beleg gelten' );
		$this->assertTrue( $v['lesbar'] );
	}

	public function test_vorbereiten_werkzeug_liefert_unbrauchbares_pdf() {
		PdfMerge::$runner = function ( $cmd ) {
			preg_match( "/'([^']*lw16pdf[^']*)'/", $cmd, $m );
			file_put_contents( $m[1], 'Muell' );
			return array( 0, '' );
		};
		$v = PdfMerge::vorbereiten( __DIR__ . '/fixtures-euerpdf/pdf15-objektstroeme.pdf' );
		$this->assertFalse( $v['ok'] );
		$this->assertTrue( $v['lesbar'] );
	}

	public function test_vorbereiten_pdf15_mit_echtem_qpdf() {
		if ( ! $this->werkzeug( 'qpdf' ) ) {
			$this->markTestSkipped( 'qpdf nicht installiert' );
		}
		$v = PdfMerge::vorbereiten( __DIR__ . '/fixtures-euerpdf/pdf15-objektstroeme.pdf' );
		$this->assertTrue( $v['ok'], $v['grund'] );
		$this->assertSame( 'qpdf', $v['via'] );
		$this->assertSame( 2, $v['seiten'] );
		PdfMerge::aufraeumen( $v['teile'] );
	}

	public function test_vorbereiten_verschluesselt_mit_echtem_qpdf() {
		if ( ! $this->werkzeug( 'qpdf' ) ) {
			$this->markTestSkipped( 'qpdf nicht installiert' );
		}
		// Nur Besitzerkennwort: lässt sich entschlüsseln.
		$v = PdfMerge::vorbereiten( __DIR__ . '/fixtures-euerpdf/pdf-nur-besitzerkennwort.pdf' );
		$this->assertTrue( $v['ok'], $v['grund'] );
		PdfMerge::aufraeumen( $v['teile'] );

		// Mit Öffnungskennwort: geht nicht, Original kommt ins ZIP.
		$v = PdfMerge::vorbereiten( __DIR__ . '/fixtures-euerpdf/pdf-mit-kennwort.pdf' );
		$this->assertFalse( $v['ok'] );
		$this->assertTrue( $v['lesbar'] );
		$this->assertStringContainsString( 'verschlüsselt', $v['grund'] );
	}

	public function test_vorbereiten_pdf15_mit_echtem_ghostscript() {
		if ( ! $this->werkzeug( 'gs' ) ) {
			$this->markTestSkipped( 'Ghostscript nicht installiert' );
		}
		// qpdf absichtlich überspringen: nur gs verfügbar.
		PdfMerge::$runner = function ( $cmd ) {
			if ( 0 === strpos( $cmd, 'qpdf ' ) ) {
				return array( 127, '' );
			}
			exec( $cmd . ' 2>&1', $o, $rc ); // phpcs:ignore
			return array( $rc, implode( "\n", $o ) );
		};
		$v = PdfMerge::vorbereiten( __DIR__ . '/fixtures-euerpdf/pdf15-objektstroeme.pdf' );
		$this->assertTrue( $v['ok'], $v['grund'] );
		$this->assertSame( 'ghostscript', $v['via'] );
		$this->assertSame( 2, $v['seiten'] );
		PdfMerge::aufraeumen( $v['teile'] );
	}

	protected function werkzeug( $name ) {
		exec( 'command -v ' . escapeshellarg( $name ) . ' 2>/dev/null', $o, $rc ); // phpcs:ignore
		return 0 === $rc;
	}

	/* ---- Zusammenführen ---- */

	public function test_zusammenfuehren_pdf_jpeg_png() {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD fehlt' );
		}
		$haupt = (string) file_get_contents( $this->pdf_datei( 'haupt.pdf', 2 ) );

		$img = imagecreatetruecolor( 120, 80 );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 200, 30, 30 ) );
		$jpg = $this->dir . '/foto.jpg';
		$png = $this->dir . '/foto.png';
		imagejpeg( $img, $jpg );
		imagepng( $img, $png );

		$vor   = array(
			PdfMerge::vorbereiten( $this->pdf_datei( 'beleg.pdf', 3 ) ),
			PdfMerge::vorbereiten( $jpg ),
			PdfMerge::vorbereiten( $png ),
		);
		$anl = array();
		foreach ( $vor as $i => $v ) {
			$this->assertTrue( $v['ok'] );
			$anl[] = array( 'teile' => $v['teile'], 'titel' => 'Anlage ' . ( $i + 1 ) . ' – B-' . ( $i + 1 ) );
		}
		$this->assertSame( 'jpg', $vor[2]['teile'][0]['typ'], 'PNG wird zu JPEG' );

		$ergebnis = PdfMerge::zusammenfuehren( $haupt, $anl );
		foreach ( $vor as $v ) {
			PdfMerge::aufraeumen( $v['teile'] );
		}
		$this->assertFileDoesNotExist( $vor[2]['teile'][0]['file'] );
		$this->assertSame( '%PDF', substr( $ergebnis, 0, 4 ) );

		$ziel = $this->dir . '/ergebnis.pdf';
		file_put_contents( $ziel, $ergebnis );
		$p = PdfMerge::pruefe( $ziel );
		$this->assertTrue( $p['ok'], $p['grund'] );
		$this->assertSame( 2 + 3 + 1 + 1, $p['seiten'] );
	}

	public function test_zusammenfuehren_umgewandeltes_pdf15() {
		if ( ! $this->werkzeug( 'qpdf' ) ) {
			$this->markTestSkipped( 'qpdf nicht installiert' );
		}
		$v = PdfMerge::vorbereiten( __DIR__ . '/fixtures-euerpdf/pdf15-objektstroeme.pdf' );
		$this->assertTrue( $v['ok'] );
		$erg = PdfMerge::zusammenfuehren( (string) file_get_contents( $this->pdf_datei( 'haupt.pdf', 1 ) ), array( array( 'teile' => $v['teile'], 'titel' => 'Anlage 1' ) ) );
		PdfMerge::aufraeumen( $v['teile'] );
		file_put_contents( $this->dir . '/e.pdf', $erg );
		$this->assertSame( 3, PdfMerge::pruefe( $this->dir . '/e.pdf' )['seiten'] );
	}

	/* ---- ZIP ---- */

	public function test_zip_laesst_sich_mit_ziparchive_lesen() {
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'ZipArchive fehlt' );
		}
		$bin = '';
		for ( $i = 0; $i < 256; $i++ ) {
			$bin .= chr( $i );
		}
		$zip  = ZipMini::bauen( array( 'euer.pdf' => '%PDF-1.4 test', 'belege-nicht-eingebettet/B-2026-0005.pdf' => $bin, 'ä/ö.txt' => 'Umlaute' ) );
		$file = $this->dir . '/t.zip';
		file_put_contents( $file, $zip );
		$z = new ZipArchive();
		$this->assertTrue( true === $z->open( $file ) );
		$this->assertSame( 3, $z->numFiles );
		$this->assertSame( '%PDF-1.4 test', $z->getFromName( 'euer.pdf' ) );
		$this->assertSame( $bin, $z->getFromName( 'belege-nicht-eingebettet/B-2026-0005.pdf' ) );
		$this->assertSame( 'Umlaute', $z->getFromName( 'ä/ö.txt' ) );
		$z->close();
	}
}
