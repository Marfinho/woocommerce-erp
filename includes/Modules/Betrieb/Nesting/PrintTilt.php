<?php
/**
 * Kippen um X, dann um Y, vor der Drehung auf dem Druckbett.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Nesting;

final class PrintTilt {

	/**
	 * Grad von -180 bis 180. Ältere Positionen haben keine Kippwinkel.
	 *
	 * @param array $item Position aus der Planung oder einer gespeicherten Platte.
	 * @return float[]|null Winkel um X und Y, oder null bei ungültiger Eingabe.
	 */
	public static function from_item( array $item ) {
		$angles = array();
		foreach ( array( 'tilt_x', 'tilt_y' ) as $axis ) {
			$value = $item[ $axis ] ?? 0;
			if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) || $value < -180 || $value > 180 ) {
				return null;
			}
			$angle    = round( (float) $value, 6 );
			$angles[] = 0.0 === $angle ? 0 : $angle;
		}
		return $angles;
	}

	/**
	 * Kennung der konkreten Projektdatei, auch wenn sie in derselben Revision ersetzt wird.
	 *
	 * @param array|null $revision Artikelrevision.
	 * @return string Leer, wenn keine Projekt-3MF hinterlegt ist.
	 */
	public static function model_key( $revision ) {
		if ( empty( $revision['model_file'] ) || 'modell' !== ( $revision['model_kind'] ?? '' ) ) {
			return '';
		}

		return hash( 'sha256', $revision['id'] . '|' . $revision['model_file'] );
	}

	/**
	 * Gespeicherte Ausrichtung. Ohne Vorgabe gilt die ursprüngliche Lage.
	 *
	 * @param array $revision Artikelrevision.
	 * @return array{tilt_x:float,tilt_y:float}
	 */
	public static function saved_angles( array $revision ) {
		return array(
			'tilt_x' => (float) ( $revision['print_tilt_x'] ?? 0 ),
			'tilt_y' => (float) ( $revision['print_tilt_y'] ?? 0 ),
		);
	}

	/**
	 * Rotationsmatrix im 3MF-Format. Die optionale Z-Drehung folgt X und Y.
	 *
	 * @param float[] $tilt Kippwinkel in Grad.
	 * @param float $yaw  Drehung auf dem Bett in Grad.
	 * @return float[] Matrix ohne Translation.
	 */
	public static function rotation( array $tilt, $yaw = 0 ) {
		list( $x, $y ) = array_map( 'deg2rad', $tilt );
		$z = deg2rad( $yaw );
		$cx = cos( $x );
		$sx = sin( $x );
		$cy = cos( $y );
		$sy = sin( $y );
		$cz = cos( $z );
		$sz = sin( $z );

		return array(
			$cy * $cz, $cy * $sz, -$sy,
			$sx * $sy * $cz - $cx * $sz, $sx * $sy * $sz + $cx * $cz, $sx * $cy,
			$cx * $sy * $cz + $sx * $sz, $cx * $sy * $sz - $sx * $cz, $cx * $cy,
		);
	}

	/**
	 * Eckpunkte für den Umriss und die Berechnung des Auflagepunkts kippen.
	 *
	 * @param array $vertices Eckpunkte des Modells.
	 * @param float[] $tilt     Kippwinkel in Grad.
	 * @return array Eckpunkte in der Druckorientierung.
	 */
	public static function vertices( array $vertices, array $tilt ) {
		return array( 0, 0 ) === $tilt ? $vertices : MeshOutline::apply_transform(
			$vertices,
			implode( ' ', array_map( static fn( $v ) => sprintf( '%.12F', $v ), self::rotation( $tilt ) ) ) . ' 0 0 0'
		);
	}
}
