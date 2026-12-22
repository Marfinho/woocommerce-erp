<?php
/**
 * Wand-Animation der Startseite: Beim Scrollen füllt sich eine leere Wand.
 *
 * Zuerst hängt die Stange (Basismodul), dann kommen die Module einzeln dazu.
 * Namen, Beschreibungen, Preise und Links kommen aus den WooCommerce-Produkten
 * (Slug beginnt mit dem Kürzel, z. B. „bhr-brillenhalter“). Fehlt ein Produkt,
 * fällt der Schritt auf den Namen und Text aus dem Theme zurück, ohne Preis.
 *
 * @package Lindenweg16
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ebenen der Szene in Pixeln der Bildvorlage (Szene 1200 × 3000).
 * Reihenfolge = Reihenfolge von oben nach unten an der Stange.
 *
 * @return array<string, array{x:int,y:int,w:int,h:int,cy:int}>
 */
function lindenweg16_wand_ebenen(): array {
	return array(
		'hmhr' => array( 'x' => 462, 'y' => 306, 'w' => 294, 'h' => 594, 'cy' => 420 ),
		'bhr'  => array( 'x' => 193, 'y' => 690, 'w' => 829, 'h' => 594, 'cy' => 804 ),
		'fhr'  => array( 'x' => 364, 'y' => 1074, 'w' => 495, 'h' => 594, 'cy' => 1188 ),
		'mfa'  => array( 'x' => 146, 'y' => 1458, 'w' => 942, 'h' => 594, 'cy' => 1572 ),
		'shr'  => array( 'x' => 277, 'y' => 1842, 'w' => 670, 'h' => 594, 'cy' => 1956 ),
	);
}

/**
 * Produkte der Wand nach Kürzel (bsm, hmhr, …) sowie das FULL-STACK-Set.
 *
 * @return array<string, array{name:string,text:string,preis:string,url:string}>
 */
function lindenweg16_wand_produkte(): array {
	static $map = null;

	if ( null !== $map ) {
		return $map;
	}

	$map = array();
	if ( ! function_exists( 'wc_get_products' ) ) {
		return $map;
	}

	$products = wc_get_products(
		array(
			'status' => 'publish',
			'limit'  => 100,
		)
	);
	foreach ( $products as $product ) {
		$slug = (string) $product->get_slug();
		$key  = 'full-stack' === $slug ? 'full-stack' : strtok( $slug, '-' );
		if ( ! $key || isset( $map[ $key ] ) ) {
			continue;
		}

		$preis = $product->is_type( 'variable' )
			? (float) $product->get_variation_price( 'min', true )
			: (float) wc_get_price_to_display( $product );
		$name  = trim( (string) preg_replace( '/^[A-Za-z]+\s*[-–]\s*/u', '', (string) $product->get_name() ) );
		$text  = trim( wp_strip_all_tags( (string) $product->get_short_description() ) );

		$map[ $key ] = array(
			'name'  => $name,
			'text'  => $text,
			'preis' => $preis > 0 ? html_entity_decode( wp_strip_all_tags( wc_price( $preis ) ), ENT_QUOTES, 'UTF-8' ) : '',
			'url'   => (string) get_permalink( $product->get_id() ),
		);
	}

	return $map;
}

/**
 * Text am Ende der Wand, mit Ersparnis, wenn beide Sets eine haben.
 */
function lindenweg16_wand_ende_text(): string {
	$text = __( 'Starte mit dem GARAGE-Set oder nimm gleich alle fünf Module.', 'lindenweg16' );
	$sets = function_exists( 'lindenweg16_sets' ) ? lindenweg16_sets() : array();
	$g    = (float) ( $sets['garage']['ersparnis'] ?? 0 );
	$f    = (float) ( $sets['full-stack']['ersparnis'] ?? 0 );

	if ( $g > 0 && $f > 0 ) {
		/* translators: 1: Ersparnis GARAGE, 2: Ersparnis FULL STACK. */
		$text .= ' ' . sprintf( __( 'Gegenüber Einzelkauf sparst du %1$s beim GARAGE-Set und %2$s bei FULL STACK.', 'lindenweg16' ), lindenweg16_set_betrag( $g ), lindenweg16_set_betrag( $f ) );
	}

	return $text;
}

/**
 * Schritte der Animation für das Skript und die Liste ohne Bewegung.
 *
 * Schritt 0 = fertige Wand, 1 = Stange, 2–6 = Module, 7 = Abschluss.
 *
 * @return array<int, array<string, string>>
 */
