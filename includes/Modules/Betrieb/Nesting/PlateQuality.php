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
	 * Stufe einer Platte aus ihren Positionen (JSON „placements“ oder Liste).
	 *
	 * @param array|string $placements Anordnung der Platte.
	 * @return string
	 */
	public static function of_placements( $placements ) {
		$data = is_string( $placements ) ? json_decode( $placements, true ) : $placements;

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
			$groups[ self::of_article( (int) $item['article_id'] ) ][] = $item;
		}

		return $groups;
	}
}
