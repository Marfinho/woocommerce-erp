<?php
/**
 * AMS-Fach zur Farbe einer Revision finden.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Bambu;

defined( 'ABSPATH' ) || exit;

/**
 * Wählt für eine automatisch geslicte Platte das AMS-Fach, dessen Material
 * und gemeldete Farbe zur Revision passen.
 *
 * Grundlage ist die Farbe, die das AMS je Fach meldet („color“, z. B.
 * FFFFFFFF). Die Bambu-Filament-ID („tray_info_idx“, z. B. GFA01) taugt
 * dafür nicht: Sie steht für eine Filamentsorte, nicht für eine Farbe –
 * Weiß, Beige und Lila tragen dieselbe ID.
 *
 * Ein Fach passt nur, wenn seine Farbe keiner anderen Farbe aus der Liste
 * näher ist als der gesuchten. Sonst gilt Beige (E8DBB7) als Weiß, weil der
 * reine Farbabstand dafür klein genug ist – live so passiert.
 *
 * Passen mehrere Fächer, gilt das erste (kleinste Fachnummer). Der Drucker
 * wechselt bei leerer Rolle selbst zur nächsten gleichen Rolle. Passt kein
 * Fach, gibt es kein Fach. Der Aufrufer startet den Druck dann nicht,
 * statt mit falscher Farbe zu drucken.
 */
class AmsTrayMatcher {

	/**
	 * Größter Farbabstand (RGB, euklidisch), der noch als „passt“ gilt.
	 */
	const MAX_DISTANCE = 90.0;

	/**
	 * Farbnamen, wie sie in Revisionen und Slicing-Profilen stehen.
	 */
	const NAMES = array(
		'weiss'      => 'FFFFFF',
		'weis'       => 'FFFFFF',
		'white'      => 'FFFFFF',
		'schwarz'    => '000000',
		'black'      => '000000',
		'grau'       => '8E9089',
		'gray'       => '8E9089',
		'grey'       => '8E9089',
		'silber'     => 'A6A9AA',
		'rot'        => 'C12E1F',
		'red'        => 'C12E1F',
		'blau'       => '0A2989',
		'blue'       => '0A2989',
		'dunkelblau' => '042F56',
		'hellblau'   => '5E9BD6',
		'gruen'      => '00AE42',
		'green'      => '00AE42',
		'gelb'       => 'F4EE2A',
		'yellow'     => 'F4EE2A',
		'orange'     => 'FF6A13',
		'beige'      => 'D3C5A3',
		'braun'      => '7D6556',
		'brown'      => '7D6556',
		'lila'       => 'AE96D4',
		'violett'    => '5E43B7',
		'purple'     => '5E43B7',
		'pink'       => 'F55A74',
		'rosa'       => 'F55A74',
	);

