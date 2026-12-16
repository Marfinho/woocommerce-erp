<?php
/**
 * Gemeinsame Übergänge für Versand und Klärfälle.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

class ProcessState {

	public const CAN_SHIP = 'send';
	public const CAN_PACK = 'pack';
	public const CAN_PICK = 'pick';

	public static function shipping( $status, $picked_status, $packed ) {
		if ( 'completed' === $status ) {
			return 'done';
		}
		if ( $status === $picked_status ) {
			return $packed ? self::CAN_SHIP : self::CAN_PACK;
		}
		return in_array( $status, array( 'processing', 'on-hold' ), true ) ? self::CAN_PICK : 'blocked';
	}

	public static function case_next( $status, $action ) {
		$transitions = array(
			'offen'        => array( 'claim' => 'in_arbeit', 'resolve' => 'erledigt' ),
			'in_arbeit'    => array( 'claim' => 'in_arbeit', 'resolve' => 'erledigt' ),
			'erledigt'     => array( 'reopen' => 'offen' ),
		);
		return $transitions[ $status ][ $action ] ?? null;
	}
}
