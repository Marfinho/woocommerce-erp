<?php
/**
 * Filamentbuchung eines Druckjobs: reine Regeln, ohne Datenbank.
 *
 * Woher die Gramm kommen (geslicte Platte vor Revisionsgewicht), wie viel
 * ein Fehldruck anteilig verbraucht, wann die Restmenge einer Rolle
 * auffällig von der AMS-Anzeige abweicht und wie lange wirklich gedruckt
 * wurde (Pausen zählen nicht). Workflow::report() setzt die Ergebnisse
 * zusammen; hier liegt nur, was sich ohne WordPress prüfen lässt.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Regeln der Filamentbuchung.
 */
class FilamentBooking {

	/** Buchungsarten eines Druckjobs. */
	const TYPE_NORMAL    = 'normal';
	const TYPE_FEHLDRUCK = 'fehldruck';

	/** Gründe für einen Fehldruck (Auswahlliste). */
	const FAIL_REASONS = array( 'erste_schicht', 'spaghetti', 'abbruch_manuell', 'sonstiges' );

	/** Standard-Warnschwelle für den AMS-Vergleich in Prozentpunkten. */
	const DEFAULT_AMS_THRESHOLD = 20;

	/** Einstellung (Core\Settings) für die Warnschwelle. */
	const SETTING_AMS_THRESHOLD = 'filament_ams_schwelle';

	/**
	 * Bezeichnungen der Fehldruck-Gründe.
	 *
	 * @return array
	 */
	public static function fail_labels() {
		return array(
			'erste_schicht'   => __( 'Erste Schicht hält nicht', 'lindenweg16' ),
			'spaghetti'       => __( 'Spaghetti (Teil gelöst)', 'lindenweg16' ),
			'abbruch_manuell' => __( 'Von Hand abgebrochen', 'lindenweg16' ),
			'sonstiges'       => __( 'Sonstiges', 'lindenweg16' ),
		);
	}

	/**
	 * Der Fehldruck-Grund als Fehlerursache des Druckjournals (Ausschussauswertung).
	 *
	 * @param string $fail_reason Fehldruck-Grund.
	 * @return string Eintrag aus PrintJobRepository::FAILURE_REASONS.
	 */
	public static function failure_reason_for( $fail_reason ) {
		$map = array(
			'erste_schicht'   => 'erste_schicht',
			'spaghetti'       => 'sonstiges',
			'abbruch_manuell' => 'abbruch',
			'sonstiges'       => 'sonstiges',
		);

		return isset( $map[ $fail_reason ] ) ? $map[ $fail_reason ] : 'sonstiges';
	}

	/**
	 * Warnschwelle für den AMS-Vergleich (Prozentpunkte der Nennmenge).
	 *
	 * @return int
	 */
	public static function ams_threshold() {
		$v = class_exists( '\\Lindenweg16\\Core\\Settings' ) ? \Lindenweg16\Core\Settings::get( self::SETTING_AMS_THRESHOLD, self::DEFAULT_AMS_THRESHOLD ) : self::DEFAULT_AMS_THRESHOLD;

		return self::sanitize_threshold( $v );
	}

	/**
	 * Warnschwelle auf 1..100 begrenzen; Unsinn wird zum Standard.
	 *
	 * @param mixed $v Eingabe.
	 * @return int
	 */
	public static function sanitize_threshold( $v ) {
		if ( ! is_numeric( $v ) ) {
			return self::DEFAULT_AMS_THRESHOLD;
		}

		return max( 1, min( 100, (int) round( (float) $v ) ) );
	}

	/**
	 * Plattengramm: geslicte Platte (used_g aller Filamente, also inkl.
	 * Spülturm, Brim, Stützen), sonst Revisionsgewicht × Teile.
	 *
	 * @param float|null $slice_g Gramm laut slice_info der Druckdatei, null = unbekannt.
	 * @param array      $items   Positionen: {weight_g, qty} (Revisionsgewicht je Teil).
	 * @return array {g, source} source: slice oder revision.
	 */
	public static function plate_grams( $slice_g, array $items ) {
		if ( null !== $slice_g && is_numeric( $slice_g ) && (float) $slice_g > 0 ) {
			return array( 'g' => round( (float) $slice_g, 1 ), 'source' => 'slice' );
		}

		$sum = 0.0;
		foreach ( $items as $item ) {
			$sum += max( 0.0, (float) $item['weight_g'] ) * max( 0.0, (float) $item['qty'] );
		}

		return array( 'g' => round( $sum, 1 ), 'source' => 'revision' );
	}

