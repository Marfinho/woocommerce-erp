<?php
/**
 * Stil der Website: Die Farben und Schriften bleiben, wie sie sind – der Stil
 * legt nur Formen, Abstände, Bewegung und den Aufbau der Startseite fest.
 *
 * „verspielt“ ist das bisherige Aussehen (Glas, Sticker, federnde Bewegung).
 * Die drei ruhigen Stile laden zusätzlich assets/css/stil-basis.css und ihre
 * eigene Datei assets/css/stil-<slug>.css und bauen die Startseite aus ihren
 * eigenen Abschnitten.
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
		'verspielt'   => array(
			__( 'Verspielt (bisher)', 'lindenweg16' ),
			__( 'Glas-Header, Sticker, große Rundungen und federnde Bewegung.', 'lindenweg16' ),
		),
		'montageplan' => array(
			__( 'Montageplan', 'lindenweg16' ),
			__( 'Wie die Anleitung im Paket: feine Linien, nummerierte Module, Stückliste statt Karten, fast eckig, keine Schatten.', 'lindenweg16' ),
		),
		'katalog'     => array(
			__( 'Systemkatalog', 'lindenweg16' ),
			__( 'Ruhig wie ein Möbelkatalog: große Produktfotos auf heller Fläche, die Holzstange als roter Faden, Preise schlicht gesetzt.', 'lindenweg16' ),
		),
		'wand'        => array(
			__( 'Werkzeugwand', 'lindenweg16' ),
			__( 'Die Seite als Wand: Jedes Modul hat seinen umrissenen Platz an der Stange, flache Flächen statt Karten, keine Schatten.', 'lindenweg16' ),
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
 * Ist einer der drei ruhigen Stile aktiv?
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

	wp_enqueue_script(
		'lindenweg16-stil',
		get_theme_file_uri( 'assets/js/stil.js' ),
		array(),
		lindenweg16_asset_version( 'assets/js/stil.js' ),
		array(
			'in_footer' => true,
			'strategy'  => 'defer',
		)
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
	switch ( lindenweg16_stil() ) {
		case 'montageplan':
			return array( 'lindenweg16/montageplan-start', 'lindenweg16/montageplan-stueckliste', 'lindenweg16/faq', 'lindenweg16/newsletter' );
		case 'katalog':
			return array( 'lindenweg16/katalog-start', 'lindenweg16/katalog-sets', 'lindenweg16/katalog-module', 'lindenweg16/faq', 'lindenweg16/newsletter' );
		case 'wand':
			return array( 'lindenweg16/wand-start', 'lindenweg16/wand-sets', 'lindenweg16/faq', 'lindenweg16/newsletter' );
	}

	return $sections;
}
add_filter( 'lindenweg16_front_page_sections', 'lindenweg16_stil_front_page_sections' );

/**
 * Die Module des Haster Haken, wie sie in den Zeichnungen erscheinen.
 * Reihenfolge von oben nach unten an der Stange.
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
			'text' => __( 'Radschuhe trocken an der Wand', 'lindenweg16' ),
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
 * Linien der Module in der Zeichnung, von oben nach unten an der Stange.
 *
 * @return array<string, array{pfade: string, marke: int}> Kürzel => SVG-Pfade und Höhe der Positionsmarke.
 */
function lindenweg16_stil_modul_pfade(): array {
	return array(
		'hmhr' => array(
			'marke' => 150,
			'pfade' => '<path d="M210 96h26v18h-26"/><path class="lw16-umriss" d="M232 114c-46 0-82 30-82 74h164c0-44-36-74-82-74Z"/><path d="M170 168c14-22 36-32 62-32M262 140c18 8 32 22 38 42"/>',
		),
		'bhr'  => array(
			'marke' => 252,
			'pfade' => '<path d="M210 236h120"/><path d="M210 230h10v12h-10"/><path class="lw16-umriss" d="M244 238c0 18 10 30 28 30s26-10 30-24ZM306 244c4 14 14 24 30 24s26-12 26-30Z"/>',
		),
		'mfa'  => array(
			'marke' => 352,
			'pfade' => '<path d="M210 330h18v10h-18"/><path class="lw16-umriss" d="M200 340h150v8c0 8-6 14-14 14H214c-8 0-14-6-14-14Z"/><path d="M200 340v-6M350 340v-6"/>',
		),
		'fhr'  => array(
			'marke' => 432,
			'pfade' => '<path d="M210 432h24"/><rect x="234" y="414" width="22" height="36" rx="11"/><rect class="lw16-umriss" x="256" y="404" width="100" height="56" rx="14"/><path d="M356 422h14c4 0 6 4 6 10s-2 10-6 10h-14"/>',
		),
		'shr'  => array(
			'marke' => 534,
			'pfade' => '<path d="M210 514h34M210 530h34"/><path d="M244 508v28"/><path class="lw16-umriss" d="M244 512c40-4 76 8 92 28 8 10 4 20-10 20h-74c-6 0-8-4-8-10Z"/><path d="M244 526c30 2 56 10 70 22" stroke-width="1" opacity=".5"/>',
		),
	);
}

