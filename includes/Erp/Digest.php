<?php
/**
 * Täglicher Überblick: alle offenen Punkte einer Person, morgens aufs Handy.
 *
 * Inhalt: die Aufgaben aus „Heute“ (Platten, Montage, Versand, Einkauf,
 * Wartung, Rechnungen, Wiedervorlagen, Belege, Mails) und dazu, was dort nicht
 * steht: fällige Mahnstufen, ablaufende Angebote, Urlaubsanträge, unbestätigte
 * Lieferantenbestellungen, offene Reklamationen und Support-Anfragen, lange
 * unbezahlte Bestellungen, ausverkaufte Artikel, unverbuchte E-Rechnungen,
 * Bank, Nachkauf, Liquidität. Zur Einordnung (nicht als Punkt gezählt): der
 * Vortag, wer heute fehlt und die Wiedervorlagen der nächsten Tage.
 *
 * Jede Person sieht nur, was sie laut Rechten erledigen darf.
 *
 * Zustellung (Einstellungen der Liquiditätsseite, Gruppe „digest“):
 * - push:   als Benachrichtigung an jedes Gerät, auf dem die Art
 *           „Tagesüberblick“ an ist. Ein Tipp öffnet #/ueberblick mit allen
 *           Punkten. Hat niemand ein Gerät angemeldet, geht ersatzweise die Mail.
 * - mail:   wie früher als Mail.
 * - beides: Push und Mail.
 * Der stündliche Lauf schickt einmal am Tag ab der eingestellten Stunde.
 *
 * Die Zusammenstellung der Texte ist eine reine Regel (tests/ErpDigestTest.php).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Betrieb\ContactRepository;

/**
 * Täglicher Überblick.
 */
class Digest {

	/**
	 * Tag des letzten Versands (JJJJ-MM-TT).
	 */
	const OPT_SENT = 'lw16_digest_gesendet';

	/**
	 * Höchstens so viele Zeilen je Abschnitt in Mail und Seite.
	 */
	const MAX_LINES = 15;

	/* ====================================================================
	 * Reine Regeln
	 * ================================================================== */

	/**
	 * Text einer Zeile (Zeilen sind Text oder {text, href}).
	 *
	 * @param mixed $line Zeile.
	 * @return string
	 */
	public static function line_text( $line ) {
		if ( is_array( $line ) ) {
			return isset( $line['text'] ) ? trim( (string) $line['text'] ) : '';
		}
		return trim( (string) $line );
	}

	/**
	 * Abschnitte bereinigen: leere Zeilen und leere Abschnitte fallen weg.
	 *
	 * @param array $sections Liste {title, lines[], href?, info?}.
	 * @return array
	 */
	public static function clean( array $sections ) {
		$out = array();
		foreach ( $sections as $s ) {
			$lines = array();
			foreach ( (array) ( isset( $s['lines'] ) ? $s['lines'] : array() ) as $l ) {
				if ( '' !== self::line_text( $l ) ) {
					$lines[] = $l;
				}
			}
			if ( ! $lines ) {
				continue;
			}
			$out[] = array(
				'title' => (string) $s['title'],
				'lines' => $lines,
				'href'  => isset( $s['href'] ) ? (string) $s['href'] : '',
				'info'  => ! empty( $s['info'] ),
			);
		}
		return $out;
	}

	/**
	 * Zahl der offenen Punkte (Abschnitte zur Einordnung zählen nicht).
	 *
	 * @param array $sections Abschnitte.
	 * @return int
	 */
	public static function count( array $sections ) {
		$n = 0;
		foreach ( self::clean( $sections ) as $s ) {
			if ( ! $s['info'] ) {
				$n += count( $s['lines'] );
			}
		}
		return $n;
	}

