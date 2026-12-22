<?php
/**
 * Title: Dein Weg (Sets DAILY, GARAGE, FULL STACK)
 * Slug: lindenweg16/hidden-set-stufen
 * Inserter: no
 *
 * Drei Set-Karten mit Foto, Inhalt, Preis, Ersparnis und Knopf. GARAGE ist
 * hervorgehoben. Ein nicht veröffentlichtes Set erscheint nicht. Sind weniger
 * als zwei Sets veröffentlicht, entfällt der Abschnitt. Der Abschnitt nennt
 * weder Lagerbestand noch Lieferfrist.
 *
 * @package Lindenweg16
 */

$lindenweg16_sets = function_exists( 'lindenweg16_sets' ) ? lindenweg16_sets() : array();

if ( count( $lindenweg16_sets ) < 2 ) {
	return;
}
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
	<p class="has-text-muted-color has-text-color"><?php esc_html_e( 'Eine Holzschiene für alle Sets. Module kannst du später nachrüsten.', 'lindenweg16' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:html -->
	<div class="lw16-sets">
<?php foreach ( $lindenweg16_sets as $lindenweg16_slug => $lindenweg16_set ) : ?>
<?php
	$lindenweg16_empfohlen = 'garage' === $lindenweg16_slug;
	$lindenweg16_module    = $lindenweg16_set['module'];
	$lindenweg16_inhalt    = '';

	if ( 'full-stack' === $lindenweg16_slug && 6 === count( $lindenweg16_module ) ) {
		$lindenweg16_inhalt = __( 'Basismodul und alle fünf Module.', 'lindenweg16' );
	} elseif ( count( $lindenweg16_module ) > 1 ) {
		$lindenweg16_letztes = array_pop( $lindenweg16_module );
		/* translators: 1: Module durch Komma getrennt, 2: letztes Modul. */
		$lindenweg16_inhalt = sprintf( __( '%1$s und %2$s.', 'lindenweg16' ), implode( ', ', $lindenweg16_module ), $lindenweg16_letztes );
	}
?>
		<article class="lw16-set<?php echo $lindenweg16_empfohlen ? ' lw16-set--empfohlen' : ''; ?>">
			<a class="lw16-set__foto" href="<?php echo esc_url( $lindenweg16_set['url'] ); ?>" tabindex="-1" aria-hidden="true">
				<?php echo get_the_post_thumbnail( $lindenweg16_set['id'], 'large', array( 'alt' => '' ) ); ?>
<?php if ( $lindenweg16_empfohlen ) : ?>
				<span class="lw16-set__badge"><?php esc_html_e( 'Empfohlen', 'lindenweg16' ); ?></span>
<?php endif; ?>
			</a>
			<div class="lw16-set__info">
				<p class="is-style-eyebrow"><?php echo esc_html( $lindenweg16_set['name'] ); ?></p>
				<h3 class="lw16-set__titel"><?php echo esc_html( $lindenweg16_set['titel'] ); ?></h3>
<?php if ( '' !== $lindenweg16_inhalt ) : ?>
				<p class="lw16-set__inhalt"><?php echo esc_html( $lindenweg16_inhalt ); ?></p>
<?php endif; ?>
				<p class="lw16-set__preis"><?php echo wp_kses_post( wc_price( $lindenweg16_set['preis'] ) ); ?></p>
<?php if ( $lindenweg16_set['ersparnis'] > 0 ) : ?>
				<p class="lw16-set__spar">
					<?php
					/* translators: %s: Betrag, z. B. „21 €“. */
					echo esc_html( sprintf( __( 'Du sparst %s gegenüber Einzelkauf', 'lindenweg16' ), lindenweg16_set_betrag( $lindenweg16_set['ersparnis'] ) ) );
					?>
				</p>
<?php endif; ?>
				<div class="wp-block-button<?php echo $lindenweg16_empfohlen ? '' : ' is-style-soft'; ?>">
					<a class="wp-block-button__link wp-element-button" href="<?php echo esc_url( $lindenweg16_set['url'] ); ?>">
						<?php
						/* translators: %s: Name des Sets. */
						echo esc_html( sprintf( __( '%s ansehen', 'lindenweg16' ), $lindenweg16_set['name'] ) );
						?>
					</a>
				</div>
			</div>
		</article>
<?php endforeach; ?>
	</div>
	<!-- /wp:html -->
</section>
<!-- /wp:group -->
