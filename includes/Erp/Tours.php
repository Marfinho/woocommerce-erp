<?php
/**
 * Geführte Touren durch die ERP-Oberfläche.
 *
 * Eine Tour ist eine Folge von Schritten auf den echten Seiten. Jeder Schritt
 * zeigt auf einen festen Anker (`data-tour="…"` in assets/erp), nie auf eine
 * CSS-Klasse – so überlebt die Tour Umbauten am Aussehen. Ob jeder Anker noch
 * existiert, prüft `tests/TourenTest.php` im CI.
 *
 * Arten eines Schritts:
 *   zeigen – erklären, weiter mit „Weiter“,
 *   tun    – die Person klickt selbst auf das markierte Element, dann geht es weiter,
 *   sperre – nur zeigen: Ein Klick darauf ist während der Tour gesperrt
 *            (z. B. „Label erzeugen“ kostet Porto, „Versendet“ schreibt dem Kunden).
 *
 * `seite` ist die Adresse nach dem # ohne „#/“ (z. B. `seite/picken`,
 * `bestellung/*` für jede Bestellung). Fehlt sie am Schritt, gilt die des
 * vorigen Schritts bzw. `start` der Tour. Eine Tour erscheint nur, wer die
 * Seite `recht_seite` in seiner Navigation hat.
 *
 * Der Stand je Person liegt in den Benutzer-Metadaten (`META`).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Tour-Definitionen und Stand je Person.
 */
class Tours {

	/** Benutzer-Metadaten: Kennung => [status, at, schritt]. */
	const META = 'lw16_erp_touren';

	/** Erlaubte Zustände; „neu“ löscht den Eintrag. */
	const STATUS = array( 'fertig', 'abgebrochen', 'ausgeblendet', 'neu' );

	/** Erlaubte Arten eines Schritts. */
	const ARTEN = array( 'zeigen', 'tun', 'sperre' );

