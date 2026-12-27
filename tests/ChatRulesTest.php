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

	public function test_bot_erkennt_themen_nur_am_wortanfang() {
		$t = \Lindenweg16\Modules\Chat\Bot::defaults();
		$this->assertStringContainsString( 'Lieferzeit', \Lindenweg16\Modules\Chat\Bot::answer( 'Wie ist die LIEFERZEIT?', $t ) );
		$this->assertStringContainsString( 'Wandanker', \Lindenweg16\Modules\Chat\Bot::answer( 'Hält das auf Rigips?', $t ) );
		$this->assertSame( '', \Lindenweg16\Modules\Chat\Bot::answer( 'Gibt es den Haken in Eiche?', $t ) );
		$this->assertSame( '', \Lindenweg16\Modules\Chat\Bot::answer( 'Ich habe Vorbohrungen', $t ) );
	}

	public function test_bot_liest_nummer_und_adresse() {
		$bot = '\Lindenweg16\Modules\Chat\Bot';
		$this->assertSame( 1234, $bot::order_number( 'Wo bleibt #1234? max99@example.com' ) );
		$this->assertSame( 0, $bot::order_number( 'für 12,50 Euro' ) );
		$this->assertSame( 'max99@example.com', $bot::email( 'Adresse: max99@example.com.' ) );
		$this->assertTrue( $bot::asks_status( 'Wo ist mein Paket?' ) );
	}

	public function test_nachricht_wird_gesaeubert_und_gekuerzt() {
		$this->assertSame( "a\nb", Rules::text( " a\r\nb\x00 " ) );
		$this->assertSame( '', Rules::text( array( 'x' ) ) );
		$this->assertSame( Rules::MAX_TEXT, mb_strlen( Rules::text( str_repeat( 'ä', 3000 ) ) ) );
	}
}
