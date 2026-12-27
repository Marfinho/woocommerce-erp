<?php
/**
 * Title: Wand-Animation (Scroll)
 * Slug: lindenweg16/wand-scroll
 * Categories: lindenweg16, featured
 * Keywords: wand, scroll, animation, module, stange, basismodul
 * Viewport Width: 1400
 * Description: Eine leere Wand füllt sich beim Scrollen: erst die Stange (Basismodul), dann Modul für Modul. Preise und Texte kommen aus den WooCommerce-Produkten. Ohne Bewegungswunsch zeigt sie die fertige Wand.
 *
 * @package Lindenweg16
 */

$lindenweg16_schritte = lindenweg16_wand_schritte();
$lindenweg16_ebenen   = lindenweg16_wand_ebenen();
$lindenweg16_ende     = end( $lindenweg16_schritte );
// Version an der Adresse: sonst zeigt der Browser nach einem Update das alte Foto.
$lindenweg16_bild     = static fn ( string $datei ): string => add_query_arg( 'ver', wp_get_theme()->get( 'Version' ), get_theme_file_uri( 'assets/images/wand/' . $datei ) );
$lindenweg16_szene_w  = 1200;
$lindenweg16_szene_h  = 3000;
$lindenweg16_prozent  = static fn ( float $wert, int $gesamt ): string => rtrim( rtrim( number_format( $wert / $gesamt * 100, 4, '.', '' ), '0' ), '.' ) . '%';
?>
<!-- wp:group {"tagName":"section","align":"full","className":"lw16-section lw16-wand","layout":{"type":"default"}} -->
<section class="wp-block-group alignfull lw16-section lw16-wand">
	<!-- wp:html -->
	<div class="lw16-wand__spur" data-lw16-wand data-schritte="<?php echo esc_attr( (string) wp_json_encode( $lindenweg16_schritte, JSON_UNESCAPED_UNICODE ) ); ?>">
		<script>(function(e){if(!window.matchMedia('(prefers-reduced-motion: reduce)').matches){e.classList.add('is-aktiv')}})(document.currentScript.parentNode);</script>
		<h1 class="screen-reader-text"><?php echo esc_html( $lindenweg16_schritte[0]['titel'] ); ?></h1>
		<div class="lw16-wand__buehne">
			<div class="lw16-wand__fenster">
				<div class="lw16-wand__szene" aria-hidden="true" style="--szene-h:<?php echo (int) $lindenweg16_szene_h; ?>">
					<img class="lw16-wand__stange" src="<?php echo esc_url( $lindenweg16_bild( 'wand-stange.webp' ) ); ?>" alt="" width="132" height="3000" decoding="async" style="left:<?php echo esc_attr( $lindenweg16_prozent( 534, $lindenweg16_szene_w ) ); ?>;top:0;width:<?php echo esc_attr( $lindenweg16_prozent( 132, $lindenweg16_szene_w ) ); ?>;height:100%">
<?php foreach ( $lindenweg16_ebenen as $lindenweg16_k => $lindenweg16_e ) : ?>
					<img class="lw16-wand__modul" src="<?php echo esc_url( $lindenweg16_bild( 'wand-' . $lindenweg16_k . '.webp' ) ); ?>" alt="" width="<?php echo (int) $lindenweg16_e['w']; ?>" height="<?php echo (int) $lindenweg16_e['h']; ?>" decoding="async" data-cy="<?php echo (int) $lindenweg16_e['cy']; ?>" style="left:<?php echo esc_attr( $lindenweg16_prozent( $lindenweg16_e['x'], $lindenweg16_szene_w ) ); ?>;top:<?php echo esc_attr( $lindenweg16_prozent( $lindenweg16_e['y'], $lindenweg16_szene_h ) ); ?>;width:<?php echo esc_attr( $lindenweg16_prozent( $lindenweg16_e['w'], $lindenweg16_szene_w ) ); ?>;height:<?php echo esc_attr( $lindenweg16_prozent( $lindenweg16_e['h'], $lindenweg16_szene_h ) ); ?>">
<?php endforeach; ?>
				</div>
			</div>
			<div class="lw16-wand__bar" aria-hidden="true"><span data-lw16-wand-bar></span></div>
			<div class="lw16-wand__statisch">
				<p class="is-style-eyebrow"><?php echo esc_html( $lindenweg16_ende['kicker'] ); ?></p>
				<h2 class="lw16-wand__titel"><?php echo esc_html( $lindenweg16_ende['titel'] ); ?></h2>
				<p class="lw16-wand__beschreibung"><?php echo esc_html( $lindenweg16_ende['text'] ); ?></p>
				<div class="lw16-wand__aktionen">
					<div class="wp-block-button is-style-primary"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( $lindenweg16_ende['url'] ); ?>"><?php echo esc_html( $lindenweg16_ende['link'] ); ?></a></div>
					<div class="wp-block-button is-style-soft"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( $lindenweg16_ende['url2'] ); ?>"><?php echo esc_html( $lindenweg16_ende['link2'] ); ?></a></div>
				</div>
			</div>
			<div class="lw16-wand__text" data-lw16-wand-text aria-live="polite">
				<p class="lw16-wand__zaehler is-style-eyebrow" data-lw16-wand-zaehler><?php echo esc_html( $lindenweg16_schritte[0]['kicker'] ); ?></p>
				<h2 class="lw16-wand__titel" data-lw16-wand-titel><?php echo esc_html( $lindenweg16_schritte[0]['titel'] ); ?></h2>
				<p class="lw16-wand__beschreibung" data-lw16-wand-beschreibung><?php echo esc_html( $lindenweg16_schritte[0]['text'] ); ?></p>
				<p class="lw16-wand__preis" data-lw16-wand-preis hidden></p>
				<div class="lw16-wand__aktionen" data-lw16-wand-aktionen></div>
			</div>
		</div>

		<ul class="lw16-wand__liste">
<?php foreach ( array_slice( $lindenweg16_schritte, 1, -1 ) as $lindenweg16_s ) : ?>
			<li class="lw16-wand__eintrag">
				<h3 class="lw16-wand__eintrag-titel"><a href="<?php echo esc_url( $lindenweg16_s['url'] ); ?>"><?php echo esc_html( $lindenweg16_s['titel'] ); ?></a></h3>
				<p><?php echo esc_html( $lindenweg16_s['text'] ); ?></p>
<?php if ( '' !== $lindenweg16_s['preis'] ) : ?>
				<p class="lw16-wand__preis"><?php echo esc_html( $lindenweg16_s['preis'] ); ?></p>
<?php endif; ?>
			</li>
<?php endforeach; ?>
		</ul>
	</div>
	<!-- /wp:html -->
</section>
<!-- /wp:group -->