	/**
	 * Mailtext aus den Abschnitten.
	 *
	 * @param array  $sections Liste {title, lines[], info?} – leere Abschnitte fallen weg.
	 * @param string $company  Firma.
	 * @param string $url      Adresse des ERP.
	 * @param string $today    Heute (JJJJ-MM-TT).
	 * @return array {subject, body, count}
	 */
	public static function compose( array $sections, $company, $url, $today ) {
		$todo  = array();
		$info  = array();
		$count = self::count( $sections );

		foreach ( self::clean( $sections ) as $s ) {
			$lines = array_map( array( __CLASS__, 'line_text' ), $s['lines'] );
			$text  = $s['title'] . "\n" . implode(
				"\n",
				array_map(
					function ( $l ) {
						return '– ' . $l;
					},
					array_slice( $lines, 0, self::MAX_LINES )
				)
			) . ( count( $lines ) > self::MAX_LINES ? "\n– … " . ( count( $lines ) - self::MAX_LINES ) . ' ' . __( 'weitere', 'lindenweg16' ) : '' );

			if ( $s['info'] ) {
				$info[] = $text;
			} else {
				$todo[] = $text;
			}
		}

		return array(
			/* translators: 1: Firma, 2: Datum, 3: Anzahl. */
			'subject' => sprintf( __( '%1$s · Heute zu tun (%2$s): %3$d Punkte', 'lindenweg16' ), $company, Kit::dmy( $today ), $count ),
			'body'    => $count ? implode( "\n\n", array_merge( $todo, $info ) ) . "\n\n" . __( 'Im ERP:', 'lindenweg16' ) . ' ' . $url : '',
			'count'   => $count,
		);
	}

