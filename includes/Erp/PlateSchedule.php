<?php
/**
 * Reihenfolge der wartenden Druckplatten nach Zeitfenstern.
 *
 * Der Drucker druckt ohne dich, das Wechseln der Platte nicht. Eine Platte,
 * die außerhalb deiner Zeitfenster fertig wird, bleibt liegen, bis du wieder
 * da bist - der Drucker steht so lange still. Diese Regel sucht die
 * Reihenfolge, mit der alle wartenden Platten am frühesten fertig sind.
 *
 * - Eine von Hand gewählte Platte („als Nächstes“) kommt immer zuerst.
 * - Danach kommen alle Platten mit Teilen für offene Bestellungen, dann die
 *   Platten für das Lager. Innerhalb jeder Gruppe zählt nur die Zeit.
 * - Gewertet wird: zuerst das Ende der letzten Bestellplatte, dann das Ende
 *   der letzten Platte überhaupt, dann die Summe aller Endzeiten (je früher
 *   die einzelnen Platten fertig sind, desto besser), zuletzt die Nummer.
 * - Bis 40320 Reihenfolgen (8 Platten) rechnet die Regel alle durch. Darüber baut sie die
 *   Reihenfolge schrittweise (immer die Platte mit dem kürzesten Stillstand
 *   danach) und verbessert sie durch Tauschen.
 *
 * Reine Regel ohne Datenbank und Uhr: Zeiten kommen als Unix-Zeitstempel.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Plant die Reihenfolge der Druckplatten.
 */
class PlateSchedule {

	/** Höchstzahl der Reihenfolgen, die vollständig durchgerechnet werden. */
	const EXHAUSTIVE_MAX = 40320;

	/** Wie viele Tauschrunden die Näherung höchstens macht. */
	const SWAP_ROUNDS = 50;

	/**
	 * Vorgabe: Mo–Fr 6–7 und 17–23 Uhr, Sa–So 10–23 Uhr.
	 *
	 * @return array ISO-Wochentag (1 = Montag … 7 = Sonntag) => Text.
	 */
	public static function default_windows() {
		return array(
			1 => '06:00-07:00, 17:00-23:00',
			2 => '06:00-07:00, 17:00-23:00',
			3 => '06:00-07:00, 17:00-23:00',
			4 => '06:00-07:00, 17:00-23:00',
			5 => '06:00-07:00, 17:00-23:00',
			6 => '10:00-23:00',
			7 => '10:00-23:00',
		);
	}

	/**
	 * Zeitfenster eines Tages lesen: „06:00-07:00, 17:00-23:00“.
	 *
	 * Unlesbare Teile fallen weg. „24:00“ ist als Ende erlaubt.
	 *
	 * @param string $text Eingabe.
	 * @return array Liste [von, bis] in Minuten seit Mitternacht, aufsteigend.
	 */
	public static function parse_day( $text ) {
		$out = array();

		foreach ( preg_split( '/[,;]+/', (string) $text ) as $part ) {
			if ( ! preg_match( '/^\s*(\d{1,2})(?::(\d{2}))?\s*[-–]\s*(\d{1,2})(?::(\d{2}))?\s*$/u', $part, $m ) ) {
				continue;
			}

			$from = (int) $m[1] * 60 + ( isset( $m[2] ) && '' !== $m[2] ? (int) $m[2] : 0 );
			$to   = (int) $m[3] * 60 + ( isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : 0 );

			if ( (int) $m[1] > 24 || (int) $m[3] > 24 || $from >= $to || $to > 1440 ) {
				continue;
			}

			$out[] = array( $from, $to );
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);

		return $out;
	}

	/**
	 * Zeitfenster eines Tages als Text, so wie es gespeichert wird.
	 *
	 * @param array $day Liste [von, bis] in Minuten.
	 * @return string
	 */
	public static function format_day( array $day ) {
		$parts = array();

		foreach ( $day as $w ) {
			$parts[] = sprintf( '%02d:%02d-%02d:%02d', intdiv( $w[0], 60 ), $w[0] % 60, intdiv( $w[1], 60 ), $w[1] % 60 );
		}

		return implode( ', ', $parts );
	}

