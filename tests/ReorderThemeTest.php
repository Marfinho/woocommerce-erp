<?php
/**
 * Nachbestellseite im Block-Theme.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Betrieb\ReorderPage;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'do_blocks' ) ) {
	/**
	 * Ersatz: zeigt, welche Vorlagenteile gerendert werden.
	 *
	 * @param string $markup Blockmarkup.
	 * @return string
	 */
	function do_blocks( $markup ) {
		preg_match( '/"slug":"([a-z-]+)"/', $markup, $m );
		return '<!--teil:' . $m[1] . '-->';
	}
}

/**
 * Kopf und Fuß des Themes umschließen das Formular.
 */
class ReorderThemeTest extends TestCase {

	/**
	 * Reihenfolge Kopf, Inhalt, Fuß; Inhalt bleibt unverändert.
	 */
	public function test_kopf_inhalt_fuss() {
		$html = ReorderPage::block_theme_html( '<form>x</form>' );

		$this->assertStringStartsWith( '<div class="wp-site-blocks"><!--teil:header-->', $html );
		$this->assertStringContainsString( '<main class="wp-block-group lw16-main"><form>x</form></main>', $html );
		$this->assertStringEndsWith( '<!--teil:footer--></div>', $html );
	}
}
