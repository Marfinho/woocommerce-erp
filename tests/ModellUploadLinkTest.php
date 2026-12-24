<?php
/**
 * Einmaliger Upload-Link für die 3MF einer Revision.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Pages\ModellUploadLink;
use PHPUnit\Framework\TestCase;

/**
 * Prüft Form des Schlüssels, Sperren und das einmalige Einlösen.
 */
final class ModellUploadLinkTest extends TestCase {

	const TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

	private function redeem( $token ) {
		$method = new ReflectionMethod( ModellUploadLink::class, 'redeem' );
		$method->setAccessible( true );

		return $method->invoke( null, $token );
	}

	/**
	 * Zwischenspeicher nachbilden – erst hier, damit andere Tests ihre eigenen Fassungen behalten.
	 */
	private function stub_transients( array $link ) {
		eval( // phpcs:ignore
			'function get_transient( $k ) { return $GLOBALS["lw16_t"][ $k ] ?? false; }
			function delete_transient( $k ) {
				if ( ! empty( $GLOBALS["lw16_t_race"] ) || ! isset( $GLOBALS["lw16_t"][ $k ] ) ) { return false; }
				unset( $GLOBALS["lw16_t"][ $k ] );
				return true;
			}'
		);
		$GLOBALS['lw16_t'] = array( ModellUploadLink::store_key( self::TOKEN ) => $link );
	}

	private static function link( $expires ) {
		return array( 'article' => 73, 'revision' => 18, 'replace' => false, 'user' => 1, 'expires' => $expires );
	}

	public function test_schluessel_form() {
		$this->assertTrue( ModellUploadLink::valid_token( self::TOKEN ) );
		foreach ( array( null, '', 'abc', strtoupper( self::TOKEN ), self::TOKEN . "\n", self::TOKEN . '0', array( self::TOKEN ) ) as $bad ) {
			$this->assertFalse( ModellUploadLink::valid_token( $bad ) );
		}
	}

	public function test_gespeichert_wird_nur_die_pruefsumme() {
		$key = ModellUploadLink::store_key( self::TOKEN );
		$this->assertStringNotContainsString( self::TOKEN, $key );
		// WordPress erlaubt für Namen von Transients höchstens 172 Zeichen.
		$this->assertLessThan( 172, strlen( $key ) );
	}

	public function test_nur_inaktive_revision_des_artikels() {
		$rev = array( 'id' => 18, 'article_id' => 73, 'is_active' => '0', 'model_file' => null );
		$this->assertSame( '', ModellUploadLink::refusal( $rev, 73, false ) );
		$this->assertNotSame( '', ModellUploadLink::refusal( $rev, 74, false ) );
		$this->assertNotSame( '', ModellUploadLink::refusal( null, 73, false ) );
		$this->assertNotSame( '', ModellUploadLink::refusal( array_merge( $rev, array( 'is_active' => '1' ) ), 73, true ) );
	}

	public function test_vorhandene_datei_nur_auf_wunsch_ersetzen() {
		$rev = array( 'id' => 18, 'article_id' => 73, 'is_active' => '0', 'model_file' => 'modell-x.3mf' );
		$this->assertNotSame( '', ModellUploadLink::refusal( $rev, 73, false ) );
		$this->assertSame( '', ModellUploadLink::refusal( $rev, 73, true ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_link_gilt_nur_einmal() {
		$this->stub_transients( self::link( time() + 60 ) );
		$this->assertNull( $this->redeem( str_repeat( 'f', 64 ) ) );
		$this->assertSame( 18, $this->redeem( self::TOKEN )['revision'] );
		$this->assertNull( $this->redeem( self::TOKEN ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_abgelaufener_link_gilt_nicht() {
		$this->stub_transients( self::link( time() - 1 ) );
		$this->assertNull( $this->redeem( self::TOKEN ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_gleichzeitige_anfrage_verliert() {
		$this->stub_transients( self::link( time() + 60 ) );
		$GLOBALS['lw16_t_race'] = true;
		$this->assertNull( $this->redeem( self::TOKEN ) );
	}
}
