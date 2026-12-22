<?php
/**
 * Stil der Website: Die Farben und Schriften bleiben, wie sie sind – der Stil
 * legt nur Formen, Abstände, Bewegung und den Aufbau der Startseite fest.
 *
 * „verspielt“ ist das bisherige Aussehen (Glas, Sticker, federnde Bewegung).
 * „journal“ (Werkstatt-Journal) lädt zusätzlich assets/css/stil-basis.css
 * (räumt Glas, Schatten und Pillen ab) und assets/css/stil-journal.css (der
 * Look auf allen Seiten) und baut die Startseite aus eigenen Abschnitten.
 *
 * Vorschau ohne Umschalten: Wer das Design bearbeiten darf, hängt
 * ?lw16-stil=<slug> an eine Adresse an.
 *
 * @package Lindenweg16
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Die verfügbaren Stile.
 *
 * @return array<string, array{0: string, 1: string}> Slug => [Name, Beschreibung].
 */
function lindenweg16_stile(): array {
	return array(
		'verspielt' => array(
			__( 'Verspielt (bisher)', 'lindenweg16' ),
			__( 'Glas-Header, Sticker, große Rundungen und federnde Bewegung.', 'lindenweg16' ),
		),
		'journal'   => array(
			__( 'Werkstatt-Journal', 'lindenweg16' ),
			__( 'Wie ein kleines Magazin: große Fotos, Text in Lesegröße, Produkte mit Preis im Fließtext, feine Linien statt Karten. Auf jeder Seite.', 'lindenweg16' ),
		),
	);
}

/**
 * Aktiver Stil – mit Vorschau per ?lw16-stil= für Redakteure.
 */
function lindenweg16_stil(): string {
	static $stil = null;

	if ( null !== $stil ) {
		return $stil;
	}

	$stile = lindenweg16_stile();
	$stil  = (string) get_theme_mod( 'lindenweg16_stil', 'verspielt' );

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Vorschau, ändert nichts.
	if ( isset( $_GET['lw16-stil'] ) && current_user_can( 'edit_theme_options' ) ) {
		$stil = sanitize_key( wp_unslash( (string) $_GET['lw16-stil'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	if ( ! isset( $stile[ $stil ] ) ) {
		$stil = 'verspielt';
	}

	return $stil;
}

/**
 * Ist ein ruhiger Stil (nicht „verspielt“) aktiv?
 */
function lindenweg16_stil_ruhig(): bool {
	return 'verspielt' !== lindenweg16_stil();
}

/**
 * Body-Klasse lw16-stil-<slug>.
 *
 * @param string[] $classes Body-Klassen.
 * @return string[]
 */
function lindenweg16_stil_body_class( array $classes ): array {
	$classes[] = 'lw16-stil-' . lindenweg16_stil();
	if ( lindenweg16_stil_ruhig() ) {
		$classes[] = 'lw16-ruhig';
	}

	return $classes;
}
add_filter( 'body_class', 'lindenweg16_stil_body_class' );

/**
 * CSS des Stils nach theme.css laden.
 */
function lindenweg16_stil_assets(): void {
	if ( ! lindenweg16_stil_ruhig() ) {
		return;
	}

	wp_enqueue_style(
		'lindenweg16-stil-basis',
		get_theme_file_uri( 'assets/css/stil-basis.css' ),
		array( 'lindenweg16-theme' ),
		lindenweg16_asset_version( 'assets/css/stil-basis.css' )
	);

	$file = 'assets/css/stil-' . lindenweg16_stil() . '.css';
	wp_enqueue_style(
		'lindenweg16-stil',
		get_theme_file_uri( $file ),
		array( 'lindenweg16-stil-basis' ),
		lindenweg16_asset_version( $file )
	);
}
add_action( 'wp_enqueue_scripts', 'lindenweg16_stil_assets', 20 );

/**
 * Startseiten-Abschnitte je Stil.
 *
 * @param string[] $sections Pattern-Slugs.
 * @return string[]
 */
function lindenweg16_stil_front_page_sections( array $sections ): array {
	if ( 'journal' === lindenweg16_stil() ) {
		return array( 'lindenweg16/journal-start', 'lindenweg16/wand-scroll', 'lindenweg16/journal-geschichte', 'lindenweg16/journal-sets', 'lindenweg16/faq', 'lindenweg16/newsletter' );
	}

	return $sections;
}
add_filter( 'lindenweg16_front_page_sections', 'lindenweg16_stil_front_page_sections' );

/**
 * Die Module des Haster Haken, von oben nach unten an der Stange.
 *
 * @return array<string, array{name: string, text: string}> Kürzel => Angaben.
 */
function lindenweg16_stil_module(): array {
	return array(
		'hmhr' => array(
			'name' => __( 'Helmhalter', 'lindenweg16' ),
			'text' => __( 'hält den Helm formschonend', 'lindenweg16' ),
		),
		'bhr'  => array(
			'name' => __( 'Brillenhalter', 'lindenweg16' ),
			'text' => __( 'Brille griffbereit, ohne Kratzer', 'lindenweg16' ),
		),
		'mfa'  => array(
			'name' => __( 'Multifunktionsablage', 'lindenweg16' ),
			'text' => __( 'Gels, Riegel, Handy, Schlüssel', 'lindenweg16' ),
		),
		'fhr'  => array(
			'name' => __( 'Flaschenhalter', 'lindenweg16' ),
			'text' => __( 'parkt Trinkflasche oder Bidon', 'lindenweg16' ),
		),
		'shr'  => array(
			'name' => __( 'Schuhhalter', 'lindenweg16' ),
			'text' => __( 'ein Paar Radschuhe an der Wand', 'lindenweg16' ),
		),
	);
}

/**
 * Module im Shop, gefunden über das Kürzel vorn im Produkt-Slug
 * (z. B. „bhr-brillenhalter“).
 *
 * @return array<string, array{url: string, preis: string, name: string}>
 */
function lindenweg16_stil_shop_module(): array {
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
			'status'   => 'publish',
			'limit'    => 50,
			'category' => array( 'module' ),
		)
	);
	foreach ( $products as $product ) {
		$key = strtok( (string) $product->get_slug(), '-' );
		if ( $key && ! isset( $map[ $key ] ) ) {
			$map[ $key ] = array(
				'url'   => (string) get_permalink( $product->get_id() ),
				'preis' => wp_strip_all_tags( wc_price( (float) $product->get_price() ) ),
				'name'  => (string) $product->get_name(),
			);
		}
	}

	return $map;
}

/**
 * Adresse eines Moduls im Shop, sonst die Kategorie Module.
 *
 * @param string $kuerzel Kürzel wie „bhr“.
 */
function lindenweg16_stil_modul_url( string $kuerzel ): string {
	return lindenweg16_stil_shop_module()[ $kuerzel ]['url'] ?? lindenweg16_category_url( 'module' );
}

/**
 * Preis eines Moduls als Text („22,00 €“) oder leer.
 *
 * @param string $kuerzel Kürzel wie „bhr“.
 */
function lindenweg16_stil_modul_preis( string $kuerzel ): string {
	return lindenweg16_stil_shop_module()[ $kuerzel ]['preis'] ?? '';
}

/**
 * Foto für das Werkstatt-Journal als <img> mit srcset.
 *
 * Ohne eigenes Foto im Bildplatz nimmt das Journal die Fotos der bisherigen
 * Startseite: Titelbild → Kachel „Sets“ → Hero, Detail → Kachel „Module“ → Hero.
 *
 * @param string $platz titel oder detail.
 * @param string $sizes sizes-Attribut.
 * @return string HTML oder leer, wenn kein Foto gewählt ist.
 */
function lindenweg16_journal_bild( string $platz, string $sizes = '100vw' ): string {
	$reihe = 'titel' === $platz ? array( 'journal-titel', 'sets', 'hero' ) : array( 'journal-detail', 'module', 'hero' );

	foreach ( $reihe as $slot ) {
		$bild = lindenweg16_front_image( $slot );
		if ( $bild ) {
			return wp_get_attachment_image(
				$bild['id'],
				'2048x2048',
				false,
				array(
					'class'   => 'lw16-journal__foto',
					'sizes'   => $sizes,
					'loading' => 'titel' === $platz ? 'eager' : 'lazy',
				)
			);
		}
	}

	return '';
}

/**
 * Stil speichern.
 */
function lindenweg16_save_stil(): void {
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'lindenweg16' ), '', array( 'response' => 403 ) );
	}

	check_admin_referer( 'lindenweg16_save_stil' );

	$stil = isset( $_POST['lw16_stil'] ) ? sanitize_key( wp_unslash( (string) $_POST['lw16_stil'] ) ) : 'verspielt';
	if ( isset( lindenweg16_stile()[ $stil ] ) ) {
		set_theme_mod( 'lindenweg16_stil', $stil );
	}

	do_action( 'litespeed_purge_all' );

	wp_safe_redirect( add_query_arg( array( 'page' => 'lindenweg16', 'lw16-stil-gespeichert' => '1' ), admin_url( 'themes.php' ) ) . '#lw16-stil' );
	exit;
}
add_action( 'admin_post_lindenweg16_save_stil', 'lindenweg16_save_stil' );

