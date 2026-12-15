<?php
/**
 * HTML einer Newsletter-Mail: Text, Fuß mit Abmeldelink und Impressum, UTM-Links, im Mail-Layout des Shops.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\MailTemplate;

/**
 * Baut die Mail für eine Adresse.
 */
class Render {

	/**
	 * Abmeldelink einer Adresse (verarbeitet das Theme: Aktion lindenweg16_newsletter_unsubscribe).
	 *
	 * @param string $email Adresse.
	 * @return string
	 */
	public static function unsubscribe_url( $email ) {
		return add_query_arg(
			array(
				'action' => 'lindenweg16_newsletter_unsubscribe',
				't'      => Rules::unsubscribe_token( $email, wp_salt( 'auth' ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Fertiges HTML.
	 *
	 * @param object      $send  Sendung.
	 * @param string|null $email Adresse; null = Vorschau/Test ohne echten Abmeldelink.
	 * @return string
	 */
	public static function html( $send, $email = null ) {
		$c      = Config::all();
		$body   = wpautop( wp_kses_post( (string) $send->inhalt ) );
		$campaign = '' !== (string) $send->utm_campaign ? $send->utm_campaign : Rules::campaign( (int) $send->id, $send->betreff, gmdate( 'Y-m-d' ) );
		$body   = Rules::tag_links( $body, $campaign, (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		$unsub = null === $email
			? esc_html__( '(Hier steht in der echten Mail dein persönlicher Abmeldelink.)', 'lindenweg16' )
			: '<a href="' . esc_url( self::unsubscribe_url( $email ) ) . '" style="color:inherit">' . esc_html__( 'Newsletter abbestellen', 'lindenweg16' ) . '</a>';

		$footer = nl2br( esc_html( (string) $c['footer'] ) );

		$inner = '<div style="font-size:15px;line-height:1.6">' . $body . '</div>'
			. '<div style="margin-top:28px;padding-top:16px;border-top:1px solid rgba(58,67,77,.12);font-size:12px;line-height:1.6;opacity:.75">'
			. '<p style="margin:0 0 8px">' . $footer . '</p>'
			. '<p style="margin:0">' . esc_html__( 'Du bekommst diese Mail, weil du dich für den Newsletter angemeldet hast.', 'lindenweg16' ) . ' ' . $unsub . '</p></div>';

		// Gleiches Mail-Layout wie alle anderen Mails (Theme-Layout, sonst Layout des Plugins).
		return MailTemplate::wrap_html(
			'',
			(string) $send->betreff,
			array(
				'html_body'  => $inner,
				'newsletter' => true,
				'template'   => 'newsletter',
			)
		);
	}
}
