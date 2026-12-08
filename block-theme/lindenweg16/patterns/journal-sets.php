<?php
/**
 * Title: Werkstatt-Journal – Sets
 * Slug: lindenweg16/journal-sets
 * Inserter: no
 * Description: Die Produkte der Kategorie „Sets“: Titel links, drei Fotos mit Name, Preis und kurzem Text rechts (Stil „Werkstatt-Journal“).
 *
 * @package Lindenweg16
 */

$lindenweg16_term = get_term_by( 'slug', 'sets', 'product_cat' );
$lindenweg16_tax  = $lindenweg16_term ? array( 'product_cat' => array( (int) $lindenweg16_term->term_id ) ) : (object) array();
?>
<!-- wp:group {"tagName":"section","align":"wide","anchor":"sets","className":"lw16-journal-regal","layout":{"type":"default"}} -->
<section id="sets" class="wp-block-group alignwide lw16-journal-regal">
	<!-- wp:group {"className":"lw16-journal-regal__kopf","layout":{"type":"default"}} -->
	<div class="wp-block-group lw16-journal-regal__kopf">
		<!-- wp:heading -->
		<h2 class="wp-block-heading"><?php esc_html_e( 'Wenn du nicht einzeln aussuchen willst', 'lindenweg16' ); ?></h2>
		<!-- /wp:heading -->
		<!-- wp:paragraph -->
		<p><?php esc_html_e( 'Drei Sets mit Stange und passenden Modulen in einem Paket.', 'lindenweg16' ); ?></p>
		<!-- /wp:paragraph -->
		<!-- wp:paragraph {"className":"lw16-journal-regal__alle"} -->
		<p class="lw16-journal-regal__alle"><a href="<?php echo esc_url( lindenweg16_category_url( 'sets' ) ); ?>"><?php esc_html_e( 'Alle Sets ansehen', 'lindenweg16' ); ?></a></p>
		<!-- /wp:paragraph -->
	</div>
	<!-- /wp:group -->

	<!-- wp:woocommerce/product-collection {"queryId":61,"query":{"perPage":3,"pages":1,"offset":0,"postType":"product","order":"asc","orderBy":"price","search":"","exclude":[],"inherit":false,"taxQuery":<?php echo wp_json_encode( $lindenweg16_tax ); ?>,"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","onbackorder","outofstock"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[],"filterable":false,"relatedBy":{"categories":true,"tags":true}},"tagName":"div","displayLayout":{"type":"flex","columns":3,"shrinkColumns":true},"dimensions":{"widthType":"fill"},"hideControls":["inherit","order","filterable"],"queryContextIncludes":["collection"],"className":"lw16-products lw16-journal-regal__raster"} -->
	<div class="wp-block-woocommerce-product-collection lw16-products lw16-journal-regal__raster">
		<!-- wp:woocommerce/product-template -->
		<!-- wp:woocommerce/product-image {"showSaleBadge":false,"isDescendentOfQueryLoop":true} /-->
		<!-- wp:group {"className":"lw16-journal-karte__zeile","layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"space-between","verticalAlignment":"top"}} -->
		<div class="wp-block-group lw16-journal-karte__zeile">
			<!-- wp:post-title {"level":3,"isLink":true,"__woocommerceNamespace":"woocommerce/product-collection/product-title"} /-->
			<!-- wp:woocommerce/product-price {"isDescendentOfQueryLoop":true} /-->
		</div>
		<!-- /wp:group -->
		<!-- wp:woocommerce/product-summary {"isDescendentOfQueryLoop":true,"showDescriptionIfEmpty":true,"summaryLength":16} /-->
		<!-- /wp:woocommerce/product-template -->
	</div>
	<!-- /wp:woocommerce/product-collection -->
</section>
<!-- /wp:group -->
