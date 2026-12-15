<?php
/**
 * Versand in Paketen: alle 5 Minuten die nächsten Empfänger einer laufenden Sendung.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * Arbeitet die Warteschlange ab.
 */
class Sender {

	const LOCK = 'lw16_newsletter_lock';

	/**
	 * Ein Paket senden (Zeitplan oder Knopf).
	 *
	 * @return array {gesendet, fehler, offen, meldung}
	 */
	public static function tick() {
		global $wpdb;
		$res = array( 'gesendet' => 0, 'fehler' => 0, 'offen' => 0, 'meldung' => '' );

		if ( get_transient( self::LOCK ) ) {
			$res['meldung'] = __( 'Ein Paket wird gerade gesendet.', 'lindenweg16' );
			return $res;
		}

		$t    = Store::sends_table();
		$send = $wpdb->get_row( "SELECT * FROM {$t} WHERE status = 'laeuft' ORDER BY id LIMIT 1" ); // phpcs:ignore WordPress.DB
		if ( ! $send ) {
			Store::cleanup();
			return $res;
		}

		set_transient( self::LOCK, 1, 4 * MINUTE_IN_SECONDS );

		try {
			$batch  = Rules::clamp_batch( Config::get( 'batch' ) );
			$emails = Store::next_open( $send->id, $batch );
			$subs   = Store::subscribers();
			$m      = null;

			foreach ( $emails as $email ) {
				// Wer sich inzwischen abgemeldet hat, bekommt nichts mehr.
				if ( ! isset( $subs[ strtolower( $email ) ] ) ) {
					Store::mark( $send->id, $email, 'uebersprungen' );
					continue;
				}

				try {
					if ( null === $m ) {
						$m = Mailer::create( true );
					}
					Mailer::send( $m, $email, $send->betreff, Render::html( $send, $email ), Render::unsubscribe_url( $email ) );
					Store::mark( $send->id, $email, 'gesendet' );
					++$res['gesendet'];
				} catch ( \Throwable $e ) {
					Store::mark( $send->id, $email, 'fehler', $e->getMessage() );
					++$res['fehler'];
					$res['meldung'] = $e->getMessage();
					// Ohne SMTP-Zugang ist jeder weitere Versuch sinnlos.
					if ( ! Config::has_smtp() ) {
						break;
					}
				}
			}

			if ( $m ) {
				$m->smtpClose();
			}

			$res['offen'] = Store::recount( $send->id );
		} finally {
			delete_transient( self::LOCK );
		}

		return $res;
	}
}
