<?php
/**
 * Title: Montageplan – Startseite oben
 * Slug: lindenweg16/montageplan-start
 * Inserter: no
 * Description: Überschrift, Zeichnung des Haster Haken mit nummerierten Modulen und Stückliste mit Preisen (Stil „Montageplan“).
 *
 * @package Lindenweg16
 */

$lindenweg16_shop   = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/shop/' );
$lindenweg16_module = lindenweg16_stil_module();
?>
<!-- wp:group {"tagName":"section","align":"wide","className":"lw16-section lw16-mp","layout":{"type":"default"}} -->
<section class="wp-block-group alignwide lw16-section lw16-mp">
	<!-- wp:group {"className":"lw16-mp__kopf","layout":{"type":"default"}} -->
	<div class="wp-block-group lw16-mp__kopf">
		<!-- wp:heading {"level":1,"className":"lw16-mp__titel"} -->
		<h1 class="wp-block-heading lw16-mp__titel"><?php
			printf(
				/* translators: %s: hervorgehobenes Wort (Produktname). */
				esc_html__( 'Ordnung für dein Rad – mit dem %s', 'lindenweg16' ),
				'<mark style="background-color:rgba(0, 0, 0, 0)" class="has-inline-color">' . esc_html__( 'Haster Haken', 'lindenweg16' ) . '</mark>'
			);
		?></h1>
		<!-- /wp:heading -->

		<!-- wp:paragraph {"className":"lw16-mp__intro"} -->
		<p class="lw16-mp__intro"><?php esc_html_e( 'Eine senkrechte Holzstange, fünf Module: Helm, Brille, Gels und Riegel, Trinkflasche und Schuhe bekommen ihren festen Platz – direkt neben deinem Fahrrad. Handgemacht in Haste.', 'lindenweg16' ); ?></p>
		<!-- /wp:paragraph -->

		<!-- wp:buttons -->
		<div class="wp-block-buttons">
			<!-- wp:button {"className":"is-style-primary"} -->
			<div class="wp-block-button is-style-primary"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( lindenweg16_category_url( 'sets' ) ); ?>"><?php esc_html_e( 'Fertige Sets ansehen', 'lindenweg16' ); ?></a></div>
			<!-- /wp:button -->

			<!-- wp:button {"className":"is-style-soft"} -->
			<div class="wp-block-button is-style-soft"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( $lindenweg16_shop ); ?>"><?php esc_html_e( 'Zum Shop', 'lindenweg16' ); ?></a></div>
			<!-- /wp:button -->
		</div>
		<!-- /wp:buttons -->
	</div>
	<!-- /wp:group -->

	<!-- wp:html -->
	<div class="lw16-mp__blatt" data-lw16-plan>
		<figure class="lw16-mp__zeichnung">
			<?php echo lindenweg16_stil_zeichnung( 'plan' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- festes SVG, Texte escaped. ?>
		</figure>

		<div class="lw16-mp__liste">
			<h2 class="lw16-mp__liste-titel"><?php esc_html_e( 'Stückliste', 'lindenweg16' ); ?></h2>
			<ol class="lw16-stueckliste">
				<li class="lw16-stueckliste__zeile lw16-stueckliste__zeile--basis">
					<span class="lw16-stueckliste__pos" aria-hidden="true">0</span>
					<a class="lw16-stueckliste__name" href="<?php echo esc_url( lindenweg16_stil_modul_url( 'bsm' ) ); ?>"><?php esc_html_e( 'Basismodul', 'lindenweg16' ); ?></a>
					<span class="lw16-stueckliste__text"><?php esc_html_e( 'Holzstange, zwei Wandhalter, Montagematerial', 'lindenweg16' ); ?></span>
					<span class="lw16-stueckliste__preis"><?php echo esc_html( lindenweg16_stil_modul_preis( 'bsm' ) ); ?></span>
				</li>
				<?php
				$lindenweg16_i = 0;
				foreach ( $lindenweg16_module as $lindenweg16_kuerzel => $lindenweg16_m ) :
					++$lindenweg16_i;
					?>
				<li class="lw16-stueckliste__zeile" data-modul="<?php echo esc_attr( $lindenweg16_kuerzel ); ?>">
					<span class="lw16-stueckliste__pos" aria-hidden="true"><?php echo (int) $lindenweg16_i; ?></span>
					<a class="lw16-stueckliste__name" href="<?php echo esc_url( lindenweg16_stil_modul_url( $lindenweg16_kuerzel ) ); ?>"><?php echo esc_html( $lindenweg16_m['name'] ); ?></a>
					<span class="lw16-stueckliste__text"><?php echo esc_html( $lindenweg16_m['text'] ); ?></span>
					<span class="lw16-stueckliste__preis"><?php echo esc_html( lindenweg16_stil_modul_preis( $lindenweg16_kuerzel ) ); ?></span>
				</li>
				<?php endforeach; ?>
			</ol>
			<p class="lw16-mp__hinweis"><?php esc_html_e( 'Jedes Modul passt auf jede Stange – du kannst klein anfangen und später nachrüsten.', 'lindenweg16' ); ?></p>
		</div>

		<dl class="lw16-mp__schriftfeld">
			<div><dt><?php esc_html_e( 'Benennung', 'lindenweg16' ); ?></dt><dd><?php esc_html_e( 'Haster Haken', 'lindenweg16' ); ?></dd></div>
			<div><dt><?php esc_html_e( 'Werkstoff', 'lindenweg16' ); ?></dt><dd><?php esc_html_e( 'Holz, 3D-gedruckte Module', 'lindenweg16' ); ?></dd></div>
			<div><dt><?php esc_html_e( 'Hergestellt', 'lindenweg16' ); ?></dt><dd><?php esc_html_e( 'Lindenweg16, Haste', 'lindenweg16' ); ?></dd></div>
		</dl>
	</div>
	<!-- /wp:html -->
</section>
<!-- /wp:group -->
