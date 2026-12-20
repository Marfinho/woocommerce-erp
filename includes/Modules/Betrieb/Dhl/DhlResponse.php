<?php
/**
 * Antwort der DHL auswerten.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Dhl;

defined( 'ABSPATH' ) || exit;

/**
 * Aus der Antwort der Schnittstelle wird hier ein Satz, den man am
 * Packtisch lesen kann – reine Logik, damit auch der Fehlerfall prüfbar
 * ist, ohne dass jemand ein Label verschwendet.
 *
 * Die DHL antwortet auf zwei Ebenen: einem Gesamtstatus für den Aufruf
 * und einem eigenen je Sendung. Ein Aufruf kann „207" melden – teilweise
 * erfolgreich – und die Sendung darin trotzdem abgelehnt sein. Wer nur
 * den HTTP-Code prüft, hält so eine Ablehnung für ein Label.
 */
class DhlResponse {

	/**
	 * Antwort zerlegen.
	 *
	 * @param mixed $body      Dekodierter JSON-Rumpf (Array) oder Rohtext.
	 * @param int   $http_code HTTP-Status.
	 * @return array {ok, shipment_no, label_b64, label_url, messages, http}
	 */
	public static function parse( $body, $http_code = 0 ) {
		if ( is_string( $body ) ) {
			$body = json_decode( $body, true );
		}

		$ergebnis = array(
			'ok'          => false,
			'shipment_no' => '',
			'label_b64'   => '',
			'label_url'   => '',
			'messages'    => array(),
			'http'        => (int) $http_code,
		);

		if ( ! is_array( $body ) ) {
			$ergebnis['messages'][] = __( 'Die DHL hat keine lesbare Antwort geschickt.', 'lindenweg16' );

			return $ergebnis;
		}

		$item = isset( $body['items'][0] ) && is_array( $body['items'][0] ) ? $body['items'][0] : array();

		$ergebnis['shipment_no'] = isset( $item['shipmentNo'] ) ? (string) $item['shipmentNo'] : '';
		$ergebnis['label_b64']   = isset( $item['label']['b64'] ) ? (string) $item['label']['b64'] : '';
		$ergebnis['label_url']   = isset( $item['label']['url'] ) ? (string) $item['label']['url'] : '';
		$ergebnis['messages']    = self::messages( $body, $item );

		// Erfolg heißt: eine Sendungsnummer und ein Label. Ohne Label gibt
		// es nichts zu kleben, ohne Nummer nichts zu verfolgen - beides
		// wäre ein halber Vorgang, der später niemandem auffällt.
		$ergebnis['ok'] = '' !== $ergebnis['shipment_no']
			&& ( '' !== $ergebnis['label_b64'] || '' !== $ergebnis['label_url'] )
			&& self::status_ok( isset( $item['sstatus'] ) ? $item['sstatus'] : array() );

		if ( ! $ergebnis['ok'] ) {
			$hinweis = self::http_hint( $ergebnis['http'] );

			if ( '' !== $hinweis ) {
				$ergebnis['messages'][] = $hinweis;
			}
		}

		if ( ! $ergebnis['ok'] && ! $ergebnis['messages'] ) {
			$ergebnis['messages'][] = __( 'Die DHL hat kein Label geliefert und keinen Grund genannt.', 'lindenweg16' );
		}

		return $ergebnis;
	}

	/**
	 * Ist der Status einer Sendung in Ordnung?
	 *
	 * Die DHL zählt hier in HTTP-Manier: 200 ist gut, 207 heißt „mit
	 * Hinweisen" – das Label existiert trotzdem.
	 *
	 * @param mixed $sstatus Statusobjekt der Sendung.
	 * @return bool
	 */
	public static function status_ok( $sstatus ) {
		if ( ! is_array( $sstatus ) ) {
			return true;
		}

		$code = isset( $sstatus['statusCode'] ) ? (int) $sstatus['statusCode'] : 0;

		return 0 === $code || ( $code >= 200 && $code < 300 );
	}

