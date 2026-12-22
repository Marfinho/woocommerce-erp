<?php
/**
 * Modul Feed: Produktfeed für das Google Merchant Center und Angaben für die Suche.
 *
 * - `/google-produkte.xml`: Feed, den das Merchant Center selbst abruft (ersetzt
 *   das Plugin „Google for WooCommerce“),
 * - strukturierte Daten: Marke, Zustand, Rückgabe, Versand,
 * - Bestätigungs-Tag der Domain für Google,
 * - `GET /lw16/v1/erp/google-feed`: was im Feed steht und was warum fehlt.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Feed;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Roles;
use Lindenweg16\Modules\Betrieb\ForecastHooks;
use Lindenweg16\Modules\Gutschein\Produkt;

/**
 * Anbindung des Feeds an WordPress und WooCommerce.
 */
class FeedModule {

	const PATH = 'google-produkte.xml';

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		add_action( 'init', array( $this, 'maybe_serve' ), 99 );
		add_action( 'wp_head', array( $this, 'verification_tag' ), 2 );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'woocommerce_structured_data_product', array( $this, 'structured_data' ), 20, 2 );
	}

	/**
	 * Feed ausliefern, wenn genau seine Adresse aufgerufen wird.
	 */
	public function maybe_serve() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' . self::PATH ), PHP_URL_PATH );

		if ( $path !== $home || ! function_exists( 'wc_get_products' ) ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		echo Feed::xml( $this->collect()['items'], home_url( '/' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Feed::xml maskiert.
		exit;
	}

	/**
	 * Alle Artikel des Feeds.
	 *
	 * @return array {items, skipped: [{id, name, reason}]}
	 */
	public function collect() {
		$items   = array();
		$skipped = array();

		foreach ( wc_get_products( array( 'status' => 'publish', 'limit' => -1 ) ) as $product ) {
			$id   = (int) $product->get_id();
			$name = html_entity_decode( $product->get_name(), ENT_QUOTES, 'UTF-8' );

			if ( Produkt::ist_gutschein( $id ) || false !== mb_stripos( $name, 'gutschein' ) ) {
				$skipped[] = array( 'id' => $id, 'name' => $name, 'reason' => 'Gutschein' );
				continue;
			}

			if ( ! $product->is_visible() ) {
				$skipped[] = array( 'id' => $id, 'name' => $name, 'reason' => 'Im Shop ausgeblendet' );
				continue;
			}

			$variants = array( $product );
			if ( $product->is_type( 'variable' ) ) {
				$variants = array();
				foreach ( $product->get_children() as $child_id ) {
					$child = wc_get_product( $child_id );
					if ( $child && 'publish' === $child->get_status() ) {
						$variants[] = $child;
					}
				}
			}

			foreach ( $variants as $variant ) {
				$item = $this->item( $product, $variant, $variants );
				if ( is_string( $item ) ) {
					$skipped[] = array( 'id' => (int) $variant->get_id(), 'name' => $name, 'reason' => $item );
					continue;
				}
				$items[] = $item;
			}
		}

		return array( 'items' => $items, 'skipped' => $skipped );
	}

	/**
	 * Ein Artikel des Feeds oder der Grund, warum er fehlt.
	 *
	 * @param \WC_Product   $product  Produkt.
	 * @param \WC_Product   $variant  Variante (oder das Produkt selbst).
	 * @param \WC_Product[] $variants Alle Varianten.
	 * @return array|string
	 */
	protected function item( $product, $variant, array $variants ) {
		$price = (float) wc_get_price_to_display( $variant );
		if ( $price <= 0 ) {
			return 'Kein Preis';
		}

		$images = array_merge( array( $variant->get_image_id(), $product->get_image_id() ), $product->get_gallery_image_ids() );
		$urls   = array_values( array_unique( array_filter( array_map( 'wp_get_attachment_url', array_filter( $images ) ) ) ) );
		if ( ! $urls ) {
			return 'Kein Produktbild';
		}

		$differs = array();
		if ( count( $variants ) > 1 ) {
			foreach ( array_keys( $variant->get_attributes() ) as $attribute ) {
				$values = array();
				foreach ( $variants as $other ) {
					$values[ $other->get_attribute( $attribute ) ] = true;
				}
				if ( count( $values ) > 1 ) {
					$differs[] = $variant->get_attribute( $attribute );
				}
			}
		}

		$text = $product->get_description() . ' ' . $product->get_short_description();
		$text = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( strip_shortcodes( $text ) ), ENT_QUOTES, 'UTF-8' ) ) );
		if ( '' === $text ) {
			return 'Keine Beschreibung';
		}

		$stock = Feed::availability( $variant->get_stock_status(), ForecastHooks::delivery_days( $variant ), time() );
		$terms = wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) );

		return array_merge(
			array(
				'id'                    => 'lw16_' . $variant->get_id(),
				'item_group_id'         => $product->is_type( 'variable' ) ? 'lw16_' . $product->get_id() : '',
				'title'                 => Feed::title( html_entity_decode( $product->get_name(), ENT_QUOTES, 'UTF-8' ), (string) get_post_meta( $product->get_id(), '_lw16_seo_title', true ), implode( ', ', $differs ) ),
				'description'           => mb_substr( $text, 0, 5000 ),
				'link'                  => $variant->get_permalink(),
				'image_link'            => $urls[0],
				'additional_image_link' => array_slice( $urls, 1, 10 ),
				'price'                 => Feed::money( $price ),
			),
			$stock,
			array(
				'condition'         => 'new',
				'brand'             => Feed::BRAND,
				'identifier_exists' => 'no',
				'color'             => $variant->get_attribute( 'pa_farbe' ),
				'product_type'      => is_wp_error( $terms ) ? '' : implode( ' > ', $terms ),
				'shipping'          => $this->shipping_de( $variant, $price ),
			)
		);
	}

	/**
	 * Versandkosten nach Deutschland aus den WooCommerce-Versandzonen.
	 *
	 * @param \WC_Product $product Produkt.
	 * @param float       $price   Preis.
	 * @return float|null Null, wenn die Zone keine feste Pauschale hat.
	 */
	protected function shipping_de( $product, $price ) {
		if ( $product->is_virtual() || ! class_exists( '\WC_Shipping_Zones' ) ) {
			return null;
		}

		$zone = \WC_Shipping_Zones::get_zone_matching_package( array( 'destination' => array( 'country' => 'DE', 'state' => '', 'postcode' => '' ) ) );
		$flat = null;
		$add  = 0.0;
		$free = null;

		foreach ( $zone->get_shipping_methods( true ) as $method ) {
			if ( 'flat_rate' === $method->id && null === $flat ) {
				$cost = str_replace( ',', '.', (string) $method->get_option( 'cost' ) );
				if ( is_numeric( $cost ) ) {
					$flat  = (float) $cost;
					$class = $product->get_shipping_class_id();
					$extra = str_replace( ',', '.', (string) $method->get_option( $class ? 'class_cost_' . $class : 'no_class_cost' ) );
					$add   = is_numeric( $extra ) ? (float) $extra : 0.0;
				}
			} elseif ( 'free_shipping' === $method->id && in_array( $method->get_option( 'requires' ), array( 'min_amount', 'either' ), true ) ) {
				$free = (float) str_replace( ',', '.', (string) $method->get_option( 'min_amount' ) );
			}
		}

		return null === $flat ? null : Feed::shipping( $price, $flat, $add, $free );
	}

	/**
	 * Strukturierte Daten ergänzen.
	 *
	 * @param array       $markup  Daten.
	 * @param \WC_Product $product Produkt.
	 * @return array
	 */
	public function structured_data( $markup, $product ) {
		if ( ! is_array( $markup ) || ! is_object( $product ) || Produkt::ist_gutschein( $product->get_id() ) ) {
			return $markup;
		}

		return Feed::structured_data( $markup, $this->shipping_de( $product, (float) wc_get_price_to_display( $product ) ) );
	}

	/**
	 * Bestätigungs-Tag der Domain. Übernimmt den Schlüssel, den „Google for
	 * WooCommerce“ hinterlegt hat, solange das Plugin ihn nicht selbst ausgibt.
	 */
	public function verification_tag() {
		if ( defined( 'WC_GLA_VERSION' ) || ! is_front_page() ) {
			return;
		}

		$stored = get_option( 'gla_site_verification' );
		if ( is_array( $stored ) && ! empty( $stored['meta_tag'] ) && preg_match( '/content="([A-Za-z0-9_\-]+)"/', (string) $stored['meta_tag'], $match ) ) {
			printf( '<meta name="google-site-verification" content="%s">' . "\n", esc_attr( $match[1] ) );
		}
	}

	/**
	 * REST-Route für die Kontrolle.
	 */
	public function routes() {
		register_rest_route(
			'lw16/v1',
			'/erp/google-feed',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function () {
					return Roles::current_user_can_betrieb( 'lw16_capture' );
				},
				'callback'            => function () {
					$data = $this->collect();

					return array(
						'url'     => home_url( '/' . self::PATH ),
						'anzahl'  => count( $data['items'] ),
						'items'   => $data['items'],
						'fehlend' => $data['skipped'],
					);
				},
			)
		);
	}
}
