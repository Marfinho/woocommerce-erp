<?php
/**
 * Browser-Cache: Regeln und Erkennung fremder Regeln.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Core\BrowserCache;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/Core/BrowserCache.php';

class BrowserCacheTest extends TestCase {

	public function test_regeln_sind_in_ifmodule_gekapselt() {
		$r = BrowserCache::rules();
		$this->assertSame( '<IfModule mod_expires.c>', $r[0] );
		$this->assertSame( substr_count( implode( "\n", $r ), '<IfModule' ), substr_count( implode( "\n", $r ), '</IfModule>' ) );
		$this->assertContains( 'ExpiresByType font/woff2 "access plus 1 year"', $r );
	}

	public function test_html_bekommt_keine_ablaufzeit() {
		$this->assertStringNotContainsString( 'ExpiresByType text/html', implode( "\n", BrowserCache::rules() ) );
	}

	public function test_fremde_regeln_werden_erkannt() {
		$this->assertTrue( BrowserCache::fremde_regeln_vorhanden( "<IfModule mod_expires.c>\nExpiresByType image/png \"access plus 1 day\"\n</IfModule>" ) );
		$eigen = "# BEGIN Lindenweg16 Browser-Cache\n" . implode( "\n", BrowserCache::rules() ) . "\n# END Lindenweg16 Browser-Cache";
		$this->assertFalse( BrowserCache::fremde_regeln_vorhanden( $eigen ) );
	}
}
