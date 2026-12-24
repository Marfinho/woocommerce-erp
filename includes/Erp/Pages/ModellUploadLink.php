<?php
/**
 * Einmaliger Upload-Link für die 3MF einer Revision.
 *
 * Der Claude-Zugang (rest_schreiben) kann nur JSON schicken, keine Dateien.
 * Deshalb zwei Schritte: Mit Anmeldung wird ein Link für genau eine Revision
 * geholt, danach geht die Datei direkt an diese Adresse.
 *
 * Schutz: Der Schlüssel ist zufällig (256 Bit), gilt 10 Minuten und genau
 * einmal. Gespeichert wird nur seine SHA-256-Prüfsumme. Aktive Revisionen sind
 * gesperrt, eine vorhandene Datei wird nur auf Wunsch ersetzt. Beim Hochladen
 * werden die Rechte des Kontos, das den Link geholt hat, erneut geprüft.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Erp\Access;
use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Betrieb\RevisionRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Routen …/revisionen/<rid>/upload-link und erp/modell-upload.
 */
class ModellUploadLink {

	/**
	 * Gültigkeit in Sekunden.
	 */
	const TTL = 600;

	/**
	 * Kopfzeile mit dem Schlüssel. Nicht in der Adresse, sonst stünde er im
	 * Zugriffsprotokoll des Servers.
	 */
	const HEADER = 'X-LW16-Upload';

