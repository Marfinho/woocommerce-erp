<?php
/**
 * Title: Werkstatt-Journal – Aufmacher
 * Slug: lindenweg16/journal-start
 * Inserter: no
 * Description: Großes Foto im Einsatz, Überschrift, Vorspann und der erste Text mit verlinkten Modulen und Preisen (Stil „Werkstatt-Journal“).
 *
 * @package Lindenweg16
 */

$lindenweg16_titelbild = lindenweg16_journal_bild( 'titel', '(min-width: 1440px) 1328px, calc(100vw - 2rem)' );

/**
 * Ein Modul als Link im Fließtext: „Helmhalter 15,00 €“.
 *
 * @param string $kuerzel Kürzel wie „hmhr“.
 * @param string $name    Linktext.
 */
$lindenweg16_im_text = static function ( string $kuerzel, string $name ): string {
	$preis = lindenweg16_stil_modul_preis( $kuerzel );

	return sprintf(
		'<a class="lw16-journal__produkt" href="%1$s">%2$s%3$s</a>',
		esc_url( lindenweg16_stil_modul_url( $kuerzel ) ),
		esc_html( $name ),
		$preis ? ' <span class="lw16-journal__preis">' . esc_html( $preis ) . '</span>' : ''
	);
};
?>
<?php if ( $lindenweg16_titelbild ) : ?>
<!-- wp:html -->
<figure class="lw16-journal-titelbild alignwide"><?php echo $lindenweg16_titelbild; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_attachment_image. ?></figure>
<!-- /wp:html -->
<?php endif; ?>

<!-- wp:group {"tagName":"section","align":"wide","className":"lw16-journal-aufmacher","layout":{"type":"default"}} -->
<section class="wp-block-group alignwide lw16-journal-aufmacher">
	<!-- wp:heading {"level":1} -->
	<h1 class="wp-block-heading"><?php esc_html_e( 'Der Flur war voll. Also haben wir eine Stange an die Wand geschraubt.', 'lindenweg16' ); ?></h1>
	<!-- /wp:heading -->

	<!-- wp:group {"className":"lw16-journal-aufmacher__vorspann","layout":{"type":"default"}} -->
	<div class="wp-block-group lw16-journal-aufmacher__vorspann">
		<!-- wp:paragraph {"className":"lw16-vorspann"} -->
		<p class="lw16-vorspann"><?php esc_html_e( 'Helm auf der Kommode, Brille im Schuh, die Flasche irgendwo im Auto. Der Haster Haken ist unsere Antwort darauf: eine Holzstange und ein paar gedruckte Module, die genau das halten, was du für die nächste Runde brauchst.', 'lindenweg16' ); ?></p>
		<!-- /wp:paragraph -->

		<!-- wp:paragraph {"className":"lw16-journal__herkunft"} -->
		<p class="lw16-journal__herkunft"><?php esc_html_e( 'Katrin und Sven, Lindenweg 16, Haste bei Wunstorf', 'lindenweg16' ); ?></p>
		<!-- /wp:paragraph -->
	</div>
	<!-- /wp:group -->
</section>
<!-- /wp:group -->

<!-- wp:group {"tagName":"section","className":"lw16-journal-text","layout":{"type":"default"}} -->
<section class="wp-block-group lw16-journal-text">
	<!-- wp:paragraph -->
	<p><?php esc_html_e( 'Wir fahren Rad, und wir bauen gern selbst. Die Basis ist eine Holzstange mit zwei Wandhaltern. Die Module drucken wir in unserer Werkstatt, in kleiner Auflage, jedes für genau ein Teil konstruiert.', 'lindenweg16' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:paragraph -->
	<p><?php
	printf(
		/* translators: 1: Helmhalter-Link, 2: Brillenhalter-Link, 3: Ablage-Link, 4: Flaschenhalter-Link, 5: Schuhhalter-Link. */
		esc_html__( 'An die Stange kommt, was du brauchst: der %1$s, der %2$s, die %3$s für den Kleinkram, der %4$s und der %5$s. Jedes Modul passt auf jede Stange, du kannst also klein anfangen und später nachrüsten.', 'lindenweg16' ),
		$lindenweg16_im_text( 'hmhr', __( 'Helmhalter', 'lindenweg16' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- oben escaped.
		$lindenweg16_im_text( 'bhr', __( 'Brillenhalter', 'lindenweg16' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$lindenweg16_im_text( 'mfa', __( 'Ablage', 'lindenweg16' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$lindenweg16_im_text( 'fhr', __( 'Flaschenhalter', 'lindenweg16' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$lindenweg16_im_text( 'shr', __( 'Schuhhalter', 'lindenweg16' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	);
	?></p>
	<!-- /wp:paragraph -->
</section>
<!-- /wp:group -->
