<?php
/**
 * Zeitgesteuerte Aufgaben und Aufräumen (seit 0.111.0).
 *
 * @package Lindenweg16
 */

use Lindenweg16\Core\Housekeeping;
use Lindenweg16\Core\Scheduler;
use Lindenweg16\Core\ServerLoad;
use Lindenweg16\Modules\Mailbox\SyncService;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
	define( 'WEEK_IN_SECONDS', 604800 );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

foreach ( array( 'Core/Scheduler', 'Core/Housekeeping', 'Core/ServerLoad', 'Modules/Betrieb/DevicePoll' ) as $lw16_file ) {
	require_once dirname( __DIR__ ) . '/includes/' . $lw16_file . '.php';
}

/**
 * Datenbank im Speicher für Housekeeping::run().
 */
class Lw16AufraeumDb { // phpcs:ignore
	public $prefix = 'wp_';
	public $rows   = array();
	public $sql    = array();

	public function prepare( $sql, ...$args ) {
		foreach ( $args as $a ) {
			$sql = preg_replace( '/%[sd]/', "'" . $a . "'", $sql, 1 );
		}
		return $sql;
	}

	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	public function get_col( $sql ) {
		$this->sql[] = $sql;
		preg_match( "/scheduled_date_gmt < '([^']+)'/", $sql, $m );
		$out = array();
		foreach ( $this->rows as $id => $r ) {
			$alt = 'failed' === $r['status'] && $r['date'] < $m[1];
			if ( $alt || 0 === strpos( $r['hook'], 'pinterest' ) ) {
				$out[] = $id;
			}
		}
		return array_slice( $out, 0, Housekeeping::BATCH );
	}

	public function query( $sql ) {
		$this->sql[] = $sql;
		if ( preg_match( '/DELETE FROM wp_actionscheduler_actions WHERE action_id IN \(([0-9,]+)\)/', $sql, $m ) ) {
			$ids = array_map( 'intval', explode( ',', $m[1] ) );
			foreach ( $ids as $id ) {
				unset( $this->rows[ $id ] );
			}
			return count( $ids );
		}
		return 0;
	}
}

/**
 * Tests.
 */
class SchedulerEntlastungTest extends TestCase {

	public function test_mailabruf_standard_30_minuten_und_einstellbar() {
		$this->assertSame( 1800, Scheduler::mail_sync_interval( null ) );
		$this->assertSame( 1800, Scheduler::mail_sync_interval( 5 ), 'Unbekannt: Vorgabe.' );
		$this->assertSame( 600, Scheduler::mail_sync_interval( '10' ) );
		$this->assertSame( 7200, Scheduler::mail_sync_interval( 120 ) );
		$this->assertSame( 1800, Scheduler::recurring()[ Scheduler::HOOK_MAIL_SYNC ] );
		$this->assertSame( 3600, Scheduler::recurring( 60 )[ Scheduler::HOOK_MAIL_SYNC ] );
		$this->assertSame( 30, \Lindenweg16\Core\Settings::defaults()['mail_sync_minuten'] );
	}

	public function test_mailabruf_hoechstens_25_sekunden_und_reihum() {
		$this->assertSame( 25, SyncService::RUN_BUDGET );
		$this->assertSame( array( 3, 4, 1, 2 ), SyncService::rotate( array( 1, 2, 3, 4 ), 3 ) );
		$this->assertSame( array( 1, 2 ), SyncService::rotate( array( 1, 2 ), 0 ) );
		$this->assertSame( array( 1, 2 ), SyncService::rotate( array( 1, 2 ), 9 ), 'Gelöschtes Postfach: von vorn.' );
	}

	public function test_fuenf_minuten_jobs_starten_in_verschiedenen_minuten() {
		$now     = 1796384731;
		$minuten = array();

		foreach ( array_keys( Scheduler::STAGGER_MINUTES ) as $hook ) {
			$first = Scheduler::first_run( $hook, $now );
			$this->assertGreaterThan( $now, $first );
			$this->assertSame( 0, $first % 60, 'Start auf voller Minute.' );
			$minuten[ $hook ] = (int) ( $first / 60 ) % 5;
			$this->assertSame( 0, Scheduler::recurring()[ $hook ] % 300, 'Vielfaches von 5 Minuten: bleibt auf seiner Minute.' );
		}

		$this->assertCount( 4, array_unique( $minuten ), 'Keine zwei Jobs in derselben Minute.' );
		$this->assertSame( $now + 60, Scheduler::first_run( Scheduler::HOOK_ERP_DAILY, $now ) );
	}

