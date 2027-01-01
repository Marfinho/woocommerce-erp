# Changelog

Alle nennenswerten Änderungen am Plugin. Format nach
[Keep a Changelog](https://keepachangelog.com/de/1.1.0/); die Versionsnummer
steht in `lindenweg16.php` (`Version` und `LW16_VERSION`).

Versionen vor 0.120.0 stehen in `docs/changelog-archiv.md`. Noch frühere sind nicht nachgetragen; der Stand davor steht in der Git-Historie
und im Abschnitt „Umsetzungsstand“ der README.

## [0.205.0] – 2027-01-01

### Neu
- Wartet ein Druckauftrag länger als erlaubt, zeigt die Seite der Platte den Grund und den Knopf „Trotzdem starten“. Die Übersicht der Drucker nennt den Grund ebenfalls.

## [0.204.0] – 2026-12-31

### Neu
- Redaktionsplan (Verkauf → Werbung): Reels, Fotos, Karussells und Stories mit Termin planen und freigeben. Das ERP veröffentlicht sie über die Instagram-Schnittstelle und holt die Zahlen ab. Ohne Freigabe im Browser erscheint nichts.
- Datenbank-Stand 89 (Tabelle `redaktion_beitraege`).

## [0.203.2] – 2026-12-30

### Behoben
- Kommissionieren und Packliste zeigen bei Sets die einzelnen Module statt nur der Set-Position. Jedes Modul wird mit seinem Modulcode gescannt. Holzart, Farbe und Schuhhalter-Variante stammen aus der Bestellung.
- Beim Kommissionieren gelten auch Etiketten mit dem Vorsatz `LW16A:` und Links mit Code.

## [0.203.1] – 2026-12-30

### Geändert

- Schuhhalter einheitlich benannt: `M-SHRG` heißt jetzt `M-SHR-SPD`. Die Etikett-Vorgabe für die Verpackung folgt der neuen Artikelnummer.

## [0.203.0] – 2026-12-28

### Neu
- Slicer-Einstellungen: Für das Glätten gibt es vier neue Felder. Materialmenge, Linienabstand, Tempo und Winkel zur Deckschicht lassen sich je Profil, Drucker, Revision und Testdruck einstellen.

### Behoben
- Eine 3MF mit fest eingetragener Schichthöhe überschrieb die Schichthöhe aus dem ERP. Eine solche Datei wurde mit 0,2 mm statt 0,12 mm geslict. Die Platte übernimmt diese Werte nicht mehr.

## [0.202.0] – 2026-12-27

### Neu
- **Kunden-Chat auf der Website** (wie Chatwoot, ohne Fremddienst): Sprechblase für Besucher, Posteingang unter Verkauf → Service → Chat mit Textbausteinen, internen Notizen, Gelesen-Anzeige und Bestellungen zur Adresse. Chat-Zeiten mit Abwesenheitstext, Push, Hinweis auf der Startseite. Ungelesene Antworten gehen nach 3 Minuten per Mail an den Besucher. Chatbot mit festen Antworten (Versand, Montage, eigene Themen) und Bestellstatus bei passender Nummer und Adresse, ohne KI. Ab Werk ausgeschaltet. DSGVO-Auskunft und -Löschung; erledigte Chats werden nach 12 Monaten gelöscht.

## [0.201.0] – 2026-12-24

### Neu

- Claude-Zugang: Claude kann die 3MF einer Revision selbst hochladen. Dafür holt es einen Upload-Link, der einmal und 10 Minuten lang gilt. Aktive Revisionen bleiben gesperrt.

## [0.200.0] – 2026-12-24

### Neu

- Revisionen: Knopf „Als neue Revision kopieren“. Er übernimmt alle Werte und die 3MF.
- Jede Revisionskarte zeigt ihre eigenen Slicer-Werte.

### Geändert

- Die Slicer-Einstellungen der Revision stehen offen oben in der Maske, samt Qualitätsstufe.
- Schichthöhe, Infill, Temperaturen und Co. heißen jetzt „Angaben zur Dokumentation“. Sie ändern das Slicen nicht.

## [0.199.0] – 2026-12-23

### Neu

- Automatik für Erinnerung und 1. Mahnung sowie für DHL-Etiketten. Beides ist ab Werk aus.
- Sammellisten „Service“ und „Bank“.
- Seite „Bestellvorschlag“ je Lieferant.
- „Seit gestern selbst erledigt“ auf der Startseite.

## [0.198.0] – 2026-12-23

### Neu

- Neue ERP-Oberfläche: Menü oben mit Heute, Verkauf, Werkstatt, Produkte und Geld, je Bereich eine Farbe.
- Startseite „Heute“ mit vier Zahlen, sechs Knöpfen und den Gruppen Versenden, Drucker, Montage und Büro.
- Tafel mit Spalten über der Auftragsliste.
- Seite „Automatik“ und Werkstatt-Bildschirm mit großen Knöpfen.

### Geändert

- Alle Seiten sind neu einsortiert. Die Seitenleiste entfällt.
- Hell und dunkel folgen dem Gerät.

## [0.197.0] – 2026-12-23

### Neu

- **Testdruck je Revision:** Im Reiter Revisionen hat jede Revision mit Projekt-3MF den Knopf „Testdruck (1 Stück)“, auch wenn sie nicht aktiv ist. Datei, Material, Farbe, Slicer-Werte und Filamentgewicht kommen aus dieser Revision. Die aktive Revision bleibt unverändert. Der Testdruck einer inaktiven Revision zählt nicht als Menge: kein Nachschub, kein Lagerzugang, keine Ausschussquote. Filament und Druckzeit werden gebucht.

## [0.196.1] – 2026-12-22

### Behoben

- **Keine Platte mehr in Beige statt Weiß:** Die automatische Wahl des AMS-Fachs hielt Beige für Weiß und nahm das erste dieser Fächer. Ein Fach passt jetzt nur noch, wenn seine Farbe keiner anderen Farbe näher ist als der gesuchten. Liegt kein passendes Filament im AMS, hält der Druckauftrag an.

## [0.196.0] – 2026-12-22

### Neu
- **Google-Produktfeed:** `/google-produkte.xml` liefert alle Produkte und Varianten für das Merchant Center, mit Versandkosten, Verfügbarkeit und Lieferdatum. Kontrolle über `GET /lw16/v1/erp/google-feed`.
- **Suchmaschinen (Theme 1.9.26):** Produktdaten nennen Marke, Zustand, Rückgabe und Versand. Startseite, Shop und Kategorien haben sprechende Titel. Übersichtsseiten haben einen Canonical. Die Testseite und die Autorenliste stehen nicht mehr in der Sitemap.

## [0.195.0] – 2026-12-22

### Neu
- **Startseite „Dein Weg“ (Theme 1.9.25):** Die Sets DAILY, GARAGE und FULL STACK stehen direkt unter der Wand als Karten mit Foto, Inhalt, Preis und Knopf. Jede Karte nennt die Ersparnis gegenüber dem Einzelkauf. Das Theme rechnet sie aus den WooCommerce-Preisen und der Stückliste des ERP. Fehlt die Stückliste oder ein Preis, erscheint keine Ersparnis. Der letzte Schritt der Wand nennt die Ersparnis von GARAGE und FULL STACK.

## [0.194.0] – 2026-12-22

### Neu
- **Startseite: Wand-Animation (Theme 1.9.24):** Die Wand ersetzt den bisherigen Hero. Am Anfang steht die fertige Wand mit allen fünf Modulen. Beim Scrollen bleibt die Holzschiene (Basismodul), dann kommen Helmhalter, Brillenhalter, Flaschenhalter, Multifunktionsablage und Schuhhalter einzeln zurück; zum Schluss zeigt die Kamera die ganze Wand. Name, Beschreibung, Preis und Link jedes Moduls kommen aus dem veröffentlichten WooCommerce-Produkt (Slug beginnt mit dem Kürzel, z. B. `bhr-brillenhalter`), der Abschluss verweist auf GARAGE und FULL STACK. Bei „Bewegung reduzieren“ und ohne JavaScript zeigt der Abschnitt die fertige Wand mit einer Modulliste. Die Bilder sind ausgeschnittene Frontalfotos (`assets/images/wand/`).

## [0.193.0] – 2026-12-22

### Geändert
- **Startseite „Dein Weg“ sieht jetzt aus wie der Rest der Seite (Theme 1.9.22):** Statt der eigenen Textboxen zeigt der Abschnitt die normalen Produktkarten mit Foto, Preis und Knopf in derselben Breite wie „Neu aus der Werkstatt“. Gezeigt werden DAILY, GARAGE (hervorgehoben) und FULL STACK statt BASE.

## [0.192.0] – 2026-12-22

### Behoben

- **Update wurde nach dem Merge bis zu 6 Stunden nicht gefunden.** GitHub hält Dateien bei `raw.githubusercontent.com` 5 Minuten im Zwischenspeicher. Wer in dieser Zeit „Jetzt nach Updates suchen“ drückte, bekam den alten Stand und der Updater merkte ihn sich 6 Stunden. Der Updater hängt jetzt einen wechselnden Parameter an die Adresse und umgeht so den Zwischenspeicher.

## [0.191.0] – 2026-12-22

### Behoben

- **Theme-Update wurde in WordPress nicht angezeigt.** Der Updater meldet das Theme nur, wenn die Version in `style.css` steigt. Die Startseiten- und SEO-Änderungen der letzten Versionen ließen sie bei 1.9.20 stehen. Das Theme steht jetzt auf 1.9.21 und das ZIP ist neu gebaut.
- Die CI prüft jetzt: Ändert ein Pull Request Dateien unter `block-theme/lindenweg16/`, muss die Theme-Version steigen.

## [0.190.0] – 2026-12-22

### Geändert
- **Startseite: Abschnitt „Dein Weg: klein anfangen, wachsen“ mit den Stufen BASE, GARAGE (hervorgehoben) und FULL STACK:** Er steht im bestehenden Design direkt unter der Vertrauensleiste. Namen, Preise und Links kommen aus den WooCommerce-Produkten. Der Hauptknopf im Hero führt zum FULL-STACK-Set („FULL STACK für 94 €“, Preis aus WooCommerce). Der Sticker „Lagerware in 48 h“ im Hero heißt jetzt „Modular erweiterbar“, weil nicht alle Sets vorrätig sind. Die Texte von „So einfach geht’s“ und der FAQ beschreiben die echte Montage (zwei Wandanker, Stange einklicken). Der GARAGE-Einstieg über dem Hero ist entfallen. Theme-Update nötig (neues Theme-ZIP). Eine als Seite angelegte Startseite behält ihren Inhalt: Dort „Startseite als Seite anlegen“ neu ausführen.

## [0.189.2] – 2026-12-22

### Neu
- **Offene Kontaktanfragen auf der Startseite:** Solange eine Anfrage aus dem Kontaktformular nicht als erledigt markiert ist, steht sie auf der Startseite in der Karte Hinweise („2 Kontaktanfragen offen“, mit Namen) und führt zu **Verkauf → Kunden → Kontaktanfragen**. Nur mit dem Recht „Kontaktanfragen“; an der Wand erscheint sie nicht.

## [0.189.1] – 2026-12-22

### Behoben
- **Zeitzone:** WordPress lief auf UTC, daher zeigte das ERP alle Uhrzeiten 1 bis 2 Stunden zu früh. Das Update stellt die Zeitzone einmal auf Europe/Berlin, wenn noch keine gesetzt ist. Eine von Hand gewählte Zeitzone bleibt unverändert. Bereits gespeicherte Zeitstempel bleiben unverändert (UTC); neue Einträge nutzen die Ortszeit. Belegdaten und die GoBD-Hash-Ketten ändern sich nicht.

## [0.189.0] – 2026-12-22

### Neu
- **Qualitätsstufe „Fein“ je Artikel (z. B. Schuhhalter mit Überhängen):** In der Revision (Weitere Druckeinstellungen → Qualitätsstufe) lässt sich „Fein (Überhänge)“ wählen. Artikel einer Stufe kommen auf eigene Platten, auch bei „Platten berechnen“ und beim automatischen Planen; gemischte Platten kippen so nicht. Die Stufe „Fein“ slict mit 0,12 mm (ca. 60 % mehr Druckzeit).
- **Eigene Slicer-Einstellungen je Artikel (Produktakte → Revision → „Eigene Slicer-Einstellungen“):** Schichthöhe, Wände, Stützen, Tempo an Überhängen u. a. lassen sich je Revision setzen. Leere Felder nehmen den Wert aus Profil, Drucker und Stufe. Artikel mit unterschiedlichen Werten kommen auf eigene Platten.
- **Testdruck mit neuen Einstellungen:** In der Revision legt „Testdruck (1 Stück) mit diesen Einstellungen“ eine Platte mit einem Stück an. Die Werte gelten auch ungespeichert, die Platte wird geslict und startet nach den üblichen Regeln. Beim Melden entscheidest du, ob das Stück Gut oder Ausschuss ist.
- **Einstellungen je Stufe (Produktion → Drucker → Bambu-Lab-Drucker → Slicing-Profile → Qualitätsstufen):** Schichthöhe, Stützen, Tempo an Überhängen (vier Stufen), Brückentempo, Z-Contouring, Nahtposition u. a. Die Stufe gewinnt gegen Profil und Drucker.

### Technisch
- Neue Spalte `article_revisions.print_quality` (DB_VERSION 87), Spalte `article_revisions.slicer_settings` (JSON), Klasse `Nesting\PlateQuality`, Option `lw16_slicing_quality_settings`.
- Neue Routen `GET/POST /erp/bambu/slicing/qualitaet/{stufe}/einstellungen` und `POST /erp/produkte/{id}/testdruck`.

## [0.188.0] – 2026-12-22

### Geändert
- **Startseite auf das GARAGE-Set ausgerichtet:** Der Einstieg ganz oben heißt jetzt „Helm, Schuhe, Zubehör. Alles an einem Platz.“ mit zwei Knöpfen (GARAGE-Set ansehen, Alle Sets ansehen). Darunter zeigt der neue Abschnitt „Dein Weg: klein anfangen, wachsen“ die Stufen BASE, GARAGE (hervorgehoben) und FULL STACK. Namen, Preise und Links kommen aus den WooCommerce-Produkten. Es gibt keinen Lagerhinweis und keine Lieferfrist. Theme-Update nötig (neues Theme-ZIP).

## [0.187.0] – 2026-12-22

### Neu
- **SEO für alle Produkte:** Jedes Produkt hat im Bearbeiten-Bildschirm das Feld „SEO (Suchergebnis)“ mit Meta-Titel, Meta-Beschreibung und Fokus-Keyword. Das Theme (1.9.20) gibt Titel und Beschreibung auf der Produktseite aus; ohne Eintrag gilt wie bisher die Kurzbeschreibung.
- Neue Route `POST /erp/seo/produkte` (Recht „Artikel bearbeiten“): setzt SEO-Felder, Kurz- und Langtexte, Schlagwörter, Bild-Alt-Texte und die Beschreibung der Warengruppen für GARAGE, FULL STACK, DAILY, BASE, BSM, alle Module und den Gutschein. Ohne `anwenden: true` ist es eine Trockenübung. Die Texte machen keine Aussage zu Lager oder Lieferfrist.

## [0.186.0] – 2026-12-22

### Neu
- **Rhythmus der Druck-Automatik (Workflow-Einstellungen → „Bedarf prüfen alle … Stunden“, Standard 24, 0 = laufend):** Neue Platten entstehen nur aus dem Bedarf der letzten Prüfung. Neuer Bedarf dazwischen wartet auf die nächste Prüfung (Qualität vor Tempo, volle Platten). Slicen und Start bei „Platte frei“ laufen unverändert; sie nehmen die nächste Platte aus dem festgehaltenen Bedarf. Beim Ändern des Werts prüft das ERP sofort neu. Die Zeitfenster zum Plattenwechsel bleiben unberührt.

## [0.185.0] – 2026-12-22

### Neu
- **Slicer-Einstellungen je Drucker (Produktion → Drucker → Bambu-Lab-Drucker → Slicing-Profile):** Jeder Drucker hat eigene Slicer-Einstellungen. Sie gewinnen gegen die Einstellungen des Slicing-Profils und gelten für Platten, die ab jetzt geslict werden. Neue Felder (auch je Profil): Glätten, Nahtposition und Tempo der Außenwand. Adaptive Schichthöhe fehlt, weil OrcaSlicer 2.4.2 sie nicht als Profilwert kennt. Der Slicing-Worker braucht kein Update.

## [0.184.0] – 2026-12-22

### Neu
- **Lager-Etiketten drucken automatisch:** In Lager → Bestand und Lager → Plätze heißt der Knopf jetzt „Etikett drucken“. Das Etikett geht in die Druck-Warteschlange, und der Etikettendrucker (Pi „haster-print“) druckt es ohne Browser-Druckdialog. „Etiketten aller Artikel drucken“ und „Alle Etiketten drucken“ legen je Etikett einen Auftrag an. Steht kein Etikettendrucker in den Einstellungen, bleibt das PDF.
- Neue Route `POST /erp/etiketten/drucken` (Recht „Etikettendrucker“, Felder `was` = articles oder bins, `code` optional).

## [0.183.0] – 2026-12-21

### Neu
- **Etiketten für Lagerware (Lager → Bestand):** Jede Artikelkarte hat den Knopf „Etikett“ (PDF mit Name, Artikelnummer und QR-Code, Format DK-11201). Über der Liste druckt „Etiketten aller Artikel mit QR-Code (PDF)“ einen Bogen für alle aktiven Artikel. Der Code ist derselbe wie im Scan-Code. Bisher gab es das nur in der klassischen Ansicht.

## [0.182.0] – 2026-12-21

### Neu
- **Spule scannen (Lager → Material):** Neue Karte „Spule scannen“. Das Spulen-Etikett scannen (Handscanner, Kamera oder tippen), Drucker und AMS-Fach wählen, „Spule öffnen und einsetzen“ tippen. Die Spule gilt danach als in Benutzung und ist dem Fach zugeordnet, wie auf der Karte „Rolle im AMS-Fach“. Eine andere Spule im Fach wird gelöst. Es wird nichts gebucht.
- Dieselbe Fach-Auswahl steht auch bei jeder offenen Spule unter „Scannen“.
- Neue Route `POST /erp/material/spule-einlegen` (Rechte „Material“ und „Lager buchen“).

## [0.181.0] – 2026-12-21

### Neu
- **Rolle im AMS-Fach (Lager → Material):** Neue Karte mit allen Bambu-Druckern und ihren AMS-Fächern. Je Fach wählst du die Rolle, die dort steckt, oder „keine Rolle“. Laut AMS (Material, Farbe, Restmenge) steht daneben. Die Zuordnung braucht der Druckjob, um auf die eingesetzte Rolle zu buchen, und die AMS-Warnung, um die Restmenge zu vergleichen. Sie bucht nichts. Passt das Material nicht, gibt es einen Hinweis, keine Sperre.
- Neue Routen `GET/POST /erp/material/ams` (Rechte „Material“ und „Lager buchen“ zum Ändern).

## [0.180.0] – 2026-12-21

### Neu
- **Fehldruck in der Ist-Meldung:** Haken „Fehldruck“ mit Grund (erste Schicht, Spaghetti, von Hand abgebrochen, Sonstiges) und Fortschritt beim Abbruch. Abgebucht wird nur der Anteil (Plattengramm × Fortschritt %, Fortschritt vom Bambu-Auftrag, in der Meldung überschreibbar; unbekannt = voll). Meldet der Drucker den Fehlschlag, ist der Haken vorbelegt.
- **AMS-Vergleich an der Rolle:** Weicht der rechnerische Rest um mehr als die Warnschwelle (Einstellung unter Material → Rollen, Standard 20 Prozentpunkte) von der AMS-Anzeige ab, zeigt die Rolle einen Hinweis. Die AMS-Anzeige bucht nichts. Dafür kann eine Rolle einem AMS-Fach zugeordnet werden (`ams_printer`, `ams_tray_id`; beim Melden mit gescannter Rolle automatisch, per REST `einsetzen` mit `ams_printer`/`ams_tray`).

### Geändert
- **Gramm aus der geslicten Platte:** Die Ist-Meldung bucht das Plattengewicht aus `slice_info.config` der Druckdatei (inkl. Spülung, Brim, Stützen), verteilt nach Bauteilgewicht auf die Positionen (auch Nesting-Platten); ohne Datei wie bisher Revisionsgewicht × Teile. Beim Druckstart wird die Menge als Reservierung an der Platte gemerkt (`reserved_g`).
- **Buchung auf die eingesetzte Rolle:** Druckjobs speichern Rolle, AMS-Fach, geplante und Ist-Gramm, Buchungsart und Fortschritt. Ohne gescannte Rolle gilt die Rolle im AMS-Fach des Auftrags, sonst die bisherige Chargenlogik. Überverbrauch wird nicht mehr gekappt, sondern als Differenz an der Rolle und in der Meldung gezeigt.
- **Wiegen mit Bestätigung:** „Wiegen“ zeigt erst den Vorschlag (Waage, rechnerisch, Abweichung); übernommen wird nur nach Bestätigung.
- Schema 86: neue Spalten an `print_jobs`, `filament_rolls`, `bambu_jobs`, `runs`. Bestehende Buchungen bleiben unverändert (ohne `actual_g` gilt weiter Revisionsgewicht × Teile).

## [0.179.0] – 2026-12-21

### Verbessert
- **Pausierte Druckzeit zählt nicht mehr als Druckzeit:** Meldet der Drucker „Pause“ (oder einen Fehlercode bei laufendem Druck), läuft eine Pausenuhr (`Erp\PauseClock`). Die Pausenzeit fließt nicht in die Ist-Dauer des Bambu-Auftrags, die Druckzeit der Platte (Soll gegen Ist, Druckjournal, Maschinenkosten, Betriebsstunden, Wartungsintervall) und die Laufzeit der Drucke ohne Auftrag ein. Die Platte zeigt „Druckzeit“ ohne Pausen und „pausiert“, solange der Druck steht. Wird ein Druck in der Pause abgebrochen, endet die Pause mit dem Druckende.
- Restzeit: Bei Pause stößt die Restzeit keine Vorab-Planung der nächsten Platte mehr an, und die Nachtschicht nennt kein Druckende, sondern „pausiert – Ende offen“.
- Neue Spalten: `runs.print_paused_s`/`print_pause_at`, `bambu_jobs.paused_s`/`pause_at`, `bambu_printers.pause_s`/`pause_since` (DB_VERSION 85). Bereits abgeschlossene Läufe bleiben unverändert (keine Datenmigration).

## [0.178.0] – 2026-12-21

### Behoben
- **Produktseite variabler Sets (GARAGE, DAILY, FULL STACK, BASE):** Die Elternseite zeigte „Zurzeit nicht auf Lager – lieferbar in ca. 3 Tagen“ und die Warteliste, während die gewählte Variante „Wird für dich gefertigt“ sagte. `ForecastHooks::made_to_order()` fragt bei variablen Produkten jetzt die veröffentlichten Varianten: Ist eine ohne Bestand bestellbar, gilt ein Text („Wird für dich gefertigt – Versand in ca. N Tagen“) und die Warteliste entfällt. Ohne bestellbare Variante bleibt alles wie bisher.
- Chip „Kostenloser Versand ab 40 €“ nennt jetzt „in DE“, wenn nur die Zone Deutschland eine kostenlose Versandart hat (Österreich hat sie nicht). Neue Funktion `lindenweg16_free_shipping_countries()` liest die Länder aus den WooCommerce-Zonen.
- Mini-Cart-/Warenkorb-Balken „Noch X € bis zum kostenlosen Versand“ erscheint nur, wenn die Lieferadresse in einem Land mit kostenloser Versandart liegt (heute nur Deutschland).

### Neu
- Startseite: Abschnitt „Alles für deine nächste Ausfahrt. An einem Platz.“ mit Button „GARAGE-Set ansehen“ ganz oben. Preis und Bild kommen aus dem WooCommerce-Produkt `garage`; fehlt es, erscheint der Abschnitt nicht.
- Produktseite: Hinweis „Nicht im Lieferumfang: die abgebildete Sportausrüstung“.

## [0.177.0] – 2026-12-21

### Neu
- **Eigenes Kontaktformular:** Shortcode `[lw16_kontakt]` ersetzt später das WPForms-Formular. Pflichtfelder Name, E-Mail, Nachricht und die Einwilligung mit Link zur Datenschutzerklärung. Spam-Schutz ohne Fremddienst: Köderfeld, Mindestzeit, höchstens 2 Links, 5 Einsendungen je Stunde und Adresse. Jede Anfrage steht im ERP unter **Verkauf → Kontaktanfragen** (neu, erledigt, löschen) und geht als Mail an die Firmenadresse, mit Antwortadresse des Absenders. Die DSGVO-Löschung entfernt Anfragen einer Adresse. Neue Tabelle `kontaktanfragen`. Die Seite „Kontakt“ nutzt weiter WPForms, bis das Formular dort eingesetzt wird.

## [0.176.0] – 2026-12-21

### Neu
- **Shop-Mails über ein ERP-Postfach:** Neue Seite **Verkauf → Newsletter → Shop-Mails**. Alle Mails über `wp_mail()` (Bestellmails, Passwort-Reset, Rechnungen, Mahnungen, Kontaktformular) senden auf Wunsch über den SMTP-Zugang eines ERP-Postfachs. Das Passwort steht nur dort, nicht doppelt. Mit Verbindungstest, Testmail (zeigt den Weg) und Liste der letzten 50 Mails mit Fehlertext. Ausgeschaltet oder bei nicht lesbarem Postfach ändert sich nichts. Gewinnt vor WP Mail SMTP und dem Newsletter-Schalter „Auch für alle anderen Mails nutzen“. Vorbereitung, um WP Mail SMTP zu entfernen.

## [0.175.0] – 2026-12-21

### Verbessert
- **Druckerfehler im Klartext und als Benachrichtigung:** Statt „Fehlercode 50364422“ zeigen Druckfarm, Produktion und Druckerliste jetzt den Fehler als Text (aus Bambus deutscher Fehlerliste, einmal pro Woche geholt; bei unbekanntem Code Bereich und HMS-Nummer wie 0300-8006). Meldet ein Drucker einen neuen Fehler, kommt einmal eine Push-Meldung „Fehler am Drucker …“ (Meldungsart „Drucker meldet einen Fehler“, jede Person schaltet sie unter Benachrichtigungen selbst ein).

## [0.174.0] – 2026-12-21

### Neu
- Startseite, Karte „Drucker“: Je Drucker eine Zeile mit dem nächsten Druck oder dem Grund, warum nichts startet (Fehlercode, Pause, offline, Wartung überfällig, Platte nicht frei gemeldet). Die Arbeitslisten-Antwort enthält dafür `druck_auto` (`PrinterReadiness::summary`).

## [0.173.0] – 2026-12-21

### Neu
- Slicen erst, wenn der Drucker druckbereit ist (`PrinterReadiness::slice_gate`, `AutoPlanner::run`): Eine Platte wird nur noch angeordnet und geslict, wenn der Drucker gesund ist und die Platte frei gemeldet ist oder der Druck in höchstens 15 Minuten endet (Einstellung „Vorlauf“). Der Bedarf wird unmittelbar davor neu gerechnet, damit die Platte voll wird. Je Drucker liegt höchstens eine Platte bereit; Gruppen mit Auftragsbedarf kommen zuerst. Vorher: bis zu 4 offene automatische Platten auf Vorrat.
- „Platte frei“ stößt die Planung im Hintergrund an (Cron-Ereignis `lw16_auto_plan_printer`); die Bridge-Abfrage stößt sie gedrosselt (alle 5 Minuten) an, wenn kein Job bereitliegt. Der Grund, warum ein Drucker keine Platte bekommt, steht in der Option `lw16_auto_plan_wait`.
- Schalter „Erst slicen, wenn der Drucker druckbereit ist“ und „Automatischer Start“ in den Workflow-Einstellungen; ausgeschaltet gilt das alte Vorratsplanen.

## [0.172.0] – 2026-12-21

### Neu
- Automatischer Start am Drucker mit Sicherheitsprüfung (`Erp\PrinterReadiness`): Nach „Platte frei“ startet nichts, wenn der Drucker offline ist, pausiert, einen Fehlercode meldet (zum Beispiel 50364419) oder eine Wartung überfällig ist (Düsentausch, wöchentlich, monatlich, jährlich; „noch nie erfasst“ sperrt nicht). Ein Abbruch am Display (50348044) sperrt nicht. Wartende Jobs älter als 24 Stunden starten nicht von selbst. In den Workflow-Einstellungen gibt es dafür den Schalter „Automatischer Start“ und das Stundenlimit. Der Sperrgrund wird je Drucker gemerkt (Option `lw16_auto_start_block`).

## [0.171.2] – 2026-12-21

### Behoben
- EÜR als PDF: Die Ausgaben zeigten die Erlöse mit, im Dezember den Marktverkauf (270 €) zusätzlich unter „Ausgaben“. Das PDF listet jetzt die Ausgaben nach Gruppe und abziehbar, wie die Monatsübersicht und die EÜR-Seite. Der Gewinn war nie betroffen.
- EÜR als PDF: Die Belege fehlten, weil nur JPEG-Fotos eingebettet wurden und alle vorhandenen Belegdateien PDFs sind. Das PDF enthält jetzt eine Belegliste (Nummer, Datum, Händler, Konto, Betrag, Verbleib) und hängt PDF-, JPEG- und PNG-Belege als nummerierte Anlagen an. Stornierte und noch nicht festgeschriebene Belege fehlen, wie in der EÜR.
- Rückfallkette, damit kein Beleg still fehlt: 1. Die Datei wird direkt eingebettet. 2. Kann die freie FPDI-Fassung sie nicht lesen (PDF ab 1.5, Verschlüsselung nur mit Besitzerkennwort), wandeln qpdf, dann Ghostscript, dann Imagick sie um, soweit der Server sie hat (Anlage „umgewandelt“). 3. Sonst liefert der Export ein ZIP mit dem EÜR-PDF und den Originalen unter `belege-nicht-eingebettet/`. Die Belegliste nennt zu jeder Ausnahme den Grund: „im ZIP“ (nicht lesbar, beschädigt, zu groß zum Einbetten über 15 MB oder 40 Megapixel), „FEHLT“ (Datei auf dem Server weg oder leer) und „NICHT enthalten“ (auch fürs ZIP zu groß, Grenzen 25 MB je Datei und 40 MB gesamt). Ein Ghostscript-Lauf mit Fehlertext zählt nie als Erfolg, sonst stünde eine leere Seite im PDF.

### Geändert
- Neue mitgelieferte Bibliotheken unter `lib/`: FPDI 2.6.12 (MIT) und FPDF 1.9.0 (frei nutzbar). Sie laden nur beim PDF-Export, es braucht kein Composer zur Laufzeit.

## [0.171.1] – 2026-12-21

### Geändert
- Zahlen, „Betrieb heute“: Die Kachel „Umsatz (Monat)“ zeigt jetzt dieselben Einnahmen wie die Monatsübersicht und die EÜR: Shop, bezahlte Aufträge ohne Shop-Bestellung, Kasse (Marktkasse) und sonstige Einnahmen, jeweils nach Zahltag. Vorher fehlte die Kasse, im Dezember zeigte die Kachel 25 € statt 295 €. Dasselbe gilt für die Zeile „Laufendes Jahr“ und die Karte auf dem Buchhaltungs-Dashboard. Die Beschriftung nennt die Regel. Kasse und Aufträge zählen weiter nur einmal.

## [0.171.0] – 2026-12-21

### Geändert
- Startseite: einheitlich aufgebaut. Oben die Kennzahlen als kleine Pillen, darunter untereinander die Karten Aufträge, Drucker, Montage, Kalender und Hinweise. Jede Karte hat Titel, Knopf rechts und wenige Zeilen.
- „Produktion“ heißt auf der Startseite jetzt „Drucker“. „Dein Nächstes“ (Platte rüsten oder melden) steht in dieser Karte.
- Montage zeigt die ersten 3 Aufträge und „+ n weitere“. Wartung und fehlende Artikel stehen als Hinweise ganz unten. Letzte Bestellungen stehen in der Karte Aufträge.
- Alle Knöpfe und Rechte bleiben gleich. Am Handy steht alles in einer Spalte.

## [0.170.0] – 2026-12-21

### Neu
- Lager, Zwei-Spalten-Ansicht: Die rechte Spalte zeigt zum gewählten Artikel mehr Details (Bild, Status, Preis, Gewicht, Standardplatz, Soll, Mindestbestand, Nachproduktion, Stückliste, Verwendung in Sets, Notiz, letzte 5 Bewegungen).

### Geändert
- Kassenartikel (Nummer „K-…“) erscheinen nicht mehr in der Lagerliste, der Inventur, dem Lagerwert und der Buchungsauswahl im Lager. Kasse und Buchhaltung bleiben unverändert.

## [0.169.3] – 2026-12-21

### Geändert

- Kapazität: Der Rechner „Vorschau für eine Woche“ ist entfallen. Die Seite zeigt nur noch den Auslastungsverlauf. Die Rechenroute bleibt bestehen.
- Die alte Seite „Produktion“ (Produktionsmodul, ohne Daten) steht nicht mehr unter Produktion → Plan und Board, sondern im Profilmenü.

## [0.169.2] – 2026-12-21

### Behoben

- Workflow-Planung: Artikel mit Sollbestand bekommen keine Hochrechnung mehr zusätzlich. Der Sollbestand ist der Puffer. Vorher ergab Sollbestand 5 plus Ø 0,1 je Woche den Bedarf 6 (Basismodul Buche).
- Wechselplanung: Ein Wechsel genau am Ende des Zeitfensters (nach Puffer) zählt als möglich, nicht erst im nächsten Fenster.
- Wechselplanung: Bis 8 Platten (40320 Reihenfolgen) werden alle Reihenfolgen durchgerechnet. Vorher nur bis 7; darüber lag das Ergebnis im Schnitt 80 min, schlimmstenfalls 583 min über dem Optimum.
- Nachtschicht: Das Material der Platte muss zum Fach passen. „PC“ passt nicht mehr auf „PCTG“, „PLA“ passt weiter auf „PLA+“.
- Hinweis zur Startzeit zeigt bei Feierabend kurz nach Mitternacht „23:00“ statt „-1:00“.
- Nachbestell-Mail: Der Durchschnitt heißt „im Schnitt“ statt „zuletzt“.

## [0.169.1] – 2026-12-21

### Behoben

- Tagesplan: Das Wochenbudget der Druckstunden (netto je Drucker aus den Kalkulationsannahmen) gilt jetzt auch im Tagesplan. Vorher plante er bis zu 19 h je Tag und Drucker, bei 65 h netto also rund doppelt so viel.
- Tagesplan: Nachts wird höchstens eine Platte je Drucker gewechselt. Die Handarbeit wird auf 7 statt 5 Tage je Woche verteilt, passend zu den 7 geplanten Tagen.
- Tagesplan: Ohne Drucker entsteht kein Plan mehr (vorher wurde mit einem Drucker gerechnet).
- Kapazität: Bei 0 Druckern und vorhandenem Bedarf steht die Auslastung auf „rot“ statt „grün“.
- Soll gegen Ist: Teile ohne Verkaufspreis (Module, Zwischenprodukte) zeigen keine Marge mehr. Vorher stand bei allen „Verlust“.

## [0.169.0] – 2026-12-21

### Neu
- **OCR-Worker für Belege:** Ein Docker-Container auf dem Unraid-Server liest Fotos und gescannte PDFs mit PaddleOCR (PP-OCRv5, Deutsch). Er läuft ohne Cloud und ohne offenen Port: Er fragt das ERP selbst ab (`lw16-ocr/v1`, eigenes Token, Abfrage 5 bis 30 Sekunden). Dateien: `raspberry-pi/ocr_worker.py`, `ocr-worker.Dockerfile`, `docker-compose.ocr-worker.yml`, `.env.ocr.example`.
- **Belege lesen mit Worker:** Beim Hochladen füllt die schnelle Erkennung wie bisher sofort vor. Ist der Worker erreichbar, entsteht zusätzlich ein Auftrag. Sein Ergebnis verbessert Betrag, Datum, Händler, Nummer, MwSt-Satz und Konto, aber nur Felder, die noch nicht geändert wurden. Ist der Worker aus, gilt die bisherige Erkennung (`BelegRegeln`, `PdfText`, `BelegOcr`, Browser-Rückfall).
- **Knopf „OCR-Worker“** in Buchhaltung, Belege: zeigt, ob der Worker erreichbar ist, und erzeugt das Token (nur einmal sichtbar, gespeichert wird nur die Prüfsumme).
- Die Datei eines Auftrags wird gelöscht, sobald der Text da ist oder der Auftrag scheitert. Offene Aufträge verfallen nach 2 Stunden.
- **Fertig für Unraid:** GitHub baut das Image (`ghcr.io/marfinho/lw16-ocr-worker`, Workflow `ocr-worker-image.yml`, prüft vor dem Veröffentlichen die Erkennung an einem deutschen Test-Beleg). Dazu eine Unraid-Vorlage `unraid/lw16-ocr-worker.xml` mit zwei Feldern (Shop-Adresse, Token). Kein Git und keine `.env` auf dem Server.
- Betriebsanleitung: Abschnitt „OCR-Worker für Belege“ in Kapitel D.20.

## [0.168.0] – 2026-12-21

### Neu
- **Belegerkennung lernt pro Händler:** Beim Speichern eines Belegs aus Foto oder PDF merkt sich das ERP je Händler die Stichwörter vor Betrag, Datum und Rechnungsnummer sowie das gewählte Konto. Der Händler wird an Name, USt-IdNr. oder Webadresse erkannt. Ab dem zweiten Beleg desselben Händlers gelten diese Stichwörter vor den allgemeinen Regeln (Hinweis im Formular). Der Belegtext wird nicht gespeichert, es braucht keinen KI-Dienst. Neue Tabelle `beleg_lernen` (DB-Version 83). Unter der Belegliste zeigt „Gelernte Händler“ die Profile; ein Profil lässt sich löschen.

## [0.167.0] – 2026-12-21

### Neu
- **E-Rechnung im PDF wird beim Beleg-Upload gelesen:** Enthält ein PDF eine eingebettete E-Rechnung (ZUGFeRD, Factur-X, XRechnung), übernimmt „Beleg erfassen“ Händler, Betrag, Datum und Rechnungsnummer daraus, dazu das Konto aus früheren Belegen oder den Regeln. Ohne E-Rechnung greift die bisherige Erkennung (Textschicht, OCR). Die Hinweis­meldung nennt als Quelle „E-Rechnung“. Kapitel D.10.

### Behoben
- **E-Rechnung in komprimierten PDF-Strömen:** Der E-Rechnungs-Import fand die XML nur im Klartext. Er entpackt jetzt auch komprimierte (FlateDecode) Ströme.
- **E-Rechnung ohne Felder:** Bei CII-Dateien mit `rsm:`-Präfix wertete der Import das gültige XML als „leer“ und las keinen Händler, Betrag und kein Datum. Er prüft jetzt auf einen echten Lesefehler.

## [0.166.1] – 2026-12-21

### Geändert
- Dashboard „Heute“: Die Produktionskarte ist eine aufgeräumte Tabelle mit getrennten Spalten. Der laufende
  Druck ist hinterlegt und zeigt einen Fortschrittsbalken, die Restzeit und die ungefähre Fertig-Uhrzeit. Der
  Zustand steht als farbiges Etikett da, der Inhalt gedämpft unter der Plattennummer, und der nächste Schritt
  ist ein Knopf zur Platte. Die Spalten „Blockade“ und „Termin“ erscheinen nur, wenn eine Zeile etwas darin hat.
  Leere Karten (etwa „Aufträge“) schrumpfen auf eine Zeile.
- Die Produktionszeilen der Schnittstelle liefern zusätzlich `state`, `schritt_kurz`, `fortschritt`, `rest`
  und `fertig_um`.

## [0.166.0] – 2026-12-20

### Geändert
- **Belegerkennung genauer:** Der Händler wird zuerst an bekannten Namen erkannt (Bambu Lab, IONOS, Amazon, DHL, Baumärkte u. a.), danach an einer Zeile mit Rechtsform (GmbH, UG …). Eigene Anschrift, Adress- und Kontaktzeilen zählen nicht mehr. Der Betrag nimmt Gesamt-, Brutto- und Zahlbetrag vor Netto- und Zwischensumme. Das Datum nimmt das Rechnungsdatum vor Fälligkeit und Lieferung und liest auch „20. Dezember 2026“.
- **Konto wird vorgeschlagen:** Das Konto kommt aus früheren Belegen desselben Händlers, sonst aus Regeln (Filament 3000, Hosting und Software 4965, Porto 4910, Verpackung 4710, Druck und Werbung 4600, Werkzeug 4985). Der Vorschlag steht als Hinweis im Formular und ist zu prüfen.

## [0.165.3] – 2026-12-20

### Geändert
- **Kontenauswahl im Beleg vervollständigt:** Sonstige Erträge (Konten 2600–2794, z. B. Zinsen, Schadenersatz) zählen jetzt als Einnahmen statt als Ausgaben. Neu beschriftet mit Hinweis: 3000 Roh-, Hilfs- und Betriebsstoffe (Filament), 4710 Verpackungsmaterial, 4730 Ausgangsfrachten (Versand an Kunden), 4800 Reparaturen Maschinen, 4964 Lizenzen. Die Konten 4700–4799 stehen in der eigenen Gruppe „Kosten der Warenabgabe“.

## [0.165.2] – 2026-12-20

### Behoben
- **Versandmonitor: Link „Sendung aktualisieren“:** Der Link nutzte die WordPress-Nonce-Funktion für Adressen und lieferte „&#038;“ in der Adresse. Er baut die Adresse jetzt ohne diese Kodierung. Der Test `ErpDownloadLinkTest` ist wieder grün.

## [0.165.0] – 2026-12-20

### Neu
- **Buchungen, Löhne und Support als Zweispalten-Ansicht:** In der Buchhaltung (Rechnungen, Kasse, Buchungen, Dauerbuchungen) erscheinen die Details einer Zeile ab 1000 px rechts statt im Fenster. Bei „Löhne & Protokoll“ steht links die Personenliste, rechts Lohn, Zeit und Protokoll der gewählten Person. Im Support steht links die Anfrage, rechts Antwort, Gutschrift und Status.

## [0.164.0] – 2026-12-20

### Neu
- **Belege als Zweispalten-Ansicht:** Ab 1000 px Breite steht links die Belegliste, rechts der gewählte Beleg mit allen Angaben und Aktionen (statt eines Fensters). Klick oder J/K wählt, Suche und Filter bleiben darüber. Schmal öffnet der Beleg wie bisher als Fenster.

## [0.163.0] – 2026-12-20

### Neu
- **Bank als Zweispalten-Ansicht:** Die Umsatzliste zeigt ab 1000 px Breite links die kompakten Umsätze (Name, Betrag, Status) und rechts den gewählten Umsatz mit Vorschlägen, „Andere wählen“, „Ohne Zuordnung“ und „Lösen“.

## [0.162.0] – 2026-12-20

### Neu
- **Fertigung als Zweispalten-Ansicht:** Druckjournal, Drucker (Geräte), Chargen in der Qualität und die offenen Druckaufträge zeigen ab 1000 px Breite links eine kompakte Liste und rechts die gewählte Karte mit allen Aktionen (Stornieren, Wartung, Akte, Weiter …). Klick oder J/K wählt.

## [0.161.0] – 2026-12-20

### Neu
- **Lager, Bestand als Zweispalten-Ansicht:** Ab 1000 px Breite steht links die kompakte Artikelliste, rechts die gewählte Karte mit Buchen, Soll und Journal. Klick oder J/K wählt. Suche und Filter bleiben darüber.

## [0.160.0] – 2026-12-20

### Geändert
- Die automatische Zweispalten-Ansicht gilt auch für Listen, die auf WooCommerce-Bestellungen verweisen.

## [0.159.0] – 2026-12-20

### Neu
- **Zweispalten-Ansicht für weitere Listen:** Listen, deren Zeilen auf einen Händler, eine Shop-Bestellung, eine Kampagne oder eine Montage verweisen (z. B. Mahnwesen, Nachkauf, Reklamationen), zeigen ab 1000 px Breite links die Liste und rechts sofort das Detail. J/K wählt, ein Klick öffnet rechts. Schmale Bildschirme bleiben unverändert.

## [0.158.0] – 2026-12-20

### Neu
- ERP, Kontakte / B2B: Zweispalten-Ansicht ab 1000 px Breite. Links die Kontakte (fällige Wiedervorlagen
  zuerst), rechts die Akte des gewählten Kontakts. Tasten: E Stammdaten ändern, P Preisliste, A ganze Seite,
  J/K wechselt den Kontakt. Auf dem Handy bleibt die Liste einspaltig.

## [0.157.0] – 2026-12-20

### Neu
- ERP, Versandmonitor: jetzt eine eigene ERP-Seite statt der eingebetteten wp-admin-Seite, mit
  Zweispalten-Ansicht ab 1000 px Breite. Links alle Sendungen (Labels und Tracking-Cache je Sendungsnummer
  zusammengeführt, Filter Alle/Auffällig/Aktiv/Storniert), rechts Auffälligkeiten, Label-Angaben und
  Ereignisverlauf. Tasten: O Bestellung, C Nummer kopieren, D bei DHL verfolgen, R Status jetzt abrufen
  (wie bisher nur mit Produktionsrecht und DHL-Schlüssel), J/K wechselt die Sendung. Die Rechte und die Daten
  sind dieselben wie auf der alten Seite (`ShippingMonitor`); neu ist die Schnittstelle
  `GET /lw16/v1/erp/versandmonitor` (nur Anzeige). Die klassische Seite bleibt unter wp-admin erreichbar.

## [0.156.0] – 2026-12-20

### Neu
- ERP, Versand: Zweispalten-Ansicht ab 1000 px Breite. Links alle Bestellungen nach Schritt (mit
  „Lagergang starten“ und den Sammel-Knöpfen), rechts die gewählte Bestellung mit allen Aktionen.
  Tasten je Schritt: K Kommissionieren, M Lagergang-Vormerkung, R Lagergang starten, P Packliste,
  V Versendet, D Lieferschein. J/K wechselt die Bestellung. Auf dem Handy bleiben die Spalten.

## [0.155.0] – 2026-12-20

### Neu
- ERP, Picklisten: Zweispalten-Ansicht ab 1000 px Breite. Links alle offenen Listen, rechts die gewählte
  mit Scanfeld und Positionen. Tasten: E (nächste Position entnehmen), S (Scanfeld), C (Kamera); J/K
  wechselt die Liste. Auf dem Handy bleibt alles wie bisher.
- ERP: Tasten, die schneller als 40 ms aufeinander folgen (Handscanner), lösen keine Kürzel mehr aus.

## [0.154.0] – 2026-12-20

### Neu
- ERP, Aufträge: Zweispalten-Ansicht ab 1000 px Breite wie bei den Shop-Bestellungen. Links die Liste,
  rechts der gewählte Auftrag mit Aktionsleiste (B Bestätigen, R Rechnung schreiben, S Stornieren,
  O Shop-Bestellung). Bei Shop-Aufträgen steht die Bestellung mit Positionen und Adressen gleich darunter.
  Auf dem Handy bleibt die Liste einspaltig.

## [0.153.0] – 2026-12-20

### Neu
- ERP, Shop-Bestellungen: Zweispalten-Ansicht ab 1000 px Breite. Links die Liste, rechts die gewählte
  Bestellung mit Positionen, Erstatten, Status und Notizen. `J`/`K` oder Klick wechselt die Bestellung;
  eine Aktionsleiste zeigt die Tasten V (Versand/Akte), E (Erstatten), S (Status), N (Notiz), A (ganze
  Seite) und O (WooCommerce). Auf dem Handy bleibt die Liste einspaltig.

## [0.152.0] – 2026-12-20

### Neu
- ERP: neuer Cockpit-Look (Variante „2B“). Das ERP startet dunkel mit blauem Akzent, schmaler Seitenleiste
  nur mit Symbolen, kleineren Rundungen, dichteren Listen und Zahlen in Monospace. Die helle Ansicht
  bleibt über das Profilmenü wählbar.
- ERP: Tastatur-Kürzel. `G`, dann ein Buchstabe, springt in einen Platz (H, V, F, L, Z, W, M); `J`/`K`
  wählen eine Zeile in Listen, `Enter` öffnet sie, `/` öffnet die Suche, `?` zeigt alle Kürzel. Die
  Buchstaben stehen an den Symbolen der Seitenleiste und in der Suche.

## [0.151.2] – 2026-12-20

### Behoben
- Drucke starteten nach dem Update auf 0.150 nicht mehr automatisch. Seit 0.150 holt die Bridge einen
  Druck nur mit einer einmaligen Freigabe „Platte frei“ ab. Drucker, die beim Update schon als frei
  markiert waren, hatten keine solche Freigabe, und der Knopf „Platte ist frei“ erschien nicht, weil
  die Anzeige „frei“ sagte. Das Update reicht die fehlende Freigabe jetzt einmal nach (genau eine je
  Drucker), danach startet der wartende Druck.

## [0.151.1] – 2026-12-20

### Behoben
- Planung: „Platten berechnen“ brach mit vielen Teilen nach 30 Sekunden mit einem kritischen Fehler
  ab. Die Gegenprobe mit der konvexen Hülle hatte ihr Zeitbudget erst nach einem ganzen Durchlauf
  geprüft. Sie hat jetzt eine harte Grenze von 8 Sekunden, auch mitten im Lauf. Reißt sie, gilt die
  Anordnung nach dem echten Umriss, die vorher schon fertig ist. Bei mehr als 20 Teilen fordert die
  Berechnung außerdem bis zu 120 Sekunden PHP-Laufzeit an, soweit der Hoster das erlaubt.

## [0.151.0] – 2026-12-20

### Neu
- Lager → Bestand: Abschnitt „Sets aus Modulen“ unter der Bestandsliste. Jedes aktive Set mit der
  Lagerführung „Aus Modulen“ steht dort mit der Zahl, die sich aus den freien Modulen packen lässt
  (dieselbe Rechnung wie der Shop-Bestand), mit den Modulen und dem knappsten Modul als Engpass.
  Vorher standen diese Sets gar nicht im Lager, außer durch alte Buchungen mit „0 im Lager“.

### Geändert
- Sets „aus Modulen“ ohne eigenen Bestand erscheinen nicht mehr mit „0 im Lager“ in der Bestandsliste.

## [0.150.1] – 2026-12-20

### Behoben
- Nach dem Update werden die Reservierungen offener Altaufträge erst nachgerechnet, wenn WooCommerce
  bereit ist. Vorher lief das zu früh, schrieb bei jedem Aufruf einen kritischen Logeintrag und gelang nie.
  Schlägt es fehl, gibt es eine Stunde Pause bis zum nächsten Versuch.
- Fehlmenge melden, Teilversand und Retoure in der Auftragsakte brachen mit einem schweren Fehler ab
  (fehlende Klassenverweise).
- Fehlmenge: Ist der Rest woanders frei, sagt die Meldung das jetzt, statt „wartet auf Teile“ zu melden.
- Ein zweiter Klick auf „Versendet“ meldet „schon als versendet gemeldet“ statt eines Konflikts.
- Ein neues Label nach einer unklaren DHL-Antwort wird mit dem Hinweis abgelehnt, erst abzugleichen.
- Automatische Picklisten werden beim Kommissionieren oder Abschließen der Bestellung erledigt und
  bleiben nicht mehr „offen“ stehen.
- Blockaden in der Produktionsliste sind mit „·“ getrennt. Die Arbeitslisten auf „Heute“ nutzen die
  volle Breite, und breite Tabellen laufen nicht mehr aus der Karte.
- Betriebsanleitung: Kapitelverweise ohne Link, die durch die neuen Kapitel A.4, A.5 und B.9 bis B.11
  verrutscht waren, zeigen wieder auf das richtige Kapitel.

## [0.150.0] – 2026-12-19

### Neu: Zukauf und Ausnahmen (Etappe 5)
- **Zukauf mit Auftragsbezug:** „Bestellt ✓“ an einer Karte „für Auftrag …“ merkt die Kundenaufträge an der Lieferantenbestellung (`purchases.order_ids`). **Liefertermin pflegbar** (Einkauf → Unterwegs, `POST /erp/einkauf/{id}/termin`) und als erwartete Verfügbarkeit am Auftrag sichtbar.
- **Teilwareneingänge:** jeder Eingang einer Bestellposition steht als eigene Zeile (`lw16_purchase_receipts`), die Restmenge bleibt offen; jeder Eingang läuft über `StockRepository::book` und damit über die Zuteilung (`OrderIntake`).
- **Auftragsakte:** Block „Lieferantenbestellungen für diesen Auftrag“ mit Bestellung, Termin und den Teilmengen.
- **Verspätung als Blockade:** Termin überschritten und Ware offen → Arbeitsliste „Aufträge“ zeigt „Lieferung #… ist … Tage überfällig“.
- **Teillieferung (nur Ausnahme):** Akte → „Teilweise versenden“: Positionen und Mengen wählen, Gewicht, Label (zweites über „weiteres Label“). Lagerabgang nur für das Versendete (`WooIntegration::book_partial`), der Rest bleibt reserviert, auf der Pickliste und offen; abgeschlossen ist der Auftrag erst, wenn alles versendet ist. Die Rechnung bleibt eine Gesamtrechnung beim Abschluss (keine Doppelrechnung); eine Teilrechnung je Sendung gibt es nicht.
- **Retoure am Auftrag:** je Position Menge und Prüfung (zurück ins Lager / Ausschuss), je Position ein Fall unter „Reklamationen“ mit Wareneingang (Zugang → Zuteilung greift). Die Gutschrift bleibt im Fall; keine neue Buchhaltung.
- **Aufräumen (E14):** Pickweg des Lager-Hubs (`Lager\Picklisten`: Auftrags- und Sammellisten, Bestellbox) legt nur noch Listen an, wenn der Hub eingeschaltet ist (Standard aus); `Inventory\PickListGenerator` ist stillgelegt (Option `lw16_inventory_pickweg` / Filter `lw16_inventory_pickweg_aktiv`). Bestehende Daten bleiben unverändert.
- Datenbank 82: `purchases.order_ids`, Tabelle `purchase_receipts`.
- Etikettendruck, Druck-Warteschlange und Pi-Client unverändert.

## [0.149.0] – 2026-12-19

### Neu: Plattenfreigabe und Einbuchung (Etappe 4)
- **„Platte frei“ ist eine einmalige Freigabe.** Jede Meldung legt eine Freigabe je Drucker an (`lw16_bambu_bed_releases`); der Claim der Bridge verbraucht sie in einem bedingten UPDATE. Ohne unverbrauchte Freigabe gibt es keinen Job. Doppelklick, doppelter Claim und wiederholter Request verbrauchen nichts doppelt; endet ein Job vor dem gemeldeten Druckstart (Upload-Abbruch), wird die Freigabe nicht zurückgegeben. Das alte Feld `bed_clear` bleibt als abgeleitete Anzeige. Die Bridge selbst ist unverändert.
- **Fehlgeschlagene Drucke** zählen nicht mehr als „in Arbeit“: der Restbedarf wird sofort neu gerechnet. Die Platte bleibt bis zur Ist-Meldung (0 gut) offen.
- **Ist-Meldung** (Gut/Ausschuss je Position) stößt die Neuberechnung des Restbedarfs an, auch ohne gebuchte Gutteile. Danach verteilt die Zuteilung den Zugang an wartende Aufträge.
- **Arbeitsliste „Produktion“:** Restzeit und Fortschritt beim Druck, „klären“ bei unklarem Ausgang, Hinweis bei fehlgeschlagenem Druck.
- **Abnahmeunterlage** `docs/konzept/abnahme-produktion.md` für den ersten echten Druck auf `x1c_1`.

### Behoben
- **Farben getrennt:** Der Bedarf eines Artikels in mehreren Farben wird nicht mehr gemeinsam in der Farbe der Revision gedruckt. Je Drucker und Farbe entsteht eine eigene Platte (eine Platte = ein Filament).

## [0.148.0] – 2026-12-19

### Neu: Automatische Nachproduktion (Etappe 3)
- **Mindestbestand** an jedem Sollbestand (Lager → Bestand → Soll). Lagerbedarf entsteht nur, wenn der freie Bestand darunter fällt oder ein Auftrag Teile braucht, und füllt dann bis zum Sollbestand auf. Leer/0 = Sollbestand wie bisher.
- **Bedarfszeile je Artikel/Farbe** (`lw16_supply_demand`): Auftragsmenge, Lagermenge, brutto, geplant, laufend, netto; wird überschrieben statt ergänzt. Neuberechnung nach jeder Bestands- und Auftragsänderung (am Ende der Anfrage) und stündlich. Platten der Werkstatt, Bambu-Warteschlange und Bambu-Aufträge werden abgezogen: keine Doppelplanung.
- **Druckstammdaten** in der Produktakte: kompatible Drucker, fehlende Angaben (Datei, Material, Profil, Teile je Platte, Drucker) und aktueller Bedarf.
- **Automatisch planen:** Bei Netto > 0 werden Platten dynamisch angeordnet, freigegeben und zum Slicen eingereiht. Auftragsmenge und Lagermenge laufen bis auf die Platte; Platten „gibt Kunden frei“ kommen vor „füllt auf“. Einstellungen: Schalter (Standard an) und Obergrenze offener automatischer Platten (Standard 4).
- **Arbeitsliste „Produktion“:** Inhalt, Priorität mit betroffenen Aufträgen, Zustand, nächster Schritt und Blockade je Platte; nicht planbare Artikel erscheinen mit ihrer Blockade.
- Datenbank 80: `stock_targets.min_qty`, Tabelle `supply_demand`, `runs.origin`.
- Etikettendruck, Druck-Warteschlange und Pi-Client unverändert.

## [0.147.0] – 2026-12-19

### Neu: Fehlteile, Fehlmengen, Zuteilung und Storno (Etappe 2)
- **Wartet auf Teile mit konkretem Bedarf:** Arbeitsliste und Akte nennen Teil, Farbe, Menge und die erwartete Verfügbarkeit – aus dem Plattenplan (Druck), dem Liefertermin offener Lieferantenbestellungen (Zukauf) oder offenen Fertigungsaufträgen (Montage). Ohne Quelle: „nicht eingeplant“. Mehrere Wartende teilen sich die Zugänge nach Vorrang (E6).
- **Zukauf → Einkauf (E13):** Fehlende Zukaufartikel erscheinen unter „Bestellen“ mit „für Auftrag …“.
- **Fehlmenge beim Picken:** Ist je Zeile melden; die fehlende Menge wird als Korrektur vom Lagerplatz gebucht (Bezug zur Bestellung), die Reservierung neu verteilt (andere Aufträge verlieren nichts), der Auftrag geht zurück auf pickbereit oder wartet auf Teile; der Restbedarf läuft in Planung und Einkauf. Regel „mindestens eine Zeile unter Soll“ aus dem Lager-Hub übernommen.
- **Zuteilung beim Wareneingang:** Jede Zubuchung ins Lager (Ist-Meldung Druck, Fertigmeldung Montage, Wareneingang Einkauf) verteilt am Ende der Anfrage neu nach Vorrang; vollständig versorgte Aufträge werden von selbst pickbereit (Notiz in der Bestellung).
- **Storno:** vor dem Picken Reservierung frei und Pickliste verfällt; nach dem Picken Klärfall mit der Aufgabe „Zurücklegen“ und Rückbuchung des Lagerabgangs. Geplante Platten bleiben und zählen als Lagermenge. „Geklärt“ / „Ware zurückgelegt“ schließt den Klärfall.
- **Änderung nach Pickbeginn** (erste Position gescannt oder Auftrag übernommen) wird nie still umgeschrieben, sondern Klärfall; „Geklärt“ baut die Pickliste neu.
- Neue Routen `auftrag/{id}/fehlmenge` und `auftrag/{id}/geklaert`; Hook `lw16_betrieb_stock_booked` trägt jetzt Menge und Ort mit.
- Etikettendruck und Druck-Warteschlange unverändert.

## [0.146.0] – 2026-12-19

### Neu: Versand aus der Auftragsakte (Etappe 1b)
- **Versand vorbereiten:** Versandart (Standard je Land in den Einstellungen), Karton (aus der Kartonliste, automatisch nach Inhalt) und Gewicht (Artikel + Karton) vorbelegt und änderbar; Label und Ablage über den gesicherten Weg. DHL-Ablehnung setzt *Label-Fehler*, unklare Antwort *Label unklar*. Kartonmaße gehen an die DHL.
- **Mit DHL abgleichen** für unklare Labels (Abfrage nach der Referenz; ohne eindeutige Antwort bleibt der manuelle Weg „Freigeben“).
- **Als versendet markieren:** Person, Zeitpunkt, Tracking; Abschluss, Rechnung, Tracking-Mail wie bisher. Ein Label allein schließt nichts ab.
- Etikettendruck und Druck-Warteschlange unverändert.

### Behoben (Review von 1a)
- Bestehende Reservierungen werden auf den tatsächlichen Bestand gekappt, nachrangige Aufträge verlieren zuerst.
- Gesunkener Bedarf und stornierte Aufträge verlassen die Reservierungstabelle (immer speichern).
- Snapshot wird atomar geschrieben; fehlgeschlagener Eintrag hinterlässt keinen Teil-Snapshot.
- Geänderte Positionen vor dem Picken erneuern Snapshot und Reservierung, danach `klären`.
- Altaufträge aus der JSON-Zeit werden einmal nachgerechnet.

## [0.145.0] – 2026-12-19

### Neu: Auftragsablauf mit einer Zustandsregel (Etappe 1a)
- **Snapshot beim Eingang:** Die aufgelösten Zeilen eines Auftrags (Artikel, Farbe, Menge, Herkunft Set/Einzeln, Stand der Stücklisten) liegen in `lw16_order_lines`. Reservierung, Pickliste, Bedarf und Versandgewicht lesen nur noch diese Zeilen; Altaufträge werden beim ersten Zugriff nachgezogen.
- **Reservierung in eigener Tabelle** (`lw16_order_reservations`, bisher JSON in einer Option; wird beim ersten Zugriff übernommen). Vorrang: bezahlt vor unbezahlt, dann nach Eingang, dazu „Vorziehen“ je Auftrag. Unbezahlte Vorkasse gibt nach 7 Tagen frei (Filter `lw16_erp_vorkasse_tage`) und der Auftrag geht auf „Klären“. Die Auftragsakte zeigt je Artikel und Farbe physisch / reserviert / frei.
- **`OrderFlow::state()`** ist die einzige Zustandsregel; Heute, Versandliste, Akte und Stapel nutzen sie. Heute beginnt mit den Arbeitslisten „Aufträge“ und „Produktion“ (nächster Schritt, Zuständigkeit, Blockade, Termin), alle offenen Aufträge ohne Stichprobe.
- **Übernehmen** (Person, Zeitpunkt) und **Pickliste** mit Soll/gepickt/Rest in der Auftragsakte. **Kein Picken vor Vollständigkeit.**
- **Montage/Prüfung vor Versand:** Merkmal je Artikel; ohne Pflege gelten Konfigurator-Haken als montagepflichtig, je Auftrag abschaltbar.
- Etikettendruck bleibt unverändert. Datenbank 79 (`order_lines`, `order_reservations`, `order_flow`, zwei Artikelspalten).

## [0.144.0] – 2026-12-19

### Behoben: Mengenfehler im Bedarf
- Der Sollbestand wurde gegen den Bestand gerechnet und danach wurde der Bestand noch einmal abgezogen; es fehlten Teile. Jetzt gilt je Artikel **und Farbe**: Auftragsbedarf = max(0, Aufträge − Bestand), Lagerbedarf = max(0, Soll − max(0, Bestand − Aufträge)), Netto = Brutto − geplant − laufend. Die Bedarfszeilen weisen Auftrags- und Lagermenge getrennt aus. Bestand einer Farbe deckt keine andere.

### Behoben: Doppelte DHL-Sendung
- Vor dem DHL-Aufruf legt das ERP einen Eintrag `angefragt` mit eindeutigem Schlüssel Bestellung-Paketnummer an (zugleich DHL-Referenz). Doppelklick und Stapel scheitern an diesem Schlüssel. Klare Ablehnung gibt den Eintrag frei; fehlende oder unlesbare Antwort setzt `unklar` und sperrt ein neues Label, bis der Versuch in der Versandliste freigegeben wird. Datenbank 78 (Spalten `status`, `status_info`, `ref_key`).

### Behoben: Arbeitslisten ohne Stichprobe
- Aufgaben „Bestellung bearbeiten“ und die Versandliste lasen nur die ersten 8 bzw. 100 Bestellungen. Jetzt laufen Zählung, Reihenfolge (älteste zuerst) und die Kennzahlen offen / ältester / überfällig über alle offenen Bestellungen; die Versandliste blättert seitenweise, Stapelaktionen erfassen alle.

## [0.143.0] – 2026-12-19

### Neu: Druckorientierung speichern
- Die gewählte Auflagefläche oder die von Hand eingestellten Kippwinkel lassen sich für die Projekt-3MF der aktiven Artikelrevision speichern. Neue Druckpläne laden diese Orientierung automatisch.

### Neu: Z-Contouring pro Slicing-Profil
- In den Slicer-Einstellungen lässt sich Z-Contouring für OrcaSlicer ein- oder ausschalten. Ohne ERP-Vorgabe gilt das hinterlegte Prozessprofil.

## [0.142.0] – 2026-12-17

### Neu: Druckteile in der Planung kippen
- Im Dialog „Plan freigeben“ lässt sich je Artikelzeile die Auflagefläche im 3D-Modell anklicken oder die Drucklage über X- und Y-Winkel eingeben. Die Plattenvorschau und die erzeugte 3MF verwenden die gekippte Form.

## [0.141.0] – 2026-12-17

### Neu: Mystery-Rabatt für Warenkorb-Erinnerungen
- Die Mail kündigt den Mystery-Rabatt an. Über ihren Link werden im Shop einmalig 5 bis 10 Prozent aktiviert. Der Wert bleibt für denselben Warenkorb gespeichert.
- Auf einem anderen Gerät lässt sich der verlinkte Warenkorb nach Bestätigung wiederherstellen, sofern der dortige Warenkorb leer ist.

## [0.140.1] – 2026-12-16

### Geändert: Produktionsworkflow
- Montageaufträge zeigen ihre automatisch erzeugte Materialliste direkt beim Auftrag; Entnahmen lassen sich dort abhaken.
- Werkstatt zeigt anstehende und laufende Platten mit Druckfortschritt. Die Detailplanung öffnet sich über „Planung“.
- Kundenbedarfe zeigen die zugehörigen Bestellnummern. Die Mengen ergeben sich aus dem bestehenden Bedarfsplan; sie reservieren keinen Bestand pro Auftrag.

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