	/**
	 * Text der Benachrichtigung: Titel mit der Zahl, darunter die ersten Punkte.
	 *
	 * @param array $sections Abschnitte.
	 * @return array {title, body, count}
	 */
	public static function push_text( array $sections ) {
		$count = self::count( $sections );
		$parts = array();
		foreach ( self::clean( $sections ) as $s ) {
			if ( $s['info'] ) {
				continue;
			}
			foreach ( $s['lines'] as $l ) {
				$parts[] = self::line_text( $l );
			}
		}

		$body = '';
		foreach ( $parts as $i => $p ) {
			$next = '' === $body ? $p : $body . ' · ' . $p;
			// Die Benachrichtigung zeigt höchstens 200 Zeichen; der Rest steht auf der Seite.
			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $next ) : strlen( $next ) ) > 170 && '' !== $body ) {
				/* translators: %d: Anzahl. */
				$body .= ' · ' . sprintf( __( '+%d weitere', 'lindenweg16' ), count( $parts ) - $i );
				break;
			}
			$body = $next;
		}

		return array(
			'title' => 1 === $count
				? __( 'Heute: 1 offener Punkt', 'lindenweg16' )
				/* translators: %d: Anzahl. */
				: sprintf( __( 'Heute: %d offene Punkte', 'lindenweg16' ), $count ),
			'body'  => $body,
			'count' => $count,
		);
	}

	/**
	 * Ist jetzt der Moment für den Überblick?
	 *
	 * @param int    $hour  Eingestellte Stunde (0–23).
	 * @param int    $now   Aktuelle Stunde.
	 * @param string $last  Tag des letzten Versands.
	 * @param string $today Heute.
	 * @return bool
	 */
	public static function due( $hour, $now, $last, $today ) {
		return (int) $now >= max( 0, min( 23, (int) $hour ) ) && (string) $last !== (string) $today;
	}

	/**
	 * Zustellweg aus Einstellung und Zahl der Empfänger mit Gerät.
	 *
	 * @param string $kanal   push, mail oder beides.
	 * @param int    $devices Personen mit Gerät und eingeschalteter Art.
	 * @return array {push: bool, mail: bool}
	 */
	public static function channels( $kanal, $devices ) {
		$kanal = in_array( $kanal, array( 'push', 'mail', 'beides' ), true ) ? $kanal : 'push';
		return array(
			'push' => 'mail' !== $kanal,
			// Ohne ein einziges Gerät käme sonst gar nichts an.
			'mail' => 'push' !== $kanal || (int) $devices < 1,
		);
	}

	/* ====================================================================
	 * Abschnitte sammeln
	 * ================================================================== */

	/**
	 * Abschnitte für eine Person.
	 *
	 * @param int $user_id Person (0 = angemeldete).
	 * @return array
	 */
	public static function sections( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$before  = get_current_user_id();

		// Aufgaben und Rechte hängen an der angemeldeten Person.
		if ( $user_id !== $before ) {
			wp_set_current_user( $user_id );
		}
		try {
			$out = self::collect();
		} finally {
			if ( $user_id !== $before ) {
				wp_set_current_user( $before );
			}
		}
		return self::clean( $out );
	}

	/**
	 * Einen Abschnitt bauen, ohne dass ein Fehler den ganzen Überblick kostet.
	 *
	 * @param callable $fn Liefert die Zeilen.
	 * @return array
	 */
	protected static function lines( $fn ) {
		try {
			return (array) call_user_func( $fn );
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * Alle Abschnitte für die angemeldete Person.
	 *
	 * @return array
	 */
	protected static function collect() {
		global $wpdb;

		$today = current_time( 'Y-m-d' );
		$out   = array();

		// Was in „Heute“ steht – mit dem Ziel je Aufgabe.
		$out[] = array(
			'title' => __( 'Heute zu tun', 'lindenweg16' ),
			'href'  => '#/start',
			'lines' => self::lines(
				static function () {
					$lines = array();
					foreach ( Tasks::collect() as $t ) {
						$lines[] = array(
							'text' => trim( $t['title'] . ( '' !== (string) $t['sub'] ? ' – ' . $t['sub'] : '' ) ),
							'href' => isset( $t['href'] ) ? (string) $t['href'] : '',
						);
					}
					return $lines;
				}
			),
		);

		// Mahnungen.
		if ( Access::can( 'finanzen.mahnwesen' ) ) {
			$out[] = array(
				'title' => __( 'Mahnungen fällig', 'lindenweg16' ),
				'href'  => '#/seite/mahnwesen',
				'lines' => self::lines(
					static function () {
						$lines = array();
						foreach ( Pages\Mahnwesen::all_items() as $i ) {
							if ( $i['next_level'] && $i['next_due'] ) {
								/* translators: 1: Stufe, 2: Firma, 3: Nummer, 4: Betrag, 5: Tage. */
								$lines[] = sprintf( __( '%1$s für %2$s (%3$s, %4$s, %5$d Tage überfällig)', 'lindenweg16' ), $i['next_label'], $i['company'], $i['number'], Kit::eur( $i['value'] ), $i['overdue'] );
							}
						}
						return $lines;
					}
				),
			);
		}

		// Angebote, die in den nächsten sieben Tagen ablaufen.
		if ( Access::can( 'verkauf.angebote' ) ) {
			$out[] = array(
				'title' => __( 'Angebote', 'lindenweg16' ),
				'href'  => '#/seite/angebote',
				'lines' => self::lines(
					static function () use ( $wpdb, $today ) {
						$lines = array();
						foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT number, recipient, valid_until, total_gross FROM ' . Kit::table( 'quotes' ) . " WHERE status = 'versendet' AND valid_until >= %s AND valid_until <= %s ORDER BY valid_until ASC", $today, Kit::add_days( $today, 7 ) ), ARRAY_A ) as $q ) { // phpcs:ignore WordPress.DB.PreparedSQL
							/* translators: 1: Nummer, 2: Empfänger, 3: Betrag, 4: Datum. */
							$lines[] = sprintf( __( 'Angebot %1$s an %2$s (%3$s) läuft am %4$s ab – nachfassen?', 'lindenweg16' ), $q['number'], $q['recipient'], Kit::eur( $q['total_gross'] ), Kit::dmy( $q['valid_until'] ) );
						}
						return $lines;
					}
				),
			);
		}

		// Urlaubsanträge.
		if ( Access::can( 'verwaltung.abwesenheit.genehmigen' ) ) {
			$out[] = array(
				'title' => __( 'Urlaubsanträge', 'lindenweg16' ),
				'href'  => '#/seite/abwesenheit',
				'lines' => self::lines(
					static function () use ( $wpdb ) {
						$lines = array();
						foreach ( (array) $wpdb->get_results( 'SELECT user_id, date_from, date_to, days FROM ' . Kit::table( 'absences' ) . " WHERE status = 'beantragt' ORDER BY date_from ASC", ARRAY_A ) as $a ) { // phpcs:ignore WordPress.DB.PreparedSQL
							$u = get_userdata( (int) $a['user_id'] );
							/* translators: 1: Name, 2: von, 3: bis, 4: Tage. */
							$lines[] = sprintf( __( '%1$s: Urlaub %2$s – %3$s (%4$s Tage) entscheiden', 'lindenweg16' ), $u ? $u->display_name : '#' . (int) $a['user_id'], Kit::dmy( $a['date_from'] ), Kit::dmy( $a['date_to'] ), str_replace( '.', ',', (string) ( 0 + (float) $a['days'] ) ) );
						}
						return $lines;
					}
				),
			);
		}

		// Shop-Bestellungen, die seit Tagen auf Zahlung warten (Vorkasse nachhaken oder stornieren).
		if ( Access::can( 'verkauf.shop_orders' ) && function_exists( 'wc_get_orders' ) ) {
			$out[] = array(
				'title' => __( 'Shop-Bestellungen', 'lindenweg16' ),
				'href'  => '#/seite/shop-bestellungen',
				'lines' => self::lines(
					static function () {
						$lines = array();
						$orders = wc_get_orders(
							array(
								'status'       => array( 'on-hold', 'pending' ),
								'date_created' => '<' . ( time() - 5 * DAY_IN_SECONDS ),
								'limit'        => 20,
								'orderby'      => 'date',
								'order'        => 'ASC',
							)
						);
						foreach ( (array) $orders as $o ) {
							$created = $o->get_date_created();
							/* translators: 1: Nummer, 2: Name, 3: Betrag, 4: Datum. */
							$lines[] = array(
								'text' => sprintf( __( 'Bestellung #%1$s von %2$s (%3$s) wartet seit %4$s auf Zahlung – erinnern oder stornieren', 'lindenweg16' ), $o->get_order_number(), trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ), Kit::eur( (float) $o->get_total() ), $created ? $created->date_i18n( 'd.m.Y' ) : '' ),
								'href' => '#/shop/' . (int) $o->get_id(),
							);
						}
						return $lines;
					}
				),
			);
		}

		// Reklamationen: alle offenen, älteste zuerst.
		if ( Access::can( 'verkauf.reklamationen' ) ) {
			$out[] = array(
				'title' => __( 'Reklamationen', 'lindenweg16' ),
				'href'  => '#/seite/reklamationen',
				'lines' => self::lines(
					static function () use ( $wpdb, $today ) {
						$lines = array();
						foreach ( (array) $wpdb->get_results( 'SELECT number, customer, status, created_at FROM ' . Kit::table( 'rma_cases' ) . " WHERE status <> 'erledigt' ORDER BY created_at ASC", ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL
							$days = Kit::days_between( substr( $c['created_at'], 0, 10 ), $today );
							/* translators: 1: Nummer, 2: Kunde, 3: Stand, 4: Tage. */
							$lines[] = sprintf( __( 'Reklamation %1$s (%2$s): %3$s, seit %4$d Tagen offen', 'lindenweg16' ), $c['number'], $c['customer'], str_replace( '_', ' ', $c['status'] ), max( 0, $days ) );
						}
						return $lines;
					}
				),
			);
		}

		// Support-Anfragen ohne Lösung.
		if ( Access::can( 'verwaltung.support' ) ) {
			$out[] = array(
				'title' => __( 'Support-Anfragen', 'lindenweg16' ),
				'href'  => '#/seite/support',
				'lines' => self::lines(
					static function () use ( $wpdb ) {
						$lines = array();
						foreach ( (array) $wpdb->get_results( 'SELECT id, betreff, status, erstellt_am FROM ' . Kit::table( 'tickets' ) . " WHERE status NOT IN ('geloest','geschlossen') ORDER BY erstellt_am ASC LIMIT 30", ARRAY_A ) as $t ) { // phpcs:ignore WordPress.DB.PreparedSQL
							/* translators: 1: Nummer, 2: Betreff, 3: Datum. */
							$lines[] = sprintf( __( '#%1$d %2$s (seit %3$s)', 'lindenweg16' ), (int) $t['id'], $t['betreff'], Kit::dmy( substr( $t['erstellt_am'], 0, 10 ) ) );
						}
						return $lines;
					}
				),
			);
		}

		// Bestellungen an Lieferanten ohne Bestätigung nach drei Tagen.
		if ( Access::can( 'lager.bestellungen' ) || Access::can( 'lager.einkauf' ) ) {
			$out[] = array(
				'title' => __( 'Bestellungen an Lieferanten', 'lindenweg16' ),
				'href'  => '#/seite/lieferantenbestellungen',
				'lines' => self::lines(
					static function () use ( $wpdb ) {
						$lines = array();
						foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT number, supplier, sent_at FROM ' . Kit::table( 'supplier_orders' ) . " WHERE status = 'versendet' AND sent_at < %s", gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) ), ARRAY_A ) as $o ) { // phpcs:ignore WordPress.DB.PreparedSQL
							/* translators: 1: Nummer, 2: Lieferant, 3: Datum. */
							$lines[] = sprintf( __( 'Bestellung %1$s bei %2$s seit %3$s unbestätigt', 'lindenweg16' ), $o['number'], $o['supplier'], Kit::dmy( substr( $o['sent_at'], 0, 10 ) ) );
						}
						return $lines;
					}
				),
			);
		}

		// Ausverkaufte Shop-Artikel, mit Warteliste.
		if ( Access::can( 'lager.bestand' ) && function_exists( 'wc_get_products' ) ) {
			$out[] = array(
				'title' => __( 'Ausverkauft', 'lindenweg16' ),
				'href'  => '#/seite/lager',
				'lines' => self::lines(
					static function () use ( $wpdb ) {
						$lines = array();
						$ids   = wc_get_products(
							array(
								'status'       => 'publish',
								'stock_status' => 'outofstock',
								'limit'        => 30,
								'return'       => 'ids',
							)
						);
						foreach ( (array) $ids as $id ) {
							$p = wc_get_product( $id );
							if ( ! $p ) {
								continue;
							}
							$wait = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Kit::table( 'warteliste' ) . ' WHERE produkt_id = %d AND benachrichtigt = 0 AND bestaetigt = 1', (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
							$lines[] = $p->get_name() . ( $wait
								/* translators: %d: Anzahl. */
								? ' – ' . sprintf( _n( '%d wartet', '%d warten', $wait, 'lindenweg16' ), $wait )
								: '' );
						}
						return $lines;
					}
				),
			);
		}

		// Buchhaltung: E-Rechnungen, aus denen noch kein Beleg wurde.
		if ( Access::can( 'finanzen.buchhaltung' ) ) {
			$out[] = array(
				'title' => __( 'Buchhaltung', 'lindenweg16' ),
				'href'  => '#/seite/buchhaltung',
				'lines' => self::lines(
					static function () use ( $wpdb ) {
						$lines = array();
						foreach ( (array) $wpdb->get_results( 'SELECT absender_name, betrag, datum FROM ' . Kit::table( 'erechnung_eingang' ) . " WHERE status = 'empfangen' ORDER BY datum ASC LIMIT 30", ARRAY_A ) as $e ) { // phpcs:ignore WordPress.DB.PreparedSQL
							/* translators: 1: Absender, 2: Betrag, 3: Datum. */
							$lines[] = sprintf( __( 'E-Rechnung von %1$s (%2$s, %3$s) als Beleg übernehmen', 'lindenweg16' ), '' !== (string) $e['absender_name'] ? $e['absender_name'] : '?', Kit::eur( $e['betrag'] ), Kit::dmy( $e['datum'] ) );
						}
						return $lines;
					}
				),
			);
		}

		// Bank.
		if ( Access::can( 'finanzen.bank' ) ) {
			$out[] = array(
				'title' => __( 'Bank', 'lindenweg16' ),
				'href'  => '#/seite/bank',
				'lines' => self::lines(
					static function () use ( $wpdb, $today ) {
						$lines = array();
						$open  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Kit::table( 'bank_transactions' ) . " WHERE status = 'offen' AND (ext_state IS NULL OR ext_state <> 'pending')" ); // phpcs:ignore WordPress.DB.PreparedSQL
						if ( $open ) {
							/* translators: %d: Anzahl. */
							$lines[] = sprintf( _n( '%d Bankumsatz ist noch keinem Beleg oder keiner Rechnung zugeordnet', '%d Bankumsätze sind noch keinem Beleg oder keiner Rechnung zugeordnet', $open, 'lindenweg16' ), $open );
						}
						$v = Vivid::state();
						if ( '' !== $v['key'] && '' !== $v['expires'] ) {
							$days = Kit::days_between( $today, $v['expires'] );
							if ( $days <= 14 ) {
								$lines[] = $days < 0
									? __( 'Der Vivid-API-Schlüssel ist abgelaufen – Umsätze kommen nicht mehr. Neuen Schlüssel in Vivid Business → API anlegen.', 'lindenweg16' )
									/* translators: %d: Tage. */
									: sprintf( __( 'Der Vivid-API-Schlüssel läuft in %d Tagen ab. Rechtzeitig einen neuen anlegen.', 'lindenweg16' ), $days );
							}
						}
						if ( '' !== $v['last_error'] ) {
							$lines[] = __( 'Vivid-Abruf fehlgeschlagen:', 'lindenweg16' ) . ' ' . $v['last_error'];
						}
						return $lines;
					}
				),
			);
		}

		// Nachkauf: Händler, deren Bestellung in den nächsten Tagen fällig ist (nur sichere, noch nicht angeschrieben).
		if ( Access::can( 'verkauf.nachkauf' ) ) {
			$out[] = array(
				'title' => __( 'Nachkauf', 'lindenweg16' ),
				'href'  => '#/seite/nachkauf',
				'lines' => self::lines(
					static function () use ( $today ) {
						$lines = array();
						$marks = get_option( 'lw16_erp_nachkauf', array() );
						foreach ( Pages\Nachkauf::customers() as $c ) {
							$m = is_array( $marks ) && isset( $marks[ $c['key'] ] ) ? $marks[ $c['key'] ] : array();
							if ( $c['b2b'] && 'bald' === $c['state'] && $c['days_to'] <= 7 && $c['confidence'] >= 0.5 && ( empty( $m['mailed'] ) || $m['mailed'] <= $c['last'] ) && ( empty( $m['snooze'] ) || $m['snooze'] < $today ) ) {
								/* translators: 1: Name, 2: Tage. */
								$lines[] = sprintf( __( '%1$s bestellt üblicherweise in %2$d Tagen wieder – jetzt melden?', 'lindenweg16' ), $c['name'], max( 0, $c['days_to'] ) );
							}
						}
						return $lines;
					}
				),
			);
		}

		// Liquidität.
		if ( Access::can( 'finanzen.liquiditaet' ) ) {
			$out[] = array(
				'title' => __( 'Liquidität', 'lindenweg16' ),
				'href'  => '#/seite/liquiditaet',
				'lines' => self::lines(
					static function () {
						$lines = array();
						$liq   = Pages\Liquiditaet::overview()->get_data();
						if ( $liq['first_below'] > -1 ) {
							$w = $liq['rows'][ $liq['first_below'] ];
							/* translators: 1: Woche, 2: Datum, 3: Betrag, 4: Puffer. */
							$lines[] = sprintf( __( 'In %1$s (ab %2$s) fällt der Kontostand voraussichtlich auf %3$s – unter den Puffer von %4$s.', 'lindenweg16' ), $w['label'], Kit::dmy( $w['from'] ), Kit::eur( $w['balance'] ), Kit::eur( $liq['buffer'] ) );
						}
						return $lines;
					}
				),
			);
		}

		/*
		 * Zur Einordnung (zählt nicht als offener Punkt).
		 */

		// Der Vortag im Shop.
		if ( Access::can( 'verkauf.shop_orders' ) && function_exists( 'wc_get_orders' ) ) {
			$out[] = array(
				'title' => __( 'Gestern', 'lindenweg16' ),
				'info'  => true,
				'href'  => '#/seite/shop-bestellungen',
				'lines' => self::lines(
					static function () use ( $today ) {
						$y      = Kit::add_days( $today, -1 );
						$tz     = wp_timezone();
						$from   = ( new \DateTimeImmutable( $y . ' 00:00:00', $tz ) )->getTimestamp();
						$orders = wc_get_orders(
							array(
								'status'       => array( 'processing', 'kommissioniert', 'completed', 'on-hold' ),
								'date_created' => $from . '...' . ( $from + DAY_IN_SECONDS - 1 ),
								'limit'        => -1,
							)
						);
						$sum = 0.0;
						foreach ( (array) $orders as $o ) {
							$sum += (float) $o->get_total();
						}
						$n = count( (array) $orders );
						/* translators: 1: Anzahl, 2: Betrag. */
						return array( sprintf( _n( '%1$d Bestellung, %2$s', '%1$d Bestellungen, %2$s', $n, 'lindenweg16' ), $n, Kit::eur( $sum ) ) );
					}
				),
			);
		}

		// Wer heute fehlt.
		if ( Access::can( 'verwaltung.abwesenheit' ) || Access::can( 'verwaltung.abwesenheit.genehmigen' ) ) {
			$out[] = array(
				'title' => __( 'Heute abwesend', 'lindenweg16' ),
				'info'  => true,
				'href'  => '#/seite/abwesenheit',
				'lines' => self::lines(
					static function () use ( $wpdb, $today ) {
						$lines = array();
						foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, date_to FROM ' . Kit::table( 'absences' ) . " WHERE status = 'genehmigt' AND date_from <= %s AND date_to >= %s", $today, $today ), ARRAY_A ) as $a ) { // phpcs:ignore WordPress.DB.PreparedSQL
							$u = get_userdata( (int) $a['user_id'] );
							/* translators: 1: Name, 2: Datum. */
							$lines[] = sprintf( __( '%1$s (bis %2$s)', 'lindenweg16' ), $u ? $u->display_name : '#' . (int) $a['user_id'], Kit::dmy( $a['date_to'] ) );
						}
						return $lines;
					}
				),
			);
		}

		// Wiedervorlagen der nächsten sieben Tage (fällige stehen schon oben).
		if ( Access::can( 'verkauf.kontakte' ) && class_exists( ContactRepository::class ) ) {
			$out[] = array(
				'title' => __( 'Wiedervorlagen demnächst', 'lindenweg16' ),
				'info'  => true,
				'href'  => '#/seite/kontakte',
				'lines' => self::lines(
					static function () use ( $wpdb, $today ) {
						$lines = array();
						foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, company, follow_up_on FROM ' . ContactRepository::table() . " WHERE follow_up_on > %s AND follow_up_on <= %s AND status NOT IN ('abgelehnt','ruht') ORDER BY follow_up_on ASC", $today, Kit::add_days( $today, 7 ) ), ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL
							$lines[] = array(
								'text' => Kit::dmy( $c['follow_up_on'] ) . ': ' . $c['company'],
								'href' => '#/kontakt/' . (int) $c['id'],
							);
						}
						return $lines;
					}
				),
			);
		}

		return $out;
	}

	/* ====================================================================
	 * Versand
	 * ================================================================== */

	/**
	 * Personen mit Gerät, die den Tagesüberblick eingeschaltet haben.
	 *
	 * @return int[]
	 */
	public static function push_users() {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( Push::META_PREFIX . 'dev_' ) . '%' ) // phpcs:ignore WordPress.DB.PreparedSQL
		);
		$out = array();
		foreach ( (array) $ids as $uid ) {
			if ( Push::wants( (int) $uid, 'tagesueberblick' ) ) {
				$out[] = (int) $uid;
			}
		}
		return $out;
	}

	/**
	 * Für wen die Mail gilt: die Person mit der Empfängeradresse, sonst eine
	 * mit Vollzugriff.
	 *
	 * @param string $to Adresse.
	 * @return int
	 */
	protected static function mail_user( $to ) {
		$u = get_user_by( 'email', $to );
		if ( $u && Access::has_any( (int) $u->ID ) ) {
			return (int) $u->ID;
		}
		foreach ( get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 5 ) ) as $id ) {
			if ( Access::is_full( (int) $id ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Stündlicher Lauf: einmal am Tag ab der eingestellten Stunde.
	 *
	 * @param bool $force Ohne Zeitprüfung (Knopf „Jetzt senden“).
	 * @return array {push: Anzahl Personen, mail: bool}
	 */
	public static function run( $force = false ) {
		$s     = Kit::settings( 'digest' );
		$today = current_time( 'Y-m-d' );
		$res   = array( 'push' => 0, 'mail' => false );

		if ( ! (int) $s['aktiv'] ) {
			return $res;
		}
		if ( ! $force && ! self::due( (int) $s['stunde'], (int) current_time( 'G' ), (string) get_option( self::OPT_SENT, '' ), $today ) ) {
			return $res;
		}
		// Vorher merken: Scheitert etwas, läuft es nicht stündlich erneut.
		update_option( self::OPT_SENT, $today, false );

		$users = self::push_users();
		$ways  = self::channels( (string) $s['kanal'], count( $users ) );

		if ( $ways['push'] ) {
			foreach ( $users as $uid ) {
				$p = self::push_text( self::sections( $uid ) );
				if ( $p['count'] ) {
					Push::deliver( $uid, Push::message( $p['title'], $p['body'], '#/ueberblick', 'tagesueberblick' ) );
					++$res['push'];
				}
			}
		}

		if ( $ways['mail'] ) {
			$c   = Kit::company();
			$to  = is_email( (string) $s['an'] ) ? (string) $s['an'] : $c['email'];
			$uid = is_email( $to ) ? self::mail_user( $to ) : 0;
			if ( $uid ) {
				$mail = self::compose( self::sections( $uid ), $c['name'], ( Subdomain::host() ? 'https://' . Subdomain::host() . '/' : home_url( '/erp/' ) ) . '#/ueberblick', $today );
				if ( $mail['count'] ) {
					$res['mail'] = (bool) wp_mail( $to, $mail['subject'], $mail['body'] );
				}
			}
		}

		return $res;
	}
}
