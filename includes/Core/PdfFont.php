<?php
/**
 * TrueType-Schrift für den PDF-Generator.
 *
 * Liest aus einer TTF-Datei nur, was ein PDF zum Einbetten braucht:
 * Maße aus head, hhea, OS/2 und post, die Breiten aus hmtx und die
 * Zuordnung Zeichen → Glyph aus cmap (Format 4).
 *
 * Gesetzt wird mit WinAnsiEncoding, also mit denselben Zeichen wie
 * Helvetica im Generator (Windows-1252). Das reicht für deutsche Texte.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Eine eingebettete TrueType-Schrift.
 */
class PdfFont {

	/**
	 * Inhalt der Datei.
	 *
	 * @var string
	 */
	public $data = '';

	/**
	 * Name ohne Leerzeichen, für /BaseFont.
	 *
	 * @var string
	 */
	public $name = '';

	/**
	 * Breite je Byte 32 bis 255 in 1/1000 der Schriftgröße.
	 *
	 * @var int[]
	 */
	public $widths = array();

	/**
	 * Maße für den Font-Descriptor, in 1/1000.
	 *
	 * @var array
	 */
	public $metrics = array();

	/**
	 * Schrift aus einer Datei laden.
	 *
	 * @param string $path Pfad zur TTF-Datei.
	 * @param string $name Name im PDF.
	 * @return PdfFont|null Null, wenn die Datei fehlt oder keine TrueType-Datei ist.
	 */
	public static function load( $path, $name ) {
		if ( ! is_readable( $path ) ) {
			return null;
		}

		$data = file_get_contents( $path ); // phpcs:ignore

		return false === $data ? null : self::parse( $data, $name );
	}

	/**
	 * Schrift aus den Bytes einer TTF-Datei lesen – reine Regel.
	 *
	 * @param string $data Inhalt der Datei.
	 * @param string $name Name im PDF.
	 * @return PdfFont|null
	 */
	public static function parse( $data, $name ) {
		if ( strlen( $data ) < 12 || "\x00\x01\x00\x00" !== substr( $data, 0, 4 ) ) {
			return null;
		}

		$tables = array();
		$count  = self::u16( $data, 4 );

		for ( $i = 0; $i < $count; $i++ ) {
			$rec                         = 12 + 16 * $i;
			$tables[ substr( $data, $rec, 4 ) ] = self::u32( $data, $rec + 8 );
		}

		foreach ( array( 'head', 'hhea', 'hmtx', 'cmap', 'OS/2', 'post' ) as $tag ) {
			if ( ! isset( $tables[ $tag ] ) ) {
				return null;
			}
		}

		$head  = $tables['head'];
		$units = self::u16( $data, $head + 18 );
		$scale = 1000 / max( 1, $units );

		$hhea    = $tables['hhea'];
		$metrics = self::u16( $data, $hhea + 34 );
		$hmtx    = $tables['hmtx'];
		$os2     = $tables['OS/2'];
		$cmap    = self::cmap( $data, $tables['cmap'] );

		$font       = new self();
		$font->data = $data;
		$font->name = preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $name );

		$advance = function ( $glyph ) use ( $data, $hmtx, $metrics ) {
			$glyph = min( $glyph, $metrics - 1 );
			return self::u16( $data, $hmtx + 4 * $glyph );
		};

		for ( $byte = 32; $byte <= 255; $byte++ ) {
			$char  = self::cp1252( $byte );
			$glyph = null !== $char && isset( $cmap[ $char ] ) ? $cmap[ $char ] : 0;

			$font->widths[] = (int) round( $advance( $glyph ) * $scale );
		}

		$version   = self::u16( $data, $os2 );
		$cap       = $version >= 2 ? self::s16( $data, $os2 + 88 ) : self::s16( $data, $hhea + 4 );
		$italic    = self::s16( $data, $tables['post'] + 4 );

		$font->metrics = array(
			'ascent'  => (int) round( self::s16( $data, $hhea + 4 ) * $scale ),
			'descent' => (int) round( self::s16( $data, $hhea + 6 ) * $scale ),
			'cap'     => (int) round( $cap * $scale ),
			'bbox'    => array(
				(int) round( self::s16( $data, $head + 36 ) * $scale ),
				(int) round( self::s16( $data, $head + 38 ) * $scale ),
				(int) round( self::s16( $data, $head + 40 ) * $scale ),
				(int) round( self::s16( $data, $head + 42 ) * $scale ),
			),
			'italic'  => $italic,
			'weight'  => self::u16( $data, $os2 + 4 ),
		);

