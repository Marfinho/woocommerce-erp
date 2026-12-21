<?php
/**
 * Warteschlange für die Texterkennung durch den OCR-Worker.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Accounting;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Installer;

/**
 * Der OCR-Worker läuft auf Svens Unraid-Server im Heimnetz und ruft das ERP
 * selbst ab (kein offener Port). Der Beleg-Upload legt je Seite einen Auftrag an,
 * der Worker liest den Text und schickt nur den Text zurück. Betrag, Datum und
 * Händler zieht weiterhin das ERP aus dem Text (BuchBelege::ocr_felder).
 *
 * Ist der Worker offline, entsteht kein Auftrag. Dann gilt die bisherige
 * Erkennung (BelegOcr, PdfText, Browser-Rückfall).
 *
 * Die Aufträge sind kurzlebig und liegen in einer einzigen Option (wenige Einträge).
 * Die Datei wird gelöscht, sobald der Auftrag fertig oder fehlgeschlagen ist.
 */
class OcrQueue {

	const JOBS_OPTION   = 'lw16_ocr_jobs';
	const STATUS_OPTION = 'lw16_ocr_worker_status';
	const HASH_OPTION   = 'lw16_ocr_worker_token_hash';

	/** Sekunden ohne Abruf, nach denen der Worker als offline gilt (Abfrage höchstens alle 60 s). */
	const ONLINE_SECONDS = 150;

	/** Sekunden, nach denen ein angenommener Auftrag wieder frei wird. */
	const CLAIM_SECONDS = 180;

	/** Sekunden, nach denen ein Auftrag samt Datei verfällt. */
	const KEEP_SECONDS = 7200;

	/** Höchstzahl gleichzeitig gespeicherter Aufträge. */
	const MAX_JOBS = 40;

	/** Höchstlänge des gelieferten Textes. */
	const MAX_TEXT = 20000;

	/* ---------------- Token ---------------- */

	/**
	 * Neues Token erzeugen und speichern (nur der Hash). Das Token ist nur jetzt sichtbar.
	 *
	 * @return string
	 */
	public static function regenerate_token() {
		$token = bin2hex( random_bytes( 32 ) );
		update_option( self::HASH_OPTION, hash( 'sha256', $token ), false );
		return $token;
	}

	/**
	 * Ist ein Token vergeben?
	 *
	 * @return bool
	 */
	public static function has_token() {
		return '' !== (string) get_option( self::HASH_OPTION, '' );
	}

	/**
	 * Vorgelegtes Token prüfen (zeitsicher).
	 *
	 * @param string $token Klartext.
	 * @return bool
	 */
	public static function verify( $token ) {
		$hash = (string) get_option( self::HASH_OPTION, '' );
		if ( '' === (string) $token || '' === $hash ) {
			return false;
		}
		return hash_equals( $hash, hash( 'sha256', (string) $token ) );
	}

	/* ---------------- Worker-Status ---------------- */

	/**
	 * Abruf des Workers vermerken.
	 *
	 * @param string $version Worker-Version.
	 * @param string $engine  Verwendete Erkennung.
	 */
	public static function touch( $version = '', $engine = '' ) {
		$alt = self::status();
		update_option(
			self::STATUS_OPTION,
			array(
				'last_seen' => time(),
				'version'   => '' !== $version ? substr( sanitize_text_field( $version ), 0, 40 ) : $alt['version'],
				'engine'    => '' !== $engine ? substr( sanitize_text_field( $engine ), 0, 40 ) : $alt['engine'],
			),
			false
		);
	}

	/**
	 * Gespeicherter Status des Workers.
	 *
	 * @return array {last_seen:int, version:string, engine:string}
	 */
	public static function status() {
		$s = get_option( self::STATUS_OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'last_seen' => isset( $s['last_seen'] ) ? (int) $s['last_seen'] : 0,
			'version'   => isset( $s['version'] ) ? (string) $s['version'] : '',
			'engine'    => isset( $s['engine'] ) ? (string) $s['engine'] : '',
		);
	}

	/**
	 * Hat sich der Worker kürzlich gemeldet?
	 *
	 * @param int|null $now Zeitpunkt (für Tests).
	 * @return bool
	 */
	public static function online( $now = null ) {
		$seen = self::status()['last_seen'];
		$now  = null === $now ? time() : (int) $now;
		return $seen > 0 && ( $now - $seen ) <= self::ONLINE_SECONDS;
	}

	/* ---------------- Aufträge ---------------- */

	/**
	 * Alle Aufträge lesen und dabei Verfallenes bereinigen.
	 *
	 * @return array
	 */
	protected static function load() {
		$jobs = get_option( self::JOBS_OPTION, array() );
		$jobs = is_array( $jobs ) ? $jobs : array();
		$now  = time();

		foreach ( $jobs as $id => $job ) {
			if ( ( $now - (int) $job['created'] ) > self::KEEP_SECONDS ) {
				self::remove_file( $job );
				unset( $jobs[ $id ] );
				continue;
			}
			if ( 'claimed' === $job['status'] && ( $now - (int) $job['claimed_at'] ) > self::CLAIM_SECONDS ) {
				$jobs[ $id ]['status'] = 'pending';
			}
		}
		return $jobs;
	}

	/**
	 * Aufträge speichern.
	 *
	 * @param array $jobs Aufträge.
	 */
	protected static function save( array $jobs ) {
		update_option( self::JOBS_OPTION, $jobs, false );
	}

	/**
	 * Verzeichnis der Dateien (innerhalb der geschützten Beleg-Ablage).
	 *
	 * @return string
	 */
	public static function dir() {
		return trailingslashit( Installer::belege_dir() ) . 'ocr';
	}

