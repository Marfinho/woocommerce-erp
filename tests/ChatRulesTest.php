<?php
/**
 * Reine Regeln des Kunden-Chats.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Modules\Chat\Rules;

/**
 * @covers \Lindenweg16\Modules\Chat\Rules
 */
class ChatRulesTest extends TestCase {

	public function test_ab_werk_aus() {
		$this->assertFalse( Rules::defaults()['aktiv'] );
	}

	public function test_chat_zeiten() {
		$s = Rules::defaults();
		$this->assertTrue( Rules::online( $s, 1, '09:00' ) );
		$this->assertFalse( Rules::online( $s, 1, '18:00' ) );
		$this->assertFalse( Rules::online( $s, 6, '12:00' ) );
	}

	public function test_einstellungen_verwerfen_unsinn() {
		$s = Rules::settings( array( 'von' => '25:00', 'tage' => array( 7, 0, 7, '2' ), 'bausteine' => array( ' Hallo ', '' ), 'aktiv' => 1 ), array() );
		$this->assertSame( '09:00', $s['von'] );
		$this->assertSame( array( 2, 7 ), $s['tage'] );
		$this->assertSame( array( 'Hallo' ), $s['bausteine'] );
		$this->assertTrue( $s['aktiv'] );
	}

	public function test_nachricht_wird_gesaeubert_und_gekuerzt() {
		$this->assertSame( "a\nb", Rules::text( " a\r\nb\x00 " ) );
		$this->assertSame( '', Rules::text( array( 'x' ) ) );
		$this->assertSame( Rules::MAX_TEXT, mb_strlen( Rules::text( str_repeat( 'ä', 3000 ) ) ) );
	}
}
