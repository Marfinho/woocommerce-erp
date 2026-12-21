<?php
/**
 * Kontaktformular: Eingaben prüfen und Spam erkennen.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Kontakt\Rules;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/Modules/Kontakt/Rules.php';

/**
 * Prüft die Regeln ohne WordPress.
 */
class KontaktRulesTest extends TestCase {

	protected function ok_input( array $over = array() ) {
		return array_merge(
			array(
				'name'         => 'Erika Muster',
				'email'        => 'erika@example.de',
				'nachricht'    => 'Ich habe eine Frage zum Brillenhalter.',
				'einwilligung' => '1',
				'website'      => '',
				'ts'           => '1000000',
				'tn'           => '1008000',
			),
			$over
		);
	}

	public function test_gute_eingabe_ist_gueltig_und_kein_spam() {
		$in = $this->ok_input();
		$this->assertFalse( Rules::is_spam( $in ) );
		$this->assertSame( array(), Rules::check( $in )['errors'] );
	}

	public function test_koederfeld_zu_schnell_und_ohne_zeit_sind_spam() {
		$this->assertTrue( Rules::is_spam( $this->ok_input( array( 'website' => 'http://x.de' ) ) ) );
		$this->assertTrue( Rules::is_spam( $this->ok_input( array( 'tn' => '1001000' ) ) ), 'unter 3 Sekunden' );
		$this->assertTrue( Rules::is_spam( $this->ok_input( array( 'ts' => '', 'tn' => '' ) ) ), 'ohne JavaScript' );
	}

	public function test_mehr_als_zwei_links_sind_spam() {
		$text = 'Siehe http://a.de und https://b.de und www.c.de bitte';
		$this->assertTrue( Rules::is_spam( $this->ok_input( array( 'nachricht' => $text ) ) ) );
		$this->assertFalse( Rules::is_spam( $this->ok_input( array( 'nachricht' => 'Mehr Infos auf https://a.de bitte melden' ) ) ) );
	}

	public function test_pflichtfelder_und_einwilligung() {
		$e = Rules::check( $this->ok_input( array( 'name' => '', 'email' => 'kaputt', 'nachricht' => 'kurz', 'einwilligung' => '' ) ) )['errors'];
		$this->assertSame( array( 'name', 'email', 'nachricht', 'einwilligung' ), array_keys( $e ) );
	}

	public function test_zeilenumbrueche_im_namen_und_in_der_adresse_werden_entfernt() {
		$c = Rules::check( $this->ok_input( array( 'name' => "Erika\r\nBcc: a@b.de", 'email' => "erika@example.de" ) ) )['clean'];
		$this->assertStringNotContainsString( "\n", $c['name'] );
		$this->assertStringNotContainsString( "\r", $c['name'] );
	}

	public function test_zu_lange_nachricht_wird_abgelehnt() {
		$e = Rules::check( $this->ok_input( array( 'nachricht' => str_repeat( 'a', 5001 ) ) ) )['errors'];
		$this->assertArrayHasKey( 'nachricht', $e );
	}
}