	/**
	 * Eingabe der Woche bereinigen.
	 *
	 * @param mixed $in ISO-Wochentag => Text.
	 * @return array ISO-Wochentag => Text.
	 */
	public static function sanitize_windows( $in ) {
		$def = self::default_windows();
		$out = array();

		for ( $d = 1; $d <= 7; $d++ ) {
			$raw       = is_array( $in ) && isset( $in[ $d ] ) ? (string) $in[ $d ] : ( is_array( $in ) && isset( $in[ (string) $d ] ) ? (string) $in[ (string) $d ] : $def[ $d ] );
			$out[ $d ] = self::format_day( self::parse_day( $raw ) );
		}

		return $out;
	}

	/**
	 * Konkrete Zeiträume, in denen eine Platte gewechselt werden kann.
	 *
	 * Eine Platte muss mindestens $buffer_min Minuten vor Fensterende fertig
	 * sein, sonst zählt das nächste Fenster. Deshalb endet jeder Zeitraum
	 * um den Puffer früher.
	 *
	 * @param array         $week       ISO-Wochentag => Text.
	 * @param int           $from_ts    Ab hier (Unix).
	 * @param int           $days       So viele Tage voraus.
	 * @param \DateTimeZone $tz         Zeitzone des Shops.
	 * @param int           $buffer_min Puffer vor Fensterende.
	 * @return array Liste [start, ende] als Unix-Zeitstempel, aufsteigend.
	 */
	public static function intervals( array $week, $from_ts, $days, \DateTimeZone $tz, $buffer_min = 15 ) {
		$out = array();
		$day = ( new \DateTimeImmutable( '@' . (int) $from_ts ) )->setTimezone( $tz )->setTime( 0, 0 );

		// Kein einziges Fenster in der ganzen Woche: Dann gibt es keine
		// Einschränkung, gewechselt werden kann jederzeit.
		$any = false;
		for ( $d = 1; $d <= 7; $d++ ) {
			$any = $any || (bool) self::parse_day( isset( $week[ $d ] ) ? $week[ $d ] : '' );
		}

		if ( ! $any ) {
			return array( array( (int) $from_ts, (int) $from_ts + max( 1, (int) $days ) * DAY_IN_SECONDS ) );
		}

		for ( $i = 0; $i < max( 1, (int) $days ); $i++ ) {
			$date = $day->modify( '+' . $i . ' days' );
			$iso  = (int) $date->format( 'N' );

			foreach ( self::parse_day( isset( $week[ $iso ] ) ? $week[ $iso ] : '' ) as $w ) {
				$start = $date->setTime( intdiv( $w[0], 60 ), $w[0] % 60 )->getTimestamp();
				$end   = 1440 === $w[1] ? $date->modify( '+1 day' )->getTimestamp() : $date->setTime( intdiv( $w[1], 60 ), $w[1] % 60 )->getTimestamp();
				$end  -= max( 0, (int) $buffer_min ) * 60;

				if ( $end > $start && $end > (int) $from_ts ) {
					$out[] = array( $start, $end );
				}
			}
		}

		return $out;
	}

	/**
	 * Frühester Zeitpunkt ab $t, an dem gewechselt werden kann.
	 *
	 * Ohne Zeitfenster ist immer jemand da. Liegt $t hinter allen
	 * Zeiträumen, gilt $t selbst - weiter als die Zeiträume reicht die
	 * Planung nicht.
	 *
	 * @param int   $t         Zeitpunkt.
	 * @param array $intervals Ergebnis von intervals().
	 * @return int
	 */
	public static function available( $t, array $intervals ) {
		foreach ( $intervals as $iv ) {
			if ( $t <= $iv[1] ) {
				return max( $t, $iv[0] );
			}
		}

		return $t;
	}

