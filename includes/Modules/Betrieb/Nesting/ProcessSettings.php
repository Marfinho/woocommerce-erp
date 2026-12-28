<?php
/**
 * Slicer-Einstellungen, die im ERP je Slicing-Profil gepflegt werden.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Nesting;

defined( 'ABSPATH' ) || exit;

/**
 * Eine kleine, feste Auswahl an Werten des Prozessprofils (Brim, Infill,
 * Wände, Schichten, Stützen). Das ERP speichert sie je Slicing-Profil in
 * einer Option und setzt sie beim Ausliefern des Prozessprofils an den
 * Slicing-Worker ein (siehe ProcessOverrides). Die hochgeladene
 * Profildatei bleibt unverändert, und der Worker auf dem Pi braucht kein
 * Update.
 *
 * Schlüssel und Auswahlwerte entsprechen OrcaSlicer
 * (src/libslic3r/PrintConfig.cpp, geprüft am 12.12.2026 auf main).
 * OrcaSlicer speichert alle Werte eines Profils als Text.
 */
class ProcessSettings {

	/** Option mit allen Einstellungen: Profil-ID => Schlüssel => Wert. */
	const OPTION = 'lw16_slicing_process_settings';

	/** Option mit den Einstellungen je Drucker: printer_id => Schlüssel => Wert. */
	const PRINTER_OPTION = 'lw16_slicing_printer_settings';

	/** Option mit den Einstellungen je Qualitätsstufe: Stufe => Schlüssel => Wert. */
	const QUALITY_OPTION = 'lw16_slicing_quality_settings';

	/**
	 * Qualitätsstufen eines Artikels (Revision). Leer = Standard, es gilt das
	 * Slicing-Profil. Eine Platte druckt nur Artikel einer Stufe, weil ein
	 * Prozessprofil nur eine Schichthöhe kennt.
	 *
	 * @return array<string,string> Schlüssel => Name.
	 */
	public static function qualities() {
		return array(
			'fein' => __( 'Fein (Überhänge)', 'lindenweg16' ),
		);
	}

	/**
	 * Vorgaben der Stufen, solange im ERP nichts anderes gespeichert ist.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function quality_defaults() {
		return array(
			'fein' => array( 'layer_height' => '0.12' ),
		);
	}

	/**
	 * Auswahlliste für die Artikelmaske.
	 *
	 * @return array<int,array{value:string,label:string}>
	 */
	public static function quality_options() {
		$out = array();

		foreach ( self::qualities() as $key => $label ) {
			$out[] = array( 'value' => $key, 'label' => $label );
		}

		return $out;
	}

	/**
	 * Stufe prüfen: unbekannt oder leer wird zu '' (Standard).
	 *
	 * @param mixed $quality Eingabe.
	 * @return string
	 */
	public static function clean_quality( $quality ) {
		$quality = is_scalar( $quality ) ? (string) $quality : '';

		return isset( self::qualities()[ $quality ] ) ? $quality : '';
	}

	/**
	 * Eigene Slicer-Werte einer Revision prüfen und als JSON-Text speichern.
	 *
	 * @param mixed $raw JSON-Text oder Liste Schlüssel => Wert.
	 * @return array{json:string,errors:string[]} Leerer Text = keine eigenen Werte.
	 */
	public static function clean_revision( $raw ) {
		$data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;

		if ( ! is_array( $data ) || ! $data ) {
			return array( 'json' => '', 'errors' => array() );
		}

		$result = self::clean( $data );

		if ( ! $result['values'] ) {
			return array( 'json' => '', 'errors' => $result['errors'] );
		}

		ksort( $result['values'] );

		return array( 'json' => (string) wp_json_encode( $result['values'], JSON_UNESCAPED_UNICODE ), 'errors' => $result['errors'] );
	}

	/**
	 * Gespeicherte Werte einer Revision (nur bekannte Schlüssel).
	 *
	 * @param mixed $json JSON-Text aus der Revision.
	 * @return array<string,string>
	 */
	public static function decode_revision( $json ) {
		$data = json_decode( (string) $json, true );

		return is_array( $data ) ? array_map( 'strval', array_intersect_key( $data, self::fields() ) ) : array();
	}

	/**
	 * Gespeicherte Einstellungen einer Stufe (sonst die Vorgaben).
	 *
	 * @param string $quality Stufe.
	 * @return array<string,string>
	 */
	public static function for_quality( $quality ) {
		$quality = self::clean_quality( $quality );

		if ( '' === $quality ) {
			return array();
		}

		$all = function_exists( 'get_option' ) ? get_option( self::QUALITY_OPTION, array() ) : array();

		if ( is_array( $all ) && isset( $all[ $quality ] ) && is_array( $all[ $quality ] ) ) {
			return array_map( 'strval', array_intersect_key( $all[ $quality ], self::fields() ) );
		}

		$defaults = self::quality_defaults();

		return isset( $defaults[ $quality ] ) ? $defaults[ $quality ] : array();
	}

