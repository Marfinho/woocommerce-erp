<?php
/**
 * Installer: Datenbanktabellen, Rolle/Capability, Verzeichnisse.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Legt beim Aktivieren die komplette Datenstruktur an und räumt beim
 * Deaktivieren die geplanten Hintergrundjobs wieder ab.
 */
class Installer {

	/**
	 * Option-Key für die installierte Schema-Version.
	 *
	 * DB_VERSION 84: neue Tabelle kontaktanfragen (Kontaktformular, siehe Modules\Kontakt).
	 */
	const DB_VERSION_OPTION = 'lw16_db_version';

	/**
	 * Aktuelle Schema-Version. Bei Änderungen an den Tabellen erhöhen.
	 *
	 * DB_VERSION 29: Die Bambu-Lab-/Plattenanordnungs-/Slicing-Tabellen
	 * (bambu_printers, bambu_jobs, bambu_plate_jobs, slicing_profiles,
	 * slicing_jobs) kamen dazu, ohne dass diese Nummer mit hochgezählt
	 * wurde - auf jeder Installation, die den vorherigen Stand schon
	 * einmal geladen hatte, lief create_tables() dadurch nie für sie:
	 * maybe_upgrade() vergleicht nur diese Zahl, nicht den tatsächlichen
	 * Tabellenbestand. Sichtbar wurde das dadurch, dass ein neu
	 * angelegter Bambu-Drucker zwar als "angelegt" gemeldet wurde
	 * (INSERT gegen eine nicht existierende Tabelle schlägt bei
	 * $wpdb->insert() standardmässig ohne Fehlermeldung fehl), aber nie
	 * in der Liste auftauchte.
	 *
	 * DB_VERSION 30: bambu_printers um ams_json (AMS-Belegung: Material,
	 * Farbe, Restmenge je Fach) und snapshot_at (Zeitpunkt des letzten
	 * Kamera-Standbilds) erweitert.
	 *
	 * DB_VERSION 31: bambu_jobs um ams_tray_id (gewähltes AMS-Fach für
	 * den gesamten Druckauftrag) erweitert.
	 *
	 * DB_VERSION 32: article_revisions um color (Filamentfarbe) erweitert;
	 * slicing_profiles ebenso, und der bisherige eindeutige Schlüssel
	 * material+printer_model durch material+color+printer_model ersetzt -
	 * vorher gab es systemweit nur EIN Profil (und damit eine Farbe) je
	 * Material, unabhängig davon, welche Farbe ein Artikel tatsächlich
	 * braucht. dbDelta legt die neue Spalte automatisch an, den alten
	 * eindeutigen Schlüssel muss maybe_replace_slicing_profile_unique_key()
	 * explizit entfernen (dbDelta löscht Indizes nicht selbst).
	 *
	 * DB_VERSION 33: neue Tabelle bambu_filament_catalog - ein Katalog
	 * aller echten Bambu-Lab-Filamente (per RFID-ID, z. B. "GFA01"), die
	 * je in einem AMS gesteckt haben oder in einem Slicing-Profil
	 * hochgeladen wurden. Die freie Farb-Texteingabe aus DB_VERSION 32
	 * wird dadurch zu einer Auswahl aus diesem Katalog (siehe
	 * BambuFilamentCatalogRepository).
	 *
	 * DB_VERSION 34: neue Tabelle ar_stats - anonyme Tageszähler der
	 * AR-Ansicht (Banner gezeigt, Ja, Nein, AR gestartet je Produkt).
	 *
	 * DB_VERSION 35: Mailbox - sechs neue Tabellen (mail_accounts,
	 * mail_shares, mail_folders, mail_messages, mail_attachments,
	 * mail_notes), siehe Modules\Mailbox\Schema.
	 *
	 * DB_VERSION 36: ERP-Workflow - neue Tabelle runs (Platten) und
	 * time_entries.run_id, siehe Erp\Schema.
	 *
	 * DB_VERSION 40: Tabelle traffic (anonymer Seitenaufruf-Zähler für das Live-Dashboard im ERP).
	 *
	 * DB_VERSION 39: Tabelle payslips (Lohnabrechnungen aus erfassten Zeiten, im ERP unter Löhne).
	 *
	 * DB_VERSION 37: purchases um item_ref (Filamentfarbe) erweitert; Bestellungen
	 * gibt es nun auch für Zukaufartikel und Filament.
	 *
	 * DB_VERSION 38: bambu_printers um current_file (Dateiname des Jobs auf dem
	 * Drucker) – damit ordnet der ERP-Workflow einen Druck der Platte zu.
	 *
	 * DB_VERSION 42: config_parts um die Lage des Modells an der Stange (model_align,
	 * model_rot_*, model_off_*) erweitert, siehe Modules\Configurator\ModelPlacement.
	 *
	 * DB_VERSION 41: Tabelle kurzlinks_stats (anonyme Tageszähler der Kurzlinks) und
	 * die drei Startlinks montage, bewerten, freunde, siehe Modules\Kurzlinks.
	 *
	 * DB_VERSION 43: Tabelle stock_balance - mitlaufende Summe des Bewegungskontos,
	 * siehe Modules\Betrieb\StockRepository::balances().
	 *
	 * DB_VERSION 44: Tabelle event_log - das Ereignisprotokoll, siehe Core\Log.
	 *
	 * DB_VERSION 45: Tabelle filament_rolls - einzelne Rollen einer Filamentcharge mit
	 * Etikett, siehe Modules\Betrieb\FilamentRolls.
	 *
	 * DB_VERSION 46: bambu_printers um bed_clear/bed_cleared_at (Sperre „Platte
	 * ist frei“, siehe Bambu\BambuPrinterRepository::mark_bed_clear()).
	 *
	 * DB_VERSION 47: kein Tabellenwechsel – das Upgrade löscht die bisher in
	 * bambu_printers.access_code gespeicherten LAN-Zugangscodes.
	 *
	 * DB_VERSION 48: articles um pos_only (Produkt nur für die Kasse, nicht im Shop)
	 * und image_id (Foto als WordPress-Mediendatei) erweitert, siehe
	 * ArticleRepository::create_pos_article().
	 *
	 * DB_VERSION 49: ERP-Erweiterungen (siehe Erp\Schema): bank_imports und
	 * bank_transactions (Bankabgleich), dunning_notices (Mahnwesen), quotes und
	 * quote_items (Angebote), rma_cases (Reklamationen), stocktakes und
	 * stocktake_lines (Inventur), supplier_orders und supplier_order_items
	 * (Bestellungen an Lieferanten), absences (Urlaub und Abwesenheit),
	 * bank_accounts (Vivid-Anbindung) und beleg_steuer (Vorsteuer je Beleg).
	 *
	 * DB_VERSION 50: kampagnen um event_ende (optionales letztes Veranstaltungsdatum
	 * bei mehrtägigen Events) erweitert.
	 *
	 * DB_VERSION 51: dauerbuchungen um auf_rechnung (Beleg erst mit der echten
	 * Rechnung) und neue Tabelle dauerbuchung_offen (fällige Termine, die auf
	 * ihre Rechnung warten), siehe DauerbuchungRepository.
	 *
	 * DB_VERSION 52: bambu_printers um print_since/untracked_print_s (Laufzeit
	 * der Drucke, die nicht über eine Werkstatt-Platte liefen, für die
	 * Betriebsstunden, siehe BambuPrinterRepository::track_runtime()).
	 *
	 * DB_VERSION 53: runs um setup_min (von Hand gesetzte Rüstzeit in Minuten)
	 * und neue Tabelle bambu_free_prints (Drucke ohne Auftrag).
	 *
	 * DB_VERSION 54: runs um setup_src (Herkunft der Rüstzeit: hand/auto),
	 * setup_paused_s/setup_pause_at (Pausen beim Rüsten), print_src (Herkunft der
	 * Druckzeit: drucker/abfrage/hand) und print_failed (Druck fehlgeschlagen).
	 *
	 * DB_VERSION 55: Tabelle presence (wer ist gerade auf der Website, ohne Cookie, siehe Erp\Presence).
	 *
	 * DB_VERSION 56: Tabelle flow (anonyme Tageszähler der Übergänge zwischen Seiten, siehe Erp\Flow).
	 *
	 * DB_VERSION 57: Tabelle stat (anonyme Tageszähler: Produktansichten, Warenkorb, Suche, 404, Kampagnen, siehe Erp\Insights).
	 *
	 * DB_VERSION 58: articles um wc_variant (Merkmale der Shop-Variante, für die der Artikel steht, z. B.
	 * `pa_schuhsystem=spd`; siehe Modules\Betrieb\Variants). dbDelta legt die Spalte an, leer = ganzes Produkt.
	 *
	 * DB_VERSION 59: Tabelle article_images (Fotos je Artikel für die Galerie der Shop-Variante, siehe
	 * Modules\Betrieb\ArticleImages); articles um shop_short und shop_description (Texte der Shop-Variante).
	 *
	 * DB_VERSION 82: purchases um order_ids (Kundenaufträge, für die bestellt wurde), Tabelle purchase_receipts
	 * (Teilwareneingänge je Bestellposition, Etappe 5).
	 *
	 * DB_VERSION 81: Tabelle bambu_bed_releases („Platte frei“ als einmaliges Token, Etappe 4).
	 *
	 * DB_VERSION 80: Nachproduktion (Etappe 3): stock_targets um min_qty (Mindestbestand), Tabelle supply_demand
	 * (Bedarfszeile je Artikel/Farbe) und runs um origin (hand/auto).
	 *
	 * DB_VERSION 79: Auftragsablauf (Etappe 1): order_lines (eingefrorene Zeilen je Auftrag), order_reservations
	 * (Reservierung je Auftrag/Artikel/Farbe mit Vorrang) und order_flow (Übernahme, Versandwahl, Versandmeldung).
	 *
	 * DB_VERSION 78: shipping_labels um status (erzeugt/angefragt/unklar), status_info und ref_key (eindeutiger
	 * Schlüssel Auftrag-Paketnummer, zugleich DHL-Referenz), siehe Modules\Betrieb\Dhl\DhlIdempotenz.
	 *
	 * DB_VERSION 62: shipping_labels um kosten_netto und kosten_info (berechnetes Porto je Label, siehe
	 * Modules\Betrieb\Dhl\DhlCost).
	 *
	 * DB_VERSION 61: Tabelle guest_codes (Empfehlungscodes für Gäste, zur E-Mail-Adresse) und referrals um
	 * referrer_guest_id (Werber ohne Konto), siehe Modules\Loyalty\LoyaltyCodes.
	 *
	 * DB_VERSION 60: warteliste um bestaetigt (Double-Opt-in, siehe Modules\Retention\Waitlist). Vorbelegung 1:
	 * Anmeldungen von vor der Umstellung gelten als bestätigt, neue trägt das Formular ausdrücklich mit 0 ein.
	 *
	 * DB_VERSION 63: Modul Lager-Hub (siehe Modules\Lager\Schema): Tabellen lager_ort, lager_buchung,
	 * lager_aenderung und picklist_orders; picklists um wc_order_id, typ, version, updated_at, flag
	 * (Indizes status_updated, typ_updated, wc_order_id); picklist_items um origin und orders_json.
	 * Erstbefüllung der Änderungsmarken mit allen Artikeln.
	 *
	 * DB_VERSION 64: print_queue_jobs um depends_on (Label wartet auf den Lieferschein derselben Bestellung)
	 * und retry_at (automatischer neuer Versuch nach einem Druckfehler), siehe
	 * Modules\Betrieb\PrintQueue\PrintJobRepository.
	 *
	 * DB_VERSION 65: print_queue_jobs um extra_path (zweite Datei eines Jobs: A5-Lieferschein des Versandbogens).
	 *
	 * DB_VERSION 66: tracking_cache verfolgt mehrere Pakete je Bestellung – eindeutig ist jetzt
	 * Bestellung + Sendungsnummer statt nur die Bestellung. Fehlende Zeilen für gültige Labels werden
	 * nachgetragen (siehe maybe_allow_several_parcels() und backfill_parcels()).
	 *
	 * DB_VERSION 67: tracking_cache um status_code (Statusklasse der DHL: pre-transit, transit,
	 * delivered, failure, unknown) erweitert – damit lässt sich auch ein Kürzel wie „AE“ lesbar zeigen.
	 *
	 * DB_VERSION 68: contact_profiles um base_discount_pct (Händlerrabatt, gilt bis eine Staffel mehr
	 * bringt); reorder_tokens um token_enc (Nachbestell-Link verschlüsselt, damit er wieder anzeigbar ist).
	 *
	 * DB_VERSION 69: bank_transfers (Überweisungen aus dem ERP über FinTS, siehe Erp\Transfers).
	 *
	 * DB_VERSION 70: rechnungen um order_op_id (Rechnung zu einem ERP-Auftrag, gleicher Nummernkreis),
	 * order_id darf dafür leer sein (siehe maybe_allow_order_op_invoices()); order_ops um payment_method.
	 *
	 * DB_VERSION 72: Tabellen newsletter_sends und newsletter_queue (Newsletter-Versand in Paketen,
	 * siehe Modules\Newsletter).
	 *
	 * DB_VERSION 71: articles um set_stock_mode (Lagerführung eines Sets: module = aus Modulen,
	 * eigen = eigener Bestand). Einmalig festgeschrieben, wie es bisher still galt; Abgänge aus
	 * ERP-Aufträgen an Sets „aus Modulen“ werden auf die Module umgebucht
	 * (siehe Modules\Betrieb\SetStock::migrate()).
	 *
	 * DB_VERSION 73: kasse_positionen um zahlungsart (bar/karte); kasse_tage um umsatz_karte
	 * (NULL = Tag vor der Zahlungsart) und karte_bank_tx_id (Gutschrift im Bankabgleich);
	 * bank_transactions um gebuehr_beleg_id (Eigenbeleg für die Kartengebühr).
	 *
	 * DB_VERSION 74: Hashketten-Tabellen erhalten hash_version; neue Einträge
	 * nutzen eine eindeutige JSON-Kodierung, bestehende Ketten bleiben Version 1.
	 *
	 * DB_VERSION 76: cart_tracking speichert Wiederherstellungsdaten und Mystery-Rabatt je Warenkorb.
	 * DB_VERSION 77: article_revisions speichert die Kippwinkel der Projekt-3MF.
	 *
	 * DB_VERSION 83: neue Tabelle beleg_lernen - je Händler gelernte Stichwörter für Betrag, Datum,
	 * Rechnungsnummer und das Konto (siehe Modules\Accounting\BelegLernen).
	 *
	 * DB_VERSION 85: Pausenzeit des Drucks (Erp\PauseClock): runs um print_paused_s/print_pause_at,
	 * bambu_jobs um paused_s/pause_at, bambu_printers um pause_s/pause_since.
	 *
	 * DB_VERSION 89: neue Tabelle redaktion_beitraege (Redaktionsplan, siehe Modules\Redaktion).
	 *
	 * DB_VERSION 87: article_revisions um print_quality (Qualitätsstufe, z. B. „fein“ = 0,12 mm) und slicer_settings (eigene Slicer-Werte je Revision, JSON).
	 * DB_VERSION 86: Filamentbuchung (Spalten an print_jobs, filament_rolls, bambu_jobs, runs).
	 */
	const DB_VERSION = '89';

