<?php
/**
 * „Heute“: die Aufgaben dieser Person, quer über alle Bereiche.
 *
 * Jede Aufgabe ist eine Frage, die jemand beantworten muss: eine Platte
 * melden, ein Paket packen, Filament bestellen, eine Mail beantworten. Wer
 * seine Aufgaben abarbeitet, braucht das Menü kaum. Es erscheint nur, was die
 * Person laut Rechten auch erledigen darf.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Accounting\DauerbuchungRepository;
use Lindenweg16\Modules\Affiliate\Partners;
use Lindenweg16\Modules\Betrieb\ContactRepository;
use Lindenweg16\Modules\Betrieb\DemandPlanner;
use Lindenweg16\Modules\Betrieb\MaintenanceRepository;
use Lindenweg16\Modules\Betrieb\OrderOpsRepository;
use Lindenweg16\Modules\Mailbox\MailboxAccess;
use Lindenweg16\Modules\Mailbox\MailRepository;

/**
 * Sammelt die Aufgaben.
 */
class Tasks {

	/**
	 * Wichtigkeit je Art – kleiner heißt weiter oben. Reine Regel.
	 *
	 * Fertig Gedrucktes zuerst: Die Platte blockiert den Drucker und der
	 * Bestand stimmt erst nach der Meldung.
	 *
	 * @return array Art => Rang.
	 */
	public static function ranks() {
		return array(
			'melden'    => 1,
			'klaerfall' => 1.5,
			'auftrag'   => 3.75,
			'platte_raeumen' => 1.25,
			'ruesten'   => 2,
			'montage'   => 3,
			'kommissionieren' => 4,
			'packen'    => 4.5,
			'wartung'   => 5,
			'planen'    => 5.5,
			'bestellen' => 6,
			'lieferung' => 7,
			'rechnung'  => 8,
			'auszahlung' => 8,
			'dauerbeleg' => 9,
			'chat'      => 3.4,
			'kontakt'   => 3.5,
			'nachfassen' => 10,
			'mail'      => 11,
		);
	}

	/**
	 * Aufgaben nach Wichtigkeit ordnen – reine Regel.
	 *
	 * @param array $tasks Aufgaben mit kind.
	 * @return array
	 */
	public static function sort( array $tasks ) {
		$ranks = self::ranks();

		// Stabil auch unter PHP 7.4: Bei gleichem Rang bleibt die Reihenfolge, in
		// der die Aufgaben kamen (bei Platten die nach Tageszeit gewählte).
		$indexed = array();
		foreach ( array_values( $tasks ) as $i => $task ) {
			$indexed[] = array( $i, $task );
		}

		usort(
			$indexed,
			function ( $a, $b ) use ( $ranks ) {
				$ra = isset( $ranks[ $a[1]['kind'] ] ) ? $ranks[ $a[1]['kind'] ] : 99;
				$rb = isset( $ranks[ $b[1]['kind'] ] ) ? $ranks[ $b[1]['kind'] ] : 99;

				return $ra !== $rb ? $ra <=> $rb : $a[0] <=> $b[0];
			}
		);

		return array_map(
			static function ( $pair ) {
				return $pair[1];
			},
			$indexed
		);
	}

	/**
	 * Text für eine Zahl: „1 Bestellung wartet“ / „3 Bestellungen warten“ – reine Regel.
	 *
	 * @param int    $n        Anzahl.
	 * @param string $singular Einzahl mit %d.
	 * @param string $plural   Mehrzahl mit %d.
	 * @return string
	 */
	public static function count_text( $n, $singular, $plural ) {
		return sprintf( 1 === (int) $n ? $singular : $plural, (int) $n );
	}

	/**
	 * Gilt gerade „alle Rechte“ (Wandbildschirm)?
	 *
	 * @var bool
	 */
	protected static $everything = false;

