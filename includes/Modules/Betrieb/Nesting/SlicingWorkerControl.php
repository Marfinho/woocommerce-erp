<?php
/**
 * Fernsteuerung des Slicing-Workers aus dem ERP.
 *
 * Der Worker steht im Heimnetz (Raspberry Pi), das ERP kommt nicht an ihn
 * heran. Deshalb fragt der Worker: Jede Minute schickt er ein Lebenszeichen
 * (POST lw16-slicing/v1/worker/heartbeat) mit Version, Prüfsumme seines
 * Programms, OrcaSlicer-Version und letztem Fehler. Die Antwort trägt die im
 * ERP gepflegten Einstellungen und höchstens einen offenen Befehl.
 *
 * Befehle:
 * - restart:    Worker beendet sich, Docker bzw. systemd startet ihn neu.
 * - logs:       Worker lädt sein Protokoll und die letzten Fehlerordner hoch.
 * - update:     Worker lädt raspberry-pi/slicing_worker.py aus diesem Plugin
 *               (GET worker/code), prüft die Prüfsumme und startet damit neu.
 *               Nur per Knopf (Sven, 14.12.2026), nie automatisch.
 * - reset_code: Worker verwirft das geladene Programm und startet wieder mit
 *               der Version aus dem Docker-Image.
 *
 * Alles liegt in Optionen; die Regeln sind reine Funktionen auf Arrays und
 * in tests/SlicingWorkerControlTest.php getestet.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Nesting;

defined( 'ABSPATH' ) || exit;

/**
 * Status, Einstellungen und Befehle des Slicing-Workers.
 */
class SlicingWorkerControl {

	const STATUS_OPTION   = 'lw16_slicing_worker_status';
	const SETTINGS_OPTION = 'lw16_slicing_worker_settings';
	const COMMAND_OPTION  = 'lw16_slicing_worker_command';
	const RESULT_OPTION   = 'lw16_slicing_worker_command_result';
	const LOGS_OPTION     = 'lw16_slicing_worker_logs';

	/**
	 * Abstand der Lebenszeichen (Sekunden), den das ERP dem Worker vorgibt.
	 */
	const HEARTBEAT_INTERVAL = 60;

	/**
	 * Ohne Lebenszeichen so lange gilt der Worker als offline (Sekunden).
	 * Drei verpasste Lebenszeichen.
	 */
	const ONLINE_SECONDS = 180;

	/**
	 * Größtes hochgeladenes Protokoll (Byte).
	 */
	const MAX_LOG_BYTES = 262144;

	/**
	 * Befehle mit Anzeigetext.
	 */
	const COMMANDS = array(
		'restart'    => 'Neustart',
		'logs'       => 'Protokoll holen',
		'update'     => 'Programm aktualisieren',
		'reset_code' => 'Zurück zur Version aus dem Image',
	);

	/* ------------------------------------------------------------------
	 * Einstellungen
	 * ---------------------------------------------------------------- */

	/**
	 * Einstellungen, die das ERP dem Worker vorgibt. Leer = Wert aus der
	 * .env.slicing auf dem Pi. Die Grenzen prüft der Worker noch einmal.
	 *
	 * @return array
	 */
	public static function fields() {
		return array(
			'slicer_timeout'        => array(
				'label' => __( 'Zeitlimit je Platte', 'lindenweg16' ),
				'unit'  => 's',
				'min'   => 60,
				'max'   => 3600,
				'hint'  => __( 'So lange darf OrcaSlicer an einer Platte rechnen. Danach bricht der Worker ab und meldet einen Fehler.', 'lindenweg16' ),
			),
			'idle_poll_max'         => array(
				'label' => __( 'Längste Pause zwischen zwei Abfragen', 'lindenweg16' ),
				'unit'  => 's',
				'min'   => 10,
				'max'   => 600,
				'hint'  => __( 'Ohne Arbeit fragt der Worker immer seltener nach neuen Platten, höchstens mit dieser Pause.', 'lindenweg16' ),
			),
			'keep_failed_jobs_days' => array(
				'label' => __( 'Fehlerordner aufbewahren', 'lindenweg16' ),
				'unit'  => 'Tage',
				'min'   => 0,
				'max'   => 60,
				'hint'  => __( 'So lange bleiben Dateien gescheiterter Platten auf dem Pi für „Protokoll holen“.', 'lindenweg16' ),
			),
			'download_attempts'     => array(
				'label' => __( 'Download-Versuche', 'lindenweg16' ),
				'unit'  => '',
				'min'   => 1,
				'max'   => 10,
				'hint'  => __( 'So oft versucht der Worker, Platte und Profile zu laden, bevor die Platte als gescheitert gilt.', 'lindenweg16' ),
			),
		);
	}