	/**
	 * Nötige Rechte, wie beim Hochladen in der Produktakte.
	 */
	const PERMS = array( 'fertigung.artikel', 'fertigung.stammdaten.edit' );

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api REST-Zugang (Rechteprüfung).
	 */
	public static function register( RestApi $api ) {
		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/produkte/(?P<id>\d+)/revisionen/(?P<rid>\d+)/upload-link',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'create' ),
				'permission_callback' => $api->needs( self::PERMS ),
			)
		);

		// Ohne Anmeldung: Der einmalige Schlüssel ist die Berechtigung (siehe upload()).
		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/modell-upload',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'upload' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Hat der Schlüssel die richtige Form? Reine Regel.
	 *
	 * @param mixed $token Schlüssel.
	 * @return bool
	 */
	public static function valid_token( $token ) {
		return is_string( $token ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/', $token );
	}

	/**
	 * Name des Eintrags zum Schlüssel. Enthält nur die Prüfsumme.
	 *
	 * @param string $token Schlüssel.
	 * @return string
	 */
	public static function store_key( $token ) {
		return 'lw16_3mf_link_' . hash( 'sha256', (string) $token );
	}

	/**
	 * Darf an diese Revision hochgeladen werden? Reine Regel.
	 *
	 * @param array|null $revision   Revision.
	 * @param int        $article_id Artikel, zu dem sie gehören muss.
	 * @param bool       $replace    Vorhandene Datei ersetzen?
	 * @return string Fehlertext oder leer.
	 */
	public static function refusal( $revision, $article_id, $replace ) {
		if ( ! is_array( $revision ) || $article_id < 1 || (int) $revision['article_id'] !== (int) $article_id ) {
			return __( 'Diese Revision gibt es nicht an diesem Produkt.', 'lindenweg16' );
		}

		if ( ! empty( $revision['is_active'] ) ) {
			return __( 'Diese Revision ist aktiv. Über den Upload-Link gehen nur inaktive Revisionen.', 'lindenweg16' );
		}

		if ( ! empty( $revision['model_file'] ) && ! $replace ) {
			return __( 'An dieser Revision hängt schon eine Datei. Zum Ersetzen „ersetzen: true“ mitschicken.', 'lindenweg16' );
		}

		return '';
	}

	/**
	 * Link holen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function create( WP_REST_Request $request ) {
		$article = (int) $request['id'];
		$rid     = (int) $request['rid'];
		$params  = (array) $request->get_json_params();
		$replace = isset( $params['ersetzen'] ) && true === $params['ersetzen'];
		$error   = self::refusal( RevisionRepository::find( $rid ), $article, $replace );

		if ( '' !== $error ) {
			return self::answer( $error, 409 );
		}

		$token  = bin2hex( random_bytes( 32 ) );
		$stored = set_transient(
			self::store_key( $token ),
			array(
				'article'  => $article,
				'revision' => $rid,
				'replace'  => $replace,
				'user'     => get_current_user_id(),
				'expires'  => time() + self::TTL,
			),
			self::TTL
		);

		if ( ! $stored ) {
			return self::answer( __( 'Der Upload-Link konnte nicht angelegt werden. Bitte noch einmal versuchen.', 'lindenweg16' ), 500 );
		}

		AuditLog::record( 'modell_upload_link', 'article_revisions', $rid, array( 'artikel' => $article, 'ersetzen' => $replace ) );

		return new WP_REST_Response(
			array(
				'ok'           => true,
				'message'      => __( 'Upload-Link angelegt. Er gilt einmal und 10 Minuten lang.', 'lindenweg16' ),
				'url'          => rest_url( RestApi::NAMESPACE_V1 . '/erp/modell-upload' ),
				'kopfzeile'    => self::HEADER,
				'schluessel'   => $token,
				'feld'         => 'model',
				'gueltig_sek'  => self::TTL,
			),
			201
		);
	}

	/**
	 * Datei annehmen (multipart, Feld „model“, Schlüssel in der Kopfzeile).
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function upload( WP_REST_Request $request ) {
		$link = self::redeem( $request->get_header( self::HEADER ) );

		if ( ! $link ) {
			return self::answer( __( 'Der Upload-Link ist ungültig, abgelaufen oder schon benutzt.', 'lindenweg16' ), 403 );
		}

		foreach ( self::PERMS as $perm ) {
			if ( ! Access::can( $perm, $link['user'] ) ) {
				return self::answer( __( 'Das Konto hinter diesem Upload-Link darf keine Dateien mehr hinterlegen.', 'lindenweg16' ), 403 );
			}
		}

		// Seit dem Anlegen kann die Revision aktiv geworden sein.
		$revision = RevisionRepository::find( $link['revision'] );
		$error    = self::refusal( $revision, $link['article'], $link['replace'] );

		if ( '' !== $error ) {
			return self::answer( $error, 409 );
		}

		// Ab hier unter dem Konto, das den Link geholt hat: So steht es im Protokoll.
		wp_set_current_user( $link['user'] );

		$files = $request->get_file_params();

		return Produkt::store_model( $revision, isset( $files['model'] ) ? $files['model'] : null );
	}

	/**
	 * Schlüssel einlösen. Er ist danach verbraucht, auch wenn der Upload scheitert.
	 *
	 * @param mixed $token Schlüssel aus der Kopfzeile.
	 * @return array|null {article, revision, replace, user} oder null.
	 */
	protected static function redeem( $token ) {
		if ( ! self::valid_token( $token ) ) {
			return null;
		}

		$key  = self::store_key( $token );
		$link = get_transient( $key );

		// Nur wer den Eintrag wirklich löscht, darf weiter: Zwei gleichzeitige
		// Anfragen können denselben Schlüssel so nicht beide einlösen.
		if ( ! is_array( $link ) || ! delete_transient( $key ) || time() >= (int) $link['expires'] ) {
			return null;
		}

		return array(
			'article'  => (int) $link['article'],
			'revision' => (int) $link['revision'],
			'replace'  => (bool) $link['replace'],
			'user'     => (int) $link['user'],
		);
	}

	/**
	 * Fehlerantwort.
	 *
	 * @param string $message Text.
	 * @param int    $status  HTTP-Status.
	 * @return WP_REST_Response
	 */
	protected static function answer( $message, $status ) {
		return new WP_REST_Response( array( 'ok' => false, 'message' => $message ), $status );
	}
}
