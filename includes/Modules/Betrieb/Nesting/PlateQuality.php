<?php
/**
 * Qualitätsstufe einer Platte.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Nesting;

use Lindenweg16\Modules\Betrieb\RevisionRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Ein Prozessprofil kennt nur eine Schichthöhe. Eine Platte druckt deshalb
 * nur Artikel derselben Qualitätsstufe (Revision, Feld print_quality).
 * Die Stufe der Platte ist die des ersten Artikels, wie bei Material und
 * Farbe (siehe SlicingService::queue_plate).
 */
class PlateQuality {

	/**
	 * Stufe eines Artikels (aktive Revision). Leer = Standard.
	 *
	 * @param int $article_id Artikel.
	 * @return string
	 */
	public static function of_article( $article_id ) {
		$revision = RevisionRepository::active_for_article( (int) $article_id );

		return $revision && isset( $revision['print_quality'] ) ? ProcessSettings::clean_quality( $revision['print_quality'] ) : '';
	}

	/**
	 * Eigene Slicer-Werte eines Artikels (aktive Revision).
	 *
	 * @param int $article_id Artikel.
	 * @return array<string,string>
	 */
	public static function settings_of_article( $article_id ) {
		$revision = RevisionRepository::active_for_article( (int) $article_id );

		return $revision && isset( $revision['slicer_settings'] ) ? ProcessSettings::decode_revision( $revision['slicer_settings'] ) : array();
	}

	/**
	 * Schlüssel für „darf auf dieselbe Platte“: Stufe plus eigene Werte.
	 * Leer = Standard ohne eigene Werte.
	 *
	 * @param int $article_id Artikel.
	 * @return string
	 */
	public static function signature( $article_id ) {
		$settings = self::settings_of_article( $article_id );
		$quality  = self::of_article( $article_id );

		return '' === $quality && ! $settings ? '' : $quality . '#' . substr( md5( (string) wp_json_encode( $settings ) ), 0, 10 );
	}

	/**
	 * Eigene Werte einer Platte: bei einem Testdruck die gespeicherten
	 * Testwerte, sonst die Werte der Revision des ersten Artikels.
	 *
	 * @param array|string $placements Anordnung der Platte.
	 * @return array<string,string>
	 */
	public static function settings_of_placements( $placements ) {
		$data = is_string( $placements ) ? json_decode( $placements, true ) : $placements;

		if ( is_array( $data ) && isset( $data['process_overrides'] ) && is_array( $data['process_overrides'] ) ) {
			return array_map( 'strval', array_intersect_key( $data['process_overrides'], ProcessSettings::fields() ) );
		}

		if ( is_array( $data ) && ! empty( $data['items'][0]['article_id'] ) ) {
			return self::settings_of_article( (int) $data['items'][0]['article_id'] );
		}

		return array();
	}

	/**
	 * Stufe einer Platte aus ihren Positionen (JSON „placements“ oder Liste).
	 *
	 * @param array|string $placements Anordnung der Platte.
	 * @return string
	 */
	public static function of_placements( $placements ) {
		$data = is_string( $placements ) ? json_decode( $placements, true ) : $placements;

		// Testdruck: die gewählte Stufe gilt, auch wenn die Revision sie noch nicht trägt.
		if ( is_array( $data ) && isset( $data['test_quality'] ) ) {
			return ProcessSettings::clean_quality( $data['test_quality'] );
		}

		if ( is_array( $data ) && ! empty( $data['items'][0]['article_id'] ) ) {
			return self::of_article( (int) $data['items'][0]['article_id'] );
		}

		return '';
	}

	/**
	 * Positionen nach Stufe trennen, Reihenfolge bleibt erhalten.
	 *
	 * @param array[] $items Positionen mit article_id.
	 * @return array<string,array[]> Stufe => Positionen.
	 */
	public static function split( array $items ) {
		$groups = array();

		foreach ( $items as $item ) {
			$groups[ self::signature( (int) $item['article_id'] ) ][] = $item;
		}

		return $groups;
	}
}