/**
 * Karte „Stil“ auf der Seite Design → Lindenweg16.
 */
function lindenweg16_stil_admin_card(): void {
	$aktiv = (string) get_theme_mod( 'lindenweg16_stil', 'verspielt' );

	echo '<div class="card" id="lw16-stil" style="max-width:760px">';
	echo '<h2>' . esc_html__( 'Stil', 'lindenweg16' ) . '</h2>';
	echo '<p>' . esc_html__( 'Farben und Schriften bleiben bei jedem Stil gleich. Der Stil bestimmt Formen, Bewegung und den Aufbau der Startseite. Mit „Vorschau“ siehst du einen Stil, ohne ihn für Besucher einzuschalten.', 'lindenweg16' ) . '</p>';

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige.
	if ( isset( $_GET['lw16-stil-gespeichert'] ) ) {
		echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Stil gespeichert.', 'lindenweg16' ) . '</p></div>';
	}

	printf( '<form method="post" action="%s"><input type="hidden" name="action" value="lindenweg16_save_stil">', esc_url( admin_url( 'admin-post.php' ) ) );
	wp_nonce_field( 'lindenweg16_save_stil' );
	echo '<fieldset>';
	foreach ( lindenweg16_stile() as $slug => $stil ) {
		printf(
			'<p><label><input type="radio" name="lw16_stil" value="%1$s"%2$s> <strong>%3$s</strong> – %4$s</label> <a href="%5$s" target="_blank" rel="noopener">%6$s</a></p>',
			esc_attr( $slug ),
			checked( $aktiv, $slug, false ),
			esc_html( $stil[0] ),
			esc_html( $stil[1] ),
			esc_url( add_query_arg( 'lw16-stil', $slug, home_url( '/' ) ) ),
			esc_html__( 'Vorschau', 'lindenweg16' )
		);
	}
	echo '</fieldset>';
	echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Stil speichern', 'lindenweg16' ) . '</button></p>';
	echo '</form></div>';
}
