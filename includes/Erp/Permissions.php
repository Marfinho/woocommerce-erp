<?php
/**
 * Feingranulare Rechte der ERP-Oberfläche.
 *
 * Die sechs Betrieb-Rechte aus AccessProfiles sind grob: „Stammdaten
 * ändern“ öffnet zugleich Artikel, Konfigurator, Kapazität, Drucker,
 * Kontakte und Material. Für die eigene Oberfläche braucht es feinere
 * Schalter, die sich pro Person setzen lassen – wer Versand packt, muss
 * nicht an die Kontakte.
 *
 * Jedes feine Recht nennt deshalb, welche der sechs alten Rechte es
 * voraussetzt (`caps`). Beim Speichern werden diese Rechte am Nutzer
 * nachgeführt, damit die bestehenden Seiten im wp-admin weiter
 * funktionieren. Umgekehrt gilt: Was nicht in `caps` steht, kann das alte
 * Backend nicht trennen – diese Rechte tragen deshalb den Geltungsbereich
 * `phase2`, bis es dafür eigene Seiten gibt.
 *
 * Geltungsbereich (`scope`):
 *
 * - `page`   – schaltet eine Seite frei; wird beim Aufruf geprüft.
 * - `cap`    – wirkt über ein altes Recht auch innerhalb der Seiten
 *              (z. B. Kosten ausblenden).
 * - `phase2` – wird gespeichert und angezeigt, aber erst von nativen
 *              ERP-Seiten durchgesetzt.
 * - `full`   – Reserve für Module, die nur Vollzugriff kennen; zurzeit
 *              ungenutzt, seit jedes Modul ein eigenes Recht hat.
 *
 * Die Klasse ist frei von Datenbank und WordPress, damit die Zuordnung
 * prüfbar ist.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Rechtekatalog, Vorlagen und Normalisierung.
 */
class Permissions {

	const SCOPE_PAGE   = 'page';
	const SCOPE_CAP    = 'cap';
	const SCOPE_PHASE2 = 'phase2';
	const SCOPE_FULL   = 'full';

	/**
	 * Bereiche in der Reihenfolge der Oberfläche.
	 *
	 * @return array Kennung => Titel.
	 */
	public static function groups() {
		return array(
			'verkauf'    => __( 'Verkauf', 'lindenweg16' ),
			'fertigung'  => __( 'Fertigung', 'lindenweg16' ),
			'lager'      => __( 'Lager', 'lindenweg16' ),
			'finanzen'   => __( 'Finanzen', 'lindenweg16' ),
			'verwaltung' => __( 'Verwaltung', 'lindenweg16' ),
		);
	}

	/**
	 * Einzelnes Recht definieren.
	 *
	 * @param string $group    Bereich.
	 * @param string $label    Beschriftung.
	 * @param string $hint     Erklärung in einem Satz.
	 * @param array  $caps     Alte Betrieb-Rechte, die es voraussetzt.
	 * @param string $scope    Geltungsbereich.
	 * @param array  $requires Andere feine Rechte, ohne die es nichts nützt.
	 * @return array
	 */
	protected static function def( $group, $label, $hint, array $caps, $scope, array $requires = array() ) {
		return array(
			'group'    => $group,
			'label'    => $label,
			'hint'     => $hint,
			'caps'     => $caps,
			'scope'    => $scope,
			'requires' => $requires,
		);
	}

