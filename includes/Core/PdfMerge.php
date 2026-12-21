<?php
/**
 * PDFs und Bilder zu einem PDF zusammenführen (FPDI/FPDF aus lib/).
 *
 * Wird nur beim EÜR-PDF-Export geladen. Die Bibliotheken liegen unverändert
 * unter lib/ (kein Composer zur Laufzeit).
 *
 * Grenzen der freien FPDI-Fassung: PDFs ab Version 1.5 mit komprimierter
 * Verweistabelle und verschlüsselte PDFs lassen sich nicht lesen. Solche
 * Dateien meldet pruefe() als nicht einbettbar, sie verschwinden nie still.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Prüft Belegdateien und führt sie mit dem Haupt-PDF zusammen.
 */
class PdfMerge {

	const SEITE_B = 595.28;
	const SEITE_H = 841.89;

	/**
	 * Bibliotheken laden.
	 *
	 * @return bool
	 */
	public static function load() {
		static $done = false;
		if ( $done ) {
			return true;
		}
		if ( ! class_exists( '\FPDF', false ) ) {
			require_once LW16_PLUGIN_DIR . 'lib/fpdf/fpdf.php';
		}
		spl_autoload_register(
			function ( $class ) {
				$prefix = 'setasign\\Fpdi\\';
				if ( 0 !== strncmp( $prefix, $class, strlen( $prefix ) ) ) {
					return;
				}
				$file = LW16_PLUGIN_DIR . 'lib/fpdi/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
				if ( file_exists( $file ) ) {
					require $file;
				}
			}
		);
		$done = true;
		return true;
	}

	/**
	 * Eine Belegdatei prüfen.
	 *
	 * @param string $file Pfad.
	 * @return array {ok, typ (pdf|jpg|png), seiten, grund}
	 */
	public static function pruefe( $file ) {
		$out = array( 'ok' => false, 'typ' => '', 'seiten' => 0, 'grund' => '' );

		if ( '' === (string) $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			$out['grund'] = __( 'Datei fehlt auf dem Server', 'lindenweg16' );
			return $out;
		}
		$kopf = (string) file_get_contents( $file, false, null, 0, 8 ); // phpcs:ignore

		if ( 0 === strncmp( $kopf, '%PDF', 4 ) ) {
			$out['typ'] = 'pdf';
			self::load();
			try {
				$p = new \setasign\Fpdi\Fpdi( 'P', 'pt' );
				$n = $p->setSourceFile( $file );
				for ( $i = 1; $i <= $n; $i++ ) {
					$p->importPage( $i );
				}
				$out['ok']     = $n > 0;
				$out['seiten'] = $n;
				if ( $n < 1 ) {
					$out['grund'] = __( 'PDF ohne Seiten', 'lindenweg16' );
				}
			} catch ( \Throwable $e ) {
				$out['grund'] = self::grund_kurz( $e->getMessage() );
			}
			return $out;
		}

		$info = @getimagesize( $file ); // phpcs:ignore
		if ( $info && IMAGETYPE_JPEG === $info[2] ) {
			$out['typ']    = 'jpg';
			$out['ok']     = true;
			$out['seiten'] = 1;
			return $out;
		}
		if ( $info && IMAGETYPE_PNG === $info[2] ) {
			$out['typ'] = 'png';
			if ( ! function_exists( 'imagecreatefrompng' ) ) {
				$out['grund'] = __( 'PNG ohne GD-Erweiterung nicht lesbar', 'lindenweg16' );
				return $out;
			}
			$out['ok']     = true;
			$out['seiten'] = 1;
			return $out;
		}
		$out['grund'] = __( 'Dateityp wird nicht unterstützt (nur PDF, JPEG, PNG)', 'lindenweg16' );
		return $out;
	}

	/**
	 * Haupt-PDF und Anlagen zu einem PDF zusammenführen.
	 *
	 * @param string $haupt  Inhalt des Haupt-PDFs.
	 * @param array  $anlagen Liste von {file, typ, titel}.
	 * @return string PDF-Inhalt.
	 * @throws \Exception Wenn das Haupt-PDF nicht lesbar ist.
	 */
	public static function zusammenfuehren( $haupt, array $anlagen ) {
		self::load();
		$pdf = new \setasign\Fpdi\Fpdi( 'P', 'pt' );
		$pdf->SetAutoPageBreak( false );
		$pdf->SetMargins( 0, 0, 0 );

		$n = $pdf->setSourceFile( \setasign\Fpdi\PdfParser\StreamReader::createByString( $haupt ) );
		for ( $i = 1; $i <= $n; $i++ ) {
			self::seite_uebernehmen( $pdf, $i, '' );
		}

		foreach ( $anlagen as $a ) {
			if ( 'pdf' === $a['typ'] ) {
				$m = $pdf->setSourceFile( $a['file'] );
				for ( $i = 1; $i <= $m; $i++ ) {
					$titel = $a['titel'] . ( $m > 1 ? ' – ' . sprintf( /* translators: 1: Seite, 2: Seitenzahl */ __( 'Seite %1$d/%2$d', 'lindenweg16' ), $i, $m ) : '' );
					self::seite_uebernehmen( $pdf, $i, $titel );
				}
			} else {
				self::bild_seite( $pdf, $a['file'], $a['typ'], $a['titel'] );
			}
		}
		return $pdf->Output( 'S' );
	}

