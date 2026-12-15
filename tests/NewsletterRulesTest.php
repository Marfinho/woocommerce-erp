<?php
/**
 * Newsletter: reine Regeln (UTM, Links, Segmente, Abmelde-Token, Paketgröße).
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Newsletter\Rules;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/Modules/Newsletter/Rules.php';

/**
 * Prüft die Regeln ohne WordPress.
 */
class NewsletterRulesTest extends TestCase {

	public function test_kampagne_ist_klein_ohne_sonderzeichen_und_kurz() {
		$c = Rules::campaign( 7, 'Frühjahrs-Aktion: 10 % auf Brillenhalter für alle!', '2026-12-15' );
		$this->assertSame( 'nl-7-20261215-fruehjahrs-aktion-10-auf-brill', $c );
		$this->assertLessThanOrEqual( 64, strlen( $c ) );
		$this->assertSame( 'nl-3-20261215', Rules::campaign( 3, '!!!', '2026-12-15' ) );
	}

	public function test_eigene_links_bekommen_utm_fremde_nicht() {
		$html = '<p><a href="https://lindenweg16.de/shop/">Shop</a> <a href="https://www.lindenweg16.de/a?x=1#top">A</a> '
			. '<a href="https://example.com/x">Fremd</a> <a href="mailto:a@b.de">Mail</a> <a href="https://lindenweg16.de/?utm_source=x">Schon</a></p>';
		$out  = Rules::tag_links( $html, 'nl-1-20261215', 'lindenweg16.de' );

		$this->assertStringContainsString( 'href="https://lindenweg16.de/shop/?utm_source=newsletter&amp;utm_medium=email&amp;utm_campaign=nl-1-20261215"', $out );
		$this->assertStringContainsString( 'https://www.lindenweg16.de/a?x=1&amp;utm_source=newsletter&amp;utm_medium=email&amp;utm_campaign=nl-1-20261215#top', $out );
		$this->assertStringContainsString( 'href="https://example.com/x"', $out );
		$this->assertStringContainsString( 'href="mailto:a@b.de"', $out );
		$this->assertStringContainsString( 'href="https://lindenweg16.de/?utm_source=x"', $out );
	}

	public function test_abmeldelink_bleibt_ohne_utm() {
		$html = '<a href="https://lindenweg16.de/wp-admin/admin-post.php?action=lindenweg16_newsletter_unsubscribe&amp;t=abc">weg</a>';
		$this->assertSame( $html, Rules::tag_links( $html, 'nl-1', 'lindenweg16.de' ) );
	}

	public function test_abmelde_token_passt_zum_theme() {
		// Gleiche Rechnung wie lindenweg16_newsletter_token( $email, 'unsubscribe', 0 ).
		$salt     = 'geheim';
		$expected = rtrim( strtr( base64_encode( 'unsubscribe|a@b.de|0|' . hash_hmac( 'sha256', 'unsubscribe|a@b.de|0', $salt ) ), '+/', '-_' ), '=' );
		$this->assertSame( $expected, Rules::unsubscribe_token( 'A@B.de', $salt ) );
	}

	public function test_segmente() {
		$subs = array( 'Anna@x.de', 'shop@fahrrad.de', 'anna@x.de', 'ben@y.de' );
		$h    = array( 'SHOP@fahrrad.de' );

		$this->assertSame( array( 'anna@x.de', 'ben@y.de', 'shop@fahrrad.de' ), Rules::recipients( $subs, $h, 'alle' ) );
		$this->assertSame( array( 'shop@fahrrad.de' ), Rules::recipients( $subs, $h, 'haendler' ) );
		$this->assertSame( array( 'anna@x.de', 'ben@y.de' ), Rules::recipients( $subs, $h, 'endkunden' ) );
	}

	public function test_paketgroesse_und_segment_werden_begrenzt() {
		$this->assertSame( 20, Rules::clamp_batch( 'x' ) );
		$this->assertSame( 1, Rules::clamp_batch( 0 ) );
		$this->assertSame( 200, Rules::clamp_batch( 9999 ) );
		$this->assertSame( 'alle', Rules::clean_segment( 'irgendwas' ) );
		$this->assertSame( 3, Rules::packages_left( 41, 20 ) );
		$this->assertSame( 0, Rules::packages_left( 0, 20 ) );
	}

	public function test_klartext_enthaelt_linkziel() {
		$t = Rules::plain_text( '<p>Hallo <a href="https://x.de/a">Shop</a></p><p>Tschüss</p>' );
		$this->assertSame( "Hallo Shop (https://x.de/a)\n\nTschüss", $t );
	}
}