	/**
	 * Alle Touren.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function definitions() {
		return array(
			array(
				'id'          => 'oberflaeche',
				'titel'       => __( 'Die Oberfläche kennenlernen', 'lindenweg16' ),
				'kurz'        => __( 'Bereiche, Suche, „Dein Nächstes“ und dein Profil – der Rundgang für den ersten Tag.', 'lindenweg16' ),
				'minuten'     => 2,
				'start'       => 'start',
				'recht_seite' => '',
				'kapitel'     => 'oberflaeche',
				'schritte'    => array(
					array(
						'ziel'  => array( 'navigation' ),
						'titel' => __( 'Die Bereiche', 'lindenweg16' ),
						'text'  => __( 'Hier wechselst du zwischen den Bereichen wie Verkauf, Fertigung oder Lager. Am Handy stehen sie unten. Du siehst nur, wofür du ein Recht hast.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'suche' ),
						'titel' => __( 'Schneller: suchen statt klicken', 'lindenweg16' ),
						'text'  => __( 'Mit Strg K (am Mac ⌘K) oder der Taste / springst du zu jeder Seite. Ein paar Buchstaben reichen.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'naechstes' ),
						'titel' => __( 'Dein Nächstes', 'lindenweg16' ),
						'text'  => __( 'Die Startseite zeigt oben die Kennzahlen, darunter Aufträge, Drucker, Montage und Kalender. Im Bereich Drucker steht, was als Nächstes auf dich wartet. Ein Klick bringt dich direkt hin.', 'lindenweg16' ),
					),
					array(
						'ziel'     => array( 'stempeluhr' ),
						'titel'    => __( 'Stempeluhr', 'lindenweg16' ),
						'text'     => __( 'Hier startest und stoppst du deine Arbeitszeit. Läuft die Uhr, steht die Zeit direkt im Knopf.', 'lindenweg16' ),
						'optional' => true,
					),
					array(
						'ziel'  => array( 'profil' ),
						'titel' => __( 'Profil und Einstellungen', 'lindenweg16' ),
						'text'  => __( 'Hell oder Dunkel, Benachrichtigungen aufs Handy, angemeldete Geräte, die geführten Touren und Abmelden findest du hier.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array(),
						'titel' => __( 'Hilfe gibt es jederzeit', 'lindenweg16' ),
						'text'  => __( 'Über dein Profil → „Geführte Touren“ startest du jede Tour neu, auch diese. Die Betriebsanleitung steht unter Verwaltung → Anleitungen.', 'lindenweg16' ),
					),
				),
			),
			array(
				'id'          => 'picken',
				'titel'       => __( 'Bestellung picken', 'lindenweg16' ),
				'kurz'        => __( 'Eine Pickliste öffnen und abarbeiten – mit Scanner oder von Hand.', 'lindenweg16' ),
				'minuten'     => 3,
				'start'       => 'seite/picken',
				'recht_seite' => 'picken',
				'kapitel'     => 'vers-pickliste',
				'schritte'    => array(
					array(
						'ziel'  => array( 'pick-listen' ),
						'titel' => __( 'Eine Liste je Bestellung', 'lindenweg16' ),
						'text'  => __( 'Sobald ein Kunde bezahlt, legt das ERP für seine Bestellung genau eine Pickliste an, sortiert nach Lagerplatz. Du musst nichts erzeugen.', 'lindenweg16' ),
						'fehlt' => __( 'Gerade gibt es keine offene Pickliste. Sobald ein Kunde bezahlt, erscheint hier eine. Die Tour erklärt dir den Ablauf trotzdem.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'pick-liste' ),
						'art'   => 'tun',
						'titel' => __( 'Jetzt du: Liste öffnen', 'lindenweg16' ),
						'text'  => __( 'Klick auf eine Liste. Die Tour wartet auf dich.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'pick-scan' ),
						'titel' => __( 'Scannen', 'lindenweg16' ),
						'text'  => __( 'Ein Handscanner schreibt direkt in dieses Feld. Am Handy nimmst du die Kamera. Passt der Code zu einer offenen Position, wird sie abgehakt.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'pick-platz' ),
						'titel' => __( 'In Laufreihenfolge', 'lindenweg16' ),
						'text'  => __( 'Die Positionen stehen nach Lagerplatz sortiert. Geh sie von oben nach unten ab, dann musst du nie zurück.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'pick-entnommen' ),
						'titel' => __( 'Ohne Code: von Hand', 'lindenweg16' ),
						'text'  => __( 'Hat ein Teil keinen Code, tippst du auf „Entnommen“. Erledigte Positionen rutschen nach unten.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'pick-zurueck' ),
						'titel' => __( 'Fertig mit der Liste', 'lindenweg16' ),
						'text'  => __( 'Hier geht es zurück zu allen Listen. Danach geht es im Versand mit dem Packen weiter – dafür gibt es die Tour „Paket packen und versenden“.', 'lindenweg16' ),
					),
				),
			),
			array(
				'id'          => 'versand',
				'titel'       => __( 'Paket packen und versenden', 'lindenweg16' ),
				'kurz'        => __( 'Vom Versandboard über das Kommissionieren bis zu Label und „Versendet“.', 'lindenweg16' ),
				'minuten'     => 4,
				'start'       => 'seite/versand',
				'recht_seite' => 'versand',
				'kapitel'     => 'vers-packen',
				'schritte'    => array(
					array(
						'ziel'  => array( 'versand-board' ),
						'titel' => __( 'Das Versandboard', 'lindenweg16' ),
						'text'  => __( 'Jede Bestellung wandert von links nach rechts: kommissionieren, packen, Label, versendet. Die Zahl im Kopf jeder Spalte zeigt, was offen ist.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'versand-kommissionieren' ),
						'art'   => 'tun',
						'titel' => __( 'Jetzt du: Bestellung öffnen', 'lindenweg16' ),
						'text'  => __( 'Klick bei einer Bestellung auf „Kommissionieren“. Die Tour wartet auf dich.', 'lindenweg16' ),
						'fehlt' => __( 'Gerade wartet keine Bestellung aufs Kommissionieren. Die nächsten Schritte erklären dir den Ablauf trotzdem.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'kommi-scan' ),
						'seite' => 'bestellung/*',
						'titel' => __( 'Jede Position scannen', 'lindenweg16' ),
						'text'  => __( 'Scanne den Code jeder Position oder tippe ihn ein. Teile ohne Code hakst du von Hand ab. So landet nie ein falscher Artikel im Paket.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'kommi-beileger' ),
						'titel' => __( 'Beileger nicht vergessen', 'lindenweg16' ),
						'text'  => __( 'Karten, Gutscheine und Codes, die ins Paket gehören, stehen hier. Pflicht-Beileger müssen abgehakt sein.', 'lindenweg16' ),
						'optional' => true,
					),
					array(
						'ziel'  => array( 'kommi-fertig' ),
						'titel' => __( 'Kommissioniert', 'lindenweg16' ),
						'text'  => __( 'Erst wenn alles gescannt ist, wird der Knopf aktiv. Dann bucht das ERP den Lagerabgang, und es geht ans Packen.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'versand-label' ),
						'art'   => 'sperre',
						'titel' => __( 'Das Label', 'lindenweg16' ),
						'text'  => __( 'Produkt und Gewicht schlägt das ERP vor, das Label kommt automatisch auf den Drucker. In der Tour ist der Knopf gesperrt, denn jedes Label kostet Porto.', 'lindenweg16' ),
						'fehlt' => __( 'Sobald eine Bestellung kommissioniert ist, erscheint hier das Formular fürs DHL-Label. Produkt und Gewicht schlägt das ERP vor.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'versand-lieferschein' ),
						'titel' => __( 'Lieferschein', 'lindenweg16' ),
						'text'  => __( 'Der Lieferschein öffnet sich in einem neuen Tab zum Drucken und kommt mit ins Paket.', 'lindenweg16' ),
					),
					array(
						'ziel'  => array( 'versand-fertig' ),
						'art'   => 'sperre',
						'titel' => __( 'Versendet', 'lindenweg16' ),
						'text'  => __( 'Liegt das Paket bereit, tippst du auf „Versendet“. Der Kunde bekommt dann seine Sendungsnummer per Mail. In der Tour ist der Knopf gesperrt.', 'lindenweg16' ),
					),
				),
			),
		);
	}

	/**
	 * Eine Tour nach Kennung.
	 *
	 * @param string $id Kennung.
	 * @return array<string, mixed>|null
	 */
	public static function find( $id ) {
		foreach ( self::definitions() as $tour ) {
			if ( $tour['id'] === $id ) {
				return $tour;
			}
		}

		return null;
	}

