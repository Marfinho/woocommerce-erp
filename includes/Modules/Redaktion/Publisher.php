<?php
/**
 * Zeitplan: freigegebene Beiträge zum Termin veröffentlichen.
 *
 * Instagram braucht zwei Schritte: erst einen „Container“ mit der Datei
 * anlegen, dann veröffentlichen, sobald er fertig verarbeitet ist. Videos
 * brauchen dafür Minuten; deshalb läuft ein Beitrag über mehrere Durchgänge.
 *
 * Gegen doppelte Beiträge: Jeder Statuswechsel gilt nur, wenn der alte Status
 * noch stimmt, und vor dem Veröffentlichen steht der Beitrag auf „sendet“.
 * Bleibt die Antwort aus, wird nicht wiederholt.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Redaktion;

defined( 'ABSPATH' ) || exit;

/**
 * Durchgang alle 5 Minuten.
 */
class Publisher {

	/**
	 * Ein Durchgang.
	 */
	public static function tick() {
		if ( ! Instagram::verbindung()['verbunden'] ) {
			return;
		}

		Instagram::erneuern();
		$jetzt = time();

		foreach ( Store::faellig( gmdate( 'Y-m-d H:i:s', $jetzt ) ) as $b ) {
			$schritt = Rules::schritt( $b['status'], (int) strtotime( $b['termin'] . ' UTC' ), $jetzt );

			if ( 'verpasst' === $schritt ) {
				self::fehler( $b, 'freigegeben', __( 'Termin verpasst. Wähle einen neuen Termin und gib den Beitrag frei.', 'lindenweg16' ) );
			} elseif ( 'start' === $schritt ) {
				self::start( $b );
			} elseif ( 'pruefen' === $schritt ) {
				self::pruefen( $b );
			}
		}

		foreach ( Store::zahlen_faellig() as $b ) {
			$z = Instagram::zahlen( $b['media_id'], $b['art'] );
			Store::aendern(
				$b['id'],
				array(
					'zahlen'       => is_wp_error( $z ) ? $b['zahlen'] : wp_json_encode( $z ),
					'zahlen_stand' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}
	}

	/**
	 * Container anlegen.
	 *
	 * @param array $b Beitrag.
	 */
	protected static function start( array $b ) {
		// Erst beanspruchen: ein zweiter Durchgang legt dann nichts an.
		if ( ! Store::aendern( $b['id'], array( 'status' => 'laeuft', 'container_id' => '' ), 'freigegeben' ) ) {
			return;
		}

		$urls = array();
		foreach ( Rules::medien_ids( $b['medien'] ) as $id ) {
			$url = wp_get_attachment_url( $id );
			if ( ! $url ) {
				self::fehler( $b, 'laeuft', __( 'Eine Datei fehlt in der Mediathek.', 'lindenweg16' ) );
				return;
			}
			$urls[] = array(
				'url'   => $url,
				'video' => 0 === strpos( (string) get_post_mime_type( $id ), 'video/' ),
			);
		}
		if ( ! $urls ) {
			self::fehler( $b, 'laeuft', __( 'Es fehlt eine Datei.', 'lindenweg16' ) );
			return;
		}

		if ( 'karussell' === $b['art'] ) {
			$kinder = array();
			foreach ( $urls as $u ) {
				$p      = $u['video'] ? array( 'media_type' => 'VIDEO', 'video_url' => $u['url'] ) : array( 'image_url' => $u['url'] );
				$kind   = Instagram::container( $p + array( 'is_carousel_item' => 'true' ) );
				if ( is_wp_error( $kind ) ) {
					self::fehler( $b, 'laeuft', $kind->get_error_message() );
					return;
				}
				$kinder[] = $kind;
			}
			$params = array( 'media_type' => 'CAROUSEL', 'children' => implode( ',', $kinder ), 'caption' => $b['text'] );
		} else {
			$u      = $urls[0];
			$params = $u['video'] ? array( 'video_url' => $u['url'] ) : array( 'image_url' => $u['url'] );
			if ( 'story' === $b['art'] ) {
				$params['media_type'] = 'STORIES';
			} else {
				if ( 'reel' === $b['art'] ) {
					$params['media_type'] = 'REELS';
				}
				$params['caption'] = $b['text'];
			}
		}

		$container = Instagram::container( $params );
		if ( is_wp_error( $container ) ) {
			self::fehler( $b, 'laeuft', $container->get_error_message() );
			return;
		}

		Store::aendern( $b['id'], array( 'container_id' => $container ), 'laeuft' );
	}

	/**
	 * Fertigen Container veröffentlichen.
	 *
	 * @param array $b Beitrag.
	 */
	protected static function pruefen( array $b ) {
		$alter = time() - (int) strtotime( $b['geaendert'] . ' UTC' );

		if ( '' === $b['container_id'] ) {
			if ( $alter > 15 * MINUTE_IN_SECONDS ) {
				self::fehler( $b, 'laeuft', __( 'Das Hochladen wurde unterbrochen. Gib den Beitrag neu frei.', 'lindenweg16' ) );
			}
			return;
		}

		$status = Instagram::status( $b['container_id'] );
		if ( is_wp_error( $status ) || 'IN_PROGRESS' === $status ) {
			if ( $alter > HOUR_IN_SECONDS ) {
				self::fehler( $b, 'laeuft', __( 'Instagram hat die Datei nach 1 Stunde nicht verarbeitet.', 'lindenweg16' ) );
			}
			return;
		}
		if ( 'FINISHED' !== $status ) {
			self::fehler( $b, 'laeuft', __( 'Instagram konnte die Datei nicht verarbeiten. Prüfe Format und Länge.', 'lindenweg16' ) );
			return;
		}

		if ( ! Store::aendern( $b['id'], array( 'status' => 'sendet' ), 'laeuft' ) ) {
			return;
		}

		$media = Instagram::veroeffentlichen( $b['container_id'] );
		if ( is_wp_error( $media ) ) {
			self::fehler( $b, 'sendet', $media->get_error_message() . ' ' . __( 'Prüfe auf Instagram, ob der Beitrag doch erschienen ist.', 'lindenweg16' ) );
			return;
		}

		Store::aendern(
			$b['id'],
			array(
				'status'          => 'veroeffentlicht',
				'media_id'        => $media,
				'veroeffentlicht' => gmdate( 'Y-m-d H:i:s' ),
				'fehler'          => '',
			),
			'sendet'
		);
	}

	/**
	 * Beitrag auf „Fehler“ setzen.
	 *
	 * @param array  $b    Beitrag.
	 * @param string $von  Erwarteter Status.
	 * @param string $text Meldung.
	 */
	protected static function fehler( array $b, $von, $text ) {
		Store::aendern( $b['id'], array( 'status' => 'fehler', 'fehler' => mb_substr( $text, 0, 255 ) ), $von );
	}
}
