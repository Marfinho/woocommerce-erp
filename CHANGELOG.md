# Changelog

Alle nennenswerten Änderungen am Plugin. Format nach
[Keep a Changelog](https://keepachangelog.com/de/1.1.0/); die Versionsnummer
steht in `lindenweg16.php` (`Version` und `LW16_VERSION`).

Frühere Versionen sind hier nicht nachgetragen; der Stand davor steht in der Git-Historie
und im Abschnitt „Umsetzungsstand“ der README.

## [0.140.0] – 2026-12-16

### Geändert: Arbeitsliste, Auftragsakte und Klärfälle
- Heute verlinkt auf konkrete Bestellungen und offene Klärfälle der eigenen Rolle.
- Die Auftragsakte zeigt Ware, Bearbeitungsstand, erkennbare Fehlmengen und passende Druckplatten oder Einkäufe. Ein Bestandsvergleich reserviert noch keine Ware.
- Klärfälle an Bestellungen, Platten und Einkäufen können übernommen, mit Lösung geschlossen und erneut geöffnet werden.
- Versandansicht und Versandaktionen nutzen dieselben Regeln für Kommissionieren, Packen und Versand.

## [0.139.1] – 2026-12-16

### Geändert: Arbeitsabläufe in Werkstatt und Versand
- Der ERP-Start prüft die angemeldete Person. Eingaben der Ist-Meldung bleiben beim Warten erhalten. Die Freigabe des Druckbetts steht vor der nächsten Platte am selben Drucker.
- Montageaufträge können mit ausdrücklich gemeldeten 0 Gutteilen enden.
- Teilwareneingänge buchen nur die gelieferte Menge. Der Rest bleibt in der Beschaffung offen, bis er geliefert oder geschlossen wird.
- Der Packtisch bestätigt die Packliste vor dem Versand. Die Aufgaben unter Heute öffnen die passenden Versandspalten.

## [0.139.0] – 2026-12-16

### Behoben: Lagerstornos und Newsletter-Versand
- Lagerbewegungen melden ein fehlgeschlagenes Gegenbuchungs-INSERT jetzt als Fehler. Die Rückbuchung einer WooCommerce-Bestellung läuft in einer Transaktion. Bei einem Fehler bleiben Buchungsmarke und Kommissionierstatus erhalten.
- Gleichzeitige Lagerstornos derselben Bewegung werden über eine Zeilensperre serialisiert. Newsletter-Pakete verwenden eine benannte Datenbanksperre.
- Hashketten brechen den Insert bei einer belegten Sperre ab, statt mit demselben Vorgänger weiterzuschreiben. Neue Hashes verwenden eine versionierte, eindeutige JSON-Kodierung; ältere Einträge bleiben mit Version 1 prüfbar.

### Geändert: Produktionsablauf nach dem Einlagern
- Nach „Melden und einlagern“ lässt sich eine nicht freigegebene Bambu-Platte direkt auf derselben Plattenseite freigeben. Die Navigation zurück zur Druckerübersicht entfällt.

## [0.138.0] – 2026-12-15

### Geändert: Newsletter ist ein eigener Bereich im ERP
- Neuer Platz **Newsletter** in der linken Leiste mit fünf eigenen ERP-Seiten statt einer eingebetteten wp-admin-Seite: Sendungen (Liste, Status, Fortschritt, nächstes Paket sofort), Neue Sendung (Editor mit Vorschau, Testmail, Versandstart), Empfänger (Suche, CSV, Abmelden von Hand, Datum der Bestätigung), Auswertung (Versand, Bestellungen und Umsatz je Sendung) und Einstellungen (Absender, Rücklaufadresse, Mailserver, Paketgröße, Verbindungstest).
- Neue Routen unter `/lw16/v1/erp/newsletter/…` (`Erp\Pages\Newsletter`). Jede Seite hat ein eigenes Recht: `verkauf.newsletter`, `verkauf.newsletter.neu`, `.empfaenger`, `.auswertung`, `.einstellungen`. Die Einstellungen enthalten Zugangsdaten; das Passwort geht nie zurück an den Browser.
- Der Newsletter nutzt das Mail-Design des Shops (Kopf, Farben, Fuß) wie Bestell- und ERP-Mails, in der Vorschau und im Versand. Abmeldelink, Hinweis zur Anmeldung und Anschrift stehen darin. Dazu bekommt `MailTemplate::wrap_html()` die Zusätze `html_body` (fertiges HTML) und `newsletter` im Kontext. Das Theme hebt auf 1.9.19, das Theme-ZIP ist neu gebaut.
- Neu: Abonnenten von Hand abmelden (`Store::remove_subscriber`).
- Die wp-admin-Seite Verkauf → Newsletter bleibt als „Klassische Ansicht“.
- Tests: `tests/ErpNavigationLayoutTest.php` (Platz und Reiter des Newsletters).

## [0.137.1] – 2026-12-14

### Behoben: Fehlermails von der Newsletter-Anmeldung
- Bots trugen fremde oder tote Adressen ein. Jede Zustellfehler-Mail landete im ERP-Postfach.
- Das Formular braucht jetzt mindestens 3 Sekunden bis zum Absenden (signierter Zeitstempel).
- Neue Gesamtbremse: höchstens 20 Bestätigungsmails je Stunde für alle IPs zusammen (Filter `lindenweg16_newsletter_global_limit`).
- Neu unter **Werkzeuge → Newsletter-Anmeldungen**: **Adresse für Zustellfehler**. Ist sie gesetzt, gehen Fehlermails dorthin statt an den Absender. Leer = bisheriges Verhalten. Das Postfach muss beim Mail-Anbieter existieren.
- Theme 1.9.18, Theme-ZIP neu gebaut.

## [0.137.0] – 2026-12-15

### Neu: Fremdgeld in Kartengutschriften
- Der Dialog **Kassentage (Karte)** hat das Feld **davon Fremdgeld (brutto)**. Es ist für fremde Kartenzahlungen über das eigene Kartengerät gedacht, die bar weitergegeben wurden.
- Erlaubt ist eine Gutschrift bis Kartenumsatz plus Fremdgeld. Gebühr = Kartenumsatz + Fremdgeld − Gutschrift, als Eigenbeleg auf 4970.
- Fremdgeld bucht keine Einnahme. Die Barauszahlung an die fremde Person trägst du als Ausgabe ins Kassenbuch ein.
- Beträge im Dialog werden wie auf dem Server gelesen („59.00“ = 59 €).
- Betriebsanleitung D.15. Tests in `tests/KasseKarteTest.php`.

## [0.136.0] – 2026-12-15

### Neu: Kartenzahlung an der Kasse
- Der Bon hat zwei Knöpfe: **Bar kassieren** und **Mit Karte**. Jede Position speichert ihre Zahlungsart (`kasse_positionen.zahlungsart`).
- Der Tagesabschluss bucht weiter den ganzen Umsatz als Einnahme. Ins Kassenbuch kommt nur der Baranteil. Der Kartenanteil steht in `kasse_tage.umsatz_karte`.
- Die Kassendifferenz rechnet mit dem Barumsatz. Die Liste der Kassentage zeigt „davon Karte“.

### Neu: Kassentage im Bankabgleich
- Neues Ziel **Kassentage (Karte)** für Gutschriften: eine Gutschrift zu einem oder mehreren Kassentagen (`GET/POST /erp/bank/{id}/kassentage`).
- Kartenumsatz minus Gutschrift wird ein festgeschriebener Eigenbeleg auf 4970 (Nebenkosten des Geldverkehrs). Eine Gutschrift über den Kartenumsätzen wird abgelehnt.
- Kassentage vor dieser Version: Kartenanteil beim Zuordnen nachtragen. Das ERP bucht ihn als Ausgabe aus dem Kassenbuch, weil er nie Bargeld war.
- Es wird keine Einnahme gebucht. Bestehende Zeilen der Hash-Kette ändern sich nicht. **Lösen** storniert den Gebühren-Beleg.
- DB-Version 73. Betriebsanleitung D.11 und D.15. Tests in `tests/KasseKarteTest.php`.

### Geändert: Rechnungsnummer von ERP-Aufträgen im Bankabgleich
- Steht die Rechnungsnummer eines ERP-Auftrags (z. B. 2026-0002) im Verwendungszweck, erkennt der Bankabgleich sie jetzt wie die Auftragsnummer „A-6“.

## [0.135.0] – 2026-12-15

### Behoben: Newsletter fehlte im Menü des ERP
- Die Seite „Newsletter“ war in der neuen ERP-Oberfläche keinem Platz zugeordnet und landete deshalb im Profilmenü. Sie steht jetzt unter Verkauf im Reiter „Marketing“, neben Kurzlinks, Besucher und Affiliates.
- Test: `tests/ErpNavigationLayoutTest.php` stellt sicher, dass jede ERP-Seite einen festen Platz hat.

## [0.134.0] – 2026-12-15

### Neu: Newsletter schreiben und in Paketen versenden (Verkauf → Newsletter)
- Neues Modul `Modules\Newsletter`. Es sendet an die bestätigten Abonnenten (Double-Opt-in aus dem Theme), mit Segmenten Alle, Händler (Adresse steht bei den B2B-Kontakten) und Endkunden.
- Entwurf, Testmail und Versand in Paketen: Standard 20 Mails alle 5 Minuten (neuer Zeitplan `lw16_newsletter_tick`), einstellbar bis 200. Abgemeldete werden auch mitten in einer Sendung übersprungen.
- Eigener SMTP-Zugang in den Newsletter-Einstellungen (Passwort verschlüsselt über `MailCrypto`), dazu Absendername, Absenderadresse, Antwortadresse, Rücklaufadresse (Return-Path) und Fußzeile. Der Haken „Auch für alle anderen Mails nutzen“ leitet `wp_mail()` über denselben Zugang. WP Mail SMTP wird damit überflüssig.
- Jede Mail trägt Abmeldelink und `List-Unsubscribe` mit One-Click-Hinweis. Links auf die eigene Website bekommen `utm_source=newsletter`, `utm_medium=email` und eine `utm_campaign` je Sendung.
- Auswertung je Sendung: gesendet, Fehler, seither abgemeldet, Bestellungen und Umsatz über die WooCommerce-Herkunft (`utm_campaign`), nach Erstattungen. Keine IP-Speicherung, keine Öffnungs- oder Klickverfolgung.
- Neue Tabellen `newsletter_sends` und `newsletter_queue` (DB-Version 72). Die Warteschlange wird 90 Tage nach Ende einer Sendung gelöscht und gehört zum DSGVO-Löschen.
- Neues Recht `verkauf.newsletter` (WordPress-Recht `manage_woocommerce`).
- Test: `tests/NewsletterRulesTest.php`.
- Betriebsanleitung: neues Kapitel „Newsletter“.

## [0.133.0] – 2026-12-15

### Behoben: Fehler 500 beim Besucherzähler
- Die Meldung `POST /lw16/v1/pv` antwortete mit „kritischer Fehler“. Der Schnellweg (`Traffic::maybe_serve`) läuft beim Laden des Plugins, bevor WordPress `wp_rand()` kennt (steht in `pluggable.php`). `Presence`, `Flow`, `Stat` und `Traffic` riefen es auf. Sie nutzen jetzt `mt_rand()`. Die Zählung funktioniert wieder.
- Test: `tests/FruehLadenTest.php` stellt sicher, dass diese Klassen keine Funktionen aus `pluggable.php` aufrufen.

## [0.132.0] – 2026-12-15

### Geändert: Ladezeit (PageSpeed „Effiziente Verweildauer im Cache“)
- Neue Klasse `Core\BrowserCache`: Das Plugin schreibt beim ersten Aufruf des Adminbereichs einen Block „Lindenweg16 Browser-Cache“ in die `.htaccess`. Schriften laufen 1 Jahr, Bilder 6 Monate, CSS und JS 1 Monat. Text-Dateien werden komprimiert. Fehlen die Apache-Module `mod_expires` oder `mod_deflate`, ignoriert der Server den Block.
- Der Block entsteht nicht, wenn die `.htaccess` nicht beschreibbar ist oder eine andere Regel (z. B. LiteSpeed Cache) schon `ExpiresByType` setzt. Beim Deaktivieren des Plugins verschwindet er wieder. Abschalten: Filter `lw16_browsercache_aktiv` auf `false`.
- Sicherung: Nach dem Schreiben ruft das Plugin die Startseite auf. Antwortet der Server mit einem Fehler 5xx (z. B. weil `AllowOverride Indexes` fehlt), entfernt es den Block sofort wieder. Ein Wechsel des Filters `lw16_browsercache_aktiv` auf `false` entfernt den Block ebenfalls.
- Hinweis: Dateien aus Theme und Plugin tragen die Version oder die Änderungszeit in der Adresse. Eine neue Version lädt deshalb sofort neu.
- Test: `tests/BrowserCacheTest.php`.

## [0.131.0] – 2026-12-14

### Neu: Kalender mit To-dos, Wartung, Wiedervorlagen und Druckplatten
- Neue Seite „Kalender“ (Produktion → Kalender, Recht `fertigung.kalender`). Ein Monatsblick zeigt To-dos, Wartungen der Geräte, Wiedervorlagen der Kontakte und die geplanten Druckplatten.
- Zu jeder Platte stehen Druckzeit und der Zeitpunkt zum Plattenwechsel. Er folgt den Wechsel-Zeitfenstern aus dem Plattenplan (`PlateQueue`).
- To-dos gehören einer Person: mit Datum, optionaler Uhrzeit und Notiz anlegen, ändern, abhaken und löschen. Man kann ein To-do einer anderen Person zuteilen; beide sehen es (`Erp\Todos`, Option `lw16_erp_todos`).
- Wartungen: Die regelmäßigen Wartungen (wöchentlich, monatlich, jährlich) stehen am Tag der nächsten Fälligkeit. Überfälliges steht heute. Düsentausch nach Betriebsstunden hat kein Datum und fehlt.
- Standard-Zuständigkeiten: Wer das Recht „Rechte vergeben“ hat, legt je Bereich eine Person fest (Plattenwechsel je Drucker, Wartung je Gerät, Nachfassen bei Kunden). Ohne Eintrag sehen alle den Termin (`Erp\Duties`, Option `lw16_erp_calendar_duties`).
- Kalender-Abo fürs Handy: Jede Person hat einen eigenen geheimen Link (`/lw16/v1/erp/kalender.ics?key=…`) mit den eigenen Terminen der nächsten 90 Tage als ICS. Der Plattenwechsel erinnert 15 Minuten vorher. Der Link lässt sich neu erzeugen; wer das Recht verliert, bekommt nichts mehr.
- Startseite „Heute“: Neue Karte „Kalender“ mit nächstem Plattenwechsel, fälligen Wartungen, überfälligen To-dos sowie den Terminen von heute und der nächsten Tage (`GET /erp/kalender/heute`). Sie erscheint nur mit dem Kalender-Recht.
- Neue Klassen `Erp\CalendarFeed` (Termine, ICS) und `Erp\Pages\Kalender` (Routen). Tests in `tests/ErpKalenderTest.php`.

## [0.130.1] – 2026-12-14

### Behoben: Reihenfolge der ERP-Aufträge in „Letzte Bestellungen“
- Die fünf neuesten ERP-Aufträge werden nach Auftragsdatum gewählt, bei gleichem Datum nach ID. Vorher entschied die ID, und ein Auftrag mit neuerem Datum konnte fehlen.

## [0.130.0] – 2026-12-14

### Behoben: ERP-Aufträge fehlten in Zahlen → Übersicht
- „Umsatz Monat“ und „Umsatz Jahr“ zählen jetzt auch bezahlte ERP-Aufträge ohne Shop-Bestellung, am Zahltag wie in der EÜR. Aufträge mit Shop-Bestellung zählen nur über den Shop, nie doppelt.
- Die Liste „Letzte Bestellungen“ zeigt bestätigte ERP-Aufträge mit Nummer „A-…“. Entwürfe und stornierte Aufträge fehlen.

## [0.129.0] – 2026-12-14

### Behoben: GoBD-Prüfung meldete jede Zeile als verändert
- Beträge gehen jetzt in fester Schreibweise in den Hash ein (`HashChain::amount_text`). Vorher passte der gespeicherte Hash („84.6“) nicht zum Wert aus der Datenbank („84.60“), und die Prüfung meldete alle Zeilen als „Inhalt verändert“.
- Die vorhandenen Hashes bleiben gültig. Nachgerechnet an allen 23 Zeilen im Shop (Stand 14.12.2026): vorher 23 Fehler, jetzt 0.
- Tests in `tests/HashChainBetragTest.php`, auch mit den echten Rechnungszeilen.

### Behoben: Journal und EÜR zeigten verschiedene Einnahmen
- Der Tagesabschluss der Marktkasse schreibt seinen Beleg gleich fest. Erst dann entsteht die Buchung im Journal. Vorher zählte die EÜR den Marktumsatz, das Journal nicht.
- Rechnungen zu ERP-Aufträgen buchen die Einnahme erst am Zahltag (Zuflussprinzip), nicht mehr am Rechnungstag. Bar und PayPal sofort, Überweisung beim Zahlungseingang über Bankabgleich, Offene Posten oder von Hand (`BuchungRepository::create_from_auftrag_zahlung`). Die Buchung steht auf dem Erlöskonto (8195 als Kleinunternehmer).
- Schon vorhandene Buchungen bleiben stehen (GoBD).

### Neu: Teilerstattungen im Journal
- Eine Teilerstattung im Shop wird als Buchung auf dem Erlöskonto gebucht und mindert die Einnahme (`woocommerce_order_partially_refunded`). Erstattungen vor der Rechnung werden beim Schreiben der Rechnung nachgebucht.
- Wird die Rechnung storniert (volle Erstattung, Stornierung der Bestellung oder Storno von Hand), storniert das Plugin die Teilerstattungen mit.

### Neu: Eigenbeleg auf Erlöskonten
- Das Belegformular bietet jetzt auch Erlöskonten an, zum Beispiel 8195 für Trinkgeld auf dem Markt. Betriebsanleitung D.10 „Eigenbeleg für Einnahmen ohne Rechnung“.

## [0.128.0] – 2026-12-14

### Neu: Slicing-Worker aus dem ERP steuern
- Neuer Reiter **Slicing-Worker** unter Bambu-Lab-Drucker. Er zeigt, ob der Worker online ist, seine Version, die OrcaSlicer-Version, die laufende Platte und den letzten Fehler.
- Der Worker meldet sich jede Minute (`POST lw16-slicing/v1/worker/heartbeat`). Die Antwort trägt Einstellungen und höchstens einen Befehl. Kein Zugriff ins Heimnetz nötig.
- Einstellungen im ERP: Zeitlimit je Platte, längste Abfragepause, Aufbewahrung der Fehlerordner, Download-Versuche. Leeres Feld = Wert aus `.env.slicing`.
- Befehle: **Neustart**, **Protokoll holen** (Worker-Protokoll und die 3 jüngsten Fehlerordner, `POST worker/logs`), **Aktualisieren**, **Zurück zur Version aus dem Image**. Neustart und Update laufen nur zwischen zwei Platten. Ein neuer Befehl bricht die Leerlauf-Pause des Workers ab, auch ohne Türklingel.
- Update nur per Knopf: Der Worker lädt `raspberry-pi/slicing_worker.py` aus dem Plugin (`GET worker/code`, nur bei offenem Update-Befehl) und prüft die SHA-256-Prüfsumme. Startet die geladene Fassung 3-mal ohne Lebenszeichen, läuft wieder die Image-Fassung. Ein neu gebautes Image verwirft die geladene Fassung.
- ERP-Routen `GET /erp/bambu/worker`, `POST /erp/bambu/worker/einstellungen`, `POST /erp/bambu/worker/befehl`, `POST /erp/bambu/worker/befehl/abbrechen`. Protokoll im Audit-Log.

### Geändert: Worker-Image
- `docker-compose.slicing-worker.yml` pinnt OrcaSlicer auf v2.4.2 (`ORCASLICER_VERSION`). Vorher holte jeder Neubau die neueste Version.
- Das Image notiert die OrcaSlicer-Version in `/opt/orcaslicer/LW16_VERSION`.
- Worker-Version 2.0.1 (`WORKER_VERSION` in `slicing_worker.py`). Einmalig neu bauen, siehe Betriebsanleitung D.20.
- Tests in `tests/SlicingWorkerControlTest.php` und `raspberry-pi/tests/test_slicing_remote.py`.

## [0.127.0] – 2026-12-14

### Neu: Nächste Druckplatte nach Zeitfenstern
- Ist die Platte am Bambu-Drucker frei, wählt das ERP die nächste wartende Platte selbst, statt strikt nach Freigabe (`Erp\PlateQueue::next_job()`, Regel in `Erp\PlateSchedule`).
- Reihenfolge: zuerst eine Platte mit **Als Nächstes drucken**, dann Platten mit Teilen für offene Bestellungen, dann Lagerplatten. Innerhalb jeder Gruppe gilt die Reihenfolge mit der frühesten Endzeit.
- Zeitfenster zum Plattenwechsel je Wochentag und Puffer vor Fensterende stellst du unter **Workflow → Einstellungen** ein. Vorgabe: Mo–Fr 6–7 und 17–23 Uhr, Sa–So 10–23 Uhr, 15 Minuten.
- Druckdauer aus dem geslicten G-Code (`slice_info.config`, je Job gemerkt), sonst die Schätzung der Platte.
- Workflow und Platten-Seite zeigen Platz im Plan, Start und Ende. Neuer Knopf **Als Nächstes drucken** (`POST /erp/runs/{id}/als-naechstes`, Recht „Plan freigeben“).
- Schlägt das Planen fehl, gilt die alte Reihenfolge nach Nummer.
- Sind alle Zeitfenster leer, gilt: Wechsel jederzeit. Meldet der laufende Druck noch keine Restzeit, rechnet der Plan mit seiner Druckdauer.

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

## [0.119.0] – 2026-12-09

### Neu: Bankkonto per FinTS abrufen (Vivid Business)
- **Über FinTS abrufen** auf der Seite Bankabgleich: holt Konten, Salden und Umsätze über FinTS 3.0 (PIN/TAN), nur lesend. Vorgaben für Vivid: Server `https://api.prime.vivid.money/fints`, BLZ `20220867`, Benutzerkennung = Handynummer mit +49.
- **Freigabe in der App:** Jede Anmeldung wird in der Bank-App freigegeben (entkoppeltes TAN-Verfahren). Der Zwischenstand liegt verschlüsselt in der Option `lw16_erp_fints_lauf` (höchstens 10 Minuten), der Browser fragt nach (`POST /erp/bank/fints/abrufen`, `/status`, `/abbrechen`). Kein stündlicher Abruf.
- **Umsätze:** CAMT über HKCAZ (durch `Bank::parse_camt()`), sonst MT940. Erster Abruf 90 Tage, danach ab 14 Tage vor dem letzten Abruf. Die Umsätze laufen durch die neue gemeinsame Strecke `Bank::ingest()` (wie der Datei-Upload): Fingerabdruck gegen Doppelte, Vivid-API-Umsätze werden um Name, IBAN und Verwendungszweck ergänzt, danach Regeln und automatische Zuordnung. Quelle `fints`.
- **Zeitraum je Konto:** Ein neu hinzugekommenes Konto bekommt beim ersten Abruf 90 Tage (Option `synced` je IBAN). Ist ein CAMT-Auszug nicht lesbar, bricht der Abruf ab, ohne den Stand weiterzuschalten.
- **Salden:** je Konto über HKSAL. Neue Konten bekommen `provider = 'fints'`. Konten der Vivid-API behalten ihren Live-Saldo.
- **Zugang** (`POST /erp/bank/fints`, Recht Einstellungen): Server, BLZ, Kennung, Produkt-ID der FinTS-Registrierung (Deutsche Kreditwirtschaft) und PIN. Die PIN wird mit libsodium verschlüsselt (wie der Vivid-Schlüssel) oder auf Wunsch nicht gespeichert und bei jedem Abruf eingegeben. Sie steht in keinem Protokoll. Lehnt die Bank die PIN ab oder meldet eine Sperre, löscht das ERP sie sofort und versucht es nie erneut (Vivid sperrt nach 5 Fehlversuchen).
- **Bibliothek:** nemiah/php-fints 4.2.0 und psr/log 3.0.2 (beide MIT) liegen unter `lib/` bei und werden nur bei Bedarf geladen (`Fints::load_library()`). FinTS braucht PHP 8.0, curl, mbstring und sodium.
- Betriebsanleitung D.11 um „FinTS einrichten“ und „FinTS-Abruf“ ergänzt. Tests in `tests/ErpFintsTest.php`.

## [0.118.1] – 2026-12-09

### Behoben: Kassenprodukte auf der Nachbestellseite
- Nachbestellseite und Preisliste zeigen nur noch Artikel, deren Shop-Produkt in der Kategorie Module, Sets oder Gutschein liegt (`ReorderPage::DEALER_CATEGORIES`, `article_in_dealer_range()`, Kategorien mit einer Abfrage für alle Artikel; ohne WooCommerce gilt weiter der Artikelstamm). Kassenprodukte (`pos_only`) fallen immer heraus. Eine Anfrage über den Link nimmt auch keine anderen Artikel an.

### Behoben: Grundpreis an der falschen Stelle
- Barverkauf ohne Kontakt (Aufträge im Backend) zahlt wieder die UVP; nur Aufträge mit Händler-Kontakt rechnen mit dem Grundpreis.
- Ohne Kleinunternehmerregelung bleibt der Stückpreis brutto (`DiscountResolver::net_base()` gibt dann `false`). Sonst hätte die Umsatzsteuer-Auswertung (`Steuer::vat_with_manual()`) aus einem Nettowert noch einmal Steuer herausgerechnet. Die Preisliste schreibt in dem Fall „inklusive“ statt „zuzüglich“ Umsatzsteuer.
- Gefunden in der Code-Prüfung von PR #225. Tests in `tests/ReorderColorTest.php` und `tests/BetriebDiscountTest.php`.

## [0.118.0] – 2026-12-09

### Neu: Preisliste drucken, als PDF speichern und per Mail senden
- **Preisliste je Händler** (Akte → Preisliste) mit drei Knöpfen: **Am ERP-Drucker drucken** (A4-Job `preisliste` in der Druckwarteschlange, Drucker wählbar, Vorgabe `lieferschein_druck_drucker`), **PDF speichern** und **Per Mail senden**. Das PDF baut `Erp\PriceListPdf` mit Briefkopf und Fußzeile aus `Kit`.
- **Mail mit Nachbestell-Link:** Entwurf mit Adresse (Rechnungs-Mail, sonst Kontakt-Mail), Betreff und Text zum Ändern; die Preisliste hängt als PDF an. Hat der Händler einen gültigen Link, steht er im Text. Sonst ersetzt das ERP den Platzhalter `[Nachbestell-Link]` beim Senden durch einen neuen Link. Aktivität in der Akte, Eintrag im Audit-Log, Sperre gegen Doppelversand (60 s).
- **Nachbestell-Link wieder anzeigen (DB_VERSION 68):** `reorder_tokens.token_enc` speichert den Link verschlüsselt (libsodium, Schlüssel aus `LW16_MAIL_KEY` bzw. den WordPress-Salts, wie `MailCrypto`). Gesucht wird weiter über den Hash. **Link anzeigen** in der Akte (`GET /erp/kontakte/{id}/link`, `no-store`, Audit-Log). Beim Widerruf wird der verschlüsselte Link gelöscht. Links aus der Zeit davor lassen sich erst nach einmal **Link ersetzen** anzeigen.
- **Händlerrabatt je Händler (DB_VERSION 68):** neues Feld im Händlerprofil `contact_profiles.base_discount_pct`. Er gilt ab dem ersten Euro; Staffelstufen gelten erst, wenn sie mehr bringen (`DiscountResolver::with_base_discount()`), nie addiert. Wirkt auf Preisliste, Nachbestellseite, Kommission und Aufträge.

### Geändert: Händler rechnen mit dem Grundpreis ohne Umsatzsteuer
- Grundpreis = UVP / (1 + USt-Satz) (`DiscountResolver::dealer_price()`, Einstellung `haendler_grundpreis_netto`, Vorgabe an; ohne Kleinunternehmerregelung immer an). Nachbestellseite, Kommissionsabrechnung und Aufträge im Backend setzen ihn als Stückpreis ein; Händlerrabatt und Staffel rechnen darauf, auch der Bestellwert für die Schwellen. Angebote bleiben bei der eingegebenen Zahl.

### Behoben: Preisliste rechnete mit Umsatzsteuer
- Die Preisliste teilte den Händlerpreis durch 1,19 und schrieb „zuzüglich 19 % Umsatzsteuer“, obwohl als Kleinunternehmer (§ 19 UStG) keine Umsatzsteuer berechnet wird, und passte nicht zu den Aufträgen. Sie zeigt jetzt UVP, Grundpreis und „Ihr Preis“ genau wie ein Auftrag und den Hinweis nach § 19 UStG.
- Betriebsanleitung: neues Kapitel B.23, B.12 und B.13 angepasst. Tests in `tests/ErpVerkaufTest.php` und `tests/BetriebDiscountTest.php`.

## [0.117.1] – 2026-12-08

### Behoben: „EÜR als PDF“ meldete „Der Link ist abgelaufen“
- Die ERP-Seiten bauten ihre Download-Links mit `wp_nonce_url()`. Das gibt HTML zurück (`&#038;_wpnonce=…`); vom JavaScript unverändert ins `href` gesetzt, kam die Prüfzahl nie an, und WordPress meldete „Der Link, dem du gefolgt bist, ist abgelaufen“.
- Alle Links in `includes/Erp/Pages/` nutzen jetzt `Shell::nonce_url()`: EÜR als PDF (Zahlen, Abschluss), Verfahrensdokumentation, Belegdateien und Rechnungen (Zahlen, Buchungen, Marketing), Picklisten-Druck, Etikettenbogen, Mail-Anhänge und Verfahrensdoku Betrieb.
- `tests/ErpDownloadLinkTest.php` prüft jetzt auch `includes/Erp/Pages/` (bisher nur `includes/Erp/`, darum fiel der Fehler nicht auf).

## [0.117.0] – 2026-12-07

### Geändert: Sendungsstatus im Klartext statt DHL-Kürzel
- **Klartext aus der DHL-Antwort:** `DhlTracking::parse_response()` nimmt für Status und Ereignisse den ersten Text aus `description`, `status`, `remark`, der kein bloßes Kürzel wie „AE“ ist (`readable_from()`, höchstens 100 Zeichen). Das Kürzel bleibt je Ereignis in `kuerzel` erhalten.
- **Statusklasse mitgespeichert (DB_VERSION 67):** neue Spalte `tracking_cache.status_code` (`pre-transit`, `transit`, `delivered`, `failure`, `unknown`), je Ereignis `code`. Liefert die DHL nur ein Kürzel, zeigt das ERP die Klasse auf Deutsch: „Sendungsdaten an DHL übermittelt“, „Unterwegs“, „Zugestellt“, „Problem bei der Zustellung“, „Status unbekannt“ (`status_label()`, `status_text()`). Kürzel werden nicht geraten.
- **Anzeige:** Kundenkonto ohne Kürzel (`event_label()`); Metabox der Bestellung, Versandliste, ERP-Versand und Versandmonitor zeigen den Klartext, das Kürzel klein in Klammern. Fehlermeldungen bleiben unverändert (rot im Versandmonitor).
- **Fortschritt:** Die Stufe (Versendet/Unterwegs/In Zustellung/Zugestellt) folgt der Statusklasse, wenn bekannt (`step_for()`), sonst wie bisher dem Text.
- **Abruf:** Der Cron fragt Pakete mit Statusklasse `delivered` nicht mehr ab, auch wenn ihr Status ein Klartext statt „zugestellt“ ist.
- Ältere Stände ohne Statusklasse heißen bis zum nächsten Abruf „Statusmeldung der DHL“. Betriebsanleitung B.8 „Status im Klartext“, B.9 angepasst. Tests in `tests/DhlTrackingStatusTest.php`.

## [0.116.0] – 2026-12-07

### Neu: „Heute“ meldet, was gefertigt werden muss
- **Karte „… Artikel fehlen – Platten planen“** auf „Heute“ (und damit im Überblick und im Tagesüberblick am Morgen): Artikel unter ihrem Sollbestand im ERP-Lager oder bestellt und nicht da, abzüglich Bestand und dem, was schon auf Platten oder in Aufträgen steckt. Gedrucktes und Montiertes je eine Karte („… Montage planen“), darunter die ersten zwei Artikel mit Menge und Grund, Bestelltes zuerst; der Knopf führt in den Workflow. Recht `fertigung.workflow`. Ohne Hochrechnung aus dem Verkauf, weil „Heute“ jede Minute neu lädt (`Tasks::plan_tasks()`, Rang zwischen Wartung und Nachbestellen).
- **Kassenprodukte ausklammern:** Neuer Schalter in den Workflow-Einstellungen „In der Kasse angelegte Produkte ausklammern“ (`skip_pos`, von selbst an). Artikel mit `pos_only` erzeugen dann keinen Bedarf (`DemandPlanner::collect()`, auch Bedarfsseite, Lager → Bedarf und Prognose), keine Hochrechnung im Workflow und keinen Nachbestell-Alarm (`ProcurementAlert::purchased_articles()`).
- Betriebsanleitung A.2: Abschnitt „Wenn etwas fehlt: Platte planen“ mit Schaubild und neuer Zeile in der Kartentabelle; A.3 (Einstellungen) und D.15 (Kassenprodukte) ergänzt. Tests in `tests/ErpKassenprodukteAusklammernTest.php`.

## [0.115.0] – 2026-12-07

### Neu: Mehrere Pakete je Bestellung verfolgen
- **Jedes Paket eine Zeile:** Die Sendungsverfolgung (`lw16_tracking_cache`) führt jetzt jede Sendungsnummer einer Bestellung einzeln, statt nur eine je Bestellung. Jedes gültige DHL-Label kommt beim Erzeugen dazu, stornierte oder im ERP ausgeblendete Labels fallen heraus (`DhlShipping::sync_tracking()`, `DhlTracking::plan_sync()`). Von Hand eingetragene Nummern bleiben, sie können ein anderswo frankiertes Paket sein. Der Cron fragt jedes Paket einzeln ab.
- **Kundenkonto „Wo ist mein Paket?“:** „Deine Bestellung kommt in N Paketen“, jedes Paket als eigene Karte mit Stand-Schild (Versendet/Unterwegs/Zugestellt), Sendungsnummer und aufklappbarem Verlauf – offen, solange das Paket unterwegs ist, zugeklappt, wenn es zugestellt ist. Mit nur einem Paket bleibt die Ansicht wie bisher. Der Fortschritt steht so weit wie das langsamste Paket (`DhlTracking::combined_step()`), „Zugestellt“ erst, wenn alle da sind. Voraussichtliche Lieferung: das späteste Datum der offenen Pakete.
- **Bestellung im Shop, Kasten „DHL Sendungsverfolgung“:** jedes Paket mit Nummer und Stand; Nummer berichtigen, „Weiteres Paket“ von Hand eintragen, Nummer leeren nimmt das Paket heraus. „Alle jetzt abrufen“. Eine geänderte Nummer beginnt ohne den Stand der alten.
- **Überall alle Pakete:** Bestellliste (Spalte „Versand“, z. B. „Unterwegs (2 Pakete)“), Versandliste im Betrieb, ERP-Versand (`tracking_more`), Versandmail und Versandmonitor. „Status jetzt abrufen“ im Versandmonitor holt nur das eine Paket (`lw16_refresh_tracking&nummer=…`).
- Betriebsanleitung B.8: Schaubild und Abschnitt „Sendungsverfolgung bei mehreren Paketen“; B.9 angepasst. Tests in `tests/DhlTrackingPaketeTest.php`.

### Geändert
- **Datenbank (DB_VERSION 66):** `tracking_cache` eindeutig über `order_nummer (order_id, tracking_nummer)`, `order_id` nur noch einfacher Index. Beim Update werden für alle gültigen Labels fehlende Zeilen nachgetragen (`Installer::backfill_parcels()`) – z. B. das zweite Paket von Bestellung 1157, das bisher nie verfolgt wurde.
- Eine Sendungsnummer aus einem fremden Plugin wird beim Statuswechsel nur übernommen, wenn die Bestellung noch gar keine Sendung hat (sonst droht ein Phantom-Paket mit der Nummer eines stornierten Labels). Die manuell eingetragene Nummer im ERP-Versand kommt als weiteres Paket dazu, statt die bisherige zu ersetzen.

## [0.114.0] – 2026-12-07

### Neu: Versandmonitor – DHL-Labels und Sendungsstatus auf einen Blick
- **Neue Seite „Versandmonitor“** unter Verkauf (wp-admin: `lw16-betrieb-versandmonitor`, im ERP unter Verkauf → Bestellungen). Nur Anzeige: kein Label, kein Storno, keine Mail. Kennzahlen (aktive/stornierte Labels, aktive mit/ohne Trackingstatus, Nettokosten aktiver Labels, Auffälligkeiten), Tabellen „Auffälligkeiten“, „Erzeugte Labels“ (Haken „Stornierte ausblenden“, stornierte gedämpft, aktive ohne Status als „kein Status“ markiert, Bestellnummer verlinkt), „Trackingstatus je Sendungsnummer“, „Ereignisverlauf“ (neueste zuerst, kaputtes `events`-JSON wird abgefangen) und „Shiptastic-Sendungen“ mit Bestellstatus (HPOS: `wc_orders`, sonst `posts`). Im Kopf „Trackingstatus zuletzt abgerufen“ und der Hinweis, dass der Status aus dem Cache kommt und DHL-Kürzel ungedeutet stehen.
- **Auffälligkeiten:** aktives Label ohne Eintrag im Tracking-Cache; Abruf mit Fehler („API-Fehler: …“, „Fehler: …“, rot); Shiptastic-Sendung `ready-for-shipping` bei abgeschlossener Bestellung; Shiptastic-Trackingnummer passt zu keinem aktiven Label derselben Bestellung (nur mit aktiven Labels, ohne Retouren).
- **„Status jetzt abrufen“** je Sendung nutzt den vorhandenen Einzelabruf (`lw16_refresh_tracking`, Nonce, Recht `lw16_mod_produktion`, nur mit Tracking-API-Schlüssel) und kehrt danach zum Versandmonitor zurück (`zurueck=versandmonitor`).
- Logik in `Modules\Betrieb\ShippingMonitor` (reine Funktionen), Seite `Admin\ShippingMonitorPage`. Tests in `tests/BetriebShippingMonitorTest.php`. Betriebsanleitung: neues Kapitel B.9 „Versandmonitor“ mit Schaubild.

### Geändert
- **Neues ERP-Recht `verkauf.versandmonitor`** (setzt `verkauf.versand` voraus), in den Vorlagen „Packtisch“ und „Betriebsleitung“. Vollzugriff und Nutzer ohne gespeicherte Rechteliste haben es von selbst; wer eine eigene Rechteliste hat, bekommt es unter Benutzer & Rechte dazu.

## [0.113.1] – 2026-12-05

### Geändert
- **Kasse, Schnellanlage von Produkten:** Neben „Foto aufnehmen“ (Kamera) gibt es jetzt **„Bild hochladen“** – ein vorhandenes Bild aus Galerie oder Dateien wird übernommen und wie das Kamerafoto verkleinert. Gilt für Anlegen und Ändern von Kassenprodukten. Betriebsanleitung (Kassenprodukte) ergänzt.
- **Tests/CI:** `composer.json` erlaubt für die Entwicklungs-Abhängigkeit PHPMailer auch `^7.0` – Composer lehnt alle 6.x-Versionen inzwischen wegen Sicherheitsmeldungen ab, die Test-Installation scheiterte.

## [0.113.0] – 2026-12-04

### Neu: Versandbogen – DHL-Label und Lieferschein auf einem A4-Klebebogen
- **Ein Bogen, zwei Aufkleber:** Mit der Einstellung „Versandbogen“ (`versandbogen_aktiv`, Vorgabe aus) entsteht beim DHL-Label **ein** Druckauftrag `versandbogen` an den A4-Drucker (`lieferschein_druck_drucker`). Der Pi setzt das Label gedreht und unverkleinert auf die obere, den Lieferschein auf die untere Hälfte eines A4-Klebebogens mit zwei Etiketten (210 × 148 mm). Kein eigener Lieferschein bei „Kommissioniert“, kein Label am Etikettendrucker – im Drucker liegen nur Klebebögen.
- **Lieferschein im Format A5 quer:** `PackingSlipGenerator::generate( $id, $notiz, 'a5' )`, kompakt mit Firmenzeile statt CI-Kopf; ein langer Lieferschein läuft über mehrere A5-Seiten, die der Pi auf die folgenden Etiketten setzt. Je Bestellung ein Lieferschein: Das zweite Paket bekommt einen Bogen nur mit Label (`PrintQueueService::sheet_needs_note()`).
- **Schnittstelle:** `GET /jobs/{id}/file?part=lieferschein` liefert die zweite Datei (Pfad nur aus der Datenbank, `PrintJobRepository::file_for_part()`); Jobs tragen `layout` und `parts`.
- **Pi-Client:** `compose_shipping_sheet()` mit PyMuPDF (neu `requirements-versandbogen.txt`); ein Label, das nicht auf ein Etikett passt, wird endgültig abgelehnt statt verkleinert. Feinkorrektur `VERSANDBOGEN_OFFSET_X_MM` / `_Y_MM`.
- Doku: README-Abschnitt „Versandbogen“, `PRINTING.md`; Betriebsanleitung B.7 „Versandbogen“ mit Schaubild, Hinweis in D.20. Tests in `tests/PrintQueueLieferscheinTest.php` und `raspberry-pi/tests/test_print_client.py` (setzen einen echten Bogen zusammen).

### Geändert
- **Datenbank (DB_VERSION 65):** `print_queue_jobs` um `extra_path`.

## [0.112.0] – 2026-12-04

### Neu: Lieferschein automatisch am A4-Drucker (Raspberry Pi)
- **Lieferschein von selbst:** Wechselt eine Bestellung auf „Kommissioniert“ – oder entsteht vorher ihr DHL-Label –, erzeugt das ERP den Lieferschein (`PackingSlipGenerator`, unverändert ohne Preise, Sets aufgelöst) und legt ihn als Job `delivery_note` (210 × 297 mm) in die Druck-Warteschlange des A4-Druckers. Je Bestellung genau einmal (Sperre `druck_ls_<id>`). Neue Einstellungen „Lieferschein automatisch drucken“ (`lieferschein_druck_automatisch`, Vorgabe aus) und „Drucker-ID des A4-Druckers“ (`lieferschein_druck_drucker`, Vorgabe `a4`). `PrintQueueService::on_order_status_changed()`, `enqueue_delivery_note()`.
- **Erst Lieferschein, dann Label:** Das DHL-Label bekommt `depends_on` = Lieferschein-Job und wird erst ausgeliefert, wenn dieser gedruckt, gescheitert oder abgebrochen ist – höchstens 10 Minuten (`PrintJobRepository::waits_for_dependency()`).
- **Automatisch neue Versuche:** `POST /jobs/{id}/failed` legt einen Job bis zum dritten Versuch mit Pause wieder hin (1, dann 2 Minuten, `retry_at`), danach bleibt er „Fehler“ (`PrintJobRepository::after_failure()`). Mit `final=1` meldet der Client einen Fehler, den ein neuer Versuch nicht behebt; Testetiketten werden nicht wiederholt. Die Antwort nennt den neuen Status. „Erneut senden“ im ERP zählt die Versuche neu (`PrintJobRepository::requeue()`).
- **Pi-Client** (`haster_print_client.py`): A4-Jobs mit `media=A4`, einseitig; wartet nach `lp` auf das Ende des CUPS-Auftrags und bricht ihn bei gestoppter Queue oder nach `CUPS_JOB_TIMEOUT` (180 s) ab, damit nach dem neuen Versuch nichts doppelt kommt. Trockenlauf `DRY_RUN=true` (loggt nur, ändert keinen Job). `HASTER_ENV_FILE` wählt die Konfiguration; neue systemd-Vorlage `haster-print@.service` für mehrere Drucker an einem Pi, Beispiel `.env.a4.example`.
- **`raspberry-pi/setup-samsung.sh`:** richtet den Samsung SCX-4200 idempotent als CUPS-Queue `samsung_a4` ein (`printer-driver-splix`, A4, 600 dpi, einseitig, nicht Standarddrucker).
- **ERP, Etikettendrucker:** Aufträge zeigen ihre Art (DHL-Label, Lieferschein, …) und „Neuer Versuch ab …“; Testseite im Format „A4-Blatt“.
- **Lieferschein** mit Spalte „Art.-Nr.“ (SKU).
- Doku: `raspberry-pi/PRINTING.md` (Bestand und Ablauf), README-Abschnitt „Lieferschein-Drucker (A4)“ mit Fehlersuche. Betriebsanleitung: B.7 „Automatisch am A4-Drucker“, D.20 „Lieferschein-Drucker (A4) einrichten“, je mit Schaubild.
- Tests: `tests/PrintQueueLieferscheinTest.php` (Lebenszyklus, Reihenfolge, Auslöser, REST-Anmeldung), `raspberry-pi/tests/test_print_client.py`.

### Geändert
- **Datenbank (DB_VERSION 64):** `print_queue_jobs` um `depends_on` und `retry_at`.
- Ein Druckfehler ist nicht mehr sofort endgültig – das gilt auch für den bestehenden Etikettendrucker. Ältere Pi-Clients schicken kein `final`; ein Formatfehler wird dann dreimal versucht.

## [0.111.0] – 2026-12-04

Ziel dieser Version: den Server entlasten. Auf dem geteilten Webspace arbeiten nur wenige PHP-Prozesse gleichzeitig; jede Anfrage, die einen davon festhält, lässt Besucher warten (bei zehn gleichzeitigen Aufrufen stieg die Antwortzeit von 0,8 auf 2,5 s, gelegentlich kam HTTP 500).

### Neu: Systemprüfung „Serverlast“, einstellbarer Mailabruf
- **Systemprüfung, Bereich „Serverlast“** (`/lw16/v1/erp/einstellungen/systempruefung` und klassische Systemprüfung): warnt, wenn ein Pi-Programm noch `wait` > 0 schickt (veraltete Version mit Long-Polling, Vermerk zwei Tage in der Option `lw16_pi_wait_alt`), wenn mehr als 500 Hintergrundaufgaben fehlgeschlagen sind, wenn der Live-Takt der Besucherzählung an ist und wenn eine Option größer als 1 MB ist (z. B. `jetpack_log` – wird nur gemeldet, nie gelöscht). `includes/Core/ServerLoad.php`.
- **Mailabruf einstellbar:** `lw16_mail_sync` läuft jetzt alle 30 Minuten (vorher alle 5), wählbar 10/15/30/60/120 Minuten unter Mailbox → Postfächer („Abruf alle“, Einstellung `mail_sync_minuten`). Ein Lauf dauert höchstens 25 Sekunden; was übrig bleibt, holt der nächste Lauf, beginnend beim Postfach, an dem der letzte aufgehört hat. „Jetzt abrufen“ und der Abruf beim Öffnen bleiben.
- Betriebsanleitung: neuer Abschnitt „Serverlast“ in D.18 mit Schaubild; D.17, D.20, D.21 und D.25 auf die neuen Takte angepasst.

### Geändert
- **Kein Long-Polling mehr:** `GET /jobs` von Etikettendrucker (`PrintQueueRestApi`), Bambu-Bridge (`BambuRestApi`) und Slicing-Worker (`SlicingRestApi`) antwortet sofort mit 200 und Liste oder 204 – ohne Schleife, `usleep` und `set_time_limit`. Der Parameter `wait` wird noch angenommen, aber ignoriert; `clamp_wait()` liefert ohne Angabe und bei 0 oder negativ jetzt 0. `release_stale_locks()` läuft höchstens einmal je Minute und Warteschlange (Transient `lw16_stale_<kanal>`, `DevicePoll`). Die Bambu-Antwort trägt `X-LW16-Erwartet: 1`, wenn ein Auftrag nur auf die freie Platte wartet. Ein Bambu-Drucker gilt nach 180 s (vorher 120 s) ohne Meldung als offline, passend zum selteneren Lebenszeichen.
- **Pi-Programme fragen in Abständen:** `haster_print_client.py` mit `LONG_POLL_ENABLED=False` als Vorgabe, Leerlauf 10 s, verdoppelt bis 60 s, nach einem Job sofort wieder 10 s. `bambu_bridge.py` und `slicing_worker.py`: 5 s, verdoppelt bis 60 s; die Bridge bleibt bei höchstens 15 s, solange ein Druck läuft oder ein Auftrag erwartet wird (`BUSY_POLL_MAX`). Bambu-Status nur bei echter Änderung, sonst alle 120 s (`STATUS_HEARTBEAT`, vorher 60). README und `.env`-Beispiele angepasst, die Long-Polling-Empfehlung ist gestrichen.
- **Besucherzählung:** Der Live-Takt (`besucher_live_takt`) ist neu von selbst aus; bestehende Einstellungen bleiben, wie sie sind. Eingeschaltet meldet sich eine Seite jede Minute statt alle 25 s; eine Seite gilt 150 s (vorher 90 s) als offen. Der Schnellweg für die Zählung (`Traffic::maybe_serve()`) antwortet jetzt beim Laden der Plugin-Datei, noch vor WooCommerce und dem übrigen Plugin – nur wenn WooCommerce aktiv ist.
- **ERP-Hintergrundabfragen:** Alle Abfrageschleifen laufen über einen gemeinsamen Helfer (`poll()` in `assets/erp/erp.js`), der im verborgenen Tab pausiert und beim Zurückkehren eine überfällige Abfrage sofort nachholt. Mindestabstand 60 s, Kommissionierung 30 s (Untergrenze 20 s). Druckfarm-Kiosk 5 → 60 s, Druckerakte, Platte/Run und Produktion 10 → 60 s, Workflow-Board 15 → 60 s, Live-Bildschirm 15 → 60 s, Besucher jetzt 10 → 60 s, Bambu-Karten im wp-admin 5 → 60 s. Reine Uhren zeichnen nur im sichtbaren Tab. WordPress-Heartbeat auf ERP-Seiten 60 s (`Lindenweg16\Erp\Heartbeat`).
- **Zeitgesteuerte Aufgaben entzerrt:** Die Wartung von DHL-Druck, Bambu und Slicing und der Mailabruf starten jetzt in verschiedenen Minuten (Versatz 1, 2, 3 und 4 Minuten) statt alle in derselben Sekunde. Bestehende Einplanungen werden beim Update einmalig neu angelegt (Option `lw16_einplanung_stand`).
- **Datenbank aufräumen:** Fehlgeschlagene Action-Scheduler-Aufgaben gehören jetzt zur regelmäßigen Bereinigung (Filter `action_scheduler_default_cleaner_statuses`, nach 30 Tagen). Einmalig nach dem Update löscht der Job `lw16_db_aufraeumen` in Häppchen von höchstens 20 s alle Fehlschläge älter als 30 Tage und alle Aufgaben mit Hook-Präfix `pinterest` (inkl. `pinterest_for_woocommerce`) samt Logeinträgen. `includes/Core/Housekeeping.php`.

### Behoben
- **2.488 Fehlschläge von `lw16_postpurchase_mails`:** Der Job war bis 0.97.5 als täglicher Job eingeplant, aber kein Code hörte auf ihn („no callbacks are registered“). Der Action Scheduler plante ihn nach den Fehlschlägen nicht mehr nach; die stündliche Prüfung `ensure_recurring()` fand dann keinen Lauf und legte einen neuen an – so entstand etwa ein Fehlschlag je Stunde (1. 9. bis 9. 11. 2026). Behoben ist das seit 0.97.5; neu prüft ein Test, dass jeder eingeplante Job einen Rückruf hat, und die Altlast wird jetzt gelöscht.

## [0.110.0] – 2026-12-03

### Neu: Geführte Touren im ERP
- **Touren auf den echten Seiten:** Ein Overlay dunkelt den Bildschirm ab, hebt einen Knopf oder ein Feld hervor und erklärt es in einer Sprechblase („Schritt 2 von 6“). Drei Arten von Schritten: *zeigen* (weiter mit „Weiter“), *tun* (die Person klickt selbst, erst dann geht es weiter) und *sperre* (nur gezeigt; der Klick ist während der Tour gesperrt – „Label erzeugen“ kostet Porto, „Versendet“ schreibt dem Kunden).
- **Drei Touren zum Start:** „Die Oberfläche kennenlernen“ (Heute, für alle), „Bestellung picken“ (Picklisten) und „Paket packen und versenden“ (Versandboard bis zur Bestellung). Wer eine Seite nicht in seiner Navigation hat, sieht ihre Tour nicht.
- **Starten:** Vorschlag „Neu hier?“ unten rechts beim ersten Besuch einer Seite mit Tour (abschaltbar je Tour), neuer Eintrag **Profilmenü → Geführte Touren** (am Handy unter „Mehr“), Liste oben auf der Seite „Anleitungen“ und die Adresse `#/tour/<kennung>`.
- **Robust:** Seitenwechsel pausiert die Tour („Weitermachen“ führt zurück), sie übersteht Neuladen (sessionStorage) und das Auffrischen der Seiten alle 30 s. Fehlt ein Element (z. B. keine offene Pickliste), erklärt die Tour den Schritt ohne Markierung; optionale Schritte (Stempeluhr, Beileger) entfallen still. Esc bricht ab, Pfeiltasten blättern.
- **Stand je Person:** fertig, abgebrochen (mit Schritt) oder ausgeblendet in den Benutzer-Metadaten `lw16_erp_touren`; neue Routen `GET /erp/touren` und `POST /erp/touren/{id}` (jede Person mit ERP-Zugang, nur der eigene Stand). Erledigt bleibt erledigt.
- **Feste Anker statt CSS-Klassen:** Die Schritte zeigen auf `data-tour="…"` in `assets/erp`. Definitionen in `includes/Erp/Tours.php`, Oberfläche in `assets/erp/pages/touren.js` und `touren.css`.
- Betriebsanleitung: neues Kapitel 3 „Geführte Touren: das ERP zeigt es dir“ mit Schaubild, Hinweise in B.3 und B.6. Tests: `tests/TourenTest.php` – prüft unter anderem, dass jeder Anker im Code und jedes genannte Kapitel in der Anleitung existiert.

## [0.109.0] – 2026-12-03

### Neu: Tagesüberblick morgens als Benachrichtigung aufs Handy – mit allen offenen Punkten
- **Viel mehr drin:** Der Überblick nimmt jetzt alle Aufgaben aus „Heute“ (Platten, Montage, Kommissionieren, Packen, Nachbestellen, Wartung, überfällige Lieferungen und Rechnungen, Wiedervorlagen, Affiliate-Auszahlungen, Dauerbuchungs-Rechnungen, ungelesene Mails) und ergänzt: Shop-Bestellungen, die seit über fünf Tagen auf Zahlung warten; **alle** offenen Reklamationen mit Alter (vorher erst ab 14 Tagen); offene Support-Anfragen; ausverkaufte Artikel mit Zahl der Wartenden; E-Rechnungen ohne Beleg; Angebote, die in sieben (statt drei) Tagen ablaufen. Zur Einordnung, nicht gezählt: Umsatz gestern, wer heute abwesend ist, Wiedervorlagen der nächsten sieben Tage. Bisher fehlte die ganze Heute-Liste – die Mail zeigte oft nur einen Punkt.
- **Je Person und nach Rechten:** Jede Person bekommt ihre eigenen Punkte; Abschnitte erscheinen nur mit dem passenden Recht (`Digest::sections( $user_id )`).
- **Benachrichtigung statt Mail:** Neue Meldungsart `tagesueberblick` („Tagesüberblick am Morgen“, von selbst an, für alle mit ERP-Zugang). Titel „Heute: N offene Punkte“, darunter die ersten Punkte (`Digest::push_text`). Ein Tipp öffnet die neue Seite **#/ueberblick** mit allen Punkten als Links; auf „Heute“ führt ein Link dorthin. Knopf „Jetzt schicken“ zum Ausprobieren (`POST /erp/ueberblick/senden`), Liste per `GET /erp/ueberblick`.
- **Morgens statt abends:** Der Versand hängt jetzt am stündlichen Lauf und geht einmal am Tag ab der eingestellten Stunde (Vorgabe 7 Uhr; Option `lw16_digest_gesendet`). Vorher lief er im Tagesjob zu beliebiger Uhrzeit (zuletzt 19:24 Uhr).
- **Einstellungen** (Liquiditätsseite → Startwert und Annahmen): Zustellung `kanal` = Benachrichtigung (Vorgabe) / Nur Mail / Beides, `stunde`, Mail-Adresse. Ist bei „Benachrichtigung“ kein einziges Gerät angemeldet, geht ersatzweise die Mail (`Digest::channels`).
- `Push::deliver()` und `Push::wants()`; eine Meldungsart ohne Recht (leer) gilt für alle mit ERP-Zugang.
- Betriebsanleitung: A.2 „Der Überblick am Morgen aufs Handy“ mit Schaubild, D.14 und Zeitplan-Tabelle angepasst. Tests: `tests/ErpDigestTest.php` erweitert, `tests/ErpPushTest.php` angepasst.

## [0.108.0] – 2026-12-02

### Neu: Pickliste je Bestellung automatisch – auch ohne Lager-Hub
- **Keine Pickliste mehr von Hand:** Wechselt eine Bestellung auf „In Bearbeitung“ (bezahlt), legt das ERP für sie genau eine Pickliste an – zusammengefasst und nach Lagerplatz sortiert wie bisher (`PicklistRepository::condense`). Notiz mit dem Listencode in der Bestellung. Sperre gegen doppelte Zahlungsrückrufe; Fehler werden protokolliert und lassen die Zahlung nie scheitern. Die Karton-Aufkleber (0.107.0) gehen auch für diese Listen an den Etikettendrucker.
- **Lager-Hub eingeschaltet:** Dann legt wie bisher der Hub die Liste an, und die Automatik hält still – keine Bestellung bekommt zwei Listen.
- **Storno:** Storniert, erstattet oder fehlgeschlagen → die offene Liste der Bestellung wird storniert, solange nichts abgehakt ist und sie keine fremden Positionen trägt.
- **„Pickliste erzeugen“ heißt jetzt „Fehlende Pickliste anlegen“** und erscheint nur, wenn eine offene Bestellung noch keine Liste hat (ältere Bestellungen, „In Wartestellung“). Vorschau und Erzeugen nehmen nur diese Bestellungen – Ware steht nie doppelt auf Listen; die Rückfrage „schon eine offene Liste“ entfällt. Gilt auch für die klassische Seite „Lagerplätze & Picklisten“.
- Einstellung `pickliste_auto` (Vorgabe an) in den Einstellungen bei der DHL.
- `WooIntegration::order_lines()` liefert die Pickzeilen einer einzelnen Bestellung (dieselbe Auflösung wie `open_order_lines()`).
- Aufkleber: Kleinteil-Positionen (`item_type = komponente`) bekommen keinen Aufkleber.
- Betriebsanleitung: B.3 „Die Pickliste entsteht von selbst“, B.1, B.20 und B.21 angepasst. Tests: `tests/AutoPicklisteTest.php`, `tests/PicklisteErzeugenTest.php` angepasst.

## [0.107.0] – 2026-12-02

### Neu: Versand im Stapel, Versandmail mit Sendungsnummer, Karton-Aufkleber in Pickreihenfolge
- **„Alle N Labels erzeugen“** über der Spalte „Zu packen“ (ab zwei Karten, Recht „Versandetiketten erzeugen“, mit Rückfrage): je Bestellung ein DHL-Label mit dem vorgeschlagenen Produkt und Gewicht, über denselben Weg wie der Einzelknopf (gleiche Prüfungen, gleiche Ablage, gleicher automatischer Druckjob). Höchstens 20 je Lauf; Karten ohne Gewicht und Fehler der DHL bleiben stehen und werden mit Bestellnummer gemeldet. Neue Route `POST /erp/versand/stapel/labels`.
- **„Alle N versendet ✓“** über der Spalte „Label da – zu versenden“: jede Bestellung wie mit dem Einzelknopf (Lagerabgang, Abschluss). Neue Route `POST /erp/versand/stapel/versendet`.
- **Versandmail:** Nach „Versendet“ (einzeln oder im Stapel) bekommt der Kunde genau einmal eine Mail mit jeder Sendungsnummer und dem Link zur DHL-Sendungsverfolgung (neue Vorlage „Versandbestätigung mit Sendungsnummer“, im Layout aller Shop-Mails). Ohne Sendungsnummer keine Mail; eine Marke an der Bestellung verhindert eine zweite; Notiz in der Bestellung und Eintrag im Ereignisprotokoll. Abschaltbar in den Einstellungen bei der DHL (`versandmail_aktiv`, Vorgabe an). Ein Fehler beim Versand der Mail lässt „Versendet“ nie scheitern.
- **Karton-Aufkleber automatisch:** Entsteht eine Auftrags-Pickliste des Lager-Hubs, geht je Stück mit Shop-Produkt ein Produktetikett (wie auf der Produktseite) an den Etikettendrucker – ein Druckjob je Liste, in der Reihenfolge der Liste (`source = pick_aufkleber`, höchstens 50). Das PDF entsteht im Hintergrund (Action Scheduler), nie im Statuswechsel der Bestellung. Jede Liste wird automatisch höchstens einmal bedruckt (Option `lw16_lager_aufkleber_gedruckt`, autoload = no); Sammellisten nicht automatisch. Nachdrucken über „Aufkleber drucken“ auf der ERP-Seite Lager → Lager-Hub (neue Route `POST /erp/lagerhub/liste/{id}/aufkleber`). Abschaltbar in den Einstellungen des Lager-Hubs (`aufkleber_auto`, Vorgabe an).
- Betriebsanleitung: B.8 „Alle auf einmal: Stapel“ und „Versandmail mit Sendungsnummer“, B.19 „Karton-Aufkleber automatisch“, je mit Schaubild. Tests: `tests/VersandStapelTest.php`.

## [0.106.0] – 2026-12-01

### Neu: Modul „Lager-Hub“ – Schnittstelle zum Lager mit LED-Regal und Waage
- **Neue Schnittstelle `/wp-json/lw16/v1/lager/…`** nach der Schnittstellenbeschreibung `docs/lager-api.md` (API 1.0): `GET status`, `GET artikel`, `GET picklisten`, `GET picklisten/{id}`, `POST picklisten/{id}/status`, `POST sync`, `POST etiketten`. Der Lager-Hub im Heimnetz ruft an, das ERP antwortet nur – es ruft den Hub nie auf.
- **Keine Mehrlast für den Shop:** Die REST-Teile laden nur bei Anfragen unter `/lw16/v1/lager/`, das Backend nur auf den Bestellseiten. Kein Cron, kein Action Scheduler, keine Assets im Shop. Einstellungen in einer Option mit `autoload = no`. GET-Antworten mit ETag; passt `If-None-Match`, kommt 304 aus einer einzigen indizierten Abfrage, ohne Daten aufzubauen. Jede Antwort trägt `Server-Timing`.
- **Picklisten automatisch:** Beim Wechsel auf „In Bearbeitung“ (einstellbar) entsteht genau eine Pickliste je Bestellung. Sets werden mit derselben Regel wie die Lagerbuchung in Einzelteile aufgelöst (Sets in Sets rekursiv), gleiche Teile zusammengefasst, je Position die Herkunft je Bestellung („2 × aus Set GARAGE, 1 × einzeln“). Nur Lagergeführtes, je Farbe getrennt. Ändert sich die Bestellung, wird eine offene Liste neu berechnet (Version + 1); eine Liste in Arbeit wird nie still geändert, sondern bekommt einen Hinweis. Storniert → Liste storniert.
- **Sammelpickliste:** Bestellungen markieren → „Sammelpickliste erstellen“ (ERP-Seite Lager → Lager-Hub und Mehrfachaktion in der WooCommerce-Bestellliste). Summierte Mengen, jede Position kennt ihre Bestellungen.
- **Metabox „Pickliste“** in der Bestellung mit Lagerort („A3 · 420 mm, Karton L16-B-000123“), Status und Knopf **Im Lager picken** (Link in den Hub, neuer Tab), dazu eine **Druckansicht** als Rückfall (HTML, ohne Bibliothek). Am Produkt: **Im Regal zeigen** und **Behälter anlegen**.
- **Sync idempotent und in einer Transaktion:** UUID je Buchung mit eindeutigem Index; Bekanntes kommt als „doppelt“ zurück. Kein doppelter Lagerabgang: `kommission` (Alias `pick`) und jede Buchung mit Bestellung ändern den Bestand nicht – den Abgang bucht das ERP wie bisher beim Kommissionieren/Abschließen. Zugang, Entnahme, Inventur und Korrektur werden je Artikel, Farbe und Sync zu einer Bewegung im Bewegungskonto; den Shop-Bestand zieht WooStockSync einmal je Artikel nach. Welche Arten buchen, ist einstellbar (Vorsicht bei „Zugang“, siehe Anleitung).
- **Behälteretiketten** DK-11201 (QR 22 × 22 mm, ECC M, Inhalt nur die Behälter-ID) als ein PDF und ein Job in der Druckwarteschlange (`source = lager_label`).
- **Zugang:** Rolle `lw16_lagerhub` mit genau dem Recht `lw16_lager_sync`; Benutzer „lagerhub“ und Anwendungspasswort per Knopf. Administratoren dürfen lesen.
- **ERP-Seite Lager → Lager-Hub** mit Picklisten (Filter nach Status), Sammellisten, „Fehlende Listen nachholen“, Einstellungen, Testverbindung (zeigt den letzten Kontakt des Hubs) und Rückbau. Neue Rechte „Lager-Hub“ und „Lager-Hub einrichten“.
- Datenbank (DB-Version 63): neue Tabellen `lager_ort`, `lager_buchung`, `lager_aenderung`, `picklist_orders`; `picklists` um `wc_order_id`, `typ`, `version`, `updated_at`, `flag`; `picklist_items` um `origin`, `orders_json`. Rückbau per Knopf (nur bei ausgeschaltetem Modul).
- Das Modul ist nach dem Update **ausgeschaltet**, bis es unter Lager → Lager-Hub eingeschaltet wird.
- Betriebsanleitung: neues Kapitel B.19 „Picken mit dem Lager-Hub“. Tests: `tests/LagerHubTest.php`.

### Geändert
- **Etiketten-Client am Pi:** Empfehlung jetzt klassisches Abfragen mit Türklingel statt Long Polling (`raspberry-pi/.env.example`: `LONG_POLL_ENABLED=false`, `IDLE_POLL_MAX=60`). Long Polling hielt auf dem Webspace dauerhaft einen PHP-Worker belegt und fragte jede Sekunde die Datenbank. Nur Konfiguration; bestehende Pis ändern ihre `.env` selbst.
- `BetriebAudit::record()` meldet Änderungen zusätzlich über `do_action( 'lw16_betrieb_audit', … )` (Änderungsmarken des Lager-Hubs).

## [0.105.1] – 2026-11-24

### Behoben
- **Versandkarte: Das Produktfeld im Labelformular ragte noch immer über die Karte** (0.103.3 hatte nur das Feld selbst begrenzt). Ursache war die Spalte des Rasters um die Knöpfe: Sie richtete sich nach dem breitesten Inhalt statt nach der Breite der Karte. Sie ist jetzt auf die Kartenbreite festgelegt.

## [0.105.0] – 2026-11-24

### Neu: Abgelehnte Stornierung zeigt den Grund der DHL, „Im ERP ausblenden“
- **Der Grund der DHL steht im Wortlaut** auf der Karte, wenn eine Stornierung abgelehnt wird (bisher nur eine allgemeine Meldung zu „Adresse, Gewicht oder Abrechnungsnummer“). Ein Hinweis nennt die übliche Ursache: Nach dem Tagesabschluss der DHL oder nach der Abholung lässt sich ein Label oft nicht mehr stornieren. Die Antwort der DHL (gekürzt, ohne Zugangsdaten) steht außerdem im Ereignisprotokoll.
- **Neuer Knopf „Im ERP ausblenden“** neben „Stornieren“ (erscheint nach einer abgelehnten Stornierung, mit Rückfrage; Recht „Versandetiketten erzeugen“). Das Label verschwindet aus der Karte, damit ein neues entstehen kann; bei der DHL bleibt es gültig. Porto und Sendungsverfolgung rechnen danach ohne dieses Label, der Vorgang steht im Protokoll.
- **Label woanders gekauft:** In der Spalte „Zu packen“ gibt es ein Feld **Sendungsnummer eintragen** (Karte und Seite der Bestellung). Die Nummer geht in die Sendungsverfolgung, der Kunde sieht sie im Konto. **„Versendet ✓“ steht jetzt immer in „Zu packen“**, auch wenn ein DHL-Zugang eingerichtet ist. Wer Labels nur bei Bedarf über die Schnittstelle erzeugt, braucht dafür kein ERP-Label.
- Eine Antwort der DHL mit Erfolgsstatus, die nichts storniert hat („0 von 1 Sendung“), gilt jetzt als Fehlschlag.
- Betriebsanleitung: Kapitel B.8 um „Stornieren geht nicht immer“ ergänzt. Tests: `tests/BetriebDhlVoidTest.php`.

## [0.104.1] – 2026-11-23

### Behoben
- **Zurücksetzen kannte die neue Tabelle der Gast-Codes nicht** (`guest_codes`, seit 0.103.0). Sie gehört jetzt zum Bereich „Kundenbindung und Support“ und wird dort zusammen mit den Empfehlungen geleert. Der Test `ResetToolTest` meldete das (CI).
- Der Test `BetriebVersandTest` kannte den Status „Kommissioniert“ im Filter „offen“ der klassischen Versandseite noch nicht. Der Filter war richtig, der Test veraltet.

## [0.104.0] – 2026-11-23

### Neu: Porto je DHL-Label (netto), aus den Vertragspreisen nachgerechnet
- Die DHL nennt beim Label keinen Preis. Das ERP rechnet ihn jetzt aus Ihren Vertragspreisen nach und zeigt **„Porto ca. X € netto“** an der Versandkarte, bei mehreren Paketen auch die Summe. Die Summe steht außerdem im Feld „tatsächliche Versandkosten“ der Betriebsakte und wird beim Stornieren eines Labels neu gerechnet.
- Voreingestellt sind die Preise aus Vertrag und Preisliste P01 (EKP 6394652951): DHL Paket nach Gewichtsstufe, DHL Europaket nach Zone (Zone 1 bis 3 mit Länderliste), Sperrgut, Maut- und CO₂-Zuschlag, Peakzuschlag (November und Dezember). Peak-in-Peak (Zeitraum) und Energiezuschlag (Prozent) trägt man selbst ein.
- Neuer Dialog **Versandpreise** auf der Seite Versand (nur mit dem Recht „Preise, Kosten und Löhne sehen“); die Preise sind einstellbar, weil sie sich ändern.
- Neue Spalten `kosten_netto` und `kosten_info` an `shipping_labels` (DB-Version 62). Für Labels, die es schon gibt, gibt es kein Porto.
- Betriebsanleitung: Kapitel B.8 um „Porto je Label“ ergänzt. Tests: `tests/BetriebDhlCostTest.php`.

## [0.103.2] – 2026-11-23

### Behoben
- **Passwörter und Schlüssel in den Einstellungen wurden still verändert.** Beim Speichern lief jedes Passwortfeld (DHL-Passwort, API-Secrets, SMTP und weitere) durch `sanitize_text_field()`. Das entfernt alles zwischen `<` und `>`, Muster wie `%ab` und kürzt Leerzeichen. Ein Passwort mit solchen Zeichen kam verändert an; bei der DHL erschien „Invalid user credentials“, obwohl das Passwort stimmte. Jetzt bleibt das Passwort, wie es eingegeben wurde; entfernt werden nur Steuerzeichen (zum Beispiel ein Zeilenumbruch aus der Zwischenablage). **Nach dem Update das betroffene Passwort einmal neu eingeben und speichern.**

## [0.103.1] – 2026-11-23

### Behoben
- **„DHL-Zugang prüfen“ auch auf der neuen Versandseite im ERP** (Verkauf → Bestellungen → Versand, oben neben „Beileger“). Bisher gab es den Knopf nur in der Klassischen Ansicht im wp-admin, die Anleitung (D.4) beschrieb ihn aber an der ERP-Seite. Er meldet sich nur bei der DHL an, erzeugt kein Label und kostet nichts; das Ergebnis erscheint als Meldung.

## [0.103.0] – 2026-11-22

### Neu: Empfehlungscodes als Vorname plus Zahl, auch für Gäste
- **Neues Format:** Der Freunde-werben-Freunde-Code besteht jetzt aus Vorname und Zahl (zum Beispiel `Anna47`) statt aus acht Buchstaben und Ziffern. Umlaute werden aufgelöst, die Zahl ist zweistellig und wird bei Belegung dreistellig oder länger.
- **Vorhandene Codes werden einmalig umgestellt.** Der alte Code bleibt als zusätzlicher Code des Kontos gültig, schon verschickte Links und gedruckte Zettel funktionieren weiter.
- **Gäste bekommen einen Code**, gespeichert zu ihrer E-Mail-Adresse (neue Tabelle `guest_codes`, DB-Version 61, in Auskunft und Löschung nach DSGVO aufgenommen). Hat der Käufer ein Konto, gilt dessen Code. Bestellt ein Freund mit dem Gast-Code, bleibt die Empfehlung offen; sie wird dem Gast zugeordnet, sobald er sich mit derselben E-Mail-Adresse ein Konto anlegt, und läuft dann durch die normale Wartezeit. Der Code des Gastes wird zum Code seines neuen Kontos.
- Beim Kommissionieren steht der Code (Konto oder Gast) in der Danke-Zettel-Zeile.
- Betriebsanleitung: Kapitel B.5 um Codes und Gäste ergänzt. Tests: `tests/LoyaltyCodesTest.php`.

## [0.102.0] – 2026-11-22

### Neu: Beileger beim Kommissionieren, Freunde-Code, zwei Pakete je Bestellung
- **Beileger:** Beim Kommissionieren erscheint der Kasten „Beileger“ mit Pflicht-Haken. Voreinstellung: Danke-Zettel immer; Anleitung Basismodul und Montageset (je Basismodul), sobald ein Basismodul dabei ist; Anleitung Module einmal, egal wie viele Module. „Kommissioniert ✓“ geht erst, wenn alle Pflicht-Beileger abgehakt sind.
- **Einstellbar:** Auf der Seite Versand öffnet der Knopf „Beileger“ den Editor: Name, Bedingung (immer, Basismodul, Modul, Artikelnummer), einmal oder je Stück, Pflicht, Freunde-Code anzeigen. Neues Recht „Beileger einstellen“ (`verkauf.versand.beilagen`).
- **Freunde-werben-Freunde-Code** des Kunden steht in der Zeile des Danke-Zettels (Gast-Bestellungen: Hinweis statt Code).
- **Mehrere Labels je Bestellung:** „Weiteres Label erzeugen“ mit eigenem Gewicht, eigene Sendungsnummer, eigenes Öffnen und Stornieren je Paket. Die erste Nummer läuft in der Sendungsverfolgung, weitere erscheinen im Kundenkonto als Link „Weitere Pakete dieser Bestellung“.
- Betriebsanleitung: Kapitel B.5 um Beileger und B.8 um zwei Pakete ergänzt. Tests: `tests/BetriebOrderInsertsTest.php`.

## [0.101.1] – 2026-11-22

### Behoben
- **Produktetikett drucken ergab „Ein kritischer Fehler“:** Beim Aufbereiten des Produktbilds (Bilder, die kein JPEG sind) rief das Etikett `wp_tempnam()` auf, das im Download nicht geladen war (`Call to undefined function wp_tempnam()`). Die Funktion wird jetzt bei Bedarf nachgeladen; fehlt sie trotzdem, erscheint das Etikett ohne Bild statt mit Fehlerseite. Dass es einmal klappte, lag am Bild: JPEG-Bilder brauchen die Umwandlung nicht.

## [0.101.0] – 2026-11-22

### Neu: Kommissionieren – ein eigener Schritt zwischen „bezahlt“ und „packen“
- Neuer Ablauf einer Shop-Bestellung: **bezahlt → Kommissioniert → Versendet**. „Kommissioniert“ ist ein eigener Bestellstatus im Shop (zwischen „In Bearbeitung“ und „Abgeschlossen“, ohne eigene Kundenmail).
- **Scan-Pflicht:** Auf der Seite der Bestellung (Verkauf → Bestellungen → Versand) wird jede Position gescannt (Artikelnummer oder EAN des Shop-Produkts; Handscanner, Tastatur oder Kamera). Das ERP meldet „Passt“, „gehört nicht zur Bestellung“ und „zu viel“. Positionen ohne Code werden von Hand abgehakt. „Kommissioniert ✓“ geht erst, wenn alles gescannt ist. Der Zählstand liegt an der Bestellung, nicht im Browser.
- **Der Lagerabgang wird beim Kommissionieren gebucht**, nicht mehr beim Versenden. „Versendet ✓“ schließt die Bestellung nur noch ab; eine noch nicht kommissionierte Bestellung lässt sich nicht als versendet melden. Schließt jemand im Shop ohne Kommissionieren ab, bucht der Abschluss wie bisher nach (die Marke gegen Doppelbuchung bleibt).
- **Zurücknehmen:** Eine kommissionierte Bestellung ohne Label lässt sich zurücknehmen; der Lagerabgang wird zurückgebucht, die Bestellung steht wieder auf „In Bearbeitung“. Mit Label muss dieses zuerst storniert werden. Storno und Erstattung buchen den Bestand wie bisher zurück.
- **Startseite „Heute“:** Statt einer Karte gibt es zwei: „N Bestellungen kommissionieren“ und „N Pakete packen und versenden“. Die Seite **Versand** hat vier Spalten (Zu kommissionieren, Zu packen, Label da – zu versenden, Heute versendet).
- „Kommissioniert“ zählt in Umsatz, Buchhaltung, Prognose, Kundenkonto und den übrigen Auswertungen wie „In Bearbeitung“ (als bezahlt, noch nicht versendet).
- Betriebsanleitung: neues Kapitel B.5 „Schritt 3: Kommissionieren“, Ablauf in Teil B jetzt in sechs Schritten. Tests: `tests/BetriebOrderPickingTest.php`.
- **Übergang:** Bereits bezahlte, offene Bestellungen stehen nach dem Update in „Zu kommissionieren“ und werden einmal durchgeklickt.

## [0.100.0] – 2026-11-17

### Neu: Besucher – Verlauf: an welchen Tagen und zu welchen Zeiten ist viel los?
- Der Menüpunkt **Besucher jetzt** heißt jetzt **Besucher** (Verkauf → Marketing → Besucher); die Seite hat einen neuen Reiter **Verlauf** (7 Tage, 30 Tage, 90 Tage, 1 Jahr).
- Der Verlauf zeigt: **Seitenaufrufe pro Tag** als Balken, **Wochentage** im Durchschnitt, **Tageszeiten** im Durchschnitt, eine **Wochentag-mal-Stunde-Übersicht** (dunkler = mehr los) sowie Kennzahlen: Aufrufe gesamt, Ø pro Tag, bester Tag, stärkster Wochentag, stärkste Stunde.
- Die Auswertung liest den bestehenden anonymen Aufruf-Zähler (keine neue Datenerhebung) und rechnet von UTC auf die **Ortszeit der Website** um, Sommerzeit eingeschlossen. Durchschnitte nutzen nur abgeschlossene Tage ab dem ersten Tag mit Daten; der heutige Tag steht im Verlauf, fließt aber nicht in Durchschnitte ein.
- Gezählt werden **Seitenaufrufe, keine Menschen**; angemeldete Personen, Suchmaschinen und Browser mit „Do Not Track“ zählen nicht.
- Betriebsanleitung: Kapitel D.17, Abschnitt „Besucher“, um den Verlauf ergänzt. Tests: `tests/ErpVerlaufTest.php`.

## [0.99.7] – 2026-11-12

### Geändert

- Montagevideos (Basismodul und Module, je MP4 und WebM) liegen jetzt unter `assets/montage/` im Plugin
  und werden von den Anleitungsseiten eingebunden.

## [0.99.6] – 2026-11-10

### Geändert
- **Warteliste nur noch mit Bestätigung (Double-Opt-in):** Das Formular „Benachrichtige mich, wenn wieder verfügbar“ ist offen, bisher konnte jeder beliebige fremde Adressen eintragen, die später eine Mail bekamen. Jetzt geht zuerst eine Bestätigungsmail mit signiertem Link raus (`?lw16_wl=<Anmeldung>.<Signatur>`); benachrichtigt wird nur, wer ihn anklickt. Angemeldete Kunden mit ihrer eigenen Kontoadresse gelten sofort als bestätigt. Unbestätigte Anmeldungen verfallen nach sieben Tagen. Die Meldung „Neu auf der Warteliste“ im ERP kommt erst mit der Bestätigung.
- Schutz vor Missbrauch: höchstens fünf Anmeldungen je Minute und Adresse (IP), höchstens drei unbestätigte Anmeldungen je E-Mail-Adresse, keine zweite Bestätigungsmail für dieselbe Anmeldung.
- Die Produktseite zeigt nach dem Absenden eine Rückmeldung über dem Formular (bisher keine).
- Neue Mailvorlage `warteliste_bestaetigen`, Spalte `warteliste.bestaetigt` (DB_VERSION 60; bestehende Anmeldungen gelten als bestätigt). Tests: `tests/WaitlistTest.php`.

## [0.99.5] – 2026-11-10

### Geändert
- **Besucherzählung entlastet den Server:** Die Meldung des Browsers (`/wp-json/lw16/v1/pv`, einmal je Seitenaufruf und alle 25 Sekunden je offener Seite) wird jetzt beantwortet, bevor das ERP, das Theme und die REST-Schnittstelle starten (`Erp\Traffic::maybe_serve()`, aufgerufen in `plugins_loaded`). Bisher lud jede Meldung alle Module, das Theme und sämtliche REST-Routen von WooCommerce. Gezählt wird unverändert: Drossel, Ursprungsprüfung, Bot-Filter und die Schalter unter Einstellungen → Besucherzählung gelten weiter, beide Wege nutzen dieselbe Methode (`Traffic::handle()`). Steht ein Datenbank-Upgrade an, läuft die Meldung den bisherigen Weg.
- **Wunschliste:** Produktlisten fragen für angemeldete Kunden nicht mehr je Produkt in der Datenbank nach, ob es gemerkt ist. Die Merkliste wird je Seitenaufruf einmal geladen.
- **Vorab-Verkauf (Pre-Sale):** Ob ein Artikel für den Kunden gesperrt ist, wird je Seitenaufruf nur einmal je Artikel ermittelt. WooCommerce fragt je Produkt mehrfach; bisher wurden dabei jedes Mal Kategorien und Merkmale neu zusammengesucht.
- **Lieferzeit im Shop:** Beim Neuaufbau der Verfügbarkeit (alle zehn Minuten) werden die aktiven Revisionen in einer Abfrage geladen statt in einer je knappem Artikel.
- Tests: `tests/ErpBesucherTest.php` (Schnellweg), `tests/WishlistTest.php`.

## [0.99.4] – 2026-11-09

### Neu
- **Fotos je Variante, im ERP hochgeladen:** Neuer Reiter **Fotos** in der Produktakte (/erp → Produkt). Dort lassen sich beliebig viele Fotos hochladen (JPG, PNG, WebP, bis 15 MB, bis 20 auf einmal), sortieren, entfernen und auf Merkmale einschränken (z. B. nur Farbe Schwarz, beim Set nur Holz Walnuss). Wählt der Kunde im Shop eine Variante, zeigt die Produktseite alle Fotos des Artikels dahinter, mit Slider, Zoom und Lightbox von WooCommerce. Ohne eigene Fotos bleibt die Galerie des Produkts. Das erste Foto wird zum Bild der Shop-Variante (Warenkorb, Kasse, Bestellmail); ein von Hand gesetztes Variantenbild bleibt unberührt.
- **Text je Variante:** Im selben Reiter (jetzt **Fotos & Texte**) lassen sich Kurztext und Beschreibung für den Shop am Artikel pflegen. Wählt der Kunde die Variante, ersetzen sie den Kurztext unter dem Preis und den Reiter „Beschreibung“; leer bleibt der Text des Produkts.
- **Sets zeigen ihre Module:** Hinter den Fotos eines Sets folgt in der Galerie das Hauptbild jedes enthaltenen Moduls in der gewählten Variante (Walnuss-Basismodul, SPD-SL-Schuhhalter). Hauptbild ist das erste ERP-Foto des Moduls, sonst sein Produktbild.
- Neue Tabelle `article_images`, Artikel um `shop_short` und `shop_description` (DB_VERSION 59), Klassen `ArticleImages`, `VariantGallery`, Routen `erp/produkte/<id>/fotos`, Skript `assets/js/variant-gallery.js`. Tests: `tests/BetriebArticleImagesTest.php`, `tests/BetriebVariantGalleryTest.php`. Anleitung: Kapitel „Fotos und Texte je Variante“.

## [0.99.3] – 2026-11-09

### Neu
- **Varianten mit eigenem Artikel:** Im Shop gibt es jedes Produkt einmal, wählbar nach Farbe (Module), Farbe und Holz (Basismodul) oder Farbe und Typ (Schuhhalter: SPD, SPD-SL …). Im ERP ist jeder Typ und jedes Holz ein eigener Artikel mit eigener Stückliste, eigenem Bestand und eigenem Konfigurator-Modell. Neues Feld **Shop-Variante** in den Stammdaten des Artikels (z. B. `pa_schuhsystem=spd`, Auswahl aus den Merkmalen des Shop-Produkts); die Farbe bleibt die Bestandsachse innerhalb des Artikels. DB_VERSION 58 (`articles.wc_variant`).
- Lagerabgang, Reservierung, Pickliste, Bedarf, Prognose, Lieferhinweis, Paketgewicht, Nachkauf und Stundenlohn ermitteln den Artikel jetzt aus der bestellten Variante (`Variants`, `OrderLines`). Gibt es zur Variante keinen Artikel, wird auf den ersten des Produkts gebucht und im Ereignisprotokoll gemeldet.
- **Sets mit Wahl:** Steckt in einem Set ein Modul mit Varianten, wählt der Kunde auch am Set Holz und Typ. Die Stückliste tauscht das Modul gegen das gewählte Geschwister (gleiches Shop-Produkt, passende Variante). Ein solches Set wird beim Verkauf aus seinen Modulen gepackt: Abgebucht, reserviert und gepickt werden die Module in der Farbe des Sets, samt den Kleinteilen direkt im Set. Shop-Bestand der Set-Variante: so viele, wie sich aus den freien Modulen packen lassen.
- Konfigurator: Teile mit Shop-Variante zeigen nur deren Preise und legen genau diese Variante in den Warenkorb. Der Set-Vorschlag erkennt ein Set auch mit anderen Varianten (Walnuss, SPD-SL) und legt die passende Set-Variante in den Warenkorb. Anleitung: Kapitel „Varianten: Farbe, Holz und Schuhsystem“.

### Geändert
- Der Preis eines Artikels geht bei variablen Shop-Produkten an die Varianten, hinter denen der Artikel steht (bisher an das Elternprodukt, wo er keine Wirkung hatte).
- Systemprüfung: Mehrere Artikel auf einem Shop-Produkt sind kein Fehler mehr, wenn jeder für eine andere Shop-Variante steht.
- Shop-Bestand wird je Shop-Produkt abgeglichen; ändert sich der Bestand eines Moduls, werden die Sets nachgezogen, die daraus gepackt werden.
## [0.99.2] – 2026-11-09

### Neu
- **Weihnachts-Leiste im Shop:** Vom 1. November bis zum Stichtag steht über jeder Shop-Seite „Weihnachten: Bestellt bis 14.12. – rechtzeitig unterm Baum.“, danach bis 23. Dezember der Hinweis auf den Gutschein, ab 24. Dezember nichts. Kunden können sie schließen (je Phase und Jahr im Browser gemerkt), in der Kasse erscheint sie nie. Schalter und Stichtag unter Einstellungen → Marketing (`weihnacht_leiste`, `weihnacht_stichtag`). Neue Klasse `Marketing\Saisonleiste`, Tests: `tests/SaisonleisteTest.php`. Anleitung: Kapitel „Weihnachts-Leiste im Shop“.
- **Bewerten ohne Kundenkonto:** Die Bewertungsanfrage-Mail enthält je Produkt einen signierten Link (`?lw16_bewerten=<Bestellung>.<Signatur>`). Auf diesem Aufruf zeigt die Produktseite das Bewertungsformular auch Gastkäufern, vorbelegt mit Vorname, Initial und E-Mail der Bestellung. Bisher sahen Gäste nur „Nur angemeldete Kunden, die dieses Produkt gekauft haben, dürfen eine Rezension abgeben.“ Die Kaufprüfung beim Absenden bleibt unverändert. Neue Klasse `Retention\ReviewLink`, Tests: `tests/ReviewLinkTest.php`. Anleitung: Kapitel „Bewertungen von Gastkäufern“.

### Geändert
- Theme 1.9.15, Warenkorb: Der Fortschritt „Noch X € bis zum kostenlosen Versand“ steht jetzt auch auf der Warenkorb-Seite über der Summen-Karte und zählt bei Mengenänderungen mit, nicht nur im Mini-Warenkorb.

## [0.99.1] – 2026-11-09

Befunde aus dem Testkauf vom 9. November.

### Behoben
- **Gutschein nur noch mit gewähltem Wert:** Der Warenkorb-Knopf auf der Gutschein-Kachel (Startseite, Shop, leerer Warenkorb) legte den Gutschein ohne Wertwahl zum Grundpreis von 10 € ab, obwohl 25–100 € angeboten werden. Bei Germanized-Gutscheinen (`_gc_is_voucher`) führt der Knopf in Listen jetzt als „Wert wählen“ auf die Produktseite. Ein Warenkorb-Zugang ohne `gc_voucher_value` wird abgelehnt, über die Store-API wie über `?add-to-cart=`. Neue Klasse `Gutschein\WertPflicht`.
- **Lieferzeit bei Nachbestellung:** Warenkorb und Kasse zeigten bei Mengen über dem Bestand nur „Verfügbar bei Nachbestellung“ ohne Frist. Jede Position über dem Bestand trägt jetzt „Lieferzeit: Wird für dich gefertigt – Versand in ca. X Tagen“ (bei Teilbestand „1 sofort, der Rest: …“), auch in Bestellung, Bestätigungsmail und Rechnung. X kommt aus der ERP-Schätzung, ohne Schätzung gelten 7 Tage (`Promise::DEFAULT_MADE_TO_ORDER_DAYS`). Auch ohne eingeschaltete Lieferzeit-Anzeige der Prognose steht bei nachbestellbarer Ware ohne Bestand dieser Text statt „Verfügbar bei Nachbestellung“.
- **Keine Warteliste mehr bei bestellbarer Ware:** Die Sets zeigten „Benachrichtige mich, wenn wieder verfügbar“ und zugleich „In den Warenkorb“. Die Warteliste erscheint nur noch, wenn das Produkt wirklich nicht bestellbar ist.

### Geändert
- Nachbestellbare Ware ohne Bestand heißt im Shop „Wird für dich gefertigt – Versand in ca. X Tagen“ statt „Zurzeit nicht auf Lager – lieferbar in ca. X Tagen“. Nicht nachbestellbare Ware behält den alten Text. Tests: `tests/ShopVerfuegbarkeitTest.php`.
- Theme 1.9.14, Startseite: Der Hero-Aufkleber heißt „Lagerware in 48 h“ statt „Versand in 48 h“. Sets werden nach der Bestellung gefertigt und brauchen länger.

## [0.99.0] – 2026-11-09

### Neu
- **Konfigurator schlägt Sets vor:** Entspricht die Wunschkonfiguration genau einem Set (gleiche Länge, gleiche Module in gleicher Zahl, Position egal), erscheint über dem Warenkorb-Knopf „Das gibt es als Set: …“ mit Setpreis, Einzelpreis und Ersparnis. „Als Set in den Warenkorb“ legt das Set-Produkt statt der Einzelteile in den Warenkorb; die Anordnung der Module und der Konfigurationscode stehen an der Bestellposition. Der Server prüft beim Absenden selbst, ob die Zusammenstellung wirklich dem Set entspricht.
- Als Set gilt ein aktiver, verkaufbarer Artikel mit Shop-Produkt, dessen Stückliste nur aus Konfigurator-Teilen besteht (genau ein Basismodul, ganze Stückzahlen; Komponenten zählen nicht). Ein Set, das teurer wäre als die Teile einzeln, wird nicht vorgeschlagen. Neue Klasse `SetMatcher`, Tests: `tests/KonfiguratorSetMatcherTest.php`. Anleitung: Kapitel „Set-Vorschlag im Konfigurator“.

## [0.98.8] – 2026-11-09

### Geändert
- Theme 1.9.13, Kasse: Der PayPal-Hinweis „Bezahlen Sie nach 30 Tagen mit PayPal …“ steht als kleine, helle Karte in der rechten Spalte statt als loser Text. Der Wortlaut bleibt unverändert; das Plugin setzt ihn selbst dorthin, eine Verschiebung zu den Zahlungsoptionen ist ohne Eingriff in die Kasse nicht sicher möglich.

## [0.98.7] – 2026-11-09

### Behoben
- Theme 1.9.12, Kasse: Die DHL-Wunschort-Auswahl (Keine, Ablageort, Nachbar) wird jetzt gezielt über die echten Klassen des DHL-Plugins gestaltet (`.wc-stc-checkout-dhl`, WooCommerce-Akkordeon). Jede Option ist eine Karte mit Rahmen, das Radio steht mittig in der Zeile, die gewählte Option hat den dunklen Rahmen. Die bisherige Näherung über Klassenfragmente entfällt.
- Kasse: Felder, Adresskarte und Wunschort-Karten in hellem Beige aus dem CI (accent-4) statt Rosa.

## [0.98.6] – 2026-11-09

### Geändert
- Theme 1.9.11, Kasse: Die rechtlichen Checkboxen (AGB, Widerrufsbestimmungen) stehen jetzt in der rechten Spalte direkt über dem Bestell-Button statt am Ende des Formulars. Sie sind dafür im Kassen-Template in den Block „Kassen-Summe“ gewandert und als Karte gestaltet. Hat die Seite eine im Website-Editor gespeicherte Kassen-Vorlage, greift die Änderung erst nach „Vorlage zurücksetzen“.

## [0.98.5] – 2026-11-09

### Behoben
- Theme 1.9.10, Mini-Warenkorb: Der Schließen-Knopf (X) saß an der Ecke und wurde von der runden Drawer-Ecke abgeschnitten; er hat jetzt 16 px Abstand. „Zahlen mit PayPal“ und „Später bezahlen“ stehen nebeneinander statt untereinander.

## [0.98.4] – 2026-11-09

### Behoben
- Theme 1.9.9, Kasse: Mit 1.9.7 war versehentlich der Abschnitt „Kasse, Feinschliff“ aus dem Stylesheet gefallen (Express-Kasse als Karte, runde Adresskarte, Bestellübersicht ohne graue Fläche, Preise bündig). Er ist wieder da.
- Kasse: Die Punktekarte hatte keinen Innenabstand; Text und „Alle“ klebten am Rand. Sie nutzt jetzt die CI-Farben (Rosa für Überschriften, Rot für „Anwenden“, Punkte in Weiß).
- Kasse: Felder, Adresskarte und Wunschort-Karten in zartem Rosa aus dem CI (accent-2) statt Blaugrau.

## [0.98.3] – 2026-11-09

### Geändert
- Theme 1.9.8, Leistung: Die Versandkosten-Anzeige im Mini-Warenkorb fragte auf jeder Seite den Warenkorb ab, auch bei leerem Warenkorb und auf Seiten aus dem Seiten-Cache. Jede dieser Anfragen belegt eine der 20 Datenbankverbindungen des Hosters. Ohne den Cookie `woocommerce_items_in_cart` (Warenkorb leer) entfällt die Abfrage jetzt.

## [0.98.2] – 2026-11-09

### Geändert
- Theme 1.9.7, Kasse: Die DHL-Wunschort-Auswahl (Keine, Ablageort, Nachbar) besteht aus einzelnen Karten; die doppelten eckigen Rahmen des Plugins sind entfernt, das Radio steht in der Zeile.
- Kasse und Warenkorb: Prämienpunkte als dunkle Karte wie im Konto. Oben die Punkte dieser Bestellung groß in Sand („+66“), darunter Einlösen mit Eingabefeld, „Alle“ und Anwenden in hellem Sand.

## [0.98.1] – 2026-11-09

### Behoben
- Theme 1.9.6, Kasse und Warenkorb: Eingabefelder, Adresskarte und Wunschort-Karten sind in einem hellen Blaugrau aus dem CI (statt Beige-Grau) mit feinem Rahmen.

## [0.98.0] – 2026-11-09

### Behoben
- Theme 1.9.5, Kasse: Das Gutschein-Feld steht über die ganze Breite, der Button „Anwenden“ darunter. Die DHL-Wunschort-Auswahl (Keine, Ablageort, Nachbar) besteht aus einzelnen Karten mit runden Ecken statt einer eckigen Tabelle.

## [0.97.9] – 2026-11-09

### Behoben
- Theme 1.9.4, Kasse: Optik vereinheitlicht. Express-Kasse (Apple Pay, Google Pay) ist jetzt eine Karte mit runden Ecken statt eines eckigen Rahmens, die Lieferadresse hat runde Ecken, die Bestellübersicht hat keine zweite graue Fläche mehr, der doppelte Einzelpreis und die lange Beschreibung der Positionen entfallen, und die Preise stehen bündig innerhalb der Karte.

## [0.97.8] – 2026-11-09

### Behoben
- Kasse: Die Antwort mit dem Kassenstand (0.97.7) wurde von der Store-API mit „Nonce-Header fehlt“ abgelehnt, weil die interne Anfrage die Kopfzeilen nicht mitnahm. Nonce und Cart-Token der Neuberechnung werden jetzt übernommen.

## [0.97.7] – 2026-11-09

### Behoben
- Kasse: Die Neuberechnung beim Öffnen der Kasse (`__experimental_calc_totals`, ohne Rechnungsadresse) wird jetzt mit dem aktuellen Kassenstand beantwortet (`GET /wc/store/v1/checkout`, gleiche Form samt Summen), ohne sie an die Kassen-Route zu geben. Die in 0.97.6 ergänzte Rechnungsadresse schob sie in die Prüfung der Bestellung und zeigte stattdessen „Keine Zahlungsart angegeben“ und „Eine gültige E-Mail-Adresse ist erforderlich“. Der Shop wurde deshalb auf 0.97.5 zurückgesetzt; 0.97.7 ersetzt 0.97.6.

## [0.97.6] – 2026-11-09

### Behoben
- Kasse: Der rote Fehler „Fehlende(r) Parameter: billing_address“ kam trotz 0.97.4 weiter. Die Neuberechnung schickt WooCommerce selbst (nicht nur der reCAPTCHA-Schutz von PayPal), und zwar als POST mit „X-HTTP-Method-Override: PUT“; der Fix prüfte nur auf POST und griff nie. Er gilt jetzt für POST, PUT und PATCH und lädt den Warenkorb, falls die Kundendaten vor dem Routenaufruf noch nicht geladen sind.

## [0.97.5] – 2026-11-08

### Neu
- Lastschutz für die Besucherzählung: Jede geöffnete Seite meldete sich bisher beim Laden und danach alle 25 Sekunden beim Server – jede Meldung eine volle WordPress-Anfrage mit eigener Datenbankverbindung (rund 1 s). Bei viel Besuch frisst das die Verbindungen, die der Shop zum Verkaufen braucht. Unter Verwaltung → Einstellungen → Plugin (Firma, DHL, …) → „Besucherzählung (Live-Dashboard)“ lassen sich jetzt der 25-Sekunden-Takt und die ganze Zählung abschalten. Ohne Takt meldet sich jede Seite genau einmal; ganz aus gibt es kein Skript, und Meldungen alter, zwischengespeicherter Seiten werden sofort verworfen. Standard bleibt wie bisher.

### Behoben
- Systemprotokoll: Der Job `lw16_postpurchase_mails` wurde stündlich eingeplant, obwohl ihn niemand abhört (die Nachkauf-Mails laufen im täglichen Loyalty-Lauf). Er scheiterte jede Stunde und stand als kritischer Fehler im Protokoll. Er wird nicht mehr eingeplant, schon eingeplante Läufe werden entfernt.
- Theme 1.9.3, Kasse: Die rechtliche Checkbox kam aus WooCommerce („Du musst unseren Allgemeine Geschäftsbedingungen und unserer Datenschutzerklärung zustimmen …“), ohne Widerrufsbelehrung. Germanized ersetzt diesen Block nur in der Kassenseite, die Kasse kommt aber aus dem Theme-Template. Das Template trägt jetzt den Germanized-Block „Rechtliche Checkboxen“ (AGB und Widerrufsbestimmungen, Text unter Germanized → Checkboxen); ohne aktives Germanized gilt automatisch wieder die WooCommerce-Checkbox.
- Theme 1.9.3: Footer „Alle Preise inkl. MwSt.“ bei Kleinunternehmern durch den § 19-Hinweis ersetzt; „30 Tage Rückgabe“ durch „14 Tage Widerrufsrecht“; Versandschwelle der Vertrauensleiste aus der Versandart statt fest „ab 50 €“; „SEPA-Lastschrift“ aus den Standard-Zahlarten im Footer entfernt.

## [0.97.4] – 2026-11-08

### Behoben
- Kasse: Beim Öffnen erschien jedem Kunden ein roter Fehler „Fehlende(r) Parameter: billing_address“. Auslöser ist der reCAPTCHA-Schutz von WooCommerce PayPal Payments, der die Summen der Kasse ohne Rechnungsadresse neu berechnen lässt. Diese Neuberechnung bekommt jetzt die Adresse aus den Kundendaten im Warenkorb. Die eigentliche Bestellung ist davon nicht berührt.

## [0.97.3] – 2026-11-08

### Behoben
- Konfigurator: Die Fehlermeldung nach „In den Warenkorb“ kam bei Gästen nie an (keine Shop-Sitzung, Seiten-Cache). Sie reist jetzt in der Adresse mit und steht über dem Konfigurator.

## [0.97.2] – 2026-11-08

### Behoben
- Preise aus dem ERP kamen im Shop nicht an: Die Übertragung lief nur beim Speichern eines Artikels. Artikel, die davor angelegt oder übernommen wurden, blieben im Shop auf dem alten Preis. Der Preis wird jetzt zusätzlich stündlich mit dem Shop abgeglichen (zusammen mit dem Bestand); ein laufendes Angebot im Shop bleibt unberührt.

## [0.97.1] – 2026-11-08

### Behoben
- Konfigurator: „In den Warenkorb“ schien nichts zu tun, wenn sich die Konfiguration nicht hinzufügen ließ (z. B. Teil nicht bestellbar oder in der Farbe nicht vorhanden). Die Fehlermeldung wurde zwar abgelegt, aber auf der Konfigurator-Seite nie angezeigt. Sie steht jetzt über dem Konfigurator.

## [0.97.0] – 2026-11-07

### Neu: Bestand 0 im Shop – bestellbar statt ausverkauft
- Neue Einstellung **Bestand 0 im Shop** unter Einstellungen → Farben & Lager (auch im WordPress-Backend unter Betrieb → Einstellungen). Drei Stellungen: **Ausverkauft, nicht bestellbar** (bisheriges Verhalten und Standard), **Bestellbar, Kunde wird auf die Lieferzeit hingewiesen** und **Bestellbar ohne Hinweis**.
- Sie gilt für alle Produkte, die das ERP in den Shop überträgt, also auch für Sets (BASE, DAILY, FULL STACK, GARAGE), deren Bestand nur über Fertigungsaufträge steigt. Ohne diese Einstellung blieb ein Set bei Bestand 0 im Shop „ausverkauft“, auch wenn alle Module da waren.
- Beim Speichern wird die Regel gleich in alle Shop-Produkte geschrieben, nicht erst zur vollen Stunde. Der Bestand selbst bleibt unverändert und wird weiter im ERP geführt.

### Behoben
- Die Nachbestell-Option im Produkt-Editor wurde bei jedem Speichern auf „Nein“ zurückgestellt, weil die Bestandsübergabe sie fest vorgab. Jetzt entscheidet die neue globale Einstellung.

## [0.96.1] – 2026-11-06

### Behoben
- Produktetikett (PDF und Bogen aller Shop-Produkte): Die Links in der Produktakte tragen das „&“ jetzt unverändert statt als „&#038;“ – sonst kamen Prüfzahl und Nummer nicht an („Der Link ist abgelaufen“).

## [0.96.0] – 2026-11-06

### Neu: Einblicke ohne Einwilligung – Produkte, Kampagnen, Suche, Fehlerseiten
- Die Seite **Besucher jetzt** hat vier neue Reiter (7, 30 oder 90 Tage):
  - **Produkte:** Trichter je Produkt – Ansichten → in den Warenkorb → Bestellungen, mit Quoten und Hinweisen („viel angesehen, nie im Warenkorb“, „oft im Warenkorb, selten gekauft“).
  - **Kampagnen:** Besuche je `utm_source` und Kampagne (auch von den QR-Codes der Kurzlinks) neben Bestellungen und Umsatz je Quelle aus WooCommerce, mit Quote.
  - **Suche:** häufigste Suchbegriffe der Shop-Suche und was gesucht, aber nicht gefunden wurde.
  - **Fehlerseiten:** Adressen, die es nicht gibt (404), und die Seite, auf der der kaputte Link steht.
- **Ohne Cookie und ohne Kennung:** Es sind anonyme Tageszähler (neue Tabelle `stat`, DB-Version 57). Gezählt wird nicht, wer es war. Angemeldete Personen, Suchmaschinen und Browser mit „Do Not Track“ zählen nicht. Aufbewahrung 90 Tage.
- Suchbegriffe und Fehleradressen erscheinen erst ab 2 gleichen Fällen; Begriffe mit @, Link oder langen Zahlen werden gar nicht gespeichert. Das Skript meldet von der Adresse nur `utm_source` und `utm_campaign`, nie Suchbegriffe oder andere Parameter.
- Hinweis: Bestellungen mit Quelle liefert WooCommerce selbst; ohne Zustimmung des Kunden erfasst es keine Herkunft, deshalb stehen viele Bestellungen unter „unbekannt“.
- Betriebsanleitung: Kapitel D.17, Abschnitt „Besucher jetzt“, um die vier Reiter ergänzt.

## [0.95.0] – 2026-11-06

### Neu: Wege auf der Website – von welcher Seite zu welcher
- Die Seite **Besucher jetzt** hat den Reiter **Wege** (7, 30 oder 90 Tage): die **häufigsten Wege** von Seite zu Seite, **Einstiegsseiten**, **Gekommen von** (Suchmaschine, soziales Netz), und für eine gewählte Seite **Davor** und **Danach**. Dazu die Quote Warenkorb → Kasse.
- **Ohne Cookie und ohne Kennung:** Gezählt wird je Tag nur „von Seite A nach Seite B: n“ aus der Verweisseite, die der Browser beim Laden ohnehin mitschickt. Es wird nicht gespeichert, welche Aufrufe zusammengehören; der ganze Weg einer Person lässt sich daraus nicht herauslesen.
- Wege mit weniger als 3 Fällen werden nur als Summe gezeigt; Zähler werden nach 90 Tagen gelöscht. Warenkorb, Kasse und Bestätigung erscheinen nur als Bereich ohne Pfad. Neuladen, Lesezeichen und Direktaufruf zählen als „Direkt / Neuladen“.
- Neue Tabelle `flow` (DB-Version 56).
- Betriebsanleitung: Kapitel D.17, Abschnitt „Besucher jetzt“, um „Wege“ ergänzt.

## [0.94.0] – 2026-11-06

### Neu: Besucher jetzt – wer gerade auf der Website ist, ohne Cookie
- Neue ERP-Seite **Verkauf → Besucher jetzt** (Recht „Besucher jetzt“): wie viele Seiten gerade offen sind, **auf welchen Seiten** (Titel und Pfad), wie viele davon im **Warenkorb oder in der Kasse**, Handy oder Rechner, **seit wann** und **woher** sie kamen (nur der Host einer fremden Verweisseite, z. B. Suchmaschine oder Instagram). Aktualisiert sich alle 10 Sekunden.
- Im **Live-Bildschirm** zeigt die Karte „Website“ zusätzlich **jetzt online**.
- **Ohne Einwilligungsbanner:** Es wird nichts im Browser gespeichert oder ausgelesen (kein Cookie, kein localStorage) und auf dem Server weder IP-Adresse noch Browserkennung abgelegt. Jede geöffnete Seite meldet sich alle 25 Sekunden mit einer Zufallsnummer, die nur im Arbeitsspeicher des Tabs lebt und mit jedem Seitenaufruf wechselt. Die Zeile verschwindet beim Schließen des Tabs, spätestens nach 30 Minuten.
- Gezählt werden **offene Seiten, keine Menschen** (zwei Tabs zählen doppelt; ein Tab im Hintergrund oder ohne Bedienung seit 10 Minuten zählt nicht mehr mit). Warenkorb, Kasse und Bestellbestätigung erscheinen nur als Bereich, nie mit Pfad oder Titel; Suchbegriffe und Parameter werden abgeschnitten.
- Nicht gezählt werden angemeldete Personen, Suchmaschinen und Browser mit „Do Not Track“. Der Tageszähler der Seitenaufrufe zählt jetzt jede neu geöffnete Seite einmal (Meldungen zum Wachhalten zählen nicht mit).
- Neue Tabelle `presence` (DB-Version 55).
- Betriebsanleitung: Kapitel D.17 um „Besucher jetzt“ ergänzt.

## [0.93.0] – 2026-11-05

### Neu: Produktetikett aus dem ERP drucken
- In der **Produktakte** (Übersicht) gibt es für jedes Produkt, das im Shop steht, die Karte **Etikett**: Produktname, ein **Foto des Moduls** (Produktbild aus dem Shop) und die **Artikel-Nr.** auf einem Etikett.
- **Als PDF öffnen** oder **Etikett drucken** (mit Anzahl) direkt an den Etikettendrucker; Drucker und Rolle sind dieselben wie bei den Plattenetiketten. Lange Namen werden auf bis zu drei Zeilen umgebrochen, fehlt das Bild, steht der Text allein.
- Oben auf der Produktliste: **Etiketten aller Shop-Produkte als PDF**.
- Nur mit dem Recht „Etikettendrucker“; ohne Shop-Verknüpfung gibt es kein Etikett.
- Betriebsanleitung: Kapitel A.12 um „Etikett drucken“ ergänzt.

## [0.92.0] – 2026-11-05

### Neu: Mailverkehr in der Kundenakte
- **Klick auf die E-Mail-Adresse** in der Akte öffnet den ERP-Mailer mit leerer neuer Mail an diese Adresse (statt des Mail-Programms des Rechners). Wer kein Postfach zum Senden hat, behält den bisherigen `mailto:`-Link.
- Neue Karte **Mailverkehr** in der Akte: die letzten 30 Mails von und an die Adresse des Kontakts und die Rechnungsadresse aus dem Profil, mit Richtung, Datum und „ungelesen“. Ein Klick öffnet die Mail in der Mailbox. Der Knopf **Mail schreiben** steht direkt darüber.
- Es erscheinen nur Mails aus Postfächern, die du lesen darfst; ohne Mailbox-Recht fehlt die Karte.
- Betriebsanleitung: Kapitel B.11 ergänzt.

## [0.91.1] – 2026-11-05

### Behoben
- Händler-Import: Die Spalten „Typ“ und „Notiz“ werden jetzt automatisch zugeordnet (vorher blieben sie auf „nicht importieren“, die Notizen gingen verloren).

## [0.91.0] – 2026-11-05

### Neu: Händler per CSV hochladen
- Neues Blatt **Händler (Adressliste)** im Import (Profilmenü → Import & Doku): Firma, Straße, PLZ, Ort, Ansprechpartner, Telefon, E-Mail, Typ, Status, Quelle, Wiedervorlage und Notizen. Ohne Typ gilt „Händler“.
- **Keine Dubletten:** Wer schon da ist (gleiche E-Mail, sonst gleiche Firma am gleichen Ort), wird aktualisiert; leere Zellen der Datei überschreiben nichts. Die Vorschau markiert solche Zeilen als „vorhandener Händler wird aktualisiert“.
- Auf der Seite Kontakte / B2B führt der Knopf **Händler per CSV** direkt zum Import.
- Betriebsanleitung: Kapitel D.19 um den Händler-Import ergänzt.

## [0.90.0] – 2026-11-04

### Neu: Ambassadors im Live-Bildschirm und angeforderte Auszahlungen in „Heute“
- **Aufgabe in „Heute“:** „N Affiliate-Auszahlungen angefordert“ mit Namen und Gesamtsumme, Knopf „Zu den Affiliates“. Sie erscheint nur mit dem Recht „Affiliate-Provision auszahlen“, verschwindet, sobald die Anforderung festgehalten oder abgelehnt ist, und steht auch in der Aufgabenkarte der Wand (dort nur die Anzahl, ohne Namen und Beträge).
- Neue Karte **Ambassadors · letzte 30 Tage** neben den Kampagnen: Bestellungen mit Code, Umsatz und Provision insgesamt, dazu die besten vier mit Code, Aufteilung in Rabatt und Anteil und dem insgesamt Auszahlbaren. Angeforderte Auszahlungen erscheinen als orangefarbener Hinweis.
- Auf der Wand erscheinen weder Zahlungsangaben noch Kundendaten. Die Zahlen sind bis zu fünf Minuten alt. Angemeldete Personen sehen die Karte mit dem Recht „Affiliates“, der Wandbildschirm immer. Unter 1200 px Breite stapeln sich Kampagnen und Ambassadors.
- Betriebsanleitung: Kapitel D.17 beschreibt die Karte.

## [0.89.0] – 2026-11-04

### Neu: Willkommensmail für Ambassadors
- **Mail bei der Aufnahme:** Im Affiliate-Dialog gibt es den Haken „Willkommensmail mit Dank und Anleitung senden“ (bei neuen Affiliates vorgesetzt). Die Mail sagt Danke, was es uns bedeutet, und erklärt in vier Schritten: Code mit Rabatt und Provision, Link, Bereich unter Mein Konto mit der Aufteilung, Auszahlung mit Wartezeit und Mindestbetrag. Dazu Fair Play bei Eigenkäufen und der Hinweis auf eine Rechnung bei gewerblichen Influencern.
- **Konto ist Pflicht:** Ein Affiliate lässt sich nur mit einem Konto im Shop anlegen (vorhandenes Konto per E-Mail oder mit dem Haken „Konto anlegen und Einladung mailen“). Das gilt auch beim Ändern: Affiliates aus früheren Versionen ohne Konto bekommen beim nächsten Speichern eines. Das Feld „E-Mail“ im Dialog entfällt, die Adresse des Kontos gilt. Zugang beenden geht über „Code ist aktiv“ (abschalten); ein anderes Konto eintragen überträgt die Rolle.
- **Empfänger:** die Adresse des Kontos. Wurde das Konto gerade angelegt, steht in der Mail, dass noch eine Mail von WordPress mit dem Link zum Passwort kommt.
- **Noch einmal senden** geht über den Haken beim Ändern; dort steht, wann die Mail zuletzt rausging. Das Senden steht im Ereignisprotokoll.
- **Text änderbar:** Vorlage „Ambassador: Willkommen und Danke“ unter Einstellungen → E-Mail-Vorlagen.
- Betriebsanleitung: Kapitel B.15 um die Willkommensmail ergänzt.

## [0.88.0] – 2026-11-04

### Neu: Gesamtanteil je Affiliate – der Ambassador teilt selbst auf
- **Gesamtanteil statt zwei Zahlen:** Im Affiliate-Dialog legst du einen Prozentsatz fest (zum Beispiel 20 %) und davon den Rabatt für Kunden; der Rest ist die Provision. Das Formular rechnet sie beim Tippen aus. Bestehende Affiliates bekommen als Gesamtanteil die Summe ihres bisherigen Rabatts und ihrer Provision, nichts ändert sich.
- **Der Ambassador bestimmt die Aufteilung:** Unter Mein Konto → Ambassador gibt es ein Feld für den Rabatt seiner Follower (0 bis zum Gesamtanteil, in halben Prozent). 10 + 10, 5 + 15, 0 + 20 – die Summe bleibt der Gesamtanteil. Der Gutschein im Shop wird sofort angepasst. Wer die Aufteilung selbst festlegen will, nimmt den Haken „Der Affiliate darf die Aufteilung selbst bestimmen“ heraus. Jede Änderung steht im Ereignisprotokoll.
- **Konsistenter Satz je Bestellung:** Die Provision einer Bestellung ist jetzt der Gesamtanteil minus der Rabatt, den der Kunde an dieser Bestellung tatsächlich bekommen hat (aus den Gutscheindaten der Bestellung). Rabatt und Provision ergeben so auch dann den Gesamtanteil, wenn die Aufteilung zwischen Warenkorb und Zahlung geändert wird.
- Betriebsanleitung: Kapitel B.15 beschreibt Gesamtanteil und Aufteilung.

## [0.87.0] – 2026-11-04

### Neu: Affiliates – Link mit Code, Buchung der Auszahlungen, Schutz vor Eigenkäufen
- **Link mit Code:** Zu jedem Affiliate gehört `lindenweg16.de/?aff=CODE`. Wer ihn öffnet, bekommt den Rabatt von selbst in den Warenkorb, sobald dort etwas liegt. Der Code steckt dafür in einem Cookie (Laufzeit wie das Empfehlungs-Cookie), das nur beim Klick auf den Link entsteht. Wer den Code selbst entfernt, bekommt ihn in dieser Sitzung nicht noch einmal; abgeschaltete Codes gelten nicht. Der Link steht in der Liste und beim Ambassador unter „Mein Konto“.
- **Auszahlungen werden gebucht:** Jede festgehaltene Auszahlung wird ein festgeschriebener Eigenbeleg auf Werbekosten. Beim ersten Mal entsteht eine Kostenstelle „Affiliate: Name“ mit dem Code als Gutscheincode; Beleg und Umsatz stehen dann unter Marketing nebeneinander. Abschaltbar unter Einstellungen → Marketing („Affiliate-Auszahlungen automatisch als Beleg buchen“, Vorgabe an).
- **Stornieren statt Minusbetrag:** Eine falsche Auszahlung wird mit Begründung storniert (Guthaben steigt wieder, der Beleg bekommt einen Gegenbeleg). Negative Beträge lassen sich nicht mehr eintragen. Beim Ambassador erscheinen stornierte Auszahlungen nicht.
- **Eigenkäufe:** Der Code gilt nicht für das Konto und die Adressen des Affiliates (Warenkorb), die klassische Kasse bricht mit einem Hinweis ab, und was trotzdem durchkommt, zählt nicht für Umsatz und Provision („Eigenkauf nicht gezählt“). Ein Strohmann mit fremdem Konto und fremder Adresse bleibt unerkannt.
- Betriebsanleitung: Kapitel B.15 um Link, Buchung, Storno und Eigenkäufe erweitert.

## [0.86.0] – 2026-11-04

### Neu: Rolle „Ambassador“ – Zahlen und Auszahlung für Affiliates unter „Mein Konto“
- **Rolle `lw16_ambassador`:** Im Affiliate-Dialog gibt es das Feld „Konto im Shop“. Mit der E-Mail-Adresse wird der Affiliate mit einem Shop-Konto verknüpft und das Konto bekommt zusätzlich die Rolle Ambassador (die Kundenrolle bleibt). Gibt es noch kein Konto, legt das ERP es auf Wunsch an (Haken „Konto anlegen und Einladung mailen“); WordPress schickt die Mail zum Passwort setzen. Feld leeren nimmt Rolle und Zugang wieder weg. Die Rolle hat nur das Recht „read“.
- **Neuer Punkt „Ambassador“ unter Mein Konto** (nur für verknüpfte Konten): Code, Rabatt und Provision, Kontostand (auszahlbar, in Wartezeit, ausgezahlt), Zahlen für 30 Tage bis alles (Bestellungen, Warenwert netto, Provision) und die eigenen Auszahlungen. Kundendaten erscheinen nie.
- **Auszahlung anfordern:** Der Ambassador verlangt sein ganzes auszahlbares Guthaben und nennt die Zahlungsangabe. Nur ab einem Mindestbetrag (Einstellungen → Marketing, Vorgabe 20 €) und nur eine offene Anforderung zugleich. Der Shop bekommt eine Mail an die Firmen-Adresse.
- **Im ERP:** Offene Anforderungen stehen als Kasten oben auf der Affiliates-Seite. „Auszahlung festhalten“ übernimmt die Zahlungsangabe und schließt die Anforderung; „Ablehnen“ braucht eine Begründung, die der Ambassador sieht. Beides verlangt `verkauf.affiliates.auszahlen`.
- Wird ein Konto gelöscht, löst sich die Verknüpfung; der Affiliate bleibt.
- Betriebsanleitung: Kapitel B.15 um Ambassador-Zugang und Anforderungen erweitert.

## [0.85.0] – 2026-11-04

### Neu: Affiliates – Influencer mit eigenem Rabattcode
- **Verkauf → Marketing → Affiliates:** Meldet sich ein Influencer, der einen Code für seine Zuschauer möchte, legst du ihn hier an: Name, Kanal, Rabatt für Kunden in Prozent, Provision in Prozent. Der Rabattcode (aus dem Namen vorgeschlagen, z. B. `ANNA10`) entsteht gleichzeitig als normaler WooCommerce-Gutschein und gilt sofort.
- **Der Code bleibt:** Er lässt sich nach dem Anlegen nicht ändern, und Affiliates werden nicht gelöscht, nur abgeschaltet (der Gutschein wird dann deaktiviert). Ein Code, den es im Shop schon gibt, wird abgelehnt.
- **Auswertung je Affiliate** für 30 Tage, 90 Tage, 12 Monate oder alles: Bestellungen, Umsatz, Provision, auszahlbares Guthaben und was noch in der Wartezeit steckt. Gezählt werden bezahlte Bestellungen mit dem Code. Die Provision rechnet auf den Warenwert netto nach Rabatt und Erstattungen, ohne Versand und Steuer.
- **Satz von damals:** Sobald eine Bestellung bezahlt ist, merkt sie sich den Provisionssatz. Eine spätere Änderung wirkt nur auf neue Bestellungen.
- **Wartezeit:** Provision wird erst nach 30 Tagen auszahlbar (Einstellungen → Marketing → „Wartezeit für Affiliate-Provision“).
- **Auszahlungen festhalten:** Betrag, Datum, Notiz. Das ERP überweist nichts. Auszahlungen werden nur angehängt; ein Fehler wird mit einem negativen Betrag und Notiz korrigiert (seit 0.87.0: stattdessen Stornieren). Mehr als das Guthaben lässt sich nicht eintragen.
- **Neue Rechte:** `verkauf.affiliates` (ansehen und anlegen) und `verkauf.affiliates.auszahlen` (Auszahlung festhalten; steht in keiner Vorlage). Anlegen, Ändern und Auszahlen stehen im Ereignisprotokoll.
- Neues Kapitel B.15 in der Betriebsanleitung; der Verweis auf das Kapitel „Lagerplätze, Etiketten und Scannen“ wurde auf B.16 nachgezogen.

## [0.84.0] – 2026-11-04

### Neu: Angemeldete Geräte
- **Profilmenü → „Angemeldete Geräte“:** zeigt alle eigenen Anmeldungen (Gerät und Browser, Anmeldezeit, gültig bis, Adresse) und beendet mit einem Klick alle außer der aktuellen. Eine neue Anmeldung meldet andere Geräte nicht ab; Browser und App vom Home-Bildschirm haben je eine eigene Anmeldung.

## [0.83.0] – 2026-11-03

### Neu: Betriebsanleitung auf dem Stand des Plugins, mit Schaubildern und CI-Prüfung
- **Aktualisiert:** Die Anleitung stand noch bei 0.34.1. Jetzt sind alle Funktionen bis 0.82 beschrieben. Dreizehn neue Kapitel: Inventur und Bestandswert (A.14), Einkauf und Bestellscheine (A.15), Tagesplan und Nachtschicht (A.18), Angebote (B.12), Reklamationen (B.13), Nachkauf (B.14), Urlaub und Abwesenheit (C.9), Bankabgleich und Vivid (D.11), Offene Posten und Mahnungen (D.12), Steuer und DATEV (D.13), Liquidität und Was wäre wenn (D.14), Live-Bildschirm (D.17) und Claude-Zugang (D.26).
- **Ergänzt** in bestehenden Kapiteln: Rüst-, Druck- und Wartezeit je Platte, aktive Filamentrolle, Betriebsstunden und „Drucke ohne Auftrag“, Soll gegen Ist seit 0.80, Lagerprotokoll mit Filtern, Shop-Bestellungen ansehen und erstatten, Update über WordPress mit Kanal und Sicherung, Ereignisprotokoll, SKR03 mit Suchfeld, Belegstapel, Dauerbuchungen „auf Rechnung warten“, Stundenlohn und Wochenrückblick, Türklingel, neue automatische Läufe und eine Tabelle der neuen Rechte. Die Seitenleiste in Kapitel 2 zeigt alle heutigen Reiter.
- **Korrigiert:** Mehrere Kapitelverweise zeigten auf das falsche Kapitel („Aufkleber … Kapitel A.9“ meinte Drucker und Wartung), „Bearbeiten und Erstatten bleibt in WooCommerce“, „Update ist ein Austausch des Ordners“ und die Angabe, Komponenten und Dauerbuchungen gebe es nur in der Klassischen Ansicht.
- **Schaubilder:** Jedes der 85 Kapitel beginnt mit einem Schaubild (wer macht was, in welcher Reihenfolge, wo gibt es Pflichten), dazu 9 Schaubilder unter einzelnen Zwischenüberschriften und zwei gezeichnete Übersichten (Aufbau des Plugins, Dienste im Netz). Sie stehen in `docs/schaubilder.py`, funktionieren hell und dunkel, am Handy und im Druck.
- **CI:** Neuer Job „anleitung“ in `.github/workflows/tests.yml`. `python3 docs/anleitung.py check` prüft Aufbau, Sprungmarken, Kapitelverweise, Bilder, ein Schaubild je Kapitel und dass der Stand der Anleitung nicht hinter einer Version mit `### Neu` im CHANGELOG zurückliegt. Der Job baut die Anleitung außerdem als PDF (Artefakt `betriebsanleitung-pdf`).
- **Werkzeug:** `python3 docs/anleitung.py sync` vergibt Kapitelnummern, baut das Inhaltsverzeichnis, setzt den Stand und fügt die Schaubilder ein. Kapitelnummern und Verzeichnis werden nicht mehr von Hand gepflegt. Hinweis in `CLAUDE.md`.
- Die neuen Kapitel haben keine Bildschirmfotos (keine Testinstallation zur Hand); die vorhandenen Fotos stammen noch aus der Zeit vor 0.65.

## [0.82.0] – 2026-11-03

### Neu: Mehrere Belege auf einmal hochladen
- Im Belegdialog gibt es **„Mehrere Belege auf einmal (jede Datei ein Beleg)“**. Du wählst mehrere Fotos, PDFs oder E-Rechnungen; jede Datei wird ein eigener Beleg.
- Die Dateien werden nacheinander ausgelesen und im gewohnten Formular gezeigt („Beleg 2 von 10“). Du speicherst, speicherst und schreibst fest, **überspringst** oder beendest den Stapel. Gespeichert wird nur, was du bestätigst.
- Am Ende steht eine Zusammenfassung („7 von 10 Belegen gespeichert, 3 übersprungen“). „Datei wählen“ bleibt wie bisher für mehrseitige Belege (mehrere Fotos = Seiten eines Belegs).

## [0.81.1] – 2026-11-03

### Neu: Konto per Suchfeld wählen
- Wo ein Konto gewählt wird (Beleg erfassen und bearbeiten, Filter „Kategorie“ in der Belegliste, Beleg-Formular im Admin), ist das Dropdown durch ein **Suchfeld mit Vorschlägen** ersetzt: Nummer oder Text tippen („46“, „bewir“, „porto“), Konto aus der Liste wählen. Ein ungültiger Text springt auf das letzte Konto zurück, im Filter leert er die Auswahl.

## [0.81.0] – 2026-11-03

### Neu: Buchhaltung mit dem vollständigen SKR03
- Der Kontenrahmen enthält jetzt **alle rund 1.550 SKR03-Konten** (Anlage- und Umlaufvermögen, Verbindlichkeiten, Eigenkapital, Aufwand, Erlöse, statistische Konten), nicht mehr nur den kuratierten Auszug. Daten in `includes/Modules/Accounting/KontenrahmenSkr03.php`.
- Die bisher kuratierten Konten behalten Obergruppe, Hinweis und Abzugsfähigkeit (z. B. 4650 Bewirtung 70 %). Neu kuratiert: 4635 und 4654 (nicht abzugsfähig, 0 %).
- Alle anderen Konten werden nach Nummernkreis gruppiert (z. B. 4100–4199 „Löhne und Gehälter“). Aufwands- und Erlöskonten erscheinen in der Kontenauswahl der Belege und in der EÜR, Bestands-, Kapital- und Statistikkonten sind nur im Kontenrahmen selbst enthalten.
- Tests: `tests/KontenrahmenTest.php`.

## [0.80.2] – 2026-11-03

### Behoben: Beleg-Upload las gescannte PDFs nicht
- Auf dem Server ist keine Texterkennung (Tesseract) eingerichtet. Fotos wurden deshalb schon im Browser gelesen, **gescannte PDFs** (ohne Textschicht) aber nicht: Es kam nur der Hinweis, Tesseract werde gebraucht.
- Jetzt werden auch gescannte PDFs im Browser gelesen: Die ersten drei Seiten werden mit pdf.js in Bilder verwandelt und mit derselben Texterkennung wie die Fotos gelesen. Die Datei verlässt dabei das Gerät nicht, nur der gelesene Text geht an den Server.
- Schlägt das Laden der Texterkennung oder des PDF-Lesers fehl (kein Internet, blockiert), steht jetzt genau das in der Meldung.

## [0.80.1] – 2026-11-03

### Geändert
- **Anmeldung hält mindestens 14 Tage:** Auch ohne „Angemeldet bleiben“ (WordPress-Standard: 2 Tage) bleibt man 14 Tage angemeldet. Die Live-Anzeige behält ein Jahr.

## [0.80.0] – 2026-11-03

### Neu: Rüst-, Druck- und Wartezeiten sauber messen, Soll gegen Ist neu aufgebaut
- **Drei getrennte Zeiten je Platte:** Rüsten (Handarbeit), Druck (Maschine) und Warten (freigegeben bis Rüsten, Druck fertig bis gemeldet).
- **Rüsten:** Auf der Platte und auf der Karte gibt es **Pause/Weiter**; Pausen zählen nicht zur Rüstzeit. Lief das „Rüsten“ nur, weil die Datei zum Drucker hochgeladen wurde, gilt es als Maschinenzeit: Mit **„Rüstzeit selbst messen“** startet man die Uhr neu. Als Arbeitszeit gebucht wird nur noch gemessene oder von Hand gesetzte Rüstzeit (bisher auch die Upload-Zeit).
- **Druckzeit vom Drucker:** Start und Ende kommen aus dem Bambu-Auftrag statt aus dem Zeitpunkt der Abfrage. Die Quelle (Drucker, Abfrage, Hand) wird je Platte gespeichert und angezeigt. Fehlgeschlagene Drucke werden markiert.
- **Soll gegen Ist:** Druckzeit **je Teil** aus reinen Platten (nur ein Artikel), als Median statt Mittelwert. Gemischte Platten zählen nur, wenn es für den Artikel keine reine gibt, und sind als „geschätzt“ markiert. Fehlgeschlagene Drucke und Platten ohne Druckzeit werden nicht gewertet, aber in der **Datenqualität** gezählt.
- **Rüst-Soll:** Neue Einstellung „Geplante Rüstzeit je Platte“ (Workflow → Einstellungen → Rüsten). Soll gegen Ist zeigt Ist (Median) und Abweichung, auch je Drucker.
- Neue Spalten an den Platten (`setup_src`, `setup_paused_s`, `setup_pause_at`, `print_src`, `print_failed`), DB-Version 54. Alte Platten ohne Herkunft zählen für das Rüsten nicht. Tests: `tests/ErpVarianceTest.php`.

## [0.79.0] – 2026-11-03

### Version 0.79
- Sammelversion der letzten Änderungen: Filamentrolle als **aktiv** setzen (Verbrauch wird zuerst von ihr abgezogen, 0.78.4) und Bestellungen im Einkauf **auch ohne Meldebestand** vermerken (0.78.7).

## [0.78.7] – 2026-11-03

### Neu: Einkauf – Bestellung auch ohne Meldebestand vermerken
- Auf der Einkaufsseite gibt es oben **„Bestellung vermerken – auch ohne Meldebestand“**: Kleinteil oder Verbrauchsmaterial wählen, Menge, Lieferant, Preis und Liefertermin eintragen, „Bestellt ✓“. Bisher ging das nur für Teile, die unter „Bestellen“ standen.
- Die Bestellung wartet danach wie jede andere unter „Unterwegs“ auf den Wareneingang. Menge, Lieferant und Preis sind aus den Stammdaten vorbelegt.

## [0.78.6] – 2026-11-03

### Behoben: Platte sprang bei automatisch geslicter Datei nicht auf „Rüsten“
- Der Abgleich mit dem Bambu-Auftrag kannte „Rüsten“ nie: Die Platte blieb auf „bereit“, bis der Druck lief, und die Rüstzeit wurde 0. Das hat nichts mit dem Raspberry-Update zu tun. Jetzt wechselt die Platte auf „Rüsten“, sobald die Bridge den Auftrag annimmt oder die Datei hochlädt.

### Neu: Rüstzeit von Hand ändern
- Auf der Plattenseite gibt es **„Rüstzeit ändern“** (bereit, rüsten, druckt, zu melden). Die Zeit in Minuten gilt statt der gestoppten, wird beim Melden als Arbeitszeit gebucht und fließt in die Nachrechnung ein. Leer lassen = wieder die gestoppte Zeit. Jede Änderung steht im Protokoll.
- Neue Spalte `setup_min` an `runs` (DB-Version 53).

### Neu: „Drucke ohne Auftrag“
- Auf der Druckerseite steht eine Liste der Drucke, die aus der Bambu-App, Bambu Studio oder von Hand gestartet wurden (Zeit, Datei, Dauer, Ende). Neue Tabelle `bambu_free_prints`; erfasst wird ab diesem Update.

## [0.78.5] – 2026-11-03

### Behoben: Mails kamen immer wieder als ungelesen zurück
- Öffnen/Markieren setzte das Gelesen-Flag nur lokal und schickte es im Hintergrund an den Mailserver. Der nächste Abgleich übernahm aber den **alten Serverstand** und setzte die Mail zurück auf ungelesen – sobald der Hintergrundauftrag noch nicht durch war oder fehlschlug, und ohne jeden neuen Versuch.
- Lokal gesetzte Markierungen (gelesen/ungelesen, Stern) werden jetzt gemerkt, bis der Server sie bestätigt. Der Abgleich überschreibt sie bis dahin nicht und schickt sie erneut an den Server; nach 7 Tagen ohne Bestätigung gilt wieder der Serverstand.

### Neu: Betriebsstunden der Drucker werden mitgezählt
- Betriebsstunden entstanden bisher nur aus dem Druckjournal, also erst, wenn eine Werkstatt-Platte gemeldet wurde. Drucke von Hand, aus Bambu Studio/App und nie gemeldete Platten fehlten.
- Die Statusmeldungen der Bambu-Bridge messen jetzt jeden Druck (Beginn bis Ende). Läuft keine Werkstatt-Platte dazu, wird die Laufzeit am Drucker gesammelt und zu den Betriebsstunden des verknüpften Geräts addiert (Wartungsfälligkeit, Düsentausch, Anzeige). Platten werden nicht doppelt gezählt.
- Neue Spalten `print_since`, `untracked_print_s` an `bambu_printers` (DB-Version 52). Gezählt wird ab diesem Update.

## [0.78.4] – 2026-11-02

### Neu: Filamentrolle als „aktiv“ setzen
- Bei jeder Rolle gibt es jetzt **„Als aktiv setzen“** (und „Nicht mehr aktiv“). Vom Verbrauch der Charge wird immer **zuerst die aktive Rolle** abgezogen, erst danach die übrigen Rollen im Drucker und die neuen.
- Je Charge (Farbe/Material) ist nur eine Rolle aktiv; eine neu aktive Rolle löst die bisherige ab und gilt automatisch als „in Benutzung“. Wird die aktive Rolle leer gemeldet, entfällt die Markierung.
- Neue Spalte `is_active` an den Rollen, REST-Aktionen `aktiv` / `inaktiv` an `filament/rolle`. Test: `tests/BetriebFilamentRollsTest.php`.

## [0.78.3] – 2026-11-02

### Claude-Zugang: Tagesüberblick zeigt Wartung, Nachbestellen, Material, B2B und Mails
- **Druckerwartung:** je Drucker, was fällig ist und warum (Düsentausch, wöchentliche/monatliche/jährliche Wartung). Bisher stand dort nur „1 Drucker braucht Wartung“.
- **Nachbestellen:** alle Vorschläge aus Lager → Einkauf (Kleinteile, Komponenten, Filament) mit Bestand, Reichweite, Meldegrenze, Bestellmenge und Bestelllink, dazu was schon bestellt und unterwegs ist.
- **Material:** Filament je Farbe mit Bestand, Verbrauch, Reichweite, Ampel, „trocknen“ und den einzelnen Rollen.
- **B2B-Wiedervorlagen:** fällige und in den nächsten 7 Tagen anstehende, mit Firma, Ansprechpartner, Status, Mail und Telefon.
- **Mails:** je Postfach alle Mails der letzten 3 Tage mit „gelesen“/„beantwortet“, dazu ältere ungelesene. Ganze Mails liest Claude über `/lw16/v1/erp/postfach/mail/<id>`, die Hinweise dazu stehen jetzt beim Verbinden.
- Der Auftragstext für den Morgenbericht hat dafür eigene Abschnitte („Nachbestellen & Material“, „Drucker & Wartung“, „B2B“, „Mails“).

## [0.78.2] – 2026-11-02

### Behoben: Claude-Briefing bricht beim Verbinden ab (Timeout)
- **Ursache:** Beim Verbinden schickt Claude nacheinander Begrüßung, Benachrichtigung und Werkzeugliste und gibt dafür zusammen 30 Sekunden. Über den normalen REST-Weg lud jede dieser Anfragen erst WooCommerce, das ganze ERP und das Theme. War der IONOS-Webspace gerade ausgelastet (gemessen: 5–8 s selbst für statische Dateien), reichte die Zeit nicht.
- **Schnellweg (`Mcp\FastPath`):** Begrüßung, Ping, Werkzeug- und Vorlagenliste und Benachrichtigungen werden jetzt schon beim Laden der Plugin-Datei beantwortet, vor WooCommerce und vor dem Plugin-Start. Im Test etwa 20-mal weniger Rechenzeit (0,02 statt 0,38 s). Werkzeugaufrufe, falsche Schlüssel (401) und Drosselung (429) laufen unverändert über den normalen Weg.
- Test: `tests/McpFastPathTest.php`.

## [0.78.1] – 2026-11-02

### Neu: Claude-Zugang im ERP
- Sind die ERP-Menüs im wp-admin ausgeblendet (Workflow-Einstellung „wp-admin ausblenden“), war die Seite „Claude-Zugang“ nicht mehr zu finden. Sie steht jetzt auch im **ERP unter Profilmenü → Claude-Zugang**: Schlüssel anlegen und löschen, Adresse für claude.ai und Befehl für Claude Code zum Kopieren, Anleitung und Auftragstext für den täglichen Bericht.
- Neues Recht `verwaltung.claude` – nur Vollzugriff, nicht vergebbar – plus WordPress-Rolle Administrator. Fehlt die Rolle, erklärt das ERP jetzt „Administrator“ statt „Shop-Manager“.
- Der MCP-Zugang kann die Schlüsselverwaltung (`/lw16/v1/erp/claude`) weder lesen noch ändern.
- Neu: `includes/Erp/Pages/ClaudeZugang.php`, `assets/erp/pages/claude.js`. Test: `tests/McpTokensTest.php`.

## [0.78.0] – 2026-11-02

### Neu: Claude-Zugang (MCP-Server)
- Das Plugin hat einen eigenen **MCP-Server** unter `/wp-json/lw16/v1/mcp` (Model Context Protocol, Streamable HTTP). Damit kann Claude – als Connector in claude.ai, in Claude Code oder als geplante Aufgabe – Shop und ERP lesen und z. B. jeden Morgen einen Lagebericht mit Handlungsanweisungen schreiben.
- Werkzeuge: `tagesueberblick` (Aufgaben aus „Heute“, alle Punkte der täglichen Übersichtsmail, Kennzahlen, Bestellungen je Status, Umsatz mit Vorwoche/Vorjahr), `bestellungen`, `routen_auflisten` und `rest_lesen` (jede REST-Route: ERP `lw16/v1`, WooCommerce `wc/v3`/`wc-analytics`, WordPress), `datenbank_tabellen` und `datenbank_abfrage` (nur lesend). Dazu die Vorlage `tagesbericht`.
- Neue Seite **wp-admin → Verwaltung → Claude-Zugang** (nur Administratoren): Schlüssel anlegen und löschen, fertige Adresse für claude.ai und Befehl für Claude Code, Anleitung und Auftragstext für den täglichen Bericht.
- Sicherheit: Schlüssel nur als SHA-256 gespeichert, arbeitet mit den Rechten seines Kontos. Voreinstellung „nur lesen“; mit „darf ändern“ gibt es zusätzlich `rest_schreiben` (mit Grund im Audit-Protokoll), Rechte, Konten, Plugins, Einstellungen und die Schlüsselverwaltung bleiben gesperrt. SQL wird geprüft und läuft in einer Nur-Lese-Transaktion mit Zeitlimit; Passwort-Hashes, Sitzungen und Schlüssel sind gesperrt. Fehlversuche werden gedrosselt.
- Anleitung: `docs/claude-mcp.md`. Tests: `tests/McpProtocolTest.php`, `tests/McpSqlGuardTest.php`, `tests/McpTokensTest.php`.

## [0.77.0] – 2026-11-02

### Neu: Dauerbuchungen „auf Rechnung warten“
- Neuer Schalter **„Auf Rechnung warten“** an jeder Dauerbuchung (Buchhaltung → Dauerbuchungen → Neu/Ändern). Gedacht für Abos und Verträge, zu denen jeden Monat eine eigene Rechnung kommt (Telefon, Software, Strom).
- Zum Termin wird dann **noch kein Beleg gebucht**. Stattdessen wartet der Termin auf seine Rechnung. Hochladen oder Fotografieren öffnet die normale Beleg-Erfassung, vorbelegt mit Händler, erwartetem Betrag, Konto und Notiz. Betrag und Datum stellst du auf die echte Rechnung ein, E-Rechnungen (XML) werden übernommen. Erst dann entsteht der Beleg mit der Datei in der Hash-Kette (Quelle „Dauerbuchung“), auf Wunsch gleich festgeschrieben.
- Kommt in einem Zeitraum keine Rechnung, lässt sich der Termin mit Pflicht-Grund als **„Entfällt“** schließen. Es wird nichts gebucht und nichts gelöscht, alles steht im Protokoll.
- **Startseite „Heute“:** neue Aufgabe „Rechnung zur Dauerbuchung hochladen“ (nur mit dem Recht Buchhaltung, nicht auf dem Wandbildschirm). Sie führt direkt in den Reiter Dauerbuchungen. Die Belegliste zeigt einen Hinweis, solange Termine warten.
- Dauerbuchungen ohne Schalter laufen unverändert: Beleg sofort, festgeschrieben, im Journal. Lauf und „Jetzt buchen“ nutzen jetzt dieselbe Ausführung (`DauerbuchungRepository::ausfuehren`).
- Datenbank (DB_VERSION 51): Spalte `dauerbuchungen.auf_rechnung`, neue Tabelle `dauerbuchung_offen` (je Dauerbuchung und Fälligkeit ein Termin). Die Tabelle wird beim Zurücksetzen der Buchhaltung mit geleert.
- Tests: `tests/ErpTasksTest.php`, `tests/ErpBuchBuchungenTest.php`.

## [0.76.3] – 2026-11-02

### Neu: Türklingel über Home Assistant
- Statt dass die Programme auf dem Raspberry Pi laufend nachfragen, **klingelt WordPress**, wenn es etwas gibt: bei einem neuen Bambu-Druck, Slicing- oder Etikettenauftrag, wenn hängende Aufträge wieder freigegeben werden, bei „Etikett erneut drucken“ und wenn jemand das Kamerabild öffnet.
- Die Klingel ist ein kurzer HTTPS-Aufruf an einen Webhook von Home Assistant (z. B. über Nabu Casa), ohne auf die Antwort zu warten und gesammelt am Ende des Aufrufs. Home Assistant gibt sie per MQTT (Mosquitto) an den Pi weiter. Sie enthält nur Kanal und Drucker-ID, keine Auftragsdaten.
- Einstellung unter Betrieb → Bambu-Lab-Drucker → „Türklingel über Home Assistant“, mit Testklingel. Nur HTTPS-Adressen.
- Pi-Programme: neue Einstellungen `DOORBELL_MQTT_HOST`, `…_PORT`, `…_USER`, `…_PASSWORD`, `…_TLS`, `DOORBELL_TOPIC`, `DOORBELL_FALLBACK`. Mit verbundener Klingel startet ein Auftrag nach 1–2 Sekunden, nachgefragt wird nur noch alle 5 Minuten; ohne Klingel läuft alles wie in 0.76.2. Anleitung mit fertiger Automation: `raspberry-pi/README.md`, „Türklingel“.
- Die `.htaccess`-Drossel aus 0.76.2 ist aus dem README entfernt: Sie hat auf dem IONOS-Webspace die ganze Seite mit Fehler 500 lahmgelegt.
- Tests: `tests/BetriebDoorbellTest.php`, `raspberry-pi/tests/test_doorbell.py` (inkl. Durchlauf gegen einen echten Mosquitto-Broker, wenn installiert).

## [0.76.2] – 2026-11-02

### Behoben: Raspberry-Pi-Programme überlasten den Webspace (Fehler 500/503)
- **Ursache:** Bambu-Bridge, Slicing-Worker und Etikettendrucker-Client fragten zusammen rund **1.800-mal pro Stunde** bei WordPress an – fast immer mit der Antwort „nichts zu tun“. Jede Anfrage startet WordPress samt WooCommerce; auf dem IONOS-Webspace waren damit die PHP-Prozesse belegt, wp-admin und das Plugin-Update brachen mit 500/503 ab.
- **Leerlauf:** Nach jeder leeren Antwort verdoppelt sich die Pause bis zur nächsten Abfrage (5 → 10 → 20 → 40 → 60 s, Etiketten bis 30 s). Sobald ein Job kommt, geht es wieder im kurzen Takt. Neue Einstellung `IDLE_POLL_MAX`.
- **Status (Bambu):** wird nur noch bei einer Änderung (Zustand, Fortschritt, Fehler, AMS) gemeldet, sonst einmal pro Minute als Lebenszeichen (`STATUS_HEARTBEAT`). Temperaturen gehen mit dem Lebenszeichen mit.
- **Kamera (Bambu):** Standbilder gehen nur noch hoch, solange jemand das Live-Bild ansieht (wp-admin, ERP-Druckfarm, Bildschirme) und bis zu zwei Minuten danach. WordPress meldet das im neuen Feld `camera` der Antwort auf `/status` und `/snapshot` (`CAMERA_ONLY_WHEN_WATCHED`). Ältere Bridges ignorieren das Feld.
- **Fehler behoben:** Bei Serverfehlern (500/503) setzten alle drei Programme ihre Wartezeit sofort wieder auf 1 Sekunde zurück und fragten gerade bei Überlast **jede Sekunde** nach. Jetzt wird wirklich immer länger gewartet (bis 30 s), ein `Retry-After`-Header wird beachtet.
- Die Pi-Programme aktualisieren sich nicht selbst: Die neuen Versionen von `bambu_bridge.py`, `slicing_worker.py` und `haster_print_client.py` müssen auf dem Pi eingespielt werden.
- Tests: `raspberry-pi/tests/test_pacing.py`, `tests/BambuKameraZuschauerTest.php`.

## [0.76.1] – 2026-11-02

### Schneller: Plugin lädt nur noch, was der Aufruf braucht
- Bisher wurde bei **jedem** Seitenaufruf jede Admin-Seitenklasse und jede REST-Klasse geladen, nur um ihre Hooks anzumelden – rund 1,9 MB PHP-Code auf jeder wp-admin-Seite. Auf kleinem Webspace kostet das spürbar Speicher und Zeit und kann bei knappem `memory_limit` zu Fehler 500 führen.
- Neuer Helfer `Core\Lazy`: Die 17 Betrieb-Seiten (Artikel, Lager, Lagerplätze, Drucker, Bambu, Versand …), die Konfigurator-Verwaltung, die Postfach-Verwaltung und der Event-Editor werden nur noch geladen, wenn ihre Seite offen ist oder ein Formular/AJAX-Aufruf (`admin-post.php`, `admin-ajax.php`) kommt. Die sechs REST-Klassen laden erst bei einem echten API-Aufruf (`rest_api_init`).
- Das stillgelegte alte Lager-Modul wird gar nicht mehr geladen; die wp-admin-Schalter des Workflows („ausblenden“/„sperren“) lesen die Einstellung direkt, ohne die große Workflow-Klasse.
- Ergebnis auf der wp-admin-Startseite: etwa **40 % weniger** geladener Plugin-Code (1,85 → 1,1 MB) und ein Drittel weniger Speicher. Verhalten unverändert; neuer Test `CoreLazyTest` prüft, dass jede Seite ihrer Klasse zugeordnet bleibt.

## [0.76.0] – 2026-11-02

### Neu: Mehrtägige Events (Marketing)
- Bei einer Kampagne gibt es neben dem **Veranstaltungstag** (erster Tag) das optionale Feld **„Veranstaltung bis“** für den letzten Tag. Leer oder gleicher Tag = eintägig; ein Ende vor dem Start oder ohne Veranstaltungstag wird abgelehnt.
- Der Zeitraum erscheint als „Start – Ende“ (Kampagnenliste, Verkauf), die Umsatzauswertung läuft bis zum letzten Veranstaltungstag (plus Nachlauf), der Zeitraumfilter in Buch → Marketing zählt ein Event, sobald ein Tag in den Zeitraum fällt, und die Belegvorschläge berücksichtigen den ganzen Zeitraum.
- Neue Spalte `kampagnen.event_ende` (DB-Version 50, wird beim Update automatisch angelegt).

## [0.75.0] – 2026-11-02

### Neu: Nachtschicht-Planer (Produktion → Tagesplan)
- Über Nacht wechselt niemand die Platte – jeder freie Drucker bekommt genau eine. Der Planer nimmt die **freigegebenen Platten** aus dem Workflow und den **Live-Zustand der Bambu-Drucker** und wählt je Drucker die Platte, die das Nachtfenster am besten füllt, deren **Material und Farbe schon im AMS** stecken (sonst „umrüsten“), die dringend ist (Lager leer oder unter Soll, lange freigegeben) und für die die Rolle reicht.
- Drucker, die noch bis in die Nacht drucken oder offline sind, stehen mit Grund daneben; kurze Platten bleiben für den Tag.
- Feierabend und Aufstehzeit einstellbar; eine Stunde vor dem Feierabend kommt der Plan als **Push-Nachricht** (Meldungsart „Nachtschicht“, im Profil einschalten).

### Neu: Ehrlicher Stundenlohn (Zahlen → Berichte)
- **Was pro gearbeiteter Stunde bleibt – je Produkt, Kanal und Markt.** Deckungsbeitrag = Erlös − Material/Maschine/Komponenten − Stand- und Kampagnenkosten; Stunden = Nachbearbeitung laut Kalkulation (hochgerechnet auf die erfassten Produktionsstunden), Packen/Versand je Bestellung, Vertriebszeit für Händler, Standzeit auf dem Markt (Kasse auf bis zu).
- Zwei Werte: je Stunde an Produkt und Kunde – und **„alles“**, geteilt durch sämtliche erfassten Stunden inklusive Verwaltung und Marketing. Dazu ein paar Sätze: bestes/schwächstes Produkt, Kanal, Anteil Gemeinzeit.

### Neu: Nachkauf (Verkauf → Kunden)
- Aus dem **Bestellrhythmus** jedes Händlers und Stammkunden (mindestens zwei Bestellungen): wann die nächste Bestellung zu erwarten ist, wie sicher das ist und wer **überfällig** ist oder **verloren zu gehen droht**. Mit Lieblingsartikeln.
- **Mailvorschlag** mit einem Klick – bei Händlern mit frischem, persönlichem **Nachbestell-Link**; Eintrag und Wiedervorlage in der Kundenakte. „Ruhe“ für Kunden, die sich schon gemeldet haben.
- Fällige Händler stehen auch im täglichen Überblick.

### Neu: Was wäre wenn (Liquidität)
- Regler direkt in der Vorschau: Shop-Umsatz ±, Preise ±, Kunden zahlen später, **einmalige Ausgabe** in einer bestimmten Woche (neuer Drucker), Mehrkosten je Monat, **Aushilfe** (Stunden × Lohn), **Kunden fallen aus**. Die Kurve rechnet sofort neu, grau daneben der Plan ohne Änderung; die Annahmen bleiben im Browser gespeichert.

### Neu: Wochenrückblick (Zahlen → Übersicht)
- Die Woche als **kurze Geschichte**: Umsatz und Trend, Bestseller, Markt oder Kanal der Woche, Stundenlohn, Platten und Sorgenkind-Drucker, Lager, wer bald nachbestellt, Kontostand in vier Wochen – und **genau ein Tipp** für die nächste Woche. Freitags um 16 Uhr per Mail (einstellbar), auch frühere Wochen ansehbar.

### Behoben: Marktkasse fehlte in der EÜR
- Der Tagesumsatz der Marktkasse wird als Beleg auf einem Erlöskonto angelegt. Die EÜR hat solche Belege bei den Ausgaben richtig ausgelassen – aber **auch nicht als Einnahme gezählt**. Beim Festschreiben landete der Umsatz zudem als **Ausgabe** im Buchungsjournal und im DATEV-Export mit falschem Vorzeichen.
- Jetzt: eigene EÜR-Zeile „Marktkasse (Tagesumsätze)“, zählt bei der Kleinunternehmergrenze und in der Umsatzsteuer mit, neue Journalbuchungen sind Einnahmen, und der DATEV-Export bucht ihn als Bareinnahme (Kasse an Erlöse) – auch für schon vorhandene falsche Buchungen. **Bitte die EÜR dieses Jahres noch einmal ansehen.** Bereits falsch gebuchte Journaleinträge bleiben stehen (GoBD); bei Bedarf mit dem Steuerberater stornieren und neu buchen.

### Technisch
- Neue Rechte `fertigung.nachtschicht`, `finanzen.stundenlohn` (braucht „Preise, Kosten und Löhne sehen“), `verkauf.nachkauf`, `finanzen.rueckblick`. Neue Meldungsart `nachtschicht` (von selbst aus).
- Rechenkerne `Erp\NightShift`, `Erp\HourlyRate`, `Erp\Rhythm`, `Erp\Review` mit Tests; Was-wäre-wenn als reine Funktion `LW16ERP_UI.liquiScenario`.
- Nicht in echtem WordPress geprüft (Unit-Tests, Browser mit Testdaten).
## [0.74.1] – 2026-11-01

Fehlerbehebungen aus neuen Testszenarien (157 zusätzliche Tests für die ERP-Regeln).

### Behoben
- **Dauerbuchungen am Monatsende:** Eine monatliche Dauerbuchung am 31. sprang bisher vom 31.01. auf den **03.03.** (Februar fiel aus) und lief danach am 3. weiter. Jetzt wird der Tag auf das Monatsende begrenzt und der Tag aus dem Startdatum gehalten: 31.01. → 28.02. → 31.03. Gilt für die Ausführung (auch „Jetzt buchen“), die Vorschau im Journal und die Liquiditätsvorschau. Bereits verschobene Termine (z. B. 03.03.) laufen ab der nächsten Ausführung wieder auf dem Tag des Startdatums.
- **Angebote:** Ein geleertes Feld für Rabatt (je Position oder gesamt) oder Versand wurde mit „Rabatt zwischen 0 und 100 %“ bzw. „Versandkosten dürfen nicht negativ sein“ abgelehnt. Leer heißt jetzt 0.
- **Lohn:** Zuschläge und Grenzen mit Tausenderpunkt („1.000“) wurden als 1 € gelesen. Jetzt 1.000 €, wie überall im ERP.
- **Nachkalkulation:** Lief eine Platte genau 10 % schneller als geplant, wurde die Planzeit wegen eines Rundungsfehlers nicht korrigiert (bei 10 % langsamer schon). Jetzt in beide Richtungen ab 10 %.
- **Tage zwischen zwei Daten:** Ein fehlendes Datum zählte als „heute“; jetzt 0 Tage.

## [0.74.0] – 2026-11-01

Letzte Lücken der neuen Seiten geschlossen.

### EÜR: Einnahmen vollständig
- Bisher zählten nur Shop-Bestellungen. Jetzt auch **bezahlte Aufträge ohne Shop-Bestellung** (Fachhandel, aus Angeboten – am Zahltag) und **Mahngebühren/Verzugszinsen** aus dem Journal (abzüglich Stornos). Die EÜR zeigt die drei Teile einzeln (ERP, wp-admin, PDF, CSV, Betriebsprüfungs-Export). **Dadurch kann die EÜR höher ausfallen als vorher** – das war vorher zu niedrig, wenn es manuelle Aufträge gab.

### Lohn: Urlaub und Krankheit
- In der Lohnabrechnung stehen die genehmigten Abwesenheiten des Monats als Vorschlag (Urlaubsentgelt, Entgeltfortzahlung, Sonderurlaub, Fortbildung: Arbeitstage × Stunden je Tag × Stundenlohn) und lassen sich mit einem Klick als Zuschläge übernehmen. Stunden je Arbeitstag einstellbar (Vorgabe 8, je Person über `lw16_stunden_pro_tag`).

### Offene Posten
- **Basiszinssatz automatisch** von der Deutschen Bundesbank (Zeitreihe BBIN1.M.DE.BBK.BBKBAS2.EUR.ME, § 247 BGB), wöchentlich und auf Knopfdruck; von Hand überschreibbar. Stand heute 1,52 %.
- **Mahnstopp** je Posten mit Grund und optionalem Enddatum (Ratenzahlung, offene Reklamation …): kein Vorschlag, kein Sammelversand, kein Einzelversand, steht im Überblick nicht mehr. Fällt mit der Zahlung weg.
- Links zur Kundenakte bzw. Shop-Bestellung.

### Kundenakte
- Neue Karte **Angebote, Mahnungen, Reklamationen** des Kontakts (je nach Recht).

### Bankabgleich
- Filter **„Ausgaben ohne Beleg“** und Knopf „Beleg erfassen“, wenn es keinen passenden Beleg gibt.

### Inventur und Reklamationen
- **Handscanner:** Code scannen → die passende Zeile ist sofort zum Zählen bereit; nach Enter geht es zurück in die Suche.
- Reklamation mit Shop-Bestellung: Knopf zur Bestellung, bei Gutschrift direkt zum Erstatten.

## [0.73.0] – 2026-11-01

Die neuen Seiten aus 0.72.0 sind jetzt vollständig ausgebaut.

### Bankabgleich: Vivid Business verbunden
- **Vivid-Anbindung** über die Vivid Business API (nur lesend): API-Schlüssel aus Vivid Business → API eintragen (Rechte „accounts:read“ und „transactions:read“), das ERP prüft ihn und speichert ihn **verschlüsselt** (libsodium). Danach kommen Konten, **Live-Kontostand** und Umsätze **stündlich von selbst**, dazu der Knopf „Vivid abrufen“.
- Richtig abgeglichen: Umsätze seitenweise, bei jedem Abruf die letzten 14 Tage erneut (vorgemerkte Umsätze ändern noch Betrag und Zustand), abgelehnte erledigen sich selbst, bei zu vielen Abrufen wird gewartet und wiederholt. Fehler (Schlüssel abgelaufen, IP nicht erlaubt, fehlendes Recht …) stehen verständlich auf der Seite; vor Ablauf des Schlüssels (höchstens 180 Tage) kommt eine Erinnerung.
- **Wichtig:** Vivid gibt bei Überweisungen weder Namen noch Verwendungszweck heraus und nur 90 Tage rückwirkend. Darum lässt sich zusätzlich der Umsatz-Export einlesen: Gleiche Umsätze (Betrag, ±3 Tage) werden **zusammengeführt** und um Name, IBAN und Verwendungszweck ergänzt – nicht doppelt angelegt.
- Mehrere Konten mit Saldo und Kontofilter; vorgemerkte Umsätze sind markiert.
- **Regeln** („Wenn Name/Zweck enthält … dann ohne Zuordnung mit Notiz …“, z. B. Finanzamt, Umbuchung, Gebühren) und **automatische Zuordnung** eindeutiger Treffer (Betrag + Nummer, kein zweiter Vorschlag nahe dran; vorgemerkte nie).

### Offene Posten
- **Shop-Bestellungen per Überweisung/Vorkasse** („In Wartestellung“/„Ausstehend“) sind jetzt eigene offene Posten mit Zahlungsfrist (Vorgabe 7 Tage) und lassen sich genauso erinnern und mahnen; Notiz an der Bestellung.
- **Mahngebühren** stehen in der Forderung (auch die aus früheren Stufen) und werden als Einnahme gebucht, sobald die Zahlung sie deckt – automatisch im Bankabgleich oder per Haken bei „Bezahlt“. Konto für DATEV einstellbar.
- **Verzugszinsen** nach § 288 BGB (Basiszins + 9 Punkte unter Unternehmern, + 5 bei Verbrauchern) und **40-€-Pauschale** bei Unternehmern in der letzten Mahnung – beides abschaltbar, Basiszinssatz einstellbar.
- **„Alle fälligen verschicken“**: alle fälligen Stufen auf einmal mit Vorgabetext und PDF.

### Steuer & DATEV
- **Vorsteuer je Beleg** erfassen (Satz wählen genügt, Betrag wird aus dem Brutto gerechnet; Mischsätze von Hand). Der Beleg selbst bleibt unverändert und festgeschrieben, die Angabe steht daneben mit Protokoll.
- Voranmeldung mit **Kz 66 und Zahllast** je Monat/Quartal, Hinweis auf Belege ohne Angabe, **CSV** der Zahlen. Manuelle Aufträge zählen mit 19 % aus dem Brutto.
- DATEV-Export mit **BU-Schlüssel** 9 (19 % Vorsteuer) bzw. 8 (7 %), wenn die Vorsteuer erfasst ist.

### Inventur
- **Kleinteile und Kartons/Verbrauchsmaterial** werden mitgezählt (abschaltbar) und beim Abschluss korrigiert – mit Begründung im Änderungsprotokoll wie bei „Korrigieren“.
- **Zählliste als PDF** nach Lagerplatz, auch als **Blindzählung** ohne Soll.
- **Bestandswert** enthält am Stichtag „heute“ auch Kleinteile, Kartons (Stückpreis aus dem Einkauf) und **Filament** (Restmenge × Preis je kg der Charge).

### Liquidität
- Startwert ist der **Live-Saldo aller Vivid-Konten**. Mit Regelbesteuerung kommt die **Umsatzsteuer-Zahllast** am 10. des Folgemonats als Ausgang dazu.

### Täglicher Überblick per Mail
- Einmal am Tag, nur wenn etwas zu tun ist: fällige Mahnstufen, Angebote kurz vor Ablauf, offene Urlaubsanträge, unbestätigte Bestellscheine, Reklamationen über 14 Tage, nicht zugeordnete Bankumsätze, Vivid-Schlüssel läuft ab oder Abruf fehlgeschlagen, Engpass in der Liquidität. An/Aus und Empfänger in den Einstellungen der Liquiditätsseite.

### Urlaub & Abwesenheit
- **Resturlaub-Übertrag** ins neue Jahr, zuerst verbraucht, verfällt nach einem einstellbaren Tag (Vorgabe 31.03.).
- **Mail an alle, die genehmigen dürfen**, sobald ein Antrag eingeht.

### Reklamationen
- Wahlweise **Mail an den Kunden**: Eingangsbestätigung mit Fallnummer und die Lösung (Ersatz, Erstattung mit Betrag, Reparatur, Ablehnung). Steht im Verlauf.

### Technisch
- Neue Tabellen `bank_accounts`, `beleg_steuer`; `bank_transactions`, `dunning_notices`, `stocktake_lines` erweitert (Datenbank-Version 49, noch nicht veröffentlicht).
- Hintergrundaufgaben `lw16_erp_bank_sync` (stündlich) und `lw16_erp_daily` (täglich).
- Tests für Vivid (Umwandlung, Abrufabschnitt, Fehlertexte), Zusammenführung, Regeln, automatische Zuordnung, Zinsen, Gebühren, Vorsteuer/Zahllast, BU-Schlüssel, Übertrag, Überblick, Kundenmails; alle Seiten im Browser mit Testdaten durchgeklickt. **Nicht gegen die echte Vivid-API und nicht in echtem WordPress geprüft** – Vivid hat keine Testumgebung.

## [0.72.0] – 2026-11-01

Neun neue Seiten im ERP. Neue Tabellen (Datenbank-Version 49) legt das Update selbst an.

### Zahlen → Bank & Posten: Bankabgleich
- **Kontoauszug einlesen:** CAMT.053/052/054 (XML) oder die CSV-Datei der Bank (Sparkasse, Volksbank, DKB, ING, … – Kopfzeile wird erkannt, Vorspann übersprungen, Windows-Zeichensatz umgewandelt). Derselbe Auszug zweimal schadet nicht: Jeder Umsatz hat einen Fingerabdruck. Vorgemerkte Umsätze zählen nicht.
- **Vorschläge je Umsatz** nach Betrag, Nummer im Verwendungszweck (Bestell-, Rechnungs-, Belegnummer) und Name. Zuordnen zu einem B2B-Auftrag markiert die Rechnung als bezahlt (mit Datum, im Protokoll), zu einer wartenden Shop-Bestellung verbucht die Zahlung in WooCommerce, zu einem Beleg verknüpft nur. „Ohne Zuordnung“ mit Notiz (Privatentnahme, Umbuchung). Zuordnung lösbar.
- Der Kontostand aus dem CAMT-Auszug ist Startwert der Liquiditätsvorschau.

### Zahlen → Bank & Posten: Offene Posten und Mahnungen
- Alle offenen Rechnungen mit Fälligkeit und Altersklassen (1–30, 31–60, über 60 Tage). Ohne Rechnungsdatum lässt es sich nachtragen.
- **Stufen:** Zahlungserinnerung → 1. Mahnung → letzte Mahnung, mit neuer Frist und Mahngebühr (wird genannt, nicht gebucht). Wann die nächste Stufe dran ist, steht in den Einstellungen. Versand per Mail mit PDF, Eintrag in der Kundenakte mit Wiedervorlage, Protokoll. „Bezahlt“ von Hand.

### Zahlen → Steuer: Steuer & DATEV
- **Kleinunternehmer:** Umsatz Vorjahr und laufendes Jahr gegen die Grenzen nach § 19 UStG (25.000 € / 100.000 €) mit Hochrechnung und klaren Warnungen.
- **Regelbesteuerung:** je Monat oder Quartal Bemessungsgrundlage und Umsatzsteuer 19 % und 7 % aus den Shop-Bestellungen (Kennzahlen 81 und 86). Die Vorsteuer steht nicht in den Belegen – das sagt die Seite.
- **DATEV-Export:** das Buchungsjournal als „DATEV Buchungsstapel“ (EXTF 700, SKR03, Windows-1252) mit Berater- und Mandantennummer. Einnahmen Bank an Erlöse, Ausgaben Aufwand an Bank, Stornos als Gegenbuchung. Bitte den ersten Export mit dem Steuerberater prüfen.

### Zahlen → Prognose: Liquidität
- Kontostand der nächsten 12 Wochen aus offenen Rechnungen (Fälligkeit), Dauerbuchungen, Löhnen (Schnitt der letzten drei Monate), offenen Einkäufen und wahlweise dem üblichen Shop-Umsatz. Mindestpuffer mit Warnung, jeder Posten nachvollziehbar.

### Verkauf → Angebote
- Angebot mit Positionen (Artikel oder frei, Farbe, Menge, Preis, Rabatt), Gesamtrabatt und Versand; Kontakt füllt Adresse und Rabatt der Kondition, Händler bekommen den Händlerpreis vorgeschlagen. PDF, Versand per Mail (Wiedervorlage in der Kundenakte), abgelehnt, Kopie.
- **„Angenommen → Auftrag“** legt einen bestätigten Auftrag an (Zahlungsziel aus der Kondition, Lagerabgang), Nummernkreis AN-JJJJ-0001.

### Verkauf → Kunden: Reklamationen
- Fall zur Shop-Bestellung (Kunde und Positionen werden nachgeschlagen) oder frei, mit Grund. Ware zurück ins Lager (Retoure) oder Ausschuss, Lösung (Ersatz – wahlweise mit Lagerabgang –, Gutschrift mit Betrag, Reparatur, abgelehnt), Verlauf, erledigt. Der Auftrag bekommt die Kennzeichen Reklamation/Retoure. Auswertung der Gründe und der häufigsten Artikel.

### Lager → Bestand: Inventur und Bestandswert
- **Inventur:** Soll zum Stichtag, Zählliste am Handy (Suche nach SKU, Barcode, Platz; „= Soll“ per Tipp), Artikel nachtragen. Abschließen (eigenes Recht) bucht die Differenz zum Bestand **zum Zeitpunkt des Zählens** als Korrektur – Verkäufe während der Inventur gehen nicht verloren. Protokoll als CSV.
- **Bestandswert zum Stichtag** aus dem Bewegungskonto (Lager, beim Händler, unterwegs) mal Herstellkosten, als CSV. Nur mit „Preise, Kosten und Löhne sehen“.

### Lager → Einkauf: Bestellungen an Lieferanten
- Offene Einkäufe je Lieferant zu einem Bestellschein bündeln (BE-JJJJ-0001), als PDF per Mail schicken (Adresse wird gemerkt), Bestätigung mit Liefertermin festhalten – die Einkäufe bekommen ihn als erwartete Lieferung. Lieferstand (teilweise/geliefert) aus den Wareneingängen.

### Profil → Urlaub & Abwesenheit
- Urlaub beantragen, Krankheit melden (gilt sofort), Resturlaub, Monatskalender mit Feiertagen des Bundeslandes. Wer genehmigen darf (eigenes Recht), sieht offene Anträge, Urlaubskonten und Krankheitstage aller und setzt den Anspruch je Person. Andere sehen bei Kolleginnen und Kollegen nur „abwesend“, nie den Grund.

### Technisch
- Neue Rechte: `verkauf.angebote`, `verkauf.reklamationen`, `lager.inventur`, `lager.inventur.abschliessen`, `lager.bestellungen`, `finanzen.bank`, `finanzen.mahnwesen`, `finanzen.steuer`, `finanzen.liquiditaet`, `verwaltung.abwesenheit`, `verwaltung.abwesenheit.genehmigen`. Bitte unter Benutzer & Rechte vergeben.
- Neue Tabellen: `bank_imports`, `bank_transactions`, `dunning_notices`, `quotes`, `quote_items`, `rma_cases`, `stocktakes`, `stocktake_lines`, `supplier_orders`, `supplier_order_items`, `absences`.
- Gemeinsame Helfer `Erp\Kit` (PHP) und `kit.js`/`kit.css`. Im Lagerprotokoll heißen die Herkünfte „Inventur“ und „Reklamation“.
- Tests für alle Rechenregeln (Einlesen, Vorschläge, DATEV-Zeilen, Mahnstufen, Feiertage, Arbeitstage, Inventur, Liquidität …); alle Seiten im Browser mit Testdaten durchgeklickt. **Nicht in echtem WordPress geprüft** – insbesondere Bankimport mit echten Dateien deiner Bank und den DATEV-Import bitte einmal ausprobieren.

## [0.71.0] – 2026-11-01

### Lager: Protokoll aller Lagerbewegungen
- Der Reiter „Journal“ im Lager heißt jetzt **Protokoll** und zeigt **alle** Bewegungen, nicht mehr nur die letzten 200 – seitenweise, neueste zuerst.
- **Filter:** Suche nach Bewegungsnummer, Bestell-/Auftrags-/Druckjobnummer (z. B. `#1234`), SKU, Artikelname, Notiz oder Stornogrund; dazu Artikel, Farbe, Art, Richtung (Zu-/Abgang), Ort, Lagerplatz, Herkunft, Person, Status (gültig, storniert, Gegenbuchung) und Zeitraum von/bis. Die Auswahllisten zeigen nur Werte, die im Protokoll vorkommen.
- Über der Liste stehen Anzahl, Summe der Zugänge, der Abgänge und der Saldo – passend zu den gesetzten Filtern.
- Jede Zeile zeigt jetzt Nummer und Person. Ein Klick auf den Artikel filtert auf diesen Artikel in dieser Farbe; im Bestand führt der neue Knopf **Verlauf** direkt ins gefilterte Protokoll.
- **CSV-Export** mit denselben Filtern (bis 10.000 Zeilen). Neue Route `GET /erp/lager/journal/csv`; `GET /erp/lager/journal` nimmt die Filter und `page`/`per_page` an (`limit` gilt weiter).
- Rechte unverändert: Ansehen mit „Lager · Bestand“, Stornieren wie bisher nur die Betriebsleitung. Storniert-Markierung stimmt jetzt auch über Seitengrenzen hinweg.
- Nicht in echtem WordPress geprüft (Unit-Tests für Filter und Abfrage, Syntaxprüfung).

## [0.70.1] – 2026-10-30

### Tests wieder grün
- Die Aufgaben-Sammlung im Live-Bildschirm prüft die Rechte wieder mit sichtbarem `Access::can( '…' )` im Quelltext (der bestehende Test `ErpTasksTest` sucht genau das). Verhalten unverändert: Der Wandbildschirm überspringt die Rechteprüfung, Personen nicht.

## [0.70.0] – 2026-10-30

### Live-Bildschirm im Stil der Website
- **Look der Website Lindenweg16:** warmer Hintergrund mit weichen Farbflecken, weiße Karten mit großer Rundung und sanftem Schatten, Kopfzeile als Glas-Pille. Farben, Schriften und Rundungen stammen aus dem Theme (Bricolage Grotesque für Zahlen und Überschriften, Inter für Text, DM Mono für die kleinen Beschriftungen).
- Kennzahlen als Kacheln mit Ziel-Chip in Grün, Gelb oder Rot; Balken in Gold, die laufende Stunde in Kupfer.
- **Schriften im Plugin:** Die Schriftdateien liegen unter `assets/vendor/lindenweg16-fonts/` (SIL Open Font License, Lizenztexte dabei), der Bildschirm lädt nichts aus dem Internet.
- Nur Darstellung, keine neuen Daten oder Rechte.

### Live-Bildschirm: Aufgaben aus „Heute“
- **Neue Karte „Aufgaben“** unter der Produktion: die offenen Aufgaben aus dem ERP nach Wichtigkeit (Platten melden und rüsten, Montage, Versand, Nachbestellung, Wartung, überfällige Lieferungen und Rechnungen, Wiedervorlagen). Eilige sind orange markiert. Es werden so viele Zeilen gezeigt, wie in die Karte passen; der Rest steht als „+ N weitere“. Ohne offene Aufgabe steht „Alles erledigt“.
- Der Wandbildschirm sieht alle Aufgaben, **ohne persönliche Mails**. Angemeldete Personen sehen im Live-Bildschirm nur die Aufgaben, die ihre Rechte hergeben. Zwischenspeicher 60 Sekunden.
- Nicht in echtem WordPress geprüft (nur Darstellung mit Testdaten und Syntaxprüfung).

## [0.69.0] – 2026-10-30

### Einkauf: Link zum Lieferanten
- In der Spalte „Bestellen“ steht bei Kleinteilen und Kartons jetzt der Knopf **Zum Lieferanten ↗**, wenn ein Bestell-Link hinterlegt ist. Er öffnet die Artikelseite in einem neuen Tab.
- Den Link pflegst du im Lager beim Bearbeiten (Kleinteil und Karton). Neu: Kartons haben jetzt auch ein Feld „Bestell-Link“.

## [0.68.0] – 2026-10-30

### Lager: Kleinteile und Kartons anlegen und bearbeiten
- Im Lager unter „Kleinteile & Kartons“ gibt es **Kleinteil anlegen**, **Karton anlegen** und je Zeile **Bearbeiten** (Code, Bezeichnung, Kategorie, Lieferant, Gebinde und Preis, Bestell-Link, Lieferzeit, Standardplatz …). Der Bestand wird nur beim Anlegen gesetzt; danach ändert ihn nur „Korrigieren“ mit Begründung.
- Rechte wie auf den klassischen Seiten: Kleinteile wie „Artikel & Revisionen“, Kartons wie „Material“. Neue Route `POST /erp/lager/teil/speichern`.
- Leere Felder beim Bearbeiten lassen den gespeicherten Wert stehen.

## [0.67.0] – 2026-10-30

### Live-Bildschirm füllt den Schirm
- **Passt sich der Bildschirmgröße an:** Schrift und Abstände skalieren mit Breite und Höhe, die Diagramme (Umsatz nach Stunde, Seitenaufrufe) wachsen in die freie Höhe der Karte, Drucker erscheinen als große Kacheln mit Fortschritt und Restzeit. Weniger leere Fläche auf Tablet und Fernseher.
- Im Vollbild liegt die Ansicht über der Seite und scrollt nicht; unter 1200 px Breite stapeln sich die Spalten.
- Ohne Bestellung heute steht ein Hinweis statt einer Lücke.

## [0.66.0] – 2026-10-30

### Live-Bildschirm kompakter
- **Mehr Zahlen ohne Scrollen:** Die 8 Kennzahlen stehen in einer Leiste oben, darunter Verkauf, Website und Produktion in drei Spalten, die Kampagnen als schmale Tabelle unten. Im Vollbild passt alles auf eine Bildschirmhöhe.
- Kleinere Schrift und Abstände, flachere Diagramme, Drucker als einzeilige Zeilen, Kampagnen mit Kanal und Bestellungen als eigene Spalten (höchstens 4 Zeilen).
- Nur Darstellung, keine neuen Daten oder Rechte. Nicht im Browser geprüft – bitte einmal im Vollbild ansehen.

## [0.65.0] – 2026-10-29

### wp-admin nur für den Webmaster
- **Neue Einstellung „wp-admin sperren“** (ERP → Plan und Board → Einstellungen → WordPress-Admin, nur vom Webmaster zu ändern). Eingeschaltet kommt nur noch hinein, wer die Website verwaltet (`manage_options`). Alle anderen werden ins ERP geleitet (ohne ERP-Rechte auf die Startseite); Formular-Aufrufe ohne Berechtigung werden mit 403 abgewiesen. Die Adminleiste verschwindet für sie, nach der Anmeldung geht es direkt ins ERP.
- **Offen bleiben:** `admin-post.php`, `admin-ajax.php` und `async-upload.php` (ERP und Shop nutzen sie), das eigene Profil (Passwort ändern) und die zwei eingebetteten Seiten im ERP (Shop-Produkte, WooCommerce-Bestellung) – nur im Rahmen und nur mit dem jeweiligen ERP-Recht.
- **Standard: aus.** Der Webmaster ist von der Sperre nie betroffen. Die WordPress-Rolle „Shop-Manager“ bleibt für Shop-Bestellungen nötig, sie öffnet aber nicht mehr das wp-admin.
- Nicht in echtem WordPress geprüft. Vor dem Einschalten mit einem Mitarbeiterkonto testen: Anmelden → ERP, Bestellung öffnen, Shop-Produkte öffnen.

## [0.64.0] – 2026-10-29

### Shop-Bestellungen im ERP bearbeiten und erstatten
- **Neue Bestellansicht** (Verkauf → Shop-Bestellungen → „Ansehen“): Adressen, Positionen mit Stück und Brutto, Summe, Steuer, bisherige Erstattungen und Notizen. Weiter möglich: „In WooCommerce öffnen“.
- **Erstatten im ERP:** ganze oder teilweise Erstattung nach Stückzahl je Position, Versand und/oder freiem Bruttobetrag, mit Grund. Wahlweise Geld über den Zahlungsanbieter zurückzahlen und Ware ins Lager zurückbuchen. Es läuft über `wc_create_refund`, also mit denselben Folgen wie in WooCommerce (Rechnung, Lager, Gateway). Der Betrag wird auf dem Server neu gerechnet, nie mehr als noch erstattbar, Sperre gegen Doppelklick.
- **Status ändern und Notizen** (intern oder per E-Mail an den Kunden). „Erstattet“ lässt sich nicht von Hand setzen.
- **Zwei neue Rechte:** `verkauf.shop_orders.status` und `verkauf.shop_orders.erstatten` (Voraussetzung: `verkauf.shop_orders`). Das Erstatten steht in keiner Vorlage, es wird einzeln vergeben. Wie die Liste braucht die Person weiterhin die WordPress-Rolle „Shop-Manager“.
- Jede Änderung steht im Audit-Log und als Notiz an der Bestellung.
- Nicht in echtem WordPress und nicht mit einem echten Zahlungsanbieter geprüft – bitte zuerst mit einer Testbestellung erstatten (Zahlungsanbieter-Haken aus), dann mit einem Cent-Betrag über den echten Anbieter.

## [0.63.0] – 2026-10-28

### 16 neue Push-Benachrichtigungen, jede Person wählt selbst
Im ERP unter Profilmenü → **Benachrichtigungen** stehen jetzt 18 Meldungsarten, nach Bereich gruppiert. Jede Person sieht nur die Arten, für die sie das Recht hat, und schaltet sie für sich ein oder aus; die Wahl gilt für alle ihre Geräte. Die neuen Arten sind zunächst **aus** – „Neue Shop-Bestellung“ und „Fast/ganz ausverkauft“ bleiben wie bisher an.

| Bereich | Meldung | Recht |
|---|---|---|
| Verkauf | Zahlung zu einer wartenden Bestellung eingegangen (Vorkasse) | Shop-Bestellungen |
| Verkauf | Bestellung storniert | Shop-Bestellungen |
| Verkauf | Erstattung gebucht | Shop-Bestellungen |
| Verkauf | Neue Produktbewertung (mit Sternen, auch „wartet auf Freigabe“) | Shop-Produkte |
| Verkauf | Kunde trägt sich in die Warteliste ein | Shop-Produkte |
| Verkauf | Wiedervorlage bei einem Kontakt fällig – nachfassen (morgens) | Kontakte / B2B |
| Verkauf | Etikettendruck fehlgeschlagen | Versand |
| Fertigung | Bambu-Druck fertig – Platte abräumen | Bambu-Lab-Drucker |
| Fertigung | Bambu-Druck fehlgeschlagen oder Ausgang unklar | Bambu-Lab-Drucker |
| Fertigung | Slicen einer Platte fehlgeschlagen | Workflow |
| Fertigung | Drucker-Wartung neu fällig (morgens) | 3D-Drucker & Wartung |
| Lager | Ausverkaufter Artikel wieder auf Lager | Lager |
| Lager | Neu nachzubestellen (morgens) | Einkauf |
| Finanzen | E-Rechnung eingegangen | Buchhaltung |
| Verwaltung | Neue Support-Anfrage | Support |
| Verwaltung | Mir wurde eine Mail zugewiesen (nur an die Person selbst) | Mailbox |

- Wer eine Stornierung, Erstattung, Bewertung oder Mail-Zuweisung selbst auslöst, bekommt dazu keine Meldung.
- Wartung, Nachbestellen und Wiedervorlagen prüft das ERP einmal am Morgen (ab 8 Uhr Ortszeit, im stündlichen Lauf) und meldet nur, was seit dem Vortag **neu** fällig ist.
- Die neuen Auslöser laufen abgesichert: Ein Fehler beim Benachrichtigen bricht Kasse, Drucker-Bridge oder Postfach nicht ab, er landet nur im PHP-Fehlerprotokoll.
- Neue Hooks für eigene Erweiterungen: `lw16_waitlist_signup` (Produkt, Artikel) und `lw16_support_ticket_created` (Ticket, Betreff).
## [0.62.0] – 2026-10-28

### Loyalty
- **Pre-Sale für höhere Stufen.** Neuer Reiter Loyalty → Pre-Sale: Einzelne Produkte, ganze Kategorien oder Merkmale (Attribute wie „Farbe: Rot“, Schlagwörter) sind ab einem Starttag nur für Kunden ab einer wählbaren Stufe kaufbar, ab „für alle ab“ für jeden. Gesperrt wird auch im Warenkorb und an der Kasse; auf der Produktseite steht ein Hinweis mit dem Datum. Bei Varianten sperrt „Farbe: Rot“ nur die roten. Shop-Verwalter sind nie gesperrt.
- **Konto: wechselnde Leiste.** Die Leiste wechselt alle paar Sekunden zwischen „Punkte bis zum nächsten Euro Rabatt“ und „Umsatz bis zur nächsten Stufe“ (hält an bei Mauszeiger/Fokus, ohne Bewegung bei reduzierter Animation).
- **Mindestbestellwert zum Einlösen.** Neue Regel unter Loyalty → Regeln → Grundwerte: Punkte und Guthaben lassen sich erst ab diesem Warenwert (ohne Steuer und Versand) einlösen, 0 = kein Mindestwert. In der Block-Kasse steht dann ein Hinweis statt der Einlösefelder.
- **Regeln speichern:** Der Fehler „Cannot read properties of undefined (reading 'push')“ beim Öffnen von Loyalty → Regeln ist behoben.

## [0.61.1] – 2026-10-28

### Kasse: Kassenprodukte ohne offenen Tag pflegen
- **Neuer Block „Kassenprodukte“** auf der Kassenseite, wenn kein Tag offen ist: Produkte anlegen (mit Foto), ändern und ausblenden, ohne vorher einen Kassatag zu starten.
- Nicht in echtem WordPress geprüft.

## [0.61.0] – 2026-10-28

### Kasse: Bon mit Mehrfachtipp, Vollbild fürs Tablet, nur Kassenprodukte
- **Kacheln mehrfach antippen:** Jeder Tipp legt ein Stück auf den Bon (Zähler an der Kachel). Im Bon lassen sich Menge (− / +), Einzelpreis und Zeile ändern; **Kassieren** bucht alles auf einmal (`POSModule::book_bon()`, vorab geprüft, jede Zeile mit eigener Lagerbuchung). Der freie Betrag kommt als Zeile auf den Bon. Das alte Formular „Neuer Verkauf“ entfällt.
- **Vollbild:** Der Knopf „⛶ Vollbild“ blendet Kopf und Menü aus und nutzt, wo der Browser es kann, echtes Vollbild; Kacheln und Bon werden deutlich größer (Esc oder „Vollbild beenden“). Auf dem iPad ohne Vollbild-Schnittstelle gilt die große Ansicht trotzdem.
- **Die Kasse zeigt nur noch Kassenprodukte.** Bisher standen dort auch ERP-Artikel mit Shop-Verknüpfung und Altprodukte der abgelösten Lagerverwaltung (oft aus WooCommerce übernommen). Frühere Verkäufe und Bestände bleiben unberührt.
- Nicht in echtem WordPress geprüft; bitte am Tablet ausprobieren.

## [0.60.0] – 2026-10-28

### Kasse: Produkte nur für die Kasse, schnell angelegt
- **„+ Neues Produkt“ auf der Kassenseite:** Foto direkt mit der Handykamera aufnehmen, Name, Preis und optional Anfangsbestand eintragen – danach ist die Kachel da und schon gewählt. Das Foto wird im Browser auf 800 px verkleinert und als WordPress-Mediendatei gespeichert (nur JPEG, PNG, WebP, höchstens 3 MB, geprüft am Inhalt).
- **Ein normaler Artikel mit Kennzeichen `pos_only`:** Artikelnummer automatisch (`K-0001` …), Beschaffungsweg Zukauf, verkäuflich, aktiv. Bestand, Lagerabgang und Storno laufen wie bei jedem Artikel; der Anfangsbestand wird als Korrekturbuchung gebucht. Keine Shop-Verknüpfung, und das Produkt erscheint nicht in der manuellen Auftragserfassung und im Konfigurator. In Lager, Lagerplätzen und Bedarf bleibt es sichtbar, damit sich Bestand nachbuchen lässt.
- **Ändern an der Kachel:** Kassenprodukte tragen einen Stift (✎) – Name, Preis, neues Foto (das alte wird gelöscht) und „Ausblenden“ (Status ausgelaufen: weg aus den Kacheln, Bestand und Bücher bleiben). Normale Artikel lassen sich so nicht ändern; Bestandskorrekturen laufen im Lager.
- **Datenbank:** Tabelle `articles` bekommt `pos_only` und `image_id` (DB_VERSION 48; das Upgrade läuft beim nächsten Seitenaufruf).
- Nicht in echtem WordPress geprüft; vor allem Kamera am Handy und Foto-Upload bitte einmal von Hand durchspielen.

### Kasse: ins ERP umgezogen, raus aus dem wp-admin
- **Die Marktkasse ist eine eigene ERP-Seite** (Verkauf → Kasse): Kassatag starten, Kacheln antippen, freier Betrag, Storno, Tagesabschluss und die Liste der abgeschlossenen Tage mit Details. Die Seite ist für Handy und Rechner dieselbe; die getrennte „Mobile Kasse“ entfällt.
- **Entfernt:** die wp-admin-Seite „Kasse“ samt Menüeintrag, die `admin-post`-Handler (`lw16_pos_*`) und die alte Produktsuche per Ajax. Fachlogik und Daten bleiben unverändert (`POSModule::start_tag/book_sale/storno_position/close_tag`): gleiche Lagerweiche, gleicher Beleg und Kassenbucheintrag beim Abschluss.
- **Neu abgesichert:** Der Tagesabschluss ist gegen Doppelklick und zwei Geräte zugleich gesperrt (vorher konnte er zweimal gebucht werden); Startdatum und Markt werden geprüft.

## [0.59.1] – 2026-10-28

### Warenkorb-Erinnerungen
- **Keine Erinnerung mehr nach dem Kauf in der Block-Kasse.** Der Warenkorb wurde dort nie als „umgewandelt“ markiert; wer bestellt hatte, bekam trotzdem die Mails. Zusätzlich prüft der Versand jetzt vor jeder Mail, ob seit dem Warenkorb eine Bestellung mit derselben E-Mail vorliegt.
- **Keine Dauerschleife mehr:** Jeder Seitenaufruf setzte den Erinnerungs-Timer zurück, sodass die Mails immer wieder neu rausgingen. Ein unveränderter, schon erinnerter Warenkorb bleibt jetzt, wie er ist.

## [0.59.0] – 2026-10-28

### Live-Ansicht: Nutzer für den Bildschirm, der nicht abläuft
- **Neue Rolle „Lindenweg16 Live-Anzeige“.** Ein Konto mit nur dieser Rolle sieht ausschließlich die Live-Seite (alle Blöcke), landet nach der Anmeldung direkt in der Vollbild-Ansicht und bleibt **ein Jahr** angemeldet statt zwei bzw. vierzehn Tage. Das Konto legst du in WordPress unter Benutzer an; Haken bei „Angemeldet bleiben“ beim ersten Login.
- **Abgelaufenes Seiten-Token wird automatisch erneuert.** Das Token, mit dem die Oberfläche den Server fragt, gilt nur 12–24 Stunden – auch bei gültiger Anmeldung. Bisher blieb ein dauernd offener Bildschirm dann auf „Die Sitzung ist abgelaufen“ stehen; jetzt holt die Seite ein neues und wiederholt die Anfrage einmal. Das gilt für das ganze ERP.
- Nicht in echtem WordPress geprüft.

## [0.58.0] – 2026-10-28

### Workflow: ein Weg vom Bedarf bis ins Lager
- **Automatisch slicen direkt im Workflow.** Beim Freigeben eines Plans gibt es den Haken „Automatisch slicen und an den Drucker“; auf der Seite einer freigegebenen Platte den Knopf dazu. Bisher lag das Slicen in einem anderen Menü (Bambu-Lab-Drucker → Platten anordnen).
- **Die Plattenseite zeigt, was im Hintergrund passiert:** wird geslict, Slicen fehlgeschlagen (mit Grund und „Erneut slicen“), in der Warteschlange (mit Hinweis auf „Platte ist frei“), wird übertragen, druckt, Druck fehlgeschlagen (mit „Erneut in die Warteschlange“), unklar. Die Karten im Workflow tragen den Stand als Hinweis.
- **Melden mit Rolle:** Die Rolle lässt sich wählen oder per Spulen-Etikett scannen; vorgeschlagen bleibt die älteste mit genug Rest. Eine gescannte Spule gilt danach als in Benutzung. Der Server konnte das schon, die Oberfläche bot es nie an.
- **Einlagern auf einen Lagerplatz:** Beim Melden ist der Standardplatz des Artikels vorbelegt und änderbar; der Lagerzugang wird auf diesen Platz gebucht. Bisher landete Fertigware „ohne Platz“.
- **Notizfeld** beim Melden; die Notiz steht an der Platte und im Druckjournal.

### Entfernt: Druckwege, die nicht oder falsch buchten
- **Bambu-Lab-Drucker → „Platten anordnen“** (ERP-Reiter und wp-admin-Seite): Dort gedruckte Platten buchten nichts ins Lager und zählten nicht als gedeckter Bedarf. Platten entstehen nur noch im Workflow.
- **wp-admin → Bedarf → „Direkt drucken“**: buchte bei Druckende automatisch alle Teile als gut, ohne Ausschuss. Bereits eingereihte Aufträge aus diesem Weg drucken weiter, buchen aber nicht mehr automatisch – bitte über das Druckjournal nachtragen.
- **Automatische Ist-Druckzeit alter Druckaufträge** beim Druckende (kein Aufrufer mehr).
- Der Reiter „Aufträge“ bleibt für Einzeldrucke (Muster, Ersatz, privat) – ausdrücklich ohne Buchung.
- Nicht in echtem WordPress geprüft.

## [0.57.1] – 2026-10-28

- **Keine Teile mehr auf der Kalibrierlinie der Bambu X1/P1.** Vor jedem Druck zieht der Drucker am vorderen Bettrand die Düsen-Ladelinie (X 18–240, Y 1–11) und – bei der X1-Serie – Kalibrierlinien (bis Y 14); vorn links liegt außerdem die offizielle Sperrecke (0–18 × 0–28 mm). Plattenanordnung und Slicer legten das erste Teil bisher genau dorthin, vorn links. Jetzt bleiben die vorderen 15 mm und die Sperrecke frei:
  - in der Plattenanordnung im ERP (Vorschau und Plattendatei),
  - beim automatischen Slicen: Das Druckerprofil, das der Slicing-Worker abholt, bekommt die Sperrfläche (`bed_exclude_area`), denn OrcaSlicer ordnet dort selbst an und kannte bisher nur die Ecke. Der Worker muss dafür nicht aktualisiert werden.
- Gilt für X1C, X1, X1E, P1S und P1P (erkannt am Druckermodell oder am Profil). Tiefe des Streifens per Filter `lw16_bed_front_strip_mm` änderbar.
- Werte aus dem Start-G-Code des offiziellen Bambu-Studio-Profils „Bambu Lab X1 Carbon 0.4 nozzle“ (P1S: dieselbe Ladelinie). Nicht am echten Drucker geprüft.
- **Slicing lässt keine Teile mehr weg.** Beispiel Brillenhalter (liegendes T, 155 × 200 mm): Die Plattenanordnung legte zwei ineinandergeschoben auf eine Platte, gedruckt wurde aber nur einer. Der Slicing-Worker ließ OrcaSlicer neu anordnen (`--arrange 1`), und OrcaSlicer rechnet mit der konvexen Hülle – zwei volle 155 × 200-Flächen passen nicht nebeneinander, das zweite Teil landete neben dem Bett und wurde nicht geslict, obwohl die Platte 2 Teile erwartete. Jetzt bleibt die Anordnung aus WordPress (`--arrange 0`), und der Worker prüft vor dem Slicen, dass sich keine Teile überschneiden und alle auf dem Bett außerhalb der Sperrfläche liegen; sonst scheitert der Auftrag mit einer Meldung, welches Teil das Problem ist. **Der Slicing-Worker muss dafür aktualisiert werden.** Eine eigene `SLICER_ARGS_TEMPLATE` mit `--arrange 1` in `.env.slicing` bitte anpassen. Platten, die vor diesem Update angeordnet wurden, liegen womöglich noch auf der Kalibrierlinie – der Worker lehnt sie dann ab; neu anordnen.

## [0.57.0] – 2026-10-28

### Punkte und Guthaben in der Block-Kasse einlösen
- **Einlösen in Block-Warenkorb und -Kasse:** Unter der Summe wählen angemeldete Kunden „Guthaben einsetzen“ und wie viele Punkte sie einlösen (mit „Alle“ und Euro-Vorschau). Der Wunsch geht über die Store-API, der Rabatt erscheint sofort als „Guthaben/Punkte eingelöst“. Bisher gab es das Einlösen nur in der klassischen Kasse – in der Block-Kasse des Themes fehlte es.
- **Abbuchen nach Block-Bestellungen:** Punkte und Guthaben werden jetzt auch nach einer Bestellung über die Block-Kasse abgezogen, genau einmal je Bestellung.

### Behoben
- **Zu viel abgebucht bei gedeckeltem Rabatt:** War Guthaben plus Punkte mehr wert als der Warenkorb, wurde der Rabatt zwar auf die Summe begrenzt, abgebucht aber alles. Jetzt nur, was der Rabatt wirklich ausmacht – zuerst Guthaben, dann Punkte.
- Der Rabatt richtet sich nach dem aktuellen Kontostand, nicht nach dem beim Anwenden gemerkten (z. B. nach Verfall oder einer Bestellung in einem anderen Tab).
- **Konto-Übersicht ohne Gestaltung, solange das Theme alt ist:** Plugin und Theme werden getrennt aktualisiert. Lief schon das neue Plugin mit einem älteren Theme, stand die Übersicht als nackter Text da. Alles, was das Plugin selbst ausgibt (Übersicht, Prämienkarte, Stufen, Punkte auf Produktseite, in Warenkorb und Kasse, Einlösen, Bewertungsfotos, Geburtstagsfeld), gestaltet jetzt das Plugin (`assets/css/frontend.css`) – mit den Farben des Lindenweg16-Themes, mit jedem anderen Theme mit den CI-Farben. Mit aktuellem Theme sieht alles aus wie bisher.

## [0.56.0] – 2026-10-28

### Prämienprogramm: Stufen, Verfall, Profil, Jahrestag, Punkte im Warenkorb
- **Stufen** (Verkauf → Loyalty → Regeln → Stufen): Wer in den letzten 12 Monaten mehr bestellt hat, sammelt schneller. Vorschlag aus der Werkstatt: Rohling (ab 0 €, 1×), Gehobelt (ab 100 €, 1,1×), Geölt (ab 250 €, 1,25×), Meisterstück (ab 500 €, 1,5×). Namen, Schwellen und Faktoren sind einstellbar (2 bis 6 Stufen). Gezählt werden abgeschlossene Bestellungen abzüglich Erstattungen; die Stufe gilt nach dem Umsatz vor der jeweiligen Bestellung und wirkt zusammen mit Aktionen. Kunden sehen ihre Stufe als Leiste in der Konto-Übersicht samt Betrag bis zur nächsten. Standard: aus.
- **Verfall** (einstellbar, Standard: nie): Punkte verfallen nach X Monaten ohne Aktivität; jede Gutschrift, Bestellung und jedes Einlösen setzt die Frist neu. Beim Einschalten beginnt die Frist für alle am selben Tag. Erinnerungs-Mail X Tage vorher (Vorlage „Erinnerung: Prämienpunkte verfallen bald“). Die Übersicht zeigt „Gültig bis …“.
- **Vollständiges Profil:** einmaliger Bonus, sobald Name, Rechnungsadresse und Telefon eingetragen sind; die Übersicht nennt, was noch fehlt.
- **Jahrestag der ersten Bestellung:** jedes Jahr Punkte und Mail. Für Kunden mit älteren Bestellungen wird der Tag im täglichen Lauf nachgetragen (500 je Tag).
- **Punkte im Warenkorb und an der Kasse:** „Mit dieser Bestellung sammelst du X Prämienpunkte“ unter der Summe, mit Aktion und Stufe; Gäste sehen, was sie mit Konto sammeln würden. Block-Warenkorb und -Kasse über die Store-API (rechnet bei jeder Änderung neu), klassische Kasse als Zeile in der Summentabelle. Die Produktseite rechnet die Stufe mit ein.
- ERP-Kundenansicht zeigt Stufe und Verfallsdatum.

## [0.55.0] – 2026-10-28

### Prämienprogramm: Regeln, Auslöser, Aktionen
- **Regeln im ERP** (Verkauf → Loyalty → Regeln): Punkte je Euro, Einlösewert, Wartezeit und Bonuspunkte je Auslöser an einer Stelle, mit Erklärung und Vorschlagswert. Ändern braucht das neue Recht „Loyalty-Regeln einstellen“ (`verkauf.loyalty.regeln`), jede Änderung steht im Protokoll.
- **Neue Auslöser** (0 = aus, neu angelegte stehen auf aus): Kundenkonto anlegen, Newsletter bestätigen (auch wenn die Anmeldung vor dem Konto kam), erste Bestellung, Geburtstag (freiwilliges Feld in den Kontodetails, Glückwunsch-Mail, zählt erst 30 Tage nach dem Eintragen), Foto in der Bewertung, Punkte für den Werber zusätzlich zum Guthaben, Willkommenspunkte für Geworbene.
- **Aktionen** (Verkauf → Loyalty → Aktionen): von–bis, 1,5- bis 10-fache Punkte, optional nur für Kategorien. Es zählt der Bestelltag; überschneiden sich Aktionen, gilt je Artikel die stärkste. Kunden sehen laufende Aktionen in der Konto-Übersicht und auf der Produktseite.
- **Fotos in Bewertungen:** Angemeldete Kunden hängen bis zu 3 Fotos an (JPG, PNG, WebP, je 8 MB; Anzahl einstellbar, 0 = aus). Geprüft wird vor dem Speichern (Typ am Dateiinhalt, Größe, Anzahl); die Fotos stehen unter der Bewertung und werden mit ihr gelöscht.
- **Produktseite:** „X Prämienpunkte sammeln“ unter dem Preis, während einer Aktion hervorgehoben.
- Konto-Übersicht: „So sammelst du“ folgt den Einstellungen; Erledigtes fällt weg, Offenes (Newsletter, Geburtstag) ist verlinkt.

### Behoben
- **Bewertungspunkte gab es auch für nicht freigeschaltete Bewertungen** (und für Spam). Jetzt erst, wenn die Bewertung sichtbar ist; einstellbar nur für Käufer des Produkts (Standard: an).
- **Empfehlungen wurden beim Fertigmelden nicht erkannt:** Der Empfehlungscode wurde erst beim Abschluss der Bestellung aus dem Cookie gelesen – das ist dann meist das Cookie des Mitarbeiters im Backend. Der Code wird jetzt beim Bestellen an die Bestellung geschrieben (klassische und Block-Kasse).
- **Punkte stornierter Bestellungen blieben stehen,** wenn es zur Bestellung keine Empfehlung gab. Jetzt werden alle Gutschriften der Bestellung zurückgenommen.

## [0.54.0] – 2026-10-28

### Mein Konto: Übersicht mit Prämienpunkten
- **Neue Übersicht statt WooCommerce-Textseite.** Oben eine Prämienkarte: verfügbare Punkte, ihr Gegenwert in Euro, Fortschritt bis zum nächsten vollen Euro, noch nicht freigegebene Punkte mit Datum, wie man sammelt (Punkte je Euro, Bewertungsbonus, Empfehlungen) und der Empfehlungslink zum Kopieren. Darunter Kennzahlen (Bestellungen, in Arbeit, Guthaben, Wunschliste), die letzte Bestellung mit Status und die Adressen. Aussehen liefert das Theme (1.5.0).
- Wunschliste: Knöpfe in einer eigenen Zeile, „Entfernen“ als zweitrangiger Knopf.

### ERP: Darstellungsfehler
- **Board und Chips nach dem Lager zu groß:** Die Lager-Seite hängt ihre Klasse an den Inhaltsbereich, beim Seitenwechsel blieb sie hängen – danach waren überall Chips und Knöpfe 44 px hoch und Board-Karten ragten aus der Spalte. Der Inhaltsbereich wird jetzt bei jedem Wechsel zurückgesetzt.
- Board: lange Chips („Nachtplatte – am besten kurz vor Feierabend starten“) brechen um, statt die Spalte zu sprengen.
- Heute: Karten der linken Spalte können nicht mehr unter die Kennzahlen ragen.

## [0.53.0] – 2026-10-28

### Bambu: Sicherheit und Betrieb
- **Zertifikat des Druckers festgeschrieben.** Die Bridge prüfte das Zertifikat des Druckers bisher gar nicht – ein Gerät im selben Netz, das sich als Drucker ausgibt, hätte den Zugangscode abgreifen können. Jetzt merkt sie sich beim ersten Kontakt den Fingerabdruck je Dienst (MQTT, FTPS, Kamera) und verweigert danach jedes andere Zertifikat, bevor der Zugangscode rausgeht. Optional fest vorgebbar (`BAMBU_CERT_FINGERPRINT`). Bei einer Abweichung zeigt die Druckerkarte den Grund.
- **WordPress speichert den LAN-Zugangscode nicht mehr.** Er wurde nie gebraucht (die Bridge hat ihn in ihrer `.env.bambu`), lag aber im Klartext in der Datenbank. Die Formularfelder sind weg; das Update (Schema 47) löscht früher gespeicherte Codes.
- **Druckermodell automatisch:** Die Bridge leitet es aus der Seriennummer ab (X1C, X1E, P1P, P1S, A1, A1 mini). WordPress übernimmt es nur, wenn kein Modell eingetragen ist – ein eingetragenes hat Vorrang, weil die Slicing-Profile am Wortlaut hängen.
- **Speicher aufräumen:** Geslicte Druckdateien verschwinden jetzt mit ihrem Auftrag (nach der Aufbewahrungsfrist), sofern kein anderer Auftrag sie nutzt. Verworfene Vorschau-Platten (nie freigegeben, nie geslict) samt Datei nach 14 Tagen.
- **Nur auf aktive Drucker einreihen:** Ein Auftrag für einen deaktivierten Drucker wurde angenommen, aber nie abgeholt.
- `.env.bambu.example`: `SHORT_POLL_WAIT=0` (bisher 5 – band je Abfrage einen PHP-Worker); neue Optionen dokumentiert.
- README: Entwicklermodus am Drucker (nötig seit Bambus Autorisierungs-Firmware; Handy-App und Cloud entfallen), Zertifikat, Modell. Das Installationsskript weist auf den Entwicklermodus hin.
- Bekannte Einschränkung, dokumentiert: Für das Kamerabild steht der Zugangscode in der Kommandozeile von ffmpeg.
- Tests: weitere PHPUnit-Fälle, pytest jetzt 49 Fälle (inkl. echtem TLS-Handshake gegen ein selbstsigniertes Zertifikat).
- Nicht mit einem echten Drucker getestet. Am X1C zu beobachten: dass beim ersten Start drei Zertifikate festgeschrieben werden (mqtt, ftps, rtsps) und Druck und Kamera danach laufen.

## [0.52.0] – 2026-10-28

### Bambu: Werkstatt folgt dem Druckauftrag, Fehldrucke lassen sich wiederholen
- **Automatisch geslicte Platten springen jetzt von selbst auf „Druckt“ und „Fertig“.** Bisher passte der Dateiname auf dem Drucker („lw16-<Job>-sliced-…“) nie zur Plattendatei, und die Platte blieb stehen, bis jemand tippte. Jetzt folgt eine Platte dem Status ihres Bambu-Auftrags; der Abgleich über den Dateinamen bleibt für Platten, die von Hand in Bambu Studio gestartet werden.
- **Ist-Druckzeit ab dem bestätigten Druckbeginn** statt ab der Annahme durch die Bridge (Download und Übertragung zählten bisher mit).
- **„Erneut einreihen“** für fehlgeschlagene und stornierte Aufträge (Bambu-Lab-Drucker → Aufträge), mit derselben Datei und allen Verknüpfungen. Eine Platte, deren Druck scheiterte, steckte bisher fest. Eine Datei, die ein erneut eingereihter Auftrag weiter nutzt, wird beim Aufräumen des alten nicht gelöscht.
- **Stornieren nimmt den Fertigungsauftrag mit:** Ein stornierter Auftrag aus „Bedarf direkt drucken“ ließ seinen Fertigungsauftrag offen; der deckte dann scheinbar einen Bedarf, für den nichts mehr gedruckt wurde.
- **3MF auch bei „Rüsten“ und „Im Druck“ herunterladbar** – im Workflow und auf der Plattenseite; bisher nur bei „Freigegeben“.
- Nicht in echtem WordPress oder mit echtem Drucker getestet.

## [0.51.0] – 2026-10-28

### Bambu-Anbindung gehärtet: keine Doppeldrucke, kein Druck auf belegter Platte
- **Ein laufender Druck fällt nicht mehr zurück in die Warteschlange.** Bisher setzte die Wartung einen Auftrag nach 180 Minuten ohne Fortschrittsänderung wieder auf „wartend“ – nach einer langen Pause (Filament nachts leer), einem Neustart des Pi oder einem Ausfall von WordPress wurde er dann ein zweites Mal gedruckt, auf die fertigen Teile, und das spätere „fertig“ ging verloren. Jetzt wird ein solcher Auftrag **„unklar“**; nur ein Auftrag, der den Drucker sicher nie erreicht hat, geht zurück.
- **„Unklar“ sperrt den Drucker**, bis die Bridge den Auftrag doch noch abschließt oder jemand ihn unter Bambu-Lab-Drucker → Aufträge klärt („Als fertig buchen“ / „Als fehlgeschlagen markieren“). Die Druckerkarte zeigt den Hinweis.
- **„Platte ist frei“:** Jeder Druck – auch ein privater am Display oder aus Bambu Studio – belegt die Platte. Bis jemand sie räumt und bestätigt (Druckerkarte oder beim Rüsten einer Werkstatt-Platte), liefert die Warteschlange keinen Auftrag aus. Vorher startete z. B. bei „Bedarf direkt drucken“ die zweite Platte direkt auf den Teilen der ersten. Neu angelegte und bestehende Drucker müssen einmal freigegeben werden.
- **Lebenszeichen:** Die Bridge meldet den Fortschritt auch ohne Änderung mindestens alle 5 Minuten, und jede Statusmeldung mit laufendem Druck verlängert den Auftrag.
- **Bridge (Raspberry Pi):**
  - nimmt nach einem Neustart den laufenden Auftrag wieder auf (neuer Endpunkt `GET /jobs/active`) statt ihn zu vergessen;
  - puffert „fertig“, „fehlgeschlagen“ und „unklar“ auf der SD-Karte und wiederholt sie, bis WordPress sie annimmt;
  - hängt nicht mehr fest: ein fremder Druck am Gerät, Leerlauf nach Druckbeginn (Strom weg) und eine unterbrochene Verbindung werden erkannt; ein Abbruch am Display wird als solcher gemeldet;
  - nimmt Aufträge nur mit frischem Druckerzustand an und gibt einen Auftrag, der vor dem Start doch auf einen belegten Drucker trifft, unberührt zurück (neuer Endpunkt `POST /jobs/{id}/release`);
  - wertet die Antwort des Druckers auf das Startkommando aus und meldet „druckt“ erst nach bestätigtem Druckbeginn;
  - **AMS-Fach nach Sorte und Farbe:** Die Filament-ID steht nur für die Sorte; bisher konnte bei Schwarz und Weiß derselben Sorte das falsche Fach gewählt werden. Fehlt das Filament oder ist die Wahl nicht eindeutig, startet der Druck nicht.
- Schema 46: `bambu_printers.bed_clear`, `bed_cleared_at`.
- Neue Tests: `tests/BambuHaertungTest.php` (PHPUnit) und `raspberry-pi/tests` (pytest, 42 Tests).
- **Nicht mit einem echten Drucker oder in echtem WordPress getestet.** Am X1C noch zu bestätigen: die Antwort auf das Startkommando (bleibt sie aus, gilt wie bisher der Druckzustand) und der Fehlercode für „am Display abgebrochen“ (sonst allgemeine Fehlermeldung).

## [0.50.2] – 2026-10-27

- **Druckzeit der Platten folgt dem Drucker sofort.** Start und Ende eines Drucks wurden bisher erst beim Öffnen der Werkstatt-Seite erkannt; als Druckende stand dann der Moment des Hinsehens, und Druckzeit und Betriebsstunden waren zu lang. Jetzt gleicht jede Statusmeldung des Druckers (höchstens alle 15 Sekunden) die Platten ab.
- **Fehlgeschlagene Drucke** (Bambu-Status „failed“) beenden die Druckzeit der Platte genauso wie ein erfolgreicher; sie lief bisher weiter, bis jemand meldete.
- Nicht mit einem echten Drucker getestet.

## [0.50.1] – 2026-10-27

- **Betriebsstunden des Druckers stimmten nicht mit der gestempelten Druckzeit überein.** Eine Platte buchte ihr Journal auf das Gerät, das beim Freigeben galt; wurde der Bambu-Drucker danach mit einem anderen Gerät verknüpft, standen die Stunden beim alten Gerät und fehlten in der Druckerakte. Jetzt gilt beim Melden die aktuelle Verknüpfung, und die Druckerakte zählt die Stunden früherer Platten dieses Druckers, die auf einem anderen Gerät landeten, mit.
- Nicht mit echten Daten geprüft; die Ursache ist aus dem Code abgeleitet.

## [0.50.0] – 2026-10-27

### Spulenverwaltung im ERP
- **Material → „Spule erfassen“:** Material, Farbe, Menge – neue Rolle (meist 1000 g) oder angebrochene, die gewogen wird (Gewicht samt Spule abzüglich der leeren Spule). Eine Spule ist genau eine Rolle mit eigenem Code; die Charge dahinter bleibt unsichtbar.
- **Etikett aus dem Etikettendrucker:** wahlweise gleich beim Erfassen oder später je Spule („Etikett drucken“), über dieselbe Druckwarteschlange wie die Plattenetiketten.
- Leer melden wie bisher: Code scannen → „Rolle ist leer“.
- Noch nicht in echtem WordPress oder mit echtem Drucker getestet.

## [0.49.1] – 2026-10-27

- **„Heute“ auf dem Handy: nichts läuft mehr über den rechten Rand.** Lange Hinweise unter einer Aufgabe (etwa „7 h Druck – am besten ab 20:00 starten, dann läuft sie über Nacht“) machten die Spalte breiter als den Bildschirm: Die Karten und „Rüsten starten“ wurden abgeschnitten. Die Spalten haben jetzt eine feste Breite (`minmax(0, 1fr)`), die Hinweise brechen um statt abzuschneiden. Im Browser mit 390 px Breite geprüft: keine seitliche Verschiebung.

## [0.49.0] – 2026-10-27

### Lange Platten über Nacht: „Dein Nächstes“ richtet sich nach der Uhrzeit
- **Bisher** standen die bereiten Platten einfach in der Reihenfolge ihrer Nummer; die Tag-und-Nacht-Verteilung gab es nur als Vorschlag im Tagesplan. Eine Platte mit 7 Stunden stand also vorn, weil sie die niedrigste Nummer hatte, nicht weil sie nachts laufen soll.
- **Jetzt ordnet der Workflow nach Tageszeit** (`Erp\ShiftOrder`): Tagsüber kommen **die kurzen Platten zuerst** (zuerst die, die vor Feierabend noch fertig werden), die **lange zuletzt**. Ab einer Vorlaufzeit vor Feierabend (Standard 2 Stunden vor 17:00 Uhr, also ab 15:00) und nachts steht **die längste Platte vorn** – sie wird gestartet und läuft über Nacht.
- Das gilt überall gleich: in „Dein Nächstes“ und der Aufgabenliste auf der Startseite, in der Spalte „Bereit“ des Workflows und im Vorschlag nach einer fertig gemeldeten Platte. Die lange Platte trägt den Hinweis „7 h Druck – am besten ab 15:00 starten, dann läuft sie über Nacht“ bzw. „… jetzt starten, läuft über Nacht“.
- **Einstellbar** (Workflow-Einstellungen → Platten über Nacht): Feierabend, Vorlauf in Stunden und ab wie vielen Druckstunden eine Platte als lang gilt (Standard 4). Dieselbe Schwelle gilt im Tagesplan.
- Die Aufgabenliste ordnet auch unter PHP 7.4 stabil: Bei gleichem Rang bleibt die gewählte Reihenfolge.
- Tests: `ErpShiftOrderTest`.

## [0.48.0] – 2026-10-27

### Filament nur noch nach Art und Farbe, Gewicht der Leerspule einstellbar
- **Die Charge ist aus dem Filament verschwunden.** Es zählen Filamentart (Material) und Farbe; gezeigt werden die Rollen einer Farbe, nicht ihre Herkunft. Entfernt: das Chargenfeld beim Wareneingang, die Chargenauswahl beim Druckjob (ERP, Handy und wp-admin), die Rolle-wählen-Liste bei der Platte, die Charge auf den Rollenetiketten, die **Rückverfolgung von der Filamentcharge** (Reiter unter Qualität) und die Filamentcharge in der Chargenakte und im GPSR-Nachweis (dort steht jetzt „Filament: Material · Farbe“). Das Chargenbuch der gefertigten Teile bleibt.
- **Der Verbrauch geht von selbst auf die Farbe im Lager:** Ein Druckjob ohne Chargenangabe bucht auf die älteste Lieferung dieser Farbe. Intern bleibt eine Lieferung als Anker der Rollen bestehen (ohne Code vergibt das Plugin einen); Import-Mappen mit Chargencode funktionieren weiter, er ist nur nicht mehr Pflicht.
- **Etiketten dieser Farbe drucken:** ein PDF für alle offenen Rollen einer Farbe (zusätzlich zum Etikett je Rolle).
- **Gewicht der leeren Spule einstellbar** (Lager → Material → Rollen) und beim Wiegen einer Rolle einzeln änderbar. **Vorgabe 37 g: der Pappkern einer Bambu-Lab-Refill-Rolle.** Bambu nennt dafür keinen offiziellen Wert; Nutzer im Bambu-Forum wiegen 35 bis 38 g, die komplette Kunststoffspule samt Pappkern etwa 215 bis 260 g. Am besten wiegst du einen leeren Kern selbst und trägst den Wert ein. Ebenso einstellbar: das Filamentgewicht je Rolle (Standard 1000 g).
- Die frühere Einstellung `filament_spule_g` (250 g) entfällt zugunsten von `filament_leerspule_g`.
- Alter Bestand ohne einzelne Rollen: „In Rollen aufteilen“ je Farbe (statt je Charge).

## [0.47.0] – 2026-10-27

### Filamentrollen mit Etikett, Leer-Scan und Schwund (DB_VERSION 45)
- **Eine Lieferung (Charge) besteht jetzt aus einzelnen Rollen.** Beim Wareneingang entstehen die Rollen automatisch (Standard 1000 g, einstellbar: `filament_rolle_g`); eine Lieferung von 4,25 kg ergibt drei volle Rollen und eine mit 250 g. Alte Chargen bekommen ihre Rollen unter Lager → Material mit „Rollen anlegen“ (mit Gewicht je Rolle); was rechnerisch schon aufgebraucht ist, wird gleich als leer geführt.
- **Etikett je Rolle** (QR-Code `LW16R:R-00012`, dazu Rollencode, Farbe, Material, Gewicht und Charge) über die vorhandene Etikettenfunktion: Material → „Etiketten dieser Charge drucken“ bzw. „Etikett“ je Rolle, Rollenformat wie bei Lagerplätzen und Artikeln.
- **Leer scannen.** Wer eine leere Rolle scannt (Lager → Scannen, Handscanner oder Kamera), sieht die Rolle mit Farbe, Charge und Rest und tippt auf **„Rolle ist leer“**: Sie verschwindet aus dem Bestand, in der Materialübersicht sinkt der Bestand dieser Farbe, die Reichweite und die Nachbestellwarnung folgen. Zweimal scannen schreibt nicht zweimal ab; ein Fehlscan lässt sich mit „Rückgängig“ zurücknehmen.
- **Schwund wird festgehalten.** Die Druckjobs schätzen den Verbrauch (geplante Teile mal Bauteilgewicht), die leere Spule weiß es genau. Was die Rechnung der Rolle noch zugeschrieben hatte, steht als Schwund an der Rolle und im Ereignisprotokoll; ab 15 % der Rolle als „Aufmerksamkeit“ (meist: Ausschuss nicht gemeldet, Bauteilgewicht der Revision zu niedrig, Spülmenge fehlt).
- **Wiegen:** Beim Scan lässt sich die Rolle wiegen (Gewicht samt Spule, Leerspule standardmäßig 250 g, `filament_spule_g`); das Restgewicht richtet sich danach, weiterer Verbrauch zählt davon ab. **In Benutzung nehmen** markiert die Rolle im Drucker: Der Verbrauch wird zuerst ihr angerechnet.
- Verbrauch einer Charge wird der Reihe nach auf ihre Rollen angerechnet (`RollAllocator`): zuerst die im Drucker, dann die neuen. Chargen ohne Rollen laufen unverändert (geliefert minus Verbrauch). Jede Änderung steht im Änderungsprotokoll (`filament_rolls`) und im Ereignisprotokoll (Bereich „filament“).
- Tests: `BetriebFilamentRollsTest`.

## [0.46.0] – 2026-10-27

### Prognose & Planung
- **Neu: ERP → Finanzen → Prognose & Planung** (Recht `finanzen.prognose`) und **ERP → Fertigung → Tagesplan** (Recht `fertigung.tagesplan`).
- **Prognosemodell** (`ForecastModel`): gedämpfter Trend (Holt) mit glättender Gewichtung neuerer Wochen, Saisonfaktoren erst ab zwei vollen Saisons, 80-%- und 95-%-Band, das mit dem Horizont wächst. Jede Prognose prüft sich selbst: Einschrittprognosen der letzten Wochen ergeben die Abweichung (wMAPE) und die Güte hoch/mittel/niedrig; zu kurze Reihen bekommen ein breites Band und keine Gütebehauptung.
- **Kennzahlen mit Ziel und Wahrscheinlichkeit.** Umsatz und Bestellungen als Wochenreihe gegen das Quartalsziel: Ist bis heute plus Erwartung der restlichen Wochen, daraus die **Chance aufs Ziel**, das Quartalsende mit Band, was pro Woche noch nötig ist, und der kumulierte Quartalspfad gegen den Zielpfad. Ø-Warenkorb, B2B-Anteil, Reklamations-, Ausschuss- und Wiederkaufsquote und Auslastung als Monatsreihe mit Band gegen Ziel und Alarmgrenze (Wahrscheinlichkeit für Ziel und für das Reißen der Alarmgrenze). Die Ziele sind die vorhandenen Quartalsziele unter Berichte.
- **Auslöser.** Täglich (und per Knopf) werden alle Kennzahlen und Artikel geprüft; Schwellen einstellbar (Standard: Aufmerksamkeit unter 50 % Chance, kritisch unter 15 % oder bei mindestens 50 % Risiko für die Alarmgrenze). Gemeldet wird **nur bei Änderung der Stufe** und im Ereignisprotokoll abgelegt (Bereich „prognose“, auch die Entspannung).
- **Artikelbedarf** je Artikel und Farbe: Absatz mit Band, Reichweite (erwartet, schlechter und besser Fall), Sicherheitsbestand und **empfohlene Fertigungsmenge** für Vorlauf und Reichweite auf dem gewählten Dienstgrad, abzüglich Bestand, offener Bestellungen und laufender Fertigung. Stufe Aufmerksamkeit/Kritisch, wenn der Bestand voraussichtlich nicht bis zum Nachschub reicht.
- **Fertigungsbedarf aus dem Modell.** Im Workflow ersetzt die Prognose für Artikel mit mindestens acht Wochen Verlauf das bisherige „Wochenmittel mal Reichweite“ (abschaltbar; für alle anderen bleibt das Wochenmittel).
- **Geplante Ereignisse** (Märkte, Aktionen, Messen) heben den erwarteten Absatz der betroffenen Wochen anteilig nach Tagen an - in der Kennzahlen- und in der Artikelprognose. Als Anhaltspunkt steht der Durchschnitt der Kassentage der letzten 12 Monate daneben.
- **Lieferzusage.** Artikel und Menge eingeben: sofort lieferbar oder Spanne „frühestens zwischen … und …“, begrenzt durch Druck- oder Arbeitszeit, nach Abzug dessen, was vorher in der Fertigung ansteht (späte Kante mit 70 % Kapazität). Zukaufartikel nennen die Abhängigkeit vom Lieferanten, statt ein Datum zu erfinden.
- **Lieferzeit im Shop** (einschaltbar, Standard aus): Produktseiten zeigen „Auf Lager“, „Nur noch 2 auf Lager“ oder „lieferbar in ca. 9 Tagen“.
- **Tagesplan.** Aus dem Bedarf werden Platten; lange (ab 4 Stunden) gehen bevorzugt in die Nacht, kurze in den Tag, begrenzt durch die Handarbeit des Tages (Plattenwechsel). Dazu Montage und Zukauf, Engpässe, offene Bestellungen und die Ereignisse des Tages.
- Nicht dabei: eine Filament-Reichweite je Sorte (dafür gibt es die Beschaffungswarnung) und das automatische Anlegen von Fertigungsaufträgen aus dem Tagesplan - der Plan ist ein Vorschlag.
- Tests: `BetriebPrognoseTest`.

## [0.45.0] – 2026-10-27

### Ereignisprotokoll in drei Stufen (DB_VERSION 44)
- **Neu: ERP → Verwaltung → Einstellungen → Ereignisprotokoll.** Alles, was im ERP geschieht, in drei Stufen: **Normal** (gewöhnlicher Lauf: Bestellung, Lagerbuchung, Änderung, Einstellung, Anmeldung eines Mitarbeitenden), **Aufmerksamkeit** (etwas weicht ab: Bestand unter null, Storno, Erstattung, fehlgeschlagene Anmeldung, E-Mail nicht gesendet, niedriger Bestand, Abweichung zum Shop, Kassen-Storno) und **Kritisch** (etwas ist nicht gelaufen: Buchung zurückgerollt, Hintergrundjob abgebrochen, PHP-Abbruch im Plugin, fünf Fehlanmeldungen in 15 Minuten).
- Filter nach Stufe (Klick auf die Zähler der letzten 7 Tage), Bereich und Suchtext, Seitenwechsel, Wer und Wann je Eintrag. Fehlgeschlagene Action-Scheduler-Aufträge stehen darüber.
- Gespeichert in der Tabelle `event_log`, aufgeräumt nach Stufe: Normal 90 Tage, Aufmerksamkeit ein Jahr, Kritisch drei Jahre. Das Protokoll übersteht „Daten zurücksetzen“. Fehler beim Schreiben werden verschluckt - das Protokoll bricht nie einen Vorgang ab. Aufmerksamkeit und Kritisch gehen zusätzlich in den WooCommerce-Logger (Quelle `lindenweg16`).
- Gesammelt wird über vorhandene Ereignisse (`Core\EventLog`): jede Zeile des hashverketteten Änderungsprotokolls erscheint automatisch auch hier; dazu WooCommerce (Bestellungen, Statuswechsel, Lagerwarnungen), WordPress (Anmeldungen, Mailfehler, Updates) und PHP-Abbrüche. Kundenanmeldungen im Shop werden nicht protokolliert, Einstellungen nur mit den Namen der Felder, nie den Werten.
- Die Systemprüfung meldet kritische Einträge der letzten 24 Stunden als Fehler.

### Bestellbuchung ohne Doppelabzug (Härtung)
- Die Lagerbuchung einer Bestellung läuft in **einer Transaktion**. Bricht sie mittendrin ab (Zeitlimit, Fehler), wird alles zurückgerollt und an der Bestellung steht eine Notiz.
- Zusätzlich wird vor jeder Position gegen das Konto gerechnet, was für diese Bestellung schon als Verkauf gebucht ist (Stornierte zählen nicht). Ein Wiederholungslauf bucht nur den Rest, nie doppelt.

### Bestandssummen mitlaufend (DB_VERSION 43)
- Neue Tabelle `stock_balance` mit der mitlaufenden Summe je Artikel, Farbe und Lagerort. Seiten, Dashboard, Bedarfsplanung und Prüfungen lesen sie, statt bei jedem Aufruf das ganze Bewegungskonto durchzurechnen. **Maßgeblich bleiben die Bewegungen**: Die Summe baut sich beim ersten Zugriff selbst auf, die Systemprüfung vergleicht beide, und „Bestandssummen neu berechnen“ (Einstellungen → Farben & Lager) stellt sie aus den Bewegungen wieder her.

### Weitere Härtung
- **Systemprotokoll für Hintergrundjobs:** Schlägt ein Job des Plugins fehl oder überschreitet das Zeitlimit, steht er im Ereignisprotokoll (kritisch). Der stündliche Shop-Abgleich hinterlässt ein Lebenszeichen; bleibt es drei Stunden aus, meldet die Systemprüfung es.
- **Offene Schnittstellen gedrosselt:** Besucherzähler (`/pv`, höchstens 120 je Minute und Adresse, nur vom eigenen Ursprung) und Push-Abruf (120 je Minute).
- **Kassen-Storno** nur noch per POST (statt per Link), mit Sperre gegen Doppelklick und zwei Geräte zugleich.
- **Shop-Bestand:** Reservierung über alle offenen Bestellungen (bisher nur die ersten 200); die Bestandsfelder im Produkt-Editor von WooCommerce sind für ERP-Produkte gesperrt, ein im Editor gespeichertes Produkt wird sofort zurückgestellt; die Systemprüfung zeigt Abweichungen zwischen ERP und Shop.
- **Wunschliste, Lagerwarnungen, Dashboard und Vorproduktionsvorschläge** rechnen nicht mehr mit dem eingefrorenen Bestand von Produkten, die Betrieb schon übernommen hat. Die Wunschliste zeigt „lieferbar“ nach Lager minus offene Bestellungen.
- **Updates:** Wahlweise nur getaggte Veröffentlichungen (Kanal „Release“, Einstellungen → Updates; Standard bleibt `main`). Vor jedem Update legt das System ein ZIP der bisherigen Plugin-Dateien an (die letzten zwei bleiben, `uploads/lw16-backup/`), und im ERP lässt sich darauf zurücksetzen. Nur die Programmdateien, nie die Daten.
- **Altes Lager-Modul stilllegen:** Sobald alle Produkte der alten Verwaltung übernommen sind, lässt es sich unter Einstellungen → Farben & Lager abschalten (bucht nichts mehr, zeigt nichts mehr).
- **Klassische Betriebsseiten im wp-admin leiten ins ERP** (Einstellung „Oberfläche“ in den Plugin-Einstellungen, Standard aus). Die klassische Ansicht im Rahmen des ERP, Ajax und Formulare bleiben unberührt; `&lw16_classic=1` an der Adresse umgeht die Umleitung.
- Konfigurator: Grenzwert der Modelllage kommt immer als Kommazahl zurück (ein seit 0.41 roter Test ist repariert).
- Tests: `BetriebHaertungTest`.

## [0.44.0] – 2026-10-27

### Das ERP führt den Bestand im Shop
- **Bisher** lagen die wahren Bestände nur im ERP (Bewegungskonto); in die Shop-Produkte wurde nichts geschrieben. Der Shop zeigte, was WooCommerce selbst wusste.
- **Jetzt** schreibt das ERP den verfügbaren Bestand in WooCommerce: **Lager minus offene Bestellungen** (Status „in Bearbeitung“ und „wartend“, noch nicht gebucht). Die Reservierung beginnt damit beim Bestelleingang, nicht erst beim Abschluss – so wird nichts überverkauft. Nur der Lagerort „Lager“ zählt, nicht Kommission oder unterwegs; es zählen ganze Stück, nie unter null.
- **Einfache Produkte** bekommen die Summe aller Farben, **variable Produkte** den Bestand je Variante nach Farbe (Farbattribut aus den Einstellungen; Variante ohne Farbe = Standardfarbe). Die Lagerverwaltung wird dabei eingeschaltet, „Nachbestellung erlauben“ aus, der Bestand am Elternprodukt aus.
- **WooCommerces eigener Lagerabzug ruht** für Produkte mit ERP-Artikel (Filter `woocommerce_prevent_adjust_line_item_product_stock`, Abzug wie Rückbuchung), damit nichts doppelt abgezogen wird. Produkte ohne ERP-Artikel bleiben unberührt.
- **Wann übertragen wird:** nach jeder Buchung im Bewegungskonto (`lw16_betrieb_stock_booked`) und nach jedem Statuswechsel einer Bestellung, gesammelt am Ende der Anfrage (ein Artikel einmal, auch bei vielen Positionen); zusätzlich stündlich für alle Artikel (`lw16_shop_bestand_abgleichen`).
- **Einstellungen:** *Bestand im Shop* (Standard an) unter ERP → Verwaltung → Einstellungen → Lagerhoheit und Farbsystem sowie Betrieb → Einstellungen. Wirkt nur bei aktiver Lagerhoheit. Der Knopf **„Bestand jetzt in den Shop übertragen“** gleicht alle Artikel sofort ab – nach dem Einspielen dieser Version einmal drücken.
- **Wichtig:** Eine von Hand im Produkt-Editor von WooCommerce eingetragene Menge wird beim nächsten Abgleich überschrieben. Bestandskorrekturen gehören ins ERP.
- Tests: `BetriebShopStockTest`.

## [0.43.0] – 2026-10-27

### AR-Ansicht aus dem Konfigurator
- Neuer Knopf **„An meiner Wand ansehen (AR)“** im Konfigurator (sichtbar, wenn unter Verwaltung → AR-Ansicht die Funktion eingeschaltet ist und die räumliche Ansicht läuft). Er schreibt die aktuelle Konfiguration – Stange, Halter und Module in ihrer Farbe an ihren Positionen, ohne Wand und Möbel – als .glb und zeigt sie in `<model-viewer>`; von dort aus wird der Haken in Originalgröße an die Wand des Besuchers gestellt (Android: WebXR, iPhone: AR Quick Look mit einer von model-viewer aus der Szene erzeugten USDZ-Datei).
- **Am Rechner** geht AR nicht: Dort erscheint ein QR-Code, der die Seite mit derselben Konfiguration am Telefon öffnet und die AR-Ansicht gleich startet (`?haken=…&ar=1`). Der Link wird serverseitig gebaut (`lw16/v1/ar-qr`, `Configurator\ArLink`) und zeigt nur auf die eigene Seite; der Code muss ein gültiger Konfigurationscode sein.
- Der Konfigurator lädt `konfigurator-ar.js`, model-viewer und den Exporter (`GLTFExporter`, three r169, nach `assets/vendor/three/jsm/exporters/`) erst beim Antippen des Knopfs; ohne Antippen ändert sich an der Seite nichts. Es gibt keinen Aufruf an Dritte.
- **Möglichst viele Geräte:** iPhone/iPad über AR Quick Look (Safari und andere Browser mit Quick-Look-Unterstützung), Android mit Chrome über WebXR, alle anderen Android-Geräte (Firefox, Samsung Internet, ältere Chrome-Versionen) über Googles Scene Viewer. Der Scene Viewer lädt die Datei selbst von einer Internetadresse; deshalb wird die Konfiguration **nur in diesem Fall** kurz auf dem Server abgelegt (`lw16-ar/` im Upload-Ordner, Name = Hash des Inhalts, nur glTF-Binärdateien mit eingebetteten Daten bis 6 MB, höchstens 12 Ablagen je Besucher und Stunde, höchstens 300 Dateien, täglicher Job `lw16_ar_modell_aufraeumen` löscht nach sieben Tagen). Auf Geräten ohne AR und in App-Browsern (Instagram, Facebook …) erscheint ein Hinweis, wie es doch klappt; der Haken lässt sich dort weiter drehen und ansehen.
- Nicht dabei: ein Zähler „AR gestartet“ für Konfigurationen (die Statistik zählt Produkte mit AR-Modell).
- Tests: `KonfiguratorArTest`, `KonfiguratorArModelStoreTest`.

## [0.42.1] – 2026-10-27

- **Konfigurator: geteilter Link behält die Positionen der Module.** Beim Öffnen eines Links schrieb das Formular Positionen mit Dezimalstellen mit Komma („512,4“) in ein Zahlenfeld, das nur Punkt annimmt. Das Feld blieb leer, die Position galt als 0, und alle Module saßen unten. Der Wert steht jetzt mit Punkt im Feld (und das Feld akzeptiert Dezimalwerte), ein Test sichert das.

## [0.42.0] – 2026-10-27

- **Konfigurator: wechselnde Einrichtung und wählbare Wandfarbe.** Die Einrichtung ist zurück und wird bei jedem Aufruf neu gewürfelt: eines von vier Möbeln (Kommode, Sideboard, Konsole, Bank) in wechselndem Holzton, zwei Dinge darauf (Vase, Schale, Bücher, Lampe, Pflanze) und zwei bis drei Bilder in anderer Größe, Rahmenfarbe und Motiv. Die Wand bleibt eine ruhige einfarbige Fläche, kein Putzkorn mehr.
- Der Kunde wählt die **Wandfarbe** unter dem Bild (Anthrazit, Hellgrau, Greige, Salbei, Nachtblau, Weiß). Die Wahl bleibt im Browser erhalten; Standard ist Anthrazit.

## [0.41.3] – 2026-10-27

- **Konfigurator: ruhiger Hintergrund.** Die Ansicht zeigt nur noch eine einfarbige Wand in hellem Anthrazit, ohne Putzkorn, Bilder, Kommode, Boden und Sockel. Der Bildausschnitt ist wieder eng um den Haken. Schatten fallen weich auf die Wand. Gleiche Wandfarbe in der Vorschau im ERP.

## [0.41.2] – 2026-10-27

- **Konfigurator: Holzstange wieder da (Fehler seit 0.40.0).** Beim Aufräumen war die Methode verloren gegangen, die die Holzstange mit den zwei Haltern zusammensetzt. Der Aufruf schlug still fehl und die Ansicht zeigte statt der Stange den flachen Ersatzkörper. Die Methode ist zurück, ein Fehler beim Aufbau eines Modells steht jetzt in der Browser-Konsole, und ein Test prüft, dass jede aufgerufene Methode der Ansicht auch existiert.
- Die Wand ist ein helles Anthrazit (Ansicht im Shop und Vorschau im ERP), der linke Bilderrahmen hell. Die Sperrbereiche werden nicht mehr gezeichnet; sie gelten weiter beim Platzieren.
- Ein hochgeladenes Basismodul, das weniger als halb so hoch ist wie das Basismodul lang (etwa der Halter statt der Stange), zeigt ebenfalls die Holzstange statt einer gestreckten Platte.

## [0.41.1] – 2026-10-27

- **Konfigurator: Holzstange auch bei der alten Demo-Schiene.** Ein Basismodul, das noch die Demo-Schiene als Modell hatte (die Vorlage von vor der Holzstange), zeigte weiter die flache weiße Platte statt der Stange. Jetzt gilt für Basismodule ohne eigenes hochgeladenes Modell immer die Holzstange mit den zwei Haltern, auch beim Anlegen der Sperrbereiche. „Sperrbereiche der Halter neu berechnen“ gibt es auch für solche Basismodule.

## [0.41.0] – 2026-10-27

### Lage des Modells an der Stange (DB_VERSION 42)
- **Warum Module nicht im Bild auftauchten.** Eine .glb bringt ihr eigenes Koordinatensystem mit (der Halter der Holzstange liegt, wie er auf dem Druckbett stand, 128 mm neben dem Ursprung). Bisher blieb die Lage „wie konstruiert“, das Teil konnte beliebig neben oder in der Stange stehen oder auf dem Kopf.
- Pro Teil lässt sich jetzt einstellen: **Ausrichtung** (automatisch: auf die Unterkante, mittig, Rückseite an die Wand – oder wie konstruiert), **Drehung** um X, Y, Z in Grad (mit „+ 90°“-Knöpfen) und **Verschiebung** in Millimetern. Voreinstellung ist die automatische Ausrichtung, auch für bestehende Teile.
- **Live-Vorschau** in der Teile-Maske (ERP → Konfigurator → Teil bearbeiten, Abschnitt „Lage an der Stange“): das Modell vor der beigen Wand mit der Holzstange (Ø 20 mm, Achse 45 mm von der Wand), ziehen dreht, Mausrad zoomt. Die Vorschau und der Shop rechnen mit derselben Datei (`assets/js/konfigurator-lage.js`).
- Die Maße aus dem Modell (Höhe, Breite, Tiefe) werden nach der eingestellten Drehung gemessen: Ein liegend konstruiertes Teil wird mit 90° aufgestellt und hat dann die richtige Höhe.

## [0.40.1] – 2026-10-27

- **Sperrbereiche der Halter ändern und neu berechnen.** In der Teile-Verwaltung (Basismodul) lässt sich jeder Sperrbereich ändern, nicht nur anlegen und löschen. „Sperrbereiche der Halter neu berechnen“ ersetzt sie durch die berechneten (zwei Halter à 50 mm im Abstand von 900 mm, mittig). Die Berechnung entsteht beim Speichern nur, wenn noch kein Sperrbereich existiert – bestehende Basismodule behalten ihre eigenen.
- In der Ansicht sind die Sperrbereiche kein Rot mehr, sondern Kupfer aus dem Design.

## [0.40.0] – 2026-10-27

### Konfigurator-Einstellungen überarbeitet, Wand und Holzstange in der Ansicht
- **Maße aus dem Modell.** Höhe/Länge, Breite und Tiefe eines Teils liest der Konfigurator aus der .glb (umschließende Box aus den Positionsgrenzen, mit Knotentransformationen; Zahlen über 20 gelten als Millimeter, sonst als Meter). Die Felder bleiben leer, sobald ein Modell da ist; eingetragene Werte gelten weiter, „Maße aus dem Modell neu übernehmen“ ersetzt sie. Ohne Modell bleibt die Höhe Pflicht. Im Teil steht, was das Modell misst.
- **Kurzbeschreibung und Preis vom Shop-Produkt.** Ist am Teil keine Kurzbeschreibung gepflegt, gilt die des Shop-Produkts; sie steht jetzt auch auf den Modulkarten. Die Teile-Verwaltung zeigt Preis und Lieferbarkeit aus dem Shop und warnt, wenn der Artikel an kein Shop-Produkt gebunden ist. Passt bei einem variablen Produkt keine Variante zur Farbe, gilt der niedrigste Variantenpreis statt gar keinem.
- **Standardmodell Holzstange.** Basismodule ohne eigenes Modell zeigen eine Holzstange (Ø 20 mm, 45 mm von der Wand) mit zwei Haltern im Abstand von 900 mm, mittig auf der Stange (bei Stangen unter 1000 mm rücken sie zusammen). Der Halter (`assets/models/demo/holzstange.glb`) wird für jede Länge zusammengesetzt. Beim Speichern eines Basismoduls ohne Sperrbereiche entstehen die Sperrbereiche der beiden Halter selbst.
- **Wand in der Ansicht.** Der Haken hängt an einer Putzwand (bündig an der Rückseite der Halter) mit Sockelleiste und Dielenboden, zwei Bildern und einer Kommode darunter. Schatten fallen auf die Wand; der Bildausschnitt zeigt den Haken im Raum.

## [0.39.3] – 2026-10-27

- **Konfigurator: „Nicht lieferbar" ist sichtbar.** Ist ein Modul oder Basismodul im Shop ausverkauft (bei variablen Produkten je Farbe), verschwindet es nicht mehr still aus dem Angebot: Die Karte bleibt gestrichelt und gesperrt mit dem Vermerk „Nicht lieferbar". Ein schon gewähltes Modul, das durch Farbwechsel nicht mehr lieferbar ist, wird in der Liste markiert, unter dem Preis steht, was fehlt, und „In den Warenkorb" ist gesperrt. Die Prüfung beim Absenden auf dem Server bleibt unverändert.

## [0.39.2] – 2026-10-27

- **Konfigurator: Symbole und Preise an den Modulen.** Modulkarten und Modulzeilen zeigen ein Symbol (Haken, Ablage, Leiste; andere Module ein neutrales Bausteinsymbol, Zuordnung nach Modulname) und auf den Karten den Preis in der gewählten Farbe. Die Bildfläche der 3D-Ansicht ist im Beige des Designs.

## [0.39.1] – 2026-10-27

- **Konfigurator: Feinschliff.** Die Spaltenzahl richtet sich nach der Breite, die der Konfigurator auf der Seite wirklich hat (Container-Abfrage): Bei schmalem Inhaltsbereich steht das Bild über der Auswahl, statt als schmaler Streifen neben ihr. Die Bildfläche ist eine mittlere Wand, damit weiße und anthrazitfarbene Haken sich abheben, und ist in der Höhe begrenzt. Plus-Knopf der Modulkarten liegt neben dem Namen statt darüber, Farbnamen sitzen frei unter dem Auswahlring, Modulzeilen schneiden die Auswahl nicht mehr ab.

## [0.39.0] – 2026-10-27

### Konfigurator im Look von lindenweg16
- Der Konfigurator im Shop (`[lw16_konfigurator]`) übernimmt Farben, Schriften, Rundungen, Schatten und Bewegung des Themes: Karten für Länge, Farbe und Module, Sticker-Plus auf den Modulkarten, Glas-Leiste mit Preis, Menge und Warenkorb-Knopf, die unten am Bildschirm mitläuft.
- Länge und Farbe sind Optionsfelder (Längenkarten, runde Farbmuster) statt Auswahllisten. Gibt es nur eine Länge oder nur eine Farbe, erscheint sie als feste Angabe oben und wird still mitgeschickt – eine Wahl wird nur gezeigt, wenn es etwas zu wählen gibt.
- Über dem Bild steht ein Kurzüberblick (Länge und Zahl der Module). Ohne JavaScript bleibt das Formular vollständig nutzbar.

## [0.38.1] – 2026-10-26

- **Lager: „Soll festlegen“.** Ein Sollbestand lässt sich jetzt auch für Artikel setzen, die noch nicht in der Lagerliste stehen (z. B. fertige Module mit Bestand 0). Der Artikel erscheint danach mit Soll im Lager und löst Bedarf aus.

## [0.38.0] – 2026-10-23

### Kurzlinks für Printmaterial
- Neues Modul „Kurzlinks“ (Verkauf → Kurzlinks, Recht `manage_woocommerce`): feste Adressen wie `/montage` für QR-Codes auf Paketbeilage, Flyer, Sticker und Stand, deren Ziel (Seite oder freie URL) im Backend einstellbar bleibt. Beim Update entstehen `montage`, `bewerten` und `freunde` mit der Startseite als Platzhalter.
- Weiterleitung per 302, mit und ohne Slash. Bei Zielen auf der eigenen Seite wird der Query-String (`utm_source` …) durchgereicht, bei externen Zielen nicht. Inaktive und unbekannte Slugs liefern 404.
- Beim Speichern wird der Slug gegen Seiten, Beiträge, Produkte, Kategorie-/Produkt-Basen und WordPress-Reservierte geprüft; bei Kollision wird nichts gespeichert. Neue Seiten bekommen nie den Slug eines aktiven Kurzlinks.
- Anonyme Tageszähler (`lw16_kurzlinks_stats`, DB_VERSION 41) je Link und `utm_source`, ohne IP, User-Agent, Cookie und JavaScript; Bots und HEAD-Anfragen zählen nicht. Anzeige für 7 Tage, 30 Tage und gesamt, dazu Widget im Dashboard Finanzen.
- Auswertung „Bestellungen nach Herkunft“ (Anzahl und Umsatz je `utm_source` aus der WooCommerce-Bestellherkunft); Bestellungen ohne Herkunft stehen als „unbekannt“.
- Auch in der ERP-Oberfläche (`/erp`): Verkauf → Kurzlinks mit Verwaltung, Aufrufen und Bestellungen nach Herkunft.
- Noch nicht in echtem WordPress/WooCommerce getestet.

## [0.37.0] – 2026-10-23

### Gutschein mit Vorlagenwahl
- Neues Modul „Gutschein“: Im Produktformular (Allgemein) lässt sich ein Produkt als „Gutschein mit Vorlagenwahl“ markieren. Unter dem Schalter gibt es eine Vorschau aller drei Vorlagen.
- Auf der Produktseite wählt der Kunde zwischen drei Vorlagen im Stil des Haster-Haken-Flyers (Hell – Grau & Pink, Pink – volle Farbe, Dunkel – Schwarz & Pink: fette Grotesk, Sperrschrift, dünne Linien, Akzent #EE1C4F) oder „Nur E-Mail“. Felder: Von, An, Text und optional die E-Mail des Beschenkten. Die Karte schreibt beim Tippen live mit.
- Auswahl und Texte stehen im Warenkorb, an der Kasse und an der Bestellposition. Ein Gutschein ist immer ein Stück, damit jeder seinen eigenen Text hat.
- Nach der Zahlung entsteht ein WooCommerce-Gutscheincode (`LW16-XXXX-XXXX`) in Höhe des bezahlten Betrags, einmal einlösbar, gültig bis Ende des dritten Jahres, nicht für den Kauf weiterer Gutscheine. Die gestaltete Karte geht per Mail an den Besteller und, wenn angegeben, an den Beschenkten.
- Der Gutschein geht bei den drei Vorlagen zusätzlich als PDF (A5 hoch, randlos, im Stil der Vorlage) im Anhang der Mail raus. Der Besteller bekommt ihn immer, ein Beschenkter mit eigener Adresse ebenfalls.
- „Nur E-Mail“ nutzt die neue Mail-Vorlage „Gutschein (nur als E-Mail)“, die unter Einstellungen wie die anderen Mails angepasst werden kann.
- Im Bestell-Backend gibt es die Aktion „Gutschein erneut senden“.
- Auf dem Gutschein-PDF sitzt unten rechts ein QR-Code (Vektor, mit Plugin-eigenem Generator). Er führt auf den Shop mit `utm_source=gutschein`, `utm_medium=qr`, `utm_campaign=gutschein-pdf` und `utm_content=<Vorlage>`. WooCommerce speichert das bei der Bestellung; im Marketing legt man eine Kampagne mit der Kennung `gutschein-pdf` an, um Bestellungen zuzuordnen. Die Adresse ist über den Filter `lw16_gutschein_qr_url` änderbar.
- Wortmarke und Titel der PDFs sind mit Bricolage Grotesque vorgezeichnete Bilder (`assets/gutschein/`, erzeugt mit `branding/gutschein/erzeuge-bilder.py`), weil der PDF-Generator nur Helvetica kennt. Der Generator kann dafür jetzt Zeichenabstand (Sperrschrift).
- Noch nicht in echtem WordPress/WooCommerce getestet.

## [0.36.0] – 2026-10-22

### Push-Benachrichtigungen
- Das ERP kann Benachrichtigungen aufs Handy und den Desktop schicken (Web-Push mit VAPID, ohne Fremdbibliothek). Einschalten pro Gerät im Profilmenü unter „Benachrichtigungen“, mit Testmeldung und Auswahl der Meldungsarten.
- Meldungsarten: neue Shop-Bestellung, Artikel fast oder ganz ausverkauft; jeweils nur für Personen mit dem passenden Recht.
- Der Push-Dienst des Browsers bekommt keinen Text: Er weckt nur den Service Worker, der die Meldung selbst beim Server abholt.
- iPhone und iPad: nur, wenn das ERP über „Zum Home-Bildschirm“ als App installiert ist (iOS 16.4 oder neuer).

## [0.35.1] – 2026-10-22

- **Belege ohne Tesseract auf dem Server:** Fotos werden jetzt im Browser gelesen (tesseract.js, wird beim ersten Mal einmalig geladen). Das Foto bleibt auf dem Gerät, nur der erkannte Text geht zur Auswertung an den Server (`buch/belege/ocr-text`). Klappt auch das nicht (offline), bleibt es bei der Handeingabe.

## [0.35.0] – 2026-10-22

### Buchhaltung und Marketing-Kosten im ERP

- Buchhaltung mit Reitern: Belege (Foto per Kamera, Datei- und E-Rechnung-Upload, OCR füllt Felder vor, Doppelbeleg-Warnung, Festschreiben, Storno mit Grund), Rechnungen, Kasse, Journal, Dauerbuchungen, Marketing-Kosten, Anlagen/AfA, Jahresabschluss-Checkliste, EÜR, GoBD-Prüfung, Export.
- Marketing: Kampagnen-Auswertung mit Kosten, Budget-Ampel, ROAS, Status, Duplizieren, Vorlagen; Kostenübersicht je Kanal/Monat mit CSV-Export und Zuordnung loser Belege.
- Alle Schreibvorgänge laufen über die bestehenden GoBD-Repositories (Hash-Kette, Protokoll).
- Noch nicht in echtem WordPress, Browser oder mit Tesseract getestet.

## [0.34.1] – 2026-10-22

### Seitenaufruf-Zähler robuster, mit Selbsttest
- **Meldung ohne Ursprungsprüfung:** Die Meldung geht jetzt an die Adresse ohne Host (nur Pfad) und als einfacher Text. Vorher
  scheiterte sie, wenn die Website unter einer anderen Schreibweise der Adresse aufgerufen wurde (mit und ohne www), weil der Browser
  sie dann als fremden Ursprung vorab abfragte.
- **Block „Seitenaufrufe“ zeigt den letzten gezählten Aufruf** („vor x Min“) oder sagt, dass noch keiner gezählt wurde und warum
  das sein kann: Angemeldete Personen zählen nicht, ein Seiten-Cache liefert die alte Seite ohne Skript aus.

## [0.34.1] (Anleitung) – 2026-10-22

- **Betriebsanleitung:** Das Stylesheet steht jetzt direkt in `docs/betriebsanleitung.html` (die Datei `docs/ba.css`
  entfällt). Auf Servern, die die separate CSS-Datei nicht auslieferten (503), erschien die Anleitung ohne Gestaltung.

## [0.34.0] – 2026-10-22

### Live-Dashboard für den Vollbildschirm
- **Neue Seite `#/live`** (Knopf „● Live“ in der Kopfzeile am Desktop; `#/live/tv` startet direkt im Kiosk ohne Menü):
  Uhr und Datum groß, darunter Verkauf heute (Umsatz, Bestellungen, Ø Warenkorb, zu versenden, Verlauf nach Stunde, letzte
  Bestellungen, Vergleich zu gestern), Seitenaufrufe der Website, Kennzahlen des Monats gegen ihre Ziele (grün, gelb, rot),
  Produktion (Platten nach Stand, Drucker mit Fortschritt und Restzeit, knappes Filament) und laufende Kampagnen mit Kosten,
  Umsatz, Ertrag je Euro und Budgetverbrauch.
- **Live:** Alle 15 Sekunden neue Werte (kurz zwischengespeichert, damit die Datenbank nicht belastet wird), Anzeige „vor
  x s“ und bei Verbindungsabbruch der letzte Stand mit Uhrzeit. „Vollbild“ nutzt den Browser-Vollbildmodus und hält den
  Bildschirm wach. Eine neue Bestellung leuchtet kurz auf.
- **Rechte:** Jede Person sieht nur die Blöcke, für die sie das Recht hat (Verkauf, Berichte, Produktion, Marketing).
  Personenbezogene Kennzahlen wie Wochenstunden fehlen bewusst, der Bildschirm hängt im Raum.
- **Seitenaufrufe statt Besucher:** Ein kleines Skript am Seitenende der Website meldet jeden Aufruf anonym: kein Cookie, keine
  Adresse, kein Seitenpfad gespeichert, nur Anzahl je Zehn-Minuten-Fenster und Bereich (Start, Shop, Warenkorb, Kasse,
  Inhalt). Nicht gezählt werden angemeldete Personen, Roboter und Browser mit „Do Not Track“. Es zählt Aufrufe, nicht
  Personen: Wer dreimal lädt, zählt dreimal. Neue Tabelle `traffic` (DB-Version 40).

## [0.33.1] – 2026-10-22

### Druckzeit ist keine Arbeitszeit
- **Der Workflow bucht beim Melden einer Platte nur noch die Rüstzeit** als Arbeitszeit. Die Druckzeit ist Maschinenzeit
  (sie steht im Druckjournal und in Soll gegen Ist): Während der Drucker läuft, arbeitet die Person an etwas anderem.
  Vorher stand sie in „Meine Woche“ und hätte in jede Lohnabrechnung gezählt.
- **Ältere Buchungen** (Kategorie Druckzeit, mit einer Platte verbunden) bleiben gespeichert, zählen aber nicht mehr mit:
  nicht in Wochensummen, Löhnen, Lohnabrechnungen und Kapazität. Von Hand erfasste Druckzeit ohne Platte zählt weiter.

## [0.33.0] – 2026-10-21

### Montage im Workflow
- **Spur „Montage“ unter dem Brett:** Der Workflow zeigt jetzt auch, was aus Rohlingen und Kleinteilen montiert werden
  muss (Halbzeuge und Module mit Stückliste, Beschaffungsweg „Montage“). Jede Karte nennt die Teile der Stückliste mit
  Bedarf, Lagerbestand und Zustand: **da**, **im Druck** (Platte läuft oder ist freigegeben) oder **fehlt**.
- **Montage anlegen:** Sind alle Teile da, legt ein Klick den Fertigungsauftrag samt Pickliste an. Vorher nicht, damit
  der Planer den Bedarf an Rohlingen nicht für gedeckt hält, die noch gar nicht gedruckt sind.
- **Arbeitsseite `#/montage/<Nr>`** (am Handy nutzbar): Material holen, Uhr mit Pause und Weiter, Fertigmelden mit
  Stückzahl. Gebucht wird beim Fertigmelden wie bisher: Material geht ab, die Stücke kommen ins Lager. Abbrechen darf, wer
  Pläne freigeben darf.
- **Heute:** Offene Montagen stehen unter „Dein Nächstes“ (nach Platte melden und rüsten).

### Stempeluhr als Sprechblase
- **Klick auf die Uhr in der Kopfzeile** öffnet eine Blase statt der Zeitseite: Stand (läuft, Pause, steht), laufende Zeit,
  Start, Heute gebucht, Woche gegen Sollstunden und was währenddessen im Betrieb lief. Dort lassen sich die Uhr starten,
  pausieren, fortsetzen, verwerfen und mit Kategorie, Stunden und Tätigkeit stoppen und buchen. „Mehr …“ führt zur
  Zeiterfassung. Escape, Klick daneben oder Seitenwechsel schließen die Blase.
- **Am Handy erreichbar:** Die Uhr stand dort bisher gar nicht in der Kopfzeile (sie erschien erst ab 900 px Breite).

### Lohnabrechnungen aus den Zeiten
- **Neue Seite `#/lohn`** (Knopf „Lohnabrechnungen erstellen“ auf der Seite Löhne, Recht wie Löhne): Monat wählen, je Person
  Stunden, Stundenlohn und Brutto. „Alle offenen als Entwurf anlegen“ oder je Person „Abrechnung erstellen“.
- **Gerechnet wird brutto:** Stunden mal der am jeweiligen Tag gültigen Stundenlohn. Ändert sich der Lohn im Monat, gibt es
  zwei Zeilen mit je eigenem Satz. Dazu frei eintragbare Zuschläge und Abzüge (Prämie, Vorschuss mit Minus). **Lohnsteuer
  und Sozialversicherung werden nicht berechnet**, das steht auch auf Seite und Beleg; die Abrechnung ist die Grundlage für
  den Steuerberater oder ein Lohnprogramm.
- **Ablauf:** Entwurf (rechnet sich bei jedem Speichern aus den Zeiten neu) → Festschreiben (bekommt die laufende Nummer
  `LA-JJJJ-NNNN` und eine Prüfsumme, bleibt unverändert) → Bezahlt (mit Datum) oder Storniert (mit Grund, bleibt stehen).
  Korrektur heißt stornieren und neu anlegen. Eine zweite Abrechnung für denselben Monat und dieselbe Person wird abgewiesen.
- **Lücken werden benannt, nicht mit null bewertet:** Fehlt für Stunden der Stundenlohn, lässt sich der Entwurf anlegen, aber
  nicht festschreiben; die Zeile sagt, wie viele Stunden es betrifft. Werden nach dem Festschreiben noch Zeiten für den Monat
  nachgetragen, zeigt die Zeile die Abweichung in Stunden.
- **Belege:** PDF je Abrechnung (Tage, Sätze, Zuschläge, Gesamtbetrag, Prüfsumme) und CSV je Monat (Semikolon, deutsches
  Zahlenformat, UTF-8 mit Marke für Excel, gegen Formeln abgesichert).
- **Obergrenzen für Minijobs und Aushilfen:** Je Person lassen sich eine Verdienstgrenze je Monat, eine Stundengrenze je
  Monat und eine Verdienstgrenze je Jahr eintragen („Obergrenze setzen“ an der Zeile; leer heißt keine Grenze, die Zahlen
  legt der Admin fest, nichts ist fest eingebaut). Die Zeile zeigt Verbrauch in Prozent, ab 90 % gelb, darüber mit Warnung;
  der Dialog rechnet mit Zuschlägen und Abzügen live mit. **Festschreiben fragt bei überschrittener Grenze nach** und
  schreibt erst nach Bestätigung fest (im Protokoll vermerkt). Das Jahr zählt die übrigen gültigen Abrechnungen des
  Kalenderjahres dazu.
- Neue Tabelle `payslips` (DB-Version 39), in Verfahrensdokumentation und Reset-Schutz aufgenommen; alle Schritte stehen im Protokoll.

## [0.32.0] – 2026-10-21

### Picklisten im ERP erzeugen
- **Verkauf → Bestellungen → Picklisten:** Der neue Kasten *Neue Pickliste aus Bestellungen* zeigt, wie viele offene
  Bestellungen und Positionen die Liste enthielte, und erzeugt sie mit einem Klick (vorher nur in der Klassischen
  Ansicht). Gibt es schon eine offene Liste aus Bestellungen, fragt das ERP vor dem Erzeugen nach. Die neue Liste
  öffnet sich sofort. Der Kasten erscheint nur mit dem Recht „Picklisten erzeugen“ (`lw16_betrieb_make_picklist`).
- Neue REST-Routen `erp/picklisten/bestellungen` (Vorschau) und `erp/picklisten/erzeugen`.
- Betriebsanleitung B.3 beschreibt den neuen Weg.

## [0.31.0] – 2026-10-20

### Betriebsanleitung neu, vier Fehler behoben
- **Betriebsanleitung vollständig neu geschrieben** für die Oberfläche unter `/erp`: alle Wege (Platz → Reiter → Auswahl,
  Profilmenü), Teil A–D mit 96 neuen Bildschirmfotos aus einer Testinstallation mit Beispieldaten (Desktop und Handy).
  Die alten wp-admin-Bilder sind entfernt. Was nur in der Klassischen Ansicht geht (Komponenten, Verbrauchsmaterial,
  erste Filamentcharge, manuelle Bestellung, Slicing-Worker-Token, Livegang) steht ausdrücklich dabei.
- **Zahlen → Buchhaltung:** Seitenumbruch der Belegliste und der Rechnungen warf einen Fehler, wenn nur eine Seite da war.
- **Bedarf und Dashboard:** Der Sollbestand wurde als Zeichenkette gerechnet und konnte bei Dezimalwerten falsche Lücken
  und Warnungen erzeugen; jetzt als Zahl.
- **Produktion → Drucker:** Die Gerätezeile verlinkt bei einem verknüpften Bambu-Drucker auf die Druckerakte.
- **Suchfeld:** Beschriftung „Gehe zu … Seite“ (es sucht nur Seiten, keine Artikel oder Bestellungen).
- Tests: `SollbestandSpalteTest`, `DruckerAkteLinkTest`.

## [0.30.0] – 2026-10-20

### Hinzugefügt
- **Workflow erkennt die Druckdatei:** Die Bambu-Bridge meldet den Dateinamen des Jobs auf dem Drucker
  (`subtask_name`/`gcode_file`). Das ERP ordnet ihn der Platte zu und schaltet genau diese auf „Im Druck“ bzw. „Ist melden“ –
  auch wenn mehrere Platten für denselben Drucker anstehen. Die Karte zeigt „Datei am Drucker erkannt“ bzw. „wartet auf
  <Datei>“. Ohne Dateinamen gilt die alte Regel (genau eine Platte pro Drucker).
- Die Projekt-3MF heißt jetzt lesbar `Platte-<Drucker>-<Datum>-<Nr>-<Zufall>.3mf` statt `bambu-plate-…`. Beim Senden aus
  Bambu Studio den Projektnamen unverändert lassen (Suffixe wie `_plate_1` sind ok).
- Schema: `bambu_printers.current_file` (DB_VERSION 38).

**Hinweis:** Die Bridge auf dem Pi muss aktualisiert werden (`raspberry-pi/bambu_bridge.py`).

## [0.29.0] – 2026-10-20

### Anordnung auf dem Bett sichtbar
- **Plan freigeben:** Unter der Plattenliste steht je Platte „Anordnung auf dem Bett“ mit den Umrissen der Teile
  (aufklappbar, bei nur einer Platte offen).
- **Plattenseite (Rüsten):** Derselbe Block steht über den Schritten, damit man vor dem Slicen sieht, wie die Teile
  liegen. Die Zeichnung ist die der Bambu-Seite; Teile, deren Form sich nicht mehr auslesen lässt, erscheinen als Punkt.

### Anordnung: mehr Teile pro Platte
- **Echter Umriss statt Hülle:** Der Packer rechnet jetzt mit dem Schattenbild des Teils (alle Dreiecke von oben,
  Raster 0,5 mm) statt mit der konvexen Hülle. Einbuchtungen werden genutzt: Kleine Teile liegen in der Öffnung eines
  C-förmigen Klemmrings oder neben den Aufhängebögen einer Schale. Die Plan-Vorschau und die Plattenansicht zeichnen
  denselben Umriss. Sperrflächen und Randabstand stecken im Raster, der Abstand bleibt 5 mm.
- **Suche:** Je Teil wird die niedrigste, dann linkeste freie Lage gesucht, bitweise für ein ganzes Bett auf einmal.
  Dazu zwei feste Sortierungen und gewürfelte Varianten (fester Startwert), solange mehr Platten nötig sind, als die
  Fläche mindestens verlangt (Zeitbudget 4 s). Behalten wird die Anordnung mit den wenigsten Platten. Die
  Hüllen-Anordnung läuft zur Gegenprobe mit, wenn mehr als eine Platte entsteht.
- **Keine Kippung:** Gedreht wird nur um die senkrechte Achse in Vierteldrehungen; die Auflagefläche bleibt, wie in der
  Projektdatei vorgegeben (ein Test sichert das). 45°-Schritte lassen sich über den Filter `lw16_plate_rotations`
  einschalten, `array( 0 )` schaltet jede Drehung ab.
- **Fehler behoben:** Beim Zusammensetzen der 3MF lagen gedrehte Teile um ihre Höhe oder Breite neben der berechneten
  Position (die Matrix drehte um die Ecke des ungedrehten Teils). Jetzt liegt die Ecke des gedrehten Teils auf der
  Zielposition.
- **Schneller:** Die konvexe Hülle prüfte jeden Punkt gegen jeden (quadratischer Aufwand); große Netze brauchten
  Minuten, jetzt Sekundenbruchteile.
- **Bekannte Grenze:** Die konvexe Gegenprobe füllt Einbuchtungen weiter auf.

## [0.28.1] – 2026-10-20

### Behoben
- **Mehrere Platten, ein Etikett:** Beim Freigeben mehrerer Platten kam nur das erste Etikett aus dem Drucker, weil alle
  Seiten in einem Druckauftrag lagen. Jetzt legt das ERP für jedes Etikett einen eigenen Druckauftrag an (Platten und
  Lagerplatz-Etiketten). Der Pi-Client bleibt unverändert.
- **Theme-Seite und Finanz-Dashboard** teilten die Kennung `lindenweg16`; die Theme-Seite heißt jetzt
  `lindenweg16-inhalte`.

## [0.28.0] – 2026-10-19

### Roadmap-Runde: Werkstatt, B2B und Verwaltung
- **Wareneingang per Scan:** Scannt man einen Artikel oder ein Kleinteil mit offener Bestellung, steht unter dem
  Bestand der Block „Wareneingang“ mit Menge und „Eingegangen ✓“.
- **Stempeluhr:** Pause und Weiter; die laufende Uhr steht in der Kopfzeile und zählt dort mit. Die Pause rückt den
  Start nach hinten, es zählt nur die gearbeitete Zeit.
- **Kommission als Listenbuchung vom Lager aus** (Händler wählen, dann dieselbe Liste wie in der Kundenakte).
- **Heute** zeigt zusätzlich fällige Wartung, überfällige Lieferungen und Rechnungen und fällige Wiedervorlagen.
- **wp-admin nur für die Website:** Mit der Einstellung leiten Anmeldung und Dashboard ERP-Nutzer ohne
  Websiteverwaltung ins ERP.
- **Rechte:** Vorlage und Vorschau „So sieht … das ERP“ stehen oben, die Einzelrechte sind eingeklappt.
- **Bambu nativ:** Druckaufträge einreihen (Upload, Modellablage, AMS-Fach) und abbrechen, Platten anordnen mit
  Ansicht und Download, Slicing-Profile hochladen, ersetzen, löschen.
- **Konfigurator nativ:** Teile und Sperrbereiche, Modell-Upload (.glb).
- **Marketing schreibend:** Kampagnen anlegen und ändern, Belege zuordnen, Kilometer, beenden.
- **Import & Doku nativ:** CSV-Import in vier Schritten (Datei, Zuordnung, Vorschau, Import), Migration und
  Verfahrensdokumentation. Deutsche Datums- und Zahlenformate werden umgewandelt.
- **Postfächer verwalten nativ:** Anlegen, ändern, testen, Freigaben, ohne dass Passwörter je ausgegeben werden.
- **Behoben:** Die laufende Uhr in der Kopfzeile überdeckte eine Funktion und legte die Workflow-Seite lahm; ein
  Test sichert jetzt ab, dass keine Variable eine Funktion in `erp.js` überdeckt.
- **Bleibt eingebettet:** Kasse, Buchhaltung (Erfassen und Storno), Shop-Produkte.

## [0.27.0] – 2026-10-19

### B2B: Kundenakte ausgebaut
- **Kommission buchen** in der Akte: Ausliefern, Abrechnen (ein Rechnungsposten über alle Positionen, damit die
  Rabattstaffel auf den Gesamtwert greift) und Zurücknehmen, mit Mengenliste je Artikel und Farbe. Hinweis, wenn laut
  Profil keine Kommission vereinbart ist; Doppelbuchungssperre.
- **Bestellung ↔ Kontakt:** Auf der Bestellseite wird ein Kontakt mit gleicher E-Mail oder Firma vorgeschlagen und mit
  einem Klick zugeordnet (oder gelöst); die Bestellung zählt dann in der Akte und in den B2B-Kennzahlen. Von der
  Bestellung führt ein Link zur Akte.
- **Händlerprofil** in der Akte: USt-IdNr., Rechnungs- und Lieferadresse, Lieferhinweise, Entscheider, Wareneingang,
  Kanal, Bestellrhythmus, nächste erwartete Bestellung, Verpackung, Kreditlimit (Warnung bei Überschreitung durch
  offene Posten), Kommission vereinbart, Display. Beim Speichern bleiben nicht geänderte Felder erhalten.
- **Preisliste je Händler:** Händlerpreise netto, Mengenrabatt-Staffel und Zahlungsziel des Kunden, druckbar und als
  PDF speicherbar.
- **Zahlungserinnerung** bei überfälligen Posten: vorbereiteter, änderbarer Mailtext; nach dem Senden steht eine
  Aktivität mit Wiedervorlage in einer Woche in der Akte.
- Kontaktliste lädt nur noch Bestellungen, die einem Kontakt zugeordnet sind (schneller bei vielen Shop-Bestellungen).

## [0.26.0] – 2026-10-19

### Fast alle Seiten nativ im ERP
Die eingebetteten alten wp-admin-Seiten sind durch eigene Seiten ersetzt (jede mit „Klassische Ansicht“ als
Rückfall und denselben Prüfungen, Rechten und Protokolleinträgen wie vorher). Neu: Seiten leben in eigenen Dateien
(`includes/Erp/Pages/`, `assets/erp/pages/`, Anleitung in `includes/Erp/Pages/README.md`).
- **Produktakte:** Revisionen mit 3MF-Upload, Stammdaten (auch neu anlegen, stilllegen), Stückliste mit
  Tiefenprüfung, Kalkulation mit „Preis übernehmen“, Beschaffung.
- **Lager:** Bestand (buchen, umlagern, Kommission, Journal mit Storno, Sollbestand), Lagerplätze mit
  Fertigungsaufträgen, Bedarf als Ansicht auf den Plan.
- **Produktion:** Druckjournal, Drucker & Wartung, Bambu (Status, Verbindung, Geräteverknüpfung), Qualität,
  Kapazität, Produktionsaufträge.
- **Verkauf:** Kontakte mit Akte (Konditionen, Bestellungen, offene Posten, Nachbestell-Link), Shop-Bestellungen,
  Loyalty-Prüfung, Marketing (lesend).
- **Zahlen:** Finanz-Dashboard, Berichte (Verlauf, Ziele, Export), Reporting, Buchhaltung (nur lesend, GoBD).
- **Verwaltung:** Zeiterfassung mit Stempeluhr, Löhne, Etikettendrucker (mit „Erneut senden“/„Abbrechen“),
  Einstellungen (Geheimnisse nie im Klartext).
- **Mailbox** (lesen, antworten, weiterleiten, Entwürfe), Support, Anleitungen, AR-Ansicht.
- **Bleibt eingebettet:** Kasse, Konfigurator, Postfächer verwalten, Import & Doku, Shop-Produkte, Buchhaltung
  (Erfassen/Storno), Marketing (Anlegen), Bambu (Einreihen, Platten, Slicing-Profile).
- Warteschlange offline: eine mitgegebene `client_ref` bleibt erhalten (keine Doppelbuchung beim Nachsenden).

## [0.25.0] – 2026-10-19

### Neue Menüführung und Optik im ERP
- **Sechs Bereiche statt rund 40 Seiten in fünf Listen:** links Heute, Produktion, Verkauf, Lager,
  Katalog, Zahlen. Innerhalb eines Bereichs Reiter, darunter bei Bedarf eine Auswahl (z. B. Verkauf →
  Bestellungen → Versand, Aufträge, Picklisten, Shop-Bestellungen). Ein Klick auf den Bereich öffnet
  die zuletzt besuchte Seite.
- Mailbox mit Zähler und Profilmenü (Einstellungen, Benutzer & Rechte, Löhne, Etikettendrucker, Import,
  Support, Anleitungen, Hell/Dunkel, Shop, Abmelden) statt langer Listen. Handy: Leiste unten mit „Mehr“.
- Neue Optik: schmale dunkle Leiste, große Karten, ruhige Flächen; kein wp-admin-Look mehr im Rahmen.
  Rechte und Seiten bleiben unverändert; die Zuordnung steht in `Navigation::layout()`.
- **Heute:** „Dein Nächstes“ und eine Aufgabenliste quer über alles (Platte melden, rüsten, Bestellungen
  versenden, nachbestellen, Mails) – nur, was die Person laut Rechten erledigen darf.
- **Drucker:** Übersicht mit Live-Stand und fälliger Wartung; Druckerakte mit Verlauf (Soll/Ist je Platte),
  Wartung und Verbindung.
- **Material:** eine Karte je Filamentfarbe mit Bestand, Reichweite, Rollen, Bestellung unterwegs;
  Nachbestellen und Wareneingang direkt an der Karte.
- **Produkte:** eine Liste statt Artikel, Revisionen und Shop an verschiedenen Orten, mit Filtern
  „Ohne 3MF“, „Marge kritisch“, „Nicht im Shop“, „Ohne Preis“. Produktakte mit Preis, Kosten, Marge, Lager,
  Druckdaten und Soll gegen Ist; Stammdaten, 3MF und Revisionen, Stückliste, Kalkulation und Shop öffnen
  als Reiter in der Akte. Im Workflow führt „keine 3MF“ direkt zum Hochladen.
- **Bestellung:** Packseite mit Kunde und Verlauf (Eingang, Zahlung, Notizen, Versand).
- **Behoben: Lieferschein, Label, Live-Bild und 3MF-Download öffneten oft nicht.** Die Adressen enthielten
  „&#038;“ statt „&“ (wp_nonce_url liefert HTML), dadurch fehlten Prüfzahl und Nummer. Außerdem sperrte das ERP
  den Lieferschein für den Packtisch (verlangte das Produktionsrecht) und das Live-Bild für die Druckfarm (verlangte
  das Bambu-Recht).
- Neue Schnittstellen `erp/aufgaben`, `erp/drucker/<id>`, `erp/material`, `erp/produkte`, `erp/produkte/<id>`.

## [0.24.1] – 2026-10-19

### Verständliche Fehlermeldungen im ERP
- Beim Anordnen und Freigeben eines Plans erschien nur „Fehler 422“, weil die Oberfläche das
  Feld `error` der Antwort nicht las. Jetzt steht dort der Grund im Klartext.
- Für Antworten ohne Text gibt es Beschreibungen statt Nummern (keine Berechtigung, nicht mehr
  angemeldet, Eingaben unvollständig, Serverfehler …).
- Hinweise zur Plattenanordnung nennen den Artikel mit Nummer und Name (z. B. „HZ-BSM – Modul BSM“)
  und sagen, was zu tun ist (ungeslicte Projekt-3MF in der aktiven Revision hochladen).
- Scheitert die Anordnung, werden die Gründe der einzelnen Artikel mit angezeigt.

## [0.24.0] – 2026-10-19

### Soll gegen Ist
- Neue Seite „Soll gegen Ist“ im Bereich Fertigung: Die im Workflow gestempelte Druckzeit der
  erledigten Platten (letzte 90 Tage) wird je Artikel gegen die Planzeit gestellt. Bei Platten
  mit mehreren Artikeln wird die gemessene Zeit im Verhältnis der geplanten verteilt. Zusätzlich
  die mittlere Rüstzeit.
- Ab drei gemessenen Platten und 10 % Abweichung wird eine Korrektur angeboten. „Planzeit
  übernehmen“ schreibt die gemessene Plattenzeit in die aktive Revision (mit Eintrag im Protokoll);
  Planung, Etikett-Schätzung und Kalkulation rechnen danach damit.
- Mit dem Recht „Preise, Kosten und Löhne sehen“ wird die Marge nachgerechnet: Warnung, wenn der
  Deckungsbeitrag II mit gemessener Zeit um 5 Prozentpunkte oder mehr sinkt oder negativ wird.
- Neues Recht `fertigung.sollist`; Übernehmen braucht zusätzlich „Stammdaten ändern“.

## [0.23.0] – 2026-10-19

### Einkaufs-Workflow: Nachbestellen und Wareneingang
- Neue Seite „Einkauf“ im Bereich Lager mit drei Spalten: **Bestellen**, **Unterwegs**,
  **Eingegangen (14 Tage)**. Die Karten unter „Bestellen“ kommen aus dem Beschaffungsalarm
  (Zukaufartikel, Kleinteile, Verbrauchsmaterial, Filament), die dringendsten zuerst. Lieferant
  und Preis werden aus der letzten Bestellung vorbelegt.
- „Bestellt ✓“ legt die Bestellung an; die Karte wandert nach „Unterwegs“ und verschwindet aus
  „Bestellen“. Überfällige Bestellungen sind markiert.
- „Eingegangen ✓“ bucht den Bestand: Zukaufartikel als Bewegung im Lagerjournal, Kleinteile und
  Verbrauchsmaterial als Aufschlag, **Filament als neue Charge** (Rolle) mit Chargencode, Material
  und Preis je kg. Die Menge darf von der bestellten abweichen.
- Bestellungen gibt es jetzt auch für Zukaufartikel und Filament (neue Spalte `purchases.item_ref`,
  DB-Version 37; Filament wird über die Farbe erkannt).
- Neues Recht `lager.einkauf` (Wareneingang braucht zusätzlich `lager.buchen`); in den Presets
  Fertigung und Leitung enthalten, wo auch Bedarf enthalten war.

## [0.22.0] – 2026-10-19

### Versand-Workflow mit Lagerabgang beim Versand
- Der Versand ist ein Board mit drei Spalten: **Zu packen**, **Label da – zu versenden**,
  **Heute versendet**. Die Stufe ergibt sich aus den Tatsachen (Label vorhanden, Bestellung
  abgeschlossen), nicht aus einem eigenen Merker.
- „Versendet ✓“ bucht den Lagerabgang (vorhandene, idempotente Regel der WooCommerce-Anbindung)
  und schließt danach die Bestellung ab. Der Abgang passiert damit beim Versand, nicht erst,
  wenn jemand im Shop abschließt; der Abschluss im Shop bleibt als gleichwertiger Weg erhalten
  und bucht nichts doppelt.
- Neue Packseite fürs Handy unter `#/bestellung/<id>`: Anschrift, Packliste zum Abhaken,
  Label erzeugen/öffnen, Lieferschein, große Taste „Versendet ✓“.
- Neue REST-Routen `erp/versand/<id>` und `erp/versand/<id>/versendet`; Recht `verkauf.versand`.

## [0.21.1] – 2026-10-19

### Workflow: Filament wird aus dem Bestand abgezogen

Das Filament steht in den Chargen (Rollen); sein Verbrauch ergibt sich aus Druckjobs, die einer
Rolle zugeordnet sind. Der Workflow hat die Rolle bisher nicht gesetzt – der Verbrauch fehlte in
der Rechnung. Jetzt:

- **Rolle beim Melden:** Jede Position bekommt die älteste Rolle ihrer Farbe mit genug Rest
  (FIFO), oder die, die der Mitarbeiter im Meldeformular wählt. Der Verbrauch (Teile mal
  Bauteilgewicht, inklusive Ausschuss) steht damit im Druckjournal und mindert den Restbestand.
  Gibt es keine Rolle in der Farbe, sagt das Formular es offen: „nicht abgezogen“.
- **Materialprüfung vor dem Freigeben:** Die Vorschau zeigt je Farbe Bedarf gegen Bestand und die
  vorgeschlagene Rolle; fehlt Material, steht es als Warnung dabei. Dieselbe Prüfung steht auf der
  Plattenseite („Material bereit?“).
- **Nachbestell-Alarm für Filament:** Reichweite je Farbe aus dem Verbrauch der letzten vier Wochen
  gegen Lieferzeit plus Puffer (einstellbar, Vorgabe 10 + 5 Tage). Der Alarm steht im Workflow, im
  Beschaffungsalarm (Dashboard, Materialseite) und in der Wochenmail, mit Bestellvorschlag in kg.
- Neu: `Erp\Material`, Tests `ErpMaterialTest`.

## [0.21.0] – 2026-10-19

### Der Auftragsablauf: vom Bedarf bis zum Bestand (Workflow)

Ein Ablauf statt vieler Seiten. Alle bisherigen Menüpunkte bleiben; „Workflow“ steht als
erster Eintrag oben (Verwaltung → Benutzer & Rechte: Recht „Workflow: Platten abarbeiten“,
für Freigabe, Etikett- und Hochrechnungs-Einstellungen „Workflow: Plan freigeben“).

- **Bedarf** aus Bestellungen, Merklisten, Sollbestand **und Hochrechnung**: Aus dem
  Verkauf der letzten 8 Wochen (einstellbar) wird ein Wochenmittel gebildet; der Bestand
  soll für 2 Wochen (einstellbar) reichen. Offene Bestellungen werden abgezogen. Jede Karte
  nennt ihren Grund; Platten, die schon laufen, zählen als „in Arbeit“.
- **Plan freigeben:** Positionen wählen, Platten werden angeordnet (ungeslicte Projekt-3MF,
  geslict wird in der Werkstatt), Dauer geschätzt, mit der Freigabe entstehen die
  **Etiketten** – ein Etikett je Platte auf dem Etikettendrucker des Lagers. Rolle/Größe
  (z. B. DK-11201), Drucker, Inhalt, Kopien und Auto-Druck sind einstellbar. Der QR-Code
  öffnet `…/erp/p/<Nummer>`; nach der Anmeldung landet man genau dort.
- **Platte am Handy:** Datei laden → Rüsten starten → Druck (automatisch erkannt, wenn der
  Bambu-Drucker verbunden ist, sonst per Taste; Live-Fortschritt) → Ist-Menge melden mit
  Ausschuss und Fehlerursache → „Dein Nächstes“. Funktioniert ohne Verbindung (vorgemerkt).
- **Folgen statt Eingaben:** Die Taste bucht Rüst- und Druckzeit (neue Zeitarten
  „Rüstzeit“ und „Druckzeit“, an die Platte gebunden), schreibt das Druckjournal (damit den
  Lagerzugang der guten Teile, Kleinteile laut Stückliste, Charge) und lässt Fehlmengen als
  Bedarf in den Plan zurückkehren. Alles über die vorhandenen Fachklassen, keine zweite
  Buchungslogik. Zeiten über 24 Stunden werden in mehrere Einträge geteilt.
- **Scannen** erkennt Plattenetiketten und springt zur Platte.
- **WordPress-Admin aufräumen:** Einstellung „ERP-Menüs im wp-admin ausblenden“ – das
  wp-admin zeigt dann nur noch die Website; die Seiten bleiben erreichbar und werden im ERP
  weiter eingebettet.
- Neu: `Erp\Workflow`, `RunFlow` (Zustandsmaschine), `RunRepository`, `Forecast`,
  Tabelle `lw16_runs`, `time_entries.run_id`, Datenbankversion 36.

## [0.20.0] – 2026-10-19

### ERP-Oberfläche: alle Module fein berechtigt, native Seiten, Offline, Subdomain

- **Modulrechte statt Sammelrecht:** Buchhaltung, Reporting, Loyalty, Kasse, Marketing,
  Produktion, Support, Anleitungen und AR-Ansicht haben je ein eigenes Recht
  (`lw16_mod_*`) und lassen sich pro Person vergeben. Wer `manage_lw16` hat, bekommt sie alle
  automatisch (Filter auf `user_has_cap`) – es ist keine Migration nötig, Administratoren
  verlieren nichts. Menü und Seitenaufruf prüfen das Modulrecht (`Menu::page_caps()`).
  Neu in der Navigation: Mailbox (Posteingang, Postfächer verwalten) und AR-Ansicht.
- **Formular- und Ajax-Vorgänge geprüft:** `Erp\ActionMap` ordnet jedem Vorgang
  (`admin-post.php`, `admin-ajax.php`) die feinen Rechte zu, die gleichzeitig nötig sind –
  „Artikel sehen“ reicht nicht mehr zum Speichern. Ein Test verlangt für jeden neu
  eingeführten Vorgang eine Zuordnung oder eine begründete Ausnahme. Damit gelten nun auch
  „Auftragsstatus ändern“, „Aufträge starten und fertigmelden“, „Stammdaten ändern“ und
  „Daten exportieren“ wirklich; kein Recht steht mehr auf „Folgt“.
- **Native Seiten:** Druckfarm (Live-Karten alle 5 s, Fortschritt, AMS-Farben, Kamerabild,
  Vollbild-Anzeige für Monitor/Tablet), Aufträge (Filter, Entwürfe bestätigen) und Versand
  (zu versenden/versendet, DHL-Label erzeugen und stornieren, Lieferschein, Sendungsstand).
  Sie nutzen dieselben Fachklassen wie die klassischen Seiten, die weiter erreichbar und
  gesperrt bleiben („Klassische Ansicht“).
- **Offline-Erfassung:** Ein Service Worker (`/erp/sw.js`) hält die Oberfläche ohne
  Verbindung bereit; Picklisten, zuletzt gescannte Codes und die Navigation bleiben
  lesbar. Buchungen und Entnahmen ohne Verbindung werden vorgemerkt (Anzeige „Offline · n
  vorgemerkt“) und bei Rückkehr der Verbindung der Reihe nach gesendet. Jede Buchung
  trägt eine Kennung (`client_ref`); der Server verbucht sie nur einmal, auch wenn die
  Antwort verloren ging.
- **Subdomain:** `define( 'LW16_ERP_HOST', 'erp.lindenweg16.de' );` in `wp-config.php`
  (Subdomain im Hosting auf dieselbe WordPress-Installation). Auf dieser Adresse liegen
  Oberfläche, wp-admin, Schnittstelle und Dateien auf derselben Herkunft; der Shop bleibt
  auf der Hauptadresse. Hinweis zu `COOKIE_DOMAIN` in der README.
- Tests: ActionMap, Subdomain, Offline-Gegenstücke, Modulrechte; Browsertests mit echtem
  Service Worker, Fake-Kamera und simulierter Schnittstelle.

## [0.19.0] – 2026-10-19

### ERP-Oberfläche: native Werkstatt-Seiten und durchgesetzte Rechte

- **Scannen (neu, nativ):** Code per Kamera (BarcodeDetector, sonst jsQR) oder Handscanner
  lesen; zeigt Lagerplatz-Inhalt bzw. Artikelbestand je Platz und Farbe. Darunter „Bestand
  buchen“ (Zugang/Abgang, Grund, Platz) über die bestehende Schnittstelle `lager/bewegung`.
- **Picklisten (neu, nativ):** offene Listen, Positionen entnehmen oder Artikel scannen (eigene
  Etiketten und fremde Barcodes); Stand frischt alle 30 Sekunden auf.
- **Rechte durchgesetzt:** `lager.buchen` wird jetzt in der Schnittstelle `lager/bewegung`
  geprüft, `verkauf.versand.etikett` beim Erzeugen eines DHL-Etiketts. Neue Rechte
  `lager.scannen` und `verkauf.picken`. Wer vorher nicht in der ERP-Oberfläche eingerichtet
  wurde, behält sein Verhalten (Ableitung aus den alten Betrieb-Rechten); die Vorlage
  „Werkstatt“ enthält Scannen und Buchen, „Packtisch“ Picklisten und Etiketten, aber kein Buchen.
- **Startseite:** Kennzahlen aktualisieren sich jede Minute (nicht im Hintergrund-Tab).
- **App:** Web-App-Manifest unter `/erp/manifest.webmanifest`; mit gesetztem Website-Symbol
  lässt sich die Oberfläche auf Handy und Tablet auf den Startbildschirm legen.
- Tests: Rechte im Code gegen den Katalog geprüft, jede native Seite hat ihren Bildschirm.

## [0.17.0] – 2026-10-19

### Neu: ERP-Oberfläche unter /erp (Prototyp, zweiter Zugang neben wp-admin)

- **Eigene Oberfläche** unter `lindenweg16.de/erp`: Anmeldung mit dem normalen WordPress-Konto,
  Look des Shops, Handy, Tablet und Desktop (Seitenleiste bzw. Tabs unten, Hell/Dunkel,
  Suche mit Strg/⌘ K). Kleine Browser-Anwendung ohne Build-Schritt (`assets/erp/`).
- **Menü aus den Rechten:** Jede Person sieht nur die Seiten, die sie darf. Start zeigt
  Shop-Kennzahlen (WooCommerce), soweit erlaubt.
- **Alle bestehenden Seiten eingebettet** (Verkauf, Fertigung, Lager, Finanzen, Verwaltung,
  dazu Shop-Bestellungen und -Produkte); das wp-admin-Gerüst wird im Rahmen ausgeblendet.
- **Rechte pro Person, fein einstellbar** (Benutzer & Rechte): ~45 Einzelrechte in fünf
  Bereichen, Vorlagen (Werkstatt, Packtisch, Fertigung, Betriebsleitung), Voraussetzungen
  schalten automatisch mit, Vorschau „So sieht die Person das ERP“. Gespeichert am Nutzer
  (`lw16_erp_perms`); die sechs alten Betrieb-Rechte werden nachgeführt, bestehende Nutzer
  behalten ihre bisherigen Möglichkeiten.
- **Schutz:** keine Rechteausweitung (nur eigene Rechte vergebbar), keine Selbstaussperrung,
  Vollzugriff nicht beschneidbar, Änderungen im Protokoll. Plugin-Seiten prüfen das feine
  Recht auch beim direkten Aufruf im wp-admin.
- **Grenzen des Prototyps:** Rechte mit Kennzeichnung „Folgt“ werden gespeichert, aber erst
  von nativen Seiten durchgesetzt; Module hinter „Nur Vollzugriff“ prüfen noch `manage_lw16`.
- Neu: `includes/Erp/` (Permissions, Navigation, Access, Shell, RestApi), Tests
  `ErpPermissionsTest`, `ErpNavigationTest`. Route `lw16/v1/erp/*`.

## [0.18.0] – 2026-10-19

### Neu: Mailbox – ein Postfach für jeden Mitarbeiter

- **Postfächer** (persönlich oder geteilt wie `info@`) unter **Mailbox → Postfächer**,
  für IONOS vorbelegt (`imap.ionos.de:993`, `smtp.ionos.de:587`); Passwörter
  verschlüsselt, „Verbindung testen“ prüft Eingang und Ausgang vor dem Speichern.
- **Lesen:** Abgleich per IMAP alle fünf Minuten und auf Knopfdruck, neueste Mails zuerst,
  Ordner, Suche, Filter (ungelesen, markiert, mir zugewiesen), Verlauf, Anhänge als Download.
  HTML-Mails in einem abgeschotteten Rahmen, fremde Bilder erst nach „Bilder laden“.
- **Schreiben:** Antworten, Allen antworten, Weiterleiten, Anhänge, Entwürfe, Vorschau.
  Die Mail geht **im Layout der Shop-Mails** raus (Logo, Farben, Schriften, Fußzeile des
  Themes) mit Signatur und Zitat; eine Kopie landet im Gesendet-Ordner bei IONOS.
- **Team:** Besitzer, Mitnutzer (nur lesen oder auch senden) und Verwalter; Zuweisung und
  interne Notizen in geteilten Postfächern; Zugriffe auf fremde persönliche Postfächer im
  Protokoll.
- **Shop:** Box „Mails“ an der Bestellung, „Im Shop“ unter der Kundenmail, Mail an den
  Kunden aus der Bestellung.
- **Datenschutz:** Mails erscheinen in der Auskunft (Werkzeuge → Daten exportieren); sie werden
  wegen der Aufbewahrungspflicht nicht gelöscht.
- Neue Tabellen (`DB_VERSION` 35), Hintergrundjob `lw16_mail_sync`, Menü **Mailbox**,
  Anleitung D.20. Einstellungen: Abruf an/aus, Aufbewahrungsfrist beim Abruf, Anhangsgrenze.
- **Theme** (1.2.0): Signatur und Zitat in persönlichen Mails; Zitatzeilen („> …“) werden als
  Zitatblock dargestellt.
- Tests: 52 neue Unit-Tests; Ende-zu-Ende-Tests gegen einen echten Dovecot in
  `tests/integration/`.

## [0.16.0] – 2026-10-19

### Neu: Updates per Knopfdruck aus GitHub

- **WordPress-Update-Funktion:** Plugin und Theme „Lindenweg16“ melden neue Versionen
  aus dem Branch `main` wie jedes andere Plugin – unter Plugins, Design → Themes und
  Dashboard → Aktualisierungen erscheint „Jetzt aktualisieren“. WordPress lädt, entpackt
  und ersetzt selbst; automatische Updates lassen sich wie gewohnt einschalten.
- **Woher:** Version aus `lindenweg16.php` bzw. `block-theme/lindenweg16/style.css` in
  `main`; Paket ist das ZIP des Branches bzw. `block-theme/dist/lindenweg16.zip`. Ein Update
  erscheint nur bei höherer Versionsnummer.
- **Ordnername bleibt:** Der entpackte Ordner wird auf den installierten Namen umbenannt
  (z. B. `woocommerce-erp-main`), damit kein zweites Plugin entsteht.
- **„Jetzt nach Updates suchen“** in der Plugin-Liste fragt GitHub sofort ab (sonst alle
  sechs Stunden); „Erneut prüfen“ unter Dashboard → Aktualisierungen ebenso.
- **„Details ansehen“** zeigt die letzten Einträge dieses Changelogs.
- Klasse `Core\Updater`, Tests in `tests/UpdaterTest.php`.

## [0.15.1] – 2026-10-19

### Geändert

- **E-Mails im Website-Design:** `MailTemplate::wrap_html()` gibt das Layout über den Filter
  `lindenweg16_mail_html` an das Lindenweg16-Block-Theme ab. Warenkorb-Erinnerung,
  Dankeschön, Bewertungsanfrage, Warteliste, Events, Support und Manager-Mails sehen damit
  aus wie die WooCommerce-Mails. Ohne das Theme bleibt das bisherige Layout.
- **Warenkorb-Erinnerung mit Artikelkarte:** `MailTemplate::send()` nimmt Zusatzdaten
  (`$context`) an und reicht sie an den Filter weiter. Die Erinnerung übergibt Bild, Link,
  Menge und aktuellen Preis je Artikel – das Theme zeigt daraus eine Karte wie in der
  Bestellübersicht statt der Textliste. Der Warenkorb-Snapshot speichert jetzt auch die
  Varianten-ID (für Bild und Preis der gewählten Farbe).

## [0.15.0] – 2026-10-09

### Neu: AR-Ansicht „An deiner Wand ansehen“

Mobile Besucher sehen ein Produkt (zum Beispiel den Haster Haken) per AR in
Originalgröße an ihrer eigenen Wand – ohne App.

- **Modul `Modules/ArView/`** mit Metabox, Banner, Shortcode, REST-Endpunkt und Admin-Seite.
- **3D-Modell je Produkt:** Metabox „3D-Modell (AR)“ im WooCommerce-Produkteditor
  (GLB Pflicht, USDZ und Posterbild optional, Schalter „AR-Hinweis auf dieser
  Produktseite anzeigen“), Auswahl über die Mediathek. Ohne Modell erscheint nirgends ein Hinweis.
- **Upload-Typen:** `.glb` (`model/gltf-binary`) und `.usdz` (`model/vnd.usdz+zip`),
  nur für Administratoren; der Dateiinhalt muss zur Endung passen.
- **Hinweis-Banner** (Bottom-Sheet, kein Modal) auf Produktseiten mit Modell und
  aktiviertem Schalter – nur auf AR-fähigen Mobilgeräten (iOS: AR Quick Look,
  Android: WebXR/ARCore). Die gesamte Logik läuft im Browser, der Server gibt nur
  verstecktes Markup aus; die Seiten bleiben cachebar. Erscheint nach der
  eingestellten Verzögerung (Standard 3 s) oder beim ersten Scrollen.
  „Nein“ und Schließen-X sperren den Hinweis für die eingestellte Zeit
  (Standard 7 Tage, nur ein Zeitstempel im localStorage, alle Storage-Zugriffe in
  try/catch); „Ja“ führt auf die AR-Seite (`?produkt=ID`) und unterdrückt den
  Hinweis für die Sitzung.
- **AR-Seite** per Shortcode `[l16_ar_ansicht]`: `<model-viewer>` mit
  `ar-modes="webxr scene-viewer quick-look"`, `ar-placement="wall"`,
  `ar-scale="fixed"`, `camera-controls`, eigener AR-Knopf „An meiner Wand platzieren“,
  Anleitung, Produktname, Preis, „In den Warenkorb“, „Zurück zum Produkt“.
  Fallbacks: Produktauswahl bei fehlender/ungültiger ID, Hinweis „Öffne diese Seite
  auf deinem Smartphone“ samt QR-Code (Schwarz-Weiß) auf dem Rechner.
- **Lokal statt CDN:** model-viewer 4.3.1 und die Schrift Nunito liegen im Plugin
  (`assets/vendor/model-viewer/`, `assets/vendor/nunito/`), geladen als ES-Modul
  nur auf Seiten mit dem Shortcode. Die Nachlade-Orte für Draco/KTX2/Lottie (Google, jsDelivr)
  sind auf das Plugin umgelenkt, damit keine IP-Adresse an Dritte geht –
  Modelle müssen daher **unkomprimiert** als GLB exportiert werden.
- **Verwaltung → AR-Ansicht:** Funktion an/aus, Ziel-Seite, Banner-Texte,
  Sperrdauer (Standard 7), Verzögerung (Standard 3) und eine Auswertung je Produkt:
  Banner gezeigt / Ja / Nein / AR gestartet / Ja-Quote (30 Tage, 90 Tage, gesamt).
- **Anonyme Zähler:** neue Tabelle `lw16_ar_stats` (nur Tag, Produkt, Ereignis,
  Anzahl; `DB_VERSION` 34). Übermittlung per REST (`GET lw16/v1/ar-nonce`,
  `POST lw16/v1/ar-event`, Nonce im Kopf, nie aus dem Cache) – ohne IP, Benutzer- oder Gerätedaten.
- Betriebsanleitung: neuer Abschnitt „AR-Ansicht“ in Teil D (Kapitel D.8) samt
  Fehlerzeilen in D.19; Testcheckliste in `docs/ar-ansicht-testcheckliste.md`.
- Tests: `ArViewOptionsTest`, `ArViewStatsTest`, `ArViewUploadTypesTest`,
  `ArViewViewerTest`, `ArViewAssetsTest`.

### Geändert

- Version auf 0.15.0, Schema-Version auf 34.