	/**
	 * Eine feste Reihenfolge durchspielen.
	 *
	 * @param array $seq       Platten {id, minutes, order} in Reihenfolge.
	 * @param int   $start_ts  Erster möglicher Start.
	 * @param bool  $start_now true: die erste Platte startet sofort (Platte gerade frei gemeldet).
	 * @param array $intervals Zeiträume zum Wechseln.
	 * @return array {rows: Liste {id, start, end, swap}, key: Wertung}
	 */
	public static function simulate( array $seq, $start_ts, $start_now, array $intervals ) {
		$t         = $start_now ? (int) $start_ts : self::available( (int) $start_ts, $intervals );
		$rows      = array();
		$order_end = 0;
		$sum       = 0;
		$end       = $t;

		foreach ( $seq as $plate ) {
			$start = $t;
			$end   = $start + max( 0, (int) $plate['minutes'] ) * 60;
			$t     = self::available( $end, $intervals );

			$rows[] = array(
				'id'    => $plate['id'],
				'start' => $start,
				'end'   => $end,
				'swap'  => $t,
			);

			$sum += $end;
			if ( ! empty( $plate['order'] ) ) {
				$order_end = $end;
			}
		}

		return array(
			'rows' => $rows,
			'key'  => array( $order_end, $end, $sum ),
		);
	}

	/**
	 * Die beste Reihenfolge finden.
	 *
	 * @param array $plates    Platten {id, minutes, order (bool), pinned (bool)}.
	 * @param int   $start_ts  Erster möglicher Start (Unix).
	 * @param bool  $start_now true: Die erste Platte startet sofort.
	 * @param array $intervals Zeiträume zum Wechseln (intervals()).
	 * @return array {rows: Liste {id, start, end, swap, order, pinned}, finish}
	 */
	public static function plan( array $plates, $start_ts, $start_now, array $intervals ) {
		$pinned = array();
		$orders = array();
		$stock  = array();

		foreach ( array_values( $plates ) as $p ) {
			$p = array(
				'id'      => $p['id'],
				'minutes' => max( 0, (int) $p['minutes'] ),
				'order'   => ! empty( $p['order'] ),
				'pinned'  => ! empty( $p['pinned'] ),
			);

			if ( $p['pinned'] ) {
				$pinned[] = $p;
			} elseif ( $p['order'] ) {
				$orders[] = $p;
			} else {
				$stock[] = $p;
			}
		}

		$by_id = static function ( $a, $b ) {
			return $a['id'] <=> $b['id'];
		};
		usort( $pinned, $by_id );
		usort( $orders, $by_id );
		usort( $stock, $by_id );

		if ( self::factorial( count( $orders ) ) * self::factorial( count( $stock ) ) <= self::EXHAUSTIVE_MAX ) {
			$best = self::exhaustive( $pinned, $orders, $stock, $start_ts, $start_now, $intervals );
		} else {
			$best = self::heuristic( $pinned, $orders, $stock, $start_ts, $start_now, $intervals );
		}

		$sim   = self::simulate( $best, $start_ts, $start_now, $intervals );
		$rows  = array();
		$index = array();

		foreach ( $best as $p ) {
			$index[ (string) $p['id'] ] = $p;
		}

		foreach ( $sim['rows'] as $row ) {
			$p             = $index[ (string) $row['id'] ];
			$row['order']  = $p['order'];
			$row['pinned'] = $p['pinned'];
			$rows[]        = $row;
		}

		return array(
			'rows'   => $rows,
			'finish' => $rows ? $rows[ count( $rows ) - 1 ]['end'] : (int) $start_ts,
		);
	}

	/**
	 * Wertung vergleichen: kleiner ist besser.
	 *
	 * @param array $a Wertung samt Reihenfolge.
	 * @param array $b Wertung samt Reihenfolge.
	 * @return int
	 */
	protected static function compare( array $a, array $b ) {
		for ( $i = 0; $i < 3; $i++ ) {
			if ( $a['key'][ $i ] !== $b['key'][ $i ] ) {
				return $a['key'][ $i ] <=> $b['key'][ $i ];
			}
		}

		return array_column( $a['seq'], 'id' ) <=> array_column( $b['seq'], 'id' );
	}

	/**
	 * Alle Reihenfolgen durchrechnen.
	 *
	 * @param array $pinned    Von Hand gewählt.
	 * @param array $orders    Für Bestellungen.
	 * @param array $stock     Fürs Lager.
	 * @param int   $start_ts  Start.
	 * @param bool  $start_now Sofort starten.
	 * @param array $intervals Zeiträume.
	 * @return array Beste Reihenfolge.
	 */
	protected static function exhaustive( array $pinned, array $orders, array $stock, $start_ts, $start_now, array $intervals ) {
		$best = null;

		foreach ( self::permutations( $orders ) as $po ) {
			foreach ( self::permutations( $stock ) as $ps ) {
				$seq  = array_merge( $pinned, $po, $ps );
				$cand = array(
					'seq' => $seq,
					'key' => self::simulate( $seq, $start_ts, $start_now, $intervals )['key'],
				);

				if ( null === $best || self::compare( $cand, $best ) < 0 ) {
					$best = $cand;
				}
			}
		}

		return $best['seq'];
	}