	/**
	 * Der vollständige Katalog.
	 *
	 * @return array Schlüssel => Definition.
	 */
	public static function catalog() {
		$capture    = 'lw16_capture';
		$production = 'lw16_manage_production';
		$reports    = 'lw16_view_reports';
		$costs      = 'lw16_view_costs';
		$settings   = 'lw16_manage_settings';
		$users      = 'lw16_manage_users';

		$page  = self::SCOPE_PAGE;
		$cap   = self::SCOPE_CAP;
		$later = self::SCOPE_PHASE2;

		return array(
			// Verkauf.
			'verkauf.shop_orders'     => self::def( 'verkauf', __( 'Shop-Bestellungen', 'lindenweg16' ), __( 'WooCommerce-Bestellungen ansehen und bearbeiten. Braucht zusätzlich die WordPress-Rolle „Shop-Manager“.', 'lindenweg16' ), array(), $page ),
			'verkauf.shop_orders.status' => self::def( 'verkauf', __( 'Shop-Bestellung: Status und Notizen', 'lindenweg16' ), __( 'Status einer Shop-Bestellung ändern, Notizen anlegen und an den Kunden schicken (löst eine E-Mail aus).', 'lindenweg16' ), array(), $cap, array( 'verkauf.shop_orders' ) ),
			'verkauf.shop_orders.erstatten' => self::def( 'verkauf', __( 'Shop-Bestellung erstatten', 'lindenweg16' ), __( 'Geld zurückgeben: ganz oder teilweise erstatten, wahlweise über den Zahlungsanbieter und mit Lagerrückbuchung. Gibt Geld heraus – nur vertrauenswürdigen Personen geben.', 'lindenweg16' ), array(), $cap, array( 'verkauf.shop_orders' ) ),
			'verkauf.shop_products'   => self::def( 'verkauf', __( 'Shop-Produkte', 'lindenweg16' ), __( 'Produkte im Shop pflegen. Braucht zusätzlich die WordPress-Rolle „Shop-Manager“.', 'lindenweg16' ), array(), $page ),
			'verkauf.orders'          => self::def( 'verkauf', __( 'Aufträge', 'lindenweg16' ), __( 'Betriebsaufträge zu Bestellungen: offene Aufträge, Positionen, Status.', 'lindenweg16' ), array( $production ), $page ),
			'verkauf.orders.status'   => self::def( 'verkauf', __( 'Auftragsstatus ändern', 'lindenweg16' ), __( 'Aufträge bestätigen, stornieren oder fertigmelden.', 'lindenweg16' ), array( $production ), $cap, array( 'verkauf.orders' ) ),
			'verkauf.versand'         => self::def( 'verkauf', __( 'Versand', 'lindenweg16' ), __( 'Picken, packen, Versandstatus.', 'lindenweg16' ), array( $capture ), $page ),
			'verkauf.versandmonitor'  => self::def( 'verkauf', __( 'Versandmonitor', 'lindenweg16' ), __( 'Nur ansehen: erzeugte DHL-Labels, Trackingstatus aus dem Cache und Auffälligkeiten.', 'lindenweg16' ), array( $capture ), $page, array( 'verkauf.versand' ) ),
			'verkauf.picken'          => self::def( 'verkauf', __( 'Picklisten abarbeiten', 'lindenweg16' ), __( 'Native Seite: offene Picklisten ansehen, Positionen entnehmen und abhaken.', 'lindenweg16' ), array( $capture ), $page ),
			'verkauf.versand.etikett' => self::def( 'verkauf', __( 'Versandetiketten erzeugen', 'lindenweg16' ), __( 'DHL-Etiketten kaufen und drucken – kostet Geld.', 'lindenweg16' ), array( $capture ), $cap, array( 'verkauf.versand' ) ),
			'verkauf.versand.beilagen' => self::def( 'verkauf', __( 'Beileger einstellen', 'lindenweg16' ), __( 'Festlegen, was zu einer Bestellung in den Karton muss (Danke-Zettel, Anleitungen, Montageset) – gilt sofort für alle beim Kommissionieren.', 'lindenweg16' ), array( $settings ), $cap, array( 'verkauf.versand' ) ),
			'verkauf.kontakte'        => self::def( 'verkauf', __( 'Kontakte / B2B', 'lindenweg16' ), __( 'Geschäftskunden, Lieferanten, Konditionen.', 'lindenweg16' ), array( $production ), $page ),
			'verkauf.loyalty'         => self::def( 'verkauf', __( 'Loyalty', 'lindenweg16' ), __( 'Kundenbindung und Guthaben.', 'lindenweg16' ), array( 'lw16_mod_loyalty' ), $page ),
			'verkauf.loyalty.regeln'  => self::def( 'verkauf', __( 'Loyalty-Regeln einstellen', 'lindenweg16' ), __( 'Punkte je Euro, Bonuspunkte und Aktionen festlegen – gilt sofort für alle Kunden.', 'lindenweg16' ), array( 'lw16_mod_loyalty', $settings ), $cap, array( 'verkauf.loyalty' ) ),
			'verkauf.kasse'           => self::def( 'verkauf', __( 'Kasse', 'lindenweg16' ), __( 'Verkauf vor Ort.', 'lindenweg16' ), array( 'lw16_mod_kasse' ), $page ),
			'verkauf.marketing'       => self::def( 'verkauf', __( 'Marketing', 'lindenweg16' ), __( 'Kampagnen und Auswertung.', 'lindenweg16' ), array( 'lw16_mod_marketing' ), $page ),
			'verkauf.besucher'        => self::def( 'verkauf', __( 'Besucher', 'lindenweg16' ), __( 'Sehen, wie viele Besucher gerade auf der Website sind, wann viel los ist und wie sie sich bewegen – anonym, ohne Cookie.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.kurzlinks'       => self::def( 'verkauf', __( 'Kurzlinks', 'lindenweg16' ), __( 'Feste Adressen für Printmaterial verwalten, Aufrufe und Bestellungen nach Herkunft sehen.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.redaktion'       => self::def( 'verkauf', __( 'Redaktionsplan', 'lindenweg16' ), __( 'Beiträge für Instagram planen, freigeben und zum Termin veröffentlichen; Instagram verbinden.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.newsletter'      => self::def( 'verkauf', __( 'Newsletter-Sendungen', 'lindenweg16' ), __( 'Alle Newsletter-Sendungen mit Status und Fortschritt sehen und das nächste Paket sofort senden.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.newsletter.neu'          => self::def( 'verkauf', __( 'Neue Sendung', 'lindenweg16' ), __( 'Newsletter schreiben, Vorschau prüfen, Testmail senden und den Versand starten.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.newsletter.empfaenger'    => self::def( 'verkauf', __( 'Newsletter-Empfänger', 'lindenweg16' ), __( 'Abonnenten mit Segment und Datum der Bestätigung sehen, exportieren und abmelden.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.newsletter.auswertung'    => self::def( 'verkauf', __( 'Newsletter-Auswertung', 'lindenweg16' ), __( 'Versand und Umsatz je Sendung über die UTM-Kennung sehen.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.newsletter.einstellungen' => self::def( 'verkauf', __( 'Newsletter-Einstellungen', 'lindenweg16' ), __( 'Absender, Rücklaufadresse und Mailserver für den Newsletter einstellen. Enthält Zugangsdaten – nur vertrauenswürdigen Personen geben.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.chat'            => self::def( 'verkauf', __( 'Chat', 'lindenweg16' ), __( 'Chats mit Besuchern der Website lesen, beantworten und löschen sowie den Chat einstellen. Enthält Namen, Mailadressen und Bestellungen.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.kontaktanfragen' => self::def( 'verkauf', __( 'Kontaktanfragen', 'lindenweg16' ), __( 'Nachrichten aus dem Kontaktformular der Website lesen, als erledigt markieren und löschen. Enthält Namen und Mailadressen von Besuchern.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.mailversand'     => self::def( 'verkauf', __( 'Shop-Mails (Versand)', 'lindenweg16' ), __( 'Festlegen, über welches Postfach der Shop seine Mails sendet, Testmail senden, letzte Fehler sehen. Enthält Zugriff auf Mailzugänge – nur vertrauenswürdigen Personen geben.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.affiliates'      => self::def( 'verkauf', __( 'Affiliates', 'lindenweg16' ), __( 'Influencer mit eigenem Rabattcode anlegen, Umsatz und Provision je Partner sehen.', 'lindenweg16' ), array( 'manage_woocommerce' ), $page ),
			'verkauf.affiliates.auszahlen' => self::def( 'verkauf', __( 'Affiliate-Provision auszahlen', 'lindenweg16' ), __( 'Eine Auszahlung an einen Affiliate festhalten (das Geld überweist du selbst). Zahlt Geld aus – nur vertrauenswürdigen Personen geben.', 'lindenweg16' ), array( 'manage_woocommerce' ), $cap, array( 'verkauf.affiliates' ) ),
			'verkauf.angebote'        => self::def( 'verkauf', __( 'Angebote', 'lindenweg16' ), __( 'Angebote für Händler und Sonderanfertigungen schreiben, als PDF verschicken und angenommene Angebote in einen Auftrag umwandeln. Mit „Aufträge“ auch vor Ort verkaufen und die Rechnung schreiben.', 'lindenweg16' ), array( $production ), $page ),
			'verkauf.reklamationen'   => self::def( 'verkauf', __( 'Reklamationen & Retouren', 'lindenweg16' ), __( 'Reklamationen und Rücksendungen als Fall mit Status führen, Ware zurück ins Lager oder in den Ausschuss buchen, Gründe auswerten.', 'lindenweg16' ), array( $capture ), $page ),
			'verkauf.nachkauf'        => self::def( 'verkauf', __( 'Nachkauf', 'lindenweg16' ), __( 'Bestellrhythmus von Händlern und Stammkunden: wer bald wieder bestellt, wer wegzubleiben droht – mit Mailvorschlag und Nachbestell-Link.', 'lindenweg16' ), array( $production ), $page ),

			// Fertigung.
			'fertigung.workflow'      => self::def( 'fertigung', __( 'Workflow: Platten abarbeiten', 'lindenweg16' ), __( 'Den Auftragsablauf sehen, Platten rüsten, drucken, per QR-Code am Handy bearbeiten und die Ist-Menge melden.', 'lindenweg16' ), array( $capture ), $page ),
			'fertigung.workflow.plan' => self::def( 'fertigung', __( 'Workflow: Plan freigeben', 'lindenweg16' ), __( 'Aus dem Bedarf Platten und Dateien erzeugen, Etiketten drucken, Platten abbrechen, Etikett und Hochrechnung einstellen.', 'lindenweg16' ), array( $production ), $cap, array( 'fertigung.workflow' ) ),
			'fertigung.artikel'       => self::def( 'fertigung', __( 'Artikel & Revisionen', 'lindenweg16' ), __( 'Artikel, Revisionen und Stücklisten.', 'lindenweg16' ), array( $production ), $page ),
			'fertigung.verpackung'    => self::def( 'fertigung', __( 'Verpackungsetiketten', 'lindenweg16' ), __( 'A6-Etiketten für Modulkartons und Set-Boxen drucken. Texte und EAN ändern braucht zusätzlich „Stammdaten ändern“.', 'lindenweg16' ), array( $production ), $page ),
			'fertigung.konfigurator'  => self::def( 'fertigung', __( 'Konfigurator', 'lindenweg16' ), __( 'Produktkonfigurator pflegen.', 'lindenweg16' ), array( $production ), $page ),
			'fertigung.sollist'       => self::def( 'fertigung', __( 'Soll gegen Ist', 'lindenweg16' ), __( 'Gestempelte Druck- und Rüstzeiten gegen die Planzeiten. Planzeit übernehmen braucht zusätzlich „Stammdaten ändern“, die Marge „Preise, Kosten und Löhne sehen“.', 'lindenweg16' ), array( $production ), $page ),
			'fertigung.tagesplan'     => self::def( 'fertigung', __( 'Tagesplan', 'lindenweg16' ), __( 'Was heute auf welchem Drucker läuft, welche Platten in die Nacht gehören und was am Tag zu bestücken ist.', 'lindenweg16' ), array( $production ), $page ),
			'fertigung.nachtschicht'  => self::def( 'fertigung', __( 'Nachtschicht-Planer', 'lindenweg16' ), __( 'Vorschlag, welche freigegebene Platte heute Abend auf welchen Drucker kommt – nach AMS-Belegung, Nachtfenster und Dringlichkeit; Push vor dem Feierabend.', 'lindenweg16' ), array( $production ), $page ),
			'fertigung.kapazitaet'    => self::def( 'fertigung', __( 'Kapazität', 'lindenweg16' ), __( 'Auslastung und Planung.', 'lindenweg16' ), array( $production ), $page ),
			'fertigung.qualitaet'     => self::def( 'fertigung', __( 'Qualität', 'lindenweg16' ), __( 'Chargen, Prüfungen, Reklamationen.', 'lindenweg16' ), array( $capture ), $page ),
			'fertigung.druckjournal'  => self::def( 'fertigung', __( 'Druckjournal', 'lindenweg16' ), __( 'Drucke protokollieren und nachsehen.', 'lindenweg16' ), array( $capture ), $page ),
			'fertigung.drucker'       => self::def( 'fertigung', __( '3D-Drucker & Wartung', 'lindenweg16' ), __( 'Geräte, Stundensätze, Wartung.', 'lindenweg16' ), array( $production ), $page ),
			'fertigung.bambu'         => self::def( 'fertigung', __( 'Bambu-Lab-Drucker', 'lindenweg16' ), __( 'Live-Anbindung der Drucker.', 'lindenweg16' ), array( $capture ), $page ),
			'fertigung.druckfarm'     => self::def( 'fertigung', __( 'Druckfarm', 'lindenweg16' ), __( 'Live-Status für die Werkstatt-Anzeige.', 'lindenweg16' ), array( $capture ), $page ),
			'fertigung.produktion'    => self::def( 'fertigung', __( 'Produktion', 'lindenweg16' ), __( 'Produktionsmodul.', 'lindenweg16' ), array( 'lw16_mod_produktion' ), $page ),
			'fertigung.auftraege.start' => self::def( 'fertigung', __( 'Aufträge starten und fertigmelden', 'lindenweg16' ), __( 'Druck- und Fertigungsaufträge buchen.', 'lindenweg16' ), array( $capture ), $cap ),
			'fertigung.stammdaten.edit' => self::def( 'fertigung', __( 'Stammdaten ändern', 'lindenweg16' ), __( 'Artikel, Stücklisten und Drucker anlegen und ändern – nicht nur ansehen.', 'lindenweg16' ), array( $production ), $cap, array( 'fertigung.artikel' ) ),

			// Lager.
			'lager.bestand'           => self::def( 'lager', __( 'Lager', 'lindenweg16' ), __( 'Bestände ansehen.', 'lindenweg16' ), array( $capture ), $page ),
			'lager.scannen'           => self::def( 'lager', __( 'Scannen', 'lindenweg16' ), __( 'Native Seite: Codes scannen (Kamera oder Handscanner) und sehen, was dort liegt.', 'lindenweg16' ), array( $capture ), $page ),
			'lager.lagerplaetze'      => self::def( 'lager', __( 'Lagerplätze & Picklisten', 'lindenweg16' ), __( 'Fächer, Fertigung und Picklisten.', 'lindenweg16' ), array( $capture ), $page ),
			'lager.material'          => self::def( 'lager', __( 'Material', 'lindenweg16' ), __( 'Filament und Zukaufteile.', 'lindenweg16' ), array( $production ), $page ),
			'lager.einkauf'           => self::def( 'lager', __( 'Einkauf', 'lindenweg16' ), __( 'Nachbestellen und Wareneingang: Bestellungen anlegen, eingegangene Ware buchen. Der Wareneingang erhöht den Bestand und braucht zusätzlich das Recht zum Lagerbuchen.', 'lindenweg16' ), array( $production ), $page ),
			'lager.bedarf'            => self::def( 'lager', __( 'Bedarf', 'lindenweg16' ), __( 'Bedarfsplanung und Nachbestellung.', 'lindenweg16' ), array( $production ), $page ),
			'lager.buchen'            => self::def( 'lager', __( 'Bestand buchen und korrigieren', 'lindenweg16' ), __( 'Zu- und Abgänge buchen, Inventurdifferenzen korrigieren – auch beim Scannen und in der mobilen Erfassung.', 'lindenweg16' ), array( $capture ), $cap, array( 'lager.bestand' ) ),
			'lager.inventur'          => self::def( 'lager', __( 'Inventur', 'lindenweg16' ), __( 'Inventur zum Stichtag anlegen und zählen (auch am Handy). Den Bestandswert sieht nur, wer auch „Preise, Kosten und Löhne sehen“ hat.', 'lindenweg16' ), array( $capture ), $page, array( 'lager.bestand' ) ),
			'lager.inventur.abschliessen' => self::def( 'lager', __( 'Inventur abschließen', 'lindenweg16' ), __( 'Eine Inventur abschließen: Alle Zähldifferenzen werden als Korrektur gebucht. Ändert den Bestand.', 'lindenweg16' ), array( $production ), $cap, array( 'lager.inventur' ) ),
			'lager.bestellungen'      => self::def( 'lager', __( 'Bestellungen an Lieferanten', 'lindenweg16' ), __( 'Offene Einkäufe je Lieferant zu einem Bestellschein (PDF) bündeln, per Mail schicken und Bestätigung sowie Lieferstand verfolgen.', 'lindenweg16' ), array( $production ), $page, array( 'lager.einkauf' ) ),
			'lager.hub'               => self::def( 'lager', __( 'Lager-Hub', 'lindenweg16' ), __( 'Picklisten für das Lager mit LED-Regal ansehen, Sammelpicklisten anlegen und drucken.', 'lindenweg16' ), array( $capture ), $page ),
			'lager.hub.einstellungen' => self::def( 'lager', __( 'Lager-Hub einrichten', 'lindenweg16' ), __( 'Modul ein- und ausschalten, Hub-Adresse, Auslöser, Zugang des Hubs (Anwendungspasswort) und Rückbau.', 'lindenweg16' ), array( $settings ), $cap, array( 'lager.hub' ) ),

			// Finanzen.
			'finanzen.berichte'       => self::def( 'finanzen', __( 'Berichte', 'lindenweg16' ), __( 'Kennzahlen und Auswertungen.', 'lindenweg16' ), array( $reports ), $page ),
			'finanzen.prognose'       => self::def( 'finanzen', __( 'Prognose & Planung', 'lindenweg16' ), __( 'Umsatz, Bestellungen und Quoten mit Prognoseband gegen Ziele, Bedarfsprognose je Artikel, Lieferzusage und Auslöser.', 'lindenweg16' ), array( $reports ), $page ),
			'finanzen.buchhaltung'    => self::def( 'finanzen', __( 'Buchhaltung', 'lindenweg16' ), __( 'Belege, Buchungen, EÜR, GoBD.', 'lindenweg16' ), array( 'lw16_mod_finanzen' ), $page ),
			'finanzen.reporting'      => self::def( 'finanzen', __( 'Reporting', 'lindenweg16' ), __( 'Berichte des Buchhaltungsmoduls.', 'lindenweg16' ), array( 'lw16_mod_reporting' ), $page ),
			'finanzen.dashboard'      => self::def( 'finanzen', __( 'Dashboard Finanzen', 'lindenweg16' ), __( 'Steuer-Rücklage und Übersicht.', 'lindenweg16' ), array( 'lw16_mod_finanzen' ), $page ),
			'finanzen.kosten'         => self::def( 'finanzen', __( 'Preise, Kosten und Löhne sehen', 'lindenweg16' ), __( 'Kalkulation, Herstellkosten, Verkaufspreise. Ohne dieses Recht bleiben die Spalten leer.', 'lindenweg16' ), array( $costs ), $cap ),
			'finanzen.export'         => self::def( 'finanzen', __( 'Daten exportieren', 'lindenweg16' ), __( 'Auswertungen als Datei herunterladen.', 'lindenweg16' ), array( $reports ), $cap, array( 'finanzen.berichte' ) ),
			'finanzen.bank'           => self::def( 'finanzen', __( 'Bankabgleich', 'lindenweg16' ), __( 'Kontoauszüge (CAMT oder CSV) einlesen und Zahlungen Aufträgen, Shop-Bestellungen und Belegen zuordnen. Eine Zuordnung kann Rechnungen als bezahlt markieren.', 'lindenweg16' ), array( 'lw16_mod_finanzen' ), $page ),
			'finanzen.ueberweisen'    => self::def( 'finanzen', __( 'Überweisungen senden', 'lindenweg16' ), __( 'SEPA-Überweisungen über FinTS anlegen und an die Bank geben: frei, aus einem Beleg, als Erstattung oder Affiliate-Auszahlung. Jede Überweisung wird zusätzlich in der Bank-App freigegeben.', 'lindenweg16' ), array( 'lw16_manage_settings' ), $cap, array( 'finanzen.bank' ) ),
			'finanzen.mahnwesen'      => self::def( 'finanzen', __( 'Offene Posten & Mahnungen', 'lindenweg16' ), __( 'Alle offenen Rechnungen mit Fälligkeit, Erinnerung und Mahnstufen per Mail, Mahngebühr und Protokoll.', 'lindenweg16' ), array( 'lw16_mod_finanzen' ), $page ),
			'finanzen.steuer'         => self::def( 'finanzen', __( 'Steuer & DATEV', 'lindenweg16' ), __( 'Umsatzsteuer-Zahlen und Kleinunternehmergrenze im Blick, Buchungen als DATEV-Datei für den Steuerberater.', 'lindenweg16' ), array( 'lw16_mod_finanzen' ), $page ),
			'finanzen.liquiditaet'    => self::def( 'finanzen', __( 'Liquidität', 'lindenweg16' ), __( 'Vorschau auf den Kontostand der nächsten Wochen aus offenen Posten, Daueraufträgen, Löhnen und Einkäufen.', 'lindenweg16' ), array( 'lw16_mod_finanzen' ), $page ),
			'finanzen.stundenlohn'    => self::def( 'finanzen', __( 'Ehrlicher Stundenlohn', 'lindenweg16' ), __( 'Was pro gearbeiteter Stunde bleibt – je Produkt, Kanal und Markt, aus Verkäufen, Herstellkosten und erfasster Zeit. Zeigt Kosten und Erlöse.', 'lindenweg16' ), array( $costs ), $page, array( 'finanzen.kosten' ) ),
			'finanzen.rueckblick'     => self::def( 'finanzen', __( 'Wochenrückblick', 'lindenweg16' ), __( 'Die Woche als kurze Geschichte mit Umsatz, Bestsellern, Stundenlohn, Druckern und einem Tipp – freitags per Mail.', 'lindenweg16' ), array( $reports ), $page ),

			// Verwaltung.
			'verwaltung.zeit'         => self::def( 'verwaltung', __( 'Zeiterfassung', 'lindenweg16' ), __( 'Eigene Arbeitszeit erfassen.', 'lindenweg16' ), array( $capture ), $page ),
			'fertigung.kalender'     => self::def( 'fertigung', __( 'Kalender', 'lindenweg16' ), __( 'Eigene To-dos mit Datum, Wartungen, Wiedervorlagen und geplante Druckplatten mit Wechselzeit im Kalender sehen; persönlichen Link fürs Handy (ICS) holen.', 'lindenweg16' ), array( $production ), $page ),
			'verwaltung.abwesenheit'  => self::def( 'verwaltung', __( 'Urlaub & Abwesenheit', 'lindenweg16' ), __( 'Eigenen Urlaub beantragen, Krankheit melden, Resturlaub und Team-Kalender sehen.', 'lindenweg16' ), array( $capture ), $page ),
			'verwaltung.abwesenheit.genehmigen' => self::def( 'verwaltung', __( 'Urlaub genehmigen', 'lindenweg16' ), __( 'Urlaubsanträge aller Personen genehmigen oder ablehnen und Urlaubsanspruch je Person festlegen.', 'lindenweg16' ), array( $users ), $cap, array( 'verwaltung.abwesenheit' ) ),
			'verwaltung.etiketten'    => self::def( 'verwaltung', __( 'Etikettendrucker', 'lindenweg16' ), __( 'Etiketten drucken, Warteschlange.', 'lindenweg16' ), array( $capture ), $page ),
			'verwaltung.einstellungen' => self::def( 'verwaltung', __( 'Einstellungen', 'lindenweg16' ), __( 'Kalkulationsgrundlagen, Ziele, Plugin- und DHL-Einstellungen.', 'lindenweg16' ), array( $settings ), $page ),
			'verwaltung.import'       => self::def( 'verwaltung', __( 'Import & Doku', 'lindenweg16' ), __( 'Datenimport und Verfahrensdokumentation.', 'lindenweg16' ), array( $settings ), $page ),
			'verwaltung.support'      => self::def( 'verwaltung', __( 'Support', 'lindenweg16' ), __( 'Kundenanfragen.', 'lindenweg16' ), array( 'lw16_mod_support' ), $page ),
			'verwaltung.anleitungen'  => self::def( 'verwaltung', __( 'Anleitungen', 'lindenweg16' ), __( 'Betriebsanleitungen.', 'lindenweg16' ), array( 'lw16_mod_anleitungen' ), $page ),
			'verwaltung.arview'       => self::def( 'verwaltung', __( 'AR-Ansicht', 'lindenweg16' ), __( '3D-/AR-Ansicht der Produkte im Shop einrichten.', 'lindenweg16' ), array( 'lw16_mod_arview' ), $page ),
			'verwaltung.mailbox'      => self::def( 'verwaltung', __( 'Mailbox', 'lindenweg16' ), __( 'Eigene und freigegebene Postfächer öffnen. Was je Postfach erlaubt ist, steht in der Mailbox selbst.', 'lindenweg16' ), array( 'lw16_mail_use' ), $page ),
			'verwaltung.mailbox_konten' => self::def( 'verwaltung', __( 'Postfächer verwalten', 'lindenweg16' ), __( 'Postfächer anlegen, Zugangsdaten und Freigaben ändern.', 'lindenweg16' ), array( 'lw16_mail_manage' ), $page, array( 'verwaltung.mailbox' ) ),
			'verwaltung.rechte'       => self::def( 'verwaltung', __( 'Rechte vergeben', 'lindenweg16' ), __( 'ERP-Rechte anderer Personen ändern – nur solche, die man selbst hat.', 'lindenweg16' ), array( $users ), $page ),
			'verwaltung.loehne'       => self::def( 'verwaltung', __( 'Löhne & Protokoll', 'lindenweg16' ), __( 'Stundenlöhne pflegen, Protokoll aller Nutzer einsehen.', 'lindenweg16' ), array( $users ), $page ),
			// Ein Schlüssel öffnet den ganzen Shop – nur Vollzugriff, nicht vergebbar.
			'verwaltung.claude'       => self::def( 'verwaltung', __( 'Claude-Zugang', 'lindenweg16' ), __( 'Schlüssel für den MCP-Zugang anlegen, über den Claude Shop und ERP liest. Nur mit Vollzugriff.', 'lindenweg16' ), array(), self::SCOPE_FULL ),
		);
	}

	/**
	 * Gibt es dieses Recht?
	 *
	 * @param string $key Schlüssel.
	 * @return bool
	 */
	public static function exists( $key ) {
		return array_key_exists( (string) $key, self::catalog() );
	}

	/**
	 * Lässt sich das Recht einzeln vergeben?
	 *
	 * @param string $key Schlüssel.
	 * @return bool
	 */
	public static function grantable( $key ) {
		$catalog = self::catalog();

		return isset( $catalog[ $key ] ) && self::SCOPE_FULL !== $catalog[ $key ]['scope'];
	}

	/**
	 * Alle einzeln vergebbaren Schlüssel.
	 *
	 * @return string[]
	 */
	public static function grantable_keys() {
		return array_values( array_filter( array_keys( self::catalog() ), array( __CLASS__, 'grantable' ) ) );
	}

	/**
	 * Eine Auswahl bereinigen: Unbekanntes und nicht Vergebbares fliegt
	 * raus, Voraussetzungen kommen dazu, Duplikate verschwinden, die
	 * Reihenfolge folgt dem Katalog.
	 *
	 * Wer „Bestand buchen“ bekommt, braucht „Lager“ – ohne die Seite
	 * wäre das Recht nicht benutzbar. Statt still ein totes Recht zu
	 * speichern, kommt die Seite dazu.
	 *
	 * @param array $keys Gewählte Schlüssel.
	 * @return string[]
	 */
	public static function normalize( array $keys ) {
		$catalog = self::catalog();
		$have    = array();

		$add = function ( $key ) use ( &$add, &$have, $catalog ) {
			if ( ! self::grantable( $key ) || isset( $have[ $key ] ) ) {
				return;
			}
			$have[ $key ] = true;
			foreach ( $catalog[ $key ]['requires'] as $required ) {
				$add( $required );
			}
		};

		foreach ( $keys as $key ) {
			$add( (string) $key );
		}

		return array_values( array_intersect( array_keys( $catalog ), array_keys( $have ) ) );
	}

	/**
	 * Alte Betrieb-Rechte, die diese Auswahl voraussetzt.
	 *
	 * @param array $keys Gewählte Schlüssel.
	 * @return string[] Einmalig, in der Reihenfolge von AccessProfiles.
	 */
	public static function caps_for( array $keys ) {
		$catalog = self::catalog();
		$caps    = array();

		foreach ( self::normalize( $keys ) as $key ) {
			foreach ( $catalog[ $key ]['caps'] as $cap ) {
				$caps[ $cap ] = true;
			}
		}

		return array_values( array_intersect( self::all_caps(), array_keys( $caps ) ) );
	}

	/**
	 * Alle alten Rechte, die ein feines Recht voraussetzt – die sechs
	 * Betrieb-Rechte zuerst, dann die Modul- und Mailbox-Rechte.
	 *
	 * @return string[]
	 */
	public static function all_caps() {
		$caps = array(
			'lw16_capture',
			'lw16_manage_production',
			'lw16_view_reports',
			'lw16_view_costs',
			'lw16_manage_settings',
			'lw16_manage_users',
		);

		foreach ( self::catalog() as $def ) {
			foreach ( $def['caps'] as $cap ) {
				if ( ! in_array( $cap, $caps, true ) ) {
					$caps[] = $cap;
				}
			}
		}

		return $caps;
	}

	/**
	 * Aus alten Betrieb-Rechten ableiten, was jemand im ERP darf.
	 *
	 * Gebraucht für Nutzer, die vor der neuen Oberfläche eingerichtet
	 * wurden: Sie sollen sehen, was sie bisher konnten – nicht mehr, nicht
	 * weniger. Rechte ohne alte Entsprechung (Shop) gehören nie dazu.
	 *
	 * @param array $caps Vorhandene alte Rechte.
	 * @return string[]
	 */
	public static function derive_from_caps( array $caps ) {
		$keys = array();

		foreach ( self::catalog() as $key => $def ) {
			if ( self::SCOPE_FULL === $def['scope'] || ! $def['caps'] ) {
				continue;
			}
			if ( ! array_diff( $def['caps'], $caps ) ) {
				$keys[] = $key;
			}
		}

		return self::normalize( $keys );
	}

	/**
	 * Vorlagen als Ausgangspunkt – nach dem Anwenden bleibt alles einzeln
	 * änderbar.
	 *
	 * @return array Kennung => [label, hint, keys].
	 */
	public static function presets() {
		$shop = array( 'verkauf.shop_orders', 'verkauf.shop_products' );

		return array(
			'keine'       => array(
				'label' => __( 'Kein Zugriff', 'lindenweg16' ),
				'hint'  => __( 'Sieht das ERP nicht.', 'lindenweg16' ),
				'keys'  => array(),
			),
			'werkstatt'   => array(
				'label' => __( 'Werkstatt', 'lindenweg16' ),
				'hint'  => __( 'Drucke protokollieren, Zeit erfassen, Lager einsehen. Keine Stammdaten, kein Geld.', 'lindenweg16' ),
				'keys'  => array( 'fertigung.workflow', 'fertigung.druckjournal', 'fertigung.qualitaet', 'fertigung.druckfarm', 'fertigung.bambu', 'fertigung.auftraege.start', 'lager.bestand', 'lager.scannen', 'lager.buchen', 'lager.lagerplaetze', 'verwaltung.zeit' ),
			),
			'packtisch'   => array(
				'label' => __( 'Packtisch', 'lindenweg16' ),
				'hint'  => __( 'Picken, packen, versenden und Etiketten drucken.', 'lindenweg16' ),
				'keys'  => array( 'verkauf.versand', 'verkauf.versand.etikett', 'verkauf.versandmonitor', 'verkauf.picken', 'lager.bestand', 'lager.scannen', 'lager.lagerplaetze', 'lager.hub', 'verwaltung.etiketten', 'verwaltung.zeit' ),
			),
			'fertigung'   => array(
				'label' => __( 'Fertigung', 'lindenweg16' ),
				'hint'  => __( 'Wie Werkstatt, dazu Stammdaten, Material, Bedarf und Berichte – aber kein Geld.', 'lindenweg16' ),
				'keys'  => array( 'fertigung.workflow', 'fertigung.workflow.plan', 'fertigung.sollist', 'fertigung.tagesplan', 'fertigung.artikel', 'fertigung.verpackung', 'fertigung.konfigurator', 'fertigung.kapazitaet', 'fertigung.qualitaet', 'fertigung.druckjournal', 'fertigung.drucker', 'fertigung.bambu', 'fertigung.druckfarm', 'fertigung.auftraege.start', 'fertigung.stammdaten.edit', 'lager.bestand', 'lager.scannen', 'lager.lagerplaetze', 'lager.material', 'lager.bedarf', 'lager.einkauf', 'lager.buchen', 'finanzen.berichte', 'verwaltung.zeit', 'fertigung.kalender' ),
			),
			'leitung'     => array(
				'label' => __( 'Betriebsleitung', 'lindenweg16' ),
				'hint'  => __( 'Alles Fachliche samt Shop, Kosten und Berichten. Keine Grundeinstellungen, keine Rechtevergabe.', 'lindenweg16' ),
				'keys'  => array_merge(
					$shop,
					array( 'verkauf.orders', 'verkauf.orders.status', 'verkauf.versand', 'verkauf.versand.etikett', 'verkauf.versandmonitor', 'verkauf.picken', 'verkauf.kontakte' ),
					array( 'fertigung.workflow', 'fertigung.workflow.plan', 'fertigung.sollist', 'fertigung.tagesplan', 'fertigung.artikel', 'fertigung.verpackung', 'fertigung.konfigurator', 'fertigung.kapazitaet', 'fertigung.qualitaet', 'fertigung.druckjournal', 'fertigung.drucker', 'fertigung.bambu', 'fertigung.druckfarm', 'fertigung.auftraege.start', 'fertigung.stammdaten.edit' ),
					array( 'lager.bestand', 'lager.scannen', 'lager.lagerplaetze', 'lager.hub', 'lager.material', 'lager.bedarf', 'lager.einkauf', 'lager.buchen' ),
					array( 'finanzen.berichte', 'finanzen.prognose', 'finanzen.kosten', 'finanzen.export' ),
					array( 'verwaltung.zeit', 'verwaltung.etiketten', 'fertigung.kalender' )
				),
			),
			'vollzugriff' => array(
				'label' => __( 'Alles einzeln vergebbare', 'lindenweg16' ),
				'hint'  => __( 'Jedes einzeln vergebbare Recht – bis auf Rechte und Einstellungen sollte das nur die Leitung bekommen.', 'lindenweg16' ),
				'keys'  => self::grantable_keys(),
			),
		);
	}

	/**
	 * Welche Vorlage passt genau zu dieser Auswahl?
	 *
	 * Passt keine, bleibt die Antwort leer – ein ungefähr passendes
	 * Etikett anzuzeigen wäre eine Falschaussage.
	 *
	 * @param array $keys Auswahl.
	 * @return string
	 */
	public static function match_preset( array $keys ) {
		$have = self::normalize( $keys );

		foreach ( self::presets() as $id => $preset ) {
			if ( self::normalize( $preset['keys'] ) === $have ) {
				return $id;
			}
		}

		return '';
	}
}