	/**
	 * Alle Aufgaben dieser Person.
	 *
	 * @param bool $everything Ohne Rechteprüfung (Wandbildschirm, ohne Mails).
	 * @return array
	 */
	public static function collect( $everything = false ) {
		self::$everything = $everything;
		$tasks             = array();

		if ( ( self::$everything || Access::can( 'fertigung.workflow' ) ) ) {
			// Bereite Platten nach Tageszeit: tagsüber die kurzen, vor Feierabend die lange.
			$active = RunRepository::active();
			$ready  = array();
			foreach ( $active as $run ) {
				if ( RunFlow::FREIGEGEBEN === $run['status'] ) {
					$ready[] = $run;
				}
			}
			$ready = Workflow::shift_order( $ready );
			$hints = array();
			foreach ( $ready as $i => $run ) {
				$hints[ (int) $run['id'] ] = array( 'pos' => $i, 'text' => $run['hint_text'] );
			}
			usort(
				$active,
				static function ( $a, $b ) use ( $hints ) {
					$pa = isset( $hints[ (int) $a['id'] ] ) ? $hints[ (int) $a['id'] ]['pos'] : -1;
					$pb = isset( $hints[ (int) $b['id'] ] ) ? $hints[ (int) $b['id'] ]['pos'] : -1;

					return $pa !== $pb ? $pa <=> $pb : (int) $a['id'] <=> (int) $b['id'];
				}
			);

			foreach ( $active as $run ) {
				if ( ! in_array( $run['status'], array( RunFlow::FREIGEGEBEN, RunFlow::ZU_MELDEN ), true ) ) {
					continue;
				}

				$lines = array();
				foreach ( $run['items'] as $item ) {
					$lines[] = (int) $item['qty'] . '× ' . ( isset( $item['name'] ) ? $item['name'] : '' );
				}

				$melden  = RunFlow::ZU_MELDEN === $run['status'];
				$tasks[] = array(
					'kind'  => $melden ? 'melden' : 'ruesten',
					'title' => sprintf( /* translators: 1: Nummer. */ $melden ? __( 'Platte %d melden', 'lindenweg16' ) : __( 'Platte %d rüsten', 'lindenweg16' ), (int) $run['id'] ),
					'sub'   => implode( ', ', $lines ) . ( ! $melden && ! empty( $hints[ (int) $run['id'] ]['text'] ) ? ' · ' . $hints[ (int) $run['id'] ]['text'] : '' ),
					'cta'   => $melden ? __( 'Menge melden', 'lindenweg16' ) : __( 'Rüsten starten', 'lindenweg16' ),
					'href'  => '#/platte/' . (int) $run['id'],
				);
			}
		}

		if ( ( self::$everything || Access::can( 'fertigung.workflow' ) ) ) {
			foreach ( Assembly::board()['open'] as $order ) {
				$tasks[] = array(
					'kind'  => 'montage',
					/* translators: 1: Stückzahl, 2: Artikel. */
					'title' => sprintf( __( 'Montage: %1$s× %2$s', 'lindenweg16' ), (int) $order['qty'], $order['name'] ),
					'sub'   => $order['code'] . ( $order['running'] ? ' · ' . __( 'läuft', 'lindenweg16' ) : '' ),
					'cta'   => $order['running'] ? __( 'Weiterarbeiten', 'lindenweg16' ) : __( 'Montage starten', 'lindenweg16' ),
					'href'  => '#/montage/' . (int) $order['id'],
				);
			}
		}

		// Was fehlt und gefertigt werden muss (Sollbestand, Bestellungen), aber
		// noch auf keiner Platte und in keinem Auftrag steckt. Ohne Hochrechnung:
		// Die Seite lädt jede Minute neu, die Prognose rechnet der Workflow.
		if ( ( self::$everything || Access::can( 'fertigung.workflow' ) ) ) {
			$plan = DemandPlanner::plan( DemandPlanner::collect( false ), DemandPlanner::context() );

			foreach ( self::plan_tasks( DemandPlanner::actionable( $plan['articles'] ) ) as $task ) {
				$tasks[] = $task;
			}
		}

		if ( ( self::$everything || Access::can( 'verkauf.versand' ) ) && function_exists( 'wc_orders_count' ) ) {
			// Zwei Schritte, zwei Karten: erst die Ware holen und scannen, dann packen und versenden.
			$n = (int) wc_orders_count( 'processing' ) + (int) wc_orders_count( 'on-hold' );

			if ( $n > 0 ) {
				$tasks[] = array(
					'kind'  => 'kommissionieren',
					'title' => self::count_text( $n, __( '%d Bestellung kommissionieren', 'lindenweg16' ), __( '%d Bestellungen kommissionieren', 'lindenweg16' ) ),
					'sub'   => __( 'Ware holen und scannen', 'lindenweg16' ),
					'cta'   => __( 'Zum Kommissionieren', 'lindenweg16' ),
					'href'  => '#/seite/versand/pick',
				);
			}

			$n = (int) wc_orders_count( 'kommissioniert' );

			if ( $n > 0 ) {
				$tasks[] = array(
					'kind'  => 'packen',
					'title' => self::count_text( $n, __( '%d Paket packen und versenden', 'lindenweg16' ), __( '%d Pakete packen und versenden', 'lindenweg16' ) ),
					'sub'   => __( 'Packen, Label, Versendet', 'lindenweg16' ),
					'cta'   => __( 'Zum Versand', 'lindenweg16' ),
					'href'  => '#/seite/versand/packen',
				);
			}
		}

		// Das Board ist teuer (Alarm für alle Teile): einmal berechnen, zweimal nutzen.
		$board = ( self::$everything || Access::can( 'lager.einkauf' ) ) ? Procurement::board() : array( 'order' => array(), 'open' => array() );

		if ( ( self::$everything || Access::can( 'lager.einkauf' ) ) ) {
			$n = count( $board['order'] );

			if ( $n > 0 ) {
				$names = array();
				foreach ( array_slice( $board['order'], 0, 2 ) as $row ) {
					$names[] = $row['label'];
				}

				$tasks[] = array(
					'kind'  => 'bestellen',
					'title' => self::count_text( $n, __( '%d Position nachbestellen', 'lindenweg16' ), __( '%d Positionen nachbestellen', 'lindenweg16' ) ),
					'sub'   => implode( ', ', $names ),
					'cta'   => __( 'Zum Einkauf', 'lindenweg16' ),
					'href'  => '#/seite/einkauf',
				);
			}
		}

		if ( ( self::$everything || Access::can( 'fertigung.drucker' ) ) ) {
			$n = 0;

			foreach ( MaintenanceRepository::due() as $row ) {
				if ( $row['reasons'] ) {
					++$n;
				}
			}

			if ( $n > 0 ) {
				$tasks[] = array(
					'kind'  => 'wartung',
					'title' => self::count_text( $n, __( '%d Drucker braucht Wartung', 'lindenweg16' ), __( '%d Drucker brauchen Wartung', 'lindenweg16' ) ),
					'sub'   => __( 'Wartung fällig oder noch nie erfasst', 'lindenweg16' ),
					'cta'   => __( 'Zur Wartung', 'lindenweg16' ),
					'href'  => '#/seite/drucker',
				);
			}
		}

		if ( ( self::$everything || Access::can( 'lager.einkauf' ) ) ) {
			$late = array();

			foreach ( $board['open'] as $purchase ) {
				if ( $purchase['late'] > 0 ) {
					$late[] = $purchase['label'];
				}
			}

			if ( $late ) {
				$tasks[] = array(
					'kind'  => 'lieferung',
					'title' => self::count_text( count( $late ), __( '%d Lieferung überfällig', 'lindenweg16' ), __( '%d Lieferungen überfällig', 'lindenweg16' ) ),
					'sub'   => implode( ', ', array_slice( $late, 0, 2 ) ),
					'cta'   => __( 'Zum Einkauf', 'lindenweg16' ),
					'href'  => '#/seite/einkauf',
				);
			}
		}

		if ( ( self::$everything || Access::can( 'verkauf.kontakte' ) ) ) {
			$overdue = 0;

			foreach ( OrderOpsRepository::open_invoices() as $order ) {
				if ( OrderOpsRepository::is_overdue( $order ) ) {
					++$overdue;
				}
			}

			if ( $overdue > 0 ) {
				$tasks[] = array(
					'kind'  => 'rechnung',
					'title' => self::count_text( $overdue, __( '%d Rechnung überfällig', 'lindenweg16' ), __( '%d Rechnungen überfällig', 'lindenweg16' ) ),
					'sub'   => __( 'Zahlungserinnerung in der Kundenakte', 'lindenweg16' ),
					'cta'   => __( 'Zu den Kunden', 'lindenweg16' ),
					'href'  => '#/seite/kontakte',
				);
			}

			$follow = ContactRepository::due_follow_ups();

			if ( $follow ) {
				$names = array();
				foreach ( array_slice( $follow, 0, 2 ) as $c ) {
					$names[] = (string) $c['company'];
				}

				$tasks[] = array(
					'kind'  => 'nachfassen',
					'title' => self::count_text( count( $follow ), __( '%d Wiedervorlage fällig', 'lindenweg16' ), __( '%d Wiedervorlagen fällig', 'lindenweg16' ) ),
					'sub'   => implode( ', ', $names ),
					'cta'   => __( 'Nachfassen', 'lindenweg16' ),
					'href'  => 1 === count( $follow ) ? '#/kontakt/' . (int) $follow[0]['id'] : '#/seite/kontakte',
				);
			}
		}

		// Angeforderte Affiliate-Auszahlungen: nur für die, die sie festhalten dürfen.
		// An der Wand steht nur die Anzahl, keine Namen und keine Beträge.
		if ( self::$everything || Access::can( 'verkauf.affiliates.auszahlen' ) ) {
			$partners = Partners::all();
			$open     = array();

			foreach ( Partners::requests() as $r ) {
				if ( 'offen' === $r['status'] && isset( $partners[ $r['partner'] ] ) ) {
					$open[] = array(
						'name'   => (string) $partners[ $r['partner'] ]['name'],
						'betrag' => (float) $r['betrag'],
					);
				}
			}

			$task = self::auszahlung_task( $open, ! $everything );
			if ( $task ) {
				$tasks[] = $task;
			}
		}

		// Chats, in denen die letzte Nachricht vom Besucher kommt.
		if ( ! $everything && Access::can( 'verkauf.chat' ) ) {
			global $wpdb;
			$c = \Lindenweg16\Modules\Chat\ChatModule::table();
			$m = \Lindenweg16\Modules\Chat\ChatModule::messages_table();
			$n = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$c} c WHERE c.status = 'offen' AND (SELECT von FROM {$m} x WHERE x.chat_id = c.id AND x.von <> 'notiz' ORDER BY x.id DESC LIMIT 1) = 'kunde'" ); // phpcs:ignore WordPress.DB
			if ( $n > 0 ) {
				$tasks[] = array(
					'kind'  => 'chat',
					'title' => self::count_text( $n, __( '%d Chat wartet auf Antwort', 'lindenweg16' ), __( '%d Chats warten auf Antwort', 'lindenweg16' ) ),
					'sub'   => __( 'Chat der Website', 'lindenweg16' ),
					'cta'   => __( 'Zum Chat', 'lindenweg16' ),
					'href'  => '#/seite/chat',
				);
			}
		}

