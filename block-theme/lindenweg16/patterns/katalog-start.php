<?php
/**
 * Title: Systemkatalog – Startseite oben
 * Slug: lindenweg16/katalog-start
 * Inserter: no
 * Description: Großes Produktfoto, Überschrift, Einstiegspreis der Sets und zwei Knöpfe (Stil „Systemkatalog“).
 *
 * @package Lindenweg16
 */

$lindenweg16_photo = lindenweg16_front_image( 'hero' );
$lindenweg16_shop  = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/shop/' );
$lindenweg16_ab    = '';
if ( function_exists( 'wc_get_products' ) ) {
	$lindenweg16_preise = array();
	foreach ( wc_get_products( array( 'status' => 'publish', 'limit' => 20, 'category' => array( 'sets' ) ) ) as $lindenweg16_set ) {
		if ( '' !== (string) $lindenweg16_set->get_price() ) {
			$lindenweg16_preise[] = (float) $lindenweg16_set->get_price();
		}
	}
	if ( $lindenweg16_preise ) {
		$lindenweg16_ab = wp_strip_all_tags( wc_price( min( $lindenweg16_preise ) ) );
	}
}
?>
<!-- wp:group {"tagName":"section","align":"wide","className":"lw16-section lw16-kat lw16-kat--start","layout":{"type":"default"}} -->
<section class="wp-block-group alignwide lw16-section lw16-kat lw16-kat--start">
	<!-- wp:group {"className":"lw16-kat-start","layout":{"type":"default"}} -->
	<div class="wp-block-group lw16-kat-start">
		<!-- wp:group {"className":"lw16-kat-start__text","layout":{"type":"default"}} -->
		<div class="wp-block-group lw16-kat-start__text">
			<!-- wp:heading {"level":1,"className":"lw16-kat-start__titel"} -->
			<h1 class="wp-block-heading lw16-kat-start__titel"><?php esc_html_e( 'Ordnung für dein Rad – mit dem Haster Haken', 'lindenweg16' ); ?></h1>
			<!-- /wp:heading -->

			<!-- wp:paragraph {"className":"lw16-kat-start__intro"} -->
			<p class="lw16-kat-start__intro"><?php esc_html_e( 'Eine senkrechte Holzstange an der Wand, daran die Module, die du brauchst: Helm, Brille, Gels und Riegel, Trinkflasche, Schuhe. Handgemacht in Haste.', 'lindenweg16' ); ?></p>
			<!-- /wp:paragraph -->

<?php if ( $lindenweg16_ab ) : ?>
			<!-- wp:paragraph {"className":"lw16-kat-start__preis"} -->
			<p class="lw16-kat-start__preis"><?php
				/* translators: %s: Preis des günstigsten Sets. */
				printf( esc_html__( 'Sets ab %s', 'lindenweg16' ), '<span class="lw-mono">' . esc_html( $lindenweg16_ab ) . '</span>' );
			?></p>
			<!-- /wp:paragraph -->
<?php endif; ?>

			<!-- wp:buttons -->
			<div class="wp-block-buttons">
				<!-- wp:button {"className":"is-style-primary"} -->
				<div class="wp-block-button is-style-primary"><a class="wp-block-button__link wp-element-button" href="#sets"><?php esc_html_e( 'Sets ansehen', 'lindenweg16' ); ?></a></div>
				<!-- /wp:button -->

				<!-- wp:button {"className":"is-style-soft"} -->
				<div class="wp-block-button is-style-soft"><a class="wp-block-button__link wp-element-button" href="#module"><?php esc_html_e( 'Module einzeln', 'lindenweg16' ); ?></a></div>
				<!-- /wp:button -->
			</div>
			<!-- /wp:buttons -->
		</div>
		<!-- /wp:group -->

		<!-- wp:group {"className":"lw16-kat-start__foto","layout":{"type":"default"}} -->
		<div class="wp-block-group lw16-kat-start__foto">
<?php if ( $lindenweg16_photo ) : ?>
			<!-- wp:image {"id":<?php echo (int) $lindenweg16_photo['id']; ?>,"sizeSlug":"large","linkDestination":"none"} -->
			<figure class="wp-block-image size-large"><img src="<?php echo esc_url( $lindenweg16_photo['url'] ); ?>" alt="<?php echo esc_attr( '' !== $lindenweg16_photo['alt'] ? $lindenweg16_photo['alt'] : __( 'Der Haster Haken an der Wand: Holzstange mit Helm, Brille, Ablage, Trinkflasche und Radschuhen', 'lindenweg16' ) ); ?>" class="wp-image-<?php echo (int) $lindenweg16_photo['id']; ?>" fetchpriority="high" decoding="async" sizes="(max-width: 781px) 100vw, 720px"/></figure>
			<!-- /wp:image -->
<?php else : ?>
			<!-- wp:image {"sizeSlug":"full","linkDestination":"none"} -->
			<figure class="wp-block-image size-full"><img width="1400" height="933" fetchpriority="high" src="<?php echo esc_url( get_theme_file_uri( 'assets/images/haster-haken-startseite.jpg' ) ); ?>" alt="<?php esc_attr_e( 'Der Haster Haken: Holzstange mit Sonnenbrille, Ablage für Gels und Riegel sowie Trinkflasche', 'lindenweg16' ); ?>"/></figure>
			<!-- /wp:image -->
<?php endif; ?>
		</div>
		<!-- /wp:group -->
	</div>
	<!-- /wp:group -->
</section>
<!-- /wp:group -->