function lindenweg16_wand_schritte(): array {
	$shop     = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/shop/' );
	$produkte = lindenweg16_wand_produkte();
	$theme    = function_exists( 'lindenweg16_stil_module' ) ? lindenweg16_stil_module() : array();
	$mehr     = __( 'Ansehen', 'lindenweg16' );

	$schritte = array(
		array(
			'id'    => 'wand',
			'kicker' => __( 'Handgemacht in Haste', 'lindenweg16' ),
			'titel' => __( 'Helm, Schuhe, Zubehör. Alles an einem Platz.', 'lindenweg16' ),
			'text'  => __( 'Massivholz und 3D-Druck, modular gebaut. Scrolle und baue sie Modul für Modul.', 'lindenweg16' ),
			'preis' => '',
			'url'   => '',
			'link'  => '',
		),
	);

	$bsm        = $produkte['bsm'] ?? array();
	$schritte[] = array(
		'id'    => 'bsm',
		'kicker' => __( 'Die Basis', 'lindenweg16' ),
		'titel' => $bsm['name'] ?? __( 'Basismodul', 'lindenweg16' ),
		'text'  => $bsm['text'] ?? __( 'Die senkrechte Holzschiene an zwei Wandankern.', 'lindenweg16' ),
		'preis' => $bsm['preis'] ?? '',
		'url'   => $bsm['url'] ?? lindenweg16_category_url( 'module' ),
		'link'  => $mehr,
	);

	$anzahl = count( lindenweg16_wand_ebenen() );
	$nr     = 0;
	foreach ( array_keys( lindenweg16_wand_ebenen() ) as $kuerzel ) {
		$p          = $produkte[ $kuerzel ] ?? array();
		++$nr;
		$schritte[] = array(
			'id'    => $kuerzel,
			/* translators: 1: laufende Nummer, 2: Anzahl der Module. */
			'kicker' => sprintf( __( 'Modul %1$d von %2$d', 'lindenweg16' ), $nr, $anzahl ),
			'titel' => '' !== ( $p['name'] ?? '' ) ? $p['name'] : ( $theme[ $kuerzel ]['name'] ?? strtoupper( $kuerzel ) ),
			'text'  => '' !== ( $p['text'] ?? '' ) ? $p['text'] : ( $theme[ $kuerzel ]['text'] ?? '' ),
			'preis' => $p['preis'] ?? '',
			'url'   => $p['url'] ?? lindenweg16_category_url( 'module' ),
			'link'  => $mehr,
		);
	}

	$garage     = $produkte['garage'] ?? array();
	$alles      = $produkte['full-stack'] ?? array();
	$schritte[] = array(
		'id'    => 'ende',
		'kicker' => __( 'Klein anfangen, wachsen', 'lindenweg16' ),
		'titel' => __( 'Deine Wand, dein Haster Haken.', 'lindenweg16' ),
		'text'  => lindenweg16_wand_ende_text(),
		'preis' => '',
		'url'   => $garage['url'] ?? $shop,
		'link'  => '' !== ( $garage['preis'] ?? '' )
			/* translators: %s: Preis, z. B. „64 €“. */
			? sprintf( __( 'GARAGE-Set für %s', 'lindenweg16' ), $garage['preis'] )
			: __( 'Zum Shop', 'lindenweg16' ),
		'url2'  => $alles['url'] ?? lindenweg16_category_url( 'module' ),
		'link2' => '' !== ( $alles['preis'] ?? '' )
			/* translators: %s: Preis, z. B. „94 €“. */
			? sprintf( __( 'FULL STACK für %s', 'lindenweg16' ), $alles['preis'] )
			: __( 'Alle Module', 'lindenweg16' ),
	);

	return $schritte;
}

/**
 * Stylesheet und Skript nur auf der Startseite laden.
 */
function lindenweg16_wand_assets(): void {
	if ( ! is_front_page() ) {
		return;
	}

	wp_enqueue_style(
		'lindenweg16-wand',
		get_theme_file_uri( 'assets/css/wand-scroll.css' ),
		array( 'lindenweg16-theme' ),
		lindenweg16_asset_version( 'assets/css/wand-scroll.css' )
	);

	wp_enqueue_script(
		'lindenweg16-wand',
		get_theme_file_uri( 'assets/js/wand-scroll.js' ),
		array(),
		lindenweg16_asset_version( 'assets/js/wand-scroll.js' ),
		array(
			'in_footer' => true,
			'strategy'  => 'defer',
		)
	);
}
add_action( 'wp_enqueue_scripts', 'lindenweg16_wand_assets', 21 );
