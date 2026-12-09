<?php
/**
 * Abruf von Konten, Salden und Umsätzen über FinTS 3.0 (PIN/TAN), nur lesend.
 *
 * Gedacht für Vivid Business („FinTS-Buchhaltungssoftware verbinden“):
 * - Server https://api.prime.vivid.money/fints, BLZ 20220867.
 * - Benutzerkennung = Handynummer mit +49, PIN = eigene FinTS-PIN aus der App.
 * - Jede Anmeldung muss in der Vivid-App freigegeben werden (entkoppeltes
 *   TAN-Verfahren). Darum gibt es keinen stündlichen Abruf, nur den Knopf.
 * - Nach 5 falschen PINs sperrt Vivid den Zugang. Das ERP versucht eine
 *   abgelehnte PIN nie ein zweites Mal und löscht sie sofort.
 *
 * Ablauf (über mehrere Aufrufe des Browsers, weil die Freigabe Zeit braucht):
 * anmelden → Konten → je Konto Umsätze (CAMT, sonst MT940) → je Konto Saldo.
 * Braucht ein Schritt die Freigabe, speichert das ERP den Zwischenstand
 * verschlüsselt (höchstens 10 Minuten) und der Browser fragt alle paar
 * Sekunden nach. Die PIN steht nie im Klartext in Datenbank oder Protokoll.
 *
 * Die Umsätze laufen durch dieselbe Strecke wie ein hochgeladener Auszug
 * (Bank::ingest): Fingerabdruck gegen Doppelte, Ergänzen der Vivid-API-Umsätze
 * um Name, IBAN und Verwendungszweck, Regeln, automatische Zuordnung.
 *
 * Bibliothek: nemiah/php-fints 4.2.0 (MIT), mitgeliefert unter lib/.
 * Reine Regeln sind getestet (tests/ErpFintsTest.php).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Mailbox\MailCrypto;

/**
 * FinTS-Anbindung.
 */
class Fints {

	/**
	 * Option mit Zugangsdaten (PIN verschlüsselt) und Zustand.
	 */
	const OPTION = 'lw16_erp_fints';

	/**
	 * Option mit dem laufenden Abruf (verschlüsselt).
	 */
	const RUN_OPTION = 'lw16_erp_fints_lauf';

	/**
	 * So lange bleibt ein Abruf offen, der auf die Freigabe wartet (Sekunden).
	 */
	const RUN_TTL = 600;

	/**
	 * Vorgaben für Vivid Business.
	 */
	const VIVID_URL = 'https://api.prime.vivid.money/fints';
	const VIVID_BLZ = '20220867';

	/**
	 * Höchstens so viele Tage zurück (ältere Umsätze verlangen bei vielen Banken eine weitere Freigabe).
	 */
	const MAX_DAYS = 90;

	/**
	 * Tage vor dem letzten Abruf, die erneut gelesen werden.
	 */
	const RELOAD_DAYS = 14;

	/* ====================================================================
	 * Reine Regeln
	 * ================================================================== */

	/**
	 * Sieht der Text aus wie eine FinTS-Produkt-ID (Registrierungsnummer der DK)?
	 *
	 * @param string $id Produkt-ID.
	 * @return bool
	 */
	public static function looks_like_product_id( $id ) {
		return (bool) preg_match( '/^[A-Za-z0-9]{10,30}$/', trim( (string) $id ) );
	}

	/**
	 * Server-Adresse prüfen: nur https.
	 *
	 * @param string $url Adresse.
	 * @return bool
	 */
	public static function valid_url( $url ) {
		$url = trim( (string) $url );

		return 0 === stripos( $url, 'https://' ) && false !== filter_var( $url, FILTER_VALIDATE_URL );
	}

	/**
	 * Bankleitzahl: genau 8 Ziffern.
	 *
	 * @param string $blz BLZ.
	 * @return bool
	 */
	public static function valid_blz( $blz ) {
		return (bool) preg_match( '/^\d{8}$/', trim( (string) $blz ) );
	}

	/**
	 * Benutzerkennung säubern (Leerzeichen raus, „0049“ → „+49“).
	 *
	 * @param string $user Kennung.
	 * @return string
	 */
	public static function clean_user( $user ) {
		$user = preg_replace( '/\s+/', '', (string) $user );

		return 0 === strpos( $user, '0049' ) ? '+49' . substr( $user, 4 ) : $user;
	}

	/**
	 * Kennung gekürzt für die Anzeige: „+49…1234“.
	 *
	 * @param string $user Kennung.
	 * @return string
	 */
	public static function user_hint( $user ) {
		$user = (string) $user;

		return strlen( $user ) > 6 ? substr( $user, 0, 3 ) . '…' . substr( $user, -4 ) : $user;
	}

	/**
	 * Produktversion für FinTS (höchstens 5 Zeichen): „0.118.0“ → „0.118“.
	 *
	 * @param string $version Plugin-Version.
	 * @return string
	 */
	public static function product_version( $version ) {
		$parts = explode( '.', (string) $version );
		$short = implode( '.', array_slice( $parts, 0, 2 ) );

		return '' !== $short ? substr( $short, 0, 5 ) : '1.0';
	}

	/**
	 * Zeitraum des Abrufs: ab dem letzten Abruf minus 14 Tage, höchstens 90 Tage zurück.
	 *
	 * @param string $last_sync Letzter Abruf 'Y-m-d H:i:s' oder leer.
	 * @param string $today     Heute 'Y-m-d'.
	 * @return array {from, to} als 'Y-m-d'.
	 */
	public static function date_range( $last_sync, $today ) {
		$earliest = Kit::add_days( $today, -self::MAX_DAYS + 1 );
		$from     = $earliest;

		if ( '' !== (string) $last_sync ) {
			$from = max( $earliest, Kit::add_days( substr( (string) $last_sync, 0, 10 ), -self::RELOAD_DAYS ) );
		}

		return array( 'from' => min( $from, $today ), 'to' => $today );
	}

