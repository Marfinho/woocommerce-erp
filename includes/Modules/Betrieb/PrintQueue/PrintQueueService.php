<?php
/**
 * Anbindung der Druck-Warteschlange an die DHL-Label-Erzeugung.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\PrintQueue;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\Installer;
use Lindenweg16\Core\Lock;
use Lindenweg16\Core\Log;
use Lindenweg16\Core\Settings;
use Lindenweg16\Modules\Betrieb\Dhl\DhlLabelRepository;
use Lindenweg16\Modules\Betrieb\OrderPicking;
use Lindenweg16\Modules\Production\PackingSlipGenerator;

/**
 * Der einzige Anknüpfungspunkt an die bestehende DHL-Logik fürs automatische Einreihen: Ein Druckjob
 * entsteht ausschließlich, nachdem ein Label erfolgreich erzeugt UND das
 * PDF erfolgreich abgelegt wurde – nie vorher, nie bei einem DHL- oder
 * Ablagefehler.
 */
class PrintQueueService {

	/**
	 * Quelle (source) eines automatisch gedruckten Lieferscheins.
	 */
	const SOURCE_DELIVERY_NOTE = 'delivery_note';

	/**
	 * A4 in Millimetern – so erkennt der Pi-Client ein A4-Blatt.
	 */
	const A4_WIDTH_MM  = 210;
	const A4_HEIGHT_MM = 297;

	/**
	 * Status (ohne „wc-“), bei denen die Bestellung versandfertig ist und
	 * der Lieferschein gedruckt wird: kommissioniert = Ware geholt und
	 * gescannt, als Nächstes wird gepackt.
	 */
	const DELIVERY_NOTE_STATUSES = array( OrderPicking::STATUS );

	/**
	 * Lesbare Bezeichnung der Quelle eines Jobs (für die Übersicht).
	 *
	 * @param string $source Quelle.
	 * @return string
	 */
	public static function source_label( $source ) {
		$namen = array(
			'dhl_label'                => __( 'DHL-Label', 'lindenweg16' ),
			self::SOURCE_DELIVERY_NOTE => __( 'Lieferschein', 'lindenweg16' ),
			'test'                     => __( 'Testetikett', 'lindenweg16' ),
			'article_bin_label'        => __( 'Artikel-/Lagerplatz-Etikett', 'lindenweg16' ),
			'lager_label'              => __( 'Lageretikett', 'lindenweg16' ),
			'product_label'            => __( 'Produktetikett', 'lindenweg16' ),
			'roll_label'               => __( 'Rollenetikett', 'lindenweg16' ),
			'run_label'                => __( 'Plattenetikett', 'lindenweg16' ),
			'pick_aufkleber'           => __( 'Karton-Aufkleber', 'lindenweg16' ),
		);

		return isset( $namen[ $source ] ) ? $namen[ $source ] : (string) $source;
	}

	/**
	 * Soll beim Wechsel auf diesen Status ein Lieferschein gedruckt
	 * werden? – reine Regel.
	 *
	 * @param string $to    Neuer Status (mit oder ohne „wc-“).
	 * @param bool   $aktiv Einstellung „Lieferschein automatisch drucken“.
	 * @return bool
	 */
	public static function wants_delivery_note( $to, $aktiv ) {
		$to = preg_replace( '/^wc-/', '', (string) $to );

		return (bool) $aktiv && in_array( $to, self::DELIVERY_NOTE_STATUSES, true );
	}

	/**
	 * Ist der automatische Lieferscheindruck eingeschaltet?
	 *
	 * @return bool
	 */
	public static function delivery_note_active() {
		return 1 === (int) Settings::get( 'lieferschein_druck_automatisch', 0 )
			&& '' !== sanitize_key( (string) Settings::get( 'lieferschein_druck_drucker', 'a4' ) );
	}

	/**
	 * Hook woocommerce_order_status_changed: versandfertig → Lieferschein
	 * in die Warteschlange. Fehler werden protokolliert, nie weitergereicht –
	 * der Statuswechsel darf am Drucker nicht scheitern.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $from     Alter Status.
	 * @param string $to       Neuer Status.
	 */
	public static function on_order_status_changed( $order_id, $from, $to ) {
		if ( ! self::wants_delivery_note( $to, self::delivery_note_active() ) ) {
			return;
		}

		try {
			self::enqueue_delivery_note( (int) $order_id );
		} catch ( \Throwable $e ) {
			Log::error( 'betrieb', 'Lieferschein-Druck zu Bestellung #' . (int) $order_id . ' fehlgeschlagen: ' . $e->getMessage(), array( 'order_id' => (int) $order_id ) );
		}
	}