	/**
	 * Meldungen aus allen Ebenen einsammeln.
	 *
	 * @param array $body Antwort.
	 * @param array $item Sendung.
	 * @return array
	 */
	public static function messages( array $body, array $item ) {
		$meldungen = array();

		// Ein abgelehnter Zugang antwortet gar nicht in der Struktur einer
		// Sendung: Kein `items`, kein `status` – der Grund steht flach im
		// Rumpf. Wer nur in die Sendungsstruktur schaut, findet nichts und
		// meldet „kein Grund genannt", obwohl die DHL einen genannt hat.
		$meldungen = array_merge( $meldungen, self::flat_messages( $body ) );

		foreach ( array( isset( $body['status'] ) ? $body['status'] : null, isset( $item['sstatus'] ) ? $item['sstatus'] : null ) as $status ) {
			if ( ! is_array( $status ) ) {
				continue;
			}

			$code = isset( $status['statusCode'] ) ? (int) $status['statusCode'] : 0;

			if ( $code && $code < 300 ) {
				continue;
			}

			foreach ( array( 'detail', 'title' ) as $feld ) {
				if ( ! empty( $status[ $feld ] ) ) {
					$meldungen[] = (string) $status[ $feld ];
					break;
				}
			}
		}

		if ( ! empty( $item['validationMessages'] ) && is_array( $item['validationMessages'] ) ) {
			foreach ( $item['validationMessages'] as $meldung ) {
				if ( ! is_array( $meldung ) ) {
					continue;
				}

				$text  = isset( $meldung['validationMessage'] ) ? (string) $meldung['validationMessage'] : '';
				$feld  = isset( $meldung['property'] ) ? (string) $meldung['property'] : '';

				if ( '' === $text ) {
					continue;
				}

				$meldungen[] = '' === $feld ? $text : $feld . ': ' . $text;
			}
		}

		return array_values( array_unique( array_filter( $meldungen ) ) );
	}

	/**
	 * Gründe einer abgelehnten Stornierung – reine Regel.
	 *
	 * Die Antwort auf „Label stornieren“ trägt den Grund an wechselnden
	 * Stellen: im Kopf, im Status der einzelnen Sendung oder flach im Rumpf.
	 * Anders als bei einem Label zählt hier auch eine Sendungsmeldung mit
	 * Status unter 300: Wurde nichts storniert, ist jede Meldung der Sendung
	 * mehr wert als „kein Grund genannt“. Ein bloßes „ok“ ist keine Meldung.
	 *
	 * @param array $body Antwortrumpf.
	 * @return array
	 */
	public static function void_reasons( array $body ) {
		$item   = isset( $body['items'][0] ) && is_array( $body['items'][0] ) ? $body['items'][0] : array();
		$reasons = self::messages( $body, $item );

		if ( isset( $item['sstatus'] ) && is_array( $item['sstatus'] ) ) {
			foreach ( array( 'detail', 'title', 'message' ) as $field ) {
				if ( isset( $item['sstatus'][ $field ] ) && is_string( $item['sstatus'][ $field ] ) ) {
					$text = trim( $item['sstatus'][ $field ] );

					if ( '' !== $text && 'ok' !== strtolower( $text ) ) {
						$reasons[] = $text;
					}
				}
			}
		}

		$reasons = array_filter(
			$reasons,
			static function ( $text ) {
				return '' !== trim( (string) $text ) && 'ok' !== strtolower( trim( (string) $text ) );
			}
		);

		return array_values( array_unique( $reasons ) );
	}

	/**
	 * Meldungen aus einem Fehlerrumpf ohne Sendungsstruktur.
	 *
	 * Die Schnittstelle und das Gateway davor antworten im Fehlerfall
	 * unterschiedlich: mal nach RFC 7807 mit `title` und `detail`, mal mit
	 * `message`, mal mit einer Liste unter `errors`. Alles davon ist mehr
	 * wert als „kein Grund genannt".
	 *
	 * @param array $body Antwortrumpf.
	 * @return array
	 */
	public static function flat_messages( array $body ) {
		$meldungen = array();

		foreach ( array( 'detail', 'title', 'message', 'error_description', 'error' ) as $feld ) {
			if ( isset( $body[ $feld ] ) && is_string( $body[ $feld ] ) && '' !== $body[ $feld ] ) {
				$meldungen[] = $body[ $feld ];
			}
		}

		if ( isset( $body['errors'] ) && is_array( $body['errors'] ) ) {
			foreach ( $body['errors'] as $fehler ) {
				if ( is_string( $fehler ) ) {
					$meldungen[] = $fehler;
					continue;
				}

				if ( is_array( $fehler ) ) {
					$meldungen = array_merge( $meldungen, self::flat_messages( $fehler ) );
				}
			}
		}

		return $meldungen;
	}