		return $font;
	}

	/**
	 * Breite eines Texts in pt – reine Regel.
	 *
	 * @param string $latin    Text in Windows-1252.
	 * @param float  $size     Schriftgröße.
	 * @param float  $tracking Sperrung je Zeichen in pt.
	 * @return float
	 */
	public function width( $latin, $size, $tracking = 0.0 ) {
		$sum = 0;
		$len = strlen( $latin );

		for ( $i = 0; $i < $len; $i++ ) {
			$byte = ord( $latin[ $i ] );
			$sum += $byte >= 32 ? $this->widths[ $byte - 32 ] : 0;
		}

		return $sum * (float) $size / 1000 + $len * (float) $tracking;
	}

	/**
	 * Zeichen → Glyph aus der Unicode-Tabelle (Format 4).
	 *
	 * @param string $data   Datei.
	 * @param int    $offset Beginn der cmap-Tabelle.
	 * @return array Unicode → Glyph.
	 */
	protected static function cmap( $data, $offset ) {
		$count = self::u16( $data, $offset + 2 );
		$sub   = null;

		for ( $i = 0; $i < $count; $i++ ) {
			$rec      = $offset + 4 + 8 * $i;
			$platform = self::u16( $data, $rec );
			$encoding = self::u16( $data, $rec + 2 );
			$start    = $offset + self::u32( $data, $rec + 4 );

			if ( 4 === self::u16( $data, $start ) && ( ( 3 === $platform && 1 === $encoding ) || 0 === $platform ) ) {
				$sub = $start;
				break;
			}
		}

		if ( null === $sub ) {
			return array();
		}

		$segs   = self::u16( $data, $sub + 6 ) / 2;
		$ends   = $sub + 14;
		$starts = $ends + 2 * $segs + 2;
		$deltas = $starts + 2 * $segs;
		$ranges = $deltas + 2 * $segs;
		$map    = array();

		for ( $s = 0; $s < $segs; $s++ ) {
			$end   = self::u16( $data, $ends + 2 * $s );
			$first = self::u16( $data, $starts + 2 * $s );
			$delta = self::u16( $data, $deltas + 2 * $s );
			$range = self::u16( $data, $ranges + 2 * $s );

			// Nur der Bereich, den Windows-1252 überhaupt erreicht.
			if ( $first > 0x2122 ) {
				continue;
			}

			for ( $c = $first; $c <= min( $end, 0x2122 ); $c++ ) {
				if ( 0 === $range ) {
					$glyph = ( $c + $delta ) & 0xFFFF;
				} else {
					$at    = $ranges + 2 * $s + $range + 2 * ( $c - $first );
					$glyph = self::u16( $data, $at );
					$glyph = 0 === $glyph ? 0 : ( $glyph + $delta ) & 0xFFFF;
				}

				if ( $glyph ) {
					$map[ $c ] = $glyph;
				}
			}
		}

		return $map;
	}

	/**
	 * Unicode eines Bytes in Windows-1252.
	 *
	 * @param int $byte 32 bis 255.
	 * @return int|null
	 */
	protected static function cp1252( $byte ) {
		static $high = array(
			0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020,
			0x87 => 0x2021, 0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152,
			0x8E => 0x017D, 0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022,
			0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A,
			0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178,
		);

		if ( $byte < 0x80 || $byte >= 0xA0 ) {
			return $byte;
		}

		return isset( $high[ $byte ] ) ? $high[ $byte ] : null;
	}

	protected static function u16( $data, $at ) {
		return ( ord( $data[ $at ] ) << 8 ) | ord( $data[ $at + 1 ] );
	}

	protected static function s16( $data, $at ) {
		$v = self::u16( $data, $at );
		return $v >= 0x8000 ? $v - 0x10000 : $v;
	}

	protected static function u32( $data, $at ) {
		return ( self::u16( $data, $at ) << 16 ) | self::u16( $data, $at + 2 );
	}
}
