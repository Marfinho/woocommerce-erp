<?php
/**
 * ERP-Seite „Verpackungsetiketten“: A6-Etiketten für Modulkartons und Set-Boxen.
 *
 * Je Artikel Stückzahl wählen, Startfeld auf dem ersten Bogen wählen, dann
 * als PDF speichern oder an den A4-Drucker (Pi-Client) schicken. Texte und
 * EAN je Artikel sind änderbar.
 *
 * Rechte: fertigung.verpackung zum Ansehen und Drucken,
 * fertigung.stammdaten.edit zum Ändern der Texte.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp\Pages;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Erp\Access;
use Lindenweg16\Erp\Kit;
use Lindenweg16\Erp\PackageLabel;
use Lindenweg16\Erp\RestApi;
use Lindenweg16\Modules\Betrieb\ArticleRepository;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrinterRepository;
use Lindenweg16\Modules\Betrieb\PrintQueue\PrintQueueService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Routen erp/verpackungsetiketten/….
 */
class Verpackung {

	/**
	 * Routen anmelden.
	 *
	 * @param RestApi $api REST-Zugang (Rechteprüfung).
	 */
	public static function register( RestApi $api ) {
		$view = $api->needs( array( 'fertigung.verpackung' ) );
		$edit = $api->needs( array( 'fertigung.verpackung', 'fertigung.stammdaten.edit' ) );
		$base = '/erp/verpackungsetiketten';

		$routes = array(
			array( $base, 'GET', 'get', $view ),
			array( $base . '/pdf', 'POST', 'pdf', $view ),
			array( $base . '/drucken', 'POST', 'print_sheets', $view ),
			array( $base . '/texte', 'POST', 'save', $edit ),
			array( $base . '/texte/zuruecksetzen', 'POST', 'reset', $edit ),
		);

		foreach ( $routes as $r ) {
			register_rest_route(
				RestApi::NAMESPACE_V1,
				$r[0],
				array(
					'methods'             => $r[1],
					'callback'            => array( __CLASS__, $r[2] ),
					'permission_callback' => $r[3],
				)
			);
		}
	}

	/**
	 * Artikel, die ein Verpackungsetikett bekommen.
	 *
	 * @return array Artikelnummer => Artikel.
	 */
	protected static function articles() {
		$out = array();
		$ids = self::product_ids();

		foreach ( (array) ArticleRepository::all() as $article ) {
			if ( ! PackageLabel::in_range( $article, $ids ) ) {
				continue;
			}

			$out[ (string) $article['sku'] ] = $article;
		}

		return $out;
	}

	/**
	 * Shop-Produkte in den Kategorien Module und Sets.
	 *
	 * Gutscheine und Kassenprodukte bekommen keinen Karton.
	 *
	 * @return array|null Produkt-ID => true; null ohne WooCommerce.
	 */
	protected static function product_ids() {
		if ( ! function_exists( 'taxonomy_exists' ) || ! taxonomy_exists( 'product_cat' ) ) {
			return null;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'slug'       => PackageLabel::CATEGORIES,
				'fields'     => 'ids',
				'hide_empty' => false,
			)
		);
		$posts = is_array( $terms ) && $terms ? get_objects_in_term( $terms, 'product_cat' ) : array();

