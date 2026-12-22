<?php
/**
 * Title: GARAGE-Einstieg (Startseite)
 * Slug: lindenweg16/hidden-garage-einstieg
 * Inserter: no
 *
 * Prominenter Einstieg auf das GARAGE-Set ganz oben auf der Startseite.
 * Preis und Bild kommen aus dem WooCommerce-Produkt „garage“, nichts davon
 * steht fest im Theme. Fehlt das Produkt oder ist es nicht veröffentlicht,
 * erscheint der Abschnitt nicht.
 *
 * @package Lindenweg16
 */

$lindenweg16_garage = null;

if ( function_exists( 'wc_get_product' ) ) {
	$lindenweg16_post = get_page_by_path( 'garage', OBJECT, 'product' );

	if ( $lindenweg16_post instanceof WP_Post && 'publish' === $lindenweg16_post->post_status ) {
		$lindenweg16_garage = wc_get_product( $lindenweg16_post->ID );
	}
}

if ( ! $lindenweg16_garage ) {
	return;
}

$lindenweg16_price = $lindenweg16_garage->is_type( 'variable' )
	? (float) $lindenweg16_garage->get_variation_price( 'min', true )
	: (float) wc_get_price_to_display( $lindenweg16_garage );
$lindenweg16_image = (int) $lindenweg16_garage->get_image_id();
$lindenweg16_url   = get_permalink( $lindenweg16_garage->get_id() );
?>
<!-- wp:group {"tagName":"section","align":"wide","className":"lw16-section lw16-garage-einstieg","layout":{"type":"default"}} -->
<section class="wp-block-group alignwide lw16-section lw16-garage-einstieg" aria-labelledby="lw16-garage-einstieg-titel">
	<!-- wp:columns {"verticalAlignment":"center"} -->
	<div class="wp-block-columns are-vertically-aligned-center">
		<!-- wp:column {"verticalAlignment":"center","width":"55%"} -->
		<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:55%">
			<!-- wp:paragraph {"className":"is-style-eyebrow"} -->
			<p class="is-style-eyebrow"><?php esc_html_e( 'Handgemacht in Haste', 'lindenweg16' ); ?></p>
			<!-- /wp:paragraph -->

			<!-- wp:heading {"level":2,"fontSize":"xx-large"} -->
			<h2 class="wp-block-heading has-xx-large-font-size" id="lw16-garage-einstieg-titel"><?php esc_html_e( 'Helm, Schuhe, Zubehör. Alles an einem Platz.', 'lindenweg16' ); ?></h2>
			<!-- /wp:heading -->

			<!-- wp:paragraph {"textColor":"text-muted","fontSize":"large"} -->
			<p class="has-text-muted-color has-text-color has-large-font-size"><?php esc_html_e( 'Massivholz und 3D-Druck, modular gebaut. Fang mit dem GARAGE-Set an und baue deine Wand weiter, wenn dein Gear wächst.', 'lindenweg16' ); ?></p>
			<!-- /wp:paragraph -->

			<!-- wp:paragraph {"className":"lw16-garage-einstieg__preis"} -->
			<p class="lw16-garage-einstieg__preis"><?php
				/* translators: %s: Preis des GARAGE-Sets, z. B. „64,00 €“. */
				printf( esc_html__( 'GARAGE-Set: Helm, Radschuhe und Ablage für %s', 'lindenweg16' ), wp_kses_post( wc_price( $lindenweg16_price ) ) );
			?></p>
			<!-- /wp:paragraph -->

			<!-- wp:buttons -->
			<div class="wp-block-buttons">
				<!-- wp:button {"className":"is-style-primary"} -->
				<div class="wp-block-button is-style-primary"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( $lindenweg16_url ); ?>"><?php esc_html_e( 'GARAGE-Set ansehen', 'lindenweg16' ); ?></a></div>
				<!-- /wp:button -->

				<!-- wp:button {"className":"is-style-soft"} -->
				<div class="wp-block-button is-style-soft"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( lindenweg16_category_url( 'sets' ) ); ?>"><?php esc_html_e( 'Alle Sets ansehen', 'lindenweg16' ); ?></a></div>
				<!-- /wp:button -->
			</div>
			<!-- /wp:buttons -->
		</div>
		<!-- /wp:column -->

<?php if ( $lindenweg16_image ) : ?>
		<!-- wp:column {"verticalAlignment":"center","width":"45%"} -->
		<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:45%">
			<!-- wp:html -->
			<?php echo wp_get_attachment_image( $lindenweg16_image, 'large', false, array( 'class' => 'lw16-garage-einstieg__bild lw16-photo', 'alt' => __( 'GARAGE-Set: Wandhalterung für Fahrradzubehör', 'lindenweg16' ), 'loading' => 'eager', 'sizes' => '(max-width: 781px) 92vw, 560px' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Kern-Funktion, escaped. ?>
			<!-- /wp:html -->
		</div>
		<!-- /wp:column -->
<?php endif; ?>
	</div>
	<!-- /wp:columns -->
</section>
<!-- /wp:group -->
