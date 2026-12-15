<?php
/**
 * HTML einer Newsletter-Mail: Text, Fuß mit Abmeldelink und Impressum, UTM-Links.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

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
			: '<a href="' . esc_url( self::unsubscribe_url( $email ) ) . '" style="color:#7a6a5a">' . esc_html__( 'Newsletter abbestellen', 'lindenweg16' ) . '</a>';

		$footer = nl2br( esc_html( (string) $c['footer'] ) );

		return '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
			. '<body style="margin:0;background:#f6f1ea;font-family:Arial,Helvetica,sans-serif;color:#2b2420">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 12px">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:6px">'
			. '<tr><td style="padding:28px 32px;font-size:16px;line-height:1.55">' . $body . '</td></tr>'
			. '<tr><td style="padding:18px 32px 26px;border-top:1px solid #eadfd2;font-size:12px;line-height:1.5;color:#7a6a5a">'
			. '<p style="margin:0 0 8px">' . $footer . '</p><p style="margin:0">' . $unsub . '</p></td></tr>'
			. '</table></td></tr></table></body></html>';
	}
}