	/**
	 * Datei eines Auftrags löschen.
	 *
	 * @param array $job Auftrag.
	 */
	protected static function remove_file( array $job ) {
		if ( ! empty( $job['file'] ) ) {
			$pfad = trailingslashit( self::dir() ) . basename( $job['file'] );
			if ( is_file( $pfad ) ) {
				@unlink( $pfad ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
	}

	/**
	 * Neuen Auftrag anlegen. Die Datei wird kopiert, die Upload-Datei bleibt unberührt.
	 *
	 * @param string $tmp Pfad der hochgeladenen Datei.
	 * @param string $ext Endung (jpg, png, webp, gif, pdf).
	 * @return string Auftragsnummer, leer bei Fehler.
	 */
	public static function enqueue( $tmp, $ext ) {
		$ext = strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) $ext ) );
		if ( '' === $ext || ! is_readable( $tmp ) ) {
			return '';
		}

		$dir = self::dir();
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$id   = bin2hex( random_bytes( 12 ) );
		$name = $id . '.' . $ext;
		if ( ! @copy( $tmp, trailingslashit( $dir ) . $name ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return '';
		}

		$jobs = self::load();
		// Platz schaffen: älteste zuerst.
		while ( count( $jobs ) >= self::MAX_JOBS ) {
			$erste = (string) key( $jobs );
			self::remove_file( $jobs[ $erste ] );
			unset( $jobs[ $erste ] );
		}

		$jobs[ $id ] = array(
			'status'     => 'pending',
			'file'       => $name,
			'created'    => time(),
			'claimed_at' => 0,
			'text'       => '',
			'error'      => '',
			'engine'     => '',
		);
		self::save( $jobs );

		return $id;
	}

	/**
	 * Wartende Aufträge für den Worker.
	 *
	 * @return array Liste aus {id, ext}.
	 */
	public static function pending() {
		$out = array();
		foreach ( self::load() as $id => $job ) {
			if ( 'pending' === $job['status'] ) {
				$out[] = array(
					'id'  => (string) $id,
					'ext' => pathinfo( $job['file'], PATHINFO_EXTENSION ),
				);
			}
		}
		return $out;
	}

	/**
	 * Auftrag annehmen.
	 *
	 * @param string $id Auftragsnummer.
	 * @return bool False, wenn es ihn nicht gibt oder er schon vergeben ist.
	 */
	public static function claim( $id ) {
		$jobs = self::load();
		if ( ! isset( $jobs[ $id ] ) || 'pending' !== $jobs[ $id ]['status'] ) {
			return false;
		}
		$jobs[ $id ]['status']     = 'claimed';
		$jobs[ $id ]['claimed_at'] = time();
		self::save( $jobs );
		return true;
	}

	/**
	 * Pfad der Datei eines angenommenen Auftrags.
	 *
	 * @param string $id Auftragsnummer.
	 * @return string Leer, wenn nicht vorhanden.
	 */
	public static function file_path( $id ) {
		$jobs = self::load();
		if ( ! isset( $jobs[ $id ] ) || 'claimed' !== $jobs[ $id ]['status'] ) {
			return '';
		}
		$pfad = trailingslashit( self::dir() ) . basename( $jobs[ $id ]['file'] );
		return is_file( $pfad ) ? $pfad : '';
	}

	/**
	 * Ergebnis des Workers speichern.
	 *
	 * @param string $id     Auftragsnummer.
	 * @param string $text   Erkannter Text.
	 * @param string $engine Verwendete Erkennung.
	 * @return bool
	 */
	public static function complete( $id, $text, $engine = '' ) {
		$jobs = self::load();
		if ( ! isset( $jobs[ $id ] ) || 'claimed' !== $jobs[ $id ]['status'] ) {
			return false;
		}
		$text = (string) $text;
		$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_TEXT ) : substr( $text, 0, self::MAX_TEXT );
		self::remove_file( $jobs[ $id ] );
		$jobs[ $id ]['status'] = 'done';
		$jobs[ $id ]['text']   = $text;
		$jobs[ $id ]['engine'] = substr( sanitize_text_field( $engine ), 0, 40 );
		$jobs[ $id ]['file']   = '';
		self::save( $jobs );
		return true;
	}

	/**
	 * Auftrag als fehlgeschlagen markieren.
	 *
	 * @param string $id    Auftragsnummer.
	 * @param string $error Meldung.
	 * @return bool
	 */
	public static function fail( $id, $error ) {
		$jobs = self::load();
		if ( ! isset( $jobs[ $id ] ) || 'claimed' !== $jobs[ $id ]['status'] ) {
			return false;
		}
		self::remove_file( $jobs[ $id ] );
		$jobs[ $id ]['status'] = 'failed';
		$jobs[ $id ]['error']  = substr( sanitize_text_field( $error ), 0, 300 );
		$jobs[ $id ]['file']   = '';
		self::save( $jobs );
		return true;
	}

	/**
	 * Stand eines Auftrags für die Anzeige.
	 *
	 * @param string $id Auftragsnummer.
	 * @return array|null {status, text, error, engine} oder null, wenn unbekannt.
	 */
	public static function get( $id ) {
		$jobs = self::load();
		if ( ! isset( $jobs[ $id ] ) ) {
			return null;
		}
		$j = $jobs[ $id ];
		return array(
			'status' => $j['status'],
			'text'   => $j['text'],
			'error'  => $j['error'],
			'engine' => $j['engine'],
		);
	}
}