	/**
	 * Plattengramm auf die Positionen verteilen (gemischte Platten).
	 *
	 * Anteil nach Revisionsgewicht × Teile; fehlen alle Gewichte, nach
	 * Stückzahl. Rundungsrest geht auf die letzte Position, damit die Summe
	 * genau dem Plattengramm entspricht.
	 *
	 * @param float $plate_g Plattengramm.
	 * @param array $items   index => {weight_g, qty}.
	 * @return array index => Gramm.
	 */
	public static function distribute( $plate_g, array $items ) {
		$out = array();

		if ( ! $items ) {
			return $out;
		}

		$basis = array();
		$total = 0.0;
		foreach ( $items as $i => $item ) {
			$basis[ $i ] = max( 0.0, (float) $item['weight_g'] ) * max( 0.0, (float) $item['qty'] );
			$total      += $basis[ $i ];
		}

		if ( $total <= 0 ) {
			foreach ( $items as $i => $item ) {
				$basis[ $i ] = max( 0.0, (float) $item['qty'] );
				$total      += $basis[ $i ];
			}
		}

		$plate_g = max( 0.0, (float) $plate_g );
		$rest    = round( $plate_g, 1 );
		$keys    = array_keys( $items );
		$last    = end( $keys );

		foreach ( $items as $i => $item ) {
			if ( $i === $last ) {
				$out[ $i ] = round( max( 0.0, $rest ), 1 );
				break;
			}

			$share     = $total > 0 ? round( $plate_g * $basis[ $i ] / $total, 1 ) : round( $plate_g / count( $items ), 1 );
			$out[ $i ] = $share;
			$rest     -= $share;
		}

		return $out;
	}

	/**
	 * Fortschritt auf 0..100 begrenzen; null bleibt null (unbekannt).
	 *
	 * @param mixed $progress Eingabe.
	 * @return int|null
	 */
	public static function clamp_progress( $progress ) {
		if ( null === $progress || '' === $progress || ! is_numeric( $progress ) ) {
			return null;
		}

		return max( 0, min( 100, (int) round( (float) $progress ) ) );
	}

	/**
	 * Ist-Gramm eines Druckjobs.
	 *
	 * Normal: der geplante Wert. Fehldruck: anteilig nach Fortschritt
	 * (Bambu progress_percent oder in der Meldung überschrieben). Ist der
	 * Fortschritt unbekannt, zählt der Fehldruck voll – lieber zu viel
	 * Verbrauch als Filament, das es nicht mehr gibt.
	 *
	 * @param float    $planned_g Geplante Gramm.
	 * @param string   $type      normal oder fehldruck.
	 * @param int|null $progress  Fortschritt in Prozent.
	 * @return float
	 */
	public static function actual_grams( $planned_g, $type, $progress = null ) {
		$planned_g = max( 0.0, (float) $planned_g );

		if ( self::TYPE_FEHLDRUCK !== $type ) {
			return round( $planned_g, 1 );
		}

		$progress = self::clamp_progress( $progress );

		if ( null === $progress ) {
			return round( $planned_g, 1 );
		}

		return round( $planned_g * $progress / 100, 1 );
	}

	/**
	 * Überverbrauch: so viel mehr, als die Rolle rechnerisch noch hatte.
	 *
	 * @param float|null $remaining_g Rechnerischer Rest der Rolle vor der Buchung, null = unbekannt.
	 * @param float      $actual_g    Gebuchte Gramm.
	 * @return float 0, wenn der Rest reichte oder unbekannt ist.
	 */
	public static function overconsumption( $remaining_g, $actual_g ) {
		if ( null === $remaining_g ) {
			return 0.0;
		}

		return round( max( 0.0, (float) $actual_g - max( 0.0, (float) $remaining_g ) ), 1 );
	}