	/**
	 * TAN-Verfahren wählen: zuerst eines mit Freigabe in der App (entkoppelt).
	 *
	 * @param array $modes Liste {id, name, decoupled}.
	 * @return int|null Kennung.
	 */
	public static function pick_tan_mode( array $modes ) {
		foreach ( $modes as $m ) {
			if ( ! empty( $m['decoupled'] ) ) {
				return (int) $m['id'];
			}
		}

		return $modes ? (int) $modes[0]['id'] : null;
	}

	/**
	 * Umsatz aus MT940 (schon in Felder zerlegt) → Zeile wie aus Bank::parse_camt().
	 *
	 * @param array $t {booked, booking_date, value_date, amount, debit, name, iban, purpose, end_to_end}.
	 * @return array|null Null bei vorgemerkten Umsätzen.
	 */
	public static function mt940_row( array $t ) {
		if ( empty( $t['booked'] ) ) {
			return null;
		}

		$book  = Kit::date( isset( $t['booking_date'] ) ? $t['booking_date'] : '' );
		$value = Kit::date( isset( $t['value_date'] ) ? $t['value_date'] : '' );
		$e2e   = trim( (string) ( isset( $t['end_to_end'] ) ? $t['end_to_end'] : '' ) );

		return array(
			'booking_date'      => '' !== $book ? $book : $value,
			'value_date'        => $value,
			'amount'            => round( ( ! empty( $t['debit'] ) ? -1 : 1 ) * abs( (float) $t['amount'] ), 2 ),
			'currency'          => 'EUR',
			'counterparty'      => trim( (string) ( isset( $t['name'] ) ? $t['name'] : '' ) ),
			'counterparty_iban' => strtoupper( str_replace( ' ', '', (string) ( isset( $t['iban'] ) ? $t['iban'] : '' ) ) ),
			'purpose'           => trim( preg_replace( '/\s+/', ' ', (string) ( isset( $t['purpose'] ) ? $t['purpose'] : '' ) ) ),
			'end_to_end'        => 'NOTPROVIDED' === strtoupper( $e2e ) ? '' : $e2e,
		);
	}

	/**
	 * Ist ein CAMT-Dokument lesbar, aber ohne Buchungen? (Dann ist „keine Umsätze“ kein Fehler.)
	 *
	 * @param string $xml CAMT.
	 * @return bool
	 */
	public static function camt_is_empty( $xml ) {
		$xml = (string) $xml;

		return class_exists( 'DOMDocument' ) && false === stripos( $xml, '<Ntry' ) && (bool) preg_match( '/<(\w+:)?(BkToCstmrStmt|BkToCstmrAcctRpt|BkToCstmrDbtCdtNtfctn)\b/', $xml );
	}

	/**
	 * Verständlicher Text zu Rückmeldungen der Bank.
	 *
	 * @param array $codes Rückmeldungscodes (int).
	 * @param array $texts Texte der Bank.
	 * @return string
	 */
	public static function error_text( array $codes, array $texts ) {
		$codes = array_map( 'intval', $codes );

		// Codes laut FinTS-Spezifikation (wie Fhp\Segment\HIRMS\Rueckmeldungscode).
		if ( array_intersect( $codes, array( 3931, 3938, 9930, 9931, 9933 ) ) ) {
			return __( 'Der FinTS-Zugang ist gesperrt. Die PIN ist gelöscht. Lösche in der Vivid-App die PIN, erstelle eine neue und trage sie hier ein.', 'lindenweg16' );
		}
		if ( in_array( 9942, $codes, true ) ) {
			return __( 'Vivid hat Kennung oder PIN abgelehnt. Die PIN ist gelöscht. Prüfe die Handynummer (+49…) und trage die PIN neu ein. Nach 5 Fehlversuchen sperrt Vivid den Zugang.', 'lindenweg16' );
		}
		if ( preg_grep( '/produkt|registr/i', $texts ) ) {
			return __( 'Die Bank lehnt die Produkt-ID ab. Prüfe die Produkt-ID aus der Registrierung bei der Deutschen Kreditwirtschaft.', 'lindenweg16' );
		}

		$texts = array_values( array_filter( array_map( 'trim', array_map( 'strval', $texts ) ) ) );

		/* translators: %s: Text der Bank. */
		return $texts ? sprintf( __( 'Die Bank meldet: %s', 'lindenweg16' ), Kit::cut( implode( ' · ', $texts ), 300 ) ) : __( 'Die Bank hat den Abruf abgelehnt.', 'lindenweg16' );
	}

	/* ====================================================================
	 * Zustand
	 * ================================================================== */

	/**
	 * Zugangsdaten und Zustand.
	 *
	 * @return array
	 */
	public static function state() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();