	/**
	 * Eingaben prüfen. Leere Felder entfallen (Wert vom Pi).
	 *
	 * @param array $input Rohwerte je Schlüssel.
	 * @return array {values: array, errors: string[]}
	 */
	public static function clean_settings( array $input ) {
		$values = array();
		$errors = array();

		foreach ( self::fields() as $key => $def ) {
			$raw = isset( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';

			if ( '' === $raw ) {
				continue;
			}

			if ( ! preg_match( '/^\d+$/', $raw ) || (int) $raw < $def['min'] || (int) $raw > $def['max'] ) {
				$errors[] = sprintf(
					/* translators: 1: Feldname, 2: kleinster Wert, 3: größter Wert */
					__( '%1$s: bitte eine ganze Zahl von %2$d bis %3$d eintragen.', 'lindenweg16' ),
					$def['label'],
					$def['min'],
					$def['max']
				);
				continue;
			}

			$values[ $key ] = (int) $raw;
		}

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Gespeicherte Einstellungen.
	 *
	 * @return array
	 */
	public static function settings() {
		$stored = get_option( self::SETTINGS_OPTION, array() );
		$result = self::clean_settings( is_array( $stored ) ? $stored : array() );

		return $result['values'];
	}

	/**
	 * Einstellungen speichern.
	 *
	 * @param array $values Geprüfte Werte aus clean_settings().
	 */
	public static function save_settings( array $values ) {
		update_option( self::SETTINGS_OPTION, $values, false );
	}

	/* ------------------------------------------------------------------
	 * Programm des Workers im Plugin
	 * ---------------------------------------------------------------- */

	/**
	 * Pfad der Worker-Datei in diesem Plugin.
	 *
	 * @return string
	 */
	public static function code_path() {
		return LW16_PLUGIN_DIR . 'raspberry-pi/slicing_worker.py';
	}

	/**
	 * Version und Prüfsumme eines Worker-Programms.
	 *
	 * @param string $code Inhalt von slicing_worker.py.
	 * @return array {version: string, sha256: string, size: int}
	 */
	public static function code_info_from( $code ) {
		$version = '';
		if ( preg_match( '/^WORKER_VERSION\s*=\s*["\']([^"\']+)["\']/m', (string) $code, $m ) ) {
			$version = $m[1];
		}

		return array(
			'version' => $version,
			'sha256'  => hash( 'sha256', (string) $code ),
			'size'    => strlen( (string) $code ),
		);
	}

	/**
	 * Worker-Programm, das dieses Plugin mitbringt, oder null.
	 *
	 * @return array|null
	 */
	public static function code_info() {
		$path = self::code_path();

		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		return self::code_info_from( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/* ------------------------------------------------------------------
	 * Lebenszeichen
	 * ---------------------------------------------------------------- */

	/**
	 * Lebenszeichen des Workers auf die gespeicherten Felder kürzen.
	 *
	 * @param array $payload Rohdaten vom Worker.
	 * @param int   $now     Zeitpunkt.
	 * @return array
	 */
	public static function clean_status( array $payload, $now ) {
		$text = function ( $key, $max = 200 ) use ( $payload ) {
			if ( ! isset( $payload[ $key ] ) || ! is_scalar( $payload[ $key ] ) ) {
				return '';
			}
			return self::cut( (string) $payload[ $key ], $max );
		};

		$sha = strtolower( $text( 'sha256', 64 ) );

		$status = array(
			'seen'            => (int) $now,
			'version'         => $text( 'version', 40 ),
			'sha256'          => preg_match( '/^[0-9a-f]{64}$/', $sha ) ? $sha : '',
			'code_source'     => 'erp' === $text( 'code_source', 10 ) ? 'erp' : 'image',
			'builtin_version' => $text( 'builtin_version', 40 ),
			'orca_version'    => $text( 'orca_version', 40 ),
			'arch'            => $text( 'arch', 40 ),
			'python'          => $text( 'python', 40 ),
			'started_at'      => isset( $payload['started_at'] ) ? (int) $payload['started_at'] : 0,
			'busy_job'        => isset( $payload['busy_job'] ) ? (int) $payload['busy_job'] : 0,
			'last_error'      => $text( 'last_error', 1000 ),
			'last_error_at'   => isset( $payload['last_error_at'] ) ? (int) $payload['last_error_at'] : 0,
			'rollback_from'   => $text( 'rollback_from', 40 ),
			'settings'        => array(),
		);

		if ( isset( $payload['settings'] ) && is_array( $payload['settings'] ) ) {
			foreach ( array_keys( self::fields() ) as $key ) {
				if ( isset( $payload['settings'][ $key ] ) && is_numeric( $payload['settings'][ $key ] ) ) {
					$status['settings'][ $key ] = (int) $payload['settings'][ $key ];
				}
			}
		}

		return $status;
	}

	/**
	 * Hat der Worker einen offenen Befehl erledigt? Dann das Ergebnis.
	 *
	 * @param array      $payload Rohdaten vom Worker.
	 * @param array|null $command Offener Befehl.
	 * @param int        $now     Zeitpunkt.
	 * @return array|null Ergebnis {id, type, ok, message, at} oder null.
	 */
	public static function command_result( array $payload, $command, $now ) {
		if ( ! $command || empty( $payload['done'] ) || ! is_array( $payload['done'] ) ) {
			return null;
		}

		$done = $payload['done'];

		if ( ! isset( $done['id'] ) || (string) $done['id'] !== (string) $command['id'] ) {
			return null;
		}

		return array(
			'id'      => (string) $command['id'],
			'type'    => (string) $command['type'],
			'ok'      => ! empty( $done['ok'] ),
			'message' => isset( $done['message'] ) && is_scalar( $done['message'] ) ? self::cut( (string) $done['message'], 500 ) : '',
			'at'      => (int) $now,
		);
	}

	/**
	 * Lebenszeichen speichern und die Antwort an den Worker bauen.
	 *
	 * @param array $payload Rohdaten vom Worker.
	 * @return array Antwort {interval, settings, command}.
	 */
	public static function heartbeat( array $payload ) {
		$now = time();

		update_option( self::STATUS_OPTION, self::clean_status( $payload, $now ), false );

		$command = self::command();
		$result  = self::command_result( $payload, $command, $now );

		if ( $result ) {
			update_option( self::RESULT_OPTION, $result, false );
			delete_option( self::COMMAND_OPTION );
			$command = null;
		}

		return self::heartbeat_response( self::settings(), $command );
	}

	/**
	 * Antwort auf ein Lebenszeichen (reine Logik).
	 *
	 * @param array      $settings Einstellungen.
	 * @param array|null $command  Offener Befehl.
	 * @return array
	 */
	public static function heartbeat_response( array $settings, $command ) {
		$out = null;

		if ( $command ) {
			$out = array(
				'id'   => (string) $command['id'],
				'type' => (string) $command['type'],
			);
			if ( 'update' === $command['type'] ) {
				$out['sha256']  = (string) $command['sha256'];
				$out['version'] = (string) $command['version'];
			}
		}

		return array(
			'interval' => self::HEARTBEAT_INTERVAL,
			'settings' => (object) $settings,
			'command'  => $out,
		);
	}

	/* ------------------------------------------------------------------
	 * Befehle
	 * ---------------------------------------------------------------- */

	/**
	 * Offener Befehl oder null.
	 *
	 * @return array|null
	 */
	public static function command() {
		$command = get_option( self::COMMAND_OPTION, null );

		return is_array( $command ) && isset( $command['id'], $command['type'] ) ? $command : null;
	}

	/**
	 * Befehl prüfen und bauen (reine Logik).
	 *
	 * @param string     $type   Befehl.
	 * @param array|null $code   code_info() des Plugins.
	 * @param array      $status Letztes Lebenszeichen.
	 * @param int        $now    Zeitpunkt.
	 * @return array|string Befehl oder Fehlertext.
	 */
	public static function build_command( $type, $code, array $status, $now ) {
		if ( ! isset( self::COMMANDS[ $type ] ) ) {
			return __( 'Diesen Befehl kennt der Worker nicht.', 'lindenweg16' );
		}

		$command = array(
			'id'      => bin2hex( random_bytes( 6 ) ),
			'type'    => $type,
			'created' => (int) $now,
		);

		if ( 'update' === $type ) {
			if ( ! $code || '' === $code['sha256'] ) {
				return __( 'Im Plugin fehlt die Datei raspberry-pi/slicing_worker.py. Bitte das Plugin neu installieren.', 'lindenweg16' );
			}
			if ( '' === $code['version'] ) {
				return __( 'Die Worker-Datei im Plugin hat keine Versionsangabe. Ein Update damit wäre nicht prüfbar.', 'lindenweg16' );
			}
			if ( ! empty( $status['sha256'] ) && $status['sha256'] === $code['sha256'] ) {
				return __( 'Der Worker hat diesen Stand schon.', 'lindenweg16' );
			}
			$command['sha256']  = $code['sha256'];
			$command['version'] = $code['version'];
		}

		return $command;
	}

	/**
	 * Befehl einreihen. Ein neuer Befehl ersetzt einen offenen.
	 *
	 * @param array $command Befehl aus build_command().
	 */
	public static function queue_command( array $command ) {
		update_option( self::COMMAND_OPTION, $command, false );
	}

	/**
	 * Offenen Befehl zurücknehmen.
	 *
	 * @return bool Ob einer offen war.
	 */
	public static function cancel_command() {
		$had = (bool) self::command();
		delete_option( self::COMMAND_OPTION );

		return $had;
	}

	/* ------------------------------------------------------------------
	 * Protokoll
	 * ---------------------------------------------------------------- */

	/**
	 * Hochgeladenes Protokoll speichern.
	 *
	 * @param string $text Protokolltext.
	 */
	public static function store_logs( $text ) {
		$text = (string) $text;
		if ( strlen( $text ) > self::MAX_LOG_BYTES ) {
			$text = substr( $text, -self::MAX_LOG_BYTES );
		}

		update_option(
			self::LOGS_OPTION,
			array(
				'at'   => time(),
				'text' => $text,
			),
			false
		);
	}

	/* ------------------------------------------------------------------
	 * Übersicht fürs ERP
	 * ---------------------------------------------------------------- */

	/**
	 * Alles für den Reiter „Slicing-Worker“.
	 *
	 * @return array
	 */
	public static function overview() {
		$status = get_option( self::STATUS_OPTION, array() );
		$logs   = get_option( self::LOGS_OPTION, array() );
		$result = get_option( self::RESULT_OPTION, null );

		return self::overview_from(
			is_array( $status ) ? $status : array(),
			self::settings(),
			self::code_info(),
			self::command(),
			is_array( $result ) ? $result : null,
			is_array( $logs ) ? $logs : array(),
			time()
		);
	}

	/**
	 * Übersicht (reine Logik).
	 *
	 * @param array      $status   Letztes Lebenszeichen.
	 * @param array      $settings ERP-Einstellungen.
	 * @param array|null $code     Worker-Programm im Plugin.
	 * @param array|null $command  Offener Befehl.
	 * @param array|null $result   Ergebnis des letzten Befehls.
	 * @param array      $logs     Letztes Protokoll.
	 * @param int        $now      Zeitpunkt.
	 * @return array
	 */
	public static function overview_from( array $status, array $settings, $code, $command, $result, array $logs, $now ) {
		$seen   = isset( $status['seen'] ) ? (int) $status['seen'] : 0;
		$online = $seen > 0 && ( $now - $seen ) <= self::ONLINE_SECONDS;

		$update = false;
		if ( $code && $seen > 0 && ! empty( $status['sha256'] ) ) {
			$update = $status['sha256'] !== $code['sha256'];
		}

		$fields = array();
		foreach ( self::fields() as $key => $def ) {
			$fields[] = array(
				'key'     => $key,
				'label'   => $def['label'],
				'unit'    => $def['unit'],
				'min'     => $def['min'],
				'max'     => $def['max'],
				'hint'    => $def['hint'],
				'value'   => isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '',
				'current' => isset( $status['settings'][ $key ] ) ? (string) $status['settings'][ $key ] : '',
			);
		}

		$command_out = null;
		if ( $command ) {
			$command_out = array(
				'type'    => (string) $command['type'],
				'label'   => isset( self::COMMANDS[ $command['type'] ] ) ? self::COMMANDS[ $command['type'] ] : (string) $command['type'],
				'created' => isset( $command['created'] ) ? (int) $command['created'] : 0,
				'version' => isset( $command['version'] ) ? (string) $command['version'] : '',
			);
		}

		$result_out = null;
		if ( $result ) {
			$result_out = array(
				'label'   => isset( self::COMMANDS[ $result['type'] ] ) ? self::COMMANDS[ $result['type'] ] : (string) $result['type'],
				'ok'      => ! empty( $result['ok'] ),
				'message' => isset( $result['message'] ) ? (string) $result['message'] : '',
				'at'      => isset( $result['at'] ) ? (int) $result['at'] : 0,
			);
		}

		return array(
			'now'      => (int) $now,
			'known'    => $seen > 0,
			'online'   => $online,
			'status'   => $status,
			'code'     => $code,
			'update'   => $update,
			'fields'   => $fields,
			'command'  => $command_out,
			'result'   => $result_out,
			'logs'     => array(
				'at'   => isset( $logs['at'] ) ? (int) $logs['at'] : 0,
				'text' => isset( $logs['text'] ) ? (string) $logs['text'] : '',
			),
		);
	}

	/**
	 * Text auf Länge kürzen, ohne ein Zeichen zu zerteilen.
	 *
	 * @param string $text Text.
	 * @param int    $max  Höchstlänge in Byte.
	 * @return string
	 */
	protected static function cut( $text, $max ) {
		if ( strlen( $text ) <= $max ) {
			return $text;
		}

		return function_exists( 'mb_strcut' ) ? mb_strcut( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
	}
}