		// Offene Kontaktanfragen aus dem Kontaktformular, bis sie als erledigt markiert sind.
		// Namen von Besuchern gehören nicht an die Wand.
		if ( ! $everything && Access::can( 'verkauf.kontaktanfragen' ) ) {
			global $wpdb;
			$t    = \Lindenweg16\Modules\Kontakt\KontaktModule::table();
			$open = (array) $wpdb->get_results( "SELECT name, nachricht FROM {$t} WHERE status = 'neu' ORDER BY id DESC LIMIT 50", ARRAY_A ); // phpcs:ignore WordPress.DB
			$task = self::kontakt_task( $open );
			if ( $task ) {
				$tasks[] = $task;
			}
		}

		// Dauerbuchungen „auf Rechnung warten“: Termin fällig, Rechnung fehlt noch.
		// Buchhaltung gehört nicht an die Wand (Händler und Beträge).
		if ( ! $everything && Access::can( 'finanzen.buchhaltung' ) ) {
			$task = self::dauerbeleg_task( DauerbuchungRepository::wartende() );
			if ( $task ) {
				$tasks[] = $task;
			}
		}

		// Die Mails einer Person gehören nicht an die Wand.
		$mail = $everything ? 0 : self::unread_mail();

		if ( $mail > 0 ) {
			$tasks[] = array(
				'kind'  => 'mail',
				'title' => self::count_text( $mail, __( '%d ungelesene Mail', 'lindenweg16' ), __( '%d ungelesene Mails', 'lindenweg16' ) ),
				'sub'   => __( 'Posteingang', 'lindenweg16' ),
				'cta'   => __( 'Zur Mailbox', 'lindenweg16' ),
				'href'  => '#/seite/mailbox',
			);
		}