	/**
	 * Lieferschein einer Bestellung erzeugen und in die Warteschlange des
	 * A4-Druckers legen – je Bestellung genau einmal. Gibt es schon einen
	 * automatischen Lieferschein-Job, kommt dessen ID zurück und nichts
	 * Neues entsteht (nochmal drucken: „Erneut senden“ im ERP).
	 *
	 * @param int $order_id Bestellung.
	 * @return int Job-ID, 0 wenn keiner angelegt werden konnte.
	 */
	public static function enqueue_delivery_note( $order_id ) {
		$order_id   = (int) $order_id;
		$printer_id = sanitize_key( (string) Settings::get( 'lieferschein_druck_drucker', 'a4' ) );

		if ( $order_id <= 0 || '' === $printer_id ) {
			return 0;
		}

		$key = 'druck_ls_' . $order_id;

		if ( ! Lock::acquire( $key, 5 ) ) {
			return 0;
		}

		try {
			$vorhanden = PrintJobRepository::latest_for_order( $order_id, self::SOURCE_DELIVERY_NOTE );

			if ( $vorhanden ) {
				return (int) $vorhanden->id;
			}

			$filename = PackingSlipGenerator::generate( $order_id );

			if ( ! $filename ) {
				return 0;
			}

			$job_id = PrintJobRepository::create(
				array(
					'order_id'       => $order_id,
					'source'         => self::SOURCE_DELIVERY_NOTE,
					'label_path'     => trailingslashit( Installer::docs_dir() ) . $filename,
					'label_filename' => $filename,
					'label_format'   => 'A4',
					'width_mm'       => self::A4_WIDTH_MM,
					'height_mm'      => self::A4_HEIGHT_MM,
					'printer_id'     => $printer_id,
					'is_test'        => 0,
				)
			);

			if ( $job_id ) {
				AuditLog::record( 'lieferschein_druckjob_angelegt', 'order', $order_id, array( 'job_id' => $job_id, 'drucker' => $printer_id ) );
			}

			return (int) $job_id;
		} finally {
			Lock::release( $key );
		}
	}

	/**
	 * Vor einem DHL-Label: Lieferschein sicherstellen und zurückgeben, auf
	 * welchen offenen Job das Label warten soll (0 = auf keinen).
	 *
	 * Wird das Label erzeugt, bevor die Bestellung auf „Kommissioniert“
	 * stand, entsteht der Lieferschein hier – die Bestellung ist dann
	 * offensichtlich versandfertig.
	 *
	 * @param int $order_id Bestellung.
	 * @return int Job-ID des noch offenen Lieferscheins oder 0.
	 */
	protected static function delivery_note_before_label( $order_id ) {
		if ( ! self::delivery_note_active() ) {
			return 0;
		}

		try {
			$job_id = self::enqueue_delivery_note( $order_id );
		} catch ( \Throwable $e ) {
			Log::error( 'betrieb', 'Lieferschein-Druck zu Bestellung #' . (int) $order_id . ' fehlgeschlagen: ' . $e->getMessage(), array( 'order_id' => (int) $order_id ) );
			return 0;
		}

		$job = $job_id ? PrintJobRepository::find( $job_id ) : null;

		return $job && in_array( $job->status, PrintJobRepository::OPEN_STATUSES, true ) ? (int) $job->id : 0;
	}

	/**
	 * Nach einem soeben erzeugten Label ggf. einen Druckjob anlegen.
	 *
	 * Wird ausschließlich aufgerufen, wenn DhlShipping::create_label()
	 * das Label bereits vollständig erzeugt und abgelegt hat.
	 *
	 * @param int    $order_id Bestellung.
	 * @param int    $label_id Datensatz-ID in wp_lw16_shipping_labels.
	 * @param string $filename Dateiname des abgelegten Labels.
	 * @return int Job-ID, 0 wenn kein Job angelegt wurde.
	 */
	public static function maybe_enqueue_for_label( $order_id, $label_id, $filename ) {
		// Erst der Lieferschein, dann das Label: Beides soll am Packtisch
		// zusammen ankommen. Das Label wartet höchstens zehn Minuten.
		$warte_auf = self::delivery_note_before_label( (int) $order_id );

		if ( 1 !== (int) Settings::get( 'dhl_print_automatisch', 0 ) ) {
			return 0;
		}

		$printer_id = sanitize_key( (string) Settings::get( 'dhl_print_standarddrucker', 'eg_dhl' ) );

		if ( '' === $printer_id ) {
			return 0;
		}

		$job_id = PrintJobRepository::create(
			array(
				'order_id'       => (int) $order_id,
				'label_id'       => (int) $label_id,
				'source'         => 'dhl_label',
				'label_path'     => DhlLabelRepository::path( $filename ),
				'label_filename' => $filename,
				'label_format'   => (string) Settings::get( 'dhl_versand_printformat', '910-300-610' ),
				'width_mm'       => 103,
				'height_mm'      => 199,
				'printer_id'     => $printer_id,
				'is_test'        => 0,
				'depends_on'     => $warte_auf,
			)
		);

		if ( $job_id ) {
			AuditLog::record( 'dhl_druckjob_angelegt', 'order', (int) $order_id, array( 'job_id' => $job_id, 'drucker' => $printer_id ) );
		}

		return $job_id;
	}