	/**
	 * Näherung für viele Platten: schrittweise bauen, dann tauschen.
	 *
	 * @param array $pinned    Von Hand gewählt.
	 * @param array $orders    Für Bestellungen.
	 * @param array $stock     Fürs Lager.
	 * @param int   $start_ts  Start.
	 * @param bool  $start_now Sofort starten.
	 * @param array $intervals Zeiträume.
	 * @return array Reihenfolge.
	 */
	protected static function heuristic( array $pinned, array $orders, array $stock, $start_ts, $start_now, array $intervals ) {
		$seq = $pinned;
		$sim = self::simulate( $seq, $start_ts, $start_now, $intervals );
		$t   = $sim['rows'] ? $sim['rows'][ count( $sim['rows'] ) - 1 ]['swap'] : ( $start_now ? (int) $start_ts : self::available( (int) $start_ts, $intervals ) );

		$groups = array( $orders, $stock );
		$bounds = array();

		foreach ( $groups as $group ) {
			$from = count( $seq );

			while ( $group ) {
				$pick = null;
				$cost = null;

				foreach ( $group as $i => $p ) {
					$end  = $t + $p['minutes'] * 60;
					$idle = self::available( $end, $intervals ) - $end;
					// Kürzester Stillstand; bei Gleichstand die längere Platte.
					$c = array( $idle, -$p['minutes'], $p['id'] );

					if ( null === $cost || $c < $cost ) {
						$cost = $c;
						$pick = $i;
					}
				}

				$p     = $group[ $pick ];
				$seq[] = $p;
				$t     = self::available( $t + $p['minutes'] * 60, $intervals );
				unset( $group[ $pick ] );
			}

			$bounds[] = array( $from, count( $seq ) );
		}

		$best = array(
			'seq' => $seq,
			'key' => self::simulate( $seq, $start_ts, $start_now, $intervals )['key'],
		);

		for ( $round = 0; $round < self::SWAP_ROUNDS; $round++ ) {
			$improved = false;

			foreach ( $bounds as $b ) {
				for ( $i = $b[0]; $i < $b[1] - 1; $i++ ) {
					for ( $j = $i + 1; $j < $b[1]; $j++ ) {
						$try       = $best['seq'];
						$tmp       = $try[ $i ];
						$try[ $i ] = $try[ $j ];
						$try[ $j ] = $tmp;

						$cand = array(
							'seq' => $try,
							'key' => self::simulate( $try, $start_ts, $start_now, $intervals )['key'],
						);

						if ( self::compare( $cand, $best ) < 0 ) {
							$best     = $cand;
							$improved = true;
						}
					}
				}
			}

			if ( ! $improved ) {
				break;
			}
		}

		return $best['seq'];
	}

	/**
	 * Alle Reihenfolgen einer Liste.
	 *
	 * @param array $items Liste.
	 * @return \Generator
	 */
	protected static function permutations( array $items ) {
		if ( count( $items ) <= 1 ) {
			yield $items;
			return;
		}

		foreach ( $items as $i => $item ) {
			$rest = $items;
			unset( $rest[ $i ] );

			foreach ( self::permutations( array_values( $rest ) ) as $perm ) {
				array_unshift( $perm, $item );
				yield $perm;
			}
		}
	}

	/**
	 * Fakultät, gedeckelt (mehr braucht der Vergleich nicht).
	 *
	 * @param int $n Zahl.
	 * @return int
	 */
	protected static function factorial( $n ) {
		$f = 1;

		for ( $i = 2; $i <= $n; $i++ ) {
			$f *= $i;
			if ( $f > self::EXHAUSTIVE_MAX ) {
				return self::EXHAUSTIVE_MAX + 1;
			}
		}

		return $f;
	}
}