	/**
	 * Einstellungen einer Stufe speichern. Eine leere Liste bleibt leer
	 * (die Vorgaben gelten dann nicht mehr).
	 *
	 * @param string               $quality Stufe.
	 * @param array<string,string> $values  Geprüfte Werte aus clean().
	 */
	public static function save_quality( $quality, array $values ) {
		$quality = self::clean_quality( $quality );

		if ( '' === $quality ) {
			return;
		}

		$all = get_option( self::QUALITY_OPTION, array() );
		$all = is_array( $all ) ? $all : array();

		$all[ $quality ] = $values;

		update_option( self::QUALITY_OPTION, $all, false );
	}

	/**
	 * Erlaubte Felder.
	 *
	 * type: enum, int, float, percent, bool.
	 *
	 * @return array<string,array>
	 */
	public static function fields() {
		return array(
			'brim_type'             => array(
				'type'    => 'enum',
				'label'   => __( 'Brim', 'lindenweg16' ),
				'options' => array(
					'no_brim'    => __( 'Kein Brim', 'lindenweg16' ),
					'auto_brim'  => __( 'Automatisch', 'lindenweg16' ),
					'outer_only' => __( 'Nur außen', 'lindenweg16' ),
					'brim_ears'  => __( 'Brim-Ohren (nur an Ecken)', 'lindenweg16' ),
				),
			),
			'brim_width'            => array( 'type' => 'float', 'label' => __( 'Brim-Breite', 'lindenweg16' ), 'unit' => 'mm', 'min' => 0, 'max' => 20 ),
			'sparse_infill_density' => array( 'type' => 'percent', 'label' => __( 'Infill-Dichte', 'lindenweg16' ), 'unit' => '%', 'min' => 0, 'max' => 100 ),
			'sparse_infill_pattern' => array(
				'type'    => 'enum',
				'label'   => __( 'Infill-Muster', 'lindenweg16' ),
				'options' => array(
					'grid'          => __( 'Gitter', 'lindenweg16' ),
					'gyroid'        => __( 'Gyroid', 'lindenweg16' ),
					'cubic'         => __( 'Kubisch', 'lindenweg16' ),
					'adaptivecubic' => __( 'Adaptiv kubisch', 'lindenweg16' ),
					'triangles'     => __( 'Dreiecke', 'lindenweg16' ),
					'honeycomb'     => __( 'Waben', 'lindenweg16' ),
					'rectilinear'   => __( 'Geradlinig', 'lindenweg16' ),
					'line'          => __( 'Linien', 'lindenweg16' ),
					'crosshatch'    => __( 'Kreuzschraffur', 'lindenweg16' ),
					'lightning'     => __( 'Blitz', 'lindenweg16' ),
				),
			),
			'wall_loops'            => array( 'type' => 'int', 'label' => __( 'Wände (Anzahl)', 'lindenweg16' ), 'min' => 1, 'max' => 10 ),
			'top_shell_layers'      => array( 'type' => 'int', 'label' => __( 'Deckschichten oben', 'lindenweg16' ), 'min' => 0, 'max' => 30 ),
			'bottom_shell_layers'   => array( 'type' => 'int', 'label' => __( 'Bodenschichten unten', 'lindenweg16' ), 'min' => 0, 'max' => 30 ),
			'layer_height'          => array( 'type' => 'float', 'label' => __( 'Schichthöhe', 'lindenweg16' ), 'unit' => 'mm', 'min' => 0.05, 'max' => 0.35 ),
			'zaa_enabled'           => array(
				'type'    => 'enum',
				'label'   => __( 'Z-Contouring', 'lindenweg16' ),
				'options' => array(
					'0' => __( 'Aus', 'lindenweg16' ),
					'1' => __( 'An', 'lindenweg16' ),
				),
			),
			'ironing_type'          => array(
				'type'    => 'enum',
				'label'   => __( 'Glätten (Ironing)', 'lindenweg16' ),
				'options' => array(
					'no ironing' => __( 'Aus', 'lindenweg16' ),
					'top'        => __( 'Alle Deckflächen', 'lindenweg16' ),
					'topmost'    => __( 'Nur oberste Fläche', 'lindenweg16' ),
					'solid'      => __( 'Alle festen Schichten', 'lindenweg16' ),
				),
			),
			'ironing_flow'          => array( 'type' => 'percent', 'label' => __( 'Glätten: Materialmenge', 'lindenweg16' ), 'unit' => '%', 'min' => 0, 'max' => 100 ),
			'ironing_spacing'       => array( 'type' => 'float', 'label' => __( 'Glätten: Linienabstand', 'lindenweg16' ), 'unit' => 'mm', 'min' => 0.05, 'max' => 1 ),
			'ironing_speed'         => array( 'type' => 'float', 'label' => __( 'Glätten: Tempo', 'lindenweg16' ), 'unit' => 'mm/s', 'min' => 5, 'max' => 200 ),
			'ironing_angle'         => array( 'type' => 'float', 'label' => __( 'Glätten: Winkel zur Deckschicht', 'lindenweg16' ), 'unit' => '°', 'min' => 0, 'max' => 359 ),
			'seam_position'         => array(
				'type'    => 'enum',
				'label'   => __( 'Nahtposition', 'lindenweg16' ),
				'options' => array(
					'nearest'      => __( 'Nächste', 'lindenweg16' ),
					'aligned'      => __( 'Ausgerichtet', 'lindenweg16' ),
					'aligned_back' => __( 'Ausgerichtet, hinten', 'lindenweg16' ),
					'back'         => __( 'Hinten', 'lindenweg16' ),
					'random'       => __( 'Zufällig', 'lindenweg16' ),
				),
			),
			'outer_wall_speed'      => array( 'type' => 'float', 'label' => __( 'Tempo Außenwand', 'lindenweg16' ), 'unit' => 'mm/s', 'min' => 10, 'max' => 500 ),
			'enable_overhang_speed' => array(
				'type'    => 'enum',
				'label'   => __( 'Tempo an Überhängen bremsen', 'lindenweg16' ),
				'options' => array(
					'0' => __( 'Aus', 'lindenweg16' ),
					'1' => __( 'An', 'lindenweg16' ),
				),
			),
			'overhang_1_4_speed'    => array( 'type' => 'float', 'label' => __( 'Tempo Überhang 10–25 %', 'lindenweg16' ), 'unit' => 'mm/s', 'min' => 0, 'max' => 500 ),
			'overhang_2_4_speed'    => array( 'type' => 'float', 'label' => __( 'Tempo Überhang 25–50 %', 'lindenweg16' ), 'unit' => 'mm/s', 'min' => 0, 'max' => 500 ),
			'overhang_3_4_speed'    => array( 'type' => 'float', 'label' => __( 'Tempo Überhang 50–75 %', 'lindenweg16' ), 'unit' => 'mm/s', 'min' => 0, 'max' => 500 ),
			'overhang_4_4_speed'    => array( 'type' => 'float', 'label' => __( 'Tempo Überhang 75–100 %', 'lindenweg16' ), 'unit' => 'mm/s', 'min' => 0, 'max' => 500 ),
			'bridge_speed'          => array( 'type' => 'float', 'label' => __( 'Tempo Brücken', 'lindenweg16' ), 'unit' => 'mm/s', 'min' => 1, 'max' => 500 ),
			'enable_support'        => array(
				'type'    => 'enum',
				'label'   => __( 'Stützen', 'lindenweg16' ),
				'options' => array(
					'0' => __( 'Aus', 'lindenweg16' ),
					'1' => __( 'An', 'lindenweg16' ),
				),
			),
			'support_type'          => array(
				'type'    => 'enum',
				'label'   => __( 'Art der Stützen', 'lindenweg16' ),
				'options' => array(
					'normal(auto)' => __( 'Normal', 'lindenweg16' ),
					'tree(auto)'   => __( 'Baum', 'lindenweg16' ),
				),
			),
		);
	}

