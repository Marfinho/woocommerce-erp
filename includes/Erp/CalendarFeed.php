<?php
/**
 * Termine für den ERP-Kalender und den ICS-Feed fürs Handy.
 *
 * Reine Regeln ohne Datenbank: Aus To-dos, Wiedervorlagen und dem Plattenplan
 * entstehen Termine in einer einheitlichen Form; daraus wird die Ansicht
 * gefiltert und die ICS-Datei geschrieben.
 *
 * Form eines Termins:
 *   uid, kind (todo | nachfassen | druck | wechsel), title, sub, all_day,
 *   date (JJJJ-MM-TT im Ortszeit-Tag), start/end (Unix, bei ganztägig null),
 *   done, href, users (Personen, die ihn sehen; leer = alle).
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use DateTime;
use DateTimeZone;

/**
 * Kalendertermine.
 */
class CalendarFeed {

	/**
	 * Dauer eines To-dos mit Uhrzeit im Kalender, in Minuten.
	 */
	const TODO_MINUTES = 30;

	/**
	 * Dauer des Plattenwechsels im Kalender, in Minuten.
	 */
	const SWAP_MINUTES = 15;

	/**
	 * Tag eines Zeitpunkts in Ortszeit.
	 *
	 * @param int          $ts Unix-Zeit.
	 * @param DateTimeZone $tz Zeitzone.
	 * @return string JJJJ-MM-TT
	 */
	public static function day_of( $ts, DateTimeZone $tz ) {
		$d = new DateTime( '@' . (int) $ts );
		$d->setTimezone( $tz );

		return $d->format( 'Y-m-d' );
	}

	/**
	 * Unix-Zeit aus Ortsdatum und Uhrzeit.
	 *
	 * @param string       $date JJJJ-MM-TT.
	 * @param string       $time HH:MM.
	 * @param DateTimeZone $tz   Zeitzone.
	 * @return int
	 */
	public static function stamp( $date, $time, DateTimeZone $tz ) {
		$d = DateTime::createFromFormat( 'Y-m-d H:i', $date . ' ' . $time, $tz );

		return $d ? $d->getTimestamp() : 0;
	}

	/**
	 * Termine aus To-dos. To-dos ohne Datum sind kein Termin.
	 *
	 * @param array        $todos Liste aus Todos::normalize().
	 * @param DateTimeZone $tz    Zeitzone.
	 * @return array
	 */
	public static function from_todos( array $todos, DateTimeZone $tz ) {
		$out = array();

		foreach ( $todos as $t ) {
			if ( '' === $t['due'] ) {
				continue;
			}

			$timed = '' !== $t['time'];
			$start = $timed ? self::stamp( $t['due'], $t['time'], $tz ) : null;

			$out[] = array(
				'uid'     => 'todo-' . $t['id'],
				'kind'    => 'todo',
				'title'   => $t['title'],
				'sub'     => $t['note'],
				'all_day' => ! $timed,
				'date'    => $t['due'],
				'start'   => $start,
				'end'     => $timed ? $start + self::TODO_MINUTES * 60 : null,
				'done'    => (bool) $t['done'],
				'href'    => '',
				'id'      => $t['id'],
				'users'   => Todos::people( $t ),
			);
		}

		return $out;
	}

	/**
	 * Termine aus Wiedervorlagen (Kontakte mit Termin zum Nachfassen).
	 *
	 * @param array $rows  Kontakte mit company, follow_up_on, id.
	 * @param int[] $users Zuständige Personen (leer = alle).
	 * @return array
	 */
	public static function from_follow_ups( array $rows, array $users = array() ) {
		$out = array();

		foreach ( $rows as $r ) {
			$date = isset( $r['follow_up_on'] ) ? Todos::date( $r['follow_up_on'] ) : '';

			if ( '' === $date ) {
				continue;
			}

			$out[] = array(
				'uid'     => 'kontakt-' . (int) $r['id'],
				'kind'    => 'nachfassen',
				'title'   => sprintf(
					/* translators: %s: Firma. */
					__( 'Nachfassen: %s', 'lindenweg16' ),
					(string) $r['company']
				),
				'sub'     => '',
				'all_day' => true,
				'date'    => $date,
				'start'   => null,
				'end'     => null,
				'done'    => false,
				'href'    => '#/kontakt/' . (int) $r['id'],
				'users'   => $users,
			);
		}

		return $out;
	}

