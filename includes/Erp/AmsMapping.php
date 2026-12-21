<?php
/**
 * Zuordnung Rolle zu AMS-Fach je Drucker.
 *
 * Ein Druckjob kennt seine Rolle über das AMS-Fach, aus dem er druckt. Ohne
 * Zuordnung gibt es keine Buchung auf die eingesetzte Rolle und keine
 * AMS-Warnung. Die Zuordnung liegt an der Rolle (ams_printer, ams_tray_id).
 *
 * Der erste Teil ist rein (ohne WordPress) und getestet.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Log;
use Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository;
use Lindenweg16\Modules\Betrieb\BetriebAudit;
use Lindenweg16\Modules\Betrieb\FilamentRolls;
use Lindenweg16\Modules\Betrieb\ScanResolver;

/**
 * Fächer lesen, Rollen zuordnen und lösen.
 */
class AmsMapping {

	/**
	 * Fächer aus der AMS-Meldung der Bridge als flache Liste.
	 *
	 * Fach-Nummer wie in der Firmware: Einheit × 4 + Fach.
	 *
	 * @param array $units Einheiten (ams_json).
	 * @return array Liste von {tray, label, material, color, remain}.
	 */
	public static function slots( array $units ) {
		$out = array();

		foreach ( $units as $unit ) {
			if ( ! is_array( $unit ) ) {
				continue;
			}

			$unit_id = isset( $unit['id'] ) ? (int) $unit['id'] : 0;

			foreach ( (array) ( $unit['trays'] ?? array() ) as $slot ) {
				if ( ! is_array( $slot ) ) {
					continue;
				}

				$slot_id = isset( $slot['id'] ) ? (int) $slot['id'] : 0;
				$hex     = isset( $slot['color'] ) ? preg_replace( '/[^0-9A-Fa-f]/', '', (string) $slot['color'] ) : '';
				$remain  = isset( $slot['remain'] ) && is_numeric( $slot['remain'] ) && (int) $slot['remain'] >= 0 ? (int) $slot['remain'] : null;

				$out[] = array(
					'tray'     => $unit_id * 4 + $slot_id,
					'label'    => self::tray_label( $unit_id * 4 + $slot_id ),
					'material' => isset( $slot['type'] ) ? trim( (string) $slot['type'] ) : '',
					'color'    => '' !== $hex ? strtolower( substr( str_pad( $hex, 6, '0' ), 0, 6 ) ) : '',
					'remain'   => $remain,
				);
			}
		}

		return $out;
	}

	/**
	 * Name eines Fachs aus der Fach-Nummer.
	 *
	 * @param int $tray Einheit × 4 + Fach.
	 * @return string
	 */
	public static function tray_label( $tray ) {
		return sprintf( 'AMS %d Fach %d', intdiv( (int) $tray, 4 ) + 1, (int) $tray % 4 + 1 );
	}