		return is_array( $posts ) ? array_fill_keys( array_map( 'intval', $posts ), true ) : array();
	}

	/**
	 * Etiketten aller Artikel.
	 *
	 * @return array Artikelnummer => Felder aus PackageLabel::resolve().
	 */
	protected static function labels() {
		$stored = PackageLabel::stored();
		$out    = array();

		foreach ( self::articles() as $sku => $article ) {
			$out[ $sku ] = PackageLabel::resolve( $sku, (string) $article['name'], $stored );
		}

		return $out;
	}

	/**
	 * JSON-Körper der Anfrage.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return array
	 */
	protected static function body( WP_REST_Request $request ) {
		$params = $request->get_json_params();

		return is_array( $params ) ? $params : (array) $request->get_body_params();
	}

	/**
	 * Etiketten in Druckreihenfolge aus der Auswahl.
	 *
	 * @param array $body Anfrage mit items und start.
	 * @return array|WP_REST_Response Liste der Etiketten oder Fehler.
	 */
	protected static function selection( array $body ) {
		$items  = PackageLabel::clean_items( isset( $body['items'] ) ? $body['items'] : array() );
		$labels = self::labels();
		$out    = array();

		if ( ! $items ) {
			return Kit::fail( __( 'Bitte gib bei mindestens einem Produkt eine Stückzahl ein.', 'lindenweg16' ) );
		}

		if ( array_sum( $items ) > PackageLabel::MAX_LABELS ) {
			/* translators: %d: Höchstzahl. */
			return Kit::fail( sprintf( __( 'Höchstens %d Etiketten auf einmal. Bitte teile den Auftrag.', 'lindenweg16' ), PackageLabel::MAX_LABELS ) );
		}

		foreach ( $items as $sku => $qty ) {
			if ( ! isset( $labels[ $sku ] ) ) {
				/* translators: %s: Artikelnummer. */
				return Kit::fail( sprintf( __( 'Den Artikel %s gibt es hier nicht.', 'lindenweg16' ), $sku ) );
			}

			for ( $i = 0; $i < $qty; $i++ ) {
				$out[] = $labels[ $sku ];
			}
		}

		return $out;
	}

	/**
	 * Seite: Artikel mit Etikett-Texten, Drucker.
	 *
	 * @return WP_REST_Response
	 */
	public static function get() {
		$rows     = array();
		$articles = self::articles();

		foreach ( self::labels() as $sku => $label ) {
			$rows[] = array(
				'sku'     => $sku,
				'article' => (string) $articles[ $sku ]['name'],
				'status'  => (string) $articles[ $sku ]['status'],
				'label'   => $label,
			);
		}

		$kinds = array();
		foreach ( PackageLabel::kinds() as $value => $text ) {
			$kinds[] = array( 'value' => $value, 'label' => $text );
		}

		return new WP_REST_Response(
			array(
				'rows'     => $rows,
				'kinds'    => $kinds,
				'printers' => Verkauf::a4_printers(),
				'can_edit' => Access::can( 'fertigung.stammdaten.edit' ),
				'max'      => PackageLabel::MAX_LABELS,
			)
		);
	}

	/**
	 * PDF herunterladen.
	 *
	 * @param WP_REST_Request $request Anfrage {items, start}.
	 * @return WP_REST_Response
	 */
	public static function pdf( WP_REST_Request $request ) {
		$body   = self::body( $request );
		$labels = self::selection( $body );

		if ( $labels instanceof WP_REST_Response ) {
			return $labels;
		}

		$start = PackageLabel::clean_start( isset( $body['start'] ) ? $body['start'] : 1 );

		return Kit::file_response( 'Verpackungsetiketten-' . gmdate( 'Y-m-d' ) . '.pdf', 'application/pdf', PackageLabel::build( $labels, $start ) );
	}

	/**
	 * An den A4-Drucker schicken.
	 *
	 * @param WP_REST_Request $request Anfrage {items, start, printer}.
	 * @return WP_REST_Response
	 */
	public static function print_sheets( WP_REST_Request $request ) {
		$body   = self::body( $request );
		$labels = self::selection( $body );

		if ( $labels instanceof WP_REST_Response ) {
			return $labels;
		}

		$printer = isset( $body['printer'] ) ? sanitize_key( (string) $body['printer'] ) : '';

		if ( '' === $printer ) {
			$printer = sanitize_key( (string) \Lindenweg16\Core\Settings::get( 'lieferschein_druck_drucker', 'a4' ) );
		}

		if ( ! PrinterRepository::find_by_printer_id( $printer ) ) {
			return Kit::fail( __( 'Diesen Drucker gibt es nicht. Bitte wähle einen aus der Liste.', 'lindenweg16' ) );
		}

		$start  = PackageLabel::clean_start( isset( $body['start'] ) ? $body['start'] : 1 );
		$sheets = count( PackageLabel::sheets( $labels, $start ) );
		$job    = PrintQueueService::enqueue_pdf_labels( $printer, PackageLabel::build( $labels, $start ), 'verpackungsetikett', 210, 297, 'A4' );

		if ( ! $job ) {
			return Kit::fail( __( 'Der Druckauftrag ließ sich nicht anlegen. Bitte noch einmal versuchen.', 'lindenweg16' ), 500 );
		}

		AuditLog::record( 'erp_verpackungsetiketten_gedruckt', 'print_queue_job', $job, array( 'drucker' => $printer, 'etiketten' => count( $labels ), 'bogen' => $sheets ) );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'job'     => $job,
				/* translators: 1: Etiketten, 2: Bogen. */
				'message' => sprintf( __( '%1$d Etiketten auf %2$d Bogen gehen an den Drucker.', 'lindenweg16' ), count( $labels ), $sheets ),
			),
			201
		);
	}

	/**
	 * Texte eines Artikels speichern.
	 *
	 * @param WP_REST_Request $request Anfrage {sku, name, kind, line, load, content, ean}.
	 * @return WP_REST_Response
	 */
	public static function save( WP_REST_Request $request ) {
		$body     = self::body( $request );
		$sku      = isset( $body['sku'] ) ? (string) $body['sku'] : '';
		$articles = self::articles();

		if ( ! isset( $articles[ $sku ] ) ) {
			return Kit::fail( __( 'Diesen Artikel gibt es hier nicht.', 'lindenweg16' ), 404 );
		}

		$clean = PackageLabel::clean( array_filter( $body, 'is_scalar' ) );

		if ( ! $clean['ok'] ) {
			return Kit::fail( $clean['message'] );
		}

		PackageLabel::save( $sku, $clean['data'] );
		AuditLog::record( 'erp_verpackungsetikett_geaendert', 'article', (int) $articles[ $sku ]['id'], $clean['data'] );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => __( 'Etikett gespeichert.', 'lindenweg16' ),
				'label'   => PackageLabel::resolve( $sku, (string) $articles[ $sku ]['name'], PackageLabel::stored() ),
			)
		);
	}

	/**
	 * Texte eines Artikels auf die Vorgabe zurücksetzen.
	 *
	 * @param WP_REST_Request $request Anfrage {sku}.
	 * @return WP_REST_Response
	 */
	public static function reset( WP_REST_Request $request ) {
		$body     = self::body( $request );
		$sku      = isset( $body['sku'] ) ? (string) $body['sku'] : '';
		$articles = self::articles();

		if ( ! isset( $articles[ $sku ] ) ) {
			return Kit::fail( __( 'Diesen Artikel gibt es hier nicht.', 'lindenweg16' ), 404 );
		}

		PackageLabel::reset( $sku );
		AuditLog::record( 'erp_verpackungsetikett_zurueckgesetzt', 'article', (int) $articles[ $sku ]['id'], array() );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => __( 'Etikett steht wieder auf der Vorgabe.', 'lindenweg16' ),
				'label'   => PackageLabel::resolve( $sku, (string) $articles[ $sku ]['name'], PackageLabel::stored() ),
			)
		);
	}
}