	/**
	 * Eingaben prüfen und in die Textform von OrcaSlicer bringen.
	 * Ein leeres Feld heißt: Wert aus dem Profil nehmen.
	 *
	 * @param array $input Schlüssel => Eingabe.
	 * @return array{values:array<string,string>,errors:string[]}
	 */
	public static function clean( array $input ) {
		$values = array();
		$errors = array();

		foreach ( self::fields() as $key => $def ) {
			if ( ! array_key_exists( $key, $input ) || ! is_scalar( $input[ $key ] ) ) {
				continue;
			}

			$raw = trim( str_replace( ',', '.', (string) $input[ $key ] ) );
			$raw = rtrim( $raw, '% ' );

			if ( '' === $raw ) {
				continue;
			}

			if ( 'enum' === $def['type'] ) {
				if ( isset( $def['options'][ $raw ] ) ) {
					$values[ $key ] = $raw;
				} else {
					/* translators: %s: Feldname. */
					$errors[] = sprintf( __( '%s: Dieser Wert ist nicht erlaubt.', 'lindenweg16' ), $def['label'] );
				}
				continue;
			}

			$is_int = in_array( $def['type'], array( 'int', 'percent' ), true );
			$ok     = $is_int ? (bool) preg_match( '/^\d+$/', $raw ) : (bool) preg_match( '/^\d+(\.\d+)?$/', $raw );
			$number = $is_int ? (int) $raw : (float) $raw;

			if ( ! $ok || $number < $def['min'] || $number > $def['max'] ) {
				$errors[] = sprintf(
					/* translators: 1: Feldname, 2: kleinster Wert, 3: größter Wert. */
					__( '%1$s: Bitte eine Zahl von %2$s bis %3$s eintragen.', 'lindenweg16' ),
					$def['label'],
					self::format_number( $def['min'] ),
					self::format_number( $def['max'] )
				);
				continue;
			}

			if ( 'percent' === $def['type'] ) {
				$values[ $key ] = $number . '%';
			} elseif ( 'int' === $def['type'] ) {
				$values[ $key ] = (string) $number;
			} else {
				$values[ $key ] = self::format_number( $number );
			}
		}

		return array( 'values' => $values, 'errors' => $errors );
	}

