<?php
/**
 * WooCommerce-Anbindung des Themes.
 *
 * Nur Filter, keine überschriebenen Templates: Die Shop-Seiten bestehen
 * ausschließlich aus WooCommerce-Blöcken (siehe /templates).
 *
 * @package Lindenweg16
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Länder, für die eine Versandart „Kostenloser Versand“ mit Mindestbestellwert gilt.
 *
 * Die Versandseite und die Kasse nennen die Länder je Zone. Der Chip „Kostenloser
 * Versand“ darf deshalb nicht für alle Länder gelten, wenn nur Deutschland
 * eine solche Versandart hat. Leer, wenn keine Zone mit Land gefunden wird.
 *
 * @return string[] Ländercodes, z. B. array( 'DE' ).
 */
function lindenweg16_free_shipping_countries(): array {
	$countries = array();

	if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
		return $countries;
	}

	foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
		$has_free = false;

		foreach ( (array) ( $zone['shipping_methods'] ?? array() ) as $method ) {
			if ( $method instanceof WC_Shipping_Method && 'free_shipping' === $method->id && 'yes' === $method->enabled && (float) $method->get_option( 'min_amount', 0 ) > 0 ) {
				$has_free = true;
			}
		}

		if ( ! $has_free ) {
			continue;
		}

		foreach ( (array) ( $zone['zone_locations'] ?? array() ) as $location ) {
			if ( isset( $location->type, $location->code ) && 'country' === $location->type ) {
				$countries[] = (string) $location->code;
			}
		}
	}

	return array_values( array_unique( $countries ) );
}

/**
 * Platzhalter-Betrag für „Noch X € bis zum kostenlosen Versand“, solange in
 * WooCommerce keine Versandart „Kostenloser Versand“ mit Mindestbestellwert
 * eingerichtet ist.
 */
const LINDENWEG16_FREE_SHIPPING_PLACEHOLDER = 50.0;

/**
 * Ab welchem Warenwert der Versand kostenlos ist.
 *
 * Nimmt den kleinsten Mindestbestellwert aller aktiven Versandarten
 * „Kostenloser Versand“. Ohne solche Versandart greift der Platzhalter.
 * 0 blendet den Fortschrittsbalken aus.
 */
function lindenweg16_free_shipping_threshold(): float {
	static $threshold = null;

	if ( null !== $threshold ) {
		return $threshold;
	}

	$detected = 0.0;

	if ( class_exists( 'WC_Shipping_Zones' ) ) {
		$zones   = WC_Shipping_Zones::get_zones();
		$zones[] = array( 'shipping_methods' => ( new WC_Shipping_Zone( 0 ) )->get_shipping_methods( true ) );

		foreach ( $zones as $zone ) {
			foreach ( (array) ( $zone['shipping_methods'] ?? array() ) as $method ) {
				if ( ! $method instanceof WC_Shipping_Method || 'free_shipping' !== $method->id || 'yes' !== $method->enabled ) {
					continue;
				}

				$requires = (string) $method->get_option( 'requires', '' );
				$amount   = (float) $method->get_option( 'min_amount', 0 );

				if ( $amount > 0 && in_array( $requires, array( 'min_amount', 'either', 'both' ), true ) ) {
					$detected = $detected > 0 ? min( $detected, $amount ) : $amount;
				}
			}
		}
	}

	/**
	 * Filtert den Betrag für den Fortschrittsbalken im Mini-Cart.
	 *
	 * @param float $threshold Betrag in Shop-Währung; 0 blendet den Balken aus.
	 */
	$threshold = max( 0.0, (float) apply_filters( 'lindenweg16_free_shipping_threshold', $detected > 0 ? $detected : LINDENWEG16_FREE_SHIPPING_PLACEHOLDER ) );

	return $threshold;
}

/**
 * „inkl. MwSt., zzgl. Versand“ unter jedem Preis – aber nur, wenn weder
 * Germanized noch German Market aktiv ist. Die geben ihre eigenen Hinweise
 * (Grundpreis, Lieferzeit, Steuer, Versand) aus; das Theme stylt sie nur.
 *
 * @param string $content Gerenderter Preis-Block.
 */
