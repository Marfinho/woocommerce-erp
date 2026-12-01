<?php
/**
 * Reine Regeln des Lager-Hubs – ohne Datenbank und ohne WooCommerce.
 *
 * Maßgeblich ist die Schnittstellenbeschreibung docs/lager-api.md (API 1.0).
 * Alles, was sich ohne Umgebung prüfen lässt, steht hier: Set-Auflösung,
 * Zusammenfassen der Picklisten-Positionen samt Herkunft, Statusübergänge,
 * Reaktion auf Bestelländerungen, ETag, Prüfung der Hub-Buchungen und
 * welche davon den Bestand ändern dürfen. Getestet in tests/LagerHubTest.php.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Betrieb\ComponentConsumption;
use Lindenweg16\Modules\Betrieb\Variants;

/**
 * Regeln ohne Seiteneffekte.
 */
class Regeln {

	/**
	 * Version der Schnittstelle (GET status → api).
	 */
	const API = '1.0';

	/**
	 * Maximale Schachtelungstiefe von Sets in Sets.
	 */
	const MAX_TIEFE = 5;

	/**
	 * Status einer Liste: intern (Tabelle) → Schnittstelle.
	 *
	 * Die Tabelle stammt aus dem Modul Betrieb und kennt „erledigt“; nach
	 * außen heißt es „fertig“.
	 */
	const STATUS_API = array(
		'offen'     => 'offen',
		'in_arbeit' => 'in_arbeit',
		'erledigt'  => 'fertig',
		'fehlmenge' => 'fehlmenge',
		'storniert' => 'storniert',
	);

	/**
	 * Was POST picklisten/{id}/status setzen darf (Start bzw. Abbruch).
	 */
	const STATUS_ENDPUNKT = array( 'in_arbeit', 'offen' );

	/**
	 * Was POST sync für Picklisten setzen darf (Ergebnis).
	 */
	const STATUS_SYNC = array( 'fertig', 'fehlmenge' );

	/**
	 * Von welchem Status aus ein Ziel erreichbar ist (Schnittstellen-Namen).
	 */
	const UEBERGAENGE = array(
		'in_arbeit' => array( 'offen', 'in_arbeit', 'fehlmenge' ),
		'offen'     => array( 'offen', 'in_arbeit' ),
		'fertig'    => array( 'offen', 'in_arbeit', 'fehlmenge' ),
		'fehlmenge' => array( 'offen', 'in_arbeit', 'fehlmenge' ),
	);

	/**
	 * Größte Seite einer Liste.
	 */
	const MAX_LIMIT = 500;

	/**
	 * Höchstzahl je POST sync (sonst 413).
	 */
	const MAX_BUCHUNGEN  = 200;
	const MAX_ORTE       = 500;
	const MAX_PICKLISTEN = 20;

	/**
	 * Fehlercodes der Schnittstelle → HTTP-Status.
	 */
	const CODES = array(
		'lager_ungueltig'        => 400,
		'lager_nicht_gefunden'   => 404,
		'lager_version_konflikt' => 409,
		'lager_zu_gross'         => 413,
		'lager_zu_schnell'       => 429,
		'lager_intern'           => 500,
		'lager_aus'              => 503,
	);

	/* ------------------------------------------------------------------
	 * Status
	 * ---------------------------------------------------------------- */

	/**
	 * Interner Status → Schnittstelle.
	 *
	 * @param string $intern Status in der Tabelle.
	 * @return string
	 */
	public static function status_api( $intern ) {
		return isset( self::STATUS_API[ $intern ] ) ? self::STATUS_API[ $intern ] : (string) $intern;
	}

	/**
	 * Schnittstelle → interner Status ('' bei Unbekanntem).
	 *
	 * @param string $api Status der Schnittstelle.
	 * @return string
	 */
	public static function status_intern( $api ) {
		$found = array_search( (string) $api, self::STATUS_API, true );

		return false === $found ? '' : (string) $found;
	}

