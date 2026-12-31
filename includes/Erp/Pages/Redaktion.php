<?php
/**
 * ERP-Seite „Redaktionsplan“: Beiträge für Instagram planen und freigeben.
 *
 * Anlegen und Ändern geht auch über den Schlüssel für Claude. Freigeben,
 * Verbinden und Löschen gehen nur aus der angemeldeten Oberfläche (REST-Nonce
 * der Browser-Sitzung), damit nichts ohne den Menschen erscheint.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Erp\Access;
use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Redaktion\Instagram;
use Lindenweg16\Modules\Redaktion\Rules;
use Lindenweg16\Modules\Redaktion\Store;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Routen des Redaktionsplans.
 */
class Redaktion {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api Schnittstelle.
	 */
	public static function register( RestApi $api ) {
		$needs  = $api->needs( array( 'verkauf.redaktion' ) );
		$mensch = function ( WP_REST_Request $request ) {
			return Access::can( 'verkauf.redaktion' )
				&& false !== wp_verify_nonce( (string) $request->get_header( 'x_wp_nonce' ), 'wp_rest' );
		};
		$route  = function ( $path, $methods, $callback, $permission ) {
			register_rest_route(
				RestApi::NAMESPACE_V1,
				$path,
				array(
					'methods'             => $methods,
					'callback'            => array( __CLASS__, $callback ),
					'permission_callback' => $permission,
				)
			);
		};

		register_rest_route(
			RestApi::NAMESPACE_V1,
			'/erp/redaktion',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'liste' ),
					'permission_callback' => $needs,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'speichern' ),
					'permission_callback' => $needs,
				),
			)
		);
		$route( '/erp/redaktion/(?P<id>\d+)', 'POST', 'speichern', $needs );
		$route( '/erp/redaktion/(?P<id>\d+)/freigeben', 'POST', 'freigeben', $mensch );
		$route( '/erp/redaktion/(?P<id>\d+)/zurueck', 'POST', 'zurueck', $needs );
		$route( '/erp/redaktion/(?P<id>\d+)/loeschen', 'POST', 'loeschen', $mensch );
		$route( '/erp/redaktion/medien', 'POST', 'hochladen', $mensch );
		$route( '/erp/redaktion/verbindung', 'POST', 'verbinden', $mensch );
	}

	/**
	 * Fehlerantwort.
	 *
	 * @param string $message Meldung.
	 * @return WP_REST_Response
	 */
	protected static function nein( $message ) {
		return new WP_REST_Response( array( 'ok' => false, 'message' => $message ), 422 );
	}

	/**
	 * Erfolgsantwort.
	 *
	 * @param string $message Meldung.
	 * @param array  $extra   Weitere Werte.
	 * @return WP_REST_Response
	 */
	protected static function ja( $message, array $extra = array() ) {
		return new WP_REST_Response( array_merge( array( 'ok' => true, 'message' => $message ), $extra ) );
	}

	/**
	 * Beiträge, Arten und Verbindung.
	 *
	 * @return WP_REST_Response
	 */
	public static function liste() {
		$zone  = wp_timezone();
		$lokal = function ( $utc ) use ( $zone ) {
			return $utc ? ( new \DateTime( $utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( $zone )->format( 'Y-m-d\TH:i' ) : '';
		};

		$out = array();
		foreach ( Store::alle() as $b ) {
			$medien = array();
			foreach ( Rules::medien_ids( $b['medien'] ) as $id ) {
				$medien[] = array(
					'id'    => $id,
					'name'  => basename( (string) get_attached_file( $id ) ),
					'url'   => (string) wp_get_attachment_url( $id ),
					'video' => 0 === strpos( (string) get_post_mime_type( $id ), 'video/' ),
				);
			}
			$out[] = array(
				'id'              => (int) $b['id'],
				'art'             => $b['art'],
				'titel'           => $b['titel'],
				'text'            => $b['text'],
				'medien'          => $medien,
				'termin'          => $lokal( $b['termin'] ),
				'status'          => $b['status'],
				'fehler'          => $b['fehler'],
				'veroeffentlicht' => $lokal( $b['veroeffentlicht'] ),
				'zahlen'          => $b['zahlen'] ? json_decode( $b['zahlen'], true ) : null,
			);
		}

		return new WP_REST_Response(
			array(
				'beitraege'  => $out,
				'arten'      => Rules::arten(),
				'verbindung' => Instagram::verbindung(),
				'max_upload' => size_format( wp_max_upload_size() ),
			)
		);
	}

	/**
	 * Anlegen oder ändern. Jede Änderung hebt die Freigabe auf.
	 *
	 * @param WP_REST_Request $request Anfrage (art, titel, text, termin, medien).
	 * @return WP_REST_Response
	 */
	public static function speichern( WP_REST_Request $request ) {
		$id  = (int) $request['id'];
		$alt = $id ? Store::holen( $id ) : null;

		if ( $id && ! $alt ) {
			return self::nein( __( 'Diesen Beitrag gibt es nicht.', 'lindenweg16' ) );
		}
		if ( $alt && in_array( $alt['status'], array( 'laeuft', 'sendet', 'veroeffentlicht' ), true ) ) {
			return self::nein( __( 'Der Beitrag läuft schon oder ist veröffentlicht.', 'lindenweg16' ) );
		}

		$data = array();
		if ( null !== $request['art'] ) {
			if ( ! isset( Rules::arten()[ (string) $request['art'] ] ) ) {
				return self::nein( __( 'Unbekannte Art.', 'lindenweg16' ) );
			}
			$data['art'] = (string) $request['art'];
		}
		if ( null !== $request['titel'] ) {
			$data['titel'] = mb_substr( sanitize_text_field( (string) $request['titel'] ), 0, 190 );
		}
		if ( null !== $request['text'] ) {
			$data['text'] = sanitize_textarea_field( (string) $request['text'] );
		}
		if ( null !== $request['medien'] ) {
			$ids = array_slice( Rules::medien_ids( $request['medien'] ), 0, Rules::MAX_KARUSSEL );
			foreach ( $ids as $mid ) {
				if ( 'attachment' !== get_post_type( $mid ) ) {
					/* translators: %d: ID */
					return self::nein( sprintf( __( 'Die Datei %d gibt es nicht in der Mediathek.', 'lindenweg16' ), $mid ) );
				}
			}
			$data['medien'] = implode( ',', $ids );
		}
		if ( null !== $request['termin'] ) {
			$termin = '' === (string) $request['termin'] ? null : Rules::termin_utc( $request['termin'], wp_timezone() );
			if ( '' !== (string) $request['termin'] && null === $termin ) {
				return self::nein( __( 'Der Termin ist kein gültiges Datum.', 'lindenweg16' ) );
			}
			$data['termin'] = $termin;
		}

		if ( ! $alt && empty( $data['titel'] ) ) {
			return self::nein( __( 'Gib dem Beitrag einen Titel.', 'lindenweg16' ) );
		}

		$data['status']       = 'entwurf';
		$data['freigabe_von'] = 0;
		$data['fehler']       = '';

		if ( $alt ) {
			if ( ! Store::aendern( $id, $data, $alt['status'] ) ) {
				return self::nein( __( 'Der Beitrag hat sich inzwischen geändert. Lade die Seite neu.', 'lindenweg16' ) );
			}
		} else {
			$id = Store::anlegen( $data + array( 'text' => '', 'geaendert' => gmdate( 'Y-m-d H:i:s' ) ) );
			if ( ! $id ) {
				return self::nein( __( 'Speichern hat nicht geklappt.', 'lindenweg16' ) );
			}
		}

		return self::ja( __( 'Gespeichert. Der Beitrag wartet auf deine Freigabe.', 'lindenweg16' ), array( 'id' => $id ) );
	}

	/**
	 * Freigeben.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function freigeben( WP_REST_Request $request ) {
		$b = Store::holen( (int) $request['id'] );
		if ( ! $b || ! in_array( $b['status'], array( 'entwurf', 'fehler' ), true ) ) {
			return self::nein( __( 'Dieser Beitrag kann nicht freigegeben werden.', 'lindenweg16' ) );
		}

		$typen = array();
		foreach ( Rules::medien_ids( $b['medien'] ) as $mid ) {
			$typen[] = (string) get_post_mime_type( $mid );
		}
		$termin = $b['termin'] ? (int) strtotime( $b['termin'] . ' UTC' ) : 0;
		$fehler = Rules::pruefen( $b['art'], (string) $b['text'], $typen, $termin, time() );
		if ( $fehler ) {
			return self::nein( implode( ' ', $fehler ) );
		}

		Store::aendern( $b['id'], array( 'status' => 'freigegeben', 'freigabe_von' => get_current_user_id(), 'fehler' => '' ), $b['status'] );

		$hinweis = Instagram::verbindung()['verbunden'] ? '' : ' ' . __( 'Verbinde noch Instagram, sonst erscheint nichts.', 'lindenweg16' );

		return self::ja( __( 'Freigegeben.', 'lindenweg16' ) . $hinweis );
	}

	/**
	 * Freigabe zurücknehmen.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function zurueck( WP_REST_Request $request ) {
		if ( ! Store::aendern( (int) $request['id'], array( 'status' => 'entwurf', 'freigabe_von' => 0 ), 'freigegeben' ) ) {
			return self::nein( __( 'Der Beitrag läuft schon oder ist nicht freigegeben.', 'lindenweg16' ) );
		}

		return self::ja( __( 'Freigabe zurückgenommen.', 'lindenweg16' ) );
	}

	/**
	 * Aus dem Plan löschen. Der Beitrag auf Instagram bleibt.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response
	 */
	public static function loeschen( WP_REST_Request $request ) {
		$b = Store::holen( (int) $request['id'] );
		if ( ! $b || in_array( $b['status'], array( 'laeuft', 'sendet' ), true ) ) {
			return self::nein( __( 'Dieser Beitrag kann gerade nicht gelöscht werden.', 'lindenweg16' ) );
		}
		Store::loeschen( $b['id'] );

		return self::ja( __( 'Aus dem Plan gelöscht.', 'lindenweg16' ) );
	}

	/**
	 * Datei in die Mediathek laden.
	 *
	 * @param WP_REST_Request $request Anfrage (datei).
	 * @return WP_REST_Response
	 */
	public static function hochladen( WP_REST_Request $request ) {
		$files = $request->get_file_params();
		if ( empty( $files['datei']['tmp_name'] ) ) {
			/* translators: %s: Größe */
			return self::nein( sprintf( __( 'Es kam keine Datei an. Der Server nimmt höchstens %s.', 'lindenweg16' ), size_format( wp_max_upload_size() ) ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$id = media_handle_sideload(
			$files['datei'],
			0,
			null,
			array(
				'post_status' => 'inherit',
			)
		);
		if ( is_wp_error( $id ) ) {
			return self::nein( $id->get_error_message() );
		}

		return self::ja( __( 'Datei hochgeladen.', 'lindenweg16' ), array( 'id' => (int) $id ) );
	}

	/**
	 * Instagram verbinden oder trennen.
	 *
	 * @param WP_REST_Request $request Anfrage (token, trennen).
	 * @return WP_REST_Response
	 */
	public static function verbinden( WP_REST_Request $request ) {
		if ( $request['trennen'] ) {
			Instagram::trennen();

			return self::ja( __( 'Instagram getrennt.', 'lindenweg16' ) );
		}

		$r = Instagram::verbinden( (string) $request['token'] );

		return is_wp_error( $r ) ? self::nein( $r->get_error_message() ) : self::ja( __( 'Instagram verbunden.', 'lindenweg16' ) );
	}
}
