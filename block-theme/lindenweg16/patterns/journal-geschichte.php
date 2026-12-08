<?php
/**
 * Title: Werkstatt-Journal – Bild, Zitat und Module
 * Slug: lindenweg16/journal-geschichte
 * Inserter: no
 * Description: Zweites Foto mit Bildunterschrift und Zitat, danach die fünf Module als Verzeichnis mit Preisen (Stil „Werkstatt-Journal“).
 *
 * @package Lindenweg16
 */

$lindenweg16_detail = lindenweg16_journal_bild( 'detail', '(min-width: 1440px) 760px, (min-width: 900px) 55vw, 100vw' );
$lindenweg16_module = lindenweg16_stil_module();
?>
<!-- wp:group {"tagName":"section","align":"wide","className":"lw16-journal-paar","layout":{"type":"default"}} -->
<section class="wp-block-group alignwide lw16-journal-paar">
	<?php if ( $lindenweg16_detail ) : ?>
	<!-- wp:html -->
	<figure class="lw16-journal-paar__bild">
		<?php echo $lindenweg16_detail; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_attachment_image. ?>
		<figcaption>
			<span><?php esc_html_e( 'Die Ablage nimmt Gels, Riegel, Handy und Schlüssel.', 'lindenweg16' ); ?></span>
			<a class="lw16-journal__produkt" href="<?php echo esc_url( lindenweg16_stil_modul_url( 'mfa' ) ); ?>"><?php esc_html_e( 'Multifunktionsablage', 'lindenweg16' ); ?> <span class="lw16-journal__preis"><?php echo esc_html( lindenweg16_stil_modul_preis( 'mfa' ) ); ?></span></a>
		</figcaption>
	</figure>
	<!-- /wp:html -->
	<?php endif; ?>

	<!-- wp:group {"className":"lw16-journal-paar__zitat","layout":{"type":"default"}} -->
	<div class="wp-block-group lw16-journal-paar__zitat">
		<!-- wp:quote {"className":"lw16-journal-zitat"} -->
		<blockquote class="wp-block-quote lw16-journal-zitat">
			<!-- wp:paragraph -->
			<p><?php esc_html_e( 'Alles, was du vor der Tür brauchst, hängt an einem Ort.', 'lindenweg16' ); ?></p>
			<!-- /wp:paragraph -->
			<cite><?php esc_html_e( 'Darum geht es beim Haster Haken', 'lindenweg16' ); ?></cite>
		</blockquote>
		<!-- /wp:quote -->
	</div>
	<!-- /wp:group -->
</section>
<!-- /wp:group -->

<!-- wp:group {"tagName":"section","align":"wide","anchor":"module","className":"lw16-journal-register","layout":{"type":"default"}} -->
<section id="module" class="wp-block-group alignwide lw16-journal-register">
	<!-- wp:group {"className":"lw16-journal-register__kopf","layout":{"type":"default"}} -->
	<div class="wp-block-group lw16-journal-register__kopf">
		<!-- wp:heading -->
		<h2 class="wp-block-heading"><?php esc_html_e( 'Was an die Stange passt', 'lindenweg16' ); ?></h2>
		<!-- /wp:heading -->
		<!-- wp:paragraph -->
		<p><?php esc_html_e( 'Fünf Module, jedes einzeln zu haben. Das Basismodul bringt Stange, Wandhalter und Schrauben mit.', 'lindenweg16' ); ?></p>
		<!-- /wp:paragraph -->
	</div>
	<!-- /wp:group -->

	<!-- wp:html -->
	<ol class="lw16-journal-register__liste">
		<?php foreach ( $lindenweg16_module as $lindenweg16_kuerzel => $lindenweg16_m ) : ?>
		<li>
			<a href="<?php echo esc_url( lindenweg16_stil_modul_url( $lindenweg16_kuerzel ) ); ?>">
				<span class="lw16-journal-register__name"><?php echo esc_html( $lindenweg16_m['name'] ); ?></span>
				<span class="lw16-journal-register__text"><?php echo esc_html( $lindenweg16_m['text'] ); ?></span>
				<span class="lw16-journal-register__preis"><?php echo esc_html( lindenweg16_stil_modul_preis( $lindenweg16_kuerzel ) ); ?></span>
			</a>
		</li>
		<?php endforeach; ?>
		<li class="lw16-journal-register__basis">
			<a href="<?php echo esc_url( lindenweg16_stil_modul_url( 'bsm' ) ); ?>">
				<span class="lw16-journal-register__name"><?php esc_html_e( 'Basismodul', 'lindenweg16' ); ?></span>
				<span class="lw16-journal-register__text"><?php esc_html_e( 'Holzstange, zwei Wandhalter, Schrauben', 'lindenweg16' ); ?></span>
				<span class="lw16-journal-register__preis"><?php echo esc_html( lindenweg16_stil_modul_preis( 'bsm' ) ); ?></span>
			</a>
		</li>
	</ol>
	<!-- /wp:html -->
</section>
<!-- /wp:group -->
