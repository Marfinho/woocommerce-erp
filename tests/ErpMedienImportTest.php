<?php
/**
 * Bilder per JSON in die Mediathek: Quellen, Dateinamen, Base64, Bildtyp.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Pages\MedienImport;
use PHPUnit\Framework\TestCase;

/**
 * Prüft die reinen Regeln von MedienImport.
 */
class ErpMedienImportTest extends TestCase {

	const BASE = 'https://raw.githubusercontent.com/Marfinho/woocommerce-erp/';

	public function test_allowed_source_accepts_repo_files() {
		$p = MedienImport::QUELLEN;
		$this->assertTrue( MedienImport::allowed_source( self::BASE . 'medien/fotos/a.jpg', $p ) );
		$this->assertTrue( MedienImport::allowed_source( 'https://RAW.githubusercontent.com/Marfinho/woocommerce-erp/medien/a.jpg', $p ) );
	}

	public function test_allowed_source_rejects_everything_else() {
		$p = MedienImport::QUELLEN;
		foreach ( array(
			'',
			'http://raw.githubusercontent.com/Marfinho/woocommerce-erp/medien/a.jpg',
			'https://raw.githubusercontent.com/Marfinho/woocommerce-erp-fake/medien/a.jpg',
			'https://raw.githubusercontent.com/Andere/woocommerce-erp/medien/a.jpg',
			'https://raw.githubusercontent.com/Marfinho/woocommerce-erp/',
			'https://raw.githubusercontent.com/Marfinho/woocommerce-erp/../x/a.jpg',
			'https://raw.githubusercontent.com/Marfinho/woocommerce-erp/%2e%2e/a.jpg',
			'https://raw.githubusercontent.com:8443/Marfinho/woocommerce-erp/a.jpg',
			'https://user@raw.githubusercontent.com/Marfinho/woocommerce-erp/a.jpg',
			'https://raw.githubusercontent.com.evil.example/Marfinho/woocommerce-erp/a.jpg',
			'https://evil.example/?https://raw.githubusercontent.com/Marfinho/woocommerce-erp/a.jpg',
			'file:///etc/passwd',
			'https://127.0.0.1/Marfinho/woocommerce-erp/a.jpg',
		) as $url ) {
			$this->assertFalse( MedienImport::allowed_source( $url, $p ), $url );
		}
	}

	public function test_filename_from_url_or_given() {
		$this->assertSame( 'haster-haken-shr.jpg', MedienImport::filename( '', self::BASE . 'medien/haster-haken-shr.jpg' ) );
		$this->assertSame( 'mein-bild.PNG', MedienImport::filename( 'mein bild.PNG', '' ) );
		$this->assertSame( 'x.webp', MedienImport::filename( '../../x.webp', '' ) );
		$this->assertSame( '', MedienImport::filename( 'shell.php', '' ) );
		$this->assertSame( '', MedienImport::filename( 'bild.jpg.php', '' ) );
		$this->assertSame( '', MedienImport::filename( '.jpg', '' ) );
		$this->assertSame( '', MedienImport::filename( '', '' ) );
	}

	public function test_decode_base64() {
		$jpg = "\xFF\xD8\xFF\xE0" . str_repeat( 'a', 20 );
		$this->assertSame( $jpg, MedienImport::decode_base64( base64_encode( $jpg ), 100 ) );
		$this->assertSame( $jpg, MedienImport::decode_base64( 'data:image/jpeg;base64,' . chunk_split( base64_encode( $jpg ), 8 ), 100 ) );
		$this->assertNull( MedienImport::decode_base64( 'kein base64!', 100 ) );
		$this->assertNull( MedienImport::decode_base64( base64_encode( $jpg ), 10 ) );
		$this->assertNull( MedienImport::decode_base64( '', 100 ) );
	}

	public function test_sniff_type() {
		$this->assertSame( 'image/jpeg', MedienImport::sniff_type( "\xFF\xD8\xFF\xE1rest" ) );
		$this->assertSame( 'image/png', MedienImport::sniff_type( "\x89PNG\r\n\x1A\nrest" ) );
		$this->assertSame( 'image/webp', MedienImport::sniff_type( 'RIFF' . "\x00\x00\x00\x00" . 'WEBPVP8 ' ) );
		$this->assertNull( MedienImport::sniff_type( '<?php echo 1;' ) );
		$this->assertNull( MedienImport::sniff_type( '' ) );
	}
}