	/**
	 * Aktivierungsroutine.
	 */
	public static function activate() {
		self::create_tables();
		Roles::add_role();
		self::protect_belege_directory();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );

		// Standard-Einstellungen setzen, falls noch nicht vorhanden.
		Settings::maybe_set_defaults();

		// Endpoints registrieren, damit der anschließende Flush sie kennt.
		add_rewrite_rule( '^betrieb-erfassen/?$', 'index.php?lw16_erfassung=1', 'top' );
		add_rewrite_rule( '^nachbestellen/([a-f0-9]{64})/?$', 'index.php?lw16_reorder=1&lw16_token=$matches[1]', 'top' );
		add_rewrite_endpoint( 'praemien', EP_ROOT | EP_PAGES );
		add_rewrite_endpoint( 'wunschliste', EP_ROOT | EP_PAGES );
		\Lindenweg16\Modules\Kurzlinks\Redirect::add_rules();
		flush_rewrite_rules();

		// Sicherheitshalber nochmal beim nächsten init flushen.
		update_option( 'lw16_flush_rewrite', 1 );

		// Hintergrundjobs beim naechsten Aufruf sofort neu einplanen.
		delete_transient( Scheduler::TRANSIENT_CHECKED );
	}

	/**
	 * Deaktivierungsroutine. Rolle und Daten bewusst NICHT löschen
	 * (GoBD: Buchhaltungsdaten müssen erhalten bleiben).
	 */
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( Scheduler::all_hooks() as $hook ) {
				as_unschedule_all_actions( $hook );
			}
		}
		delete_transient( Scheduler::TRANSIENT_CHECKED );
		BrowserCache::remove();
		flush_rewrite_rules();
	}

	/**
	 * Prüft bei jedem Laden, ob ein Schema-Upgrade nötig ist.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::create_tables();
			Roles::add_role();
			self::protect_belege_directory();
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION );

			// Früher gespeicherte LAN-Zugangscodes der Bambu-Drucker entfernen –
			// WordPress braucht sie nicht (siehe BambuPrinterRepository::create()).
			\Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository::forget_access_codes();

			// Neue Hintergrundjobs (z. B. der Mailabruf) sofort einplanen, nicht erst
			// nach Ablauf des Stunden-Merkers in Scheduler::ensure_recurring().
			delete_transient( Scheduler::TRANSIENT_CHECKED );

			// Ein Update laeuft ohne Aktivierung durch. Ohne diesen Merker
			// blieben Rewrite-Regeln, die erst in der neuen Fassung dazukommen,
			// unbekannt – die Adressen liefen dann dauerhaft auf 404.
			update_option( 'lw16_flush_rewrite', 1 );
		}

		// Zeitzone einmal auf Europe/Berlin stellen, wenn WordPress noch auf UTC steht
		// (leere timezone_string, Versatz 0). Ohne das zeigen alle Uhrzeiten UTC.
		if ( '1' !== (string) get_option( 'lw16_zeitzone_gesetzt', '' ) ) {
			update_option( 'lw16_zeitzone_gesetzt', '1' );
			if ( self::zeitzone_ist_leer() ) {
				update_option( 'timezone_string', 'Europe/Berlin' );
				\Lindenweg16\Core\Log::normal( 'system', 'Zeitzone von UTC auf Europe/Berlin gestellt.' );
			}
		}

		// „Platte frei“ als Freigabe (seit DB 81): Drucker, die beim Update schon als
		// frei markiert waren, bekommen ihre eine Freigabe nachgereicht.
		if ( '1' !== (string) get_option( 'lw16_bed_release_nachgezogen', '' ) ) {
			try {
				$n = \Lindenweg16\Modules\Betrieb\Bambu\BedReleaseRepository::backfill_from_display();
				update_option( 'lw16_bed_release_nachgezogen', '1' );
				if ( $n > 0 ) {
					\Lindenweg16\Core\Log::normal( 'produktion', sprintf( '„Platte frei“ für %d Drucker nach dem Update nachgereicht.', $n ) );
				}
			} catch ( \Throwable $e ) {
				\Lindenweg16\Core\Log::error( 'produktion', '„Platte frei“ nach dem Update nicht nachgereicht: ' . $e->getMessage() );
			}
		}

		// Altaufträge aus der JSON-Zeit: Reservierung einmal sauber nachrechnen, sonst
		// stünden teil- oder unreservierte Altaufträge fälschlich auf „pickbereit“.
		// Erst wenn WooCommerce seine Bestelltypen angemeldet hat (init): maybe_upgrade()
		// läuft beim Laden der Plugins, da findet wc_get_orders() noch nichts.
		if ( '1' !== (string) get_option( 'lw16_alloc_nachgezogen', '' ) ) {
			if ( did_action( 'init' ) ) {
				self::backfill_reservations();
			} else {
				add_action( 'init', array( __CLASS__, 'backfill_reservations' ), 20 );
			}
		}
	}

	/**
	 * Steht WordPress noch auf UTC (keine Zeitzone, kein Versatz)?
	 */
	public static function zeitzone_ist_leer(): bool {
		return '' === trim( (string) get_option( 'timezone_string', '' ) )
			&& 0.0 === (float) get_option( 'gmt_offset', 0 );
	}

	/**
	 * Reservierung der Altaufträge einmal nachrechnen (nach dem Update auf 0.145).
	 *
	 * Gelingt es nicht, steht genau ein Logeintrag da; der nächste Versuch kommt
	 * frühestens nach einer Stunde, damit das Log nicht bei jedem Aufruf wächst.
	 */
	public static function backfill_reservations() {
		if ( '1' === (string) get_option( 'lw16_alloc_nachgezogen', '' ) || ! function_exists( 'wc_get_orders' ) || get_transient( 'lw16_alloc_nachziehen_pause' ) ) {
			return;
		}
		try {
			\Lindenweg16\Modules\Betrieb\OrderAllocation::refresh();
			update_option( 'lw16_alloc_nachgezogen', '1' );
		} catch ( \Throwable $e ) {
			set_transient( 'lw16_alloc_nachziehen_pause', 1, HOUR_IN_SECONDS );
			\Lindenweg16\Core\Log::error( 'lager', 'Reservierung nach dem Update nicht nachgerechnet: ' . $e->getMessage() );
		}
	}

	/**
	 * Absoluter Pfad zum geschützten Beleg-Verzeichnis.
	 *
	 * @return string
	 */
	public static function belege_dir() {
		$upload = wp_upload_dir();
		return trailingslashit( $upload['basedir'] ) . 'lw16-belege';
	}

	/**
	 * Absoluter Pfad zum geschützten Rechnungs-/Dokumentenverzeichnis.
	 *
	 * @return string
	 */
	public static function docs_dir() {
		$upload = wp_upload_dir();
		return trailingslashit( $upload['basedir'] ) . 'lw16-dokumente';
	}

	/**
	 * Absoluter Pfad zum geschützten Verzeichnis der 3MF-Modelle.
	 *
	 * Konstruktionsdaten liegen bewusst nicht in der Mediathek: dort wäre
	 * jede Datei über ihre Adresse öffentlich abrufbar.
	 *
	 * @return string
	 */
	public static function models_dir() {
		$upload = wp_upload_dir();
		return trailingslashit( $upload['basedir'] ) . 'lw16-modelle';
	}

	/**
	 * Absoluter Pfad zum geschützten Verzeichnis der Mail-Anhänge.
	 *
	 * @return string
	 */
	public static function mail_dir() {
		$upload = wp_upload_dir();
		return trailingslashit( $upload['basedir'] ) . 'lw16-mail';
	}

	/**
	 * Dokumentenverzeichnis anlegen, falls es fehlt.
	 *
	 * Angelegt wird es beim Aktivieren. Ein Verzeichnis kann aber auch
	 * später verschwinden – bei einem Umzug, beim Aufräumen des
	 * Upload-Ordners. Wer eine Datei ablegt, die es sonst nirgends mehr
	 * gibt – ein Versandlabel etwa –, prüft das vorher.
	 */
	public static function ensure_docs_dir() {
		self::protect_belege_directory();
	}

	/**
	 * Beleg-Verzeichnis außerhalb des öffentlichen Zugriffs absichern.
	 */
	protected static function protect_belege_directory() {
		foreach ( array( self::belege_dir(), self::docs_dir(), self::models_dir(), self::mail_dir() ) as $dir ) {
			if ( ! file_exists( $dir ) ) {
				wp_mkdir_p( $dir );
			}

			// Apache: direkter Zugriff verbieten.
			$htaccess = trailingslashit( $dir ) . '.htaccess';
			if ( ! file_exists( $htaccess ) ) {
				file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n" ); // phpcs:ignore
			}

			// Verzeichnislisting verhindern.
			$index = trailingslashit( $dir ) . 'index.php';
			if ( ! file_exists( $index ) ) {
				file_put_contents( $index, "<?php // Silence is golden.\n" ); // phpcs:ignore
			}
		}
	}

	/**
	 * Alle Plugin-Tabellen anlegen bzw. per dbDelta aktualisieren.
	 */
	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$p               = $wpdb->prefix . 'lw16_';

		$tables = array();

		// --- Modul 2: Lagerverwaltung -------------------------------------
		$tables[] = "CREATE TABLE {$p}produkte (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			woo_product_id BIGINT UNSIGNED NULL,
			name VARCHAR(255) NOT NULL,
			typ VARCHAR(20) NOT NULL,
			rohmaterial_kategorie VARCHAR(20) NULL,
			basis_einheit VARCHAR(20) NOT NULL DEFAULT 'stueck',
			einkaufseinheit_name VARCHAR(100) NULL,
			einkaufseinheit_umrechnung DECIMAL(14,4) NULL,
			mindestbestand DECIMAL(14,4) NOT NULL DEFAULT 0,
			filament_gramm DECIMAL(14,4) NULL,
			druckzeit_stunden DECIMAL(10,4) NULL,
			verpackung_euro DECIMAL(10,2) NULL,
			zusatzmaterial_euro DECIMAL(10,2) NULL,
			arbeitszeit_minuten DECIMAL(10,2) NULL,
			rabatt_prozent DECIMAL(6,3) NULL,
			erstellt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY woo_product_id (woo_product_id),
			KEY typ (typ),
			KEY rohmaterial_kategorie (rohmaterial_kategorie)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}stueckliste (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			set_id BIGINT UNSIGNED NOT NULL,
			modul_id BIGINT UNSIGNED NOT NULL,
			menge DECIMAL(14,4) NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			KEY set_id (set_id),
			KEY modul_id (modul_id)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}rezeptur (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			modul_id BIGINT UNSIGNED NOT NULL,
			rohmaterial_id BIGINT UNSIGNED NOT NULL,
			menge DECIMAL(14,4) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY modul_id (modul_id),
			KEY rohmaterial_id (rohmaterial_id)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}lagerbestand (
			produkt_id BIGINT UNSIGNED NOT NULL,
			menge DECIMAL(14,4) NOT NULL DEFAULT 0,
			aktualisiert_am DATETIME NOT NULL,
			PRIMARY KEY  (produkt_id)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}lagerbestand_ort (
			produkt_id BIGINT UNSIGNED NOT NULL,
			lagerort_id BIGINT UNSIGNED NOT NULL,
			menge DECIMAL(14,4) NOT NULL DEFAULT 0,
			aktualisiert_am DATETIME NOT NULL,
			PRIMARY KEY  (produkt_id, lagerort_id),
			KEY lagerort_id (lagerort_id)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}lagerorte (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			kuerzel VARCHAR(20) NOT NULL,
			name VARCHAR(255) NOT NULL,
			beschreibung TEXT NULL,
			aktiv TINYINT(1) NOT NULL DEFAULT 1,
			erstellt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY kuerzel (kuerzel)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}pickliste (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			order_id BIGINT UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'offen',
			datei_pfad VARCHAR(255) NULL,
			erstellt_von BIGINT UNSIGNED NULL,
			erstellt_am DATETIME NOT NULL,
			abgeschlossen_am DATETIME NULL,
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY status (status)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}pickliste_pos (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			pickliste_id BIGINT UNSIGNED NOT NULL,
			produkt_id BIGINT UNSIGNED NOT NULL,
			lagerort_id BIGINT UNSIGNED NULL,
			soll_menge DECIMAL(14,4) NOT NULL DEFAULT 0,
			ist_menge DECIMAL(14,4) NULL,
			gepickt TINYINT(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY pickliste_id (pickliste_id),
			KEY produkt_id (produkt_id)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}lagerbewegung (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			produkt_id BIGINT UNSIGNED NOT NULL,
			lagerort_id BIGINT UNSIGNED NULL,
			menge DECIMAL(14,4) NOT NULL,
			typ VARCHAR(20) NOT NULL,
			referenz VARCHAR(191) NULL,
			beleg_id BIGINT UNSIGNED NULL,
			notiz TEXT NULL,
			erstellt_von BIGINT UNSIGNED NULL,
			erstellt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY produkt_id (produkt_id),
			KEY lagerort_id (lagerort_id),
			KEY typ (typ),
			KEY beleg_id (beleg_id),
			KEY erstellt_am (erstellt_am)
		) {$charset_collate};";

		// --- Modul 1: Buchhaltung -----------------------------------------
		$tables[] = "CREATE TABLE {$p}belege (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			belegnummer VARCHAR(50) NULL,
			beleg_jahr SMALLINT UNSIGNED NULL,
			beleg_laufnummer INT UNSIGNED NULL,
			datei_pfad VARCHAR(255) NULL,
			betrag DECIMAL(12,2) NOT NULL DEFAULT 0,
			datum DATE NOT NULL,
			haendler VARCHAR(255) NULL,
			eur_kategorie VARCHAR(100) NULL,
			konto VARCHAR(10) NULL,
			notiz TEXT NULL,
			quelle VARCHAR(20) NOT NULL DEFAULT 'manuell',
			festgeschrieben TINYINT(1) NOT NULL DEFAULT 0,
			festgeschrieben_am DATETIME NULL,
			storniert TINYINT(1) NOT NULL DEFAULT 0,
			storno_von_id BIGINT UNSIGNED NULL,
			storno_grund TEXT NULL,
			hash_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			hash VARCHAR(64) NOT NULL DEFAULT '',
			vorheriger_hash VARCHAR(64) NOT NULL DEFAULT '',
			erstellt_am DATETIME NOT NULL,
			erstellt_von BIGINT UNSIGNED NULL,
			PRIMARY KEY  (id),
			KEY datum (datum),
			KEY eur_kategorie (eur_kategorie),
			KEY konto (konto),
			KEY festgeschrieben (festgeschrieben),
			KEY quelle (quelle),
			KEY beleg_jahr (beleg_jahr),
			KEY belegnummer (belegnummer)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}beleg_lernen (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			haendler_key VARCHAR(120) NOT NULL,
			haendler VARCHAR(255) NOT NULL,
			konto VARCHAR(10) NULL,
			kennung TEXT NULL,
			felder TEXT NULL,
			anzahl INT UNSIGNED NOT NULL DEFAULT 1,
			aktualisiert_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY haendler_key (haendler_key)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}rechnungen (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			order_id BIGINT UNSIGNED NULL,
			order_op_id BIGINT UNSIGNED NULL,
			rechnungsnummer VARCHAR(50) NOT NULL,
			jahr SMALLINT UNSIGNED NOT NULL,
			laufnummer INT UNSIGNED NOT NULL,
			datei_pfad VARCHAR(255) NULL,
			betrag DECIMAL(12,2) NOT NULL DEFAULT 0,
			storniert TINYINT(1) NOT NULL DEFAULT 0,
			storno_von_id BIGINT UNSIGNED NULL,
			storno_grund TEXT NULL,
			hash_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			hash VARCHAR(64) NOT NULL DEFAULT '',
			vorheriger_hash VARCHAR(64) NOT NULL DEFAULT '',
			erstellt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY rechnungsnummer (rechnungsnummer),
			UNIQUE KEY order_id (order_id),
			KEY order_op_id (order_op_id),
			KEY jahr (jahr)
		) {$charset_collate};";

		// --- Modul 3: Loyalty ---------------------------------------------
		$tables[] = "CREATE TABLE {$p}referrals (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			referrer_user_id BIGINT UNSIGNED NOT NULL,
			referrer_guest_id BIGINT UNSIGNED NULL,
			referred_user_id BIGINT UNSIGNED NULL,
			referred_order_id BIGINT UNSIGNED NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			reward_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
			review_grund VARCHAR(255) NULL,
			created_at DATETIME NOT NULL,
			completed_at DATETIME NULL,
			PRIMARY KEY  (id),
			KEY referrer_user_id (referrer_user_id),
			KEY referrer_guest_id (referrer_guest_id),
			KEY referred_user_id (referred_user_id),
			KEY referred_order_id (referred_order_id),
			KEY status (status)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}guest_codes (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			email VARCHAR(190) NOT NULL,
			code VARCHAR(40) NOT NULL,
			first_name VARCHAR(60) NULL,
			claimed_user_id BIGINT UNSIGNED NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			UNIQUE KEY code (code)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}points_ledger (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			order_id BIGINT UNSIGNED NULL,
			points INT NOT NULL DEFAULT 0,
			type VARCHAR(30) NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			notiz VARCHAR(255) NULL,
			available_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY order_id (order_id),
			KEY type (type),
			KEY status (status)
		) {$charset_collate};";

		// --- Modul 4: Produktionsplanung ----------------------------------
		$tables[] = "CREATE TABLE {$p}druckauftrag (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			produkt_id BIGINT UNSIGNED NOT NULL,
			menge DECIMAL(14,4) NOT NULL DEFAULT 1,
			status VARCHAR(20) NOT NULL DEFAULT 'geplant',
			order_referenz VARCHAR(191) NULL,
			erstellt_am DATETIME NOT NULL,
			abgeschlossen_am DATETIME NULL,
			PRIMARY KEY  (id),
			KEY produkt_id (produkt_id),
			KEY status (status)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}produktion_log (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			produkt_id BIGINT UNSIGNED NOT NULL,
			menge DECIMAL(14,4) NOT NULL DEFAULT 1,
			geplante_druckzeit_h DECIMAL(10,4) NULL,
			ist_druckzeit_h DECIMAL(10,4) NULL,
			geplante_arbeitszeit_min DECIMAL(10,2) NULL,
			ist_arbeitszeit_min DECIMAL(10,2) NULL,
			erstellt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY produkt_id (produkt_id),
			KEY erstellt_am (erstellt_am)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}tracking_cache (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			order_id BIGINT UNSIGNED NOT NULL,
			tracking_nummer VARCHAR(100) NOT NULL,
			aktueller_status VARCHAR(100) NULL,
			status_code VARCHAR(20) NULL,
			voraussichtliches_lieferdatum DATE NULL,
			events LONGTEXT NULL,
			letzter_abruf DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY order_nummer (order_id,tracking_nummer),
			KEY order_id (order_id),
			KEY tracking_nummer (tracking_nummer),
			KEY aktueller_status (aktueller_status)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}shipping_labels (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			order_id BIGINT UNSIGNED NOT NULL,
			shipment_no VARCHAR(50) NOT NULL,
			product VARCHAR(20) NOT NULL,
			billing_number VARCHAR(20) NOT NULL,
			filename VARCHAR(191) NOT NULL,
			weight_g INT UNSIGNED NOT NULL DEFAULT 0,
			storniert TINYINT(1) NOT NULL DEFAULT 0,
			kosten_netto DECIMAL(10,2) NULL,
			kosten_info VARCHAR(255) NULL,
			status VARCHAR(12) NOT NULL DEFAULT 'erzeugt',
			status_info VARCHAR(255) NULL,
			ref_key VARCHAR(40) NULL,
			erstellt_am DATETIME NOT NULL,
			storniert_am DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY ref_key (ref_key),
			KEY order_id (order_id),
			KEY shipment_no (shipment_no),
			KEY storniert (storniert)
		) {$charset_collate};";

		// --- Auftragsablauf (Etappe 1) -------------------------------------
		$tables[] = "CREATE TABLE {$p}order_lines (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			order_id BIGINT UNSIGNED NOT NULL,
			line_no INT UNSIGNED NOT NULL,
			item_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			article_id BIGINT UNSIGNED NOT NULL,
			color VARCHAR(60) NOT NULL DEFAULT '',
			qty DECIMAL(12,3) NOT NULL DEFAULT 0,
			set_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			exact TINYINT(1) NOT NULL DEFAULT 1,
			source VARCHAR(10) NOT NULL DEFAULT 'einzeln',
			bom_stand VARCHAR(20) NOT NULL DEFAULT '',
			data LONGTEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY order_line (order_id, line_no),
			KEY article_color (article_id, color)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}order_reservations (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			order_id BIGINT UNSIGNED NOT NULL,
			article_id BIGINT UNSIGNED NOT NULL,
			color VARCHAR(60) NOT NULL DEFAULT '',
			qty_needed DECIMAL(12,3) NOT NULL DEFAULT 0,
			qty_reserved DECIMAL(12,3) NOT NULL DEFAULT 0,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY order_article_color (order_id, article_id, color),
			KEY article_color (article_id, color)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}order_flow (
			order_id BIGINT UNSIGNED NOT NULL,
			assigned_to BIGINT UNSIGNED NULL,
			assigned_at DATETIME NULL,
			vorziehen TINYINT(1) NOT NULL DEFAULT 0,
			montage_aus TINYINT(1) NOT NULL DEFAULT 0,
			montage_am DATETIME NULL,
			montage_von BIGINT UNSIGNED NULL,
			versandart VARCHAR(20) NOT NULL DEFAULT '',
			karton VARCHAR(60) NOT NULL DEFAULT '',
			gewicht_g INT UNSIGNED NOT NULL DEFAULT 0,
			shipped_at DATETIME NULL,
			shipped_by BIGINT UNSIGNED NULL,
			tracking VARCHAR(80) NOT NULL DEFAULT '',
			label_fehler VARCHAR(255) NOT NULL DEFAULT '',
			klaeren VARCHAR(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (order_id),
			KEY assigned_to (assigned_to)
		) {$charset_collate};";

		// --- Modul 6: Kundenbindung ---------------------------------------
		$tables[] = "CREATE TABLE {$p}cart_tracking (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			email VARCHAR(191) NOT NULL,
			user_id BIGINT UNSIGNED NULL,
			cart_snapshot LONGTEXT NULL,
			cart_key CHAR(36) NULL,
			cart_payload LONGTEXT NULL,
			mystery_percent TINYINT UNSIGNED NULL,
			mystery_claimed TINYINT(1) NOT NULL DEFAULT 0,
			erstellt_am DATETIME NOT NULL,
			erinnert_am DATETIME NULL,
			zweite_erinnerung_am DATETIME NULL,
			umgewandelt TINYINT(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY cart_key (cart_key),
			KEY email (email),
			KEY user_id (user_id),
			KEY umgewandelt (umgewandelt)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}wishlist (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			woo_product_id BIGINT UNSIGNED NOT NULL,
			hinzugefuegt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY user_product (user_id, woo_product_id),
			KEY woo_product_id (woo_product_id)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}warteliste (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			produkt_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			article_id BIGINT UNSIGNED NULL,
			email VARCHAR(191) NOT NULL,
			user_id BIGINT UNSIGNED NULL,
			benachrichtigt TINYINT(1) NOT NULL DEFAULT 0,
			bestaetigt TINYINT(1) NOT NULL DEFAULT 1,
			erstellt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY produkt_id (produkt_id),
			KEY article_id (article_id),
			KEY benachrichtigt (benachrichtigt),
			KEY email (email)
		) {$charset_collate};";

		// --- Modul 7: Support & Reporting ---------------------------------
		$tables[] = "CREATE TABLE {$p}tickets (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			order_id BIGINT UNSIGNED NULL,
			betreff VARCHAR(255) NOT NULL,
			nachricht TEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'offen',
			erstellt_am DATETIME NOT NULL,
			beantwortet_am DATETIME NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY order_id (order_id),
			KEY status (status)
		) {$charset_collate};";

		// --- Sicherheit: Audit-Log ----------------------------------------
		// Ereignisprotokoll: alles, was im ERP geschieht, in drei Stufen
		// (normal, attention, critical). Anders als das hashverkettete
		// Änderungsprotokoll dient es dem Betrieb, nicht der Revision, und
		// wird nach Stufe und Alter aufgeräumt.
		$tables[] = "CREATE TABLE {$p}event_log (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			level VARCHAR(12) NOT NULL DEFAULT 'normal',
			area VARCHAR(40) NOT NULL DEFAULT '',
			message VARCHAR(500) NOT NULL,
			context TEXT NULL,
			user_id BIGINT UNSIGNED NULL,
			PRIMARY KEY  (id),
			KEY level_time (level, created_at),
			KEY area (area),
			KEY created_at (created_at)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}audit_log (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NULL,
			aktion VARCHAR(100) NOT NULL,
			objekt_typ VARCHAR(50) NULL,
			objekt_id BIGINT UNSIGNED NULL,
			details LONGTEXT NULL,
			payload_before_json LONGTEXT NULL,
			payload_after_json LONGTEXT NULL,
			grund VARCHAR(255) NULL,
			hash_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			hash VARCHAR(64) NOT NULL DEFAULT '',
			vorheriger_hash VARCHAR(64) NOT NULL DEFAULT '',
			erstellt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY aktion (aktion),
			KEY objekt (objekt_typ, objekt_id),
			KEY erstellt_am (erstellt_am)
		) {$charset_collate};";

		// --- Modul 8: Marktkasse (POS) -----------------------------------
		$tables[] = "CREATE TABLE {$p}kasse_tage (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			markt_name VARCHAR(255) NOT NULL,
			kampagne_id BIGINT UNSIGNED NULL,
			datum DATE NOT NULL,
			kassenbestand_anfang DECIMAL(12,2) NOT NULL DEFAULT 0,
			kassenbestand_ende DECIMAL(12,2) NULL,
			umsatz_gesamt DECIMAL(12,2) NOT NULL DEFAULT 0,
			umsatz_karte DECIMAL(12,2) NULL,
			karte_bank_tx_id BIGINT UNSIGNED NULL,
			notiz TEXT NULL,
			beleg_id BIGINT UNSIGNED NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'offen',
			erstellt_von BIGINT UNSIGNED NULL,
			erstellt_am DATETIME NOT NULL,
			abgeschlossen_am DATETIME NULL,
			PRIMARY KEY  (id),
			KEY datum (datum),
			KEY status (status),
			KEY beleg_id (beleg_id),
			KEY kampagne_id (kampagne_id),
			KEY karte_bank_tx_id (karte_bank_tx_id)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}kasse_positionen (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			tag_id BIGINT UNSIGNED NOT NULL,
			produkt_id BIGINT UNSIGNED NULL,
			article_id BIGINT UNSIGNED NULL,
			artikel_name VARCHAR(255) NOT NULL,
			menge INT NOT NULL DEFAULT 1,
			einzelpreis DECIMAL(12,2) NOT NULL DEFAULT 0,
			betrag DECIMAL(12,2) NOT NULL DEFAULT 0,
			zahlungsart VARCHAR(10) NOT NULL DEFAULT 'bar',
			storniert TINYINT(1) NOT NULL DEFAULT 0,
			erstellt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY tag_id (tag_id),
			KEY produkt_id (produkt_id),
			KEY article_id (article_id),
			KEY storniert (storniert)
		) {$charset_collate};";

		// --- Modul 1: Buchungsjournal (GoBD) ---------------------------------
		$tables[] = "CREATE TABLE {$p}buchungen (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			buchungsnummer VARCHAR(50) NOT NULL,
			jahr SMALLINT UNSIGNED NOT NULL,
			laufnummer INT UNSIGNED NOT NULL,
			buchungsdatum DATE NOT NULL,
			erfasst_am DATETIME NOT NULL,
			typ VARCHAR(20) NOT NULL DEFAULT 'ausgabe',
			betrag DECIMAL(12,2) NOT NULL DEFAULT 0,
			kategorie VARCHAR(100) NOT NULL DEFAULT '',
			beschreibung TEXT NULL,
			referenz_typ VARCHAR(50) NOT NULL DEFAULT '',
			referenz_id BIGINT UNSIGNED NULL,
			storniert TINYINT(1) NOT NULL DEFAULT 0,
			storno_von_id BIGINT UNSIGNED NULL,
			hash_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			hash VARCHAR(64) NOT NULL DEFAULT '',
			vorheriger_hash VARCHAR(64) NOT NULL DEFAULT '',
			erstellt_von BIGINT UNSIGNED NULL,
			PRIMARY KEY  (id),
			KEY jahr (jahr),
			KEY buchungsdatum (buchungsdatum),
			KEY typ (typ),
			KEY referenz (referenz_typ, referenz_id),
			KEY buchungsnummer (buchungsnummer)
		) {$charset_collate};";

		// --- Modul 1: E-Rechnungs-Eingang --------------------------------
		$tables[] = "CREATE TABLE {$p}erechnung_eingang (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			datei_pfad VARCHAR(255) NOT NULL DEFAULT '',
			format VARCHAR(20) NOT NULL DEFAULT '',
			absender_name VARCHAR(255) NULL,
			absender_steuer_id VARCHAR(50) NULL,
			rechnungsnummer_ext VARCHAR(100) NULL,
			betrag DECIMAL(12,2) NOT NULL DEFAULT 0,
			datum DATE NOT NULL,
			xml_inhalt LONGTEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'empfangen',
			beleg_id BIGINT UNSIGNED NULL,
			hash_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			hash VARCHAR(64) NOT NULL DEFAULT '',
			vorheriger_hash VARCHAR(64) NOT NULL DEFAULT '',
			erstellt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY datum (datum),
			KEY beleg_id (beleg_id)
		) {$charset_collate};";

		// --- Modul 1: Kassenbuch (GoBD) ----------------------------------
		$tables[] = "CREATE TABLE {$p}kassenbuch (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			kassenbuchnummer VARCHAR(50) NOT NULL,
			jahr SMALLINT UNSIGNED NOT NULL,
			laufnummer INT UNSIGNED NOT NULL,
			datum DATE NOT NULL,
			beschreibung VARCHAR(255) NOT NULL DEFAULT '',
			einnahme DECIMAL(12,2) NOT NULL DEFAULT 0,
			ausgabe DECIMAL(12,2) NOT NULL DEFAULT 0,
			saldo DECIMAL(12,2) NOT NULL DEFAULT 0,
			beleg_id BIGINT UNSIGNED NULL,
			storniert TINYINT(1) NOT NULL DEFAULT 0,
			storno_von_id BIGINT UNSIGNED NULL,
			hash_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			hash VARCHAR(64) NOT NULL DEFAULT '',
			vorheriger_hash VARCHAR(64) NOT NULL DEFAULT '',
			erstellt_am DATETIME NOT NULL,
			erstellt_von BIGINT UNSIGNED NULL,
			PRIMARY KEY  (id),
			KEY jahr (jahr),
			KEY datum (datum),
			KEY kassenbuchnummer (kassenbuchnummer),
			KEY beleg_id (beleg_id)
		) {$charset_collate};";

		// --- Modul 1: Dauerbuchungen ------------------------------------
		$tables[] = "CREATE TABLE {$p}dauerbuchungen (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			bezeichnung VARCHAR(255) NOT NULL,
			betrag DECIMAL(12,2) NOT NULL DEFAULT 0,
			kategorie VARCHAR(100) NOT NULL DEFAULT '',
			typ VARCHAR(20) NOT NULL DEFAULT 'ausgabe',
			intervall VARCHAR(20) NOT NULL DEFAULT 'monatlich',
			start_datum DATE NOT NULL,
			ende_datum DATE NULL,
			naechste_ausfuehrung DATE NOT NULL,
			letzte_ausfuehrung DATE NULL,
			aktiv TINYINT(1) NOT NULL DEFAULT 1,
			auf_rechnung TINYINT(1) NOT NULL DEFAULT 0,
			erstellt_am DATETIME NOT NULL,
			erstellt_von BIGINT UNSIGNED NULL,
			PRIMARY KEY  (id),
			KEY aktiv (aktiv),
			KEY naechste_ausfuehrung (naechste_ausfuehrung)
		) {$charset_collate};";

		// Fällige Termine von Dauerbuchungen „auf Rechnung warten“: Der Beleg
		// entsteht erst, wenn die echte Rechnung hochgeladen wird (Datei und
		// Betrag gehören in die Hash-Kette und lassen sich nicht nachreichen).
		$tables[] = "CREATE TABLE {$p}dauerbuchung_offen (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			dauerbuchung_id BIGINT UNSIGNED NOT NULL,
			faellig_am DATE NOT NULL,
			bezeichnung VARCHAR(255) NOT NULL DEFAULT '',
			betrag DECIMAL(12,2) NOT NULL DEFAULT 0,
			kategorie VARCHAR(100) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'wartet',
			beleg_id BIGINT UNSIGNED NULL,
			grund VARCHAR(255) NOT NULL DEFAULT '',
			erstellt_am DATETIME NOT NULL,
			erledigt_am DATETIME NULL,
			erledigt_von BIGINT UNSIGNED NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY termin (dauerbuchung_id, faellig_am),
			KEY status (status)
		) {$charset_collate};";

		// --- Modul 1: Anlagenverzeichnis (AfA) --------------------------
		$tables[] = "CREATE TABLE {$p}anlagen (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			anlagennummer VARCHAR(50) NOT NULL,
			jahr SMALLINT UNSIGNED NOT NULL,
			laufnummer INT UNSIGNED NOT NULL,
			bezeichnung VARCHAR(255) NOT NULL,
			anschaffungsdatum DATE NOT NULL,
			anschaffungskosten DECIMAL(12,2) NOT NULL DEFAULT 0,
			nutzungsdauer_jahre INT UNSIGNED NOT NULL DEFAULT 1,
			afa_methode VARCHAR(20) NOT NULL DEFAULT 'linear',
			buchwert DECIMAL(12,2) NOT NULL DEFAULT 0,
			beleg_id BIGINT UNSIGNED NULL,
			kategorie VARCHAR(100) NOT NULL DEFAULT '',
			ausgeschieden TINYINT(1) NOT NULL DEFAULT 0,
			ausgeschieden_am DATE NULL,
			erstellt_am DATETIME NOT NULL,
			erstellt_von BIGINT UNSIGNED NULL,
			PRIMARY KEY  (id),
			KEY anlagennummer (anlagennummer),
			KEY jahr (jahr),
			KEY kategorie (kategorie),
			KEY ausgeschieden (ausgeschieden),
			KEY beleg_id (beleg_id)
		) {$charset_collate};";

		// --- Modul 1: GoBD-Prüfprotokoll ---------------------------------
		// --- Modul 11: Marketing (Kostenstellen) --------------------------
		$tables[] = "CREATE TABLE {$p}kampagnen (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			kostenstelle VARCHAR(20) NOT NULL,
			name VARCHAR(255) NOT NULL,
			typ VARCHAR(20) NOT NULL DEFAULT 'event',
			kanal VARCHAR(100) NULL,
			start_datum DATE NULL,
			ende_datum DATE NULL,
			event_datum DATE NULL,
			event_ende DATE NULL,
			budget_geplant DECIMAL(12,2) NOT NULL DEFAULT 0,
			utm_campaign VARCHAR(100) NULL,
			gutschein_code VARCHAR(50) NULL,
			gefahrene_km DECIMAL(10,1) NOT NULL DEFAULT 0,
			km_beleg_id BIGINT UNSIGNED NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'geplant',
			notiz TEXT NULL,
			erstellt_am DATETIME NOT NULL,
			erstellt_von BIGINT UNSIGNED NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY kostenstelle (kostenstelle),
			KEY typ (typ),
			KEY status (status),
			KEY utm_campaign (utm_campaign),
			KEY gutschein_code (gutschein_code)
		) {$charset_collate};";

		// Zuordnung Beleg zu Kostenstelle: bewusst eine eigene Tabelle. Belege
		// sind nach der Festschreibung unveraenderlich, die Zuordnung ist reine
		// Auswertung und muss auch danach noch korrigierbar bleiben - und ein
		// Beleg kann sich auf mehrere Kostenstellen aufteilen.
		$tables[] = "CREATE TABLE {$p}kampagne_beleg (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			kampagne_id BIGINT UNSIGNED NOT NULL,
			beleg_id BIGINT UNSIGNED NOT NULL,
			anteil_prozent DECIMAL(6,3) NOT NULL DEFAULT 100,
			erstellt_am DATETIME NOT NULL,
			erstellt_von BIGINT UNSIGNED NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY kampagne_beleg (kampagne_id, beleg_id),
			KEY beleg_id (beleg_id)
		) {$charset_collate};";

		// --- Modul 12: Events ---------------------------------------------
		// Die Events selbst sind ein Custom Post Type - oeffentlicher Inhalt
		// mit Titel, Text und Bild. Die Anmeldungen sind Bewegungsdaten und
		// liegen deshalb hier.
		//
		// email ist wie in den uebrigen Tabellen auf 191 Zeichen begrenzt:
		// Laenger passt die Spalte unter utf8mb4 nicht mehr in einen Index.
		//
		// begleiter haelt die Namen der Begleitpersonen als JSON, plaetze die
		// Summe daraus einschliesslich der anmeldenden Person. Die Spalte ist
		// abgeleitet, steht aber trotzdem in der Tabelle: Die Belegung eines
		// Events ist damit eine Summe statt einer Zeilenzahl - und das ist die
		// Zahl, an der die Kapazitaet haengt.
		$tables[] = "CREATE TABLE {$p}event_rsvp (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NULL,
			name VARCHAR(255) NOT NULL,
			email VARCHAR(191) NOT NULL,
			begleiter TEXT NULL,
			plaetze SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			notiz TEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'offen',
			token_hash CHAR(64) NULL,
			token_ablauf DATETIME NULL,
			bestaetigt_am DATETIME NULL,
			abgesagt_am DATETIME NULL,
			erstellt_am DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_email (event_id, email),
			KEY event_status (event_id, status),
			KEY token_hash (token_hash)
		) {$charset_collate};";

		$tables[] = "CREATE TABLE {$p}gobd_pruefung (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			pruef_datum DATETIME NOT NULL,
			jahr SMALLINT UNSIGNED NOT NULL,
			ergebnis VARCHAR(20) NOT NULL DEFAULT 'ok',
			fehler_anzahl INT UNSIGNED NOT NULL DEFAULT 0,
			warn_anzahl INT UNSIGNED NOT NULL DEFAULT 0,
			details LONGTEXT NULL,
			geprueft_von BIGINT UNSIGNED NULL,
			PRIMARY KEY  (id),
			KEY jahr (jahr),
			KEY ergebnis (ergebnis)
		) {$charset_collate};";

		// --- Modul Betrieb ------------------------------------------------
		$tables = array_merge( $tables, \Lindenweg16\Modules\Betrieb\Schema::tables( $p, $charset_collate ) );

		// --- Modul Konfigurator -------------------------------------------
		$tables = array_merge( $tables, \Lindenweg16\Modules\Configurator\Schema::tables( $p, $charset_collate ) );

		// --- Modul AR-Ansicht ---------------------------------------------
		$tables = array_merge( $tables, \Lindenweg16\Modules\ArView\Schema::tables( $p, $charset_collate ) );

		// --- Modul Kurzlinks ----------------------------------------------
		$tables = array_merge( $tables, \Lindenweg16\Modules\Kurzlinks\Schema::tables( $p, $charset_collate ) );

		// --- Modul Newsletter ---------------------------------------------
		$tables = array_merge( $tables, \Lindenweg16\Modules\Newsletter\Schema::tables( $p, $charset_collate ) );

		// --- Modul Redaktionsplan -----------------------------------------
		$tables = array_merge( $tables, \Lindenweg16\Modules\Redaktion\Schema::tables( $p, $charset_collate ) );

		// --- Modul Chat ----------------------------------------------------
		$tables = array_merge( $tables, \Lindenweg16\Modules\Chat\Schema::tables( $p, $charset_collate ) );

		// --- Modul Kontakt ------------------------------------------------
		$tables = array_merge( $tables, \Lindenweg16\Modules\Kontakt\Schema::tables( $p, $charset_collate ) );

		// --- Modul Mailbox ------------------------------------------------
		$tables = array_merge( $tables, \Lindenweg16\Modules\Mailbox\Schema::tables( $p, $charset_collate ) );

		// --- Modul Lager-Hub ----------------------------------------------
		$tables = array_merge( $tables, \Lindenweg16\Modules\Lager\Schema::tables( $p, $charset_collate ) );

		// ERP-Oberfläche: Platten (Arbeitseinheiten der Werkstatt).
		$tables = array_merge( $tables, \Lindenweg16\Erp\Schema::tables( $p, $charset_collate ) );

		// Migration: Die Druck-Warteschlange hiess zunächst DHL-spezifisch.
		// Muss vor dbDelta laufen – sonst legt dbDelta die neuen, leeren
		// Tabellen an und die alten mit den Daten blieben ungenutzt liegen.
		self::maybe_rename_print_queue_tables();

		// Migration: tracking_cache von einer Sendung je Bestellung auf
		// mehrere. Vor dbDelta, das einen bestehenden Index nie entfernt und
		// den neuen gleichnamigen Schlüssel order_id sonst nicht anlegen kann.
		self::maybe_allow_several_parcels();

		// Migration: Rechnungen zu ERP-Aufträgen haben keine Shop-Bestellung.
		// dbDelta ändert NOT NULL nicht zuverlässig, deshalb hier von Hand.
		self::maybe_allow_order_op_invoices();

		foreach ( $tables as $sql ) {
			dbDelta( $sql );
		}

		// Jedes gültige Label bekommt seine Zeile in der Sendungsverfolgung.
		self::backfill_parcels();

		// Lagerführung der Sets festschreiben und alte Set-Abgänge auf die Module umbuchen (einmalig).
		self::maybe_migrate_set_stock();

		// Änderungsmarken des Lager-Hubs für vorhandene Artikel, Rolle des Hub-Zugangs.
		\Lindenweg16\Modules\Lager\Schema::seed();
		\Lindenweg16\Modules\Lager\Einstellungen::ensure_role();

		// Startlinks der Kurzlinks (nur wenn es noch keine gibt).
		\Lindenweg16\Modules\Kurzlinks\Links::seed_defaults();

		// Startwerte der Kalkulationsannahmen (nur wenn noch keine vorhanden).
		\Lindenweg16\Modules\Betrieb\CalcSettings::seed_defaults();
		\Lindenweg16\Modules\Betrieb\CalcSettings::seed_price_tiers();

		// Migration: Bestehende Daten mit Hash-Ketten versehen (einmalig).
		self::maybe_backfill_hashes();

		// Migration: Altbelege auf den Kontenrahmen heben.
		self::maybe_backfill_konten();

		// Migration: Tabellen entfernter Funktionen abräumen.
		self::drop_removed_tables();

		// Migration: DHL-Zugangsdaten auf getrennte Sandbox-/Live-Felder heben.
		self::maybe_migrate_dhl_credentials();

		// Migration: slicing_profiles von einem Profil je Material auf eines
		// je Material+Farbe umstellen.
		self::maybe_replace_slicing_profile_unique_key();
	}

	/**
	 * DB_VERSION 71: Lagerführung der Sets einmalig festschreiben und
	 * Set-Abgänge aus ERP-Aufträgen auf die Module umbuchen.
	 */
	protected static function maybe_migrate_set_stock() {
		if ( get_option( 'lw16_set_stock_migrated' ) ) {
			return;
		}

		try {
			$result = \Lindenweg16\Modules\Betrieb\SetStock::migrate();
			update_option( 'lw16_set_stock_migrated', current_time( 'mysql', true ), false );
			\Lindenweg16\Core\Log::attention( 'lager', sprintf( 'Lagerführung der Sets: %d festgeschrieben, %d Set-Abgänge auf die Module umgebucht', $result['gesetzt'], $result['umgebucht'] ) );
		} catch ( \Throwable $e ) {
			\Lindenweg16\Core\Log::error( 'lager', 'Lagerführung der Sets nicht festgeschrieben: ' . $e->getMessage() );
		}
	}

	/**
	 * DB_VERSION 70: Rechnungen zu ERP-Aufträgen haben keine Shop-Bestellung,
	 * order_id muss dafür leer bleiben dürfen. Mehrere leere Werte verträgt
	 * der eindeutige Schlüssel order_id.
	 */
	protected static function maybe_allow_order_op_invoices() {
		global $wpdb;

		$table = $wpdb->prefix . 'lw16_rechnungen';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		$col = $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM {$table} WHERE Field = %s", 'order_id' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $col && 'NO' === (string) $col->Null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Spaltenname von MySQL.
			$wpdb->query( "ALTER TABLE {$table} MODIFY order_id BIGINT UNSIGNED NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * DB_VERSION 66: Der eindeutige Schlüssel order_id von tracking_cache
	 * erlaubte nur eine Sendung je Bestellung; das zweite Paket wurde nie
	 * verfolgt. Er geht hier, dbDelta legt danach order_nummer
	 * (Bestellung + Sendungsnummer) und einen einfachen Index order_id an.
	 */
	protected static function maybe_allow_several_parcels() {
		global $wpdb;

		$table = $wpdb->prefix . 'lw16_tracking_cache';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		$index = $wpdb->get_row( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", 'order_id' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $index && 0 === (int) $index->Non_unique ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Spaltenname von MySQL.
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX order_id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Zeilen der Sendungsverfolgung für gültige Labels nachtragen, die noch
	 * keine haben – vor DB_VERSION 66 bekam nur das erste Label einer
	 * Bestellung eine. Mehrfach ausführbar: Vorhandenes bleibt unberührt.
	 */
	public static function backfill_parcels() {
		global $wpdb;

		$t = $wpdb->prefix . 'lw16_tracking_cache';
		$l = $wpdb->prefix . 'lw16_shipping_labels';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $l ) ) !== $l ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nur Tabellennamen.
		$wpdb->query(
			"INSERT INTO {$t} (order_id, tracking_nummer, aktueller_status, events, letzter_abruf)
			 SELECT DISTINCT l.order_id, l.shipment_no, '', '[]', NULL
			 FROM {$l} l
			 LEFT JOIN {$t} t ON t.order_id = l.order_id AND t.tracking_nummer = l.shipment_no
			 WHERE l.storniert = 0 AND l.status = 'erzeugt' AND l.shipment_no <> '' AND t.id IS NULL"
		);
	}

	/**
	 * DB_VERSION 32: slicing_profiles hatte bisher einen eindeutigen
	 * Schlüssel material+printer_model - nur ein Profil (und damit eine
	 * Farbe) je Material war möglich. dbDelta legt die neue Spalte "color"
	 * zwar automatisch an, entfernt aber nie von sich aus einen
	 * bestehenden Index; ohne diesen Schritt bliebe der alte, zu enge
	 * Schlüssel bestehen und ein zweites Profil desselben Materials in
	 * einer anderen Farbe ließe sich nicht anlegen.
	 */
	protected static function maybe_replace_slicing_profile_unique_key() {
		global $wpdb;

		$table = $wpdb->prefix . 'lw16_slicing_profiles';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return;
		}

		$has_old_index = $wpdb->get_var(
			$wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", 'material_printer' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( $has_old_index ) {
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX material_printer" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Die früher einzigen DHL-Zugangsdaten (dhl_versand_api_key/api_secret/
	 * user/password) galten für Sandbox und Live gleichermaßen – das war
	 * der Grund für das Problem, das zu dieser Trennung geführt hat: Ein
	 * Live-Login an der Sandbox (oder umgekehrt) scheitert mit
	 * „invalid_grant". Wer schon Werte eingetragen hatte, hat damit fast
	 * immer den Live-Zugang gemeint – die Sandbox hat einen von DHL
	 * öffentlich dokumentierten festen Testzugang für Benutzer/Passwort,
	 * den niemand von Hand eintippt. Die alten Werte bleiben zusätzlich
	 * unangetastet stehen, falls doch etwas anderes gemeint war.
	 */
	protected static function maybe_migrate_dhl_credentials() {
		$alt = get_option( Settings::OPTION, array() );

		if ( ! is_array( $alt ) || empty( $alt['dhl_versand_api_key'] ) ) {
			return;
		}

		if ( ! empty( $alt['dhl_versand_live_api_key'] ) ) {
			return; // Schon migriert oder schon eigens gepflegt.
		}

		$alt['dhl_versand_live_api_key']    = $alt['dhl_versand_api_key'];
		$alt['dhl_versand_live_api_secret'] = isset( $alt['dhl_versand_api_secret'] ) ? $alt['dhl_versand_api_secret'] : '';
		$alt['dhl_versand_live_user']       = isset( $alt['dhl_versand_user'] ) ? $alt['dhl_versand_user'] : '';
		$alt['dhl_versand_live_password']   = isset( $alt['dhl_versand_password'] ) ? $alt['dhl_versand_password'] : '';

		update_option( Settings::OPTION, $alt );
	}

	/**
	 * Die Druck-Warteschlange hiess zunächst dhl_print_printers/
	 * dhl_print_jobs – sie war nur für DHL-Versandlabels gedacht. Seitdem
	 * trägt sie auch Artikel- und Lagerplatz-Etiketten, deshalb die
	 * generischen Namen print_queue_printers/print_queue_jobs.
	 *
	 * Ein RENAME TABLE statt eines neuen dbDelta-Anlegens, damit
	 * registrierte Drucker (samt Token) und bereits wartende Jobs eines
	 * bestehenden Systems erhalten bleiben – niemand soll seinen
	 * Raspberry Pi neu einrichten müssen, nur weil die Tabelle umbenannt
	 * wurde.
	 */
	protected static function maybe_rename_print_queue_tables() {
		global $wpdb;

		$umbenennen = array(
			$wpdb->prefix . 'lw16_dhl_print_printers' => $wpdb->prefix . 'lw16_print_queue_printers',
			$wpdb->prefix . 'lw16_dhl_print_jobs'     => $wpdb->prefix . 'lw16_print_queue_jobs',
		);

		foreach ( $umbenennen as $alt => $neu ) {
			$alt_da = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $alt ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$neu_da = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $neu ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			if ( $alt_da && ! $neu_da ) {
				$wpdb->query( "RENAME TABLE {$alt} TO {$neu}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * Tabellen, die zu entfernten Funktionen gehören, abräumen.
	 *
	 * dbDelta löscht nie – ohne diesen Schritt bliebe eine Tabelle stehen,
	 * die kein Code mehr liest oder schreibt. Betroffen sind ausdrücklich
	 * keine Buchhaltungsdaten, deren Aufbewahrung die GoBD verlangt.
	 */
	protected static function drop_removed_tables() {
		global $wpdb;

		// DB_VERSION 8: Zugversuche wurden ersatzlos entfernt.
		$table = $wpdb->prefix . 'lw16_tensile_tests';
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Belege ohne Kontonummer aus ihrer alten Freitext-Kategorie ableiten.
	 *
	 * `eur_kategorie` bleibt dabei unangetastet: Das Feld steckt in der
	 * Hash-Kette, ein Überschreiben würde jede Prüfung der Belegkette
	 * scheitern lassen. Die Kontonummer kommt daneben.
	 */
	protected static function maybe_backfill_konten() {
		global $wpdb;

		$table = $wpdb->prefix . 'lw16_belege';

		$has_col = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'konto'",
			DB_NAME,
			$table
		) );
		if ( ! $has_col ) {
			return;
		}

		foreach ( \Lindenweg16\Modules\Accounting\Kontenrahmen::legacy_map() as $kategorie => $konto ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$table} SET konto = %s WHERE (konto IS NULL OR konto = '') AND eur_kategorie = %s", // phpcs:ignore
				$konto,
				$kategorie
			) );
		}
	}

	/**
	 * Bestehende Datensätze (vor DB_VERSION 4) nachträglich mit Hashes versehen.
	 */
	protected static function maybe_backfill_hashes() {
		if ( (int) get_option( self::DB_VERSION_OPTION ) >= 4 ) {
			return; // Bereits migriert.
		}

		global $wpdb;

		// Belege: Belegnummern nachträglich vergeben.
		$belege_table = $wpdb->prefix . 'lw16_belege';
		$has_col = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'belegnummer'",
			DB_NAME,
			$belege_table
		) );
		if ( $has_col ) {
			$unmigrated = $wpdb->get_results(
				"SELECT id, datum FROM {$belege_table} WHERE (belegnummer IS NULL OR belegnummer = '') ORDER BY id ASC", // phpcs:ignore
				ARRAY_A
			);
			$counters = array();
			foreach ( $unmigrated as $row ) {
				$jahr = (int) substr( $row['datum'], 0, 4 );
				if ( ! $jahr ) {
					$jahr = (int) gmdate( 'Y' );
				}
				if ( ! isset( $counters[ $jahr ] ) ) {
					$counters[ $jahr ] = (int) $wpdb->get_var( $wpdb->prepare(
						"SELECT COALESCE(MAX(beleg_laufnummer), 0) FROM {$belege_table} WHERE beleg_jahr = %d", // phpcs:ignore
						$jahr
					) );
				}
				$counters[ $jahr ]++;
				$wpdb->update(
					$belege_table,
					array(
						'belegnummer'      => Calc::belegnummer( $jahr, $counters[ $jahr ] ),
						'beleg_jahr'       => $jahr,
						'beleg_laufnummer' => $counters[ $jahr ],
					),
					array( 'id' => (int) $row['id'] )
				);
			}
		}

		// Hash-Ketten für alle Tabellen nachträglich berechnen.
		$tables_to_hash = array(
			'belege'     => $wpdb->prefix . 'lw16_belege',
			'rechnungen' => $wpdb->prefix . 'lw16_rechnungen',
			'audit_log'  => $wpdb->prefix . 'lw16_audit_log',
		);

		foreach ( $tables_to_hash as $key => $table ) {
			$hash_col = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'hash'",
				DB_NAME,
				$table
			) );
			if ( ! $hash_col ) {
				continue;
			}
			$rows = $wpdb->get_results(
				"SELECT * FROM {$table} WHERE hash = '' OR hash IS NULL ORDER BY id ASC", // phpcs:ignore
				ARRAY_A
			);
			$prev_hash = '';
			// Finde den letzten vorhandenen Hash (falls teilweise migriert).
			$last = $wpdb->get_var( "SELECT hash FROM {$table} WHERE hash != '' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore
			if ( $last ) {
				$prev_hash = $last;
			}
			foreach ( $rows as $row ) {
				$hash = HashChain::compute( $key, $row, $prev_hash );
				$wpdb->update( $table, array( 'hash' => $hash, 'vorheriger_hash' => $prev_hash ), array( 'id' => (int) $row['id'] ) );
				$prev_hash = $hash;
			}
		}
	}
}
