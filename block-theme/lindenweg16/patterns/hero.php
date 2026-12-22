<?php
/**
 * Title: Hero mit Stickern
 * Slug: lindenweg16/hero
 * Categories: lindenweg16, featured, banner
 * Keywords: hero, startseite, headline, sticker
 * Viewport Width: 1400
 * Description: Eyebrow-Sticker, große Headline mit Marker, Unterzeile, zwei Buttons und ein großes Bild mit zwei schwebenden Stickern.
 *
 * @package Lindenweg16
 */

$lindenweg16_photo = lindenweg16_front_image( 'hero' );
$lindenweg16_shop = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/shop/' );

// Der Hauptknopf führt zum FULL-STACK-Set. Der Preis kommt aus dem WooCommerce-
// Produkt „full-stack“. Fehlt es oder ist es nicht veröffentlicht, führt der
// Knopf in den Shop.
$lindenweg16_main_url   = $lindenweg16_shop;
$lindenweg16_main_label = __( 'Zum Shop', 'lindenweg16' );

if ( function_exists( 'wc_get_product' ) ) {
	$lindenweg16_main_post    = get_page_by_path( 'full-stack', OBJECT, 'product' );
	$lindenweg16_main_product = $lindenweg16_main_post instanceof WP_Post && 'publish' === $lindenweg16_main_post->post_status ? wc_get_product( $lindenweg16_main_post->ID ) : null;

	if ( $lindenweg16_main_product ) {
		$lindenweg16_main_price = $lindenweg16_main_product->is_type( 'variable' )
			? (float) $lindenweg16_main_product->get_variation_price( 'min', true )
			: (float) wc_get_price_to_display( $lindenweg16_main_product );
		$lindenweg16_main_url   = get_permalink( $lindenweg16_main_product->get_id() );
		/* translators: %s: Preis, z. B. „94 €“. */
		$lindenweg16_main_label = sprintf( __( 'FULL STACK für %s', 'lindenweg16' ), html_entity_decode( wp_strip_all_tags( wc_price( $lindenweg16_main_price ) ), ENT_QUOTES, 'UTF-8' ) );
	}
}
?>
<!-- wp:group {"tagName":"section","align":"wide","className":"lw16-section lw16-hero","layout":{"type":"default"}} -->
<section class="wp-block-group alignwide lw16-section lw16-hero">
	<!-- wp:columns {"verticalAlignment":"center","className":"lw16-hero__columns"} -->
	<div class="wp-block-columns are-vertically-aligned-center lw16-hero__columns">
		<!-- wp:column {"verticalAlignment":"center","width":"52%","layout":{"type":"flex","orientation":"vertical"}} -->
		<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:52%">
			<!-- wp:group {"className":"lw16-hero__brand","layout":{"type":"flex","flexWrap":"nowrap","verticalAlignment":"center"}} -->
			<div class="wp-block-group lw16-hero__brand">
				<!-- wp:html -->
				<?php echo lindenweg16_haster_logo_svg( false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- festes SVG, Attribute escaped. ?>
				<!-- /wp:html -->

				<!-- wp:paragraph {"className":"is-style-sticker"} -->
				<p class="is-style-sticker"><?php esc_html_e( 'Handgemacht in Haste', 'lindenweg16' ); ?></p>
				<!-- /wp:paragraph -->
			</div>
			<!-- /wp:group -->

			<!-- wp:heading {"level":1,"fontSize":"hero"} -->
			<h1 class="wp-block-heading has-hero-font-size"><?php
				printf(
					/* translators: %s: hervorgehobenes Wort (Produktname). */
					esc_html__( 'Ordnung für dein Rad – mit dem %s', 'lindenweg16' ),
					'<mark style="background-color:rgba(0, 0, 0, 0)" class="has-inline-color">' . esc_html__( 'Haster Haken', 'lindenweg16' ) . '</mark>'
				);
			?></h1>
			<!-- /wp:heading -->

			<!-- wp:paragraph {"textColor":"text-muted","fontSize":"large"} -->
			<p class="has-text-muted-color has-text-color has-large-font-size"><?php esc_html_e( 'Eine Holzschiene, viele Module: Sonnenbrille, Gels und Riegel, Trinkflasche und Co. bekommen ihren festen Platz – direkt neben deinem Fahrrad. Kein Suchen mehr vor der Tour.', 'lindenweg16' ); ?></p>
			<!-- /wp:paragraph -->

			<!-- wp:buttons -->
			<div class="wp-block-buttons">
				<!-- wp:button {"className":"is-style-primary"} -->
				<div class="wp-block-button is-style-primary"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( $lindenweg16_main_url ); ?>"><?php echo esc_html( $lindenweg16_main_label ); ?></a></div>
				<!-- /wp:button -->

				<!-- wp:button {"className":"is-style-soft"} -->
				<div class="wp-block-button is-style-soft"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( lindenweg16_category_url( 'sets' ) ); ?>"><?php esc_html_e( 'Sets entdecken', 'lindenweg16' ); ?></a></div>
				<!-- /wp:button -->
			</div>
			<!-- /wp:buttons -->
		</div>
		<!-- /wp:column -->

		<!-- wp:column {"verticalAlignment":"center","width":"48%"} -->
		<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:48%">
			<!-- wp:group {"className":"lw16-hero__media","backgroundColor":"accent-3","layout":{"type":"default"}} -->
			<div class="wp-block-group lw16-hero__media has-accent-3-background-color has-background">
<?php if ( $lindenweg16_photo ) : ?>
				<!-- wp:image {"id":<?php echo (int) $lindenweg16_photo['id']; ?>,"sizeSlug":"large","linkDestination":"none","className":"lw16-hero__image lw16-photo"} -->
				<figure class="wp-block-image size-large lw16-hero__image lw16-photo"><img src="<?php echo esc_url( $lindenweg16_photo['url'] ); ?>" alt="<?php echo esc_attr( '' !== $lindenweg16_photo['alt'] ? $lindenweg16_photo['alt'] : __( 'Der Haster Haken an der Wand', 'lindenweg16' ) ); ?>" class="wp-image-<?php echo (int) $lindenweg16_photo['id']; ?>" fetchpriority="high" decoding="async" sizes="(max-width: 781px) 92vw, 620px"/></figure>
				<!-- /wp:image -->
<?php else : ?>
				<!-- wp:image {"sizeSlug":"full","linkDestination":"none","className":"lw16-hero__image"} -->
				<figure class="wp-block-image size-full lw16-hero__image"><img width="1400" height="933" fetchpriority="high" src="<?php echo esc_url( get_theme_file_uri( 'assets/images/haster-haken-startseite.jpg' ) ); ?>" alt="<?php esc_attr_e( 'Der Haster Haken: Holzschiene mit Sonnenbrille, Ablage für Gels und Riegel sowie Trinkflasche', 'lindenweg16' ); ?>"/></figure>
				<!-- /wp:image -->
<?php endif; ?>

				<!-- wp:paragraph {"className":"is-style-sticker lw16-hero__sticker lw16-hero__sticker--top lw16-icon lw16-icon--heart","backgroundColor":"accent-1"} -->
				<p class="is-style-sticker lw16-hero__sticker lw16-hero__sticker--top lw16-icon lw16-icon--heart has-accent-1-background-color has-background"><?php esc_html_e( 'Handgemacht', 'lindenweg16' ); ?></p>
				<!-- /wp:paragraph -->

				<!-- wp:paragraph {"className":"is-style-sticker lw16-hero__sticker lw16-hero__sticker--bottom lw16-icon lw16-icon--truck","backgroundColor":"accent-4"} -->
				<p class="is-style-sticker lw16-hero__sticker lw16-hero__sticker--bottom lw16-icon lw16-icon--truck has-accent-4-background-color has-background"><?php esc_html_e( 'Modular erweiterbar', 'lindenweg16' ); ?></p>
				<!-- /wp:paragraph -->
			</div>
			<!-- /wp:group -->
		</div>
		<!-- /wp:column -->
	</div>
	<!-- /wp:columns -->
</section>
<!-- /wp:group -->
