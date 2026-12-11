<?php
/**
 * Bilder per JSON in die Mediathek legen – für den Claude-Zugang.
 *
 * Der Claude-Zugang (MCP, Werkzeug `rest_schreiben`) schickt nur JSON, keine
 * Dateien. Diese Route nimmt ein Bild deshalb auf zwei Wegen an:
 *
 * - `quelle_url`: Der Server lädt das Bild selbst. Erlaubt sind nur Adressen
 *   aus `QUELLEN` (Standard: der Branch-Inhalt des Plugin-Repositorys auf
 *   raw.githubusercontent.com). So muss das Bild nicht durch das Gespräch.
 * - `inhalt_base64`: Das Bild steckt Base64-kodiert im JSON (für kleine Bilder).
 *
 * Antwort: Attachment-ID und Adresse. Produkten ordnet man das Bild danach
 * über wc/v3/products (images mit id) zu. Dasselbe Bild zweimal hochgeladen
 * ergibt keinen Doppelgänger: Die Route erkennt es an der SHA-1-Prüfsumme.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\RestApi;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Route erp/medien/import.
 */
class MedienImport {

	/**
	 * Höchstgröße je Bild (Byte), wie beim Foto-Upload in der Produktakte.
	 */
	const MAX_BYTES = 15728640;

	/**
	 * Höchstgröße für Base64-Inhalt nach dem Dekodieren (Byte).
	 */
	const MAX_BASE64_BYTES = 5242880;

	/**
	 * Erlaubte Quellen: Adress-Anfänge (https, ohne Port und Zugangsdaten).
	 * Erweiterbar über den Filter `lw16_medien_import_quellen`.
	 */
	const QUELLEN = array(
		'https://raw.githubusercontent.com/Marfinho/woocommerce-erp/',
	);

