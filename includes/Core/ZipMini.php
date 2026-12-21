<?php
/**
 * Minimaler ZIP-Schreiber (ohne Kompression, ohne ZipArchive-Erweiterung).
 *
 * Reicht für Belegdateien, die ohnehin komprimiert sind (PDF, JPEG).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Baut ein ZIP im Speicher.
 */
class ZipMini {

	/**
	 * ZIP bauen.
	 *
	 * @param array $dateien Dateiname im ZIP => Inhalt.
	 * @return string ZIP-Inhalt.
	 */
	public static function bauen( array $dateien ) {
		$zeit  = time();
		$dos_t = ( ( (int) gmdate( 'H', $zeit ) ) << 11 ) | ( ( (int) gmdate( 'i', $zeit ) ) << 5 ) | ( (int) ( (int) gmdate( 's', $zeit ) / 2 ) );
		$dos_d = ( ( (int) gmdate( 'Y', $zeit ) - 1980 ) << 9 ) | ( ( (int) gmdate( 'n', $zeit ) ) << 5 ) | (int) gmdate( 'j', $zeit );

		$daten   = '';
		$zentral = '';
		$anzahl  = 0;
		foreach ( $dateien as $name => $inhalt ) {
			$name = str_replace( array( '\\', '/../', '../' ), '/', (string) $name );
			$crc  = (int) sprintf( '%u', crc32( $inhalt ) );
			$len  = strlen( $inhalt );
			$nl   = strlen( $name );
			$pos  = strlen( $daten );

			// Allgemeines Flag 0x0800: Dateiname ist UTF-8.
			$daten   .= pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $dos_t, $dos_d, $crc, $len, $len, $nl, 0 ) . $name . $inhalt;
			$zentral .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $dos_t, $dos_d, $crc, $len, $len, $nl, 0, 0, 0, 0, 0, $pos ) . $name;
			++$anzahl;
		}
		$ende = pack( 'VvvvvVVv', 0x06054b50, 0, 0, $anzahl, $anzahl, strlen( $zentral ), strlen( $daten ), 0 );
		return $daten . $zentral . $ende;
	}
}
