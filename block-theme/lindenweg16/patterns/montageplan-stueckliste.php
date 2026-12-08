<?php
/**
 * Title: Montageplan – Sets als Bausätze
 * Slug: lindenweg16/montageplan-stueckliste
 * Inserter: no
 * Description: Die Sets aus der Kategorie „Sets“ als Zeilen mit Foto, Beschreibung und Preis (Stil „Montageplan“).
 *
 * @package Lindenweg16
 */

$lindenweg16_sets = get_term_by( 'slug', 'sets', 'product_cat' );
$lindenweg16_tax  = $lindenweg16_sets ? array( 'product_cat' => array( (int) $lindenweg16_sets->term_id ) ) : (object) array();
?>
<!-- wp:group {"tagName":"section","align":"wide","className":"lw16-section lw16-mp-sets","layout":{"type":"default"}} -->
<section class="wp-block-group alignwide lw16-section lw16-mp-sets">
	<!-- wp:group {"className":"lw16-mp-sets__kopf","layout":{"type":"default"}} -->
	<div class="wp-block-group lw16-mp-sets__kopf">
		<!-- wp:heading -->
		<h2 class="wp-block-heading"><?php esc_html_e( 'Oder gleich als Set', 'lindenweg16' ); ?></h2>
		<!-- /wp:heading -->
		<!-- wp:paragraph -->
		<p><?php esc_html_e( 'Fertig zusammengestellt: Stange und passende Module in einem Paket. Auspacken, anschrauben, losfahren.', 'lindenweg16' ); ?></p>
		<!-- /wp:paragraph -->
	</div>
	<!-- /wp:group -->

	<!-- wp:woocommerce/product-collection {"queryId":31,"query":{"perPage":3,"pages":1,"offset":0,"postType":"product","order":"asc","orderBy":"price","search":"","exclude":[],"inherit":false,"taxQuery":<?php echo wp_json_encode( $lindenweg16_tax ); ?>,"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","onbackorder","outofstock"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[],"filterable":false,"relatedBy":{"categories":true,"tags":true}},"tagName":"div","displayLayout":{"type":"list","columns":1,"shrinkColumns":true},"dimensions":{"widthType":"fill"},"hideControls":["inherit","order","filterable"],"queryContextIncludes":["collection"],"className":"lw16-mp-sets__liste"} -->
	<div class="wp-block-woocommerce-product-collection lw16-mp-sets__liste">
		<!-- wp:woocommerce/product-template -->
		<!-- wp:woocommerce/product-image {"showSaleBadge":false,"isDescendentOfQueryLoop":true,"className":"lw16-mp-sets__bild"} /-->
		<!-- wp:group {"className":"lw16-mp-sets__text","layout":{"type":"default"}} -->
		<div class="wp-block-group lw16-mp-sets__text">
			<!-- wp:post-title {"level":3,"isLink":true,"__woocommerceNamespace":"woocommerce/product-collection/product-title"} /-->
			<!-- wp:woocommerce/product-summary {"isDescendentOfQueryLoop":true,"showDescriptionIfEmpty":true,"summaryLength":28} /-->
		</div>
		<!-- /wp:group -->
		<!-- wp:group {"className":"lw16-mp-sets__kauf","layout":{"type":"default"}} -->
		<div class="wp-block-group lw16-mp-sets__kauf">
			<!-- wp:woocommerce/product-price {"isDescendentOfQueryLoop":true} /-->
			<!-- wp:woocommerce/product-button {"isDescendentOfQueryLoop":true} /-->
		</div>
		<!-- /wp:group -->
		<!-- /wp:woocommerce/product-template -->
	</div>
	<!-- /wp:woocommerce/product-collection -->
</section>
<!-- /wp:group -->
