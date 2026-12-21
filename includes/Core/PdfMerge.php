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

	/** Größte Datei, die ins PDF eingebettet wird (Byte). */
	const MAX_EINBETTEN = 15728640;
	/** Größte Datei, die ins ZIP kommt (Byte). */
	const MAX_ZIP_DATEI = 26214400;
	/** Summe aller Originale im ZIP (Byte). */
	const MAX_ZIP_GESAMT = 41943040;
	/** Größtes Bild (Pixel), das eingebettet wird. */
	const MAX_PIXEL = 40000000;

	/**
	 * Ersatz für exec() in Tests: function( string $befehl ): array( int $rc, string $ausgabe ).
	 *
	 * @var callable|null
	 */
	public static $runner = null;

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
		if ( $info && ( IMAGETYPE_JPEG === $info[2] || IMAGETYPE_PNG === $info[2] ) && $info[0] * $info[1] > self::MAX_PIXEL ) {
			$out['typ']   = IMAGETYPE_JPEG === $info[2] ? 'jpg' : 'png';
			$out['grund'] = sprintf( /* translators: %d: Megapixel */ __( 'Bild zu groß zum Einbetten (%d Megapixel)', 'lindenweg16' ), (int) round( $info[0] * $info[1] / 1000000 ) );
			return $out;
		}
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
	 * Belegdatei für das PDF vorbereiten: direkt, sonst umgewandelt.
	 *
	 * Rückfallkette: 1. FPDI direkt. 2. qpdf, dann Ghostscript schreiben das PDF in ein
	 * lesbares Format um, dann Imagick als Bilder (jeweils nur, wenn auf dem Server vorhanden).
	 * Sonst ok = false; ist die Datei lesbar, kommt das Original ins ZIP.
	 *
	 * @param string $file Pfad.
	 * @return array {ok, typ, seiten, grund, teile: [{file, typ, tmp}], via, lesbar, groesse}
	 */
	public static function vorbereiten( $file ) {
		$out = array( 'ok' => false, 'typ' => '', 'seiten' => 0, 'grund' => '', 'teile' => array(), 'via' => '', 'lesbar' => false, 'groesse' => 0 );

		if ( '' === (string) $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			$out['grund'] = __( 'Datei fehlt auf dem Server', 'lindenweg16' );
			return $out;
		}
		$out['groesse'] = (int) filesize( $file );
		if ( $out['groesse'] < 1 ) {
			$out['grund'] = __( 'Datei ist leer', 'lindenweg16' );
			return $out;
		}
		$out['lesbar'] = true;
		if ( $out['groesse'] > self::MAX_EINBETTEN ) {
			$out['grund'] = sprintf( /* translators: %d: Megabyte */ __( 'Datei zu groß zum Einbetten (%d MB)', 'lindenweg16' ), (int) ceil( $out['groesse'] / 1048576 ) );
			return $out;
		}

		$p = self::pruefe( $file );
		if ( $p['ok'] && 'png' === $p['typ'] ) {
			$tmp = self::png_nach_jpeg( $file );
			if ( '' === $tmp ) {
				$out['typ']   = 'png';
				$out['grund'] = __( 'PNG nicht lesbar', 'lindenweg16' );
				return $out;
			}
			$out = array_merge( $out, array( 'ok' => true, 'typ' => 'jpg', 'seiten' => 1, 'via' => 'direkt', 'teile' => array( array( 'file' => $tmp, 'typ' => 'jpg', 'tmp' => true ) ) ) );
			return $out;
		}
		if ( $p['ok'] ) {
			$out = array_merge( $out, array( 'ok' => true, 'typ' => $p['typ'], 'seiten' => $p['seiten'], 'via' => 'direkt', 'teile' => array( array( 'file' => $file, 'typ' => $p['typ'], 'tmp' => false ) ) ) );
			return $out;
		}
		$out['typ']   = $p['typ'];
		$out['grund'] = $p['grund'];

		if ( 'pdf' === $p['typ'] ) {
			$k = self::konvertiere( $file );
			if ( $k ) {
				$out = array_merge( $out, $k, array( 'ok' => true, 'grund' => '' ) );
			}
		}
		return $out;
	}

	/**
	 * Nicht lesbares PDF umwandeln. Jeder Schritt nur, wenn das Werkzeug da ist und klappt.
	 *
	 * @param string $file Pfad.
	 * @return array|null {typ, seiten, via, teile} oder null.
	 */
	protected static function konvertiere( $file ) {
		$in = escapeshellarg( $file );

		$werkzeuge = array(
			'qpdf'        => 'qpdf --decrypt --object-streams=disable %s %s',
			'ghostscript' => 'gs -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=pdfwrite -dCompatibilityLevel=1.4 -sOutputFile=%s %s',
		);
		foreach ( $werkzeuge as $name => $muster ) {
			$tmp = tempnam( sys_get_temp_dir(), 'lw16pdf' );
			if ( false === $tmp ) {
				continue;
			}
			$cmd = 'qpdf' === $name ? sprintf( $muster, $in, escapeshellarg( $tmp ) ) : sprintf( $muster, escapeshellarg( $tmp ), $in );
			$r   = self::run( $cmd );
			// qpdf meldet mit 3 „fertig mit Warnungen“.
			$gut = ( 0 === $r[0] || ( 'qpdf' === $name && 3 === $r[0] ) ) && is_file( $tmp ) && filesize( $tmp ) > 0;
			// Ghostscript meldet Fehler im Text und liefert trotzdem Rückgabewert 0 und ein leeres PDF
			// (z. B. bei Kennwort). Dann zählt der Versuch nicht, sonst stünde eine leere Seite im PDF.
			if ( 'ghostscript' === $name && preg_match( '/Error|password|No pages will be processed/i', (string) $r[1] ) ) {
				$gut = false;
			}
			if ( $gut ) {
				$p = self::pruefe( $tmp );
				if ( $p['ok'] ) {
					return array( 'typ' => 'pdf', 'seiten' => $p['seiten'], 'via' => $name, 'teile' => array( array( 'file' => $tmp, 'typ' => 'pdf', 'tmp' => true ) ) );
				}
			}
			@unlink( $tmp ); // phpcs:ignore
		}

		if ( class_exists( '\Imagick' ) ) {
			$teile = array();
			try {
				$im = new \Imagick();
				$im->setResolution( 150, 150 );
				$im->readImage( $file );
				$n = 0;
				foreach ( $im as $seite ) {
					if ( ++$n > 40 ) {
						break;
					}
					$seite->setImageBackgroundColor( 'white' );
					$seite->setImageAlphaChannel( \Imagick::ALPHACHANNEL_REMOVE );
					$seite->setImageFormat( 'jpeg' );
					$seite->setImageCompressionQuality( 85 );
					$tmp = tempnam( sys_get_temp_dir(), 'lw16img' );
					$seite->writeImage( 'jpeg:' . $tmp );
					$teile[] = array( 'file' => $tmp, 'typ' => 'jpg', 'tmp' => true );
				}
				$im->clear();
				if ( $teile ) {
					return array( 'typ' => 'jpg', 'seiten' => count( $teile ), 'via' => 'imagick', 'teile' => $teile );
				}
			} catch ( \Throwable $e ) {
				self::aufraeumen( $teile );
			}
		}
		return null;
	}

	/**
	 * Befehl ausführen (exec nur, wenn der Server es erlaubt).
	 *
	 * @param string $cmd Befehl.
	 * @return array {rc, ausgabe}; rc 127, wenn nicht ausführbar.
	 */
	protected static function run( $cmd ) {
		if ( null !== self::$runner ) {
			return call_user_func( self::$runner, $cmd );
		}
		$gesperrt = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		if ( ! function_exists( 'exec' ) || in_array( 'exec', $gesperrt, true ) ) {
			return array( 127, '' );
		}
		$ausgabe = array();
		$rc      = 127;
		@exec( $cmd . ' 2>&1', $ausgabe, $rc ); // phpcs:ignore
		return array( (int) $rc, implode( "\n", $ausgabe ) );
	}

	/**
	 * Temporäre Dateien löschen.
	 *
	 * @param array $teile Teile mit tmp = true werden gelöscht.
	 */
	public static function aufraeumen( array $teile ) {
		foreach ( $teile as $t ) {
			if ( ! empty( $t['tmp'] ) && is_file( $t['file'] ) ) {
				@unlink( $t['file'] ); // phpcs:ignore
			}
		}
	}

	/**
	 * Haupt-PDF und Anlagen zu einem PDF zusammenführen.
	 *
	 * @param string $haupt  Inhalt des Haupt-PDFs.
	 * @param array  $anlagen Liste von {teile: [{file, typ}], titel}.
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
			$gesamt = 0;
			foreach ( $a['teile'] as $t ) {
				$gesamt += 'pdf' === $t['typ'] ? 0 : 1;
			}
			$bild_nr = 0;
			foreach ( $a['teile'] as $t ) {
				if ( 'pdf' === $t['typ'] ) {
					$m = $pdf->setSourceFile( $t['file'] );
					for ( $i = 1; $i <= $m; $i++ ) {
						$titel = $a['titel'] . ( $m > 1 ? ' – ' . sprintf( /* translators: 1: Seite, 2: Seitenzahl */ __( 'Seite %1$d/%2$d', 'lindenweg16' ), $i, $m ) : '' );
						self::seite_uebernehmen( $pdf, $i, $titel );
					}
				} else {
					++$bild_nr;
					$titel = $a['titel'] . ( $gesamt > 1 ? ' – ' . sprintf( __( 'Seite %1$d/%2$d', 'lindenweg16' ), $bild_nr, $gesamt ) : '' );
					self::bild_seite( $pdf, $t['file'], $t['typ'], $titel );
				}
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
	}

	/**
	 * PNG über GD nach JPEG umwandeln (FPDF liest keine Interlaced-/16-Bit-PNG), Hintergrund weiß.
	 *
	 * @param string $file Pfad.
	 * @return string Pfad der temporären JPEG-Datei, leer bei Fehler.
	 */
	protected static function png_nach_jpeg( $file ) {
		if ( ! function_exists( 'imagecreatefrompng' ) ) {
			return '';
		}
		$src = @imagecreatefrompng( $file ); // phpcs:ignore
		if ( ! $src ) {
			return '';
		}
		$w   = imagesx( $src );
		$h   = imagesy( $src );
		$dst = imagecreatetruecolor( $w, $h );
		imagefill( $dst, 0, 0, imagecolorallocate( $dst, 255, 255, 255 ) );
		imagecopy( $dst, $src, 0, 0, 0, 0, $w, $h );
		$tmp = tempnam( sys_get_temp_dir(), 'lw16png' );
		$ok  = false !== $tmp && imagejpeg( $dst, $tmp, 90 );
		imagedestroy( $src );
		imagedestroy( $dst );
		if ( ! $ok ) {
			return '';
		}
		return $tmp;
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