	/**
	 * Fach wählen.
	 *
	 * @param string $material  Material der Revision, z. B. PLA.
	 * @param string $color     Farbe der Revision: Name („weiß“), Hexwert
	 *                          („FFFFFF“) oder Bambu-Filament-ID.
	 * @param array  $ams_units AMS-Einheiten wie vom Drucker gemeldet
	 *                          (BambuPrinterRepository::ams_units()).
	 * @param array  $catalog   Optional: Filament-ID => Hexwert, für Farben,
	 *                          die als Filament-ID hinterlegt sind.
	 * @return array {tray: int|null, reason: string}
	 */
	public static function pick( $material, $color, array $ams_units, array $catalog = array() ) {
		$material = strtoupper( trim( (string) $material ) );
		$target   = self::color_hex( $color, $catalog );

		if ( null === $target ) {
			return array(
				'tray'   => null,
				'reason' => '' === trim( (string) $color )
					? __( 'In der Revision ist keine Farbe hinterlegt, deshalb lässt sich kein AMS-Fach wählen.', 'lindenweg16' )
					/* translators: %s: Farbe. */
					: sprintf( __( 'Die Farbe „%s“ ist unbekannt, deshalb lässt sich kein AMS-Fach wählen.', 'lindenweg16' ), (string) $color ),
			);
		}

		$scored = array();

		foreach ( $ams_units as $unit ) {
			if ( ! is_array( $unit ) ) {
				continue;
			}

			$unit_id = isset( $unit['id'] ) ? (int) $unit['id'] : 0;

			foreach ( (array) ( isset( $unit['trays'] ) ? $unit['trays'] : array() ) as $tray ) {
				if ( ! is_array( $tray ) ) {
					continue;
				}

				$type = isset( $tray['type'] ) ? strtoupper( trim( (string) $tray['type'] ) ) : '';
				$hex  = isset( $tray['color'] ) ? self::normalize_hex( (string) $tray['color'] ) : null;

				// Leeres Fach, anderes Material oder sicher leere Rolle.
				if ( '' === $type || $type !== $material || null === $hex ) {
					continue;
				}
				if ( isset( $tray['remain'] ) && null !== $tray['remain'] && '' !== $tray['remain'] && 0 === (int) $tray['remain'] ) {
					continue;
				}

				if ( self::is_other_color( $target, $hex ) ) {
					continue;
				}

				$scored[] = array(
					'tray'     => $unit_id * 4 + ( isset( $tray['id'] ) ? (int) $tray['id'] : 0 ),
					'distance' => self::distance( $target, $hex ),
				);
			}
		}

		// Nur Fächer in passender Farbe, davon das erste.
		$scored = array_values(
			array_filter(
				$scored,
				static function ( $row ) {
					return $row['distance'] <= self::MAX_DISTANCE;
				}
			)
		);
		usort(
			$scored,
			static function ( $a, $b ) {
				return $a['tray'] <=> $b['tray'];
			}
		);

		if ( ! $scored ) {
			return array(
				'tray'   => null,
				/* translators: 1: Material, 2: Farbe. */
				'reason' => sprintf( __( 'Im AMS liegt kein %1$s in der Farbe „%2$s“.', 'lindenweg16' ), $material, (string) $color ),
			);
		}

		return array( 'tray' => (int) $scored[0]['tray'], 'reason' => '' );
	}

	/**
	 * Liegt die Fachfarbe näher an einer anderen bekannten Farbe?
	 *
	 * @param string $target Gesuchte Farbe (RRGGBB).
	 * @param string $hex    Farbe des Fachs (RRGGBB).
	 * @return bool
	 */
	protected static function is_other_color( $target, $hex ) {
		$own = self::distance( $target, $hex );

		foreach ( self::NAMES as $other ) {
			if ( self::distance( $other, $hex ) < $own ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hexwert (RRGGBB) zu einer Farbangabe.
	 *
	 * @param string $color   Name, Hexwert oder Filament-ID.
	 * @param array  $catalog Filament-ID => Hexwert.
	 * @return string|null
	 */
	public static function color_hex( $color, array $catalog = array() ) {
		$raw = trim( (string) $color );

		if ( '' === $raw ) {
			return null;
		}

		if ( preg_match( '/^#?[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/', $raw ) ) {
			return self::normalize_hex( $raw );
		}

		$key = strtolower( strtr( $raw, array( 'ß' => 'ss', 'ü' => 'ue', 'ö' => 'oe', 'ä' => 'ae', 'Ü' => 'ue', 'Ö' => 'oe', 'Ä' => 'ae' ) ) );
		$key = preg_replace( '/[^a-z]/', '', $key );

		if ( isset( self::NAMES[ $key ] ) ) {
			return self::NAMES[ $key ];
		}

		if ( isset( $catalog[ $raw ] ) ) {
			return self::normalize_hex( (string) $catalog[ $raw ] );
		}

		return null;
	}

	/**
	 * RRGGBB oder RRGGBBAA in Großbuchstaben RRGGBB.
	 *
	 * @param string $hex Eingabe.
	 * @return string|null
	 */
	protected static function normalize_hex( $hex ) {
		$hex = ltrim( trim( (string) $hex ), '#' );

		if ( ! preg_match( '/^[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/', $hex ) ) {
			return null;
		}

		return strtoupper( substr( $hex, 0, 6 ) );
	}

	/**
	 * Abstand zweier Farben im RGB-Raum.
	 *
	 * @param string $a RRGGBB.
	 * @param string $b RRGGBB.
	 * @return float
	 */
	protected static function distance( $a, $b ) {
		$sum = 0;

		for ( $i = 0; $i < 3; $i++ ) {
			$d    = hexdec( substr( $a, $i * 2, 2 ) ) - hexdec( substr( $b, $i * 2, 2 ) );
			$sum += $d * $d;
		}

		return sqrt( $sum );
	}
}
