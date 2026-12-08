<?php
/**
 * Title: Systemkatalog – Module
 * Slug: lindenweg16/katalog-module
 * Inserter: no
 * Description: Die Produkte der Kategorie „Module“ als ruhiges Katalograster mit großen Fotos (Stil „Systemkatalog“).
 *
 * @package Lindenweg16
 */

$lindenweg16_term = get_term_by( 'slug', 'module', 'product_cat' );
$lindenweg16_tax  = $lindenweg16_term ? array( 'product_cat' => array( (int) $lindenweg16_term->term_id ) ) : (object) array();
?>
<!-- wp:group {"tagName":"section","align":"wide","anchor":"module","className":"lw16-section lw16-kat lw16-kat--module","layout":{"type":"default"}} -->
<section id="module" class="wp-block-group alignwide lw16-section lw16-kat lw16-kat--module">
	<!-- wp:group {"className":"lw16-kat__kopf","layout":{"type":"default"}} -->
	<div class="wp-block-group lw16-kat__kopf">
		<!-- wp:heading -->
		<h2 class="wp-block-heading"><?php esc_html_e( 'Einzeln nachrüsten', 'lindenweg16' ); ?></h2>
		<!-- /wp:heading -->
		<!-- wp:paragraph -->
		<p><?php esc_html_e( 'Jedes Modul passt auf jede Stange. Fang klein an und ergänze, wenn neues Rad-Gear dazukommt.', 'lindenweg16' ); ?></p>
		<!-- /wp:paragraph -->
	</div>
	<!-- /wp:group -->

	<!-- wp:woocommerce/product-collection {"queryId":42,"query":{"perPage":6,"pages":1,"offset":0,"postType":"product","order":"asc","orderBy":"price","search":"","exclude":[],"inherit":false,"taxQuery":<?php echo wp_json_encode( $lindenweg16_tax ); ?>,"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","onbackorder","outofstock"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[],"filterable":false,"relatedBy":{"categories":true,"tags":true}},"tagName":"div","displayLayout":{"type":"flex","columns":3,"shrinkColumns":true},"dimensions":{"widthType":"fill"},"hideControls":["inherit","order","filterable"],"queryContextIncludes":["collection"],"className":"lw16-products lw16-kat__raster lw16-kat__raster--module"} -->
	<div class="wp-block-woocommerce-product-collection lw16-products lw16-kat__raster lw16-kat__raster--module">
		<!-- wp:woocommerce/product-template -->
		<!-- wp:woocommerce/product-image {"showSaleBadge":false,"isDescendentOfQueryLoop":true} /-->
		<!-- wp:post-title {"level":3,"isLink":true,"__woocommerceNamespace":"woocommerce/product-collection/product-title"} /-->
		<!-- wp:woocommerce/product-summary {"isDescendentOfQueryLoop":true,"showDescriptionIfEmpty":true,"summaryLength":24} /-->
		<!-- wp:group {"className":"lw16-kat__kauf","layout":{"type":"default"}} -->
		<div class="wp-block-group lw16-kat__kauf">
			<!-- wp:woocommerce/product-price {"isDescendentOfQueryLoop":true} /-->
			<!-- wp:woocommerce/product-button {"isDescendentOfQueryLoop":true} /-->
		</div>
		<!-- /wp:group -->
		<!-- /wp:woocommerce/product-template -->
	</div>
	<!-- /wp:woocommerce/product-collection -->
</section>
<!-- /wp:group -->