		return array_merge(
			array(
				'url'           => self::VIVID_URL,
				'blz'           => self::VIVID_BLZ,
				'user'          => '',
				'pin'           => '',
				'save_pin'      => 1,
				'product_id'    => '',
				'tan_mode'      => 0,
				'cache'         => '',
				'last_sync'     => '',
				'synced'        => array(),
				'holder'        => '',
				'last_error'    => '',
				'last_error_at' => '',
			),
			$s
		);
	}

	/**
	 * Zustand ändern.
	 *
	 * @param array $change Änderungen.
	 */
	public static function update_state( array $change ) {
		update_option( self::OPTION, array_merge( self::state(), $change ), false );
	}

	/**
	 * Gespeicherte PIN (entschlüsselt) oder leer.
	 *
	 * @return string
	 */
	public static function stored_pin() {
		$s = self::state();

		if ( '' === $s['pin'] ) {
			return '';
		}
		$plain = MailCrypto::decrypt( $s['pin'] );

		return null === $plain ? '' : $plain;
	}

	/**
	 * Sind Server, BLZ, Kennung und Produkt-ID eingetragen?
	 *
	 * @return bool
	 */
	public static function configured() {
		$s = self::state();

		return '' !== $s['user'] && '' !== $s['product_id'] && self::valid_url( $s['url'] ) && self::valid_blz( $s['blz'] );
	}

	/**
	 * Fehlt etwas auf dem Server?
	 *
	 * @return string Leer, wenn alles da ist.
	 */
	public static function missing_requirement() {
		if ( PHP_VERSION_ID < 80000 ) {
			return __( 'FinTS braucht PHP 8.0 oder neuer.', 'lindenweg16' );
		}
		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'mb_detect_encoding' ) || ! class_exists( 'DOMDocument' ) ) {
			return __( 'Auf dem Server fehlen PHP-Erweiterungen (curl, mbstring oder dom).', 'lindenweg16' );
		}
		if ( ! MailCrypto::available() ) {
			return __( 'Auf dem Server fehlt libsodium. Ohne Verschlüsselung speichert das ERP keine Bankdaten.', 'lindenweg16' );
		}
		if ( ! file_exists( LW16_PLUGIN_DIR . 'lib/php-fints/src/FinTs.php' ) ) {
			return __( 'Die FinTS-Bibliothek fehlt im Plugin-Ordner (lib/php-fints).', 'lindenweg16' );
		}

		return '';
	}

	/**
	 * Bibliothek laden (nur bei Bedarf).
	 *
	 * @return bool
	 */
	public static function load_library() {
		static $done = false;

		if ( $done ) {
			return true;
		}
		if ( '' !== self::missing_requirement() ) {
			return false;
		}

		spl_autoload_register(
			function ( $class ) {
				$map = array(
					'Fhp\\'      => LW16_PLUGIN_DIR . 'lib/php-fints/src/',
					'Psr\\Log\\' => LW16_PLUGIN_DIR . 'lib/psr-log/src/',
				);
				foreach ( $map as $prefix => $dir ) {
					if ( 0 === strncmp( $prefix, $class, strlen( $prefix ) ) ) {
						$file = $dir . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
						if ( file_exists( $file ) ) {
							require $file;
						}
						return;
					}
				}
			}
		);
		$done = true;

		return true;
	}

	/* ====================================================================
	 * Laufender Abruf
	 * ================================================================== */

	/**
	 * Laufender Abruf (entschlüsselt) oder null.
	 *
	 * @return array|null
	 */
	public static function run() {
		$stored = (string) get_option( self::RUN_OPTION, '' );
		if ( '' === $stored ) {
			return null;
		}

		$plain = MailCrypto::decrypt( $stored );
		$run   = null === $plain ? null : json_decode( $plain, true );

		if ( ! is_array( $run ) || empty( $run['started'] ) || time() - (int) $run['started'] > self::RUN_TTL ) {
			delete_option( self::RUN_OPTION );
			return null;
		}

		return $run;
	}

	/**
	 * Abruf speichern (verschlüsselt).
	 *
	 * @param array $run Abruf.
	 */
	protected static function save_run( array $run ) {
		update_option( self::RUN_OPTION, MailCrypto::encrypt( wp_json_encode( $run ) ), false );
	}

	/**
	 * Abruf beenden.
	 */
	public static function clear_run() {
		delete_option( self::RUN_OPTION );
	}

	/**
	 * Abruf oder Überweisung starten.
	 *
	 * @param string $pin         PIN für diesen Vorgang (wenn keine gespeichert ist).
	 * @param int    $transfer_id Überweisung (0 = Kontoabruf).
	 * @return array {status: warten|bestaetigen|fertig|fehler, message, poll_after, manual, vop}
	 */
	public static function start( $pin = '', $transfer_id = 0 ) {
		$missing = self::missing_requirement();
		if ( '' !== $missing ) {
			return self::failed( $missing, false );
		}
		if ( ! self::configured() ) {
			return self::failed( __( 'Bitte zuerst Handynummer und Produkt-ID eintragen.', 'lindenweg16' ), false );
		}
		if ( self::run() ) {
			// Den offenen Vorgang nicht anfassen: er kann eine Überweisung bei der Bank sein.
			return array( 'status' => 'fehler', 'message' => __( 'Ein anderer FinTS-Vorgang wartet noch auf die Freigabe. Bitte erst beenden oder abbrechen.', 'lindenweg16' ), 'poll_after' => 0, 'manual' => false );
		}

		$pin = '' !== (string) $pin ? (string) $pin : self::stored_pin();
		if ( '' === $pin ) {
			return self::failed( __( 'Bitte die FinTS-PIN eingeben.', 'lindenweg16' ), false );
		}

		if ( $transfer_id ) {
			$t = Transfers::get( $transfer_id );
			if ( ! $t || ! in_array( $t['status'], array( 'entwurf', 'fehler' ), true ) ) {
				return self::failed( __( 'Diese Überweisung kann nicht (noch einmal) gesendet werden.', 'lindenweg16' ), false );
			}
		}

		$run = array(
			'started'     => time(),
			'user_id'     => get_current_user_id(),
			'pin'         => MailCrypto::encrypt( $pin ),
			'kind'        => $transfer_id ? 'ueberweisung' : 'abruf',
			'transfer_id' => (int) $transfer_id,
			'step'        => 'login',
			'index'       => 0,
			'fints'       => '',
			'action'      => '',
			'accounts'    => array(),
			'range'       => array(),
			'synced'      => array(),
			'new'         => 0,
			'merged'      => 0,
			'skipped'     => 0,
			'notes'       => array(),
		);

		return self::drive( $run, 'start' );
	}

	/**
	 * Nachfragen, ob die Freigabe da ist, und weitermachen.
	 *
	 * @return array Wie start().
	 */
	public static function poll() {
		$run = self::run();
		if ( ! $run ) {
			return array( 'status' => 'fehler', 'message' => __( 'Kein Vorgang offen. Die Freigabe ist nach 10 Minuten abgelaufen. Bitte neu starten.', 'lindenweg16' ), 'poll_after' => 0, 'manual' => false );
		}

		return self::drive( $run, 'poll' );
	}

	/**
	 * Überweisung trotz Ergebnis der Empfängerprüfung senden.
	 *
	 * @return array Wie start().
	 */
	public static function confirm_payee() {
		$run = self::run();
		if ( ! $run || 'ueberweisung' !== $run['kind'] ) {
			return array( 'status' => 'fehler', 'message' => __( 'Keine Überweisung offen.', 'lindenweg16' ), 'poll_after' => 0, 'manual' => false );
		}

		return self::drive( $run, 'vop_ok' );
	}

	/**
	 * Offenen Vorgang abbrechen.
	 *
	 * @return string Hinweis.
	 */
	public static function cancel() {
		$run = self::run();
		self::clear_run();

		if ( $run && 'ueberweisung' === $run['kind'] && $run['transfer_id'] ) {
			if ( 'senden' === $run['step'] && 'tan' === ( isset( $run['waiting'] ) ? $run['waiting'] : '' ) ) {
				// Vielleicht schon in der App freigegeben: nicht als „nicht gesendet“ werten.
				Transfers::mark( $run['transfer_id'], 'unklar', __( 'Abgebrochen, während die Freigabe offen war. Prüfe in der App, ob die Überweisung ausgeführt wurde.', 'lindenweg16' ) );
				return __( 'Abgebrochen. Prüfe in der Vivid-App, ob die Überweisung schon freigegeben wurde.', 'lindenweg16' );
			}
			Transfers::mark( $run['transfer_id'], 'entwurf', '' );
		}

		return __( 'Abgebrochen.', 'lindenweg16' );
	}

	/**
	 * Fehler festhalten und Vorgang beenden.
	 *
	 * @param string $msg     Text.
	 * @param bool   $persist Als letzten Fehler speichern.
	 * @param array  $run     Vorgang (für die Überweisung).
	 * @param string $status  Zustand der Überweisung: fehler oder unklar.
	 * @return array
	 */
	protected static function failed( $msg, $persist = true, array $run = array(), $status = 'fehler' ) {
		self::clear_run();
		if ( $persist ) {
			self::update_state( array( 'last_error' => $msg, 'last_error_at' => current_time( 'mysql', true ) ) );
			\Lindenweg16\Core\Log::error( 'bank', 'FinTS: ' . $msg );
		}
		if ( ! empty( $run['transfer_id'] ) ) {
			// Erst ab dem Senden kann die Bank die Überweisung schon haben.
			$status = 'senden' === $run['step'] ? $status : 'fehler';
			Transfers::mark( $run['transfer_id'], $status, $msg );
			if ( 'unklar' === $status ) {
				$msg .= ' ' . __( 'Ob die Überweisung angekommen ist, ist unklar. Prüfe sie in der Vivid-App, bevor du sie noch einmal sendest.', 'lindenweg16' );
			}
		}

		return array( 'status' => 'fehler', 'message' => $msg, 'poll_after' => 0, 'manual' => false );
	}

	/**
	 * Ablauf vorantreiben, bis die Bank etwas von dir braucht oder alles fertig ist.
	 *
	 * @param array  $run  Vorgang.
	 * @param string $mode start, poll oder vop_ok.
	 * @return array
	 */
	protected static function drive( array $run, $mode ) {
		if ( ! self::load_library() ) {
			return self::failed( self::missing_requirement(), false );
		}

		$lock = 'lw16_erp_fints_busy';
		if ( get_transient( $lock ) ) {
			return array( 'status' => 'warten', 'message' => __( 'Der Vorgang läuft gerade.', 'lindenweg16' ), 'poll_after' => 3, 'manual' => false );
		}
		set_transient( $lock, 1, 2 * MINUTE_IN_SECONDS );

		$s   = self::state();
		$pin = MailCrypto::decrypt( (string) $run['pin'] );

		try {
			$options                 = new \Fhp\Options\FinTsOptions();
			$options->url            = $s['url'];
			$options->bankCode       = $s['blz'];
			$options->productName    = $s['product_id'];
			$options->productVersion = self::product_version( defined( 'LW16_VERSION' ) ? LW16_VERSION : '1.0' );
			$credentials             = \Fhp\Options\Credentials::create( $s['user'], (string) $pin );
			$pin                     = null;

			// Zwischenstand des laufenden Vorgangs, sonst der Stand vom letzten Mal (spart Rundreisen, Kundensystem-ID).
			$persisted = '' !== $run['fints'] ? (string) base64_decode( $run['fints'] ) : ( '' !== $s['cache'] ? (string) base64_decode( (string) MailCrypto::decrypt( $s['cache'] ) ) : '' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$fints     = \Fhp\FinTs::new( $options, $credentials, '' !== $persisted ? $persisted : null );
			$fints->setTimeouts( 15, 45 );

			if ( 'start' === $mode ) {
				self::choose_tan_mode( $fints );
			}

			if ( 'start' !== $mode && '' !== $run['action'] ) {
				// Selbst verschlüsselt (libsodium, mit Prüfsumme): kann nicht von außen untergeschoben werden.
				$action = unserialize( base64_decode( $run['action'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				if ( ! $action instanceof \Fhp\BaseAction ) {
					throw new \RuntimeException( 'Zwischenstand unlesbar.' );
				}

				if ( $action->needsVopConfirmation() ) {
					if ( 'vop_ok' !== $mode ) {
						return self::pending( $fints, $action, $run, $lock );
					}
					Transfers::mark( $run['transfer_id'], 'wird_gesendet', __( 'Empfängerprüfung bestätigt.', 'lindenweg16' ) );
					$fints->confirmVop( $action );
				} elseif ( $action->needsPollingWait() ) {
					$fints->pollAction( $action );
				} elseif ( $action->needsTan() && ! $fints->checkDecoupledSubmission( $action ) ) {
					return self::pending( $fints, $action, $run, $lock );
				}

				$wait = self::pending( $fints, $action, $run, $lock );
				if ( $wait ) {
					return $wait;
				}
				self::finish_step( $action, $run );
			}

			while ( 'fertig' !== $run['step'] ) {
				$action = self::next_action( $fints, $run );
				if ( null === $action ) {
					continue; // Schritt übersprungen (z. B. Saldo nicht angeboten).
				}
				$wait = self::pending( $fints, $action, $run, $lock );
				if ( $wait ) {
					return $wait;
				}
				self::finish_step( $action, $run );
			}

			$fints->close();
			$change = array(
				'cache'      => MailCrypto::encrypt( base64_encode( $fints->persist() ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				'last_error' => '',
			);
			if ( 'abruf' === $run['kind'] ) {
				$change['last_sync'] = current_time( 'mysql', true );
				$change['synced']    = array_merge( (array) $s['synced'], $run['synced'] );
			}
			self::update_state( $change );
			self::clear_run();
			delete_transient( $lock );

			if ( 'ueberweisung' === $run['kind'] ) {
				$t = Transfers::get( $run['transfer_id'] );
				/* translators: 1: Betrag, 2: Empfänger. */
				return array( 'status' => 'fertig', 'message' => sprintf( __( 'Überweisung über %1$s € an %2$s ist bei der Bank. Sie erscheint mit dem nächsten Abruf im Bankabgleich.', 'lindenweg16' ), number_format( (float) $t['amount'], 2, ',', '.' ), $t['payee_name'] ), 'poll_after' => 0, 'manual' => false );
			}

			/* translators: 1: Konten, 2: neu, 3: ergänzt, 4: schon da. */
			$msg = sprintf( __( 'FinTS-Abruf fertig: %1$d Konto/Konten, %2$d neue Umsätze, %3$d Vivid-Umsätze ergänzt, %4$d waren schon da.', 'lindenweg16' ), count( $run['accounts'] ), $run['new'], $run['merged'], $run['skipped'] );
			if ( $run['notes'] ) {
				$msg .= ' ' . implode( ' ', array_unique( $run['notes'] ) );
			}
			\Lindenweg16\Core\AuditLog::record( 'erp_bank_fints_abruf', 'settings', 0, array( 'konten' => count( $run['accounts'] ), 'neu' => $run['new'], 'ergaenzt' => $run['merged'] ) );

			return array( 'status' => 'fertig', 'message' => $msg, 'poll_after' => 0, 'manual' => false );
		} catch ( \Fhp\Protocol\ServerException $e ) {
			delete_transient( $lock );
			$codes = array();
			$texts = array();
			foreach ( (array) $e->getErrors() as $r ) {
				$codes[] = (int) $r->rueckmeldungscode;
				$texts[] = (string) $r->rueckmeldungstext;
			}
			if ( $e->indicatesBadLoginData() || $e->indicatesLocked() ) {
				// Nie mit derselben PIN erneut versuchen: Vivid sperrt nach 5 Fehlversuchen.
				self::update_state( array( 'pin' => '', 'cache' => '' ) );
				$codes[] = $e->indicatesLocked() ? 9933 : 9942;
			}
			// Die Bank hat ausdrücklich abgelehnt: die Überweisung ist nicht ausgeführt.
			return self::failed( self::error_text( $codes, $texts ), true, $run, 'fehler' );
		} catch ( \DomainException $e ) {
			// Eigene Prüfung vor dem Senden: es ist kein Geld geflossen.
			delete_transient( $lock );
			$run['step'] = 'senden' === $run['step'] ? 'konten' : $run['step'];
			return self::failed( $e->getMessage(), true, $run, 'fehler' );
		} catch ( \Fhp\UnsupportedException $e ) {
			// Vor dem Senden erkannt: die Bank bietet den Auftrag nicht an.
			delete_transient( $lock );
			$run['step'] = 'senden' === $run['step'] ? 'konten' : $run['step'];
			return self::failed( __( 'Die Bank bietet diesen Auftrag über FinTS nicht an.', 'lindenweg16' ), true, $run, 'fehler' );
		} catch ( \Fhp\CurlException $e ) {
			delete_transient( $lock );
			return self::failed( __( 'Der FinTS-Server der Bank ist nicht erreichbar. Bitte später erneut versuchen.', 'lindenweg16' ), true, $run, 'unklar' );
		} catch ( \Throwable $e ) {
			delete_transient( $lock );
			// Nur die Art des Fehlers, nie den Text (er kann Kontodaten enthalten).
			/* translators: %s: Art des Fehlers. */
			return self::failed( sprintf( __( 'Der FinTS-Vorgang ist fehlgeschlagen (%s). Bitte erneut versuchen.', 'lindenweg16' ), get_class( $e ) ), true, $run, 'unklar' );
		}
	}

	/**
	 * Braucht die Aktion noch etwas (Freigabe, Warten, Empfängerprüfung)? Dann Zwischenstand sichern.
	 *
	 * @param \Fhp\FinTs      $fints  Verbindung.
	 * @param \Fhp\BaseAction $action Aktion.
	 * @param array           $run    Vorgang.
	 * @param string          $lock   Sperre.
	 * @return array|null Null, wenn die Aktion fertig ist.
	 */
	protected static function pending( $fints, $action, array $run, $lock ) {
		if ( $action->needsTan() ) {
			return self::wait( $fints, $action, $run, $lock );
		}
		if ( $action->needsPollingWait() ) {
			$info = $action->getPollingInfo();
			$run['waiting'] = 'bank';
			self::save_state( $fints, $action, $run, $lock );
			return array(
				'status'     => 'warten',
				'message'    => $info && $info->getInformationForUser() ? Kit::cut( wp_strip_all_tags( (string) $info->getInformationForUser() ), 300 ) : __( 'Die Bank prüft den Empfänger.', 'lindenweg16' ),
				'poll_after' => $info && $info->getNextAttemptInSeconds() ? max( 1, min( 10, (int) $info->getNextAttemptInSeconds() ) ) : 2,
				'manual'     => false,
			);
		}
		if ( $action->needsVopConfirmation() ) {
			$req = $action->getVopConfirmationRequest();
			$vop = SepaTransfer::vop_text( (string) $req->getVerificationResult(), (string) $req->getDifferingPayeeName(), (string) $req->getVerificationNotApplicableReason() );
			$run['waiting'] = 'vop';
			Transfers::mark( $run['transfer_id'], 'pruefung', $vop['text'], (string) $req->getVerificationResult() );
			self::save_state( $fints, $action, $run, $lock );
			$info = $req->getInformationForUser() ? Kit::cut( wp_strip_all_tags( (string) $req->getInformationForUser() ), 300 ) : '';
			return array(
				'status'     => 'bestaetigen',
				'message'    => $vop['text'],
				'info'       => $info,
				'level'      => $vop['level'],
				'poll_after' => 0,
				'manual'     => false,
			);
		}

		return null;
	}

	/**
	 * Zwischenstand verschlüsselt sichern und Sperre lösen.
	 *
	 * @param \Fhp\FinTs      $fints  Verbindung.
	 * @param \Fhp\BaseAction $action Aktion.
	 * @param array           $run    Vorgang.
	 * @param string          $lock   Sperre.
	 */
	protected static function save_state( $fints, $action, array $run, $lock ) {
		$run['action'] = base64_encode( serialize( $action ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$run['fints']  = base64_encode( $fints->persist() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- nicht immer UTF-8.
		self::save_run( $run );
		delete_transient( $lock );
	}

	/**
	 * TAN-Verfahren einmal festlegen (zuerst Freigabe in der App).
	 *
	 * @param \Fhp\FinTs $fints Verbindung.
	 */
	protected static function choose_tan_mode( $fints ) {
		$s     = self::state();
		$modes = $fints->getTanModes();

		if ( (int) $s['tan_mode'] && isset( $modes[ (int) $s['tan_mode'] ] ) ) {
			$fints->selectTanMode( (int) $s['tan_mode'] );
			return;
		}

		$list = array();
		foreach ( $modes as $id => $m ) {
			$list[] = array( 'id' => (int) $id, 'name' => $m->getName(), 'decoupled' => $m->isDecoupled() );
		}
		$pick = self::pick_tan_mode( $list );

		if ( null === $pick ) {
			$fints->selectTanMode( new \Fhp\Model\NoPsd2TanMode() );
			return;
		}

		$medium = null;
		if ( $modes[ $pick ]->needsTanMedium() ) {
			$media  = $fints->getTanMedia( $pick );
			$medium = $media ? $media[0]->getName() : null;
		}
		$fints->selectTanMode( $pick, $medium );
		self::update_state( array( 'tan_mode' => $pick ) );
	}

	/**
	 * Nächste Aktion ausführen.
	 *
	 * @param \Fhp\FinTs $fints Verbindung.
	 * @param array      $run   Abruf (wird weitergeschaltet, wenn ein Schritt entfällt).
	 * @return \Fhp\BaseAction|null
	 */
	protected static function next_action( $fints, array &$run ) {
		switch ( $run['step'] ) {
			case 'login':
				return $fints->login();

			case 'konten':
				$a = \Fhp\Action\GetSEPAAccounts::create();
				$fints->execute( $a );
				return $a;

			case 'senden':
				return self::send_action( $fints, $run );

			case 'umsatz':
			case 'saldo':
				if ( $run['index'] >= count( $run['accounts'] ) ) {
					$run['step']  = 'umsatz' === $run['step'] ? 'saldo' : 'fertig';
					$run['index'] = 0;
					return null;
				}
				$acc = self::account_model( $run['accounts'][ $run['index'] ] );

				if ( 'saldo' === $run['step'] ) {
					try {
						$a = \Fhp\Action\GetBalance::create( $acc );
						$fints->execute( $a );
						return $a;
					} catch ( \Fhp\UnsupportedException | \Fhp\Protocol\UnexpectedResponseException $e ) {
						++$run['index'];
						return null;
					}
				}

				// Zeitraum je Konto: ein neues Konto bekommt die ersten 90 Tage.
				$synced       = (array) self::state()['synced'];
				$iban         = strtoupper( $run['accounts'][ $run['index'] ]['iban'] );
				$run['range'] = self::date_range( isset( $synced[ $iban ] ) ? (string) $synced[ $iban ] : '', current_time( 'Y-m-d' ) );
				$from         = new \DateTime( $run['range']['from'] );
				$to           = new \DateTime( $run['range']['to'] );
				try {
					$a = \Fhp\Action\GetStatementOfAccountXML::create( $acc, $from, $to );
					$fints->execute( $a );
				} catch ( \Fhp\UnsupportedException | \Fhp\Protocol\UnexpectedResponseException $e ) {
					$a = \Fhp\Action\GetStatementOfAccount::create( $acc, $from, $to );
					$fints->execute( $a );
				}
				return $a;
		}

		$run['step'] = 'fertig';
		return null;
	}

	/**
	 * Ergebnis einer fertigen Aktion verarbeiten und weiterschalten.
	 *
	 * @param \Fhp\BaseAction $action Aktion.
	 * @param array           $run    Abruf.
	 */
	protected static function finish_step( $action, array &$run ) {
		if ( $action instanceof \Fhp\Protocol\DialogInitialization ) {
			$run['step'] = 'konten';
			return;
		}

		if ( $action instanceof \Fhp\Action\GetSEPAAccounts ) {
			foreach ( $action->getAccounts() as $a ) {
				if ( '' === (string) $a->getIban() ) {
					continue;
				}
				$run['accounts'][] = array(
					'iban'    => (string) $a->getIban(),
					'bic'     => (string) $a->getBic(),
					'number'  => (string) $a->getAccountNumber(),
					'sub'     => (string) $a->getSubAccount(),
					'blz'     => (string) $a->getBlz(),
					'name'    => (string) $a->getName(),
					'product' => (string) $a->getProductName(),
				);
			}
			foreach ( $run['accounts'] as $acc ) {
				self::account_id( $acc );
			}
			$run['step']  = 'ueberweisung' === $run['kind'] ? 'senden' : 'umsatz';
			$run['index'] = 0;
			return;
		}

		if ( $action instanceof \Fhp\Action\SendSEPATransfer ) {
			$action->ensureDone();
			Transfers::mark( $run['transfer_id'], 'gesendet', '' );
			$run['step'] = 'fertig';
			return;
		}

		$acc = $run['accounts'][ $run['index'] ];

		if ( $action instanceof \Fhp\Action\GetBalance ) {
			foreach ( (array) $action->getBalances() as $hisal ) {
				$sdo = $hisal->getGebuchterSaldo();
				self::set_balance( $acc, $sdo->getAmount(), $sdo->getTimestamp()->format( 'Y-m-d H:i:s' ) );
				break;
			}
			++$run['index'];
			return;
		}

		$parsed = array(
			'iban'            => strtoupper( $acc['iban'] ),
			'closing_balance' => null,
			'closing_date'    => '',
			'rows'            => array(),
		);
		$format = 'camt';

		if ( $action instanceof \Fhp\Action\GetStatementOfAccountXML ) {
			foreach ( $action->getBookedXML() as $xml ) {
				$p = \Lindenweg16\Erp\Pages\Bank::parse_camt( $xml );
				if ( '' !== $p['error'] && ! $p['rows'] && ! self::camt_is_empty( $xml ) ) {
					// Nicht lesbar: Abruf abbrechen, damit der Zeitraum beim nächsten Mal wieder gelesen wird.
					throw new \RuntimeException( 'CAMT unlesbar' );
				}
				$parsed['rows'] = array_merge( $parsed['rows'], $p['rows'] );
				if ( null !== $p['closing_balance'] && $p['closing_date'] >= $parsed['closing_date'] ) {
					$parsed['closing_balance'] = $p['closing_balance'];
					$parsed['closing_date']    = $p['closing_date'];
				}
			}
		} elseif ( $action instanceof \Fhp\Action\GetStatementOfAccount ) {
			$format = 'mt940';
			foreach ( $action->getStatement()->getStatements() as $st ) {
				foreach ( $st->getTransactions() as $t ) {
					$row = self::mt940_row(
						array(
							'booked'       => $t->getBooked(),
							'booking_date' => $t->getBookingDate() ? $t->getBookingDate()->format( 'Y-m-d' ) : '',
							'value_date'   => $t->getValutaDate() ? $t->getValutaDate()->format( 'Y-m-d' ) : '',
							'amount'       => $t->getAmount(),
							'debit'        => \Fhp\Model\StatementOfAccount\Transaction::CD_DEBIT === $t->getCreditDebit(),
							'name'         => $t->getName(),
							'iban'         => $t->getAccountNumber(),
							'purpose'      => $t->getMainDescription(),
							'end_to_end'   => $t->getEndToEndID(),
						)
					);
					if ( $row ) {
						$parsed['rows'][] = $row;
					}
				}
			}
		}

		/* translators: 1: IBAN-Ende, 2: von, 3: bis. */
		$name = sprintf( __( 'FinTS …%1$s %2$s bis %3$s', 'lindenweg16' ), substr( $acc['iban'], -4 ), $run['range']['from'], $run['range']['to'] );
		$res  = \Lindenweg16\Erp\Pages\Bank::ingest( $parsed, $name, $format, 'fints' );
		if ( $res['ok'] ) {
			$run['synced'][ strtoupper( $acc['iban'] ) ] = current_time( 'mysql', true );
			$run['new']     += (int) $res['new'];
			$run['merged']  += (int) $res['merged'];
			$run['skipped'] += (int) $res['skipped'];
		} else {
			$run['notes'][] = $res['message'];
		}
		++$run['index'];
	}

	/**
	 * Auf Freigabe warten: Zwischenstand sichern.
	 *
	 * @param \Fhp\FinTs      $fints  Verbindung.
	 * @param \Fhp\BaseAction $action Aktion.
	 * @param array           $run    Abruf.
	 * @param string          $lock   Sperre.
	 * @return array
	 */
	protected static function wait( $fints, $action, array $run, $lock ) {
		$mode = $fints->getSelectedTanMode();

		if ( $mode && ! $mode->isDecoupled() ) {
			delete_transient( $lock );
			return self::failed( __( 'Die Bank verlangt eine TAN zum Eintippen. Das ERP kann nur Freigaben in der App.', 'lindenweg16' ), true, $run, 'fehler' );
		}

		$run['waiting'] = 'tan';
		self::save_state( $fints, $action, $run, $lock );

		$req       = $action->getTanRequest();
		$challenge = $req && null !== $req->getChallenge() ? trim( wp_strip_all_tags( (string) $req->getChallenge() ) ) : '';
		$delay     = $mode ? max( 2, min( 10, (int) $mode->getPeriodicDecoupledCheckDelaySeconds() ) ) : 3;

		return array(
			'status'     => 'warten',
			'message'    => '' !== $challenge ? Kit::cut( $challenge, 300 ) : __( 'Bitte in der Vivid-App freigeben.', 'lindenweg16' ),
			'poll_after' => $delay,
			'manual'     => $mode ? ! $mode->allowsAutomatedPolling() : false,
		);
	}

	/**
	 * Überweisung an die Bank geben (pain.001 im Format, das die Bank kann).
	 *
	 * @param \Fhp\FinTs $fints Verbindung.
	 * @param array      $run   Vorgang.
	 * @return \Fhp\Action\SendSEPATransfer
	 */
	protected static function send_action( $fints, array &$run ) {
		$t = Transfers::get( $run['transfer_id'] );
		if ( ! $t || ! in_array( $t['status'], array( 'entwurf', 'fehler' ), true ) ) {
			$run['transfer_id'] = 0; // Zustand der Überweisung nicht anfassen.
			throw new \DomainException( __( 'Diese Überweisung kann nicht (noch einmal) gesendet werden.', 'lindenweg16' ) );
		}

		if ( 'affiliate' === $t['source'] ) {
			// Guthaben erneut prüfen: ein anderer Entwurf kann es inzwischen verbraucht haben.
			$guthaben = Transfers::affiliate_balance( (int) $t['source_id'] );
			$rule     = null === $guthaben ? array( 'errors' => array( __( 'Diesen Affiliate gibt es nicht (mehr).', 'lindenweg16' ) ) ) : \Lindenweg16\Modules\Affiliate\Rules::check_payout( (float) $t['amount'], $guthaben );
			if ( $rule['errors'] ) {
				$run['step'] = 'konten';
				throw new \DomainException( implode( ' ', $rule['errors'] ) );
			}
		}

		$acc = null;
		foreach ( $run['accounts'] as $a ) {
			if ( '' === $t['account_iban'] || strtoupper( $a['iban'] ) === $t['account_iban'] ) {
				$acc = $a;
				break;
			}
		}
		if ( ! $acc ) {
			// Kein Geld bewegt: sauber als Fehler, nicht als „unklar“.
			$run['step'] = 'konten';
			throw new \DomainException( __( 'Das Konto, von dem überwiesen werden soll, kennt die Bank unter diesem Zugang nicht.', 'lindenweg16' ) );
		}

		$hispas = $fints->getBpd()->requireLatestSupportedParameters( 'HISPAS' );
		$schema = SepaTransfer::pick_schema( (array) $hispas->getParameter()->getUnterstuetzteSEPADatenformate() );
		if ( '' === $schema ) {
			$run['step'] = 'konten';
			throw new \DomainException( __( 'Die Bank nennt kein SEPA-Format, das das ERP schreiben kann (pain.001.001.09 oder .03).', 'lindenweg16' ) );
		}

		$holder = (string) self::state()['holder'];
		$holder = '' !== $holder ? $holder : (string) get_option( 'blogname', 'Lindenweg16' );
		$debtor = array(
			'name' => SepaTransfer::sepa_text( $holder, 70 ),
			'iban' => strtoupper( $acc['iban'] ),
			'bic'  => strtoupper( (string) $acc['bic'] ),
		);
		$xml    = SepaTransfer::pain_xml( $schema, $debtor, $t, 'LW16-UEB-' . (int) $t['id'] . '-' . time(), current_time( 'Y-m-d\TH:i:s' ) );

		Transfers::mark( $t['id'], 'wird_gesendet', '', '', strtoupper( $acc['iban'] ) );
		$a = \Fhp\Action\SendSEPATransfer::create( self::account_model( $acc ), $xml );
		$fints->execute( $a );

		return $a;
	}

	/**
	 * Kontomodell der Bibliothek aus gespeicherten Feldern.
	 *
	 * @param array $a Felder.
	 * @return \Fhp\Model\SEPAAccount
	 */
	protected static function account_model( array $a ) {
		$m = new \Fhp\Model\SEPAAccount();
		$m->setIban( $a['iban'] );
		$m->setBic( '' !== $a['bic'] ? $a['bic'] : null );
		$m->setAccountNumber( '' !== $a['number'] ? $a['number'] : null );
		$m->setSubAccount( '' !== $a['sub'] ? $a['sub'] : null );
		$m->setBlz( '' !== $a['blz'] ? $a['blz'] : null );

		return $m;
	}

	/**
	 * Konto im ERP zur IBAN (legt ein FinTS-Konto an, wenn es keins gibt).
	 *
	 * @param array $a Felder.
	 * @return int
	 */
	protected static function account_id( array $a ) {
		global $wpdb;

		$t    = Kit::table( 'bank_accounts' );
		$iban = strtoupper( str_replace( ' ', '', $a['iban'] ) );
		$id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE iban = %s ORDER BY provider = 'vivid' DESC, id ASC LIMIT 1", $iban ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		if ( ! $id ) {
			$name = '' !== $a['name'] ? $a['name'] : ( '' !== $a['product'] ? $a['product'] : __( 'Konto', 'lindenweg16' ) . ' ' . substr( $iban, -4 ) );
			$wpdb->insert( $t, array( 'provider' => 'fints', 'name' => Kit::cut( $name, 250 ), 'iban' => $iban, 'bic' => substr( $a['bic'], 0, 20 ), 'created_at' => current_time( 'mysql', true ) ) );
			$id = (int) $wpdb->insert_id;
		}

		return $id;
	}

	/**
	 * Saldo am Konto setzen (nicht bei Konten der Vivid-API, die haben den Live-Saldo).
	 *
	 * @param array  $a      Felder.
	 * @param float  $amount Saldo.
	 * @param string $at     Zeitpunkt (Ortszeit der Bank).
	 */
	protected static function set_balance( array $a, $amount, $at ) {
		global $wpdb;

		$t  = Kit::table( 'bank_accounts' );
		$id = self::account_id( $a );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET balance_available = %f, balance_at = %s, last_sync_at = %s WHERE id = %d AND provider <> 'vivid'", round( (float) $amount, 2 ), get_gmt_from_date( $at ), current_time( 'mysql', true ), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}
