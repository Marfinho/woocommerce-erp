<?php
/**
 * Reine Regeln des Google-Produktfeeds und der strukturierten Daten.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Feed;

defined( 'ABSPATH' ) || exit;

/**
 * Titel, Versandkosten, Verfügbarkeit und XML - ohne WordPress testbar.
 */
class Feed {

	const BRAND       = 'Lindenweg16';
	const SYSTEM      = 'Haster Haken';
	const RETURN_DAYS = 14;

	/**
	 * Titel für Google: Systemname, sprechender SEO-Titel (ohne Markenzusatz), Variante.
	 *
	 * @param string $name      Produktname.
	 * @param string $seo_title Eigener Meta-Titel des Produkts.
	 * @param string $variant   Unterscheidende Variante, z. B. „SPD-SL“.
	 * @return string
	 */
	public static function title( $name, $seo_title, $variant = '' ) {
		$title = trim( (string) preg_replace( '/\s*\|\s*' . self::BRAND . '\s*$/u', '', (string) $seo_title ) );
		$title = '' === $title ? trim( (string) $name ) : $title;

		if ( false === mb_stripos( $title, self::SYSTEM ) ) {
			$title = self::SYSTEM . ' ' . $title;
		}

		if ( '' !== (string) $variant ) {
			$title .= ' – ' . $variant;
		}

		return mb_substr( $title, 0, 150 );
	}

	/**
	 * Versandkosten, wenn genau dieser Artikel bestellt wird.
	 *
	 * @param float      $price      Preis des Artikels.
	 * @param float      $flat       Pauschale.
	 * @param float      $class_cost Zuschlag der Versandklasse.
	 * @param float|null $free_min   Ab diesem Warenwert frei, null = nie.
	 * @return float
	 */
	public static function shipping( $price, $flat, $class_cost, $free_min ) {
		if ( null !== $free_min && (float) $price >= (float) $free_min ) {
			return 0.0;
		}

		return round( (float) $flat + (float) $class_cost, 2 );
	}

	/**
	 * Verfügbarkeit nach Google. Nachfertigung braucht ein Datum.
	 *
	 * @param string $stock_status WooCommerce-Status.
	 * @param int    $days         Tage bis zum Versand bei Nachfertigung.
	 * @param int    $now          Zeitstempel.
	 * @return array {availability, availability_date}
	 */
	public static function availability( $stock_status, $days, $now ) {
		if ( 'instock' === $stock_status ) {
			return array( 'availability' => 'in_stock', 'availability_date' => '' );
		}

		if ( 'onbackorder' === $stock_status ) {
			return array(
				'availability'      => 'backorder',
				'availability_date' => gmdate( 'Y-m-d\TH:i\Z', (int) $now + max( 1, (int) $days ) * 86400 ),
			);
		}

		return array( 'availability' => 'out_of_stock', 'availability_date' => '' );
	}

	/**
	 * RSS-2.0-Feed im Google-Format.
	 *
	 * @param array  $items Je Artikel Feld => Wert; `additional_image_link` ist eine Liste, `shipping` eine Zahl.
	 * @param string $link  Adresse des Shops.
	 * @return string
	 */
	public static function xml( array $items, $link ) {
		$out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>'
			. '<title>' . self::BRAND . '</title><link>' . self::esc( $link ) . '</link>'
			. '<description>' . self::SYSTEM . '</description>' . "\n";

		foreach ( $items as $item ) {
			$out .= '<item>';
			foreach ( $item as $key => $value ) {
				if ( 'shipping' === $key ) {
					if ( null !== $value ) {
						$out .= '<g:shipping><g:country>DE</g:country><g:price>' . self::money( $value ) . '</g:price></g:shipping>';
					}
					continue;
				}

				foreach ( (array) $value as $single ) {
					if ( '' !== (string) $single ) {
						$out .= '<g:' . $key . '>' . self::esc( $single ) . '</g:' . $key . '>';
					}
				}
			}
			$out .= '</item>' . "\n";
		}

		return $out . '</channel></rss>';
	}

	/**
	 * Betrag im Google-Format.
	 *
	 * @param float $amount Betrag.
	 * @return string
	 */
	public static function money( $amount ) {
		return number_format( (float) $amount, 2, '.', '' ) . ' EUR';
	}

	/**
	 * Für XML maskieren, Steuerzeichen entfernen.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	protected static function esc( $text ) {
		$text = (string) preg_replace( '/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $text );

		return htmlspecialchars( $text, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Marke, Zustand, Rückgabe und Versand in die Produktdaten (JSON-LD) einsetzen.
	 *
	 * @param array      $markup   Daten von WooCommerce.
	 * @param float|null $shipping Versandkosten nach Deutschland, null = unbekannt.
	 * @return array
	 */
	public static function structured_data( array $markup, $shipping ) {
		$markup['brand'] = array( '@type' => 'Brand', 'name' => self::BRAND );

		if ( empty( $markup['offers'] ) || ! is_array( $markup['offers'] ) ) {
			return $markup;
		}

		foreach ( $markup['offers'] as $i => $offer ) {
			$offer['itemCondition']           = 'https://schema.org/NewCondition';
			$offer['hasMerchantReturnPolicy'] = array(
				'@type'                => 'MerchantReturnPolicy',
				'applicableCountry'    => 'DE',
				'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
				'merchantReturnDays'   => self::RETURN_DAYS,
				'returnMethod'         => 'https://schema.org/ReturnByMail',
				'returnFees'           => 'https://schema.org/ReturnFeesCustomerResponsibility',
			);

			if ( null !== $shipping ) {
				$offer['shippingDetails'] = array(
					'@type'               => 'OfferShippingDetails',
					'shippingRate'        => array( '@type' => 'MonetaryAmount', 'value' => number_format( (float) $shipping, 2, '.', '' ), 'currency' => 'EUR' ),
					'shippingDestination' => array( '@type' => 'DefinedRegion', 'addressCountry' => 'DE' ),
				);
			}

			$markup['offers'][ $i ] = $offer;
		}

		return $markup;
	}
}
