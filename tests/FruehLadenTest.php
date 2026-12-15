<?php
/**
 * Der Schnellweg des Besucherzählers läuft vor `pluggable.php`.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;

class FruehLadenTest extends TestCase {

	public function test_keine_pluggable_funktionen_im_schnellweg() {
		$verboten = array( 'wp_rand', 'wp_hash', 'wp_salt', 'wp_generate_password', 'wp_get_current_user', 'get_userdata', 'wp_create_nonce', 'wp_verify_nonce', 'wp_validate_auth_cookie' );
		foreach ( array( 'Presence', 'Flow', 'Stat', 'Throttle' ) as $name ) {
			$datei = dirname( __DIR__ ) . '/includes/' . ( 'Throttle' === $name ? 'Core' : 'Erp' ) . '/' . $name . '.php';
			$code  = file_get_contents( $datei );
			foreach ( $verboten as $fn ) {
				$this->assertSame( 0, preg_match( '/(?<![A-Za-z_>:])' . $fn . '\s*\(/', $code ), "$name ruft $fn() auf" );
			}
		}
	}
}