	/**
	 * Ist der Übergang erlaubt?
	 *
	 * Gleich bleibend ist erlaubt (Wiederholung nach Timeout). Aus „fertig“
	 * und „storniert“ führt kein Weg heraus.
	 *
	 * @param string $von  Status (Schnittstelle).
	 * @param string $nach Status (Schnittstelle).
	 * @return bool
	 */
	public static function uebergang_erlaubt( $von, $nach ) {
		if ( in_array( $von, array( 'fertig', 'storniert' ), true ) ) {
			return false;
		}

		return isset( self::UEBERGAENGE[ $nach ] ) && in_array( $von, self::UEBERGAENGE[ $nach ], true );
	}

	/**
	 * Was passiert mit einer Liste, wenn sich ihre Bestellung ändert?
	 *
	 * - offen: neu berechnen (geändert) bzw. stornieren (storniert);
	 * - in Arbeit / Fehlmenge: nie still ändern – geändert wird nur markiert,
	 *   storniert setzt die Liste auf storniert und markiert sie;
	 * - fertig / storniert: nichts mehr.
	 *
	 * @param string $status   Status der Liste (Schnittstelle).
	 * @param string $ereignis geaendert oder storniert.
	 * @return string neu_berechnen, stornieren, stornieren_markieren, markieren oder nichts.
	 */
	public static function reaktion( $status, $ereignis ) {
		$storno = 'storniert' === $ereignis;

		switch ( $status ) {
			case 'offen':
				return $storno ? 'stornieren' : 'neu_berechnen';
			case 'in_arbeit':
			case 'fehlmenge':
				return $storno ? 'stornieren_markieren' : 'markieren';
		}

		return 'nichts';
	}

	/**
	 * Ergebnis „fehlmenge“ nur mit mindestens einer Position unter Soll.
	 *
	 * @param array $soll id => menge_soll.
	 * @param array $ist  id => menge_ist (gemeldet).
	 * @return bool
	 */
	public static function fehlmenge_belegt( array $soll, array $ist ) {
		foreach ( $ist as $id => $menge ) {
			if ( isset( $soll[ $id ] ) && (float) $menge < (float) $soll[ $id ] ) {
				return true;
			}
		}

		return false;
	}

	/* ------------------------------------------------------------------
	 * Artikel und Sets
	 * ---------------------------------------------------------------- */

	/**
	 * Ist der Artikel ein Set – wird er beim Verkauf aus Modulen gepackt,
	 * statt selbst gefertigt und gelagert zu werden?
	 *
	 * Ein Set hat Artikel in der Stückliste und entsteht nicht in einem
	 * eigenen Fertigungsschritt (Druck, Montage); es hat deshalb keinen
	 * eigenen Bestand, sondern liegt als Module im Regal.
	 *
	 * @param array $artikel     Zeile aus lw16_articles.
	 * @param bool  $hat_artikel Stückliste enthält Artikel.
	 * @return bool
	 */
	public static function ist_set( array $artikel, $hat_artikel ) {
		if ( ! $hat_artikel ) {
			return false;
		}

		return ! ComponentConsumption::is_produced( (int) $artikel['id'], array( 'articles' => array( (int) $artikel['id'] => $artikel ) ) );
	}

	/**
	 * Typ eines Artikels für den Hub.
	 *
	 * @param array $artikel     Zeile aus lw16_articles.
	 * @param bool  $hat_artikel Stückliste enthält Artikel.
	 * @return string fertig, halbzeug oder set.
	 */
	public static function typ( array $artikel, $hat_artikel = false ) {
		if ( self::ist_set( $artikel, $hat_artikel ) ) {
			return 'set';
		}

		return ! empty( $artikel['sellable'] ) ? 'fertig' : 'halbzeug';
	}

