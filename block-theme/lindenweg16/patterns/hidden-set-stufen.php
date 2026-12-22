<?php
/**
 * Title: Dein Weg (Sets DAILY, GARAGE, FULL STACK)
 * Slug: lindenweg16/hidden-set-stufen
 * Inserter: no
 *
 * Drei Sets als normale Produktkarten (Foto, Name, Preis, Knopf), im selben
 * Raster wie „Neu aus der Werkstatt“. Die Sets kommen über ihre Adressen
 * daily, garage und full-stack aus WooCommerce, GARAGE ist hervorgehoben.
 * Ein nicht veröffentlichtes
 * Set (Entwurf) erscheint nicht. Sind weniger als zwei Sets veröffentlicht,
 * entfällt der Abschnitt. Der Abschnitt nennt weder Lagerbestand noch
 * Lieferfrist.
 *
 * @package Lindenweg16
 */

$lindenweg16_ids    = array();
$lindenweg16_garage = 0;

foreach ( array( 'daily', 'garage', 'full-stack' ) as $lindenweg16_slug ) {
	$lindenweg16_post = get_page_by_path( $lindenweg16_slug, OBJECT, 'product' );

	if ( $lindenweg16_post instanceof WP_Post && 'publish' === $lindenweg16_post->post_status ) {
		$lindenweg16_ids[] = (int) $lindenweg16_post->ID;

		if ( 'garage' === $lindenweg16_slug ) {
			$lindenweg16_garage = (int) $lindenweg16_post->ID;
		}
	}
}

if ( count( $lindenweg16_ids ) < 2 ) {
	return;
}

$lindenweg16_query = array(
	'perPage'                      => count( $lindenweg16_ids ),
	'pages'                        => 1,
	'offset'                       => 0,
	'postType'                     => 'product',
	'order'                        => 'asc',
	'orderBy'                      => 'price',
	'search'                       => '',
	'exclude'                      => array(),
	'inherit'                      => false,
	'taxQuery'                     => new stdClass(),
	'isProductCollectionBlock'     => true,
	'featured'                     => false,
	'woocommerceOnSale'            => false,
	'woocommerceStockStatus'       => array( 'instock', 'onbackorder', 'outofstock' ),
	'woocommerceAttributes'        => array(),
	'woocommerceHandPickedProducts' => $lindenweg16_ids,
	'filterable'                   => false,
	'relatedBy'                    => array(
		'categories' => true,
		'tags'       => true,
	),
);
?>
<!-- wp:group {"tagName":"section","align":"wide","className":"lw16-section lw16-set-stufen","layout":{"type":"default"}} -->
<section class="wp-block-group alignwide lw16-section lw16-set-stufen">
	<!-- wp:group {"className":"lw16-section-head","layout":{"type":"flex","flexWrap":"wrap","justifyContent":"space-between","verticalAlignment":"bottom"}} -->
	<div class="wp-block-group lw16-section-head">
		<!-- wp:group {"layout":{"type":"flex","orientation":"vertical"}} -->
		<div class="wp-block-group">
			<!-- wp:paragraph {"className":"is-style-eyebrow"} -->
			<p class="is-style-eyebrow"><?php esc_html_e( 'Dein Weg', 'lindenweg16' ); ?></p>
			<!-- /wp:paragraph -->
			<!-- wp:heading -->
			<h2 class="wp-block-heading"><?php esc_html_e( 'Klein anfangen, wachsen', 'lindenweg16' ); ?></h2>
			<!-- /wp:heading -->
		</div>
		<!-- /wp:group -->

		<!-- wp:paragraph -->
		<p><a href="<?php echo esc_url( lindenweg16_category_url( 'sets' ) ); ?>"><?php esc_html_e( 'Alle Sets ansehen →', 'lindenweg16' ); ?></a></p>
		<!-- /wp:paragraph -->
	</div>
	<!-- /wp:group -->

	<!-- wp:paragraph {"textColor":"text-muted"} -->
	<p class="has-text-muted-color has-text-color"><?php esc_html_e( 'Modular aufgebaut: Du startest klein und ergänzt Module, wenn mehr Gear dazukommt.', 'lindenweg16' ); ?></p>
	<!-- /wp:paragraph -->

<?php if ( $lindenweg16_garage ) : ?>
	<!-- wp:html -->
	<style>.lw16-set-stufen .wc-block-product.post-<?php echo (int) $lindenweg16_garage; ?>{outline:3px solid var(--wp--preset--color--sale);outline-offset:-3px}</style>
	<!-- /wp:html -->
<?php endif; ?>

	<!-- wp:woocommerce/product-collection <?php echo wp_json_encode( array(
		'queryId'              => 71,
		'query'                => $lindenweg16_query,
		'tagName'              => 'div',
		'displayLayout'        => array( 'type' => 'flex', 'columns' => 3, 'shrinkColumns' => true ),
		'dimensions'           => array( 'widthType' => 'fill' ),
		'hideControls'         => array( 'inherit', 'order', 'filterable' ),
		'queryContextIncludes' => array( 'collection' ),
		'className'            => 'lw16-products',
	) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode eigener Werte. ?> -->
	<div class="wp-block-woocommerce-product-collection lw16-products">
		<?php echo lindenweg16_product_card_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- feste Blockvorlage ohne Nutzerdaten. ?>
	</div>
	<!-- /wp:woocommerce/product-collection -->
</section>
<!-- /wp:group -->