	/**
	 * Zahl ohne überflüssige Nullen („0.2“ statt „0.200000“).
	 *
	 * @param float|int $number Zahl.
	 * @return string
	 */
	public static function format_number( $number ) {
		$text = rtrim( rtrim( sprintf( '%.4F', (float) $number ), '0' ), '.' );

		return '' === $text ? '0' : $text;
	}

	/**
	 * Gespeicherte Einstellungen eines Profils.
	 *
	 * @param int $profile_id Profil-ID.
	 * @return array<string,string>
	 */
	public static function for_profile( $profile_id ) {
		$all = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$id  = (int) $profile_id;

		if ( $id <= 0 || ! is_array( $all ) || empty( $all[ $id ] ) || ! is_array( $all[ $id ] ) ) {
			return array();
		}

		// Nur bekannte Schlüssel ausliefern, falls die Option von Hand geändert wurde.
		return array_map( 'strval', array_intersect_key( $all[ $id ], self::fields() ) );
	}

	/**
	 * Gespeicherte Einstellungen eines Druckers. Sie gewinnen gegen die
	 * Einstellungen des Slicing-Profils.
	 *
	 * @param string $printer_id Drucker-ID (z. B. x1c_1).
	 * @return array<string,string>
	 */
	public static function for_printer( $printer_id ) {
		$all = function_exists( 'get_option' ) ? get_option( self::PRINTER_OPTION, array() ) : array();
		$id  = (string) $printer_id;

		if ( '' === $id || ! is_array( $all ) || empty( $all[ $id ] ) || ! is_array( $all[ $id ] ) ) {
			return array();
		}

		return array_map( 'strval', array_intersect_key( $all[ $id ], self::fields() ) );
	}

	/**
	 * Einstellungen eines Druckers speichern (leere Liste = löschen).
	 *
	 * @param string               $printer_id Drucker-ID.
	 * @param array<string,string> $values     Geprüfte Werte aus clean().
	 */
	public static function save_printer( $printer_id, array $values ) {
		$all = get_option( self::PRINTER_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$id  = (string) $printer_id;

		if ( empty( $values ) ) {
			unset( $all[ $id ] );
		} else {
			$all[ $id ] = $values;
		}

		update_option( self::PRINTER_OPTION, $all, false );
	}

	/**
	 * Einstellungen eines Profils speichern (leere Liste = löschen).
	 *
	 * @param int                  $profile_id Profil-ID.
	 * @param array<string,string> $values     Geprüfte Werte aus clean().
	 */
	public static function save( $profile_id, array $values ) {
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$id  = (int) $profile_id;

		if ( empty( $values ) ) {
			unset( $all[ $id ] );
		} else {
			$all[ $id ] = $values;
		}

		update_option( self::OPTION, $all, false );
	}

	/**
	 * Einstellungen eines gelöschten Profils entfernen.
	 *
	 * @param int $profile_id Profil-ID.
	 */
	public static function forget( $profile_id ) {
		self::save( $profile_id, array() );
	}

	/**
	 * Werte der Felder, die in der hochgeladenen Profildatei stehen. Fehlt
	 * ein Feld, erbt das Profil es vom Systemprofil (leer).
	 *
	 * @param string $json Inhalt des Prozessprofils.
	 * @return array<string,string>
	 */
	public static function file_values( $json ) {
		$data = json_decode( (string) $json, true );
		$out  = array();

		if ( ! is_array( $data ) ) {
			return $out;
		}

		foreach ( array_keys( self::fields() ) as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$out[ $key ] = (string) $data[ $key ];
			}
		}

		return $out;
	}
}
