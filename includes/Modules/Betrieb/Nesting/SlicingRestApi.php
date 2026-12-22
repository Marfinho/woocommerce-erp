<?php
/**
 * REST-Schnittstelle der Slicing-Warteschlange für den Headless-Worker.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Nesting;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository;
use Lindenweg16\Modules\Betrieb\DevicePoll;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Registriert und beantwortet die Endpunkte unter lw16-slicing/v1.
 *
 * Authentifizierung wie bei den übrigen Gerätewarteschlangen: ein langes
 * Bearer-Token statt eines WordPress-Kontos – hier aber ein einziges,
 * geteiltes Token für den (typischerweise einen) Slicing-Worker statt
 * eines je Gerät (siehe SlicingWorkerAuth).
 */
class SlicingRestApi {

	const NAMESPACE_V1 = 'lw16-slicing/v1';

	/**
	 * Grenzen des alten Long-Poll-Parameters wait – nur noch zur Erkennung
	 * veralteter Clients, der Server wartet nicht mehr (seit 0.111.0).
	 */
	const WAIT_MIN = 5;
	const WAIT_MAX = 30;

	/**
	 * Höchstgrösse einer Projekt- oder Druckdatei.
	 */
	const MAX_FILE_BYTES = 200 * MB_IN_BYTES;

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Routen anmelden.
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/jobs',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_jobs' ),
				'permission_callback' => array( $this, 'authenticate' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/jobs/(?P<id>\d+)/file',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_job_file' ),
				'permission_callback' => array( $this, 'authenticate' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/jobs/(?P<id>\d+)/profile/(?P<kind>printer|filament|process)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_job_profile' ),
				'permission_callback' => array( $this, 'authenticate' ),
			)
		);

		// Fernsteuerung aus dem ERP (siehe SlicingWorkerControl): Der Worker
		// meldet sich jede Minute und holt Einstellungen und Befehle ab.
		register_rest_route(
			self::NAMESPACE_V1,
			'/worker/heartbeat',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'worker_heartbeat' ),
				'permission_callback' => array( $this, 'authenticate' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/worker/code',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'worker_code' ),
				'permission_callback' => array( $this, 'authenticate' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/worker/logs',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'worker_logs' ),
				'permission_callback' => array( $this, 'authenticate' ),
			)
		);

		foreach ( array( 'claim', 'slicing', 'complete', 'failed' ) as $action ) {
			register_rest_route(
				self::NAMESPACE_V1,
				'/jobs/(?P<id>\d+)/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'action_' . $action ),
					'permission_callback' => array( $this, 'authenticate' ),
				)
			);
		}
	}

	/* -----------------------------------------------------------------
	 * Authentifizierung
	 * ------------------------------------------------------------- */

	/**
	 * Bearer-Token prüfen, Ratenlimit anwenden.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return bool|WP_Error
	 */
	public function authenticate( $request ) {
		$this->send_nocache_headers();

		$header = $request->get_header( 'authorization' );
		$token  = '';

		if ( $header && 0 === stripos( trim( $header ), 'Bearer ' ) ) {
			$token = trim( substr( trim( $header ), 7 ) );
		}

		$ip = $this->client_ip();

		// Erst das Token prüfen, dann erst das Ratenlimit: Das Limit zählt
		// Fehlversuche je IP – und hinter einem Reverse-Proxy oder CDN
		// tragen alle Anfragen dieselbe REMOTE_ADDR, auch die des eigenen
		// Slicing-Workers. Käme die Sperre zuerst, könnte jeder Fremde ohne
		// Anmeldung mit 30 falschen Token pro Minute den Worker dauerhaft
		// aussperren und damit die Plattenanordnung stilllegen. Ein gültiges
		// Token wird deshalb nie gesperrt; der Schutz gegen Token-Raten
		// bleibt unverändert, weil weiterhin nur 30 Fehlversuche je Minute
		// und IP durchkommen.
		//
		// Dieselbe Reihenfolge wie in PrintQueueRestApi und BambuRestApi –
		// BridgeAuthReihenfolgeTest hält alle drei darauf fest.
		$gueltig = '' !== $token && SlicingWorkerAuth::has_token() && SlicingWorkerAuth::verify( $token );

		if ( ! $gueltig ) {
			if ( $this->rate_limited( $ip ) ) {
				return new WP_Error( 'lw16_slicing_rate_limited', __( 'Zu viele Anfragen. Bitte kurz warten.', 'lindenweg16' ), array( 'status' => 429 ) );
			}

			$this->register_auth_failure( $ip );

			// Niemals das Token selbst loggen – nur, dass ein Versuch scheiterte.
			return new WP_Error( 'lw16_slicing_unauthorized', __( 'Ungültiges Token.', 'lindenweg16' ), array( 'status' => 401 ) );
		}

		return true;
	}

	/**
	 * Siehe Bambu\BambuRestApi für die ausführliche Begründung (Seiten-/
	 * CDN-Caches dürfen Live-Zustand nie zwischenspeichern).
	 */
	protected function send_nocache_headers() {
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
	}

	/**
	 * Anfragende IP – nur zur Diagnose und fürs Ratenlimit.
	 *
	 * @return string
	 */
	protected function client_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	/**
	 * Einfaches Ratenlimit gegen Token-Raten.
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	protected function rate_limited( $ip ) {
		if ( '' === $ip ) {
			return false;
		}
		return (int) get_transient( 'lw16_slicing_authfail_' . md5( $ip ) ) >= 30;
	}

	/**
	 * Fehlgeschlagenen Versuch zählen.
	 *
	 * @param string $ip IP.
	 */
	protected function register_auth_failure( $ip ) {
		if ( '' === $ip ) {
			return;
		}
		$key   = 'lw16_slicing_authfail_' . md5( $ip );
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
	}

	/* -----------------------------------------------------------------
	 * GET /jobs (sofortige Antwort)
	 * ------------------------------------------------------------- */

	/**
	 * Wartende Slicing-Aufträge liefern: 200 mit Liste oder sofort 204.
	 * Kein Long-Polling mehr (seit 0.111.0, siehe
	 * PrintQueueRestApi::get_jobs()); `wait` wird ignoriert und nur für die
	 * Systemprüfung vermerkt.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public function get_jobs( $request ) {
		DevicePoll::note_wait( 'slicing', 'worker', SlicingJobRepository::clamp_wait( $request->get_param( 'wait' ), self::WAIT_MIN, self::WAIT_MAX ) );

		if ( DevicePoll::stale_locks_due( 'slicing' ) ) {
			SlicingJobRepository::release_stale_locks();
		}

		$jobs = SlicingJobRepository::queued( 1 );

		if ( $jobs ) {
			return new WP_REST_Response( array( 'jobs' => array_map( array( $this, 'job_to_array' ), $jobs ) ), 200 );
		}

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * Job-Datensatz in die öffentliche API-Form bringen.
	 *
	 * @param object $job Datensatz.
	 * @return array
	 */
	protected function job_to_array( $job ) {
		$plate = PlateJobRepository::find( (int) $job->plate_job_id );

		return array(
			'id'         => (int) $job->id,
			'filename'   => $plate ? (string) $plate->file_name : '',
			'created_at' => self::to_rfc3339( $job->created_at ),
		);
	}

	/**
	 * MySQL-Datetime (GMT) als ISO-8601/RFC-3339-Zeitstempel.
	 *
	 * @param string|null $mysql_datetime GMT-Datetime aus der Datenbank.
	 * @return string|null
	 */
	protected static function to_rfc3339( $mysql_datetime ) {
		if ( empty( $mysql_datetime ) ) {
			return null;
		}
		$timestamp = strtotime( $mysql_datetime . ' UTC' );
		return $timestamp ? gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) : null;
	}

	/* -----------------------------------------------------------------
	 * Dateien
	 * ------------------------------------------------------------- */

	/**
	 * Zu slicende Projekt-3MF ausliefern.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_job_file( $request ) {
		$job = SlicingJobRepository::find( (int) $request->get_param( 'id' ) );

		if ( ! $job || ! in_array( $job->status, array( 'claimed', 'slicing' ), true ) ) {
			return new WP_Error( 'lw16_slicing_not_claimed', __( 'Der Auftrag muss zuerst geclaimt werden.', 'lindenweg16' ), array( 'status' => 409 ) );
		}

		$plate = PlateJobRepository::find( (int) $job->plate_job_id );

		if ( ! $plate || ! is_file( $plate->file_path ) ) {
			return new WP_Error( 'lw16_slicing_missing_file', __( 'Plattendatei nicht gefunden.', 'lindenweg16' ), array( 'status' => 404 ) );
		}

		return $this->serve_file( $plate->file_path, $plate->file_name, 'model/3mf' );
	}

	/**
	 * Eine der drei Profildateien (printer/filament/process) ausliefern.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_job_profile( $request ) {
		$job = SlicingJobRepository::find( (int) $request->get_param( 'id' ) );

		if ( ! $job || ! in_array( $job->status, array( 'claimed', 'slicing' ), true ) ) {
			return new WP_Error( 'lw16_slicing_not_claimed', __( 'Der Auftrag muss zuerst geclaimt werden.', 'lindenweg16' ), array( 'status' => 409 ) );
		}

		$profile = SlicingProfileRepository::find( (int) $job->profile_id );

		if ( ! $profile ) {
			return new WP_Error( 'lw16_slicing_missing_profile', __( 'Profil nicht gefunden.', 'lindenweg16' ), array( 'status' => 404 ) );
		}

		$kind   = (string) $request->get_param( 'kind' );
		$column = $kind . '_profile_path';
		$path   = SlicingProfileRepository::safe_path( isset( $profile->$column ) ? $profile->$column : '' );

		if ( '' === $path ) {
			return new WP_Error( 'lw16_slicing_missing_file', __( 'Profildatei nicht gefunden.', 'lindenweg16' ), array( 'status' => 404 ) );
		}

		// Druckerprofil: Sperrzonen am vorderen Bettrand ergänzen (Lade- und
		// Kalibrierlinien der X1/P1, siehe BedKeepOut). OrcaSlicer ordnet beim
		// Slicen selbst an (--arrange 1) und kennt aus dem Profil sonst nur
		// die kleine Sperrecke – die Teile landeten dann vorn links auf der Linie.
		if ( 'printer' === $kind ) {
			return $this->serve_printer_profile( $path, $job );
		}

		// Prozessprofil: Brim aus und die im ERP gepflegten Einstellungen
		// dieses Profils (siehe ProcessOverrides und ProcessSettings).
		if ( 'process' === $kind ) {
			$plate      = PlateJobRepository::find( (int) $job->plate_job_id );
			$printer_id = $plate ? (string) $plate->printer_id : '';

			$quality    = $plate ? PlateQuality::of_placements( (string) $plate->placements ) : '';
			$extra      = $plate ? PlateQuality::settings_of_placements( (string) $plate->placements ) : array();

			return $this->serve_process_profile( $path, (int) $job->profile_id, $printer_id, $quality, $extra );
		}

		return $this->serve_file( $path, basename( $path ), 'application/json' );
	}

	/**
	 * Druckerprofil mit Sperrzonen ausliefern.
	 *
	 * @param string $path Pfad der hochgeladenen Profildatei.
	 * @param object $job  Slicing-Auftrag.
	 * @return WP_Error|void
	 */
	protected function serve_printer_profile( $path, $job ) {
		$groesse = filesize( $path );

		if ( false === $groesse || $groesse > self::MAX_FILE_BYTES ) {
			return new WP_Error( 'lw16_slicing_file_too_large', __( 'Datei ist unerwartet gross.', 'lindenweg16' ), array( 'status' => 500 ) );
		}

		$model = '';
		$width = 0;
		$plate = PlateJobRepository::find( (int) $job->plate_job_id );
		if ( $plate ) {
			$printer = BambuPrinterRepository::find_by_printer_id( $plate->printer_id );
			$model   = $printer ? (string) $printer->printer_model : '';
			$width   = $plate->plate_width_mm ? (int) $plate->plate_width_mm : 0;
		}

		$body = BedKeepOut::apply_to_profile( (string) file_get_contents( $path ), $model, $width ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		nocache_headers();
		header( 'Content-Type: application/json' );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( basename( $path ) ) . '"' );
		header( 'Content-Length: ' . strlen( $body ) );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-Datei für den Worker.
		exit;
	}

	/**
	 * Prozessprofil mit den Vorgaben ausliefern (Brim aus, ERP-Einstellungen).
	 *
	 * @param string $path       Pfad der hochgeladenen Profildatei.
	 * @param int    $profile_id Slicing-Profil.
	 * @param string $printer_id Drucker-ID (Einstellungen je Drucker).
	 * @param string $quality    Qualitätsstufe der Platte.
	 * @return WP_Error|void
	 */
	protected function serve_process_profile( $path, $profile_id = 0, $printer_id = '', $quality = '', array $extra = array() ) {
		$groesse = filesize( $path );

		if ( false === $groesse || $groesse > self::MAX_FILE_BYTES ) {
			return new WP_Error( 'lw16_slicing_file_too_large', __( 'Datei ist unerwartet gross.', 'lindenweg16' ), array( 'status' => 500 ) );
		}

		$body = ProcessOverrides::apply_to_profile( (string) file_get_contents( $path ), $profile_id, $printer_id, $quality, $extra ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		nocache_headers();
		header( 'Content-Type: application/json' );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( basename( $path ) ) . '"' );
		header( 'Content-Length: ' . strlen( $body ) );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-Datei für den Worker.
		exit;
	}

	/**
	 * Datei ausliefern (Grössenprüfung, keine Cachebarkeit).
	 *
	 * @param string $path         Absoluter Pfad.
	 * @param string $filename     Angezeigter Dateiname.
	 * @param string $content_type MIME-Typ.
	 * @return WP_Error|void Beendet den Request per exit bei Erfolg.
	 */
	protected function serve_file( $path, $filename, $content_type ) {
		$groesse = filesize( $path );

		if ( false === $groesse || $groesse > self::MAX_FILE_BYTES ) {
			return new WP_Error( 'lw16_slicing_file_too_large', __( 'Datei ist unerwartet gross.', 'lindenweg16' ), array( 'status' => 500 ) );
		}

		nocache_headers();
		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( $filename ) . '"' );
		header( 'Content-Length: ' . $groesse );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/* -----------------------------------------------------------------
	 * Fernsteuerung (SlicingWorkerControl)
	 * ------------------------------------------------------------- */

	/**
	 * Lebenszeichen annehmen, Einstellungen und offenen Befehl antworten.
	 *
	 * @param WP_REST_Request $request Anfrage (JSON).
	 * @return WP_REST_Response
	 */
	public function worker_heartbeat( $request ) {
		$payload = $request->get_json_params();

		return new WP_REST_Response( SlicingWorkerControl::heartbeat( is_array( $payload ) ? $payload : array() ), 200 );
	}

	/**
	 * Worker-Programm aus diesem Plugin ausliefern. Nur solange ein
	 * Update-Befehl offen ist: Ohne Knopfdruck im ERP holt sich der Worker
	 * kein neues Programm.
	 *
	 * @return WP_Error|void
	 */
	public function worker_code() {
		$command = SlicingWorkerControl::command();

		if ( ! $command || 'update' !== $command['type'] ) {
			return new WP_Error( 'lw16_slicing_no_update', __( 'Im ERP ist kein Update freigegeben.', 'lindenweg16' ), array( 'status' => 409 ) );
		}

		$info = SlicingWorkerControl::code_info();

		if ( ! $info || $info['sha256'] !== $command['sha256'] ) {
			return new WP_Error( 'lw16_slicing_code_changed', __( 'Das Worker-Programm im Plugin hat sich seit der Freigabe geändert. Bitte im ERP neu freigeben.', 'lindenweg16' ), array( 'status' => 409 ) );
		}

		header( 'X-Worker-Version: ' . $info['version'] );
		header( 'X-Worker-Sha256: ' . $info['sha256'] );

		return $this->serve_file( SlicingWorkerControl::code_path(), 'slicing_worker.py', 'text/x-python' );
	}

	/**
	 * Protokoll vom Worker annehmen (JSON {text}).
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public function worker_logs( $request ) {
		$payload = $request->get_json_params();
		$text    = is_array( $payload ) && isset( $payload['text'] ) && is_string( $payload['text'] ) ? $payload['text'] : '';

		SlicingWorkerControl::store_logs( $text );

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/* -----------------------------------------------------------------
	 * Statuswechsel
	 * ------------------------------------------------------------- */

	/**
	 * Auftrag claimen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_claim( $request ) {
		$id = (int) $request->get_param( 'id' );

		if ( ! SlicingJobRepository::claim( $id ) ) {
			return new WP_Error( 'lw16_slicing_claim_failed', __( 'Auftrag ist nicht mehr verfügbar.', 'lindenweg16' ), array( 'status' => 409 ) );
		}

		return new WP_REST_Response( array( 'ok' => true, 'job' => $this->job_to_array( SlicingJobRepository::find( $id ) ) ), 200 );
	}

	/**
	 * Slice-Lauf gestartet.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_slicing( $request ) {
		$id = (int) $request->get_param( 'id' );

		if ( ! SlicingJobRepository::mark_slicing( $id ) ) {
			return new WP_Error( 'lw16_slicing_invalid_state', __( 'Ungültiger Statuswechsel.', 'lindenweg16' ), array( 'status' => 409 ) );
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Slice-Lauf erfolgreich abgeschlossen – die fertige Druckdatei kommt
	 * als multipart-Upload (Feld "datei") mit.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_complete( $request ) {
		$id = (int) $request->get_param( 'id' );

		$files = $request->get_file_params();

		if ( empty( $files['datei']['tmp_name'] ) || UPLOAD_ERR_OK !== $files['datei']['error'] ) {
			// Zu große Ergebnisse verwirft PHP still (post_max_size,
			// upload_max_filesize). Der Worker meldet dann nur einen
			// allgemeinen Fehler – darum Größe und Grenzen protokollieren.
			$details = self::upload_diagnostics( $files );
			\Lindenweg16\Core\AuditLog::record( 'slicing_ergebnis_upload_abgelehnt', 'slicing_job', $id, $details );

			return new WP_Error(
				'lw16_slicing_missing_upload',
				sprintf(
					/* translators: 1: Größe der Anfrage, 2: post_max_size, 3: upload_max_filesize */
					__( 'Keine Datei hochgeladen (Anfrage %1$s Byte, post_max_size %2$s, upload_max_filesize %3$s).', 'lindenweg16' ),
					$details['content_length'],
					$details['post_max_size'],
					$details['upload_max_filesize']
				),
				array( 'status' => 400 )
			);
		}

		$result = SlicingService::handle_result_upload( $id, $files['datei']['tmp_name'], $files['datei']['name'] );

		if ( ! $result['ok'] ) {
			return new WP_Error( 'lw16_slicing_complete_failed', $result['error'], array( 'status' => 409 ) );
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Größe der Anfrage und PHP-Upload-Grenzen für die Fehlersuche.
	 *
	 * @param array $files Ergebnis von get_file_params().
	 * @return array
	 */
	public static function upload_diagnostics( $files ) {
		$length = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		return array(
			'content_length'      => $length,
			'upload_error'        => isset( $files['datei']['error'] ) ? (int) $files['datei']['error'] : null,
			'post_max_size'       => (string) ini_get( 'post_max_size' ),
			'upload_max_filesize' => (string) ini_get( 'upload_max_filesize' ),
		);
	}

	/**
	 * Slice-Lauf fehlgeschlagen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_failed( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$message = (string) $request->get_param( 'message' );

		if ( ! SlicingService::handle_failure( $id, $message ) ) {
			return new WP_Error( 'lw16_slicing_invalid_state', __( 'Ungültiger Statuswechsel (Auftrag evtl. bereits abgeschlossen oder unbekannt).', 'lindenweg16' ), array( 'status' => 409 ) );
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
