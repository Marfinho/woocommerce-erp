<?php
/**
 * SEPA-Überweisung: Prüfen der Eingaben und Erzeugen der pain.001-Nachricht.
 *
 * Reine Regeln ohne Datenbank (getestet in tests/ErpSepaTransferTest.php).
 * Gesendet wird über FinTS (Fints::start mit einer Überweisung), freigegeben
 * in der Bank-App.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * SEPA-Überweisung.
 */
class SepaTransfer {

	/**
	 * Höchstbetrag je Überweisung im ERP (Schutz vor Tippfehlern).
	 */
	const MAX_AMOUNT = 50000.00;

	/**
	 * Namensräume pain.001, neueste zuerst.
	 */
	const SCHEMAS = array(
		'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09',
		'urn:iso:std:iso:20022:tech:xsd:pain.001.001.03',
	);

	/**
	 * IBAN säubern: Leerzeichen raus, Großbuchstaben.
	 *
	 * @param string $iban IBAN.
	 * @return string
	 */
	public static function clean_iban( $iban ) {
		return strtoupper( preg_replace( '/[\s\-]+/', '', (string) $iban ) );
	}

	/**
	 * IBAN gültig (Aufbau und Prüfziffer nach ISO 13616, Modulo 97)?
	 *
	 * @param string $iban IBAN.
	 * @return bool
	 */
	public static function valid_iban( $iban ) {
		$iban = self::clean_iban( $iban );

		if ( ! preg_match( '/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban ) ) {
			return false;
		}
		if ( 'DE' === substr( $iban, 0, 2 ) && 22 !== strlen( $iban ) ) {
			return false;
		}

		$moved = substr( $iban, 4 ) . substr( $iban, 0, 4 );
		$num   = '';
		foreach ( str_split( $moved ) as $ch ) {
			$num .= ctype_alpha( $ch ) ? (string) ( ord( $ch ) - 55 ) : $ch;
		}

		$rest = 0;
		foreach ( str_split( $num, 7 ) as $part ) {
			$rest = (int) ( ( $rest . $part ) % 97 );
		}

		return 1 === $rest;
	}

	/**
	 * BIC gültig (leer ist erlaubt: im SEPA-Raum genügt die IBAN)?
	 *
	 * @param string $bic BIC.
	 * @return bool
	 */
	public static function valid_bic( $bic ) {
		$bic = strtoupper( trim( (string) $bic ) );

		return '' === $bic || (bool) preg_match( '/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic );
	}

	/**
	 * Text auf den SEPA-Zeichensatz bringen (Umlaute umschreiben, Rest weg).
	 *
	 * @param string $text Text.
	 * @param int    $max  Höchstlänge.
	 * @return string
	 */
	public static function sepa_text( $text, $max ) {
		$text = strtr(
			(string) $text,
			array(
				'ä' => 'ae',
				'ö' => 'oe',
				'ü' => 'ue',
				'Ä' => 'Ae',
				'Ö' => 'Oe',
				'Ü' => 'Ue',
				'ß' => 'ss',
				'&' => '+',
				'€' => 'EUR',
			)
		);
		$text = preg_replace( '/[^A-Za-z0-9\/\-?:().,\'+ ]/', ' ', $text );
		$text = trim( preg_replace( '/\s+/', ' ', $text ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * Betrag aus der Eingabe („1.234,56“, „1234.56“) → float, 0 bei Unsinn.
	 *
	 * @param mixed $raw Eingabe.
	 * @return float
	 */
	public static function parse_amount( $raw ) {
		if ( is_int( $raw ) || is_float( $raw ) ) {
			return round( (float) $raw, 2 );
		}
		$s = trim( str_replace( array( ' ', '€' ), '', (string) $raw ) );
		if ( preg_match( '/^\d{1,3}(\.\d{3})*(,\d{1,2})?$/', $s ) || preg_match( '/^\d+(,\d{1,2})?$/', $s ) ) {
			$s = str_replace( array( '.', ',' ), array( '', '.' ), $s );
		} elseif ( ! preg_match( '/^\d+(\.\d{1,2})?$/', $s ) ) {
			return 0.0;
		}

		return round( (float) $s, 2 );
	}

	/**
	 * Eingaben prüfen und säubern.
	 *
	 * @param array $in {payee_name, payee_iban, payee_bic, amount, purpose}.
	 * @return array {ok, error, data}
	 */
	public static function validate( array $in ) {
		$name    = self::sepa_text( isset( $in['payee_name'] ) ? $in['payee_name'] : '', 70 );
		$iban    = self::clean_iban( isset( $in['payee_iban'] ) ? $in['payee_iban'] : '' );
		$bic     = strtoupper( trim( (string) ( isset( $in['payee_bic'] ) ? $in['payee_bic'] : '' ) ) );
		$amount  = self::parse_amount( isset( $in['amount'] ) ? $in['amount'] : 0 );
		$purpose = self::sepa_text( isset( $in['purpose'] ) ? $in['purpose'] : '', 140 );
		$fail    = function ( $msg ) {
			return array( 'ok' => false, 'error' => $msg, 'data' => array() );
		};

		if ( '' === $name ) {
			return $fail( __( 'Bitte den Namen des Empfängers eintragen, genau wie auf seinem Konto.', 'lindenweg16' ) );
		}
		if ( ! self::valid_iban( $iban ) ) {
			return $fail( __( 'Die IBAN stimmt nicht. Bitte Ziffer für Ziffer prüfen.', 'lindenweg16' ) );
		}
		if ( ! self::valid_bic( $bic ) ) {
			return $fail( __( 'Die BIC hat 8 oder 11 Zeichen. Leer lassen geht auch.', 'lindenweg16' ) );
		}
		if ( $amount < 0.01 ) {
			return $fail( __( 'Bitte einen Betrag über 0 eintragen.', 'lindenweg16' ) );
		}
		if ( $amount > self::MAX_AMOUNT ) {
			/* translators: %s: Höchstbetrag. */
			return $fail( sprintf( __( 'Mehr als %s € überweist das ERP nicht. Größere Beträge bitte in der App.', 'lindenweg16' ), number_format( self::MAX_AMOUNT, 0, ',', '.' ) ) );
		}
		if ( '' === $purpose ) {
			return $fail( __( 'Bitte einen Verwendungszweck eintragen, z. B. die Rechnungsnummer.', 'lindenweg16' ) );
		}

		return array(
			'ok'    => true,
			'error' => '',
			'data'  => array(
				'payee_name' => $name,
				'payee_iban' => $iban,
				'payee_bic'  => $bic,
				'amount'     => $amount,
				'purpose'    => $purpose,
			),
		);
	}

	/**
	 * Namensraum wählen, den die Bank kann (HISPAS). Bank-Angaben haben teils „_GBIC_X“ angehängt.
	 *
	 * @param string[] $supported Angaben der Bank.
	 * @return string Leer, wenn keiner passt.
	 */
	public static function pick_schema( array $supported ) {
		foreach ( self::SCHEMAS as $schema ) {
			$short = substr( $schema, strrpos( $schema, ':' ) + 1 );
			foreach ( $supported as $s ) {
				if ( false !== strpos( (string) $s, $short ) ) {
					return $schema;
				}
			}
		}

		return '';
	}

	/**
	 * pain.001-Nachricht für eine einzelne Überweisung (sofort ausführen).
	 *
	 * @param string $schema   Namensraum aus self::SCHEMAS.
	 * @param array  $debtor   {name, iban, bic}.
	 * @param array  $transfer {payee_name, payee_iban, payee_bic, amount, purpose, end_to_end}.
	 * @param string $msg_id   Nachrichtenkennung (höchstens 35 Zeichen).
	 * @param string $now      Zeitpunkt 'Y-m-d\TH:i:s'.
	 * @return string XML.
	 */
	public static function pain_xml( $schema, array $debtor, array $transfer, $msg_id, $now ) {
		$v09    = false !== strpos( $schema, 'pain.001.001.09' );
		$amount = number_format( (float) $transfer['amount'], 2, '.', '' );
		$e      = function ( $s ) {
			return htmlspecialchars( (string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		};
		$bic_tag  = $v09 ? 'BICFI' : 'BIC';
		$dbtr_agt = '' !== (string) $debtor['bic']
			? '<FinInstnId><' . $bic_tag . '>' . $e( $debtor['bic'] ) . '</' . $bic_tag . '></FinInstnId>'
			: '<FinInstnId><Othr><Id>NOTPROVIDED</Id></Othr></FinInstnId>';
		$cdtr_agt = '' !== (string) $transfer['payee_bic']
			? '<CdtrAgt><FinInstnId><' . $bic_tag . '>' . $e( $transfer['payee_bic'] ) . '</' . $bic_tag . '></FinInstnId></CdtrAgt>'
			: '';
		// 1999-01-01 heißt bei der Deutschen Kreditwirtschaft „sofort ausführen“.
		$date = $v09 ? '<ReqdExctnDt><Dt>1999-01-01</Dt></ReqdExctnDt>' : '<ReqdExctnDt>1999-01-01</ReqdExctnDt>';
		$e2e  = '' !== (string) $transfer['end_to_end'] ? $transfer['end_to_end'] : 'NOTPROVIDED';

		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<Document xmlns="' . $e( $schema ) . '" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
			. '<CstmrCdtTrfInitn>'
			. '<GrpHdr><MsgId>' . $e( $msg_id ) . '</MsgId><CreDtTm>' . $e( $now ) . '</CreDtTm><NbOfTxs>1</NbOfTxs><CtrlSum>' . $amount . '</CtrlSum><InitgPty><Nm>' . $e( $debtor['name'] ) . '</Nm></InitgPty></GrpHdr>'
			. '<PmtInf><PmtInfId>' . $e( $msg_id ) . '</PmtInfId><PmtMtd>TRF</PmtMtd><BtchBookg>false</BtchBookg><NbOfTxs>1</NbOfTxs><CtrlSum>' . $amount . '</CtrlSum>'
			. '<PmtTpInf><SvcLvl><Cd>SEPA</Cd></SvcLvl></PmtTpInf>'
			. $date
			. '<Dbtr><Nm>' . $e( $debtor['name'] ) . '</Nm></Dbtr>'
			. '<DbtrAcct><Id><IBAN>' . $e( $debtor['iban'] ) . '</IBAN></Id></DbtrAcct>'
			. '<DbtrAgt>' . $dbtr_agt . '</DbtrAgt>'
			. '<ChrgBr>SLEV</ChrgBr>'
			. '<CdtTrfTxInf><PmtId><EndToEndId>' . $e( $e2e ) . '</EndToEndId></PmtId>'
			. '<Amt><InstdAmt Ccy="EUR">' . $amount . '</InstdAmt></Amt>'
			. $cdtr_agt
			. '<Cdtr><Nm>' . $e( $transfer['payee_name'] ) . '</Nm></Cdtr>'
			. '<CdtrAcct><Id><IBAN>' . $e( $transfer['payee_iban'] ) . '</IBAN></Id></CdtrAcct>'
			. '<RmtInf><Ustrd>' . $e( $transfer['purpose'] ) . '</Ustrd></RmtInf>'
			. '</CdtTrfTxInf></PmtInf></CstmrCdtTrfInitn></Document>';
	}

	/**
	 * Ergebnis der Empfängerprüfung in Worten.
	 *
	 * @param string $result   Ergebnis (Fhp\Model\VopVerificationResult).
	 * @param string $differing Abweichender Name laut Bank.
	 * @param string $reason   Grund, wenn nicht anwendbar.
	 * @return array {text, level: ok|warn|bad}
	 */
	public static function vop_text( $result, $differing = '', $reason = '' ) {
		switch ( (string) $result ) {
			case 'CompletedFullMatch':
				return array( 'text' => __( 'Name und IBAN passen zusammen.', 'lindenweg16' ), 'level' => 'ok' );
			case 'CompletedCloseMatch':
				/* translators: %s: Name laut Bank. */
				return array( 'text' => '' !== $differing ? sprintf( __( 'Der Name passt nicht genau. Die Bank kennt das Konto als „%s“.', 'lindenweg16' ), $differing ) : __( 'Der Name passt nicht genau zur IBAN.', 'lindenweg16' ), 'level' => 'warn' );
			case 'CompletedNoMatch':
				return array( 'text' => __( 'Der Name passt nicht zur IBAN. Wenn du trotzdem sendest, kommt das Geld eventuell beim Falschen an und lässt sich kaum zurückholen.', 'lindenweg16' ), 'level' => 'bad' );
			case 'CompletedPartialMatch':
				return array( 'text' => __( 'Die Bank konnte den Namen nur teilweise prüfen.', 'lindenweg16' ), 'level' => 'warn' );
			case 'NotApplicable':
				/* translators: %s: Grund laut Bank. */
				return array( 'text' => '' !== $reason ? sprintf( __( 'Die Bank konnte den Namen nicht prüfen: %s', 'lindenweg16' ), $reason ) : __( 'Die Bank konnte den Namen nicht prüfen.', 'lindenweg16' ), 'level' => 'warn' );
		}

		return array( 'text' => __( 'Die Bank hat kein Ergebnis der Namensprüfung geliefert.', 'lindenweg16' ), 'level' => 'warn' );
	}
}