	/**
	 * Erlaubte Bildtypen: Endung => MIME-Typ.
	 */
	const TYPES = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'webp' => 'image/webp',
	);

	/**
	 * Meta-Schlüssel der Prüfsumme.
	 */
	const META_SHA1 = '_lw16_import_sha1';

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api REST-Zugang (Rechteprüfung).
	 */
	public static function register( RestApi $api ) {
		$edit = $api->needs( array( 'fertigung.artikel', 'fertigung.stammdaten.edit' ) );

		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/medien/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'import' ),
				'permission_callback' => static function () use ( $edit ) {
					return $edit() && current_user_can( 'upload_files' );
				},
			)
		);
	}

	/**
	 * Bild importieren.
	 *
	 * @param WP_REST_Request $request JSON: quelle_url | inhalt_base64, dateiname, alt_text, titel, produkt_id.
	 * @return WP_REST_Response
	 */
	public static function import( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		if ( ! $params ) {
			$params = (array) $request->get_body_params();
		}

		$url    = isset( $params['quelle_url'] ) ? trim( (string) $params['quelle_url'] ) : '';
		$base64 = isset( $params['inhalt_base64'] ) ? (string) $params['inhalt_base64'] : '';
		$given  = isset( $params['dateiname'] ) ? (string) $params['dateiname'] : '';

		if ( ( '' === $url ) === ( '' === $base64 ) ) {
			return self::fail( __( 'Bitte genau eins angeben: quelle_url oder inhalt_base64.', 'lindenweg16' ) );
		}

		if ( '' !== $url ) {
			if ( ! self::allowed_source( $url, self::sources() ) ) {
				return self::fail( sprintf( /* translators: %s: erlaubte Adress-Anfänge. */ __( 'Diese Quelle ist nicht erlaubt. Erlaubt sind Adressen, die so beginnen: %s', 'lindenweg16' ), implode( ', ', self::sources() ) ) );
			}
			$bytes = self::download( $url );
			if ( is_wp_error( $bytes ) ) {
				return self::fail( $bytes->get_error_message() );
			}
			$name = self::filename( $given, $url );
		} else {
			$bytes = self::decode_base64( $base64, self::MAX_BASE64_BYTES );
			if ( null === $bytes ) {
				return self::fail( sprintf( /* translators: %d: Höchstgröße in MB. */ __( 'inhalt_base64 ist kein gültiges Base64 oder größer als %d MB.', 'lindenweg16' ), (int) ( self::MAX_BASE64_BYTES / 1048576 ) ) );
			}
			if ( '' === trim( $given ) ) {
				return self::fail( __( 'Bei inhalt_base64 bitte auch dateiname angeben, z. B. foto.jpg.', 'lindenweg16' ) );
			}
			$name = self::filename( $given, '' );
		}

		if ( '' === $name ) {
			return self::fail( __( 'Der Dateiname braucht die Endung .jpg, .jpeg, .png oder .webp.', 'lindenweg16' ) );
		}

		$type = self::sniff_type( $bytes );
		if ( null === $type || self::TYPES[ strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ] !== $type ) {
			return self::fail( sprintf( /* translators: %s: Dateiname. */ __( '„%s“ ist kein JPG-, PNG- oder WebP-Bild, oder Endung und Inhalt passen nicht zusammen.', 'lindenweg16' ), $name ) );
		}

		$alt    = isset( $params['alt_text'] ) ? sanitize_text_field( (string) $params['alt_text'] ) : '';
		$title  = isset( $params['titel'] ) ? sanitize_text_field( (string) $params['titel'] ) : '';
		$parent = isset( $params['produkt_id'] ) ? absint( $params['produkt_id'] ) : 0;
		if ( $parent && ! get_post( $parent ) ) {
			return self::fail( __( 'produkt_id gibt es nicht.', 'lindenweg16' ), 404 );
		}

		$sha1     = sha1( $bytes );
		$existing = self::find_by_sha1( $sha1 );
		if ( $existing ) {
			if ( '' !== $alt ) {
				update_post_meta( $existing, '_wp_attachment_image_alt', $alt );
			}
			return new WP_REST_Response( self::answer( $existing, strlen( $bytes ), true, __( 'Dieses Bild liegt schon in der Mediathek.', 'lindenweg16' ) ), 200 );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = wp_tempnam( $name );
		if ( ! $tmp || false === file_put_contents( $tmp, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return self::fail( __( 'Die Datei ließ sich auf dem Server nicht zwischenspeichern.', 'lindenweg16' ), 500 );
		}

		$file = array(
			'name'     => $name,
			'type'     => $type,
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => strlen( $bytes ),
		);
		$id   = media_handle_sideload( $file, $parent, '' !== $title ? $title : null );

		if ( is_wp_error( $id ) ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return self::fail( sprintf( /* translators: %s: Fehlermeldung von WordPress. */ __( 'WordPress hat das Bild nicht angenommen: %s', 'lindenweg16' ), $id->get_error_message() ), 500 );
		}

		$id = (int) $id;
		update_post_meta( $id, self::META_SHA1, $sha1 );
		if ( '' !== $url ) {
			update_post_meta( $id, '_lw16_import_quelle', esc_url_raw( $url ) );
		}
		if ( '' !== $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}

		\Lindenweg16\Modules\Betrieb\BetriebAudit::record(
			'create',
			'medien',
			$id,
			null,
			array(
				'datei'  => $name,
				'quelle' => '' !== $url ? $url : 'base64',
				'bytes'  => strlen( $bytes ),
			),
			__( 'Bild in die Mediathek importiert', 'lindenweg16' )
		);

		return new WP_REST_Response( self::answer( $id, strlen( $bytes ), false, __( 'Bild in der Mediathek.', 'lindenweg16' ) ), 201 );
	}

	/**
	 * Erlaubte Quellen samt Filter.
	 *
	 * @return string[]
	 */
	protected static function sources() {
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'lw16_medien_import_quellen', self::QUELLEN ) ) ) );
	}

	/**
	 * Bild von einer erlaubten Adresse laden.
	 *
	 * @param string $url Adresse.
	 * @return string|\WP_Error Inhalt oder Fehler.
	 */
	protected static function download( $url ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 30,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES + 1,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'lw16_medien_import', sprintf( /* translators: %s: Fehlermeldung. */ __( 'Das Bild ließ sich nicht laden: %s', 'lindenweg16' ), $response->get_error_message() ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new \WP_Error( 'lw16_medien_import', sprintf( /* translators: %d: HTTP-Status. */ __( 'Die Quelle antwortet mit Status %d. Stimmt die Adresse?', 'lindenweg16' ), $code ) );
		}

		$body = (string) wp_remote_retrieve_body( $response );
		if ( '' === $body ) {
			return new \WP_Error( 'lw16_medien_import', __( 'Die Quelle lieferte eine leere Datei.', 'lindenweg16' ) );
		}
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return new \WP_Error( 'lw16_medien_import', __( 'Das Bild ist größer als 15 MB. Bitte verkleinern.', 'lindenweg16' ) );
		}

		return $body;
	}

	/**
	 * Vorhandenes Bild mit derselben Prüfsumme.
	 *
	 * @param string $sha1 Prüfsumme.
	 * @return int Attachment-ID oder 0.
	 */
	protected static function find_by_sha1( $sha1 ) {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::META_SHA1, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $sha1, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Antwort.
	 *
	 * @param int    $id      Attachment-ID.
	 * @param int    $bytes   Größe.
	 * @param bool   $known   Schon vorhanden?
	 * @param string $message Meldung.
	 * @return array
	 */
	protected static function answer( $id, $bytes, $known, $message ) {
		return array(
			'ok'                => true,
			'message'           => $message,
			'attachment_id'     => (int) $id,
			'url'               => (string) wp_get_attachment_url( $id ),
			'dateiname'         => basename( (string) get_attached_file( $id ) ),
			'alt_text'          => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'bytes'             => (int) $bytes,
			'bereits_vorhanden' => (bool) $known,
		);
	}

	/**
	 * Fehlerantwort.
	 *
	 * @param string $message Text.
	 * @param int    $status  HTTP-Status.
	 * @return WP_REST_Response
	 */
	protected static function fail( $message, $status = 422 ) {
		return new WP_REST_Response( array( 'ok' => false, 'message' => $message ), $status );
	}

	/* ------------------------------------------------------------------
	 * Reine Regeln (ohne WordPress, getestet in MedienImportTest)
	 * ------------------------------------------------------------------ */

	/**
	 * Ist die Adresse erlaubt? https, kein Port, keine Zugangsdaten, kein „..“,
	 * und sie beginnt mit einem der erlaubten Anfänge.
	 *
	 * @param string   $url      Adresse.
	 * @param string[] $prefixes Erlaubte Anfänge.
	 * @return bool
	 */
	public static function allowed_source( $url, array $prefixes ) {
		$url = (string) $url;

		if ( '' === $url || preg_match( '/[\s\\\\]/', $url ) || false !== strpos( $url, '..' ) || false !== stripos( $url, '%2e' ) || false !== stripos( $url, '%2f' ) ) {
			return false;
		}

		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}

		$normalized = 'https://' . strtolower( $parts['host'] ) . ( isset( $parts['path'] ) ? $parts['path'] : '/' );

		foreach ( $prefixes as $prefix ) {
			$p = parse_url( (string) $prefix ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			if ( ! is_array( $p ) || empty( $p['host'] ) ) {
				continue;
			}
			$want = 'https://' . strtolower( $p['host'] ) . ( isset( $p['path'] ) ? $p['path'] : '/' );
			if ( '/' !== substr( $want, -1 ) ) {
				$want .= '/';
			}
			if ( 0 === strpos( $normalized, $want ) && strlen( $normalized ) > strlen( $want ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Dateiname: angegebener Name, sonst letzter Teil der Adresse. Nur
	 * Buchstaben, Ziffern, Punkt, Binde- und Unterstrich; Endung muss ein
	 * erlaubter Bildtyp sein.
	 *
	 * @param string $given Angegebener Name.
	 * @param string $url   Quelle (darf leer sein).
	 * @return string Name oder leer, wenn die Endung nicht passt.
	 */
	public static function filename( $given, $url ) {
		$name = trim( (string) $given );
		if ( '' === $name && '' !== (string) $url ) {
			$path = (string) parse_url( (string) $url, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			$name = rawurldecode( basename( $path ) );
		}

		$name = basename( str_replace( '\\', '/', $name ) );
		$name = preg_replace( '/[^A-Za-z0-9._-]+/', '-', $name );
		$name = trim( (string) preg_replace( '/-+/', '-', $name ), '.-' );

		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( '' === $name || ! isset( self::TYPES[ $ext ] ) || '' === pathinfo( $name, PATHINFO_FILENAME ) ) {
			return '';
		}

		return $name;
	}

	/**
	 * Base64 dekodieren, auch mit „data:…;base64,“ davor und Zeilenumbrüchen.
	 *
	 * @param string $data Base64.
	 * @param int    $max  Höchstgröße nach dem Dekodieren.
	 * @return string|null Inhalt oder null bei Fehler bzw. zu groß.
	 */
	public static function decode_base64( $data, $max ) {
		$data = (string) $data;
		if ( preg_match( '#^data:[^,]*;base64,#i', $data, $m ) ) {
			$data = substr( $data, strlen( $m[0] ) );
		}
		$data = preg_replace( '/\s+/', '', $data );

		if ( '' === $data || (int) floor( strlen( $data ) * 3 / 4 ) > (int) $max + 2 ) {
			return null;
		}

		$bytes = base64_decode( $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $bytes || '' === $bytes || strlen( $bytes ) > (int) $max ) {
			return null;
		}

		return $bytes;
	}

	/**
	 * Bildtyp am Inhalt erkennen (Magic Bytes).
	 *
	 * @param string $bytes Inhalt.
	 * @return string|null MIME-Typ oder null.
	 */
	public static function sniff_type( $bytes ) {
		$bytes = (string) $bytes;

		if ( 0 === strncmp( $bytes, "\xFF\xD8\xFF", 3 ) ) {
			return 'image/jpeg';
		}
		if ( 0 === strncmp( $bytes, "\x89PNG\r\n\x1A\n", 8 ) ) {
			return 'image/png';
		}
		if ( strlen( $bytes ) >= 12 && 'RIFF' === substr( $bytes, 0, 4 ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			return 'image/webp';
		}

		return null;
	}
}
