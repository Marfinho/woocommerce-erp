<?php
/**
 * Überweisungen aus dem ERP (über FinTS, freigegeben in der Bank-App).
 *
 * Quellen: frei, aus einem Beleg, Erstattung an einen Kunden (Shop-Bestellung)
 * oder Auszahlung an einen Affiliate. Eine Überweisung ist zuerst ein Entwurf.
 * Gesendet wird sie über Fints::start( $pin, $id ).
 *
 * Zustände:
 * - entwurf: angelegt, noch nicht an die Bank gegeben.
 * - wird_gesendet / pruefung: bei der Bank, Freigabe oder Empfängerprüfung offen.
 * - gesendet: Bank hat angenommen. Danach läuft die Folge (Affiliate-Auszahlung
 *   festhalten, Notiz an der Bestellung).
 * - fehler: Bank hat abgelehnt, es ist kein Geld geflossen. Erneut sendbar.
 * - unklar: Verbindung brach ab, nachdem die Bank die Überweisung haben konnte.
 *   Nicht erneut sendbar, bis jemand in der App nachgesehen hat.
 * - geloescht: Entwurf verworfen.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;

/**
 * Überweisungen.
 */
class Transfers {

	/**
	 * Erlaubte Quellen.
	 */
	const SOURCES = array( 'frei', 'beleg', 'erstattung', 'affiliate' );

	/**
	 * Tabelle.
	 *
	 * @return string
	 */
	public static function table() {
		return Kit::table( 'bank_transfers' );
	}