		if ( ! $everything ) {
			$tasks = array_merge( $tasks, self::beds_waiting(), ProcessCases::tasks(), OrderProcess::tasks() );
		}
		self::$everything = false;

		return self::sort( $tasks );
	}

	/**
	 * Fertige Druckbetten, deren Räumung noch bestätigt werden muss.
	 */
	private static function beds_waiting() {
		if ( ! Access::can( 'fertigung.workflow' ) ) {
			return array();
		}
		$tasks = array();
		$seen = array();
		foreach ( RunRepository::done_today() as $run ) {
			$key = (string) $run['bambu_printer'];
			if ( '' === $key || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$printer = \Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository::find_by_printer_id( $key );
			if ( ! $printer || ! \Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository::is_online( $printer )
				|| \Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository::bed_is_clear( $printer )
				|| 'finish' !== strtolower( (string) $printer->status ) ) {
				continue;
			}
			$tasks[] = array(
				'kind' => 'platte_raeumen',
				'title' => 'Druckbett räumen · ' . $printer->name,
				'sub' => 'Druck beendet. Das Druckbett ist noch nicht freigegeben.',
				'cta' => 'Platte öffnen',
				'href' => '#/platte/' . (int) $run['id'],
			);
		}
		return $tasks;
	}

	/**
	 * Aufgaben „Platte planen“ und „Montage planen“ aus dem Bedarf – reine Regel.
	 *
	 * Gezählt wird nur, was gedruckt oder montiert werden muss; Zukauf
	 * meldet der Einkauf. Bestand und bereits Eingeplantes sind im Bedarf
	 * schon abgezogen.
	 *
	 * @param array $rows Zeilen aus DemandPlanner::actionable() (action, name, net, sources).
	 * @return array Null bis zwei Aufgaben.
	 */
	public static function plan_tasks( array $rows ) {
		$by = array(
			'drucken'   => array(),
			'montieren' => array(),
		);

		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( isset( $by[ $row['action'] ] ) && (float) $row['net'] > 0.0005 ) {
				$by[ $row['action'] ][] = $row;
			}
		}

		$why = array(
			'sollbestand' => __( 'unter Soll', 'lindenweg16' ),
			'bestellung'  => __( 'bestellt', 'lindenweg16' ),
			'stueckliste' => __( 'für Montage', 'lindenweg16' ),
		);

		$tasks = array();

		foreach ( $by as $action => $list ) {
			$n = count( $list );
			if ( 0 === $n ) {
				continue;
			}

			// Bestelltes zuerst: Darauf wartet jemand.
			usort(
				$list,
				static function ( $a, $b ) {
					$oa = isset( $a['sources']['bestellung'] ) ? 0 : 1;
					$ob = isset( $b['sources']['bestellung'] ) ? 0 : 1;

					return $oa !== $ob ? $oa <=> $ob : strcmp( (string) $a['name'], (string) $b['name'] );
				}
			);

			$parts = array();
			foreach ( array_slice( $list, 0, 2 ) as $row ) {
				$reasons = array();
				foreach ( array_keys( (array) $row['sources'] ) as $source ) {
					if ( isset( $why[ $source ] ) ) {
						$reasons[] = $why[ $source ];
					}
				}
				$parts[] = (int) ceil( (float) $row['net'] ) . '× ' . $row['name'] . ( $reasons ? ' (' . implode( ', ', $reasons ) . ')' : '' );
			}
			$sub = implode( ', ', $parts ) . ( $n > 2 ? ' …' : '' );

			$tasks[] = 'drucken' === $action
				? array(
					'kind'  => 'planen',
					'title' => self::count_text( $n, __( '%d Artikel fehlt – Platte planen', 'lindenweg16' ), __( '%d Artikel fehlen – Platten planen', 'lindenweg16' ) ),
					'sub'   => $sub,
					'cta'   => __( 'Zum Workflow', 'lindenweg16' ),
					'href'  => '#/seite/workflow',
				)
				: array(
					'kind'  => 'planen',
					'title' => self::count_text( $n, __( '%d Artikel fehlt – Montage planen', 'lindenweg16' ), __( '%d Artikel fehlen – Montage planen', 'lindenweg16' ) ),
					'sub'   => $sub,
					'cta'   => __( 'Zum Workflow', 'lindenweg16' ),
					'href'  => '#/seite/workflow',
				);
		}

		return $tasks;
	}

	/**
	 * Aufgabe „Auszahlung angefordert“ – reine Regel.
	 *
	 * @param array $offen   Offene Anforderungen (name, betrag), älteste zuerst.
	 * @param bool  $details Namen und Gesamtbetrag zeigen (nicht an der Wand).
	 * @return array|null Aufgabe oder null, wenn nichts offen ist.
	 */
	public static function auszahlung_task( array $offen, $details ) {
		$n = count( $offen );
		if ( 0 === $n ) {
			return null;
		}

		$sub = __( 'Überweisen, dann festhalten oder ablehnen', 'lindenweg16' );

		if ( $details ) {
			$names = array();
			$sum   = 0.0;
			foreach ( $offen as $o ) {
				$names[] = (string) $o['name'];
				$sum    += (float) $o['betrag'];
			}
			$sub = implode( ', ', array_slice( $names, 0, 2 ) ) . ( count( $names ) > 2 ? ' …' : '' ) . ' · ' . number_format( $sum, 2, ',', '.' ) . ' €';
		}

		return array(
			'kind'  => 'auszahlung',
			'title' => self::count_text( $n, __( '%d Affiliate-Auszahlung angefordert', 'lindenweg16' ), __( '%d Affiliate-Auszahlungen angefordert', 'lindenweg16' ) ),
			'sub'   => $sub,
			'cta'   => __( 'Zu den Affiliates', 'lindenweg16' ),
			'href'  => '#/seite/affiliates',
		);
	}

	/**
	 * Aufgabe „Kontaktanfragen beantworten“ – reine Regel.
	 *
	 * @param array $offen Offene Anfragen (name, nachricht), neueste zuerst.
	 * @return array|null Aufgabe oder null, wenn nichts offen ist.
	 */
	public static function kontakt_task( array $offen ) {
		$n = count( $offen );
		if ( 0 === $n ) {
			return null;
		}

		$names = array();
		foreach ( $offen as $o ) {
			$names[] = (string) $o['name'];
		}
		$sub = implode( ', ', array_slice( $names, 0, 2 ) ) . ( $n > 2 ? ' …' : '' );
		if ( 1 === $n ) {
			$text = trim( preg_replace( '/\s+/', ' ', (string) $offen[0]['nachricht'] ) );
			$sub .= ': ' . ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 70 ) : substr( $text, 0, 70 ) ) . ( strlen( $text ) > 70 ? ' …' : '' );
		}

		return array(
			'kind'  => 'kontakt',
			'title' => self::count_text( $n, __( '%d Kontaktanfrage offen', 'lindenweg16' ), __( '%d Kontaktanfragen offen', 'lindenweg16' ) ),
			'sub'   => $sub,
			'cta'   => __( 'Zu den Kontaktanfragen', 'lindenweg16' ),
			'href'  => '#/seite/kontaktanfragen',
		);
	}

	/**
	 * Aufgabe „Rechnung hochladen“ zu wartenden Dauerbuchungs-Terminen – reine Regel.
	 *
	 * @param array $wartend Termine (bezeichnung, faellig_am), älteste zuerst.
	 * @return array|null Aufgabe oder null, wenn nichts wartet.
	 */
	public static function dauerbeleg_task( array $wartend ) {
		$n = count( $wartend );
		if ( 0 === $n ) {
			return null;
		}

		$names = array();
		foreach ( $wartend as $w ) {
			$w    = (array) $w;
			$name = (string) $w['bezeichnung'];
			if ( ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}
		$first = (array) $wartend[0];
		$sub   = implode( ', ', array_slice( $names, 0, 2 ) ) . ( count( $names ) > 2 ? ' …' : '' );
		$tag   = (string) $first['faellig_am'];
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $tag, $m ) ) {
			/* translators: %s: Datum. */
			$sub .= ' · ' . sprintf( __( 'fällig seit %s', 'lindenweg16' ), $m[3] . '.' . $m[2] . '.' . $m[1] );
		}

		return array(
			'kind'  => 'dauerbeleg',
			'title' => self::count_text( $n, __( '%d Rechnung zur Dauerbuchung hochladen', 'lindenweg16' ), __( '%d Rechnungen zu Dauerbuchungen hochladen', 'lindenweg16' ) ),
			'sub'   => $sub,
			'cta'   => __( 'Rechnung hochladen', 'lindenweg16' ),
			'href'  => '#/seite/buchhaltung/dauer',
		);
	}

	/**
	 * Ungelesene Mails, wenn die Person die Mailbox nutzen darf.
	 *
	 * @return int
	 */
	public static function unread_mail() {
		if ( ! Access::can( 'verwaltung.mailbox' ) || ! class_exists( MailRepository::class ) ) {
			return 0;
		}

		$ids = array();

		foreach ( MailRepository::accounts_for_user( get_current_user_id(), MailboxAccess::is_manager() ) as $account ) {
			if ( ! empty( $account['active'] ) ) {
				$ids[] = (int) $account['id'];
			}
		}

		return $ids ? (int) MailRepository::unread_inbox_total( $ids ) : 0;
	}
}