function lindenweg16_price_note( string $content, array $parsed_block = array(), $instance = null ): string {
	if ( '' === trim( $content ) || is_admin() ) {
		return $content;
	}

	if ( lindenweg16_has_legal_plugin() ) {
		return $content . lindenweg16_germanized_price_info( $instance, $content );
	}

	$shipping_url = (string) apply_filters( 'lindenweg16_shipping_page_url', lindenweg16_page_url( 'versand-und-zahlung' ) );

	if ( wc_tax_enabled() && 'incl' === get_option( 'woocommerce_tax_display_shop' ) ) {
		/* translators: %s: Link „Versand“. */
		$text = __( 'inkl. MwSt., zzgl. %s', 'lindenweg16' );
	} else {
		/* translators: %s: Link „Versand“. */
		$text = __( 'zzgl. %s', 'lindenweg16' );
	}

	$link = sprintf(
		'<a href="%1$s">%2$s</a>',
		esc_url( $shipping_url ),
		esc_html__( 'Versand', 'lindenweg16' )
	);

	return $content . sprintf(
		'<p class="lw16-price-note">%s</p>',
		sprintf( esc_html( $text ), $link )
	);
}
// Spät, damit Ausgaben von Germanized & Co. schon im Inhalt stehen und nichts doppelt erscheint.
add_filter( 'render_block_woocommerce/product-price', 'lindenweg16_price_note', PHP_INT_MAX - 10, 3 );

/**
 * Germanized bringt für Block-Themes eigene Blöcke für Grundpreis, Steuer-
 * und Versandhinweis sowie Lieferzeit mit, hängt sie aber nicht von selbst an
 * den Preis. Das Theme rendert sie direkt unter jedem Preis – mit demselben
 * Produktkontext wie der Preis-Block. Die Inhalte und Einstellungen kommen
 * vollständig aus Germanized.
 *
 * German Market gibt seine Hinweise über den Preis-HTML-Filter aus; dort ist
 * nichts zu tun.
 *
 * @param WP_Block|null $instance Gerenderter Preis-Block.
 * @param string        $content  Bereits gerenderter Preis.
 */