	/**
	 * Testlabel für einen Drucker anlegen – keine echte Sendung, dient
	 * ausschließlich der Prüfung der Kette Pi → CUPS/brother_ql → Drucker.
	 *
	 * Grösse ist wählbar: Ein Testlabel im DHL-Mass (Standard) hilft beim
	 * DHL-Drucker nichts, wenn der zu testende Drucker tatsächlich eine
	 * schmale Etikettenrolle bedient – bei brother_ql würde die eigene
	 * Grössenprüfung des Pi-Clients einen so falsch bemessenen Job ohnehin
	 * zurückweisen (siehe README), aber auch bei CUPS druckt ein falsches
	 * Mass nicht das, was man eigentlich prüfen wollte.
	 *
	 * @param string $printer_id   Drucker.
	 * @param int    $width_mm     Breite in mm.
	 * @param int    $height_mm    Höhe in mm.
	 * @param string $label_format Freitext, nur zur Anzeige/Protokollierung.
	 * @param bool   $landscape    Quer beschriftet (z. B. DK-11201)?
	 * @return int Job-ID, 0 bei Fehler.
	 */
	public static function create_test_job( $printer_id, $width_mm = 103, $height_mm = 199, $label_format = '910-300-610', $landscape = false ) {
		$printer_id = sanitize_key( (string) $printer_id );
		$width_mm   = max( 1, (int) $width_mm );
		$height_mm  = max( 1, (int) $height_mm );

		if ( '' === $printer_id ) {
			return 0;
		}

		Installer::ensure_docs_dir();

		$filename = sprintf( 'dhl-test-label-%d-%s.pdf', time(), wp_generate_password( 6, false, false ) );
		$pfad     = DhlLabelRepository::path( $filename );

		$inhalt = TestLabelPdf::build(
			array(
				'HASTER HAKEN',
				'TESTLABEL',
				'KEINE VERSENDUNG',
				gmdate( 'Y-m-d H:i' ) . ' UTC',
			),
			$width_mm,
			$height_mm,
			$landscape
		);

		if ( false === file_put_contents( $pfad, $inhalt ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return 0;
		}

		$job_id = PrintJobRepository::create(
			array(
				'source'         => 'test',
				'label_path'     => $pfad,
				'label_filename' => $filename,
				'label_format'   => (string) $label_format,
				'width_mm'       => $width_mm,
				'height_mm'      => $height_mm,
				'printer_id'     => $printer_id,
				'is_test'        => 1,
			)
		);

		if ( $job_id ) {
			AuditLog::record( 'dhl_testlabel_angelegt', 'dhl_print_job', $job_id, array( 'drucker' => $printer_id ) );
		}

		return $job_id;
	}

	/**
	 * Ein bereits erzeugtes PDF (z. B. Artikel- oder Lagerplatz-Etiketten
	 * aus Exporter::handle_labels_queue()) in die Warteschlange legen.
	 *
	 * Anders als beim DHL-Label gibt es hier keine schon abgelegte
	 * Originaldatei, auf die sich verweisen ließe – das PDF wird deshalb
	 * einmalig ins geschützte Dokumentenverzeichnis geschrieben, so wie
	 * das Testlabel.
	 *
	 * @param string $printer_id   Drucker.
	 * @param string $pdf          PDF-Inhalt (roh, nicht base64).
	 * @param string $source       Kurzbezeichnung der Herkunft, z. B. article_bin_label.
	 * @param float  $width_mm     Breite in mm.
	 * @param float  $height_mm    Höhe in mm.
	 * @param string $label_format Freitext fürs Anzeigen, z. B. der Rollenname.
	 * @return int Job-ID, 0 bei Fehler.
	 */
	public static function enqueue_pdf_labels( $printer_id, $pdf, $source, $width_mm, $height_mm, $label_format = '' ) {
		$printer_id = sanitize_key( (string) $printer_id );

		if ( '' === $printer_id || '' === (string) $pdf ) {
			return 0;
		}

		Installer::ensure_docs_dir();

		$filename = sprintf( '%s-%d-%s.pdf', sanitize_key( (string) $source ), time(), wp_generate_password( 6, false, false ) );
		$pfad     = trailingslashit( Installer::docs_dir() ) . $filename;

		if ( false === file_put_contents( $pfad, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return 0;
		}

		$job_id = PrintJobRepository::create(
			array(
				'source'         => $source,
				'label_path'     => $pfad,
				'label_filename' => $filename,
				'label_format'   => (string) $label_format,
				'width_mm'       => $width_mm,
				'height_mm'      => $height_mm,
				'printer_id'     => $printer_id,
				'is_test'        => 0,
			)
		);

		if ( $job_id ) {
			AuditLog::record( 'druckjob_angelegt', 'print_queue_job', $job_id, array( 'quelle' => $source, 'drucker' => $printer_id ) );
		}

		return $job_id;
	}

	/**
	 * Wartung: verwaiste Claims freigeben und alte Job-Einträge löschen.
	 * Aufgerufen aus dem wiederkehrenden Hintergrundjob.
	 */
	public static function run_maintenance() {
		$freigegeben = PrintJobRepository::release_stale_locks();

		if ( $freigegeben > 0 ) {
			AuditLog::record( 'dhl_druckjob_zurueckgesetzt', '', 0, array( 'anzahl' => $freigegeben ) );
		}

		PrintJobRepository::cleanup_retention( (int) Settings::get( 'dhl_print_aufbewahrung_tage', 30 ) );
	}
}
