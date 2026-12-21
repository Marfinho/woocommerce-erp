<?php
/**
 * Shop-Mails über ein ERP-Postfach: reine Regeln (Eingaben, Sendeprotokoll, Meldungen).
 *
 * @package Lindenweg16
 */

use Lindenweg16\Modules\Mailbox\ShopMail;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/Modules/Mailbox/ShopMail.php';

/**
 * Prüft die Regeln ohne WordPress.
 */
class ShopMailTest extends TestCase {

	public function test_eingaben_werden_bereinigt() {
		$this->assertSame( array( 'enabled' => true, 'account_id' => 3 ), ShopMail::clean( array( 'enabled' => '1', 'account_id' => '3' ) ) );
		$this->assertSame( array( 'enabled' => false, 'account_id' => 0 ), ShopMail::clean( array( 'account_id' => -5 ) ) );
	}

	public function test_protokoll_behaelt_nur_die_letzten_eintraege_neueste_zuerst() {
		$log = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$log = ShopMail::push( $log, array( 'n' => $i ), 3 );
		}
		$this->assertSame( array( 5, 4, 3 ), array_column( $log, 'n' ) );
	}

	public function test_meldung_ohne_passwort_und_gekuerzt() {
		$this->assertSame( 'Login mit *** fehlgeschlagen', ShopMail::scrub( "Login mit geheim123\nfehlgeschlagen", 'geheim123' ) );
		$this->assertLessThanOrEqual( 300, strlen( ShopMail::scrub( str_repeat( 'x', 900 ) ) ) );
	}

	public function test_empfaenger_als_kurzer_text() {
		$this->assertSame( 'a@b.de, c@d.de, e@f.de', ShopMail::recipients( array( 'a@b.de', 'c@d.de', 'e@f.de', 'g@h.de' ) ) );
		$this->assertSame( 'a@b.de', ShopMail::recipients( 'a@b.de' ) );
		$this->assertSame( '', ShopMail::recipients( '' ) );
	}

	public function test_route_wird_spaet_und_vor_der_newsletter_ruecklaufadresse_gesetzt() {
		$src = file_get_contents( dirname( __DIR__ ) . '/includes/Modules/Mailbox/ShopMail.php' );
		$this->assertMatchesRegularExpression( "/'phpmailer_init', array\( __CLASS__, 'route' \), 1000/", $src );
		$this->assertStringContainsString( 'if ( ! $s[\'enabled\'] )', $src, 'Ausgeschaltet ändert das Modul nichts' );
	}
}