	/**
	 * Seite aus der aktuellen Quelle übernehmen, optional mit Kopfzeile.
	 *
	 * @param \setasign\Fpdi\Fpdi $pdf   Ziel.
	 * @param int                 $nr    Seitennummer in der Quelle.
	 * @param string              $titel Kopfzeile oder leer.
	 */
	protected static function seite_uebernehmen( $pdf, $nr, $titel ) {
		$tpl  = $pdf->importPage( $nr );
		$size = $pdf->getTemplateSize( $tpl );
		$pdf->AddPage( $size['width'] > $size['height'] ? 'L' : 'P', array( $size['width'], $size['height'] ) );
		$pdf->useTemplate( $tpl );
		if ( '' !== $titel ) {
			self::kopfzeile( $pdf, $titel );
		}
	}

	/**
	 * Bild als eigene A4-Seite.
	 *
	 * @param \setasign\Fpdi\Fpdi $pdf   Ziel.
	 * @param string              $file  Pfad.
	 * @param string              $typ   jpg|png.
	 * @param string              $titel Kopfzeile.
	 */
	protected static function bild_seite( $pdf, $file, $typ, $titel ) {
		$tmp = '';
		if ( 'png' === $typ ) {
			// FPDF liest keine Interlaced-/16-Bit-PNG: über GD nach JPEG, Hintergrund weiß.
			$src = @imagecreatefrompng( $file ); // phpcs:ignore
			if ( ! $src ) {
				throw new \RuntimeException( 'PNG nicht lesbar' );
			}
			$w   = imagesx( $src );
			$h   = imagesy( $src );
			$dst = imagecreatetruecolor( $w, $h );
			imagefill( $dst, 0, 0, imagecolorallocate( $dst, 255, 255, 255 ) );
			imagecopy( $dst, $src, 0, 0, 0, 0, $w, $h );
			$tmp = tempnam( sys_get_temp_dir(), 'lw16png' );
			imagejpeg( $dst, $tmp, 90 );
			imagedestroy( $src );
			imagedestroy( $dst );
			$file = $tmp;
		}

		$info = @getimagesize( $file ); // phpcs:ignore
		$rand = 36;
		$top  = 40;
		$max_w = self::SEITE_B - 2 * $rand;
		$max_h = self::SEITE_H - $top - $rand;
		$iw    = $info ? max( 1, $info[0] ) : 1;
		$ih    = $info ? max( 1, $info[1] ) : 1;
		$f     = min( $max_w / $iw, $max_h / $ih );
		$w     = $iw * $f;
		$h     = $ih * $f;

		$pdf->AddPage( 'P', array( self::SEITE_B, self::SEITE_H ) );
		self::kopfzeile( $pdf, $titel );
		$pdf->Image( $file, $rand, $top, $w, $h, 'JPG' );
		if ( '' !== $tmp ) {
			@unlink( $tmp ); // phpcs:ignore
		}
	}

	/**
	 * Kleine Kopfzeile am oberen Rand.
	 *
	 * @param \setasign\Fpdi\Fpdi $pdf   Ziel.
	 * @param string              $titel Text (UTF-8).
	 */
	protected static function kopfzeile( $pdf, $titel ) {
		$txt = function_exists( 'iconv' ) ? (string) @iconv( 'UTF-8', 'windows-1252//TRANSLIT//IGNORE', $titel ) : $titel; // phpcs:ignore
		$pdf->SetFont( 'Helvetica', '', 7 );
		$pdf->SetTextColor( 110, 120, 130 );
		$pdf->SetXY( 20, 12 );
		$pdf->Cell( 0, 8, $txt );
	}

	/**
	 * Fehlermeldung der Bibliothek auf eine lesbare Kurzfassung kürzen.
	 *
	 * @param string $msg Meldung.
	 * @return string
	 */
	public static function grund_kurz( $msg ) {
		$msg = (string) $msg;
		if ( false !== stripos( $msg, 'encrypt' ) ) {
			return __( 'PDF ist verschlüsselt', 'lindenweg16' );
		}
		if ( false !== stripos( $msg, 'compression' ) || false !== stripos( $msg, 'cross-reference' ) || false !== stripos( $msg, 'xref' ) ) {
			return __( 'PDF-Format zu neu (komprimierte Verweistabelle, ab PDF 1.5)', 'lindenweg16' );
		}
		return __( 'PDF nicht lesbar', 'lindenweg16' ) . ': ' . mb_substr( $msg, 0, 80 );
	}
}