	/**
	 * Wird der Artikel im Regal geführt? Sets nie – sie liegen als Module.
	 *
	 * @param array|null $artikel     Zeile oder null.
	 * @param array      $typen       Lagergeführte Typen aus den Einstellungen.
	 * @param bool       $hat_artikel Stückliste enthält Artikel.
	 * @return bool
	 */
	public static function lagergefuehrt( $artikel, array $typen, $hat_artikel = false ) {
		return is_array( $artikel ) && in_array( self::typ( $artikel, $hat_artikel ), $typen, true );
	}

	/**
	 * Bezeichnung eines Sets für die Herkunft („Set GARAGE“).
	 *
	 * @param int   $set_id Artikel.
	 * @param array $ctx    Kontext mit articles.
	 * @return string
	 */
	public static function set_name( $set_id, array $ctx ) {
		$a    = isset( $ctx['articles'][ (int) $set_id ] ) ? (array) $ctx['articles'][ (int) $set_id ] : array();
		$name = ! empty( $a['name'] ) ? (string) $a['name'] : ( ! empty( $a['sku'] ) ? (string) $a['sku'] : '#' . (int) $set_id );

		return 0 === stripos( $name, 'Set ' ) ? $name : 'Set ' . $name;
	}

	/**
	 * Lagerzeilen weiter auflösen, falls ein Set selbst Sets enthält.
	 *
	 * Eingang sind die Zeilen aus OrderLines::for_item() – die erste Ebene
	 * ist dort schon aufgelöst (dieselbe Regel wie bei der Lagerbuchung).
	 * Ist ein Teil davon wieder ein Set, das beim Verkauf aus seinen Modulen
	 * gepackt wird, geht es hier rekursiv weiter. Die Herkunft bleibt das
	 * äußerste Set, denn das hat der Kunde bestellt.
	 *
	 * @param array $zeilen Zeilen {article_id, color, qty, set_id}.
	 * @param array $ctx    Kontext (articles, bom, groups).
	 * @param int   $order  Bestellung.
	 * @return array Zeilen {article_id, color, qty, aus, order_id}.
	 * @throws \RuntimeException Bei zu tiefer Schachtelung (Zyklus).
	 */
	public static function aufloesen( array $zeilen, array $ctx, $order = 0 ) {
		$out = array();

		foreach ( $zeilen as $z ) {
			$z   = (array) $z;
			$aus = ! empty( $z['set_id'] ) ? self::set_name( (int) $z['set_id'], $ctx ) : 'einzeln';

			self::tiefer( (int) $z['article_id'], (string) $z['color'], (float) $z['qty'], $aus, $ctx, (int) $order, 0, $out );
		}

		return $out;
	}

	/**
	 * Rekursionsschritt.
	 *
	 * @param int    $article Artikel.
	 * @param string $color   Farbe.
	 * @param float  $qty     Menge.
	 * @param string $aus     Herkunft.
	 * @param array  $ctx     Kontext.
	 * @param int    $order   Bestellung.
	 * @param int    $tiefe   Tiefe.
	 * @param array  $out     Ergebnis.
	 * @throws \RuntimeException Bei zu tiefer Schachtelung.
	 */
	protected static function tiefer( $article, $color, $qty, $aus, array $ctx, $order, $tiefe, array &$out ) {
		if ( $qty <= 0 || ! $article ) {
			return;
		}

		// Auf der ersten Ebene hat OrderLines schon gepackt. Ist ein Teil
		// wieder ein Set, das aus Modulen gepackt wird, wird es hier geöffnet.
		if ( Variants::packs_at_sale( $article, $ctx ) && self::hat_artikel_kinder( $article, $ctx ) ) {
			if ( $tiefe + 1 >= self::MAX_TIEFE ) {
				throw new \RuntimeException( 'Set-Schachtelung zu tief (Zyklus?) bei Artikel ' . (int) $article );
			}
			$pack = Variants::pack( $article, $qty, array(), $ctx );
			foreach ( $pack['articles'] as $child => $need ) {
				self::tiefer( (int) $child, $color, (float) $need, $aus, $ctx, $order, $tiefe + 1, $out );
			}
			return;
		}

		$out[] = array(
			'article_id' => (int) $article,
			'color'      => (string) $color,
			'qty'        => (float) $qty,
			'aus'        => (string) $aus,
			'order_id'   => (int) $order,
		);
	}