function lindenweg16_germanized_price_info( $instance, string $content = '' ): string {
	if ( ! class_exists( 'WooCommerce_Germanized' ) || ! $instance instanceof WP_Block ) {
		return '';
	}

	// Hat Germanized seine Hinweise schon in den Preis geschrieben (z. B. im
	// Kleinunternehmer-Modus), nichts doppelt ausgeben.
	if ( false !== strpos( $content, 'wc-gzd-additional-info' ) || false !== strpos( $content, 'wc-gzd-block-components' ) ) {
		return '';
	}

	$blocks = array(
		'woocommerce-germanized/product-unit-price',
		'woocommerce-germanized/product-tax-info',
		'woocommerce-germanized/product-shipping-costs-info',
	);

	// Die Lieferzeit gehört auf die Produktseite, nicht in jede Karte.
	if ( empty( $instance->context['query'] ) && is_singular( 'product' ) ) {
		$blocks[] = 'woocommerce-germanized/product-delivery-time';
	}

	/**
	 * Filtert die Germanized-Blöcke, die unter dem Preis erscheinen.
	 *
	 * @param string[] $blocks   Blocknamen.
	 * @param WP_Block $instance Preis-Block.
	 */
	$blocks   = (array) apply_filters( 'lindenweg16_germanized_price_blocks', $blocks, $instance );
	$registry = WP_Block_Type_Registry::get_instance();
	$html     = '';

	// Auf der Produktseite reicht WooCommerce keine postId durch – dann gilt das aktuelle Produkt.
	$context = $instance->context;
	if ( empty( $context['postId'] ) ) {
		$context['postId']   = get_the_ID();
		$context['postType'] = 'product';
	}

	foreach ( $blocks as $name ) {
		if ( ! $registry->is_registered( $name ) ) {
			continue;
		}

		$block = new WP_Block(
			array(
				'blockName'    => $name,
				'attrs'        => array(
					'isDescendentOfQueryLoop' => ! empty( $instance->context['query'] ),
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			$context
		);

		$html .= $block->render();
	}

	return '' === trim( $html ) ? '' : '<div class="lw16-legal-info">' . $html . '</div>';
}

/**
 * Der Bestell-Button heißt „Zahlungspflichtig bestellen“ (§ 312j Abs. 3 BGB).
 * Der Text steht auch im Template; hier wird er übersetzbar gemacht.
 *
 * @param array<string, mixed> $block Geparster Block.
 * @return array<string, mixed>
 */
function lindenweg16_place_order_label( array $block ): array {
	if ( 'woocommerce/checkout-actions-block' !== ( $block['blockName'] ?? '' ) ) {
		return $block;
	}

	$label = (string) ( $block['attrs']['placeOrderButtonLabel'] ?? '' );

	if ( '' === $label || 'Zahlungspflichtig bestellen' === $label ) {
		$block['attrs']['placeOrderButtonLabel'] = __( 'Zahlungspflichtig bestellen', 'lindenweg16' );
	}

	return $block;
}
add_filter( 'render_block_data', 'lindenweg16_place_order_label' );

/**
 * Derselbe Text für Zahlarten, die auf den klassischen Button zurückfallen.
 */
function lindenweg16_order_button_text(): string {
	return __( 'Zahlungspflichtig bestellen', 'lindenweg16' );
}
add_filter( 'woocommerce_order_button_text', 'lindenweg16_order_button_text' );

/**
 * Tab-Titel auf der Produktseite: Beschreibung, Details, Bewertungen.
 *
 * @param array<string, array<string, mixed>> $tabs Produkt-Tabs.
 * @return array<string, array<string, mixed>>
 */
function lindenweg16_product_tabs( array $tabs ): array {
	if ( isset( $tabs['additional_information'] ) ) {
		$tabs['additional_information']['title'] = __( 'Details', 'lindenweg16' );
	}

	return $tabs;
}
add_filter( 'woocommerce_product_tabs', 'lindenweg16_product_tabs', 20 );

/**
 * Klassische Shop-Hinweise (z. B. im Kundenkonto) bekommen dieselbe
 * Pillen-Optik wie die Block-Hinweise – hier nur eine Klasse am Body.
 *
 * @param string[] $classes Body-Klassen.
 * @return string[]
 */
function lindenweg16_woocommerce_body_class( array $classes ): array {
	if ( function_exists( 'is_account_page' ) && is_account_page() ) {
		$classes[] = 'lw16-account';
	}

	return $classes;
}
add_filter( 'body_class', 'lindenweg16_woocommerce_body_class' );

/**
 * Der Header bringt Konto- und Mini-Cart-Block selbst mit. WooCommerce soll
 * sie nicht ein zweites Mal hinter die Navigation hängen (Block Hooks).
 *
 * @param string[] $patterns Ausgeschlossene Pattern-Slugs.
 * @return string[]
 */
function lindenweg16_exclude_header_from_block_hooks( array $patterns ): array {
	$patterns[] = 'lindenweg16/header';

	return $patterns;
}
add_filter( 'woocommerce_hooked_blocks_pattern_exclude_list', 'lindenweg16_exclude_header_from_block_hooks' );

/**
 * WooCommerce braucht für seine Interactivity-Stores die REST-Basis-URL.
 * Auf Seiten ohne Mini-Cart- oder Produkt-Button-Block (z. B. dem Warenkorb,
 * wo der Mini-Cart ausgeblendet ist) fehlt sie, und der Warenkorb wird unter
 * „undefinedwc/store/v1/cart“ abgefragt (404). Gleicher Wert wie bei WooCommerce.
 */
function lindenweg16_wc_interactivity_rest_url(): void {
	if ( function_exists( 'wp_interactivity_state' ) ) {
		wp_interactivity_state( 'woocommerce', array( 'restUrl' => get_rest_url() ) );
	}
}
add_action( 'wp_enqueue_scripts', 'lindenweg16_wc_interactivity_rest_url' );


/**
 * Redaktionelles Raster im Shop: Das erste hervorgehobene Produkt (Stern in
 * WooCommerce) steht groß vorn, zwischen den Produkten stehen ein Zitat und
 * ein Hinweis, damit die Seite nicht wie ein reiner Katalog wirkt. Gilt nur für
 * die Produktliste mit der Klasse lw16-products--editorial (Shop-Vorlage), auf
 * der ersten Seite und ohne aktive Filter oder Suche. Ist nichts hervorgehoben,
 * bleibt das Raster gleichmäßig.
 *
 * Texte lassen sich über den Filter lindenweg16_shop_inserts ändern oder
 * leeren (leeres Array = keine Einschübe). Schlüssel: quote, tip; je Eintrag
 * after (nach dem wievielten Produkt) und die Texte.
 *
 * @param string $content Gerenderte Produktliste.
 */
function lindenweg16_shop_inserts( string $content ): string {
	if ( false === strpos( $content, 'lw16-products--editorial' ) || is_paged() ) {
		return $content;
	}
	foreach ( array_keys( $_GET ) as $key ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( preg_match( '/^(s|orderby|min_price|max_price|rating_filter|stock_status|filter_.*|product_cat|product_tag)$/', (string) $key ) ) {
			return $content;
		}
	}

	$inserts = apply_filters(
		'lindenweg16_shop_inserts',
		array(
			'quote' => array(
				'after' => 5,
				'quote' => __( 'Alle Module, ein System, null Chaos.', 'lindenweg16' ),
				'note'  => __( 'Haster Haken', 'lindenweg16' ),
			),
			'tip'   => array(
				'after'   => 7,
				'eyebrow' => __( 'Im Basismodul', 'lindenweg16' ),
				'title'   => __( 'Alles zum Aufhängen dabei.', 'lindenweg16' ),
				'text'    => __( 'Zwei Wandhalter, Montagematerial und die Holzstange als Tragschiene.', 'lindenweg16' ),
			),
		)
	);
	if ( empty( $inserts ) || ! is_array( $inserts ) ) {
		return $content;
	}

	return (string) preg_replace_callback(
		'#(<ul[^>]*wc-block-product-template[^>]*>)(.*?)(</ul>)#s',
		static function ( array $m ) use ( $inserts ): string {
			$items = explode( '</li>', $m[2] );
			$last  = array_pop( $items ); // Rest hinter dem letzten </li>.

			// Erstes hervorgehobenes Produkt groß markieren und nach vorn holen.
			foreach ( $items as $i => $item ) {
				$featured = (bool) preg_match( '/class="[^"]*\bfeatured\b/', $item );
				if ( ! $featured && function_exists( 'wc_get_product' ) && preg_match( '/class="[^"]*\bpost-(\d+)\b/', $item, $id ) ) {
					$product  = wc_get_product( (int) $id[1] );
					$featured = $product && $product->is_featured();
				}
				if ( $featured ) {
					$item = (string) preg_replace( '/class="/', 'class="lw16-feature ', $item, 1 );
					unset( $items[ $i ] );
					array_unshift( $items, $item );
					break;
				}
			}
			$items = array_values( $items );
			$count = count( $items );
			$out   = '';
			foreach ( $items as $i => $item ) {
				$out .= $item . '</li>';
				foreach ( $inserts as $kind => $insert ) {
					if ( ! is_array( $insert ) || (int) ( $insert['after'] ?? 0 ) !== $i + 1 || $count <= $i + 1 ) {
						continue; // Kein Einschub am Ende der Liste.
					}
					if ( 'quote' === $kind ) {
						$out .= sprintf(
							'<li class="lw16-insert lw16-insert--quote"><q>%1$s</q><small>%2$s</small></li>',
							esc_html( (string) ( $insert['quote'] ?? '' ) ),
							esc_html( (string) ( $insert['note'] ?? '' ) )
						);
					} elseif ( 'tip' === $kind ) {
						$out .= sprintf(
							'<li class="lw16-insert lw16-insert--tip"><span class="lw16-insert__eyebrow">%1$s</span><b>%2$s</b><span>%3$s</span></li>',
							esc_html( (string) ( $insert['eyebrow'] ?? '' ) ),
							esc_html( (string) ( $insert['title'] ?? '' ) ),
							esc_html( (string) ( $insert['text'] ?? '' ) )
						);
					}
				}
			}
			return $m[1] . $out . $last . $m[3];
		},
		$content,
		1
	);
}
add_filter( 'render_block_woocommerce/product-collection', 'lindenweg16_shop_inserts' );

/**
 * Rechtliche Checkboxen der Kasse.
 *
 * Das Kassen-Template trägt den Block von Germanized („Rechtliche Checkboxen“:
 * AGB, Widerrufsbelehrung, Datenschutz – Text unter WooCommerce → Einstellungen →
 * Germanized → Checkboxen). Germanized tauscht diesen Block bei der Einrichtung
 * nur in der Kassenseite aus, nicht in einem Theme-Template. Ist Germanized nicht
 * aktiv, kennt niemand den Block; dann gilt wieder die AGB-Checkbox von WooCommerce,
 * damit die Kasse nie ohne Zustimmung bleibt.
 *
 * @param string $content Gerenderter Kassen-Block.
 * @return string
 */
function lindenweg16_checkout_terms_fallback( string $content ): string {
	if ( class_exists( 'WooCommerce_Germanized' ) || false === strpos( $content, 'woocommerce-germanized/checkout-checkboxes' ) && false === strpos( $content, 'wp-block-woocommerce-germanized-checkout-checkboxes' ) ) {
		return $content;
	}

	return str_replace(
		array( 'woocommerce-germanized/checkout-checkboxes', 'wp-block-woocommerce-germanized-checkout-checkboxes' ),
		array( 'woocommerce/checkout-terms-block', 'wp-block-woocommerce-checkout-terms-block' ),
		$content
	);
}
add_filter( 'render_block_woocommerce/checkout', 'lindenweg16_checkout_terms_fallback', 5 );