	/**
	 * Passt das Material der Rolle zum Material im Fach? Nur ein Hinweis, keine Sperre.
	 *
	 * Gleich, oder eines beginnt mit dem anderen („PETG“ und „PETG HF“). Fehlt eine Angabe, gibt es keinen Hinweis.
	 *
	 * @param string $slot_material Material laut AMS.
	 * @param string $roll_material Material der Rolle.
	 * @return string Hinweistext oder leer.
	 */
	public static function material_hint( $slot_material, $roll_material ) {
		$a = preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $slot_material ) );
		$b = preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $roll_material ) );

		if ( '' === $a || '' === $b || 0 === strpos( $a, $b ) || 0 === strpos( $b, $a ) ) {
			return '';
		}

		/* translators: 1: Material im Fach, 2: Material der Rolle. */
		return sprintf( __( 'Im Fach steht %1$s, die Rolle ist %2$s.', 'lindenweg16' ), trim( (string) $slot_material ), trim( (string) $roll_material ) );
	}

	/**
	 * Übersicht: je Drucker die Fächer mit zugeordneter Rolle, dazu alle offenen Rollen zur Auswahl.
	 *
	 * @return array {printers, rolls}
	 */
	public static function overview() {
		$alloc  = array();
		$rolls  = array();
		$by_tray = array();

		foreach ( FilamentRolls::open_rolls() as $row ) {
			$lot = (int) $row['lot_id'];

			if ( ! isset( $alloc[ $lot ] ) ) {
				$alloc[ $lot ] = FilamentRolls::allocation( $lot );
			}

			$d       = FilamentRolls::describe( $row, $alloc[ $lot ] );
			$rolls[] = array(
				'id'          => $d['id'],
				'code'        => $d['code'],
				'material'    => $d['material'],
				'color_label' => $d['color_label'],
				'remaining_g' => $d['remaining_g'],
				'percent'     => $d['percent'],
				'status'      => $d['status'],
				'ams_printer' => $d['ams_printer'],
				'ams_tray_id' => $d['ams_tray_id'],
			);

			if ( '' !== $d['ams_printer'] && null !== $d['ams_tray_id'] ) {
				$by_tray[ $d['ams_printer'] . '|' . $d['ams_tray_id'] ] = $d;
			}
		}

		$printers = array();

		foreach ( BambuPrinterRepository::all() as $printer ) {
			$slots = array();

			foreach ( self::slots( BambuPrinterRepository::ams_units( $printer ) ) as $slot ) {
				$key  = $printer->printer_id . '|' . $slot['tray'];
				$roll = isset( $by_tray[ $key ] ) ? $by_tray[ $key ] : null;

				$slot['roll'] = $roll ? array(
					'id'          => $roll['id'],
					'code'        => $roll['code'],
					'material'    => $roll['material'],
					'color_label' => $roll['color_label'],
					'remaining_g' => $roll['remaining_g'],
					'percent'     => $roll['percent'],
					'ams'         => $roll['ams'],
				) : null;
				$slot['hint'] = $roll ? self::material_hint( $slot['material'], $roll['material'] ) : '';
				$slots[]      = $slot;
			}

			$printers[] = array(
				'printer_id' => (string) $printer->printer_id,
				'name'       => (string) $printer->name,
				'slots'      => $slots,
			);
		}

		return array(
			'printers' => $printers,
			'rolls'    => $rolls,
		);
	}

	/**
	 * Rolle einem Fach zuordnen oder das Fach leeren.
	 *
	 * @param string $printer_id Drucker (printer_id).
	 * @param int    $tray       Fach (Einheit × 4 + Fach).
	 * @param int    $roll_id    Rolle; 0 löst die Rolle, die im Fach steckt.
	 * @return array {ok, message}
	 */
	public static function assign( $printer_id, $tray, $roll_id ) {
		$printer = BambuPrinterRepository::find_by_printer_id( (string) $printer_id );

		if ( ! $printer ) {
			return array( 'ok' => false, 'message' => __( 'Diesen Drucker gibt es nicht.', 'lindenweg16' ) );
		}

		$known = false;

		foreach ( self::slots( BambuPrinterRepository::ams_units( $printer ) ) as $slot ) {
			if ( (int) $slot['tray'] === (int) $tray ) {
				$known = true;
			}
		}

		if ( ! $known ) {
			return array( 'ok' => false, 'message' => __( 'Dieses Fach meldet der Drucker nicht.', 'lindenweg16' ) );
		}

		if ( (int) $roll_id <= 0 ) {
			$current = FilamentRolls::find_in_tray( (string) $printer_id, (int) $tray );

			if ( $current ) {
				FilamentRolls::release_tray( (int) $current['id'] );
				BetriebAudit::record( 'update', 'filament_rolls', (int) $current['id'], $current, FilamentRolls::find( (int) $current['id'] ), 'AMS-Fach gelöst' );
				Log::normal( 'filament', 'Rolle ' . $current['roll_code'] . ' aus ' . self::tray_label( $tray ) . ' gelöst' );
			}

			return array( 'ok' => true, 'message' => __( 'Fach ist ohne Rolle.', 'lindenweg16' ) );
		}

		$roll = FilamentRolls::find( (int) $roll_id );

		if ( ! $roll ) {
			return array( 'ok' => false, 'message' => __( 'Diese Rolle gibt es nicht.', 'lindenweg16' ) );
		}

		if ( 'leer' === $roll['status'] ) {
			return array( 'ok' => false, 'message' => __( 'Diese Rolle ist leer gemeldet.', 'lindenweg16' ) );
		}

		FilamentRolls::assign_tray( (int) $roll['id'], (string) $printer_id, (int) $tray );
		BetriebAudit::record( 'update', 'filament_rolls', (int) $roll['id'], $roll, FilamentRolls::find( (int) $roll['id'] ), 'AMS-Fach zugeordnet' );
		Log::normal( 'filament', 'Rolle ' . $roll['roll_code'] . ' zugeordnet: ' . self::tray_label( $tray ) . ' (' . $printer->name . ')' );

		/* translators: 1: Rollencode, 2: Fach-Name, z. B. „AMS 1 Fach 2“. */
		return array( 'ok' => true, 'message' => sprintf( __( 'Rolle %1$s steckt jetzt in %2$s.', 'lindenweg16' ), $roll['roll_code'], self::tray_label( $tray ) ) );
	}

	/**
	 * Gescannte Spule öffnen und einem AMS-Fach zuordnen.
	 *
	 * Der Code ist der Inhalt des Spulen-Etiketts (mit oder ohne Präfix LW16R:).
	 * Eine neue Spule gilt danach als geöffnet („in Benutzung“), das Öffnungsdatum
	 * bleibt bei späteren Scans erhalten.
	 *
	 * @param string $code       Etikett-Code der Spule.
	 * @param string $printer_id Drucker (printer_id).
	 * @param int    $tray       Fach (Einheit × 4 + Fach).
	 * @return array {ok, message}
	 */
	public static function insert( $code, $printer_id, $tray ) {
		$code  = ScanResolver::clean( $code );
		$split = ScanResolver::split( $code );
		$roll  = FilamentRolls::find_by_code( 'roll' === $split['kind'] ? $split['value'] : $code );

		if ( ! $roll ) {
			return array( 'ok' => false, 'message' => __( 'Diese Spule kennt das ERP nicht.', 'lindenweg16' ) );
		}

		$res = self::assign( $printer_id, $tray, (int) $roll['id'] );

		if ( ! $res['ok'] ) {
			return $res;
		}

		$open = FilamentRolls::start_use( (int) $roll['id'] );

		if ( ! $open['ok'] ) {
			return $open;
		}

		/* translators: 1: Rollencode, 2: Fach-Name, z. B. „AMS 1 Fach 2“. */
		return array( 'ok' => true, 'message' => sprintf( __( 'Spule %1$s ist geöffnet und steckt in %2$s.', 'lindenweg16' ), $roll['roll_code'], self::tray_label( $tray ) ) );
	}
}