	/**
	 * Termine aus dem Plattenplan: Druck von Start bis Ende, danach der Wechsel.
	 *
	 * @param array        $rows Platten mit run_id, label, printer, start, end, swap.
	 * @param DateTimeZone $tz   Zeitzone.
	 * @param array        $duty Zuständigkeiten (Bereich => Person); `druck:<Drucker>` gilt für Druck und Wechsel.
	 * @return array
	 */
	public static function from_plates( array $rows, DateTimeZone $tz, array $duty = array() ) {
		$out = array();

		foreach ( $rows as $r ) {
			$start = (int) $r['start'];
			$end   = (int) $r['end'];
			$swap  = isset( $r['swap'] ) ? (int) $r['swap'] : 0;
			$key   = (string) $r['printer'] . '-' . (int) $r['run_id'];
			$label = (string) $r['label'];
			$href  = (int) $r['run_id'] > 0 ? '#/platte/' . (int) $r['run_id'] : '';
			$users = Duties::users_for( $duty, 'druck:' . (string) $r['printer'] );

			if ( $start <= 0 || $end <= $start ) {
				continue;
			}

			$out[] = array(
				'uid'     => 'druck-' . $key,
				'kind'    => 'druck',
				'title'   => sprintf(
					/* translators: %s: Platte. */
					__( 'Druck: %s', 'lindenweg16' ),
					$label
				),
				'sub'     => (string) $r['printer_name'],
				'all_day' => false,
				'date'    => self::day_of( $start, $tz ),
				'start'   => $start,
				'end'     => $end,
				'done'    => false,
				'href'    => $href,
				'users'   => $users,
			);

			if ( $swap > 0 ) {
				$out[] = array(
					'uid'     => 'wechsel-' . $key,
					'kind'    => 'wechsel',
					'title'   => sprintf(
						/* translators: %s: Platte. */
						__( 'Platte wechseln nach: %s', 'lindenweg16' ),
						$label
					),
					'sub'     => (string) $r['printer_name'],
					'all_day' => false,
					'date'    => self::day_of( $swap, $tz ),
					'start'   => $swap,
					'end'     => $swap + self::SWAP_MINUTES * 60,
					'done'    => false,
					'href'    => $href,
					'users'   => $users,
				);
			}
		}

		return $out;
	}

	/**
	 * Nächstes Datum einer regelmäßigen Wartung.
	 *
	 * Ohne frühere Wartung ist sie sofort fällig. Überfälliges steht am
	 * heutigen Tag, damit es nicht in der Vergangenheit verschwindet.
	 *
	 * @param string $last_on Datum der letzten Wartung JJJJ-MM-TT oder leer.
	 * @param int    $days    Abstand in Tagen.
	 * @param string $today   Heute JJJJ-MM-TT.
	 * @return array {date, overdue}
	 */
	public static function maintenance_due( $last_on, $days, $today ) {
		$last = Todos::date( $last_on );

		if ( '' === $last ) {
			return array( 'date' => $today, 'overdue' => true );
		}

		$due = gmdate( 'Y-m-d', strtotime( $last . ' UTC' ) + (int) $days * 86400 );

		return $due < $today ? array( 'date' => $today, 'overdue' => true ) : array( 'date' => $due, 'overdue' => false );
	}

	/**
	 * Termine aus den regelmäßigen Wartungen der Geräte.
	 *
	 * @param array  $rows  Zeilen mit printer_id, name, interval, label, last_on, days.
	 * @param string $today Heute JJJJ-MM-TT.
	 * @param array  $duty  Zuständigkeiten; `wartung:<Gerät>` gilt je Gerät.
	 * @return array
	 */
	public static function from_maintenance( array $rows, $today, array $duty = array() ) {
		$out = array();

		foreach ( $rows as $r ) {
			$due = self::maintenance_due( (string) $r['last_on'], (int) $r['days'], $today );

			$out[] = array(
				'uid'     => 'wartung-' . (int) $r['printer_id'] . '-' . (string) $r['interval'],
				'kind'    => 'wartung',
				'title'   => sprintf(
					/* translators: 1: Intervall, 2: Gerät. */
					__( 'Wartung %1$s: %2$s', 'lindenweg16' ),
					(string) $r['label'],
					(string) $r['name']
				),
				'sub'     => $due['overdue'] ? __( 'überfällig', 'lindenweg16' ) : '',
				'all_day' => true,
				'date'    => $due['date'],
				'start'   => null,
				'end'     => null,
				'done'    => false,
				'href'    => '',
				'users'   => Duties::users_for( $duty, 'wartung:' . (int) $r['printer_id'] ),
			);
		}

		return $out;
	}

	/**
	 * Nur die Termine, die eine Person sieht: ihre eigenen und die ohne Zuständigen.
	 *
	 * @param array $events  Termine.
	 * @param int   $user_id Person.
	 * @return array
	 */
	public static function for_user( array $events, $user_id ) {
		$out = array();

		foreach ( $events as $e ) {
			$users = isset( $e['users'] ) ? (array) $e['users'] : array();

			if ( ! $users || in_array( (int) $user_id, array_map( 'intval', $users ), true ) ) {
				$out[] = $e;
			}
		}

		return $out;
	}