	/**
	 * Hat der Artikel Artikel (nicht nur Kleinteile) in der Stückliste?
	 *
	 * @param int   $article Artikel.
	 * @param array $ctx     Kontext mit bom.
	 * @return bool
	 */
	public static function hat_artikel_kinder( $article, array $ctx ) {
		foreach ( isset( $ctx['bom'][ $article ] ) ? (array) $ctx['bom'][ $article ] : array() as $row ) {
			$row = (array) $row;
			if ( 'artikel' === ( isset( $row['child_type'] ) ? $row['child_type'] : '' ) && (int) $row['child_id'] !== (int) $article ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Gleiche Artikel in gleicher Farbe zu einer Position zusammenfassen.
	 *
	 * Nur lagergeführte Artikel bleiben stehen. Jede Position trägt ihre
	 * Herkunft je Bestellung: [{order_id, menge, aus}] – daraus entsteht am
	 * Packtisch die Packliste je Bestellung.
	 *
	 * @param array $zeilen   Ergebnis von aufloesen().
	 * @param array $ctx      Kontext mit articles und bom.
	 * @param array $typen    Lagergeführte Typen.
	 * @return array Positionen {article_id, color, qty_required, herkunft: [{order_id, menge, aus}]}.
	 */
	public static function zusammenfassen( array $zeilen, array $ctx, array $typen ) {
		$articles = isset( $ctx['articles'] ) ? $ctx['articles'] : array();
		$pos      = array();

		foreach ( $zeilen as $z ) {
			$id  = (int) $z['article_id'];
			$art = isset( $articles[ $id ] ) ? (array) $articles[ $id ] : null;

			if ( ! self::lagergefuehrt( $art, $typen, self::hat_artikel_kinder( $id, $ctx ) ) ) {
				continue;
			}

			$key = $id . '|' . $z['color'];

			if ( ! isset( $pos[ $key ] ) ) {
				$pos[ $key ] = array(
					'article_id'   => $id,
					'color'        => (string) $z['color'],
					'qty_required' => 0.0,
					'herkunft'     => array(),
				);
			}

			$q  = (float) $z['qty'];
			$hk = (int) $z['order_id'] . '|' . $z['aus'];

			$pos[ $key ]['qty_required'] += $q;
			if ( ! isset( $pos[ $key ]['herkunft'][ $hk ] ) ) {
				$pos[ $key ]['herkunft'][ $hk ] = array(
					'order_id' => (int) $z['order_id'],
					'menge'    => 0.0,
					'aus'      => (string) $z['aus'],
				);
			}
			$pos[ $key ]['herkunft'][ $hk ]['menge'] += $q;
		}

		foreach ( $pos as $key => $p ) {
			$h = array_values( $p['herkunft'] );
			usort(
				$h,
				static function ( $a, $b ) {
					// Je Bestellung erst die Sets, „einzeln“ zuletzt.
					return array( $a['order_id'], 'einzeln' === $a['aus'], $a['aus'] ) <=> array( $b['order_id'], 'einzeln' === $b['aus'], $b['aus'] );
				}
			);
			$pos[ $key ]['herkunft'] = $h;
		}

		$rows = array_values( $pos );

		usort(
			$rows,
			static function ( $a, $b ) use ( $articles ) {
				$sa = isset( $articles[ $a['article_id'] ]['sku'] ) ? (string) $articles[ $a['article_id'] ]['sku'] : '';
				$sb = isset( $articles[ $b['article_id'] ]['sku'] ) ? (string) $articles[ $b['article_id'] ]['sku'] : '';

				return array( $sa, $a['color'] ) <=> array( $sb, $b['color'] );
			}
		);

		return $rows;
	}

	/**
	 * Herkunft als Text: „2 × aus Set GARAGE, 1 × einzeln“ (über alle Bestellungen).
	 *
	 * @param array $herkunft [{order_id, menge, aus}].
	 * @return string
	 */
	public static function herkunft_text( array $herkunft ) {
		$summe = array();
		foreach ( $herkunft as $h ) {
			$summe[ $h['aus'] ] = ( isset( $summe[ $h['aus'] ] ) ? $summe[ $h['aus'] ] : 0 ) + (float) $h['menge'];
		}

		$einzeln = isset( $summe['einzeln'] ) ? $summe['einzeln'] : 0;
		unset( $summe['einzeln'] );
		ksort( $summe );

		$teile = array();
		foreach ( $summe as $label => $menge ) {
			$teile[] = self::zahl( $menge ) . ' × aus ' . $label;
		}
		if ( $einzeln > 0 ) {
			$teile[] = self::zahl( $einzeln ) . ' × einzeln';
		}

		return implode( ', ', $teile );
	}

	/**
	 * Menge ohne überflüssige Nachkommastellen (für Texte).
	 *
	 * @param float $n Zahl.
	 * @return string
	 */
	public static function zahl( $n ) {
		$n = round( (float) $n, 3 );

		return floor( $n ) === $n ? (string) (int) $n : rtrim( rtrim( number_format( $n, 3, ',', '' ), '0' ), ',' );
	}

	/**
	 * Menge für JSON: Stück als ganze Zahl, sonst Dezimalzahl.
	 *
	 * @param float $n Zahl.
	 * @return int|float
	 */
	public static function menge( $n ) {
		$n = round( (float) $n, 3 );

		return floor( $n ) === $n ? (int) $n : $n;
	}

	/* ------------------------------------------------------------------
	 * Lagerorte
	 * ---------------------------------------------------------------- */

	/**
	 * Lagerort lesbar: „A3 · 420 mm, Karton L16-B-000123 (4)“.
	 *
	 * @param array $orte Einträge {behaelter_id, boden?, start_mm?, behaelter_art?, menge?}.
	 * @return string
	 */
	public static function ort_text( array $orte ) {
		$teile = array();

		foreach ( $orte as $o ) {
			$o     = (array) $o;
			$boden = isset( $o['boden'] ) ? trim( (string) $o['boden'] ) : '';
			$start = isset( $o['start_mm'] ) && is_numeric( $o['start_mm'] ) ? (int) $o['start_mm'] . ' mm' : '';
			$art   = isset( $o['behaelter_art'] ) ? trim( (string) $o['behaelter_art'] ) : '';
			$id    = isset( $o['behaelter_id'] ) ? trim( (string) $o['behaelter_id'] ) : '';

			$wo  = implode( ' · ', array_filter( array( $boden, $start ), 'strlen' ) );
			$was = trim( $art . ' ' . $id );
			$txt = implode( ', ', array_filter( array( $wo, $was ), 'strlen' ) );

			if ( '' !== $txt && isset( $o['menge'] ) && is_numeric( $o['menge'] ) ) {
				$txt .= ' (' . self::zahl( $o['menge'] ) . ')';
			}
			if ( '' !== $txt ) {
				$teile[] = $txt;
			}
		}

		return implode( '; ', $teile );
	}

	/**
	 * Orte vom Hub bereinigen (nur bekannte Felder, Länge begrenzt).
	 *
	 * @param mixed $orte Eingabe.
	 * @return array
	 */
	public static function orte_bereinigen( $orte ) {
		$out = array();

		foreach ( is_array( $orte ) ? array_slice( $orte, 0, 50 ) : array() as $o ) {
			if ( ! is_array( $o ) ) {
				continue;
			}
			$e = array();
			foreach ( array( 'behaelter_id', 'boden', 'behaelter_art' ) as $k ) {
				if ( isset( $o[ $k ] ) && is_scalar( $o[ $k ] ) ) {
					$e[ $k ] = substr( self::text( (string) $o[ $k ] ), 0, 64 );
				}
			}
			foreach ( array( 'start_mm', 'menge' ) as $k ) {
				if ( isset( $o[ $k ] ) && is_numeric( $o[ $k ] ) ) {
					$e[ $k ] = 0 + $o[ $k ];
				}
			}
			if ( $e ) {
				$out[] = $e;
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------------
	 * Buchungen des Hubs
	 * ---------------------------------------------------------------- */

	/**
	 * Ist das eine UUID?
	 *
	 * @param mixed $uuid Wert.
	 * @return bool
	 */
	public static function ist_uuid( $uuid ) {
		return is_string( $uuid ) && (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid );
	}

	/**
	 * Art vereinheitlichen. „pick“ ist ein Alias für „kommission“.
	 *
	 * @param mixed $art Eingabe.
	 * @return string '' bei Unbekanntem.
	 */
	public static function art( $art ) {
		$art = is_string( $art ) ? strtolower( trim( $art ) ) : '';
		if ( 'pick' === $art ) {
			return 'kommission';
		}

		return in_array( $art, Einstellungen::ARTEN, true ) ? $art : '';
	}

	/**
	 * Fehler einer Buchung.
	 *
	 * @param string $code    Code.
	 * @param string $message Text.
	 * @return array
	 */
	protected static function nein( $code, $message ) {
		return array(
			'ok'      => false,
			'code'    => $code,
			'message' => $message,
		);
	}

	/**
	 * Eine Buchung prüfen und vereinheitlichen.
	 *
	 * @param mixed $b       Eingabe.
	 * @param array $artikel Bekannte Artikel-IDs (id => true).
	 * @return array {ok: bool, code?, message?, buchung?: array}
	 */
	public static function buchung_pruefen( $b, array $artikel ) {
		if ( ! is_array( $b ) ) {
			return self::nein( 'lager_ungueltig', 'Buchung ist kein Objekt' );
		}
		if ( ! self::ist_uuid( isset( $b['uuid'] ) ? $b['uuid'] : null ) ) {
			return self::nein( 'lager_ungueltig', 'uuid fehlt oder ist keine UUID' );
		}

		$art = self::art( isset( $b['art'] ) ? $b['art'] : '' );
		if ( '' === $art ) {
			return self::nein( 'lager_ungueltig', 'art unbekannt' );
		}

		$id = isset( $b['artikel_id'] ) && is_numeric( $b['artikel_id'] ) ? (int) $b['artikel_id'] : 0;
		if ( ! $id ) {
			return self::nein( 'lager_ungueltig', 'artikel_id fehlt' );
		}
		if ( ! isset( $artikel[ $id ] ) ) {
			return self::nein( 'lager_nicht_gefunden', 'Artikel ' . $id . ' unbekannt' );
		}

		// Mengen sind Stück: ganze Zahlen.
		$m = isset( $b['menge_delta'] ) ? $b['menge_delta'] : null;
		if ( ! is_numeric( $m ) || (float) $m !== floor( (float) $m ) || abs( (float) $m ) > 100000 ) {
			return self::nein( 'lager_ungueltig', 'menge_delta muss eine ganze Zahl sein' );
		}

		$zeit = self::iso_zu_mysql( isset( $b['zeit'] ) ? $b['zeit'] : '' );
		if ( null === $zeit ) {
			return self::nein( 'lager_ungueltig', 'zeit ist kein Zeitpunkt nach ISO 8601' );
		}

		$order = ! empty( $b['order_id'] ) && is_numeric( $b['order_id'] ) ? (int) $b['order_id'] : null;
		if ( 'kommission' === $art && ! $order ) {
			return self::nein( 'lager_ungueltig', 'order_id ist bei kommission Pflicht' );
		}

		return array(
			'ok'      => true,
			'buchung' => array(
				'uuid'         => strtolower( $b['uuid'] ),
				'zeit'         => $zeit,
				'artikel_id'   => $id,
				'farbe'        => isset( $b['farbe'] ) && is_scalar( $b['farbe'] ) ? substr( self::text( (string) $b['farbe'] ), 0, 50 ) : '',
				'menge_delta'  => (int) $m,
				'art'          => $art,
				'behaelter_id' => isset( $b['behaelter_id'] ) && is_scalar( $b['behaelter_id'] ) && '' !== (string) $b['behaelter_id'] ? substr( self::text( (string) $b['behaelter_id'] ), 0, 64 ) : null,
				'pickliste_id' => ! empty( $b['pickliste_id'] ) && is_numeric( $b['pickliste_id'] ) ? (int) $b['pickliste_id'] : null,
				'order_id'     => $order,
				'quelle'       => isset( $b['quelle'] ) && is_scalar( $b['quelle'] ) && '' !== (string) $b['quelle'] ? substr( self::text( (string) $b['quelle'] ), 0, 30 ) : 'hub',
			),
		);
	}

	/**
	 * Ändert die Buchung den Bestand?
	 *
	 * Nie bei „kommission“ (Pick zu einer Bestellung): Den Abgang einer
	 * Bestellung bucht das ERP genau einmal beim Kommissionieren bzw.
	 * Abschließen – sonst wäre er doppelt im Konto. Aus demselben Grund
	 * auch keine andere Art, an der eine Bestellung hängt.
	 *
	 * @param array $b     Geprüfte Buchung.
	 * @param array $arten Arten, die laut Einstellung den Bestand ändern.
	 * @return bool
	 */
	public static function aendert_bestand( array $b, array $arten ) {
		if ( 'kommission' === $b['art'] || ! empty( $b['order_id'] ) ) {
			return false;
		}

		return in_array( $b['art'], $arten, true ) && 0.0 !== (float) $b['menge_delta'];
	}

	/**
	 * Bestandswirksame Buchungen je Artikel und Farbe zusammenfassen.
	 *
	 * Eine Bewegung je Artikel, Farbe und Sync statt einer je Buchung: Das
	 * Konto bleibt lesbar, und der Shop-Bestand wird einmal je Artikel
	 * nachgezogen. Die Einzelbuchungen stehen im Journal lager_buchung.
	 *
	 * @param array $buchungen Geprüfte Buchungen.
	 * @param array $arten     Bestandswirksame Arten.
	 * @return array key => {article_id, color, qty, uuids[], arten[]}
	 */
	public static function bewegungen( array $buchungen, array $arten ) {
		$out = array();

		foreach ( $buchungen as $b ) {
			if ( ! self::aendert_bestand( $b, $arten ) ) {
				continue;
			}

			$key = $b['artikel_id'] . '|' . $b['farbe'];
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'article_id' => (int) $b['artikel_id'],
					'color'      => (string) $b['farbe'],
					'qty'        => 0.0,
					'uuids'      => array(),
					'arten'      => array(),
				);
			}

			$out[ $key ]['qty']               += (float) $b['menge_delta'];
			$out[ $key ]['uuids'][]            = $b['uuid'];
			$out[ $key ]['arten'][ $b['art'] ] = true;
		}

		foreach ( $out as $key => $m ) {
			$out[ $key ]['qty']   = round( $m['qty'], 3 );
			$out[ $key ]['arten'] = array_keys( $m['arten'] );
			if ( 0.0 === $out[ $key ]['qty'] ) {
				unset( $out[ $key ] );
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------------
	 * Zeit, ETag, Seiten
	 * ---------------------------------------------------------------- */

	/**
	 * ISO 8601 → MySQL-Zeit in UTC.
	 *
	 * @param mixed $iso Eingabe.
	 * @return string|null
	 */
	public static function iso_zu_mysql( $iso ) {
		if ( ! is_string( $iso ) || '' === trim( $iso ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}:?\d{2})?$/', trim( $iso ) ) ) {
			return null;
		}

		try {
			$d = new \DateTimeImmutable( trim( $iso ), new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return null;
		}

		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * MySQL-Zeit (UTC) → ISO 8601 mit Z.
	 *
	 * @param string|null $mysql Zeit.
	 * @return string|null
	 */
	public static function mysql_zu_iso( $mysql ) {
		if ( ! $mysql || '0000-00-00 00:00:00' === $mysql ) {
			return null;
		}

		return str_replace( ' ', 'T', substr( (string) $mysql, 0, 19 ) ) . 'Z';
	}

	/**
	 * Jetzt als ISO 8601 in UTC.
	 *
	 * @return string
	 */
	public static function jetzt_iso() {
		return gmdate( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * ETag aus dem Stand und den Parametern der Anfrage.
	 *
	 * @param array $teile Bestandteile (Stand, Anzahl, Parameter …).
	 * @return string In Anführungszeichen.
	 */
	public static function etag( array $teile ) {
		return '"' . substr( md5( self::json( $teile ) ), 0, 20 ) . '"';
	}

	/**
	 * Passt If-None-Match auf den ETag?
	 *
	 * @param string $kopf If-None-Match.
	 * @param string $etag ETag.
	 * @return bool
	 */
	public static function etag_passt( $kopf, $etag ) {
		$kopf = trim( (string) $kopf );

		if ( '' === $kopf ) {
			return false;
		}
		if ( '*' === $kopf ) {
			return true;
		}

		foreach ( explode( ',', $kopf ) as $tag ) {
			$tag = trim( $tag );
			if ( 0 === strpos( $tag, 'W/' ) ) {
				$tag = substr( $tag, 2 );
			}
			if ( $tag === $etag ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Limit begrenzen (1 … 500, Vorgabe 500).
	 *
	 * @param mixed $limit Eingabe.
	 * @return int
	 */
	public static function limit( $limit ) {
		$limit = is_numeric( $limit ) ? (int) $limit : self::MAX_LIMIT;

		return max( 1, min( self::MAX_LIMIT, $limit ) );
	}

	/**
	 * Statusfilter der Schnittstelle → interne Status.
	 *
	 * @param mixed $raw Kommagetrennt oder Liste; leer = offen, in_arbeit.
	 * @return string[]
	 */
	public static function status_filter( $raw ) {
		$liste = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		$out   = array();

		foreach ( $liste as $s ) {
			$intern = self::status_intern( trim( (string) $s ) );
			if ( '' !== $intern ) {
				$out[] = $intern;
			}
		}

		return $out ? array_values( array_unique( $out ) ) : array( 'offen', 'in_arbeit' );
	}

	/**
	 * Zu viele Einträge im Bündel? Liefert die Felder, die das Maß sprengen.
	 *
	 * @param array $body Bündel.
	 * @return string[] Leer, wenn alles passt.
	 */
	public static function zu_gross( array $body ) {
		$grenzen = array(
			'buchungen'  => self::MAX_BUCHUNGEN,
			'orte'       => self::MAX_ORTE,
			'picklisten' => self::MAX_PICKLISTEN,
		);
		$out     = array();

		foreach ( $grenzen as $feld => $max ) {
			if ( isset( $body[ $feld ] ) && is_array( $body[ $feld ] ) && count( $body[ $feld ] ) > $max ) {
				$out[] = $feld;
			}
		}

		return $out;
	}

	/**
	 * Freitext säubern (ohne WordPress-Abhängigkeit).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function text( $s ) {
		return trim( preg_replace( '/[\x00-\x1F\x7F<>]/u', '', (string) $s ) );
	}

	/**
	 * JSON – wp_json_encode, wo vorhanden.
	 *
	 * @param mixed $v Wert.
	 * @return string
	 */
	public static function json( $v ) {
		return function_exists( 'wp_json_encode' ) ? (string) wp_json_encode( $v ) : (string) json_encode( $v ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}
