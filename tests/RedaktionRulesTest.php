<?php

use Lindenweg16\Modules\Redaktion\Rules;
use PHPUnit\Framework\TestCase;

class RedaktionRulesTest extends TestCase {

	public function test_reel_braucht_video() {
		$this->assertSame( array(), Rules::pruefen( 'reel', 'Text #a', array( 'video/mp4' ), 2000000, 1000000 ) );
		$this->assertNotEmpty( Rules::pruefen( 'reel', '', array( 'image/jpeg' ), 2000000, 1000000 ) );
		$this->assertNotEmpty( Rules::pruefen( 'foto', '', array( 'image/png' ), 2000000, 1000000 ) );
	}

	public function test_grenzen() {
		$this->assertNotEmpty( Rules::pruefen( 'karussell', '', array( 'image/jpeg' ), 2000000, 1000000 ) );
		$this->assertNotEmpty( Rules::pruefen( 'foto', '#a #b #c #d #e #f', array( 'image/jpeg' ), 2000000, 1000000 ) );
		$this->assertNotEmpty( Rules::pruefen( 'foto', '', array( 'image/jpeg' ), 0, 1000000 ) );
		$this->assertNotEmpty( Rules::pruefen( 'foto', '', array(), 2000000, 1000000 ) );
	}

	public function test_termin_in_utc() {
		$zone = new \DateTimeZone( 'Europe/Berlin' );
		$this->assertSame( '2027-01-12 17:00:00', Rules::termin_utc( '2027-01-12T18:00', $zone ) );
		$this->assertNull( Rules::termin_utc( '2027-02-30T18:00', $zone ) );
	}

	public function test_schritt() {
		$this->assertSame( '', Rules::schritt( 'freigegeben', 200, 100 ) );
		$this->assertSame( '', Rules::schritt( 'entwurf', 50, 100 ) );
		$this->assertSame( 'start', Rules::schritt( 'freigegeben', 50, 100 ) );
		$this->assertSame( 'pruefen', Rules::schritt( 'laeuft', 50, 100 ) );
		$this->assertSame( 'verpasst', Rules::schritt( 'freigegeben', 100, 100 + Rules::VERPASST_NACH + 1 ) );
	}

	public function test_medien_ids() {
		$this->assertSame( array( 3, 5 ), Rules::medien_ids( '3,x,5,3,-1' ) );
	}
}
