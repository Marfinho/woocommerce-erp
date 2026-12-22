<?php
/**
 * SEO der Shop-Produkte in einem Zug anwenden (Route erp/seo/produkte).
 *
 * Schreibt Meta-Titel, Meta-Beschreibung und Fokus-Keyword (Produkt-Meta
 * `_lw16_seo_*`, vom Theme ausgegeben), Kurz- und Langtext, Schlagwörter,
 * Bild-Alt-Texte und die Beschreibung der Warengruppen. Die Daten stehen in
 * `ProduktSeoDaten`. Ohne `anwenden=true` ist es eine Trockenübung: Die
 * Antwort zeigt nur, was sich ändern würde.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\ProduktSeoDaten;
use Lindenweg16\Erp\RestApi;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Route erp/seo/produkte.
 */
class ProduktSeo {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api REST-Zugang (Rechteprüfung).
	 */
	public static function register( RestApi $api ) {
		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/seo/produkte',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'run' ),
				'permission_callback' => $api->needs( array( 'fertigung.artikel', 'fertigung.stammdaten.edit' ) ),
			)
		);
	}

	/**
	 * Trockenübung oder Anwenden.
	 *
	 * @param WP_REST_Request $request JSON: anwenden (bool), texte (bool, Standard true), alt_ueberschreiben (bool).
	 * @return WP_REST_Response
	 */
	public static function run( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		$apply  = ! empty( $params['anwenden'] );
		$texts  = ! array_key_exists( 'texte', $params ) || ! empty( $params['texte'] );
		$force  = ! empty( $params['alt_ueberschreiben'] );
		$report = array();

		foreach ( ProduktSeoDaten::produkte() as $slug => $want ) {
			$post = get_page_by_path( $slug, OBJECT, 'product' );

			if ( ! $post ) {
				$report[ $slug ] = array( 'fehler' => 'Produkt nicht gefunden' );
				continue;
			}

			$id      = (int) $post->ID;
			$changes = array();

			foreach ( array( 'title' => '_lw16_seo_title', 'desc' => '_lw16_seo_desc', 'keyword' => '_lw16_seo_keyword' ) as $key => $meta ) {
				if ( isset( $want[ $key ] ) && (string) get_post_meta( $id, $meta, true ) !== $want[ $key ] ) {
					$changes[] = $meta;
					if ( $apply ) {
						update_post_meta( $id, $meta, $want[ $key ] );
					}
				}
			}

			if ( $texts ) {
				$new = array();
				foreach ( array( 'short' => 'post_excerpt', 'long' => 'post_content' ) as $key => $field ) {
					if ( isset( $want[ $key ] ) && trim( (string) $post->$field ) !== trim( $want[ $key ] ) ) {
						$new[ $field ] = $want[ $key ];
						$changes[]     = $field;
					}
				}
				if ( $apply && $new ) {
					wp_update_post( wp_slash( array_merge( array( 'ID' => $id ), $new ) ) );
				}
			}

			if ( ! empty( $want['tags'] ) ) {
				$have = wp_get_object_terms( $id, 'product_tag', array( 'fields' => 'names' ) );
				$have = is_wp_error( $have ) ? array() : $have;
				if ( array_diff( $want['tags'], $have ) || array_diff( $have, $want['tags'] ) ) {
					$changes[] = 'tags';
					if ( $apply ) {
						wp_set_object_terms( $id, $want['tags'], 'product_tag', false );
					}
				}
			}

			$changes = array_merge( $changes, self::alt_texts( $id, $want, $apply, $force ) );

			$report[ $slug ] = array( 'aenderungen' => $changes );
		}

		foreach ( ProduktSeoDaten::kategorien() as $slug => $text ) {
			$term = get_term_by( 'slug', $slug, 'product_cat' );

			if ( ! $term ) {
				$report[ 'kategorie-' . $slug ] = array( 'fehler' => 'Warengruppe nicht gefunden' );
				continue;
			}

			$differs                        = trim( (string) $term->description ) !== $text;
			$report[ 'kategorie-' . $slug ] = array( 'aenderungen' => $differs ? array( 'description' ) : array() );

			if ( $apply && $differs ) {
				wp_update_term( (int) $term->term_id, 'product_cat', array( 'description' => $text ) );
			}
		}

		return new WP_REST_Response(
			array(
				'ok'       => true,
				'angewandt' => $apply,
				'produkte' => $report,
			)
		);
	}

	/**
	 * Alt-Texte von Titelbild und Galerie.
	 *
	 * Vorhandene Alt-Texte bleiben, außer `alt_ueberschreiben` ist gesetzt.
	 *
	 * @param int   $id    Produkt.
	 * @param array $want  Soll-Daten.
	 * @param bool  $apply Wirklich schreiben.
	 * @param bool  $force Vorhandene überschreiben.
	 * @return string[] Geänderte Bilder.
	 */
	protected static function alt_texts( $id, array $want, $apply, $force ) {
		$out   = array();
		$thumb = (int) get_post_thumbnail_id( $id );
		$ids   = array_filter( array_map( 'intval', explode( ',', (string) get_post_meta( $id, '_product_image_gallery', true ) ) ) );
		$n     = 0;

		if ( $thumb && ! empty( $want['alt'] ) ) {
			$cur = trim( (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true ) );
			if ( '' === $cur || ( $force && $cur !== $want['alt'] ) ) {
				$out[] = 'alt:' . $thumb;
				if ( $apply ) {
					update_post_meta( $thumb, '_wp_attachment_image_alt', $want['alt'] );
				}
			}
		}

		if ( empty( $want['galerie'] ) ) {
			return $out;
		}

		foreach ( $ids as $img ) {
			++$n;
			$cur = trim( (string) get_post_meta( $img, '_wp_attachment_image_alt', true ) );
			if ( '' === $cur || $force ) {
				$alt = $want['galerie'] . ' – Ansicht ' . ( $n + 1 );
				if ( $cur !== $alt ) {
					$out[] = 'alt:' . $img;
					if ( $apply ) {
						update_post_meta( $img, '_wp_attachment_image_alt', $alt );
					}
				}
			}
		}

		return $out;
	}
}
