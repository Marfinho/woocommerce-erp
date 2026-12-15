<?php
/**
 * Newsletter: reine Regeln ohne WordPress-Aufrufe (gut testbar).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * UTM-Kennung, Links, Empfängerauswahl, Abmelde-Token.
 */
class Rules {

	const SEGMENTS = array( 'alle', 'haendler', 'endkunden' );

	const DEFAULT_BATCH = 20;
	const MAX_BATCH     = 200;

	/**
	 * Kampagnenkennung (utm_campaign) einer Sendung: klein, ohne Sonderzeichen, höchstens 64 Zeichen.
	 *
	 * @param int    $id      Nummer der Sendung.
	 * @param string $subject Betreff.
	 * @param string $date    Datum Y-m-d.
	 * @return string
	 */
	public static function campaign( $id, $subject, $date ) {
		$slug = strtolower( (string) $subject );
		$slug = strtr( $slug, array( 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss' ) );
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $slug ), '-' );
		$slug = trim( substr( $slug, 0, 30 ), '-' );
		$name = 'nl-' . (int) $id . '-' . preg_replace( '/[^0-9]/', '', (string) $date );

		return '' === $slug ? $name : $name . '-' . $slug;
	}

	/**
	 * Eigene Links der Mail mit UTM-Angaben versehen.
	 *
	 * Fremde Adressen, mailto:, Anker und Links, die schon utm_ tragen, bleiben unverändert.
	 *
	 * @param string $html     HTML der Mail.
	 * @param string $campaign Kampagnenkennung.
	 * @param string $host     Eigener Host (ohne www).
	 * @return string
	 */
	public static function tag_links( $html, $campaign, $host ) {
		$host = preg_replace( '/^www\./i', '', strtolower( (string) $host ) );

		return (string) preg_replace_callback(
			'/(<a\b[^>]*\shref=)(["\'])(.*?)\2/is',
			function ( $m ) use ( $campaign, $host ) {
				$url = html_entity_decode( $m[3], ENT_QUOTES );

				if ( ! preg_match( '#^https?://#i', $url ) || false !== stripos( $url, 'utm_' ) || false !== stripos( $url, 'action=lindenweg16_newsletter' ) ) {
					return $m[0];
				}

				$url_host = preg_replace( '/^www\./i', '', strtolower( (string) parse_url( $url, PHP_URL_HOST ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
				if ( $url_host !== $host ) {
					return $m[0];
				}

				$fragment = '';
				$pos      = strpos( $url, '#' );
				if ( false !== $pos ) {
					$fragment = substr( $url, $pos );
					$url      = substr( $url, 0, $pos );
				}

				$query = 'utm_source=newsletter&utm_medium=email&utm_campaign=' . rawurlencode( $campaign );
				$url  .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $query . $fragment;

				return $m[1] . $m[2] . htmlspecialchars( $url, ENT_QUOTES ) . $m[2];
			},
			(string) $html
		);
	}

	/**
	 * Signierter Abmelde-Token, kompatibel zum Theme (`lindenweg16_newsletter_token`, Zweck „unsubscribe“, Zeit 0).
	 *
	 * @param string $email Adresse.
	 * @param string $salt  wp_salt( 'auth' ).
	 * @return string
	 */
	public static function unsubscribe_token( $email, $salt ) {
		$payload = 'unsubscribe|' . strtolower( (string) $email ) . '|0';
		$sig     = hash_hmac( 'sha256', $payload, (string) $salt );

		return rtrim( strtr( base64_encode( $payload . '|' . $sig ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * Empfänger eines Segments.
	 *
	 * @param string[] $subscribers Alle bestätigten Adressen.
	 * @param string[] $haendler    Adressen der B2B-Kontakte.
	 * @param string   $segment     alle | haendler | endkunden.
	 * @return string[] Eindeutige Adressen, klein geschrieben, sortiert.
	 */
	public static function recipients( array $subscribers, array $haendler, $segment ) {
		$subs = array_unique( array_map( 'strtolower', array_map( 'trim', $subscribers ) ) );
		$h    = array_flip( array_map( 'strtolower', array_map( 'trim', $haendler ) ) );

		$out = array();
		foreach ( $subs as $email ) {
			if ( '' === $email ) {
				continue;
			}
			$is_h = isset( $h[ $email ] );
			if ( 'haendler' === $segment && ! $is_h ) {
				continue;
			}
			if ( 'endkunden' === $segment && $is_h ) {
				continue;
			}
			$out[] = $email;
		}
		sort( $out );

		return $out;
	}

	/**
	 * Mails je Paket auf einen sinnvollen Bereich begrenzen.
	 *
	 * @param mixed $n Eingabe.
	 * @return int
	 */
	public static function clamp_batch( $n ) {
		$n = is_numeric( $n ) ? (int) $n : self::DEFAULT_BATCH;

		return max( 1, min( self::MAX_BATCH, $n ) );
	}

	/**
	 * Unbekannte Segmente auf „alle“ zurückführen.
	 *
	 * @param mixed $segment Eingabe.
	 * @return string
	 */
	public static function clean_segment( $segment ) {
		return in_array( $segment, self::SEGMENTS, true ) ? $segment : 'alle';
	}

	/**
	 * Klartext-Fassung einer HTML-Mail.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function plain_text( $html ) {
		$t = preg_replace( '/<a\b[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is', '$3 ($2)', (string) $html );
		$t = preg_replace( '/<\s*(\/p|\/h[1-6])\b[^>]*>/i', "\n\n", (string) $t );
		$t = preg_replace( '/<\s*(br|\/li|\/tr)\b[^>]*>/i', "\n", (string) $t );
		$t = html_entity_decode( strip_tags( (string) $t ), ENT_QUOTES, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
		$t = preg_replace( "/[ \t]+\n/", "\n", (string) $t );

		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", (string) $t ) );
	}

	/**
	 * Wie viele Pakete bis zum Ende?
	 *
	 * @param int $open  Offene Empfänger.
	 * @param int $batch Mails je Paket.
	 * @return int
	 */
	public static function packages_left( $open, $batch ) {
		return (int) ceil( max( 0, (int) $open ) / max( 1, (int) $batch ) );
	}
}