	/**
	 * Alle Anker, auf die eine Tour zeigt.
	 *
	 * @return array<int, string>
	 */
	public static function anchors() {
		$out = array();

		foreach ( self::definitions() as $tour ) {
			foreach ( $tour['schritte'] as $step ) {
				foreach ( $step['ziel'] as $anchor ) {
					$out[] = $anchor;
				}
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Stand nach einer Meldung – reine Funktion.
	 *
	 * @param mixed  $stand   Bisheriger Stand aus den Metadaten.
	 * @param string $id      Kennung der Tour.
	 * @param string $status  Neuer Zustand (STATUS).
	 * @param int    $schritt Schritt, bei dem die Tour endete (0-basiert).
	 * @param int    $now     Zeitstempel.
	 * @return array<string, array<string, mixed>>|null Null bei unbekannter Tour oder unbekanntem Zustand.
	 */
	public static function update_state( $stand, $id, $status, $schritt, $now ) {
		$tour = self::find( $id );

		if ( null === $tour || ! in_array( $status, self::STATUS, true ) ) {
			return null;
		}

		$stand = self::clean_state( $stand );

		if ( 'neu' === $status ) {
			unset( $stand[ $id ] );
			return $stand;
		}

		// Eine erledigte Tour bleibt erledigt, auch wenn sie später abgebrochen wird.
		if ( 'abgebrochen' === $status && isset( $stand[ $id ] ) && 'fertig' === $stand[ $id ]['status'] ) {
			return $stand;
		}

		$stand[ $id ] = array(
			'status'  => $status,
			'at'      => (int) $now,
			'schritt' => max( 0, min( (int) $schritt, count( $tour['schritte'] ) - 1 ) ),
		);

		return $stand;
	}

	/**
	 * Stand bereinigen: nur bekannte Touren und Zustände.
	 *
	 * @param mixed $stand Rohwert aus den Metadaten.
	 * @return array<string, array<string, mixed>>
	 */
	public static function clean_state( $stand ) {
		$out = array();

		if ( ! is_array( $stand ) ) {
			return $out;
		}

		foreach ( $stand as $id => $row ) {
			if ( ! is_array( $row ) || null === self::find( (string) $id ) ) {
				continue;
			}
			$status = isset( $row['status'] ) ? (string) $row['status'] : '';
			if ( ! in_array( $status, self::STATUS, true ) || 'neu' === $status ) {
				continue;
			}
			$out[ (string) $id ] = array(
				'status'  => $status,
				'at'      => isset( $row['at'] ) ? (int) $row['at'] : 0,
				'schritt' => isset( $row['schritt'] ) ? (int) $row['schritt'] : 0,
			);
		}

		return $out;
	}
}
