<?php
/**
 * Sets der Startseite: Preis, Inhalt und Ersparnis gegenüber dem Einzelkauf.
 *
 * Preise kommen aus WooCommerce, der Inhalt aus der Stückliste des ERP.
 *
 * @package Lindenweg16
 */

defined( 'ABSPATH' ) || exit;

/**
 * Niedrigster Anzeigepreis eines Produkts, 0 ohne veröffentlichtes Produkt.
 *
 * @param int $id Produkt-ID.
 */
function lindenweg16_set_preis( int $id ): float {
	$product = $id ? wc_get_product( $id ) : null;

	if ( ! $product || 'publish' !== $product->get_status() ) {
		return 0.0;
	}

	return $product->is_type( 'variable' )
		? (float) $product->get_variation_price( 'min', true )
		: (float) wc_get_price_to_display( $product );
}

/**
 * Module eines Sets laut Stückliste, Basismodul zuerst.
 *
 * @param int $product_id WooCommerce-ID des Sets.
 * @return array<int, array{wc_id:int, menge:float}>
 */
function lindenweg16_set_stueckliste( int $product_id ): array {
	global $wpdb;

	$bom      = '\Lindenweg16\Modules\Betrieb\BomRepository';
	$articles = '\Lindenweg16\Modules\Betrieb\ArticleRepository';

	if ( ! class_exists( $bom ) || ! class_exists( $articles ) ) {
		return array();
	}

	$b = $bom::table();
	$a = $articles::table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabellennamen aus dem Plugin.
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT c.wc_product_id, b.qty FROM {$a} p JOIN {$b} b ON b.parent_article_id = p.id AND b.child_type = 'artikel' JOIN {$a} c ON c.id = b.child_id WHERE p.wc_product_id = %d ORDER BY b.position, b.id", $product_id ), ARRAY_A );

	$out = array();
	foreach ( $rows as $row ) {
		$zeile = array(
			'wc_id' => (int) $row['wc_product_id'],
			'menge' => (float) $row['qty'],
		);
		$slug  = (string) get_post_field( 'post_name', $zeile['wc_id'] );

		if ( 0 === strpos( $slug, 'bsm' ) ) {
			array_unshift( $out, $zeile );
		} else {
			$out[] = $zeile;
		}
	}

	return $out;
}

/**
 * Veröffentlichte Sets DAILY, GARAGE und FULL STACK.
 *
 * Die Ersparnis ist 0, wenn die Stückliste fehlt oder ein Teil keinen Preis hat.
 *
 * @return array<string, array<string, mixed>> Adresse => Daten.
 */
function lindenweg16_sets(): array {
	static $sets = null;

	if ( null !== $sets ) {
		return $sets;
	}

	$sets = array();

	if ( ! function_exists( 'wc_get_product' ) ) {
		return $sets;
	}

	$titel = array(
		'daily'      => __( 'Für jeden Tag', 'lindenweg16' ),
		'garage'     => __( 'Für die Ausfahrt', 'lindenweg16' ),
		'full-stack' => __( 'Alles', 'lindenweg16' ),
	);
	$namen = array(
		'daily'      => 'DAILY',
		'garage'     => 'GARAGE',
		'full-stack' => 'FULL STACK',
	);

	foreach ( $titel as $slug => $ueberschrift ) {
		$post = get_page_by_path( $slug, OBJECT, 'product' );
		$id   = $post instanceof WP_Post ? (int) $post->ID : 0;
		$preis = lindenweg16_set_preis( $id );

		if ( $preis <= 0 ) {
			continue;
		}

		$einzeln     = 0.0;
		$module      = array();
		$vollstaendig = true;

		foreach ( lindenweg16_set_stueckliste( $id ) as $zeile ) {
			$teil = lindenweg16_set_preis( $zeile['wc_id'] );

			if ( $teil <= 0 ) {
				$vollstaendig = false;
				break;
			}

			$einzeln += $teil * $zeile['menge'];
			$module[] = trim( (string) preg_replace( '/^[A-Za-z]+\s*[-–]\s*/u', '', (string) get_post_field( 'post_title', $zeile['wc_id'] ) ) );
		}

		$sets[ $slug ] = array(
			'id'        => $id,
			'name'      => $namen[ $slug ],
			'titel'     => $ueberschrift,
			'module'    => $vollstaendig ? $module : array(),
			'preis'     => $preis,
			'ersparnis' => $vollstaendig && $einzeln - $preis >= 0.01 ? $einzeln - $preis : 0.0,
			'url'       => (string) get_permalink( $id ),
		);
	}

	return $sets;
}

/**
 * Betrag als Klartext, ohne Nachkommastellen bei ganzen Beträgen.
 *
 * @param float $betrag Betrag.
 */
function lindenweg16_set_betrag( float $betrag ): string {
	$stellen = abs( $betrag - round( $betrag ) ) < 0.005 ? 0 : 2;

	return html_entity_decode( wp_strip_all_tags( wc_price( $betrag, array( 'decimals' => $stellen ) ) ), ENT_QUOTES, 'UTF-8' );
}
