<?php
/**
 * Versandbestätigung mit Sendungsnummer an den Kunden.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Dhl;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\MailTemplate;
use Lindenweg16\Core\Settings;
use Lindenweg16\Modules\Production\DhlTracking;

/**
 * Schickt nach „Versendet“ genau eine Mail mit allen Sendungsnummern.
 *
 * Bisher erfuhr der Kunde die Nummer nur über das Kundenkonto oder die
 * Vorabmeldung der DHL. Die Mail kommt im Layout aller Shop-Mails
 * (MailTemplate, Vorlage „versandbestaetigung“, im Backend änderbar).
 *
 * Sie geht nur raus, wenn es mindestens eine Sendungsnummer gibt – ohne
 * Nummer sagt sie nichts, was der Kunde nicht schon weiß. Eine Marke an der
 * Bestellung verhindert eine zweite Mail, auch wenn „Versendet“ zweimal
 * ankommt (Stapel und Einzelknopf, zwei Geräte).
 */
class Versandmail {

	/**
	 * Marke an der Bestellung: Zeitpunkt der versandten Mail.
	 */
	const META = '_lw16_versandmail';

	/**
	 * Adresse der DHL-Sendungsverfolgung.
	 */
	const DHL_URL = 'https://www.dhl.de/de/privatkunden/pakete-empfangen/verfolgen.html';

	/**
	 * Ist die Versandmail eingeschaltet?
	 *
	 * @return bool
	 */
	public static function aktiv() {
		return 1 === (int) Settings::get( 'versandmail_aktiv', 1 );
	}

	/**
	 * Sendungsnummern bereinigen – reine Regel.
	 *
	 * Leere und doppelte Nummern fallen weg, die Reihenfolge bleibt
	 * (Hauptsendung zuerst).
	 *
	 * @param array $nummern Rohwerte.
	 * @return string[]
	 */
	public static function nummern( array $nummern ) {
		$out = array();

		foreach ( $nummern as $nr ) {
			$nr = preg_replace( '/\s+/', '', (string) $nr );

			if ( '' !== $nr && ! in_array( $nr, $out, true ) ) {
				$out[] = $nr;
			}
		}

		return $out;
	}

	/**
	 * Link zur Sendungsverfolgung – reine Regel.
	 *
	 * @param string $nummer Sendungsnummer.
	 * @return string
	 */
	public static function link( $nummer ) {
		return self::DHL_URL . '?piececode=' . rawurlencode( (string) $nummer );
	}

	/**
	 * Platzhalter der Vorlage – reine Regel.
	 *
	 * @param string   $vorname       Vorname des Kunden.
	 * @param string   $bestellnummer Bestellnummer.
	 * @param string[] $nummern       Bereinigte Sendungsnummern.
	 * @return array
	 */
	public static function platzhalter( $vorname, $bestellnummer, array $nummern ) {
		$zeilen = array();

		foreach ( $nummern as $nr ) {
			$zeilen[] = $nr . "\n" . self::link( $nr );
		}

		return array(
			'{vorname}'         => '' !== trim( (string) $vorname ) ? trim( (string) $vorname ) : __( 'liebe Kundin, lieber Kunde', 'lindenweg16' ),
			'{bestellnummer}'   => (string) $bestellnummer,
			'{sendungsnummern}' => implode( "\n\n", $zeilen ),
			'{pakete}'          => (string) count( $nummern ),
		);
	}

	/**
	 * Alle Sendungsnummern einer Bestellung.
	 *
	 * @param \WC_Order $order Bestellung.
	 * @return string[]
	 */
	public static function fuer_bestellung( $order ) {
		global $wpdb;

		$id    = (int) $order->get_id();
		$liste = array();
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT tracking_nummer FROM ' . DhlTracking::table() . ' WHERE order_id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$liste[] = $row ? (string) $row->tracking_nummer : (string) DhlTracking::extract_tracking_number( $order );
		$liste   = array_merge( $liste, (array) $order->get_meta( DhlShipping::META_MORE ) );

		foreach ( DhlLabelRepository::all_for_order( $id ) as $label ) {
			$liste[] = (string) $label->shipment_no;
		}

		return self::nummern( $liste );
	}

	/**
	 * Nach „Versendet“: Mail schicken, wenn eingeschaltet und noch nicht geschehen.
	 *
	 * Fehler werden nie weitergereicht – die Mail darf den Versand nicht
	 * scheitern lassen.
	 *
	 * @param \WC_Order $order Bestellung.
	 * @return string gesendet, aus, schon, keine_nummer, keine_adresse oder fehler.
	 */
	public static function nach_versand( $order ) {
		try {
			if ( ! self::aktiv() ) {
				return 'aus';
			}

			if ( $order->get_meta( self::META ) ) {
				return 'schon';
			}

			$an = (string) $order->get_billing_email();

			if ( ! is_email( $an ) ) {
				return 'keine_adresse';
			}

			$nummern = self::fuer_bestellung( $order );

			if ( ! $nummern ) {
				return 'keine_nummer';
			}

			$ok = MailTemplate::send( $an, 'versandbestaetigung', self::platzhalter( $order->get_billing_first_name(), $order->get_order_number(), $nummern ) );

			if ( ! $ok ) {
				AuditLog::record( 'versandmail_fehler', 'order', (int) $order->get_id(), array() );

				return 'fehler';
			}

			$order->update_meta_data( self::META, current_time( 'mysql' ) );
			$order->save();
			$order->add_order_note(
				/* translators: %s: Sendungsnummern. */
				sprintf( __( 'Versandbestätigung mit Sendungsnummer %s an den Kunden geschickt.', 'lindenweg16' ), implode( ', ', $nummern ) )
			);
			AuditLog::record( 'versandmail_gesendet', 'order', (int) $order->get_id(), array( 'sendungen' => $nummern ) );

			return 'gesendet';
		} catch ( \Throwable $e ) {
			AuditLog::record( 'versandmail_fehler', 'order', (int) $order->get_id(), array( 'fehler' => $e->getMessage() ) );

			return 'fehler';
		}
	}
}
