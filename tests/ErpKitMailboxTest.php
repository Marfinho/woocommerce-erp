<?php
/**
 * Postfachwahl für ERP-Mails.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Kit;
use PHPUnit\Framework\TestCase;

/**
 * ERP-Mails gehen über das Postfach der Firmenadresse, damit sie in „Gesendet“ landen.
 */
class ErpKitMailboxTest extends TestCase {

	/**
	 * Postfächer der Testinstallation.
	 *
	 * @return array
	 */
	protected function accounts() {
		return array(
			array( 'id' => 2, 'email' => 'katrin@lindenweg16.de' ),
			array( 'id' => 1, 'email' => 'Sven@Lindenweg16.de' ),
		);
	}

	/**
	 * Groß- und Kleinschreibung spielt keine Rolle.
	 */
	public function test_findet_postfach_der_firmenadresse() {
		$a = Kit::mailbox_for( $this->accounts(), ' sven@lindenweg16.de ' );
		$this->assertSame( 1, $a['id'] );
	}

	/**
	 * Ein abgeschaltetes Postfach wird übergangen.
	 */
	public function test_inaktives_postfach_wird_uebergangen() {
		$accounts = array( array( 'id' => 1, 'email' => 'sven@lindenweg16.de', 'active' => '0' ) );
		$this->assertNull( Kit::mailbox_for( $accounts, 'sven@lindenweg16.de' ) );
	}

	/**
	 * Ohne passendes Postfach bleibt es beim Versand über WordPress.
	 */
	public function test_ohne_passendes_postfach_null() {
		$this->assertNull( Kit::mailbox_for( $this->accounts(), 'info@lindenweg16.de' ) );
		$this->assertNull( Kit::mailbox_for( $this->accounts(), '' ) );
	}
}
