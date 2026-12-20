<?php
/**
 * Die eine Zustandsregel für Aufträge.
 *
 * Ein Auftrag hat genau einen Arbeitszustand. Cockpit, Auftragsliste,
 * Akte und Sammelaktionen fragen nur `state()`. Die Regel kennt weder
 * Datenbank noch WooCommerce: Wer sie aufruft, reicht die Tatsachen herein
 * (siehe `OrderFlowFacts`), damit sie ohne WordPress prüfbar bleibt.
 *
 * Nicht abgebildet: ein Zustand „Druckfehler“. Etiketten laufen über den
 * Drucker `a4` und bleiben so.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Zustände, nächste Schritte und Zuständigkeit.
 */
class OrderFlow {

	const NEU                  = 'neu';
	const WARTET_ZAHLUNG       = 'wartet_zahlung';
	const WARTET_TEILE         = 'wartet_teile';
	const PICKBEREIT           = 'pickbereit';
	const IN_KOMMISSIONIERUNG  = 'in_kommissionierung';
	const FEHLMENGE            = 'fehlmenge';
	const MONTAGE              = 'montage';
	const VERSANDBEREIT        = 'versandbereit';
	const LABEL_FEHLER         = 'label_fehler';
	const LABEL_UNKLAR         = 'label_unklar';
	const WARTET_UEBERGABE     = 'wartet_uebergabe';
	const VERSENDET            = 'versendet';
	const KLAEREN              = 'klaeren';

	/**
	 * Alle Zustände in der Reihenfolge des Ablaufs.
	 *
	 * @return string[]
	 */
	public static function all() {
		return array(
			self::NEU, self::WARTET_ZAHLUNG, self::WARTET_TEILE, self::PICKBEREIT, self::IN_KOMMISSIONIERUNG,
			self::FEHLMENGE, self::MONTAGE, self::VERSANDBEREIT, self::LABEL_FEHLER, self::LABEL_UNKLAR,
			self::WARTET_UEBERGABE, self::VERSENDET, self::KLAEREN,
		);
	}

	/**
	 * Tatsachen mit Vorgabewerten ergänzen.
	 *
	 * @param array $f Tatsachen.
	 * @return array
	 */
	public static function facts( array $f ) {
		return $f + array(
			'status'       => '',    // WooCommerce-Status ohne „wc-“.
			'picked'       => false, // alle Zeilen gescannt (Status kommissioniert).
			'expired'      => false, // unbezahlte Vorkasse über der Frist.
			'reserved'     => null,  // null = noch nicht gerechnet, true = alles reserviert, false = Fehlteile.
			'assigned_to'  => 0,
			'fehlmenge'    => false,
			'klaeren'      => '',
			'braucht_montage' => false,
			'montage_done' => false,
			'label'        => '',    // '', 'fehler', 'unklar', 'erzeugt'.
			'packed'       => false, // „Gepackt“ bestätigt (Versand ohne DHL-Label).
		);
	}

	/**
	 * Der Arbeitszustand eines Auftrags.
	 *
	 * @param array $f Tatsachen (siehe facts()).
	 * @return string Zustand oder leer, wenn der Auftrag nicht offen ist (storniert, erstattet, Entwurf).
	 */
	public static function state( array $f ) {
		$f = self::facts( $f );

		if ( 'completed' === $f['status'] ) {
			return self::VERSENDET;
		}

		// Storno nach dem Picken: bleibt als Klärfall („Zurücklegen“) offen, bis es erledigt ist.
		if ( in_array( $f['status'], array( 'cancelled', 'refunded' ), true ) && '' !== (string) $f['klaeren'] ) {
			return self::KLAEREN;
		}

		if ( ! in_array( $f['status'], array( 'processing', 'on-hold', 'kommissioniert' ), true ) ) {
			return '';
		}

		if ( '' !== (string) $f['klaeren'] ) {
			return self::KLAEREN;
		}

		if ( 'on-hold' === $f['status'] ) {
			return $f['expired'] ? self::KLAEREN : self::WARTET_ZAHLUNG;
		}

		if ( ! $f['picked'] ) {
			if ( null === $f['reserved'] ) {
				return self::NEU;
			}
			if ( $f['fehlmenge'] ) {
				return self::FEHLMENGE;
			}
			if ( ! $f['reserved'] ) {
				return self::WARTET_TEILE;
			}
			return (int) $f['assigned_to'] > 0 ? self::IN_KOMMISSIONIERUNG : self::PICKBEREIT;
		}

		if ( $f['braucht_montage'] && ! $f['montage_done'] ) {
			return self::MONTAGE;
		}

		switch ( $f['label'] ) {
			case 'fehler':
				return self::LABEL_FEHLER;
			case 'unklar':
				return self::LABEL_UNKLAR;
			case 'erzeugt':
				return self::WARTET_UEBERGABE;
		}

		if ( $f['packed'] ) {
			return self::WARTET_UEBERGABE;
		}

		return self::VERSANDBEREIT;
	}

