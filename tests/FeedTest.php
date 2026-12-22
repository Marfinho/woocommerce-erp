<?php
/**
 * Regeln des Google-Feeds.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Feed\Feed;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/Modules/Feed/Feed.php';

class FeedTest extends TestCase {

	public function test_titel_nutzt_seo_titel_ohne_markenzusatz() {
		$this->assertSame( 'Haster Haken Radschuhe Wandhalter – SPD', Feed::title( 'SHR', 'Radschuhe Wandhalter | Lindenweg16', 'SPD' ) );
		$this->assertSame( 'Haster Haken BASE', Feed::title( 'BASE', '' ) );
	}

	public function test_versand() {
		$this->assertSame( 7.99, Feed::shipping( 30, 6.99, 1, 40 ) );
		$this->assertSame( 0.0, Feed::shipping( 40, 6.99, 1, 40 ) );
		$this->assertSame( 6.99, Feed::shipping( 94, 6.99, 0, null ) );
	}

	public function test_nachfertigung_hat_datum() {
		$this->assertSame(
			array( 'availability' => 'backorder', 'availability_date' => '1970-01-11T00:00Z' ),
			Feed::availability( 'onbackorder', 10, 0 )
		);
		$this->assertSame( '', Feed::availability( 'instock', 10, 0 )['availability_date'] );
	}

	public function test_xml_ist_gueltig_und_maskiert() {
		$xml = Feed::xml( array( array( 'id' => 'a', 'title' => 'Holz & <Haken>', 'additional_image_link' => array( 'u1', 'u2' ), 'color' => '', 'shipping' => 0.0 ) ), 'https://x.test/' );
		$doc = simplexml_load_string( $xml );
		$g   = $doc->channel->item->children( 'http://base.google.com/ns/1.0' );

		$this->assertSame( 'Holz & <Haken>', (string) $g->title );
		$this->assertCount( 2, $g->additional_image_link );
		$this->assertCount( 0, $g->color );
		$this->assertSame( '0.00 EUR', (string) $g->shipping->price );
	}

	public function test_strukturierte_daten() {
		$data = Feed::structured_data( array( 'offers' => array( array( 'price' => '18.00' ) ) ), 6.99 );

		$this->assertSame( 'Lindenweg16', $data['brand']['name'] );
		$this->assertSame( 14, $data['offers'][0]['hasMerchantReturnPolicy']['merchantReturnDays'] );
		$this->assertSame( '6.99', $data['offers'][0]['shippingDetails']['shippingRate']['value'] );
	}
}
