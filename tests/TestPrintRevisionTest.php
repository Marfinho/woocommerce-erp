<?php

use Lindenweg16\Modules\Betrieb\RevisionRepository;
use PHPUnit\Framework\TestCase;

/**
 * Testdruck: eine gewählte Revision gilt statt der aktiven, nur bis zum Zurücksetzen.
 */
final class TestPrintRevisionTest extends TestCase {

	protected function tearDown(): void {
		RevisionRepository::clear_override();
		unset( $GLOBALS['wpdb'] );
	}

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public function prepare( $sql, ...$args ) {
				return vsprintf( str_replace( '%d', '%s', $sql ), $args );
			}
			public function get_row( $sql ) {
				if ( false !== strpos( $sql, 'is_active = 1' ) ) {
					return array( 'id' => 1, 'article_id' => 5, 'weight_g' => 10 );
				}
				return array( 'id' => 2, 'article_id' => 5, 'weight_g' => 20 );
			}
		};
	}

	public function test_gewaehlte_revision_gilt_bis_zum_zuruecksetzen() {
		$this->assertTrue( RevisionRepository::override_for_article( 5, 2 ) );
		$this->assertSame( 2, RevisionRepository::current_for_article( 5 )['id'] );

		RevisionRepository::clear_override();
		$this->assertSame( 1, RevisionRepository::active_for_article( 5 )['id'] );
	}

	public function test_fremde_revision_wird_abgelehnt() {
		$this->assertFalse( RevisionRepository::override_for_article( 6, 2 ) );
	}
}