	/**
	 * Eine Überweisung.
	 *
	 * @param int $id Kennung.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		return $row ? $row : null;
	}

	/**
	 * Letzte Überweisungen.
	 *
	 * @param int $limit Anzahl.
	 * @return array
	 */
	public static function recent( $limit = 30 ) {
		global $wpdb;

		// Ohne offenen Vorgang (abgelaufen nach 10 Minuten) bleibt nichts „bei der Bank“ hängen.
		if ( ! Fints::run() ) {
			$t = self::table();
			$wpdb->query( "UPDATE {$t} SET status = 'entwurf', note = '' WHERE status = 'pruefung'" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'unklar', note = %s WHERE status = 'wird_gesendet'", __( 'Freigabe nicht zu Ende verfolgt. Prüfe in der App, ob die Überweisung ausgeführt wurde.', 'lindenweg16' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status <> 'geloescht' ORDER BY id DESC LIMIT %d", (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Entwurf anlegen.
	 *
	 * @param array $in {source, source_id, payee_name, payee_iban, payee_bic, amount, purpose, account_iban}.
	 * @return array {ok, error, id}
	 */
	public static function create( array $in ) {
		global $wpdb;

		$source    = isset( $in['source'] ) && in_array( $in['source'], self::SOURCES, true ) ? $in['source'] : 'frei';
		$source_id = 'frei' === $source ? 0 : (int) ( isset( $in['source_id'] ) ? $in['source_id'] : 0 );
		$check     = SepaTransfer::validate( $in );

		if ( ! $check['ok'] ) {
			return array( 'ok' => false, 'error' => $check['error'], 'id' => 0 );
		}
		if ( 'frei' !== $source && ! $source_id ) {
			return array( 'ok' => false, 'error' => __( 'Bitte wählen, wozu die Überweisung gehört.', 'lindenweg16' ), 'id' => 0 );
		}

		if ( 'affiliate' === $source ) {
			$guthaben = self::affiliate_balance( $source_id );
			if ( null === $guthaben ) {
				return array( 'ok' => false, 'error' => __( 'Diesen Affiliate gibt es nicht (mehr).', 'lindenweg16' ), 'id' => 0 );
			}
			$rule = \Lindenweg16\Modules\Affiliate\Rules::check_payout( $check['data']['amount'], $guthaben );
			if ( $rule['errors'] ) {
				return array( 'ok' => false, 'error' => implode( ' ', $rule['errors'] ), 'id' => 0 );
			}
		}

		$wpdb->insert(
			self::table(),
			array_merge(
				$check['data'],
				array(
					'status'       => 'entwurf',
					'source'       => $source,
					'source_id'    => $source_id,
					'account_iban' => SepaTransfer::clean_iban( isset( $in['account_iban'] ) ? $in['account_iban'] : '' ),
					'created_by'   => get_current_user_id(),
					'created_at'   => current_time( 'mysql', true ),
				)
			)
		);
		$id = (int) $wpdb->insert_id;

		if ( ! $id ) {
			return array( 'ok' => false, 'error' => __( 'Die Überweisung ließ sich nicht speichern. Ist das Plugin-Update vollständig gelaufen (Datenbank)?', 'lindenweg16' ), 'id' => 0 );
		}

		// Eigene Referenz: taucht im Kontoauszug wieder auf.
		$wpdb->update( self::table(), array( 'end_to_end' => 'LW16-UEB-' . $id ), array( 'id' => $id ) );
		AuditLog::record( 'erp_ueberweisung_entwurf', 'bank_transfer', $id, array( 'quelle' => $source, 'betrag' => $check['data']['amount'] ) );

		return array( 'ok' => true, 'error' => '', 'id' => $id );
	}

	/**
	 * Entwurf verwerfen.
	 *
	 * @param int $id Kennung.
	 * @return bool
	 */
	public static function discard( $id ) {
		global $wpdb;

		$t = self::get( $id );
		if ( ! $t || ! in_array( $t['status'], array( 'entwurf', 'fehler' ), true ) ) {
			return false;
		}
		$wpdb->update( self::table(), array( 'status' => 'geloescht' ), array( 'id' => (int) $id ) );
		AuditLog::record( 'erp_ueberweisung_verworfen', 'bank_transfer', (int) $id );

		return true;
	}

	/**
	 * „Unklar“ klären: nach einem Blick in die App.
	 *
	 * @param int  $id   Kennung.
	 * @param bool $sent In der App zu sehen?
	 * @return bool
	 */
	public static function resolve( $id, $sent ) {
		$t = self::get( $id );
		if ( ! $t || 'unklar' !== $t['status'] ) {
			return false;
		}
		self::mark( $id, $sent ? 'gesendet' : 'fehler', $sent ? __( 'Laut App ausgeführt.', 'lindenweg16' ) : __( 'Laut App nicht ausgeführt.', 'lindenweg16' ) );

		return true;
	}

	/**
	 * Zustand setzen. Beim Wechsel auf „gesendet“ läuft die Folge genau einmal.
	 *
	 * @param int    $id           Kennung.
	 * @param string $status       Zustand.
	 * @param string $note         Hinweis.
	 * @param string $vop          Ergebnis der Empfängerprüfung.
	 * @param string $account_iban Eigenes Konto.
	 */
	public static function mark( $id, $status, $note, $vop = '', $account_iban = '' ) {
		global $wpdb;

		if ( ! $id ) {
			return;
		}
		$before = self::get( $id );
		if ( ! $before ) {
			return;
		}

		$change = array(
			'status' => $status,
			'note'   => Kit::cut( (string) $note, 250 ),
		);
		if ( '' !== $vop ) {
			$change['vop_result'] = substr( $vop, 0, 30 );
		}
		if ( '' !== $account_iban ) {
			$change['account_iban'] = $account_iban;
		}
		if ( 'gesendet' === $status ) {
			$change['sent_at'] = current_time( 'mysql', true );
			$change['sent_by'] = get_current_user_id();
		}
		$wpdb->update( self::table(), $change, array( 'id' => (int) $id ) );

		if ( 'gesendet' === $status && 'gesendet' !== $before['status'] ) {
			AuditLog::record( 'erp_ueberweisung_gesendet', 'bank_transfer', (int) $id, array( 'betrag' => (float) $before['amount'], 'quelle' => $before['source'], 'pruefung' => $before['vop_result'] ) );
			self::after_sent( self::get( $id ) );
		}
	}

	/**
	 * Folge einer gesendeten Überweisung.
	 *
	 * @param array $t Überweisung.
	 */
	protected static function after_sent( array $t ) {
		global $wpdb;

		if ( (int) $t['followed_up'] ) {
			return;
		}
		$wpdb->update( self::table(), array( 'followed_up' => 1 ), array( 'id' => (int) $t['id'] ) );

		$date = current_time( 'Y-m-d' );

		if ( 'affiliate' === $t['source'] && class_exists( '\Lindenweg16\Modules\Affiliate\Partners' ) ) {
			$p = \Lindenweg16\Modules\Affiliate\Partners::get( (int) $t['source_id'] );
			if ( $p ) {
				$booking = '\Lindenweg16\Modules\Affiliate\Booking';
				$beleg   = $booking::enabled() ? $booking::book( $p, (float) $t['amount'], $date ) : 0;
				/* translators: %s: Referenz. */
				\Lindenweg16\Modules\Affiliate\Partners::add_payout( (int) $p['id'], (float) $t['amount'], $date, sprintf( __( 'Per FinTS überwiesen (%s)', 'lindenweg16' ), $t['end_to_end'] ), $beleg );
				\Lindenweg16\Modules\Affiliate\Partners::close_requests( (int) $p['id'], 'erledigt' );
				AuditLog::record( 'affiliate_auszahlung', 'affiliate', (int) $p['id'], array( 'betrag' => (float) $t['amount'], 'datum' => $date, 'beleg' => $beleg, 'ueberweisung' => (int) $t['id'] ) );
			}
		}

		if ( 'erstattung' === $t['source'] && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( (int) $t['source_id'] );
			if ( $order ) {
				/* translators: 1: Betrag, 2: IBAN-Ende, 3: Referenz. */
				$order->add_order_note( sprintf( __( 'Erstattung %1$s € per Überweisung gesendet (IBAN …%2$s, Referenz %3$s).', 'lindenweg16' ), number_format( (float) $t['amount'], 2, ',', '.' ), substr( $t['payee_iban'], -4 ), $t['end_to_end'] ) );
			}
		}
	}

	/**
	 * Auszahlbares Guthaben eines Affiliates.
	 *
	 * @param int $id Partner.
	 * @return float|null Null, wenn es ihn nicht gibt.
	 */
	public static function affiliate_balance( $id ) {
		if ( ! class_exists( '\Lindenweg16\Modules\Affiliate\Partners' ) ) {
			return null;
		}
		$all = \Lindenweg16\Modules\Affiliate\Partners::all();
		if ( ! isset( $all[ (int) $id ] ) ) {
			return null;
		}
		$fig = \Lindenweg16\Erp\Pages\Affiliates::figures( array( (int) $id => $all[ (int) $id ] ), 0 );

		return isset( $fig[ (int) $id ]['guthaben'] ) ? (float) $fig[ (int) $id ]['guthaben'] : 0.0;
	}

	/**
	 * Bekannte IBAN zu einem Namen: letzte Überweisung oder letzter Umsatz mit diesem Namen.
	 *
	 * @param string $name Name.
	 * @return array {iban, bic}
	 */
	public static function known_iban( $name ) {
		global $wpdb;

		$name = trim( (string) $name );
		if ( '' === $name ) {
			return array( 'iban' => '', 'bic' => '' );
		}

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT payee_iban AS iban, payee_bic AS bic FROM ' . self::table() . " WHERE payee_name = %s AND status = 'gesendet' ORDER BY id DESC LIMIT 1", SepaTransfer::sepa_text( $name, 70 ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT counterparty_iban AS iban, \'\' AS bic FROM ' . Kit::table( 'bank_transactions' ) . " WHERE counterparty = %s AND counterparty_iban <> '' ORDER BY booking_date DESC LIMIT 1", $name ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		return $row && SepaTransfer::valid_iban( $row['iban'] ) ? array( 'iban' => (string) $row['iban'], 'bic' => (string) $row['bic'] ) : array( 'iban' => '', 'bic' => '' );
	}

	/**
	 * Vorlage für eine Überweisung aus einer Quelle.
	 *
	 * @param string $source Quelle.
	 * @param string $ref    Kennung (bei Erstattung auch die Bestellnummer).
	 * @return array {ok, error, data}
	 */
	public static function template( $source, $ref ) {
		global $wpdb;

		$out = array( 'source' => $source, 'source_id' => 0, 'payee_name' => '', 'payee_iban' => '', 'payee_bic' => '', 'amount' => 0, 'purpose' => '' );
		$err = function ( $msg ) {
			return array( 'ok' => false, 'error' => $msg, 'data' => array() );
		};

		if ( 'beleg' === $source ) {
			$b = $wpdb->get_row( $wpdb->prepare( 'SELECT id, belegnummer, betrag, haendler FROM ' . $wpdb->prefix . 'lw16_belege WHERE id = %d AND storniert = 0', (int) $ref ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! $b ) {
				return $err( __( 'Diesen Beleg gibt es nicht oder er ist storniert.', 'lindenweg16' ) );
			}
			$out['source_id']  = (int) $b['id'];
			$out['payee_name'] = (string) $b['haendler'];
			$out['amount']     = abs( round( (float) $b['betrag'], 2 ) );
			/* translators: %s: Belegnummer. */
			$out['purpose'] = sprintf( __( 'Rechnung %s', 'lindenweg16' ), $b['belegnummer'] ? $b['belegnummer'] : '#' . (int) $b['id'] );
		} elseif ( 'erstattung' === $source ) {
			if ( ! function_exists( 'wc_get_order' ) ) {
				return $err( __( 'WooCommerce ist nicht aktiv.', 'lindenweg16' ) );
			}
			// Zuerst die Bestellnummer (eigene Nummernkreise), dann die Kennung – und nur, wenn die Nummer passt.
			$order = null;
			if ( function_exists( 'wc_get_orders' ) ) {
				$found = wc_get_orders( array( 'limit' => 1, 'return' => 'objects', 'meta_key' => '_order_number', 'meta_value' => (string) $ref ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				$order = $found ? $found[0] : null;
			}
			if ( ! $order ) {
				$order = wc_get_order( (int) $ref );
			}
			if ( $order && (string) $order->get_order_number() !== trim( (string) $ref ) ) {
				$order = null;
			}
			if ( ! $order ) {
				return $err( __( 'Diese Bestellung gibt es nicht.', 'lindenweg16' ) );
			}
			$refunded          = (float) $order->get_total_refunded();
			$out['source_id']  = (int) $order->get_id();
			$out['payee_name'] = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
			$out['amount']     = round( $refunded > 0 ? $refunded : (float) $order->get_total(), 2 );
			/* translators: %s: Bestellnummer. */
			$out['purpose'] = sprintf( __( 'Erstattung Bestellung %s', 'lindenweg16' ), $order->get_order_number() );
		} elseif ( 'affiliate' === $source ) {
			if ( ! class_exists( '\Lindenweg16\Modules\Affiliate\Partners' ) ) {
				return $err( __( 'Das Affiliate-Modul ist nicht aktiv.', 'lindenweg16' ) );
			}
			$p = \Lindenweg16\Modules\Affiliate\Partners::get( (int) $ref );
			if ( ! $p ) {
				return $err( __( 'Diesen Affiliate gibt es nicht (mehr).', 'lindenweg16' ) );
			}
			$req               = \Lindenweg16\Modules\Affiliate\Partners::open_request( (int) $p['id'] );
			$out['source_id']  = (int) $p['id'];
			$out['payee_name'] = (string) $p['name'];
			$out['amount']     = round( $req ? (float) $req['betrag'] : (float) self::affiliate_balance( (int) $p['id'] ), 2 );
			/* translators: %s: Code. */
			$out['purpose'] = sprintf( __( 'Provision %s', 'lindenweg16' ), $p['code'] );
			if ( $req && preg_match( '/\b([A-Z]{2}\d{2}(?:\s?[A-Z0-9]){11,30})\b/i', (string) $req['ziel'], $m ) && SepaTransfer::valid_iban( $m[1] ) ) {
				$out['payee_iban'] = SepaTransfer::clean_iban( $m[1] );
			}
		} else {
			return $err( __( 'Unbekannte Quelle.', 'lindenweg16' ) );
		}

		if ( '' === $out['payee_iban'] ) {
			$known             = self::known_iban( $out['payee_name'] );
			$out['payee_iban'] = $known['iban'];
			$out['payee_bic']  = $known['bic'];
		}

		return array( 'ok' => true, 'error' => '', 'data' => $out );
	}

	/**
	 * Für die Oberfläche.
	 *
	 * @param array $t Zeile.
	 * @return array
	 */
	public static function out( array $t ) {
		return array(
			'id'         => (int) $t['id'],
			'status'     => (string) $t['status'],
			'source'     => (string) $t['source'],
			'source_id'  => (int) $t['source_id'],
			'payee_name' => (string) $t['payee_name'],
			'payee_iban' => (string) $t['payee_iban'],
			'amount'     => (float) $t['amount'],
			'purpose'    => (string) $t['purpose'],
			'reference'  => (string) $t['end_to_end'],
			'note'       => (string) $t['note'],
			'vop'        => (string) $t['vop_result'],
			'created_at' => $t['created_at'] ? strtotime( $t['created_at'] . ' UTC' ) : 0,
			'sent_at'    => $t['sent_at'] ? strtotime( $t['sent_at'] . ' UTC' ) : 0,
		);
	}
}