	/**
	 * Ursache der 2.488 Fehlschläge von lw16_postpurchase_mails: eingeplant,
	 * aber ohne Rückruf. Jeder wiederkehrende Job braucht einen.
	 */
	public function test_jeder_eingeplante_job_hat_einen_rueckruf() {
		$code = '';
		$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/includes' ) );
		foreach ( $it as $file ) {
			if ( '.php' === substr( (string) $file, -4 ) ) {
				$code .= file_get_contents( (string) $file );
			}
		}

		$consts = ( new ReflectionClass( Scheduler::class ) )->getConstants();
		$hooks  = array_merge( array_keys( Scheduler::recurring() ), array( Scheduler::HOOK_HOUSEKEEPING ) );

		foreach ( $hooks as $hook ) {
			$name = array_search( $hook, $consts, true );
			$this->assertMatchesRegularExpression( '/add_action\(\s*(\'' . preg_quote( $hook, '/' ) . '\'|[\\\\\w]*Scheduler::' . $name . '\b|self::' . $name . '\b)/', $code, $hook . ' hat keinen Rückruf.' );
		}

		$this->assertArrayNotHasKey( Scheduler::HOOK_POSTPURCHASE, Scheduler::recurring() );
	}

	public function test_cleaner_bereinigt_auch_fehlschlaege() {
		$this->assertSame( array( 'complete', 'canceled', 'failed' ), Housekeeping::cleaner_statuses( array( 'complete', 'canceled' ) ) );
		$this->assertSame( array( 'complete', 'failed' ), Housekeeping::cleaner_statuses( array( 'complete', 'failed' ) ) );
		$this->assertContains( 'failed', Housekeeping::cleaner_statuses( null ) );
		$this->assertStringContainsString( "'action_scheduler_default_cleaner_statuses'", (string) file_get_contents( dirname( __DIR__ ) . '/includes/Core/Housekeeping.php' ) );
	}

	public function test_aufraeumen_loescht_alte_fehlschlaege_und_pinterest() {
		$now = strtotime( '2026-12-04 12:00:00 UTC' );
		$db  = new Lw16AufraeumDb();

		$db->rows = array(
			1 => array( 'hook' => 'lw16_postpurchase_mails', 'status' => 'failed', 'date' => '2026-09-01 18:10:20' ),
			2 => array( 'hook' => 'lw16_mail_sync', 'status' => 'failed', 'date' => '2026-11-30 10:00:00' ),
			3 => array( 'hook' => 'pinterest_for_woocommerce_sync', 'status' => 'pending', 'date' => '2026-12-05 10:00:00' ),
			4 => array( 'hook' => 'pinterest_feed', 'status' => 'complete', 'date' => '2026-12-01 10:00:00' ),
			5 => array( 'hook' => 'lw16_erp_daily', 'status' => 'complete', 'date' => '2026-08-01 10:00:00' ),
		);
		$GLOBALS['wpdb'] = $db;

		$this->assertSame( 3, Housekeeping::run( $now ) );
		$this->assertSame( array( 2, 5 ), array_keys( $db->rows ), 'Junge Fehlschläge und Erledigtes bleiben (Erledigtes löscht der Cleaner).' );
		$this->assertStringContainsString( 'DELETE FROM wp_actionscheduler_logs', implode( "\n", $db->sql ) );

		unset( $GLOBALS['wpdb'] );
	}

	public function test_systempruefung_serverlast() {
		$this->assertSame( array(), ServerLoad::check( array( 'legacy' => array(), 'failed' => 500, 'live' => false, 'big_options' => array() ) ) );

		$f = ServerLoad::check(
			array(
				'legacy'      => array(
					'etikett|eg_dhl' => array( 'wait' => 25, 'zeit' => 1 ),
					'slicing|worker' => array( 'wait' => 30, 'zeit' => 1 ),
				),
				'failed'      => 501,
				'live'        => true,
				'big_options' => array(
					array( 'name' => 'jetpack_log', 'size' => 3 * 1048576, 'autoload' => 'yes' ),
					array( 'name' => 'klein', 'size' => 1000, 'autoload' => 'yes' ),
				),
			)
		);

		$this->assertCount( 5, $f );
		foreach ( $f as $row ) {
			$this->assertSame( 'warnung', $row['level'] );
			$this->assertSame( 'Serverlast', $row['area'] );
			$this->assertNotSame( '', $row['fix'] );
		}
		$this->assertStringContainsString( 'eg_dhl', $f[0]['text'] );
		$this->assertStringContainsString( 'wait=25', $f[0]['text'] );
		$this->assertStringContainsString( 'Slicing-Worker fragt', $f[1]['text'] );
		$this->assertStringContainsString( '501', $f[2]['text'] );
		$this->assertStringContainsString( 'Live-Takt', $f[3]['text'] );
		$this->assertStringContainsString( 'jetpack_log', $f[4]['text'] );
		$this->assertStringContainsString( '3,0 MB', $f[4]['text'] );
		$this->assertStringContainsString( 'nicht von Hand löschen', $f[4]['fix'] );
	}
}
