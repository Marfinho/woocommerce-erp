<?php
/**
 * Title: Set-Stufen (Startseite)
 * Slug: lindenweg16/hidden-set-stufen
 * Inserter: no
 *
 * Drei Stufen BASE, GARAGE, FULL STACK direkt unter dem GARAGE-Einstieg.
 * Namen, Preise und Links kommen aus den WooCommerce-Produkten, nichts davon
 * steht fest im Theme. Ein fehlendes oder unveröffentlichtes Produkt fällt
 * weg. Gibt es weniger als zwei Stufen, erscheint der Abschnitt nicht.
 * Es gibt bewusst keinen Lagerhinweis und keine Lieferfrist: Die Karten
 * zeigen nur Name, Inhalt und Preis.
 *
 * @package Lindenweg16
 */

$lindenweg16_stufen = array(
	'base'       => array(
		'label' => __( 'Start', 'lindenweg16' ),
		'text'  => __( 'Basismodul und Brillenhalter.', 'lindenweg16' ),
	),
	'garage'     => array(
		'label' => __( 'Für die Ausfahrt (empfohlen)', 'lindenweg16' ),
		'text'  => __( 'Basismodul, Helmhalter, Schuhhalter und Multifunktionsablage.', 'lindenweg16' ),
	),
	'full-stack' => array(
		'label' => __( 'Alles', 'lindenweg16' ),
		'text'  => __( 'Basismodul und alle fünf Module.', 'lindenweg16' ),
	),
);

$lindenweg16_karten = array();

if ( function_exists( 'wc_get_product' ) ) {
	foreach ( $lindenweg16_stufen as $lindenweg16_slug => $lindenweg16_info ) {
		$lindenweg16_post = get_page_by_path( $lindenweg16_slug, OBJECT, 'product' );

		if ( ! $lindenweg16_post instanceof WP_Post || 'publish' !== $lindenweg16_post->post_status ) {
			continue;
		}

		$lindenweg16_product = wc_get_product( $lindenweg16_post->ID );

		if ( ! $lindenweg16_product ) {
			continue;
		}

		$lindenweg16_preis = $lindenweg16_product->is_type( 'variable' )
			? (float) $lindenweg16_product->get_variation_price( 'min', true )
			: (float) wc_get_price_to_display( $lindenweg16_product );

		$lindenweg16_karten[] = array(
			'name'    => strtoupper( str_replace( '-', ' ', $lindenweg16_slug ) ),
			'label'   => $lindenweg16_info['label'],
			'text'    => $lindenweg16_info['text'],
			'preis'   => $lindenweg16_preis,
			'url'     => get_permalink( $lindenweg16_product->get_id() ),
			'garage'  => 'garage' === $lindenweg16_slug,
		);
	}
}

if ( count( $lindenweg16_karten ) < 2 ) {
	return;
}
?>
<!-- wp:group {"tagName":"section","align":"wide","className":"lw16-section lw16-set-stufen","layout":{"type":"default"}} -->
<section class="wp-block-group alignwide lw16-section lw16-set-stufen" aria-labelledby="lw16-set-stufen-titel">
	<!-- wp:heading {"level":2} -->
	<h2 class="wp-block-heading" id="lw16-set-stufen-titel"><?php esc_html_e( 'Dein Weg: klein anfangen, wachsen', 'lindenweg16' ); ?></h2>
	<!-- /wp:heading -->

	<!-- wp:paragraph {"textColor":"text-muted"} -->
	<p class="has-text-muted-color has-text-color"><?php esc_html_e( 'Modular aufgebaut: Du startest klein und ergänzt Module, wenn mehr Gear dazukommt.', 'lindenweg16' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:html -->
	<div class="lw16-set-stufen__raster">
<?php foreach ( $lindenweg16_karten as $lindenweg16_karte ) : ?>
		<a class="lw16-set-stufen__karte<?php echo $lindenweg16_karte['garage'] ? ' lw16-set-stufen__karte--empfohlen' : ''; ?>" href="<?php echo esc_url( $lindenweg16_karte['url'] ); ?>">
			<span class="lw16-set-stufen__name"><?php echo esc_html( $lindenweg16_karte['name'] ); ?> &middot; <?php echo wp_kses_post( wc_price( $lindenweg16_karte['preis'] ) ); ?></span>
			<strong class="lw16-set-stufen__label"><?php echo esc_html( $lindenweg16_karte['label'] ); ?></strong>
			<span class="lw16-set-stufen__text"><?php echo esc_html( $lindenweg16_karte['text'] ); ?></span>
		</a>
<?php endforeach; ?>
	</div>
	<!-- /wp:html -->
</section>
<!-- /wp:group -->
