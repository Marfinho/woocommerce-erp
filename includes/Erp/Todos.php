<?php
/**
 * Eigene To-dos mit Datum für den ERP-Kalender.
 *
 * Die Regeln (Eingaben prüfen, abhaken, sortieren) sind reine Funktionen und
 * ohne Datenbank testbar. Gespeichert wird die Liste als eine Option; für die
 * Menge eines Kleinbetriebs genügt das.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * To-dos.
 */
class Todos {

	/**
	 * Name der Option.
	 */
	const OPTION = 'lw16_erp_todos';

	/**
	 * Höchstzahl gespeicherter To-dos. Erledigte fallen zuerst heraus.
	 */
	const MAX = 500;

	/**
	 * Eingaben prüfen und bereinigen.
	 *
	 * @param array $in Eingaben (title, note, due, time).
	 * @return array {fields: array, error: string}
	 */
	public static function clean_input( array $in ) {
		$title = isset( $in['title'] ) ? trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $in['title'] ) ) ) : '';
		$note  = isset( $in['note'] ) ? trim( wp_strip_all_tags( (string) $in['note'] ) ) : '';
		$due   = isset( $in['due'] ) ? self::date( $in['due'] ) : '';
		$time  = isset( $in['time'] ) ? self::time( $in['time'] ) : '';

		if ( isset( $in['due'] ) && '' !== trim( (string) $in['due'] ) && '' === $due ) {
			return array( 'fields' => array(), 'error' => __( 'Das Datum ist ungültig. Schreibe es so: 2026-12-24.', 'lindenweg16' ) );
		}

		if ( isset( $in['time'] ) && '' !== trim( (string) $in['time'] ) && '' === $time ) {
			return array( 'fields' => array(), 'error' => __( 'Die Uhrzeit ist ungültig. Schreibe sie so: 18:30.', 'lindenweg16' ) );
		}

		if ( '' === $title ) {
			return array( 'fields' => array(), 'error' => __( 'Gib dem To-do einen Titel.', 'lindenweg16' ) );
		}

		if ( '' !== $time && '' === $due ) {
			return array( 'fields' => array(), 'error' => __( 'Eine Uhrzeit braucht ein Datum.', 'lindenweg16' ) );
		}

		return array(
			'fields' => array(
				'title' => mb_substr( $title, 0, 140 ),
				'note'  => mb_substr( $note, 0, 1000 ),
				'due'   => $due,
				'time'  => $time,
			),
			'error'  => '',
		);
	}

	/**
	 * Datum JJJJ-MM-TT prüfen.
	 *
	 * @param mixed $value Eingabe.
	 * @return string Datum oder leer.
	 */
	public static function date( $value ) {
		$value = trim( (string) $value );

		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return '';
		}

		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : '';
	}

	/**
	 * Uhrzeit HH:MM prüfen.
	 *
	 * @param mixed $value Eingabe.
	 * @return string Uhrzeit oder leer.
	 */
	public static function time( $value ) {
		$value = trim( (string) $value );

		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $value ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * Gespeicherte Liste säubern: nur gültige Einträge, mit allen Feldern.
	 *
	 * @param mixed $raw Gespeicherter Wert.
	 * @return array
	 */
	public static function normalize( $raw ) {
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) || empty( $row['title'] ) ) {
				continue;
			}

			$out[] = array(
				'id'      => (string) $row['id'],
				'title'   => (string) $row['title'],
				'note'    => isset( $row['note'] ) ? (string) $row['note'] : '',
				'due'     => isset( $row['due'] ) ? self::date( $row['due'] ) : '',
				'time'    => isset( $row['time'] ) ? self::time( $row['time'] ) : '',
				'done'    => ! empty( $row['done'] ),
				'done_at' => isset( $row['done_at'] ) ? (int) $row['done_at'] : 0,
				'created' => isset( $row['created'] ) ? (int) $row['created'] : 0,
				'user'    => isset( $row['user'] ) ? (int) $row['user'] : 0,
				'by'      => isset( $row['by'] ) ? (int) $row['by'] : 0,
			);
		}

		return $out;
	}

	/**
	 * Personen, die ein To-do sehen: die zuständige und die, die es angelegt hat.
	 *
	 * @param array $todo To-do.
	 * @return int[]
	 */
	public static function people( array $todo ) {
		return array_values( array_unique( array_filter( array( (int) ( $todo['user'] ?? 0 ), (int) ( $todo['by'] ?? 0 ) ) ) ) );
	}

	/**
	 * Darf diese Person das To-do sehen, ändern oder löschen?
	 *
	 * @param array $todo    To-do.
	 * @param int   $user_id Person.
	 * @return bool
	 */
	public static function may_touch( array $todo, $user_id ) {
		return in_array( (int) $user_id, self::people( $todo ), true );
	}

	/**
	 * Nur die To-dos einer Person: eigene und die, die sie vergeben hat.
	 *
	 * @param array $list    Liste.
	 * @param int   $user_id Person.
	 * @return array
	 */
	public static function for_user( array $list, $user_id ) {
		$out = array();

		foreach ( $list as $todo ) {
			if ( self::may_touch( $todo, $user_id ) ) {
				$out[] = $todo;
			}
		}

		return $out;
	}

	/**
	 * Neues To-do an die Liste hängen.
	 *
	 * @param array  $list   Liste.
	 * @param array  $fields Bereinigte Felder; user = zuständige Person, by = wer es anlegt.
	 * @param string $id     Kennung.
	 * @param int    $now    Jetzt (Unix).
	 * @return array Neue Liste.
	 */
	public static function add( array $list, array $fields, $id, $now ) {
		if ( empty( $fields['user'] ) ) {
			$fields['user'] = (int) ( $fields['by'] ?? 0 );
		}

		$list[] = array_merge(
			$fields,
			array(
				'id'      => (string) $id,
				'done'    => false,
				'done_at' => 0,
				'created' => (int) $now,
			)
		);

		return self::trim_list( $list );
	}

	/**
	 * Felder eines To-dos ändern.
	 *
	 * @param array  $list   Liste.
	 * @param string $id     Kennung.
	 * @param array  $fields Neue Felder (bereinigt, teilweise erlaubt).
	 * @return array|null Neue Liste oder null, wenn es das To-do nicht gibt.
	 */
	public static function change( array $list, $id, array $fields ) {
		foreach ( $list as $i => $row ) {
			if ( (string) $row['id'] === (string) $id ) {
				$list[ $i ] = array_merge( $row, $fields );

				return $list;
			}
		}

		return null;
	}

	/**
	 * Abhaken oder wieder öffnen.
	 *
	 * @param array  $list Liste.
	 * @param string $id   Kennung.
	 * @param bool   $done Erledigt?
	 * @param int    $now  Jetzt (Unix).
	 * @return array|null
	 */
	public static function mark( array $list, $id, $done, $now ) {
		return self::change(
			$list,
			$id,
			array(
				'done'    => (bool) $done,
				'done_at' => $done ? (int) $now : 0,
			)
		);
	}

	/**
	 * To-do entfernen.
	 *
	 * @param array  $list Liste.
	 * @param string $id   Kennung.
	 * @return array|null Neue Liste oder null, wenn es das To-do nicht gibt.
	 */
	public static function remove( array $list, $id ) {
		$out = array();

		foreach ( $list as $row ) {
			if ( (string) $row['id'] !== (string) $id ) {
				$out[] = $row;
			}
		}

		return count( $out ) === count( $list ) ? null : $out;
	}

	/**
	 * Auf die Höchstzahl kürzen: die ältesten erledigten fallen zuerst heraus.
	 *
	 * @param array $list Liste.
	 * @return array
	 */
	public static function trim_list( array $list ) {
		if ( count( $list ) <= self::MAX ) {
			return $list;
		}

		usort(
			$list,
			static function ( $a, $b ) {
				// Offene zuerst behalten, dann die neuesten erledigten.
				if ( $a['done'] !== $b['done'] ) {
					return $a['done'] ? 1 : -1;
				}

				return (int) $b['done_at'] <=> (int) $a['done_at'];
			}
		);

		return array_slice( $list, 0, self::MAX );
	}

	/**
	 * Offene To-dos zuerst, nach Datum und Uhrzeit; ohne Datum ans Ende.
	 *
	 * @param array $list Liste.
	 * @return array
	 */
	public static function sort( array $list ) {
		usort(
			$list,
			static function ( $a, $b ) {
				if ( $a['done'] !== $b['done'] ) {
					return $a['done'] ? 1 : -1;
				}

				$ka = ( '' === $a['due'] ? '9999-99-99' : $a['due'] ) . ' ' . ( '' === $a['time'] ? '00:00' : $a['time'] );
				$kb = ( '' === $b['due'] ? '9999-99-99' : $b['due'] ) . ' ' . ( '' === $b['time'] ? '00:00' : $b['time'] );

				return strcmp( $ka, $kb ) ?: strcmp( $a['id'], $b['id'] );
			}
		);

		return $list;
	}

	/**
	 * Liste lesen.
	 *
	 * @return array
	 */
	public static function all() {
		return self::normalize( get_option( self::OPTION, array() ) );
	}

	/**
	 * Liste speichern.
	 *
	 * @param array $list Liste.
	 */
	public static function save( array $list ) {
		update_option( self::OPTION, array_values( $list ), false );
	}

	/**
	 * Neue Kennung.
	 *
	 * @return string
	 */
	public static function new_id() {
		return 't' . bin2hex( random_bytes( 5 ) );
	}
}
