<?php
/**
 * Title: Vorteile (modular, Ordnung, handgemacht)
 * Slug: lindenweg16/vorteile
 * Categories: lindenweg16
 * Keywords: vorteile, modular, ordnung, handgemacht, holz, 3d-druck
 * Viewport Width: 1200
 * Description: Drei Karten direkt unter dem Hero: Ordnung statt Suchen, modular erweiterbar, handgemacht aus Holz und 3D-Druck.
 *
 * @package Lindenweg16
 */

$lindenweg16_vorteile = array(
	array(
		'color' => 'accent-1',
		'title' => __( 'Jedes Teil an seinem Platz', 'lindenweg16' ),
		'text'  => __( 'Helm im Flur, Schuhe unterm Tisch, Schlüssel irgendwo: Das hat ein Ende. Ein Griff, und du hast alles beisammen.', 'lindenweg16' ),
	),
	array(
		'color' => 'accent-3',
		'title' => __( 'Modular erweiterbar', 'lindenweg16' ),
		'text'  => __( 'Alle Module hängen an derselben Holzschiene. Du startest klein und ergänzt, wenn mehr Gear dazukommt.', 'lindenweg16' ),
	),
	array(
		'color' => 'accent-4',
		'title' => __( 'Handgemacht in Haste', 'lindenweg16' ),
		'text'  => __( 'Massivholz und 3D-Druck, in kleiner Auflage gefertigt am Lindenweg 16. Keine Massenware.', 'lindenweg16' ),
	),
);
?>
<!-- wp:group {"tagName":"section","align":"wide","className":"lw16-section lw16-vorteile","layout":{"type":"default"}} -->
<section class="wp-block-group alignwide lw16-section lw16-vorteile">
	<!-- wp:columns {"className":"lw16-steps"} -->
	<div class="wp-block-columns lw16-steps">
<?php foreach ( $lindenweg16_vorteile as $lindenweg16_v ) : ?>
		<!-- wp:column {"className":"lw16-step"} -->
		<div class="wp-block-column lw16-step">
			<!-- wp:group {"backgroundColor":"<?php echo esc_attr( $lindenweg16_v['color'] ); ?>","style":{"border":{"radius":"16px"},"spacing":{"padding":{"top":"var:preset|spacing|30","bottom":"var:preset|spacing|30","left":"var:preset|spacing|30","right":"var:preset|spacing|30"}}},"layout":{"type":"default"}} -->
			<div class="wp-block-group has-<?php echo esc_attr( $lindenweg16_v['color'] ); ?>-background-color has-background" style="border-radius:16px;padding-top:var(--wp--preset--spacing--30);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--30)">
				<!-- wp:heading {"level":3,"fontSize":"large"} -->
				<h3 class="wp-block-heading has-large-font-size"><?php echo esc_html( $lindenweg16_v['title'] ); ?></h3>
				<!-- /wp:heading -->
				<!-- wp:paragraph -->
				<p><?php echo esc_html( $lindenweg16_v['text'] ); ?></p>
				<!-- /wp:paragraph -->
			</div>
			<!-- /wp:group -->
		</div>
		<!-- /wp:column -->
<?php endforeach; ?>
	</div>
	<!-- /wp:columns -->
</section>
<!-- /wp:group -->
