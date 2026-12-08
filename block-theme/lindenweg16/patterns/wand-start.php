<?php
/**
 * Title: Werkzeugwand – Startseite oben
 * Slug: lindenweg16/wand-start
 * Inserter: no
 * Description: Die Startseite als Wand: Überschrift und die Holzstange mit einem umrissenen Platz je Modul, Name und Preis; Module im Warenkorb füllen ihren Platz (Stil „Werkzeugwand“).
 *
 * @package Lindenweg16
 */

$lindenweg16_anzahl = count( lindenweg16_stil_module() );
?>
<!-- wp:group {"tagName":"section","align":"full","className":"lw16-section lw16-wand","layout":{"type":"default"}} -->
<section class="wp-block-group alignfull lw16-section lw16-wand">
	<!-- wp:group {"className":"lw16-wand__innen","layout":{"type":"default"}} -->
	<div class="wp-block-group lw16-wand__innen">
		<!-- wp:group {"className":"lw16-wand__text","layout":{"type":"default"}} -->
		<div class="wp-block-group lw16-wand__text">
			<!-- wp:heading {"level":1,"className":"lw16-wand__titel"} -->
			<h1 class="wp-block-heading lw16-wand__titel"><?php esc_html_e( 'Jedes Teil hat seinen Platz.', 'lindenweg16' ); ?></h1>
			<!-- /wp:heading -->

			<!-- wp:paragraph {"className":"lw16-wand__intro"} -->
			<p class="lw16-wand__intro"><?php esc_html_e( 'Der Haster Haken ist eine senkrechte Holzstange für die Wand neben deinem Fahrrad. Daran hängen Helm, Brille, Gels und Riegel, Trinkflasche und Schuhe – jedes Modul einzeln oder als Set. Handgemacht in Haste.', 'lindenweg16' ); ?></p>
			<!-- /wp:paragraph -->

			<!-- wp:html -->
			<p class="lw16-wand__status" data-wand-status data-vorlage="<?php echo esc_attr( sprintf( /* translators: 1: Platzhalter für die Anzahl, 2: Anzahl aller Plätze. */ __( '%1$s von %2$d Plätzen in deinem Warenkorb', 'lindenweg16' ), '%d', $lindenweg16_anzahl ) ); ?>"><?php esc_html_e( 'Tipp auf einen Platz, um das Modul anzusehen.', 'lindenweg16' ); ?></p>
			<!-- /wp:html -->

			<!-- wp:buttons -->
			<div class="wp-block-buttons">
				<!-- wp:button {"className":"is-style-primary"} -->
				<div class="wp-block-button is-style-primary"><a class="wp-block-button__link wp-element-button" href="#sets"><?php esc_html_e( 'Alles auf einmal: die Sets', 'lindenweg16' ); ?></a></div>
				<!-- /wp:button -->
			</div>
			<!-- /wp:buttons -->
		</div>
		<!-- /wp:group -->

		<!-- wp:html -->
		<nav class="lw16-wand__brett" aria-label="<?php esc_attr_e( 'Module des Haster Haken', 'lindenweg16' ); ?>" data-lw16-wand data-rest="<?php echo esc_url( rest_url() ); ?>">
			<?php echo lindenweg16_stil_zeichnung( 'wand' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- festes SVG, Texte escaped. ?>
			<a class="lw16-wand__basis" href="<?php echo esc_url( lindenweg16_stil_modul_url( 'bsm' ) ); ?>"><?php
				/* translators: %s: Preis des Basismoduls. */
				printf( esc_html__( 'Stange mit Wandhaltern: Basismodul %s', 'lindenweg16' ), '<span class="lw-mono">' . esc_html( lindenweg16_stil_modul_preis( 'bsm' ) ) . '</span>' );
			?></a>
		</nav>
		<!-- /wp:html -->
	</div>
	<!-- /wp:group -->
</section>
<!-- /wp:group -->