	/**
	 * Kurzfassung für die Startseite: heute, bald, nächster Plattenwechsel.
	 *
	 * @param array  $events Termine einer Person (sortiert, auch Vergangenes).
	 * @param int    $now    Jetzt (Unix).
	 * @param string $today  Heute JJJJ-MM-TT.
	 * @param int    $limit  Höchstzahl der kommenden Termine.
	 * @return array {heute, bald, wechsel, ueberfaellig, wartung}
	 */
	public static function summary( array $events, $now, $today, $limit = 5 ) {
		$out = array(
			'heute'        => array(),
			'bald'         => array(),
			'wechsel'      => null,
			'ueberfaellig' => 0,
			'wartung'      => 0,
		);

		foreach ( $events as $e ) {
			if ( ! empty( $e['done'] ) ) {
				continue;
			}

			if ( 'wechsel' === $e['kind'] && null === $out['wechsel'] && (int) $e['start'] >= (int) $now ) {
				$out['wechsel'] = $e;
			}

			if ( 'wartung' === $e['kind'] && $e['date'] <= $today ) {
				++$out['wartung'];
				continue;
			}

			if ( 'todo' === $e['kind'] && $e['date'] < $today ) {
				++$out['ueberfaellig'];
				continue;
			}

			if ( $e['date'] === $today ) {
				$out['heute'][] = $e;
			} elseif ( $e['date'] > $today && count( $out['bald'] ) < (int) $limit ) {
				$out['bald'][] = $e;
			}
		}

		return $out;
	}

	/**
	 * Termine eines Zeitraums, nach Beginn sortiert (ganztägige zuerst).
	 *
	 * @param array  $events Termine.
	 * @param string $from   Erster Tag JJJJ-MM-TT.
	 * @param string $to     Letzter Tag JJJJ-MM-TT.
	 * @return array
	 */
	public static function in_range( array $events, $from, $to ) {
		$out = array();

		foreach ( $events as $e ) {
			if ( $e['date'] >= $from && $e['date'] <= $to ) {
				$out[] = $e;
			}
		}

		usort(
			$out,
			static function ( $a, $b ) {
				if ( $a['date'] !== $b['date'] ) {
					return strcmp( $a['date'], $b['date'] );
				}

				if ( $a['all_day'] !== $b['all_day'] ) {
					return $a['all_day'] ? -1 : 1;
				}

				$sa = (int) $a['start'];
				$sb = (int) $b['start'];

				return $sa === $sb ? strcmp( $a['uid'], $b['uid'] ) : $sa <=> $sb;
			}
		);

		return $out;
	}

	/**
	 * Text für ICS maskieren.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function ics_text( $text ) {
		$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
		$text = str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\\;', '\\,', '\\n' ), $text );

		return $text;
	}

	/**
	 * Zeile nach RFC 5545 auf höchstens 75 Byte umbrechen (UTF-8 bleibt ganz).
	 *
	 * @param string $line Zeile.
	 * @return string Mit CRLF und Fortsetzungszeilen.
	 */
	public static function ics_fold( $line ) {
		$out   = '';
		$chunk = '';
		$limit = 75;

		foreach ( preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
			if ( strlen( $chunk ) + strlen( $ch ) > $limit ) {
				$out  .= $chunk . "\r\n";
				$chunk = ' ';
				$limit = 75;
			}

			$chunk .= $ch;
		}

		return $out . $chunk . "\r\n";
	}

	/**
	 * Zeitpunkt für ICS (UTC).
	 *
	 * @param int $ts Unix-Zeit.
	 * @return string
	 */
	protected static function utc( $ts ) {
		return gmdate( 'Ymd\THis\Z', (int) $ts );
	}

	/**
	 * ICS-Datei aus Terminen.
	 *
	 * @param array  $events Termine.
	 * @param string $name   Name des Kalenders.
	 * @param int    $now    Jetzt (Unix), für DTSTAMP.
	 * @return string
	 */
	public static function ics( array $events, $name, $now ) {
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Lindenweg16//ERP Kalender//DE',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . self::ics_text( $name ),
			'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
			'X-PUBLISHED-TTL:PT1H',
		);

		foreach ( $events as $e ) {
			if ( ! empty( $e['done'] ) ) {
				continue;
			}

			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:' . $e['uid'] . '@lindenweg16';
			$lines[] = 'DTSTAMP:' . self::utc( $now );

			if ( $e['all_day'] ) {
				$day     = str_replace( '-', '', $e['date'] );
				$next    = gmdate( 'Ymd', strtotime( $e['date'] . ' UTC' ) + 86400 );
				$lines[] = 'DTSTART;VALUE=DATE:' . $day;
				$lines[] = 'DTEND;VALUE=DATE:' . $next;
			} else {
				$lines[] = 'DTSTART:' . self::utc( $e['start'] );
				$lines[] = 'DTEND:' . self::utc( $e['end'] );
			}

			$lines[] = 'SUMMARY:' . self::ics_text( $e['title'] );

			if ( '' !== (string) $e['sub'] ) {
				$lines[] = 'DESCRIPTION:' . self::ics_text( $e['sub'] );
			}

			if ( 'wechsel' === $e['kind'] ) {
				$lines[] = 'BEGIN:VALARM';
				$lines[] = 'ACTION:DISPLAY';
				$lines[] = 'DESCRIPTION:' . self::ics_text( $e['title'] );
				$lines[] = 'TRIGGER:-PT15M';
				$lines[] = 'END:VALARM';
			}

			$lines[] = 'END:VEVENT';
		}

		$lines[] = 'END:VCALENDAR';

		return implode( '', array_map( array( __CLASS__, 'ics_fold' ), $lines ) );
	}
}