	/**
	 * Vergleich der rechnerischen Restmenge mit der AMS-Anzeige.
	 *
	 * Bucht nichts. Abweichung in Prozentpunkten der Nennmenge: Rechnet das
	 * ERP 60 % Rest und das AMS zeigt 35 %, sind es 25 Punkte.
	 *
	 * @param float|null $computed_g  Rechnerischer Rest der Rolle.
	 * @param float|null $nominal_g   Nennmenge der Rolle (start_g).
	 * @param mixed      $remain_pct  AMS-Anzeige in Prozent (negativ = unbekannt).
	 * @param int        $threshold   Warnschwelle in Prozentpunkten.
	 * @return array|null Null, wenn nicht vergleichbar; sonst {computed_pct, ams_pct, ams_g, diff_pct, warn}.
	 */
	public static function ams_compare( $computed_g, $nominal_g, $remain_pct, $threshold = self::DEFAULT_AMS_THRESHOLD ) {
		if ( null === $computed_g || null === $nominal_g || (float) $nominal_g <= 0 ) {
			return null;
		}

		if ( null === $remain_pct || '' === $remain_pct || ! is_numeric( $remain_pct ) || (float) $remain_pct < 0 || (float) $remain_pct > 100 ) {
			return null;
		}

		$computed_pct = max( 0.0, (float) $computed_g ) / (float) $nominal_g * 100;
		$diff         = $computed_pct - (float) $remain_pct;

		return array(
			'computed_pct' => round( $computed_pct, 1 ),
			'ams_pct'      => (int) $remain_pct,
			'ams_g'        => round( (float) $nominal_g * (float) $remain_pct / 100 ),
			'diff_pct'     => round( $diff, 1 ),
			'warn'         => abs( $diff ) > self::sanitize_threshold( $threshold ),
		);
	}

	/**
	 * Druckzeit in Stunden ohne Pausen.
	 *
	 * Reihenfolge: Ist-Minuten des Bambu-Auftrags (beim Abschluss schon ohne
	 * Pausen gerechnet), sonst Wandzeit abzüglich gemessener Pausen, sonst
	 * reine Wandzeit.
	 *
	 * @param float      $wall_h         Wandzeit Start bis Ende.
	 * @param float|null $actual_minutes actual_print_minutes des Auftrags.
	 * @param int        $paused_s       Gemessene Pausen in Sekunden.
	 * @return array {h, source} source: drucker, pausen oder wandzeit.
	 */
	public static function print_hours( $wall_h, $actual_minutes = null, $paused_s = 0 ) {
		if ( null !== $actual_minutes && is_numeric( $actual_minutes ) && (float) $actual_minutes > 0 ) {
			return array( 'h' => round( (float) $actual_minutes / 60, 3 ), 'source' => 'drucker' );
		}

		$wall_h = max( 0.0, (float) $wall_h );

		if ( (int) $paused_s > 0 ) {
			return array( 'h' => round( max( 0.0, $wall_h - (int) $paused_s / 3600 ), 3 ), 'source' => 'pausen' );
		}

		return array( 'h' => round( $wall_h, 3 ), 'source' => 'wandzeit' );
	}

	/**
	 * Vorschlag aus dem Wiegen: Korrektur der Rolle, damit der Rest der Waage
	 * entspricht. Nur ein Vorschlag – gebucht wird erst nach Bestätigung.
	 *
	 * @param float $estimated_g Rechnerischer Rest.
	 * @param float $gross_g     Waage samt Spule.
	 * @param float $tare_g      Leere Spule.
	 * @param float $corr_g      Bisherige Korrektur der Rolle.
	 * @return array {measured_g, delta_g, new_corr_g}
	 */
	public static function weigh_suggestion( $estimated_g, $gross_g, $tare_g, $corr_g ) {
		$m = RollAllocator::measurement( $estimated_g, $gross_g, $tare_g );

		return array(
			'measured_g' => $m['measured_g'],
			'delta_g'    => $m['delta_g'],
			'new_corr_g' => round( (float) $corr_g + $m['delta_g'], 1 ),
		);
	}
}
