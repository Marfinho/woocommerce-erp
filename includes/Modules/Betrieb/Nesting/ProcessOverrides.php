<?php
/**
 * Feste Vorgaben für das Prozessprofil beim automatischen Slicen.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Nesting;

defined( 'ABSPATH' ) || exit;

/**
 * Reine Logik, ohne Datenbank.
 *
 * Das ERP ordnet die Teile einer Platte selbst an, mit 5 mm Abstand. Ein
 * Brim (Standard in OrcaSlicer und Bambu Studio: „auto_brim“, 5 mm breit)
 * füllt diesen Abstand. Die Brims benachbarter Teile wachsen dann
 * zusammen, und die Teile kleben aneinander (live so gesehen am
 * 12.12.2026 bei zwei MFA auf einer Platte). Deshalb schaltet das ERP
 * den Brim im ausgelieferten Prozessprofil ab.
 *
 * Der Wert steht im obersten Profil. Der Slicing-Worker löst „inherits“
 * auf und lässt dabei die Werte des obersten Profils gewinnen.
 *
 * Dazu kommen die Einstellungen, die im ERP je Slicing-Profil gepflegt
 * werden (ProcessSettings). Sie gewinnen gegen die feste Vorgabe: Wer im
 * ERP einen Brim einstellt, bekommt ihn. Einstellungen je Drucker
 * gewinnen wiederum gegen die des Profils.
 */
class ProcessOverrides {

	/**
	 * Vorgaben für das Prozessprofil eines Slicing-Profils.
	 *
	 * @param int    $profile_id Slicing-Profil (0 = nur feste Vorgaben).
	 * @param string $printer_id Drucker-ID ('' = keine Druckereinstellungen).
	 *                           Die Einstellungen des Druckers gewinnen gegen die des Profils.
	 * @param string $quality    Qualitätsstufe der Platte ('' = Standard). Sie gewinnt gegen
	 *                           Profil und Drucker, weil sie nur das ändert, was die Stufe braucht.
	 * @return array<string,string>
	 */
	public static function values( $profile_id = 0, $printer_id = '', $quality = '', array $extra = array() ) {
		$values = array_merge(
			array( 'brim_type' => 'no_brim' ),
			ProcessSettings::for_profile( $profile_id ),
			ProcessSettings::for_printer( $printer_id ),
			ProcessSettings::for_quality( $quality ),
			array_intersect_key( array_map( 'strval', $extra ), ProcessSettings::fields() )
		);

		return function_exists( 'apply_filters' ) ? (array) apply_filters( 'lw16_slicing_process_overrides', $values, (int) $profile_id, (string) $printer_id ) : $values;
	}

	/**
	 * Prozessprofil (JSON-Text) mit den Vorgaben versehen.
	 *
	 * @param string $json       Profilinhalt.
	 * @param int    $profile_id Slicing-Profil (0 = nur feste Vorgaben).
	 * @param string $printer_id Drucker-ID ('' = keine Druckereinstellungen).
	 * @param string $quality    Qualitätsstufe der Platte ('' = Standard).
	 * @return string Unveränderter Text, wenn das Profil kein JSON-Objekt ist
	 *                oder schon alle Vorgaben trägt.
	 */
	public static function apply_to_profile( $json, $profile_id = 0, $printer_id = '', $quality = '', array $extra = array() ) {
		// Als Objekt dekodieren: Ein leeres Objekt {} bliebe sonst nicht erhalten.
		$data = json_decode( (string) $json );

		if ( ! is_object( $data ) ) {
			return (string) $json;
		}

		$changed = false;
		foreach ( self::values( $profile_id, $printer_id, $quality, $extra ) as $key => $value ) {
			if ( ! isset( $data->$key ) || $data->$key !== $value ) {
				$data->$key = $value;
				$changed    = true;
			}
		}

		if ( ! $changed ) {
			return (string) $json;
		}

		return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