	/**
	 * Was ein HTTP-Status im Klartext bedeutet.
	 *
	 * Eine nackte 401 sagt dem, der am Packtisch steht, nichts. Sie sagt
	 * ihm aber genau, wo er nachsehen muss – wenn es jemand hinschreibt.
	 *
	 * @param int $code HTTP-Status.
	 * @return string Klartext oder leer.
	 */
	public static function http_hint( $code ) {
		$code = (int) $code;

		if ( 0 === $code ) {
			return __( 'Die DHL war nicht erreichbar.', 'lindenweg16' );
		}

		if ( 401 === $code || 403 === $code ) {
			return __( 'Die DHL hat den Zugang abgewiesen (401/403). Prüfe zuerst API-Key und API-Secret der Anwendung – beide stehen bei deiner App auf developer.dhl.com. Im Echtbetrieb kommen Benutzer und Passwort des Geschäftskundenportals dazu; in der Sandbox nicht, dort meldet sich das Plugin mit dem Demo-Zugang der DHL an. Prüfe außerdem, ob der Sandbox-Haken zur gemeinten Umgebung passt.', 'lindenweg16' );
		}

		if ( 400 === $code || 422 === $code ) {
			return __( 'Die DHL hat den Auftrag als fehlerhaft zurückgewiesen (400). Meist stimmt etwas an Adresse, Gewicht oder Abrechnungsnummer nicht.', 'lindenweg16' );
		}

		if ( 429 === $code ) {
			return __( 'Zu viele Anfragen in kurzer Zeit (429). Kurz warten und noch einmal.', 'lindenweg16' );
		}

		if ( $code >= 500 ) {
			/* translators: %d: HTTP-Status. */
			return sprintf( __( 'Die DHL meldet eine Störung auf ihrer Seite (%d). Das liegt nicht an den Daten – später noch einmal.', 'lindenweg16' ), $code );
		}

		if ( $code >= 300 ) {
			/* translators: %d: HTTP-Status. */
			return sprintf( __( 'Unerwartete Antwort der DHL (HTTP %d).', 'lindenweg16' ), $code );
		}

		return '';
	}

	/**
	 * Antwort der Suche nach einer Referenz einordnen.
	 *
	 * „keine“ gilt nur bei einer lesbaren Erfolgsantwort ohne Sendung. Alles
	 * andere (404, 4xx/5xx, unlesbar, Sendung ohne Nummer) ist „unbekannt“:
	 * Der Mensch gleicht im Portal ab, es wird nichts freigegeben.
	 *
	 * @param string $body Rumpf.
	 * @param int    $http Statuscode.
	 * @return array {status, shipment_no, messages}
	 */
	public static function lookup( $body, $http ) {
		$data = json_decode( (string) $body, true );
		$out  = array( 'status' => 'unbekannt', 'shipment_no' => '', 'messages' => array() );

		if ( $http < 200 || $http >= 300 || ! is_array( $data ) || ! isset( $data['items'] ) || ! is_array( $data['items'] ) ) {
			return $out;
		}

		if ( ! $data['items'] ) {
			$out['status'] = 'keine';

			return $out;
		}

		foreach ( $data['items'] as $item ) {
			$nr = is_array( $item ) && isset( $item['shipmentNo'] ) ? trim( (string) $item['shipmentNo'] ) : '';

			if ( '' !== $nr ) {
				$out['status']      = 'gefunden';
				$out['shipment_no'] = $nr;

				return $out;
			}
		}

		return $out;
	}
}