	/**
	 * Braucht der Auftrag Montage oder Prüfung vor dem Versand (E7)?
	 *
	 * Das Merkmal steht am Artikel (`assembly_before_ship`, `check_before_ship`).
	 * Ist es nicht gepflegt (null), gilt für Konfigurator-Haken die Annahme
	 * „braucht Montage“. In der Akte lässt sich beides je Auftrag abschalten.
	 *
	 * @param array $lines   Zeilen des Snapshots (article_id, konfigurator).
	 * @param array $flags   Artikel => {assembly, check}, je null/0/1.
	 * @param bool  $aus     In der Akte abgeschaltet.
	 * @return bool
	 */
	public static function braucht_montage( array $lines, array $flags, $aus = false ) {
		if ( $aus ) {
			return false;
		}

		foreach ( $lines as $line ) {
			$flag     = $flags[ (int) ( $line['article_id'] ?? 0 ) ] ?? array();
			$assembly = array_key_exists( 'assembly', $flag ) ? $flag['assembly'] : null;
			$check    = array_key_exists( 'check', $flag ) ? $flag['check'] : null;

			if ( ( null !== $assembly && (int) $assembly === 1 ) || ( null !== $check && (int) $check === 1 ) ) {
				return true;
			}

			if ( null === $assembly && ! empty( $line['konfigurator'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Beschriftung, nächster Schritt und Zuständigkeit je Zustand.
	 *
	 * `wer`: lager = jede Person im Lager, person = wer den Auftrag
	 * übernommen hat, erp = geschieht von selbst, inhaber = Entscheidung.
	 *
	 * @return array Zustand => {label, schritt, wer}.
	 */
	public static function meta() {
		return array(
			self::NEU                 => array( 'label' => __( 'Neu', 'lindenweg16' ), 'schritt' => __( 'Wird reserviert', 'lindenweg16' ), 'wer' => 'erp' ),
			self::WARTET_ZAHLUNG      => array( 'label' => __( 'Wartet auf Zahlung', 'lindenweg16' ), 'schritt' => __( 'Zahlung abwarten', 'lindenweg16' ), 'wer' => 'erp' ),
			self::WARTET_TEILE        => array( 'label' => __( 'Wartet auf Teile', 'lindenweg16' ), 'schritt' => __( 'Fehlteile abwarten', 'lindenweg16' ), 'wer' => 'erp' ),
			self::PICKBEREIT          => array( 'label' => __( 'Pickbereit', 'lindenweg16' ), 'schritt' => __( 'Übernehmen', 'lindenweg16' ), 'wer' => 'lager' ),
			self::IN_KOMMISSIONIERUNG => array( 'label' => __( 'In Kommissionierung', 'lindenweg16' ), 'schritt' => __( 'Picken und scannen', 'lindenweg16' ), 'wer' => 'person' ),
			self::FEHLMENGE           => array( 'label' => __( 'Fehlmenge', 'lindenweg16' ), 'schritt' => __( 'Bestand korrigieren, neu verteilen', 'lindenweg16' ), 'wer' => 'erp' ),
			self::MONTAGE             => array( 'label' => __( 'Montage / Prüfung', 'lindenweg16' ), 'schritt' => __( 'Montage und Prüfung bestätigen', 'lindenweg16' ), 'wer' => 'person' ),
			self::VERSANDBEREIT       => array( 'label' => __( 'Versandbereit', 'lindenweg16' ), 'schritt' => __( 'Versand vorbereiten', 'lindenweg16' ), 'wer' => 'person' ),
			self::LABEL_FEHLER        => array( 'label' => __( 'Label-Fehler', 'lindenweg16' ), 'schritt' => __( 'Daten korrigieren, neu versuchen', 'lindenweg16' ), 'wer' => 'person' ),
			self::LABEL_UNKLAR        => array( 'label' => __( 'Label unklar', 'lindenweg16' ), 'schritt' => __( 'Mit DHL abgleichen', 'lindenweg16' ), 'wer' => 'person' ),
			self::WARTET_UEBERGABE    => array( 'label' => __( 'Wartet auf Übergabe', 'lindenweg16' ), 'schritt' => __( 'Als versendet markieren', 'lindenweg16' ), 'wer' => 'person' ),
			self::VERSENDET           => array( 'label' => __( 'Versendet', 'lindenweg16' ), 'schritt' => '', 'wer' => 'erp' ),
			self::KLAEREN             => array( 'label' => __( 'Klären', 'lindenweg16' ), 'schritt' => __( 'Entscheiden', 'lindenweg16' ), 'wer' => 'inhaber' ),
		);
	}

	/**
	 * Gehört der Zustand in die Arbeitsliste (offen und braucht eine Handlung oder Aufmerksamkeit)?
	 *
	 * @param string $state Zustand.
	 * @return bool
	 */
	public static function is_open( $state ) {
		return '' !== $state && self::VERSENDET !== $state;
	}

	/**
	 * Darf in diesem Zustand gepickt werden (E4: nie vor Vollständigkeit)?
	 *
	 * @param string $state Zustand.
	 * @return bool
	 */
	public static function may_pick( $state ) {
		return in_array( $state, array( self::PICKBEREIT, self::IN_KOMMISSIONIERUNG ), true );
	}

	/**
	 * Zustände, in denen der Auftrag auf Versand vorbereitet werden kann.
	 *
	 * @param string $state Zustand.
	 * @return bool
	 */
	public static function may_prepare_shipping( $state ) {
		return in_array( $state, array( self::VERSANDBEREIT, self::LABEL_FEHLER ), true );
	}

	/**
	 * Alter Name der Stufe (pick/pack/send/done/blocked) für Ansichten, die ihn noch brauchen.
	 *
	 * @param string $state Zustand.
	 * @return string
	 */
	public static function legacy_stage( $state ) {
		switch ( $state ) {
			case self::VERSENDET:
				return 'done';
			case self::VERSANDBEREIT:
			case self::LABEL_FEHLER:
			case self::LABEL_UNKLAR:
			case self::MONTAGE:
				return ProcessState::CAN_PACK;
			case self::WARTET_UEBERGABE:
				return ProcessState::CAN_SHIP;
			case self::NEU:
			case self::WARTET_TEILE:
			case self::PICKBEREIT:
			case self::IN_KOMMISSIONIERUNG:
			case self::FEHLMENGE:
			case self::WARTET_ZAHLUNG:
				return ProcessState::CAN_PICK;
		}

		return 'blocked';
	}
}
