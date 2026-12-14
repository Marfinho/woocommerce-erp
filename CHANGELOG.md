# Changelog

Alle nennenswerten Änderungen am Plugin. Format nach
[Keep a Changelog](https://keepachangelog.com/de/1.1.0/); die Versionsnummer
steht in `lindenweg16.php` (`Version` und `LW16_VERSION`).

Versionen vor 0.120.0 stehen in `docs/changelog-archiv.md`. Noch frühere sind nicht nachgetragen; der Stand davor steht in der Git-Historie
und im Abschnitt „Umsetzungsstand“ der README.

## [0.126.1] – 2026-12-14

### Behoben: Plattennummer in „Aufträge“ bei wiederholten Aufträgen
- Wird ein Auftrag erneut eingereiht, behält der alte Eintrag jetzt seine Plattennummer und Bauteile. Die Zuordnung läuft über die Platte des Auftrags selbst.
- Den Link auf die Platte sehen nur Personen mit Recht auf den Workflow. Ohne dieses Recht steht „Platte N“ als Text da.

## [0.126.0] – 2026-12-14

### Neu: Lagerführung je Set
- Jedes Set hat im Reiter **Stückliste** die Einstellung **Lagerführung**: „Aus Modulen“ oder „Eigener Bestand“ (`POST /erp/produkte/{id}/lagerfuehrung`, Spalte `articles.set_stock_mode`).
- „Aus Modulen“: Der Set-Bestand ergibt sich aus den freien Modulen. Beim Verkauf gehen die Module ab.
- „Eigener Bestand“: Das Set hat einen eigenen Bestand und geht als Ganzes ab.
- Ohne Einstellung gilt die bisherige Regel: gepackt wird, wenn ein Modul mit Varianten in der Stückliste steht (`Variants::packs_by_old_rule()`).
- Neuer Knopf **Set packen**, nur bei „Eigener Bestand“: bucht die Module ab und die Sets zu, als erledigter Fertigungsauftrag (`POST /erp/produkte/{id}/set-packen`, Recht „Aufträge starten und fertigmelden“).
- Die Stückliste zeigt, wie viele Sets frei sind.

### Neu: ERP-Auftrag stornieren
- Aufträge von Hand ohne gültige Rechnung haben in der Auftragsliste den Knopf **Stornieren** (`POST /erp/auftraege/{id}/stornieren`). Grund ist Pflicht.
- Alle Lagerabgänge des Auftrags werden gegengebucht, bei Sets „aus Modulen“ also die Module.
- Hat der Auftrag eine Rechnung, muss zuerst die Rechnung storniert werden.

### Behoben: ERP-Auftrag und Kasse buchten das Set statt der Module
- ERP-Auftrag (`OrderOpsRepository::book_stock()`) und Kasse buchen ein Set „aus Modulen“ jetzt wie der Shop: je Modul ein Abgang, Buchungstext „aus Set … gepackt“.
- `WooStockSync::available_for_article()` liefert für Sets „aus Modulen“ die packbare Menge (z. B. für die Wunschliste).

### Datenbank 71
- `articles.set_stock_mode`. Beim Update bekommt jedes Set einmalig die Lagerführung, die bisher still galt.
- Abgänge aus ERP-Aufträgen, die ein Set „aus Modulen“ als Ganzes gebucht haben, werden einmalig storniert und auf die Module gebucht, mit dem ursprünglichen Buchungsdatum.
- Betriebsanleitung: Kapitel A.14. Tests in `tests/BetriebSetStockTest.php`.

## [0.125.2] – 2026-12-13

### Geändert: PDF einer Rechnung neu erstellen
- Rechnungen zu ERP-Aufträgen haben den Knopf **PDF neu erstellen** (`POST /erp/auftraege/{id}/rechnung/neu`). Das PDF entsteht mit den aktuellen Firmendaten neu, z. B. mit der Bankverbindung aus 0.125.1.
- Nummer, Rechnungsdatum, Positionen und Betrag bleiben gleich. Ergäbe sich ein anderer Betrag, bricht es ab.
- Das bisherige PDF bleibt als Kopie neben der Rechnung liegen (`…-bis-JJJJMMTT-hhmmss.pdf`). Der Dateiname in der Hash-Kette ändert sich nicht. Protokoll: `rechnung_pdf_neu`.

## [0.125.1] – 2026-12-13

### Geändert: Bankverbindung unten auf der Rechnung
- Rechnungen zu ERP-Aufträgen und Shop-Rechnungen zeigen unten einen Block **Bankverbindung**: Kontoinhaber, Bank, IBAN, BIC (`Kit::bank_lines()`).
- Neues Feld **Bank (Name)** in den Firmendaten (`firma_bank`).
- Fehlt die IBAN, meldet das ERP das beim Anlegen der Rechnung.

## [0.125.0] – 2026-12-13

### Neu: Verkauf vor Ort mit Rechnung
- Angebote gehen jetzt auch ohne Kontakt in einen Auftrag über. Der Auftrag ist dann ein Direktverkauf an einen Endkunden (`B2C`, Kanal „Direktverkauf“). Es entsteht kein Kontakt und kein Benutzerkonto.
- Neuer Knopf **Verkaufen + Rechnung** im Angebot: Auftrag, Lagerabgang und Rechnung in einem Schritt (`POST /erp/angebote/{id}/verkauf`).
- Zahlungsart bar, PayPal oder Überweisung. Bar und PayPal gelten mit dem Rechnungsdatum als bezahlt. Überweisung bekommt ein Zahlungsziel (Vorgabe 14 Tage) und steht im Mahnwesen.
- Die Rechnung läuft im selben Nummernkreis wie die Shop-Rechnungen (Tabelle `lw16_rechnungen`, Hash-Kette, Storno). Sie zeigt Rabatt je Zeile und auf alles, Lieferdatum und den Hinweis nach § 19 UStG. Das PDF liegt nach dem Anlegen unverändert im Dokumentenordner.
- Die Einnahme wird mit der Rechnung ins Journal gebucht, wie bei Shop-Rechnungen.
- Aufträge von Hand ohne Rechnung zeigen in der Auftragsliste **Rechnung schreiben**, mit Rechnung **Drucken**, **Rechnung PDF** und **Per Mail senden** (`/erp/auftraege/{id}/rechnung`, `/drucken`, `/pdf`, `/mail`, `/senden`). **Drucken** schickt das gespeicherte PDF als A4-Blatt an einen ERP-Drucker (Druckwarteschlange, voreingestellt „a4“). Das gilt auch für Händleraufträge.
- Wird eine solche Rechnung storniert, gilt der Auftrag wieder als nicht berechnet. Danach lässt sich eine neue Rechnung schreiben.
- Rechnungslisten und CSV-Export zeigen den Bezug `A-` plus Auftragsnummer. Das Mahnwesen zeigt den Namen vom Angebot.
- Datenbank 70: `rechnungen.order_op_id`, `rechnungen.order_id` darf leer sein, `order_ops.payment_method`.
- Betriebsanleitung: Kapitel B.25. Tests in `tests/ErpAuftragRechnungTest.php`.

### Behoben: Minuszeichen im Angebots-PDF
- Rabatte im Angebots-PDF zeigten „?“ statt des Minuszeichens. Die Tabelle ragte rechts über den Rand.

## [0.124.3] – 2026-12-13

### Geändert: Aufträge zeigen die Plattennummer
- In „Bambu-Druck → Aufträge“ steht jetzt „Platte 27“ statt des 3MF-Namens als Titel. Ein Klick öffnet die Platte.
- Darunter stehen die Bauteile der Platte, z. B. „2× HZ-MFA“. Der Dateiname steht klein in der Zeile darunter.
- Aufträge ohne Werkstatt-Platte zeigen weiter den Dateinamen.

### Geändert: Abgelehnter Slicing-Upload wird protokolliert
- Verwirft PHP das Slicing-Ergebnis (zu groß für `post_max_size` oder `upload_max_filesize`), schreibt das Plugin Größe und Grenzen ins Protokoll (`slicing_ergebnis_upload_abgelehnt`).
- Die Antwort an den Worker nennt die Werte ebenfalls.

## [0.124.2] – 2026-12-13

### Behoben: Leiste unten am Handy rutscht in die Bildschirmmitte
- Zu breiter Inhalt verbreitert die Seite nicht mehr seitlich (`.main` mit `overflow-x: clip`, nur in Browsern, die `clip` kennen). Vorher zoomte das Handy heraus oder ließ seitlich schieben. Die Leiste unten stand dann nicht mehr am unteren Rand.
- Solange die Bildschirmtastatur offen ist, blendet das ERP die Leiste unten aus (Klasse `kb-open`). iOS und Android schoben die Leiste sonst über die Tastatur in die Mitte.

## [0.124.1] – 2026-12-13

### Behoben: Gemischte Platten druckten nur das erste Bauteil
- Auf Platte 29 (2 MFA, 1 BSM, 3 Wandanker) druckte der X1C nur die 2 MFA. BSM und Wandanker fehlten in der geslicten Datei.
- Ursache: `PlateComposer` übernahm `Metadata/model_settings.config` unverändert aus der ersten Quelldatei. Die Datei nannte nur das erste Bauteil. OrcaSlicer slict aus einer Bambu-Projektdatei nur Objekte, die dort stehen.
- `PlateComposer::model_settings()` schreibt die Datei jetzt neu: jedes Bauteil als Objekt, jede Kopie auf Platte 1. Plattenwerte der Quelldatei bleiben erhalten.
- Lokal mit OrcaSlicer 2.4.2 geprüft: Platte 29 vorher 2 Objekte im G-Code, nachher alle 6.
- Betrifft nur Platten, die nach dem Update berechnet werden. Schon berechnete Platten mit mehreren Artikeln neu planen.
- Test in `tests/PlateComposerModelSettingsTest.php`.

## [0.124.0] – 2026-12-12

### Neu: Slicer-Einstellungen im ERP
- Am Slicing-Profil gibt es den Knopf **Slicer-Einstellungen** (Bambu-Druck → Slicing-Profile).
- Einstellbar sind Brim, Brim-Breite, Infill-Dichte, Infill-Muster, Wände, Deck- und Bodenschichten, Schichthöhe, Stützen und Art der Stützen.
- Ein leeres Feld übernimmt den Wert aus der hochgeladenen Profildatei. Die Datei bleibt unverändert.
- Das ERP setzt die Werte beim Ausliefern des Prozessprofils an den Slicing-Worker ein (`ProcessSettings`, `ProcessOverrides`). Der Worker auf dem Pi braucht kein Update.
- Ein im ERP eingestellter Brim gewinnt gegen die Vorgabe „kein Brim“ aus 0.123.6.
- Gilt für Platten, die nach dem Speichern geslict werden. Jede Änderung steht im Protokoll (`slicing_einstellungen_geaendert`).
- Neue Routen: `GET` und `POST bambu/slicing/profil/{id}/einstellungen`. Ändern braucht dasselbe Recht wie Profile hochladen.
- Tests in `tests/ProcessSettingsTest.php`.

## [0.123.6] – 2026-12-12

### Geändert: Automatisch geslicte Platten drucken ohne Brim
- Das ERP ordnet die Teile mit 5 mm Abstand an. Der Brim aus dem Prozessprofil war 5 mm breit („auto_brim“). Die Brims benachbarter Teile wuchsen zusammen, z. B. bei zwei MFA auf einer Platte.
- Das ERP liefert das Prozessprofil an den Slicing-Worker jetzt mit `brim_type: no_brim` aus (`ProcessOverrides`). Die hochgeladene Profildatei bleibt unverändert.
- Der Filter `lw16_slicing_process_overrides` ändert die Vorgaben.
- Gilt für alle Platten, die nach dem Update geslict werden. Schon geslicte Platten behalten ihren Brim.
- Test in `tests/ProcessOverridesTest.php`.

## [0.123.5] – 2026-12-12

### Geändert: Bei mehreren passenden AMS-Fächern gilt das erste
- Liegen mehrere Rollen in der passenden Farbe im AMS, wählt das ERP das Fach mit der kleinsten Nummer. Bisher hielt der Auftrag an („Wartet auf AMS-Fach“).
- Der Drucker wechselt bei leerer Rolle selbst zur nächsten gleichen Rolle.
- Passt kein Fach, hält der Auftrag weiter an.

## [0.123.4] – 2026-12-12

### Behoben: Automatisch geslicte Platten druckten mit falscher Farbe
- Geslicte Platten kamen ohne AMS-Fach in die Warteschlange. Die Bridge startete den Druck dann ohne AMS, mit dem gerade geladenen Filament.
- Das ERP wählt jetzt das AMS-Fach, dessen Material und gemeldete Farbe zur Revision des ersten Artikels passen (`AmsTrayMatcher`). Grundlage ist die Farbe des Fachs, nicht die Filament-ID: Weiß, Beige und Lila tragen alle GFA01.
- Passt kein Fach eindeutig (keine Farbe in der Revision, Farbe nicht im AMS, zwei ähnliche Rollen), bleibt der Auftrag im Status „Wartet auf AMS-Fach“. Die Bridge holt ihn nicht ab.
- Auf der Seite Bambu-Lab-Drucker → Aufträge wählst du dann das Fach und gibst den Auftrag frei (`POST bambu/auftraege/{id}/fach`). Bei wartenden Aufträgen lässt sich das Fach dort auch ändern.
- Test in `tests/AmsTrayMatcherTest.php`.

## [0.123.3] – 2026-12-12

### Behoben: „Platten berechnen“ endete mit „kritischer Fehler“
- Bei vielen Teilen (z. B. 35 Teile aus 7 Artikeln) lief die Vorschau im Dialog „Plan freigeben“ über die PHP-Laufzeit von 120 s. WordPress zeigte dann „Auf dieser Website ist ein kritischer Fehler aufgetreten“.
- Ursache: Die Gegenprobe mit der konvexen Hülle (`BinPacker`) rechnete immer alle 4 Reihenfolgen, ohne Zeitgrenze. Lokal dauerte das allein 30 s bis 50 s.
- `BinPacker::arrange()` hat jetzt ein Zeitbudget (`$budget_s`). Der erste Lauf wird immer fertig gerechnet, weitere Läufe nur innerhalb des Budgets. `PlateService` gibt 4 s vor (`CONVEX_BUDGET_S`).
- Lokal mit den echten 3MF-Dateien: 55 s vorher, 15 s nachher, gleich viele Platten (7).

## [0.123.2] – 2026-12-12

### Behoben: Inventur zeigte „Gezählt 0“ trotz gezählter Zeilen
- Die Kacheln „Gezählt“, „Mit Differenz“ und „Differenz Stück/Wert“ blieben auf dem Stand vom Öffnen der Inventur. Gezählte Mengen waren gespeichert, nur die Anzeige war alt.
- Die Kacheln rechnen sich jetzt nach jeder Zählung neu.
- Der Dialog „Inventur abschließen“ holt vor dem Anzeigen den aktuellen Stand vom Server. Er nennt damit die richtige Zahl der Zeilen mit Differenz und der nicht gezählten Zeilen.

## [0.123.1] – 2026-12-11

### Behoben: ERP-Mails fehlten im Gesendet-Ordner
- Preisliste, Angebot, Mahnung und Lieferantenbestellung gingen über `wp_mail()` (WP Mail SMTP, smtp.ionos.de) raus. IONOS legt per SMTP gesendete Mails nicht in „Gesendet“ ab.
- `Kit::mail()` sendet jetzt über das ERP-Postfach der Firmenadresse (`firma_email`, z. B. sven@) und legt die Kopie per IMAP in „Gesendet“ ab, wie Mails aus dem Postfach selbst. Die Mail bekommt keine zweite Signatur, der Text endet schon mit der Grußformel.
- Gibt es kein aktives Postfach zur Firmenadresse oder lehnt dessen Server ab, geht die Mail wie bisher über WordPress raus (Eintrag im Prüfprotokoll).
- Test in `tests/ErpKitMailboxTest.php`.
## [0.123.0] – 2026-12-11

### Neu: Bilder per JSON in die Mediathek (für den Claude-Zugang)
- Neue Route `POST /lw16/v1/erp/medien/import`. Der Claude-Zugang schickt mit `rest_schreiben` nur JSON; jetzt kann er damit Bilder in die Mediathek legen und danach Produkten zuordnen.
- Zwei Wege: `quelle_url` (der Server lädt das Bild selbst, nur von `https://raw.githubusercontent.com/Marfinho/woocommerce-erp/…`, erweiterbar über den Filter `lw16_medien_import_quellen`) oder `inhalt_base64` mit `dateiname` (bis 5 MB).
- Weitere Felder: `alt_text`, `titel`, `produkt_id` (nur Zuordnung in der Mediathek, ändert die Produktbilder nicht). Antwort: `attachment_id`, `url`, `bereits_vorhanden`.
- Nur JPG, PNG und WebP bis 15 MB; Endung und Inhalt müssen zusammenpassen. Dasselbe Bild zweimal ergibt keinen Doppelgänger (SHA-1-Prüfsumme). Jeder Import steht im Protokoll.
- Rechte wie beim Foto-Upload in der Produktakte (`fertigung.artikel`, `fertigung.stammdaten.edit`) und zusätzlich WordPress `upload_files`.
- `Pages\MedienImport`, Tests in `tests/ErpMedienImportTest.php`. Betriebsanleitung D.26.

## [0.122.0] – 2026-12-10

### Geändert: Verpackungsetiketten im neuen Design
- Neues Layout „Artikelnummer“ (Svens Wahl vom 10.12.2026): schwarzer Kopf mit „Haster Haken“, Art und großer Artikelnummer; darunter Name, Satz und nummerierte Angaben mit gestrichelten Linien; EAN links, Website rechts; Siegelstreifen ab 110 mm. Kein Bildzeichen mehr im Kopf.
- Kopf und Siegelstreifen sitzen 5 mm vom Etikettrand eingerückt, weil der Laser die äußeren 4–5 mm des Blatts nicht druckt.
- Schriften der Marke im PDF: Bricolage Grotesque ExtraBold, Inter, DM Mono, eingebettet aus `assets/fonts/pdf/` (SIL OFL). Fehlt eine Datei, druckt das PDF diese Stelle in Helvetica.
- `Core\PdfFont` (TrueType einbetten, WinAnsi), `Pdf::add_font()`, `Pdf::text_xy()`/`text_width()` nehmen den Schriftschlüssel, `Pdf::line()` kann gestrichelt.

## [0.121.0] – 2026-12-09

### Neu: Verpackungsetiketten A6
- Neue Seite **Katalog → Produkte → Verpackungsetiketten**: A6-Etiketten (105 × 148 mm) für Modulkartons und Set-Boxen, vier je A4-Bogen (Avery 3483), nur Schwarz. Stückzahl je Produkt, Startfeld 1–4 für angebrochene Bögen, nur Produkte der Shop-Kategorien Module und Sets (keine Gutscheine, keine Kassenprodukte), dann **Am ERP-Drucker drucken** (A4, unskaliert über den Pi-Client) oder **PDF speichern**.
- Texte je Artikel (Name, Art, Satz, Last, Inhalt) und **EAN** sind änderbar; ohne Änderung gelten die Texte aus dem Entwurf vom 07.12.2026. Gespeichert in der Option `lw16_package_labels`.
- EAN-13 als echter Strichcode (0,33 mm Modul); 12 Ziffern bekommen die Prüfziffer, falsche Prüfziffern lehnt das ERP ab.
- Neues Recht `fertigung.verpackung` (Profile Fertigung und Betriebsleitung); Texte ändern braucht zusätzlich `fertigung.stammdaten.edit`.
- `PackageLabel` (Regeln und PDF), `Pages\Verpackung` (REST), `assets/erp/pages/verpackung.js`. Tests in `tests/ErpVerpackungTest.php`. Betriebsanleitung B.24.

## [0.120.3] – 2026-12-09

### Behoben: Nachbestellseite ohne Kopf und Fuß der Website
- Mit der Einstellung „In das Website-Design einbetten“ fehlten Logo, Navigation und Fußzeile. Das Block-Theme lindenweg16 hat kein `header.php`, `get_header()` lud deshalb nur den leeren Ersatzkopf von WordPress.
- Im Block-Theme rendert die Seite jetzt die Vorlagenteile `header` und `footer` des Themes um das Formular (`ReorderPage::block_theme_html()`), wie die normalen Shop-Seiten. Klassische Themes nutzen weiter `get_header()`.
- Test in `tests/ReorderThemeTest.php`.

## [0.120.2] – 2026-12-09

### Behoben: Händlerrabatt fehlte auf der Nachbestellseite
- Die Nachbestellseite zeigte je Artikel nur einen Preis. Der Händlerrabatt erschien erst nach dem Eintragen von Mengen in der Summe.
- Jetzt zeigt jeder Artikel wie die Preisliste in der Akte **UVP**, **Händlerpreis** und **Ihr Preis** mit Rabatt-Plakette (`ReorderPage::row_prices()`). Erreicht die Bestellung eine bessere Staffel, ändern sich „Ihr Preis“ und die Plakette sofort mit.

### Geändert: Design der Nachbestellseite
- Karten je Artikel in Schwarz und Rot (CI), Plus- und Minus-Knöpfe für die Menge, große Ziele für den Daumen.
- Bestellwert, Rabatt, Gesamtpreis und „Bestellung anfragen“ stehen unten fest im Bild.
- Am Handy eine Spalte, ab 640 px Breite Preisspalten mit Überschriften.
- Tests in `tests/ReorderPricesTest.php`. Betriebsanleitung B.12 ergänzt.

## [0.120.1] – 2026-12-09

### Behoben: Preisliste ließ sich nicht öffnen
- Die Preisliste in der Kundenakte endete mit „Auf dem Server ist etwas schiefgegangen“. Die Druckerauswahl las die Drucker als Arrays, die Datenbank liefert aber Objekte (`PrinterRepository::all()`). Jetzt `Verkauf::printer_choices()`.
- Der Grundpreis war gleich der UVP, weil die Kalkulation als Kleinunternehmer mit 0 % Umsatzsteuer rechnet. Für den Weiterverkauf des Händlers gilt jetzt der Regelsatz 19 % (`DiscountResolver::RESALE_VAT`, `resale_vat()`); ohne Kleinunternehmerregelung der Satz der Kalkulation. Betrifft Preisliste, Nachbestellseite, Kommission und Aufträge mit Kontakt.
- Tests in `tests/ErpVerkaufTest.php` und `tests/BetriebDiscountTest.php`.

## [0.120.0] – 2026-12-09

### Neu: Überweisungen über FinTS (Vivid Business)
- **Überweisungen** auf der Seite Bankabgleich (Knopf neben „Über FinTS abrufen“): SEPA-Einzelüberweisung, sofort ausgeführt. Vier Quellen: **frei**, **aus einem Beleg** (Händler, Betrag, Belegnummer), **Erstattung an einen Kunden** (Bestellnummer, Name, erstatteter Betrag) und **Auszahlung an einen Affiliate** (auszahlbares Guthaben, IBAN aus der Anforderung, wenn sie eine enthält). Eine bekannte IBAN zum Namen kommt aus früheren Überweisungen oder Umsätzen.
- **Ablauf:** Entwurf anlegen → Senden → Empfängerprüfung der Bank (Verification of Payee) → Freigabe in der App. Passt der Name nicht genau, zeigt das ERP das Ergebnis und sendet nur nach „Trotzdem senden“. `Fints` treibt Abruf und Überweisung über denselben verschlüsselten Zwischenstand voran (`pending()`: Freigabe, Warten der Bank, Empfängerprüfung).
- **pain.001.001.09 oder .03**, je nachdem, was die Bank in HISPAS nennt (`SepaTransfer::pain_xml()`). IBAN-Prüfziffer, BIC, SEPA-Zeichensatz, Höchstbetrag 50.000 € im ERP. Referenz `LW16-UEB-<id>` als End-to-End-ID.
- **Zustände (DB_VERSION 69, Tabelle `bank_transfers`):** Entwurf, bei der Bank, gesendet, abgelehnt (kein Geld geflossen, erneut sendbar), **unklar** (Verbindung brach nach dem Senden ab; erst nach „In der App ausgeführt / Nicht ausgeführt“ wieder sendbar). Schutz gegen doppeltes Senden.
- **Schutz:** Affiliate-Guthaben wird beim Senden erneut geprüft. Ein zweiter Start bricht einen offenen Vorgang nicht ab. Läuft eine Freigabe ab, wird „bei der Bank“ zu „unklar“ und „Empfängerprüfung offen“ wieder zum Entwurf. Erstattungen suchen zuerst die Bestellnummer und prüfen, dass sie passt.
- **Folge nach dem Senden:** Affiliate-Auszahlung wird festgehalten (wie von Hand, mit Beleg, wenn eingestellt) und die Anforderung geschlossen. Bei Erstattungen bekommt die Bestellung eine Notiz.
- **Recht „Überweisungen senden“** (`finanzen.ueberweisen`, Vorgabe: wer Einstellungen verwalten darf). Kontoinhaber als Absender im FinTS-Zugang.
- Betriebsanleitung D.11 um „Überweisen“ ergänzt. Tests in `tests/ErpSepaTransferTest.php`.

