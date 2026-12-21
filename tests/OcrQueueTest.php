<?php
/**
 * OCR-Warteschlange: Ablauf eines Auftrags, Worker-Status, Token, Auth-Reihenfolge.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Accounting\OcrQueue;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/Core/Installer.php';
require_once dirname( __DIR__ ) . '/includes/Modules/Accounting/OcrQueue.php';

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $key, $value, $autoload = null ) { // phpcs:ignore
		$GLOBALS['lw16_test_options'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $s ) { // phpcs:ignore
		return trim( strip_tags( (string) $s ) );
	}
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $s ) { // phpcs:ignore
		return rtrim( $s, '/\\' ) . '/';
	}
}
if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( $dir ) { // phpcs:ignore
		return is_dir( $dir ) || mkdir( $dir, 0777, true );
	}
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() { // phpcs:ignore
		return array( 'basedir' => $GLOBALS['lw16_test_upload'] );
	}
}

class OcrQueueTest extends TestCase {

	private $dir;

	protected function setUp(): void {
		$this->dir                      = sys_get_temp_dir() . '/lw16-ocr-' . bin2hex( random_bytes( 4 ) );
		$GLOBALS['lw16_test_upload']    = $this->dir;
		$GLOBALS['lw16_test_options']   = array();
		mkdir( $this->dir, 0777, true );
	}

	protected function tearDown(): void {
		foreach ( glob( $this->dir . '/lw16-belege/ocr/*' ) ?: array() as $f ) {
			unlink( $f );
		}
		@rmdir( $this->dir . '/lw16-belege/ocr' );
		@rmdir( $this->dir . '/lw16-belege' );
		@rmdir( $this->dir );
	}

	private function upload() {
		$tmp = $this->dir . '/up.jpg';
		file_put_contents( $tmp, "\xFF\xD8\xFF\xE0test" );
		return $tmp;
	}

	public function test_worker_ist_offline_ohne_abruf_und_online_danach() {
		$this->assertFalse( OcrQueue::online() );
		OcrQueue::touch( '1.0.0', 'paddleocr' );
		$this->assertTrue( OcrQueue::online() );
		$this->assertTrue( OcrQueue::online( time() + OcrQueue::ONLINE_SECONDS ) );
		$this->assertFalse( OcrQueue::online( time() + OcrQueue::ONLINE_SECONDS + 5 ) );
		$this->assertSame( 'paddleocr', OcrQueue::status()['engine'] );
	}

	public function test_auftrag_von_der_anlage_bis_zum_ergebnis() {
		$id = OcrQueue::enqueue( $this->upload(), 'jpg' );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{24}$/', $id );
		$this->assertSame( array( array( 'id' => $id, 'ext' => 'jpg' ) ), OcrQueue::pending() );

		$this->assertSame( '', OcrQueue::file_path( $id ), 'Datei erst nach dem Annehmen' );
		$this->assertTrue( OcrQueue::claim( $id ) );
		$this->assertFalse( OcrQueue::claim( $id ), 'nur einmal vergeben' );
		$pfad = OcrQueue::file_path( $id );
		$this->assertFileExists( $pfad );
		$this->assertSame( array(), OcrQueue::pending() );

		$this->assertTrue( OcrQueue::complete( $id, "Summe 17,39", 'paddleocr' ) );
		$this->assertFileDoesNotExist( $pfad, 'Datei wird nach dem Lesen gelöscht' );
		$job = OcrQueue::get( $id );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( 'Summe 17,39', $job['text'] );
		$this->assertFalse( OcrQueue::complete( $id, 'zweites Mal', '' ), 'Ergebnis nur einmal' );
	}

	public function test_fehler_loescht_die_datei_und_meldet_failed() {
		$id = OcrQueue::enqueue( $this->upload(), 'jpg' );
		OcrQueue::claim( $id );
		$pfad = OcrQueue::file_path( $id );
		$this->assertTrue( OcrQueue::fail( $id, 'kaputt' ) );
		$this->assertFileDoesNotExist( $pfad );
		$this->assertSame( 'failed', OcrQueue::get( $id )['status'] );
	}

	public function test_nicht_angenommener_auftrag_kann_nicht_abgeschlossen_werden() {
		$id = OcrQueue::enqueue( $this->upload(), 'jpg' );
		$this->assertFalse( OcrQueue::complete( $id, 'x', '' ) );
		$this->assertFalse( OcrQueue::fail( $id, 'x' ) );
	}

	public function test_haengender_auftrag_wird_nach_der_frist_wieder_frei() {
		$id   = OcrQueue::enqueue( $this->upload(), 'jpg' );
		OcrQueue::claim( $id );
		$jobs = $GLOBALS['lw16_test_options'][ OcrQueue::JOBS_OPTION ];
		$jobs[ $id ]['claimed_at'] = time() - OcrQueue::CLAIM_SECONDS - 5;
		$GLOBALS['lw16_test_options'][ OcrQueue::JOBS_OPTION ] = $jobs;
		$this->assertCount( 1, OcrQueue::pending() );
	}

	public function test_alter_auftrag_verfaellt_samt_datei() {
		$id   = OcrQueue::enqueue( $this->upload(), 'jpg' );
		$jobs = $GLOBALS['lw16_test_options'][ OcrQueue::JOBS_OPTION ];
		$pfad = OcrQueue::dir() . '/' . $jobs[ $id ]['file'];
		$jobs[ $id ]['created'] = time() - OcrQueue::KEEP_SECONDS - 5;
		$GLOBALS['lw16_test_options'][ OcrQueue::JOBS_OPTION ] = $jobs;
		$this->assertNull( OcrQueue::get( $id ) );
		$this->assertFileDoesNotExist( $pfad );
	}

	public function test_unbekannte_endung_oder_datei_ergibt_keinen_auftrag() {
		$this->assertSame( '', OcrQueue::enqueue( $this->upload(), '' ) );
		$this->assertSame( '', OcrQueue::enqueue( $this->dir . '/gibt-es-nicht.jpg', 'jpg' ) );
	}

	public function test_token_wird_nur_als_hash_gespeichert() {
		$this->assertFalse( OcrQueue::has_token() );
		$token = OcrQueue::regenerate_token();
		$this->assertSame( 64, strlen( $token ) );
		$this->assertNotSame( $token, $GLOBALS['lw16_test_options'][ OcrQueue::HASH_OPTION ] );
		$this->assertTrue( OcrQueue::verify( $token ) );
		$this->assertFalse( OcrQueue::verify( 'falsch' ) );
		$this->assertFalse( OcrQueue::verify( '' ) );
	}

	public function test_rest_schnittstelle_prueft_das_token_vor_dem_ratenlimit() {
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Modules/Accounting/OcrRestApi.php' );
		$this->assertLessThan( strpos( $src, 'rate_limited( $ip )' ), strpos( $src, 'OcrQueue::verify' ) );
	}
}