/**
 * Die Zeichnung des Haster Haken: Wandhalter, senkrechte Holzstange und die
 * Module, als feine Linien. Jedes Modul trägt data-modul, damit Liste und
 * Zeichnung sich gegenseitig hervorheben können.
 *
 * @param string $modus „plan“: mit Positionsnummern links (Montageplan).
 *                      „wand“: jedes Modul ist ein Link mit Namen und Preis
 *                      rechts daneben (Werkzeugwand).
 */
function lindenweg16_stil_zeichnung( string $modus = 'plan' ): string {
	$module = lindenweg16_stil_module();
	$pfade  = lindenweg16_stil_modul_pfade();
	$wand   = 'wand' === $modus;
	$i      = 0;

	ob_start();
	?>
<svg class="lw16-zeichnung lw16-zeichnung--<?php echo esc_attr( $modus ); ?>" viewBox="<?php echo $wand ? '110 0 560 640' : '0 0 400 640'; ?>" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" role="<?php echo $wand ? 'group' : 'img'; ?>" aria-labelledby="lw16-zeichnung-titel-<?php echo esc_attr( $modus ); ?>">
	<title id="lw16-zeichnung-titel-<?php echo esc_attr( $modus ); ?>"><?php esc_html_e( 'Haster Haken: senkrechte Holzstange an zwei Wandhaltern, daran von oben nach unten Helmhalter, Brillenhalter, Ablage, Flaschenhalter und Schuhhalter', 'lindenweg16' ); ?></title>
	<?php if ( ! $wand ) : ?>
	<g class="lw16-zeichnung__wand" stroke-width="1" opacity=".35"><path d="M120 16v608"/></g>
	<?php endif; ?>
	<g class="lw16-zeichnung__stange">
		<rect x="190" y="20" width="20" height="600" rx="3"/>
		<path d="M196 60v40M204 150v70M196 300v50M204 420v60M196 520v40" stroke-width="1" opacity=".45"/>
		<path d="M150 36h40M150 604h40"/><rect x="132" y="28" width="22" height="16" rx="2"/><rect x="132" y="596" width="22" height="16" rx="2"/>
	</g>
	<?php
	foreach ( $module as $kuerzel => $m ) :
		++$i;
		$y = $pfade[ $kuerzel ]['marke'];
		if ( $wand ) :
			$preis = lindenweg16_stil_modul_preis( $kuerzel );
			?>
	<a class="lw16-wand__platz" data-modul="<?php echo esc_attr( $kuerzel ); ?>" href="<?php echo esc_url( lindenweg16_stil_modul_url( $kuerzel ) ); ?>">
		<rect class="lw16-wand__treffer" x="140" y="<?php echo (int) $y - 50; ?>" width="530" height="92" fill="transparent" stroke="none" pointer-events="all"/>
		<g class="lw16-zeichnung__modul"><?php echo $pfade[ $kuerzel ]['pfade']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- feste Pfade. ?></g>
		<path class="lw16-wand__faden" d="M384 <?php echo (int) $y; ?>h24" stroke-width="1"/>
		<text class="lw16-wand__name" x="418" y="<?php echo (int) $y - 2; ?>" stroke="none" fill="currentColor"><?php echo esc_html( $m['name'] ); ?></text>
		<text class="lw16-wand__preis" x="418" y="<?php echo (int) $y + 24; ?>" stroke="none" fill="currentColor"><?php echo esc_html( $preis ); ?></text>
	</a>
			<?php
		else :
			?>
	<g class="lw16-zeichnung__modul" data-modul="<?php echo esc_attr( $kuerzel ); ?>"><?php echo $pfade[ $kuerzel ]['pfade']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- feste Pfade. ?></g>
	<g class="lw16-zeichnung__nummer" data-modul="<?php echo esc_attr( $kuerzel ); ?>" stroke-width="1">
		<path d="M184 <?php echo (int) $y; ?>H70"/>
		<circle cx="56" cy="<?php echo (int) $y; ?>" r="14"/>
		<text x="56" y="<?php echo (int) $y + 5; ?>" text-anchor="middle" stroke="none" fill="currentColor"><?php echo (int) $i; ?></text>
	</g>
			<?php
		endif;
	endforeach;
	?>
</svg>
	<?php
	return (string) ob_get_clean();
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
