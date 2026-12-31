# -*- coding: utf-8 -*-
"""Schaubilder der Betriebsanleitung.

Jedes Kapitel von docs/betriebsanleitung.html beginnt mit einem Schaubild: Was
passiert, in Kürze. Darunter erklärt der Text, wie es im Einzelnen funktioniert.
Die Schaubilder stehen nicht von Hand im HTML, sondern hier; `python3
docs/anleitung.py sync` schreibt sie zwischen die Marker
`<!-- schaubild:KAPITEL -->` … `<!-- /schaubild:KAPITEL -->`, und das CI prüft,
dass beides übereinstimmt.

Schreibweise eines Schritts: du(titel, text) | erp(…) | ext(…) | warn(…) | ok(…)
    du    – das tust du (Farbe Gold)
    erp   – das macht das ERP von selbst (Grün)
    ext   – passiert außerhalb: Drucker, Bank, Post, Lieferant (Blau)
    warn  – Ausnahme, Pflicht, Vorsicht (Rot)
    ok    – Ergebnis (Grau)
Ein dritter Wert ist optional: eine Liste kurzer Unterpunkte.

Schlüssel: die Kennung des Kapitels (`prod-workflow`) oder `Kennung|Text der
Zwischenüberschrift` für ein Schaubild unter einem h3.
"""

from html import escape


def _s(kind):
    def f(titel, text='', alt=None):
        return (kind, titel, text, alt or [])
    return f


du, erp, ext, warn, ok = _s('du'), _s('erp'), _s('ext'), _s('warn'), _s('ok')

LEGENDE = {
    'du': 'Das tust du',
    'erp': 'Das macht das ERP',
    'ext': 'Außerhalb (Drucker, Bank, Post, Lieferant)',
    'warn': 'Pflicht oder Ausnahme',
    'ok': 'Ergebnis',
}

S = {}


def sb(key, titel, *schritte, hinweis=''):
    S[key] = {'titel': titel, 'schritte': list(schritte), 'hinweis': hinweis}


def svg(key, titel, markup, hinweis=''):
    S[key] = {'titel': titel, 'svg': markup, 'hinweis': hinweis}


# ---------------------------------------------------------------- Einstieg
sb('wer', 'Welche Anleitung ist meine?',
   du('Deine Aufgabe', 'Was machst du den ganzen Tag?'),
   erp('Dein Rechteprofil', 'bestimmt, was du im ERP siehst', ['Werkstatt / Fertigung', 'Packtisch', 'Betriebsleitung', 'Vollzugriff']),
   du('Den Teil lesen', 'die anderen musst du nicht kennen', ['A Produktion: drucken, montieren', 'B Versand: picken, packen', 'C Personal: Zeit, Rechte, Löhne', 'D Administration: einrichten, Geld']),
   ok('Du findest dich zurecht', 'jeder Teil beginnt mit dem Weg dorthin'))

sb('oberflaeche', 'Der Weg zu jeder Seite',
   du('Anmelden', 'Adresse der Website + /erp'),
   erp('Fünf Bereiche oben', 'Heute · Verkauf · Werkstatt · Produkte · Geld', ['sichtbar je nach Rechten']),
   du('Ansicht wählen', 'unter dem Menü'),
   du('Knopf wählen', 'falls die Ansicht mehrere Seiten hat'),
   ok('Seite offen', 'Weg in der Anleitung: Bereich → Ansicht → Seite'),
   hinweis='Abkürzung: Strg+K (Mac ⌘+K) öffnet die Seitensuche.')

sb('touren', 'Eine Tour: das ERP zeigt es dir',
   du('Tour starten', 'Vorschlag unten rechts, Mehr → Geführte Touren oder Anleitungen'),
   erp('Markiert ein Element', 'alles andere wird abgedunkelt, daneben die Erklärung'),
   du('Weiter oder selbst klicken', '„Jetzt du“: die Tour wartet auf deinen Klick'),
   warn('Nur gezeigt', 'Label und „Versendet“ bleiben in der Tour gesperrt'),
   ok('Tour erledigt', 'gilt für dich auf jedem Gerät, neu starten jederzeit'),
   hinweis='Esc bricht ab. Wechselst du die Seite, pausiert die Tour und wartet auf dich.')

sb('grundregeln', 'Fünf Sätze, die für alle gelten',
   erp('Nichts wird gelöscht', 'Fehler werden storniert, beides bleibt stehen'),
   erp('Bestand = Summe aller Bewegungen', 'es gibt kein Feld zum Verstellen'),
   erp('Berechnetes wird nie gespeichert', 'jede Zahl entsteht bei jedem Aufruf neu'),
   erp('Jede Eingabe wird geprüft', 'die Meldung sagt in ganzen Sätzen, was fehlt'),
   du('Im Zweifel erfassen', 'eine Buchung mit Bemerkung schlägt keine Buchung'))

# ---------------------------------------------------------------- Teil A
sb('prod-anmelden', 'Anmelden und ankommen',
   du('Adresse öffnen', 'lindenweg16.de/erp'),
   ext('WordPress-Anmeldung', 'Benutzername und Passwort'),
   du('„Angemeldet bleiben“?', 'nur am eigenen Rechner', ['ohne Haken: trotzdem mindestens 14 Tage']),
   erp('Landet auf „Heute“', 'dein Menü oben, je nach Rechteprofil'),
   ok('Werkstatt', 'der Bereich, den du am meisten brauchst'))

sb('prod-heute', 'Was „Heute“ für dich zusammenträgt',
   erp('Liest alle Seiten', 'Aufträge, Drucker, Montage, Büro'),
   erp('Zeigt vier Zahlen', 'Aufträge, Restdruckzeit, Umsatz, Kontostand'),
   erp('Sortiert die Aufgaben', 'Versenden, Drucker, Montage, Büro'),
   du('Knopf drücken', 'führt direkt zur richtigen Seite'),
   ok('Erledigt = Zeile weg', 'steht dort nichts, ist nichts zu tun'))

sb('prod-heute|Automatik: was das ERP von selbst tut', 'Du wählst je Ablauf, wer handelt',
   du('„Mehr → Automatik“', 'je Ablauf ein Schalter'),
   du('Von selbst oder ich selbst', 'jederzeit änderbar'),
   erp('Plant, startet, druckt Etikett', 'nur die Abläufe auf „Von selbst“'),
   ok('Du machst Handgriffe', 'zum Beispiel die Platte frei räumen'))

sb('prod-heute|Der Überblick am Morgen aufs Handy', 'Vom offenen Punkt zur Benachrichtigung',
   erp('Sammelt alle offenen Punkte', 'Heute-Karten plus Mahnungen, Angebote, Reklamationen, Support …', ['nur was du laut Rechten bearbeiten darfst']),
   erp('Morgens ab 7 Uhr', 'einmal am Tag, nur wenn etwas offen ist'),
   ext('Benachrichtigung aufs Handy', '„Heute: 7 offene Punkte“ mit den ersten Punkten'),
   du('Antippen', 'öffnet die Seite „Überblick“ in der App'),
   ok('Jeder Punkt führt hin', 'Tipp auf die Zeile → die richtige Seite'))

sb('prod-heute|Wenn etwas fehlt: Platte planen', 'Vom Fehlbestand zur Karte „Platte planen“',
   erp('Lager unter Soll', 'oder ein Artikel ist bestellt und nicht da', ['abzüglich Bestand und dem, was schon auf Platten steckt']),
   warn('Kassenprodukte?', 'in der Kasse angelegte Produkte zählen nicht mit', ['Schalter in den Workflow-Einstellungen']),
   erp('Karte auf „Heute“', '„3 Artikel fehlen – Platten planen“, getrennt nach Drucken und Montage'),
   du('Zum Workflow', 'Plan aus dem Bedarf freigeben'),
   ok('Karte weg', 'sobald die Menge auf einer Platte oder in einem Auftrag steckt'))

sb('prod-workflow', 'Vom Bedarf zur Platte zum Bestand',
   erp('Bedarf', 'aus Bestellungen, Sollbestand, Stückliste', ['abzüglich Lager und laufender Arbeit']),
   du('Plan freigeben', 'Artikel, Menge, Drucker wählen', ['Platten berechnen', 'Etiketten + Slicen anhaken']),
   erp('Freigegeben', 'Platten stehen bereit, Etiketten gedruckt, Datei geslict'),
   du('Rüsten ▶', 'Material einlegen, Platte frei bestätigen'),
   ext('Im Druck', 'Drucker meldet Fortschritt und Zeit'),
   du('Ist melden', 'Gut, Ausschuss, Rolle, Lagerplatz'),
   ok('Eingelagert', 'Bestand ↑, Charge, Filament ↓, Ausschuss → Bedarf'))

sb('prod-workflow|Schritt 2: Rüsten, drucken, melden', 'Der Weg einer Platte – und wo Zeit gemessen wird',
   du('Rüsten starten ▶', 'Rüstzeit läuft', ['Pause / Weiter möglich', 'Pause zählt nicht']),
   ext('Druck läuft', 'Start und Ende kommen vom Drucker'),
   warn('Warten', 'freigegeben → Rüsten und Druck fertig → gemeldet: wird getrennt sichtbar'),
   du('Druck fertig ▶', 'oder direkt Ist-Menge melden'),
   ok('Drei Zeiten je Platte', 'Rüsten (Handarbeit) · Druck (Maschine) · Warten'))

sb('prod-workflow|Schritt 3: Die Menge melden', 'Was beim „Melden und einlagern“ passiert',
   du('Zählen', 'Gut und Ausschuss'),
   warn('Ausschuss?', 'dann ist eine Fehlerursache Pflicht'),
   du('Rolle + Platz prüfen', 'Spule scannen, Lagerplatz wählen'),
   erp('Bucht in einem Rutsch', 'alles zusammen oder gar nichts', ['Lagerzugang der guten Teile', 'Charge für die Rückverfolgung', 'Filament von der Rolle ab', 'Kleinteile verbraucht', 'Zeiten → Soll gegen Ist', 'Ausschuss → zurück in den Bedarf']),
   ok('Erledigt', 'Bestätigung zeigt, was gebucht wurde'))

sb('prod-bedarf', 'Woraus „Fehlt“ entsteht',
   erp('Bedarf', 'offene Bestellungen + Sollbestand + Stückliste', ['optional: Wunschliste']),
   erp('minus Bestand', 'was im Regal liegt'),
   erp('minus in Arbeit', 'Platten und Aufträge unterwegs'),
   ok('Fehlt', 'die Zahl, die zählt'),
   du('Arbeite von oben nach unten', 'drucken → Workflow · montieren → Auftrag · bestellen → Einkauf'))

sb('prod-auftrag', 'Ein Fertigungsauftrag von Anfang bis Ende',
   du('Neuer Auftrag', 'Art, Artikel, Stück, Farbe'),
   erp('Materialliste', 'sofort gerechnet, noch nichts gebucht'),
   du('Starten', 'offen → läuft', ['Uhr läuft', 'zählt als „in Arbeit“']),
   du('Pausieren', 'wenn etwas dazwischenkommt, Zeit summiert sich'),
   du('Fertigmelden', 'tatsächliche Menge eintragen'),
   ok('Gebucht', 'Material ab, Sets zu, Zeit am Auftrag'))

sb('prod-drucken', 'Einen Druck von Hand nachtragen',
   du('Formular füllen', 'Drucker, Artikel, Farbe, Charge, Teile, Zeit'),
   warn('Ausschuss?', 'weniger gut als geplant → Fehlerursache Pflicht'),
   erp('Prüft und bucht', 'alles in einem Schritt', ['Lagerzugang', 'Charge', 'Filament', 'Kleinteile', 'Betriebsstunden', 'Ausschussquote']),
   du('Falsch gebucht?', 'Stornieren mit Begründung – es gibt keinen Löschknopf'),
   ok('Gegenbuchung', 'der Job bleibt sichtbar, der Bestand stimmt wieder'))

sb('prod-handy', 'Am Drucker mit dem Handy buchen',
   du('QR-Aufkleber scannen', 'oder /betrieb-erfassen/'),
   erp('Drucker und Artikel vorbelegt', 'meistens stimmt es schon'),
   du('− / + für Teile in Ordnung', 'bei Ausschuss: Ursache'),
   du('Großer Knopf „Buchen“', ''),
   ext('Kein Netz?', 'Buchung wartet im Browser und wird später gesendet'),
   ok('Server bestätigt', 'erst dann verschwindet sie aus der Warteschlange'))

sb('prod-montage', 'Ein Set montieren und fertigmelden',
   du('Auftrag suchen', 'unter Material steht, was du brauchst'),
   du('Material holen', 'Lagerplätze stehen auf den Etiketten'),
   du('Starten', 'die Uhr läuft mit'),
   du('Zusammenbauen', ''),
   warn('Echte Menge eintragen', 'nicht die geplante – sonst entsteht Bestand, den es nicht gibt'),
   erp('Fertigmelden bucht', 'Material ab · Sets zu · Zeit auf den Auftrag'))

sb('prod-material', 'Filament nachbestellen und einlagern',
   erp('Ampel auf der Karte', 'reicht · bald nachbestellen · jetzt nachbestellen'),
   du('Nachbestellen', 'Menge, Lieferant, Preis, Datum'),
   ext('Lieferung kommt', 'Rolle mit Chargencode beschriften'),
   du('Eingegangen ✓', 'Menge, Material, Chargencode'),
   erp('Rolle wird Charge', 'erst jetzt steigt der Bestand'),
   ok('Aktive Rolle zuerst', 'ihr Verbrauch wird zuerst abgezogen'))

sb('prod-drucker', 'Eine Wartung erfassen',
   erp('„Wartung fällig“', 'Kasten oben nennt je Gerät, was ansteht'),
   du('Wartung erfassen', 'Gerät und Intervall wählen'),
   erp('Checkliste', 'längere Intervalle enthalten die kürzeren'),
   warn('Alles abhaken', 'bei wöchentlich, monatlich, jährlich Pflicht – sie ist der Nachweis'),
   du('Ersatzteil, Düse gewechselt?', 'Haken setzen, Notiz'),
   ok('Gespeichert', 'Zählerstand und Fälligkeit aktualisiert'))

sb('prod-bambu', 'Von der Platte bis zum laufenden Druck',
   du('Platte freigeben', 'Workflow, „Automatisch slicen“'),
   erp('Slicing-Worker slict', 'mit den Profilen für Material + Druckermodell'),
   erp('Warteschlange', 'wartet, bis die Platte am Drucker frei ist'),
   ext('Bridge auf dem Pi', 'holt ab, überträgt die Datei, startet'),
   ext('Bambu-Drucker druckt', 'Fortschritt, Temperaturen, AMS, Kamera'),
   erp('Zurück ins ERP', 'Karte zeigt live Zustand, Zeiten kommen vom Drucker'),
   ok('Ist melden', 'du zählst, das ERP bucht'))

sb('prod-artikel', 'Ein Produkt bis zur Verkaufsreife',
   du('Neues Produkt', 'Beschaffungsweg entscheidet alles Weitere', ['druck → Revision', 'montage → Stückliste', 'zukauf → Beschaffung']),
   du('Revision anlegen', 'Version, Druckeinstellungen, Teile + Zeit + Gewicht'),
   du('3MF anhängen', 'Projektdatei mit Modell'),
   ext('Probedruck', 'erst wenn er gut ist …'),
   du('Aktiv setzen', 'löst die bisherige Revision ab'),
   du('Stückliste', 'Position + Menge je Stück'),
   ok('Kalkulation und Shop', 'ab hier rechnet das ERP den Preis'))

sb('prod-artikel|Etikett drucken', 'Vom Shop-Produkt zum Etikett',
   du('Produkt öffnen', 'Katalog → Produkte → Übersicht, Karte „Etikett“'),
   erp('Etikett zusammenstellen', 'Produktname, Foto aus dem Shop, Artikel-Nr.'),
   du('Wählen', 'Als PDF öffnen oder Etikett drucken (Anzahl)'),
   ext('Etikettendrucker', 'druckt auf die eingestellte Rolle'),
   ok('Etikett am Modul', 'Name, Bild und Artikel-Nr. auf einen Blick'))

sb('prod-lager', 'Der Bestand ist eine Summe',
   erp('Alle Bewegungen', 'Zugang, Abgang, Korrektur, Umlagerung, Kommission'),
   ok('Bestand', 'die Summe – kein Feld, das man verstellt'),
   du('Neue Buchung', 'Vorgang, Grund, Platz, Menge'),
   warn('Korrektur', 'Differenz mit Vorzeichen (−2) + Begründung Pflicht'),
   erp('Zeile im Protokoll', 'mit Nummer und Person'),
   du('Falsch? Storno', 'Gegenbuchung statt Löschen'))

sb('prod-setlager', 'Zwei Arten, ein Set zu lagern',
   du('Lagerführung wählen', 'Produkt → Stückliste'),
   erp('Aus Modulen', 'Bestand = Sets aus freien Modulen', ['Verkauf bucht die Module ab']),
   erp('Eigener Bestand', 'Set liegt fertig verpackt im Regal', ['Verkauf bucht das Set ab']),
   du('Set packen', 'nur bei eigenem Bestand'),
   erp('Module ab, Set zu', 'als Fertigungsauftrag gebucht'),
   ok('Storno', 'bucht zurück, was der Verkauf gebucht hat'))

sb('prod-inventur', 'Eine Inventur von der Zählliste bis zur Korrektur',
   du('Inventur anlegen', 'Stichtag'),
   erp('Soll festhalten', 'Bestand zum Stichtag'),
   du('Zählen', 'Handy, Scanner oder PDF-Liste', ['Blindzählung ohne Soll', '„= Soll“ per Tipp']),
   du('Abschließen', 'eigenes Recht'),
   erp('Differenz buchen', 'gegen den Bestand zum Zeitpunkt des Zählens', ['Herkunft „Inventur“', 'Verkäufe währenddessen bleiben richtig']),
   ok('Protokoll als CSV', 'dazu Bestandswert zum Stichtag'))

sb('prod-einkauf', 'Vom Vorschlag zur Lieferung',
   erp('Vorschlag „Bestellen“', 'Bestand, Reichweite, Meldegrenze, Menge, Link'),
   du('Bestellt ✓', 'auch ohne Meldebestand möglich'),
   erp('Bestellschein BE-JJJJ-0001', 'offene Einkäufe je Lieferant gebündelt'),
   ext('PDF per Mail an den Lieferanten', 'Bestätigung mit Liefertermin zurück'),
   du('Liefertermin eintragen', 'wird zur „erwarteten Lieferung“'),
   ext('Ware kommt', ''),
   erp('Wareneingang bucht zu', 'erst jetzt ändert sich der Bestand'))

sb('prod-qualitaet', 'Rückverfolgung von der Rolle zum Kunden',
   ext('Rolle kommt ins Haus', 'eindeutiger Chargencode'),
   erp('Bei jedem Druck', 'entsteht eine Charge: Artikel, Revision, Material, Drucker'),
   du('Chargenakte öffnen', 'GPSR-Nachweis als PDF'),
   warn('Material war schlecht?', ''),
   erp('Rückverfolgung', 'alle Teile derselben Rolle und alle betroffenen Bestellungen'),
   ok('Du weißt, wen du anschreiben musst', ''))

sb('prod-kapazitaet', 'Schaffe ich das?',
   du('Erwartete Bestellungen eintragen', 'je Produkt, für eine Woche'),
   erp('Stücklisten auflösen', ''),
   erp('Druckerstunden + Handstunden', 'gegen Geräte in Betrieb und Nettostunden'),
   ok('Passt in die Woche – oder nicht', 'vor Weihnachten oder einem Markt rechnen'))

sb('prod-kapazitaet|Soll gegen Ist', 'Plan gegen Wirklichkeit',
   erp('Platten gemeldet', 'letzte 90 Tage'),
   erp('Druckzeit je Teil', 'Median aus reinen Platten, gemischte nur als „geschätzt“'),
   erp('Rüsten gegen Rüst-Soll', 'je Drucker, Abweichung'),
   warn('Datenqualität', 'fehlgeschlagene Drucke und Platten ohne Zeit zählen nicht – werden aber gezählt'),
   du('Planzeit übernehmen', 'neue Planzeit in die Revision (Recht: Stammdaten ändern)'))

sb('prod-tagesplan', 'Wie der Plan für die Nacht entsteht',
   erp('Freigegebene Platten', 'aus dem Workflow'),
   ext('Live-Zustand der Drucker', 'frei, belegt, offline, AMS-Belegung'),
   erp('Je freier Drucker eine Platte', 'füllt das Nachtfenster, Material im AMS, dringend, Rolle reicht', ['sonst „umrüsten“']),
   warn('Nicht in der Nacht', 'Drucker, die noch drucken oder offline sind; kurze Platten'),
   ext('Push eine Stunde vor Feierabend', 'Meldungsart „Nachtschicht“'),
   du('Rüsten und freigeben', 'der Plan startet nichts von selbst'))

sb('prod-kalender', 'Was im Kalender steht und wie es aufs Handy kommt',
   du('To-do eintragen', 'Titel, Datum, optional Uhrzeit, Notiz und zuständige Person'),
   erp('Termine sammeln', 'To-dos, Wartungen, Wiedervorlagen und geplante Druckplatten', ['Druck von Start bis Ende', 'Zeitpunkt zum Plattenwechsel']),
   erp('Nach Zuständigkeit verteilen', 'jede Person sieht ihre eigenen Termine und die ihrer Bereiche', ['ohne Zuständigen: alle sehen den Termin']),
   erp('Monatsblick im ERP', 'Punkte je Tag, Liste für den gewählten Tag'),
   ext('Kalender-App am Handy', 'abonniert den persönlichen Link (ICS) und holt Änderungen regelmäßig', ['Erinnerung 15 Minuten vor dem Plattenwechsel']),
   ok('Jede Person hat ihren Kalender', 'To-dos abhaken geht im ERP'))

sb('prod-reihenfolge', 'Welche Platte als Nächstes druckt',
   du('Platte ist frei', 'auf der Platten-Seite tippen'),
   erp('Wartende Platten', 'Druckdauer aus dem G-Code, sonst geschätzt'),
   erp('Von Hand gewählt?', '„Als Nächstes drucken“ schlägt alles'),
   erp('Bestellungen zuerst', 'Platten mit Teilen für offene Bestellungen vor dem Lager'),
   erp('Früheste Endzeit', 'Platten enden möglichst in deinen Zeitfenstern'),
   ext('Drucker startet', 'die gewählte Platte'))

sb('prod-fehler', 'Wenn etwas nicht geht',
   du('Meldung zu Ende lesen', 'es sind ganze Sätze – meist steht die Lösung darin'),
   du('Unten in der Tabelle suchen', 'Meldung oder Beobachtung'),
   erp('Spalte „Was wirklich los ist“', ''),
   du('Spalte „Was du tust“', ''),
   warn('Nichts hilft?', 'Betriebsleitung oder Vollzugriff fragen – mit dem genauen Wortlaut'))

sb('prod-spickzettel', 'Ein Tag in der Werkstatt',
   du('Morgens', 'Heute ansehen · Bedarf prüfen · Plan freigeben · Uhr starten'),
   du('Erste Platte rüsten', 'Etiketten drucken'),
   du('Tagsüber', 'jede Platte sofort rüsten, starten, melden · jedes Set fertigmelden'),
   warn('Kaputt?', 'als Ausschuss mit Ursache buchen, nicht in den Müll'),
   du('Abends', 'Uhr stoppen · Aufträge pausieren · Wochenwartung'))

# ---------------------------------------------------------------- Teil B
sb('vers-ablauf', 'Ein Paket in sechs Schritten',
   erp('Pickliste entsteht', 'von selbst, sobald die Bestellung bezahlt ist'),
   du('Picken', 'Handy, ein Gang durchs Regal'),
   du('Kommissionieren', 'jede Position scannen, „Kommissioniert ✓“', ['Bestand wird gebucht']),
   du('Packen', 'Ware auf Bestellungen verteilen'),
   du('Lieferschein', 'PDF ohne Preise ins Paket'),
   du('Label + Versendet ✓', 'DHL-Label, Rechnung'),
   ok('Paket in der Abholkiste', ''),
   hinweis='Nach Lagerplatz sortiert: einmal durchs Regal statt fünfmal.')

sb('vers-anmelden', 'Anmelden und den Weg finden',
   du('Adresse + /erp', ''),
   ext('Anmeldung', 'Benutzername und Passwort'),
   erp('Menü oben', 'Verkauf: Aufträge und Versand · Werkstatt: Lager'),
   ok('Weg lesen', 'Verkauf → Aufträge → Versand = Bereich → Ansicht → Seite'))

sb('vers-pickliste', 'Die Pickliste entsteht von selbst',
   ext('Kunde bezahlt', 'Bestellung wechselt auf „In Bearbeitung“'),
   erp('Pickliste je Bestellung', 'genau eine, sortiert nach Lagerplatz, Code PL…'),
   erp('Aufkleber', 'je Stück ein Produktetikett, in Pickreihenfolge'),
   du('Liste öffnen', 'Verkauf → Aufträge → Picklisten'),
   warn('Bestellung ohne Liste?', '„Fehlende Pickliste anlegen“ – erscheint nur dann'))

sb('vers-picken', 'Picken: Handy oder Computer',
   du('Liste öffnen', 'Handy: Reiter „Picken“'),
   du('Zum Platz gehen', 'Menge und Farbe nehmen'),
   du('Haken oder Position scannen', 'scannen ist sicherer'),
   erp('Zeile erledigt', 'noch kein Lagerabgang'),
   warn('Ware nicht da?', 'mitnehmen, was da ist, sofort melden und korrigieren'),
   ok('„0 offen“', ''))

sb('vers-lagerhub', 'Picken mit dem Lager-Hub (LED-Regal)',
   erp('Pickliste entsteht', 'bei „In Bearbeitung“, einmal je Bestellung, Sets aufgelöst'),
   du('„Im Lager picken“', 'in der Bestellung oder unter Lager → Lager-Hub'),
   ext('Hub holt die Liste', 'LEDs zeigen den Behälter, Waage zählt'),
   ext('Hub meldet zurück', 'Ergebnis und Lagerorte, gebündelt'),
   erp('Liste „fertig“', 'noch kein Lagerabgang – der kommt beim Kommissionieren'),
   warn('Bestellung geändert?', 'offene Liste wird neu berechnet, Liste in Arbeit bekommt einen Hinweis'))

sb('vers-lagerhub|Karton-Aufkleber automatisch', 'Vom Anlegen der Pickliste zum Aufkleber im Ausgabefach',
   erp('Pickliste entsteht', 'bei „In Bearbeitung“, einmal je Bestellung'),
   erp('Aufkleber im Hintergrund', 'je Stück ein Produktetikett, in der Reihenfolge der Liste'),
   ext('Etikettendrucker druckt', 'ein Druckjob für die ganze Liste'),
   du('Aufkleber beim Picken nehmen', 'der nächste Aufkleber gehört zum nächsten Teil'),
   warn('Nachdrucken?', 'Lager → Lager-Hub → „Aufkleber drucken“ – das druckt immer, auch ein zweites Mal'))

sb('vers-kommissionieren', 'Kommissionieren: scannen, dann „Kommissioniert ✓“',
   du('Karte öffnen', 'Verkauf → Aufträge → Versand, Spalte „Zu kommissionieren“'),
   du('Jede Position scannen', 'Artikelnummer oder EAN; Handscanner oder Kamera'),
   erp('Zählt mit', 'Passt · gehört nicht zur Bestellung · zu viel'),
   du('Beileger abhaken', 'Danke-Zettel mit Freunde-Code, Anleitungen, Montageset'),
   du('„Kommissioniert ✓“', 'geht erst, wenn alles gescannt und abgehakt ist'),
   erp('Bucht den Lagerabgang', 'Status „Kommissioniert“, Karte wandert nach „Zu packen“'),
   warn('Falsch kommissioniert?', '„Zurücknehmen“: Bestand kommt zurück (nicht mit Label)'))

sb('vers-packen', 'Packen',
   du('Karton wählen', ''),
   du('Ware einer Bestellnummer', 'gegen Packliste prüfen: Menge, Farbe'),
   du('Beileger, Lieferschein', ''),
   du('Füllen und zukleben', ''),
   erp('Karton + Füllstoff', 'werden je Bestellung automatisch abgebucht'))

sb('vers-lieferschein', 'Lieferschein',
   du('Karte der Bestellung', 'Verkauf → Aufträge → Versand'),
   du('„Lieferschein“', ''),
   erp('PDF', 'Lieferadresse + Artikelliste, keine Preise'),
   du('Drucken, ins Paket', 'Strg+P'),
   ok('Drei Zettel, drei Zwecke', 'Pickliste: Lager · Lieferschein: Kiste · Label: außen'))

sb('vers-lieferschein|Automatisch am A4-Drucker', 'Lieferschein kommt von selbst',
   du('Kommissionieren', 'alles gescannt → „Kommissioniert“'),
   erp('Lieferschein-PDF', 'je Bestellung einmal'),
   ext('A4-Drucker am Pi', 'druckt den Lieferschein'),
   erp('DHL-Label', 'wartet auf den Lieferschein, höchstens 10 Minuten'),
   ok('Beides liegt am Packtisch', 'erst Lieferschein, dann Label'))

sb('vers-lieferschein|Versandbogen: Label und Lieferschein auf einem Klebebogen', 'Ein Bogen, zwei Aufkleber',
   du('Label erzeugen', 'wie immer, einzeln oder im Stapel'),
   erp('Lieferschein in halber Größe', 'nur beim ersten Paket der Bestellung'),
   ext('A4-Drucker am Pi', 'Label oben, Lieferschein unten'),
   du('Beide abziehen', 'Label außen aufs Paket, Lieferschein innen'),
   ok('Kein Aufkleber verschenkt', 'langer Lieferschein: weiter auf dem nächsten Bogen'))

sb('vers-label|Alle auf einmal: Stapel', 'Viele Pakete in einem Lauf',
   du('„Alle N Labels erzeugen“', 'über der Spalte „Zu packen“, mit Rückfrage'),
   erp('Je Bestellung ein Label', 'vorgeschlagenes Produkt und Gewicht, höchstens 20 je Lauf'),
   warn('Ohne Gewicht oder mit Fehler', 'bleibt in „Zu packen“, die Meldung nennt die Bestellnummer'),
   du('„Alle N versendet ✓“', 'über der Spalte „Label da – zu versenden“'),
   erp('Lagerabgang, Abschluss, Versandmail', 'Kunde bekommt jede Sendungsnummer mit Link'),
   ok('Alles in „Heute versendet“', ''))

sb('vers-label|Zwei Pakete zu einer Bestellung (zum Beispiel bei Sets)', 'Jedes Paket wird einzeln verfolgt',
   du('„Weiteres Label erzeugen“', 'Gewicht dieses Pakets eintragen'),
   erp('Eigene Zeile je Paket', 'in der Sendungsverfolgung der Bestellung'),
   ext('DHL', 'Stand jedes Pakets, alle drei Stunden abgefragt'),
   erp('Kundenkonto', '„Paket 1 von 2“ … je mit Verlauf'),
   ok('Zugestellt, wenn alle da sind', 'gesamt so weit wie das langsamste Paket'),
   hinweis='Label storniert? Seine Nummer fällt aus der Verfolgung, die anderen bleiben.')

sb('vers-label', 'Label erzeugen und „Versendet“',
   erp('DHL eingerichtet?', 'ja: Formular · nein: nur „Versendet“'),
   du('Produkt, Gewicht prüfen', 'Inland Paket, Europaket, Weltpaket'),
   du('Label erzeugen', 'ab jetzt ist das Paket frankiert · zwei Pakete: „Weiteres Label“'),
   ext('DHL', 'Sendungsnummer geht in die Sendungsverfolgung des Kunden'),
   du('Aufkleben, Paket weg', ''),
   du('Versendet ✓', 'Rückfrage bestätigen'),
   erp('Schließt ab', 'Bestellung fertig · Lagerabgang · Rechnung'),
   hinweis='Falsches Label? Solange nicht abgeholt: Stornieren.')

sb('vers-auftragsablauf', 'Ein Auftrag, ein Zustand: vom Eingang bis zur Übernahme',
   erp('Eingang', 'Zeilen werden eingefroren, Ware nach Vorrang reserviert'),
   warn('Wartet auf Teile oder Zahlung', 'Fehlteile stehen als Blockade in der Arbeitsliste'),
   du('Übernehmen', 'ab jetzt ist der Auftrag deiner'),
   du('Picken und scannen', 'Pickliste: Soll · gepickt · Rest'),
   du('Montage/Prüfung bestätigen', 'nur bei Artikeln mit Merkmal und bei Konfigurator-Haken'),
   erp('Versandbereit', 'weiter mit „Versand vorbereiten“'),
   hinweis='Kein Picken vor Vollständigkeit: erst wenn alles reserviert ist, wird der Auftrag pickbereit.')

sb('prod-nachproduktion', 'Nachproduktion: vom Bedarf zur automatischen Platte',
   erp('Bestand oder Auftrag ändert sich', 'Neuberechnung am Ende der Anfrage und stündlich'),
   erp('Bedarfszeile je Artikel und Farbe', 'Auftragsmenge + Lagermenge = brutto; geplante und laufende Platten gehen ab = netto'),
   erp('Platte anordnen und slicen', 'nur bei netto > 0, Teile dynamisch auf der Platte angeordnet'),
   warn('Druckstammdaten fehlen?', 'Blockade in der Arbeitsliste „Produktion“: Datei, Material, Profil, Drucker ergänzen'),
   erp('Priorität „gibt Kunden frei“ vor „füllt auf“', 'Auftragsplatten kommen in der Warteschlange zuerst'),
   du('Platte frei melden und drucken', 'wie bisher am Drucker'),
   hinweis='Zweimal rechnen plant nichts doppelt: was schon geplant ist oder läuft, wird abgezogen.')

sb('prod-plattenfreigabe', 'Plattenfreigabe und Einbuchung',
   du('Platte frei melden', 'nach dem Abräumen; ein zweiter Klick ändert nichts'),
   erp('Freigabe anlegen', 'eine Freigabe je Drucker, noch unverbraucht'),
   ext('Bridge holt den Job', 'der Claim verbraucht die Freigabe, ohne Freigabe kein Job'),
   ext('Drucker druckt', 'Restzeit steht in der Arbeitsliste „Produktion“'),
   warn('Fehlgeschlagen oder unklar?', 'Restbedarf wird neu gerechnet; unklar sperrt den Drucker bis „klären“'),
   du('Abräumen: Gut und Ausschuss melden', 'je Plattenposition; nur Gutteile buchen den Zugang'),
   erp('Zuteilung', 'wartende Aufträge nach Vorrang, Rest ins Lager; vollständige Aufträge werden pickbereit'),
   hinweis='Eine Freigabe erlaubt genau einen Druck. Nach Abbruch vor dem Druckstart braucht es eine neue.')


sb('vers-fehlteile', 'Fehlteile und Fehlmengen: der Auftrag wartet, dann wird er von selbst pickbereit',
   warn('Wartet auf Teile', 'Blockade zeigt Teil, Menge und erwartete Verfügbarkeit'),
   erp('Ware trifft ein', 'Druck gezählt · Montage fertig · Lieferung gebucht'),
   erp('Zuteilung nach Vorrang', 'vorgezogen, bezahlt, dann nach Eingang; der Rest bleibt im Lager'),
   erp('Pickbereit', 'die Pickliste ist sofort da'),
   du('Picken – findest du weniger?', 'Ist je Zeile eintragen, „Fehlmenge melden“'),
   erp('Bestand korrigiert, neu verteilt', 'zurück auf pickbereit oder wartet auf Teile; Restbedarf an Planung und Einkauf'),
   hinweis='Storno vor dem Picken gibt die Ware frei; nach dem Picken bleibt die Aufgabe „Zurücklegen“.')

sb('vers-zukauf-ausnahmen', 'Zukauf, Teillieferung und Retoure: die drei Ausnahmen am Auftrag',
   warn('Zukauf fehlt', 'Karte im Einkauf „für Auftrag …“; Liefertermin pflegen'),
   erp('Teileingang gebucht', 'jeder Eingang geht über die Zuteilung; Restmenge bleibt offen'),
   warn('Termin überschritten, nichts da', 'Blockade in der Arbeitsliste'),
   du('Teilweise versenden (Ausnahme)', 'Positionen und Mengen wählen, Gewicht, weiteres Label'),
   erp('Lagerabgang nur fürs Versendete', 'der Rest bleibt reserviert; abgeschlossen erst, wenn alles raus ist'),
   du('Retoure: je Position prüfen', 'einwandfrei zurück ins Lager oder Ausschuss; Gutschrift im Fall'),
   hinweis='Die Rechnung entsteht einmal beim Abschluss des ganzen Auftrags – eine Teillieferung löst keine aus.')

sb('vers-versand-vorbereiten', 'Versand vorbereiten, abgleichen und als versendet markieren',
   du('Versand vorbereiten', 'Versandart, Karton, Gewicht sind vorbelegt und änderbar'),
   erp('Label erzeugen und ablegen', 'gesichert gegen Doppelklick'),
   warn('Label-Fehler oder unklar', 'Fehler: Daten korrigieren · unklar: mit DHL abgleichen'),
   du('Etikett kleben', 'der Auftrag wartet auf Übergabe'),
   du('Als versendet markieren', 'Person und Zeitpunkt werden festgehalten'),
   erp('Schließt ab', 'Lagerabgang · Rechnung · Tracking-Mail'),
   hinweis='Ein Label allein schließt nichts ab: erst „Als versendet markieren“.')

sb('vers-versandmonitor', 'Versandmonitor: was ist mit den Paketen?',
   erp('Label erzeugt', 'steht in der Liste „Erzeugte Labels“'),
   ext('DHL', 'Sendungsverfolgung'),
   erp('Tracking-Cache', 'Abruf alle drei Stunden oder von Hand – nicht live'),
   du('Versandmonitor öffnen', 'Verkauf → Sendungen'),
   warn('Auffälligkeiten prüfen', 'kein Status · Abruf-Fehler · Shiptastic passt nicht'),
   ok('Überblick ohne Klick in jede Bestellung', 'die Seite ändert nichts'))

sb('vers-bestellungen', 'Zwei Listen, zwei Zwecke',
   ext('Shop-Bestellung', 'Kunde bestellt im Shop'),
   erp('Liste „Shop-Bestellungen“', 'Ansehen · Versand · Akte'),
   du('Aufträge', 'B2B, Telefon, Entwürfe'),
   erp('Schild je Auftrag', 'entwurf · bestätigt · storniert · Rechnung offen/überfällig'),
   ok('Überfällig → „Heute“', ''))

sb('vers-manuell', 'Verkauf ohne Shop',
   du('Wo wurde verkauft?', ''),
   du('Markt', 'Kasse: Kassatag starten, Verkäufe buchen'),
   du('Telefon, Abholung', 'manueller Auftrag mit Kontakt und Kanal'),
   erp('Rabatt aus der Staffel zum Bestelldatum', 'wird an der Bestellung festgeschrieben'),
   warn('Bestand geht ab', 'nur erfassen, was wirklich verkauft wurde'))

sb('vers-nachbestellung', 'Eine Händler-Nachbestellung bestätigen',
   ext('Händler scannt seine Karte', 'persönlicher Link, ohne Anmeldung'),
   ext('Wählt Mengen, schickt ab', ''),
   erp('Entwurf in „Aufträge“', 'noch kein Abgang, noch kein offener Posten'),
   du('Prüfen', 'Ist die Ware da?'),
   du('Bestätigen', ''),
   erp('Jetzt entstehen', 'Lagerabgang und offener Posten'))

sb('vers-kunden', 'Die Kundenakte',
   du('Kontakt öffnen', 'Verkauf → Kunden → Kontakte / B2B'),
   erp('Alles an einem Ort', 'Stammdaten, Konditionen, Bestellungen, Kommission, Gespräche'),
   du('Aktivität erfassen', 'mit Wiedervorlage – sonst versandet das Gespräch'),
   erp('Überfälliges', 'Zahlungserinnerung mit Mailtext zum Anpassen'),
   ok('Fällige Wiedervorlagen', 'oben in der Liste und auf „Heute“'))

sb('vers-preisliste', 'Eine Preisliste an den Händler geben',
   du('Akte öffnen, „Preisliste“', 'Verkauf → Kunden → Kontakte / B2B'),
   erp('Preise für diesen Händler', 'Grundpreis, Händlerrabatt, Staffel, Zahlungsziel'),
   du('Ausgabe wählen', '', ['Am ERP-Drucker drucken', 'PDF speichern', 'Per Mail senden']),
   erp('Mail mit PDF und Link', 'gültiger Nachbestell-Link, sonst ein neuer'),
   ok('Händler hat Preise und Link', 'Aktivität in der Akte'))

sb('vers-verpackung', 'Verpackungsetiketten auf A4-Bogen drucken',
   du('Stückzahl je Produkt', 'Katalog → Produkte → Verpackungsetiketten'),
   du('Startfeld wählen', 'erstes freies Feld auf dem Bogen'),
   erp('PDF mit 4 Etiketten je Bogen', 'Texte, EAN-Strichcode, Artikelnummer'),
   ext('A4-Drucker', 'ohne Skalierung, nur Schwarz'),
   ok('Etiketten auf den Kartons', 'Siegelstreifen über der Öffnung'))

sb('vers-angebote', 'Vom Angebot zum Auftrag',
   du('Kontakt wählen', 'Adresse + Rabatt aus der Kondition'),
   du('Positionen', 'Artikel, Farbe, Menge, Preis, Rabatt'),
   erp('PDF', 'Gesamtrabatt, Versand, Nummer AN-JJJJ-0001'),
   du('Per Mail senden', 'Wiedervorlage in der Kundenakte'),
   ext('Kunde antwortet', ''),
   du('Angenommen → Auftrag', 'oder abgelehnt, oder Kopie'),
   erp('Bestätigter Auftrag', 'Zahlungsziel aus Kondition, Lagerabgang'))

sb('vers-direktverkauf', 'Verkauf vor Ort mit Rechnung',
   du('Angebot ohne Kontakt', 'Name und Adresse des Kunden eintragen'),
   du('Positionen und Rabatt', 'je Zeile und auf alles'),
   du('Verkaufen + Rechnung', 'Zahlungsart und Rechnungsdatum wählen'),
   erp('Auftrag', 'Endkunde, Lagerabgang, kein Benutzerkonto'),
   erp('Rechnung', 'Nummer aus dem Shop-Nummernkreis, PDF, Journal'),
   ok('Drucken, PDF oder Mail', 'bar und PayPal bezahlt, Überweisung im Mahnwesen'))

sb('vers-reklamation', 'Eine Reklamation durchlaufen',
   du('Fall anlegen', 'Bestellung oder frei, mit Grund'),
   erp('Eingangsbestätigung', 'wahlweise per Mail mit Fallnummer'),
   ext('Ware kommt zurück', ''),
   du('Retoure oder Ausschuss', 'Lagerbuchung, Herkunft „Reklamation“'),
   du('Lösung wählen', 'Ersatz · Gutschrift · Reparatur · abgelehnt'),
   erp('Verlauf + Kennzeichen am Auftrag', 'Mail mit Lösung'),
   ok('Auswertung', 'Gründe und häufigste Artikel'))

sb('vers-nachkauf', 'Wer bald wieder bestellt',
   erp('Bestellrhythmus rechnen', 'ab zwei Bestellungen je Kunde'),
   erp('Nächste Bestellung erwartet', 'mit Sicherheit und Lieblingsartikeln'),
   warn('Überfällig oder verloren?', ''),
   du('Mailvorschlag senden', 'bei Händlern mit frischem Nachbestell-Link'),
   erp('Eintrag + Wiedervorlage', 'in der Kundenakte'),
   ok('Oder „Ruhe“', 'wer sich gemeldet hat, wird nicht erneut vorgeschlagen'))

sb('vers-affiliates', 'Vom Influencer zur Auszahlung',
   du('Affiliate anlegen', 'Name, Code, Gesamtanteil, Konto im Shop (Pflicht)'),
   ext('Ambassador teilt auf', 'Rabatt für Follower und eigene Provision, z. B. 10 + 10'),
   erp('Gutschein, Rolle, Link und Willkommensmail', 'der Code gilt sofort, die Mail sagt Danke und erklärt alles'),
   ext('Influencer teilt den Link', 'Zuschauer kaufen mit dem Rabatt'),
   erp('Bezahlte Bestellung zählt', 'Warenwert, Provision, Satz von damals; Eigenkäufe nicht'),
   warn('Wartezeit', 'Provision wird erst nach 30 Tagen auszahlbar'),
   ext('Ambassador fordert an', 'unter Mein Konto, mit Zahlungsangabe'),
   du('Überweisen, dann festhalten', 'oder ablehnen mit Begründung'),
   erp('Als Beleg gebucht', 'Werbekosten, Kostenstelle des Affiliates; Stornieren möglich'))

sb('vers-newsletter', 'Vom Entwurf zur Auswertung',
   du('Einstellungen', 'Absender, Rücklaufadresse, Mailserver-Zugang, Fußzeile'),
   du('Neue Sendung', 'Segment, Betreff, Text; Vorschau und Entwurf speichern'),
   du('Testmail an dich', 'Text, Links und Fußzeile prüfen'),
   du('Versand starten', 'mit Rückfrage'),
   erp('Pakete alle 5 Minuten', 'je Mail Abmeldelink, UTM-Links, Abgemeldete werden übersprungen'),
   ok('Sendungen', 'Status und Fortschritt, nächstes Paket auf Knopfdruck'),
   erp('Auswertung', 'gesendet, Fehler, abgemeldet, Bestellungen und Umsatz je Sendung'))

sb('vers-redaktion', 'Vom Entwurf zum Beitrag auf Instagram',
   du('Instagram verbinden', 'einmal, mit dem Schlüssel aus deiner Meta-App'),
   du('Beitrag anlegen', 'Datei, Text, Termin; oder Claude legt ihn an'),
   du('Freigeben', 'ohne Freigabe erscheint nichts'),
   erp('Zum Termin hochladen', 'alle 5 Minuten geprüft'),
   ok('Veröffentlicht', 'auf deinem Instagram-Konto'),
   erp('Zahlen holen', '1-mal am Tag, 30 Tage lang'))

sb('vers-plaetze', 'Lagerplätze und Etiketten',
   du('Lagerplatz anlegen', 'Code, Bezeichnung, Art'),
   erp('Etikett als PDF', 'QR-Code + Klartext, Format DK-11201'),
   du('Drucken: „Tatsächliche Größe“', 'sonst wird der QR-Code zu klein'),
   du('Aufkleben, scannen', ''),
   erp('Scan zeigt', 'Platz → Inhalt · Artikel → Buchung · offene Bestellung → Wareneingang'))

sb('vers-bestand', 'Bestand korrigieren',
   du('Im Fach weniger als auf der Liste', ''),
   du('Buchen → Korrektur', 'Differenz eintragen (18 statt 20 = −2)'),
   warn('Begründung Pflicht', ''),
   erp('Korrekturbuchung', 'der Bestand stimmt wieder'))

sb('vers-fehler', 'Wenn am Packtisch etwas nicht geht',
   du('Beobachtung in der Tabelle suchen', ''),
   erp('Ursache steht daneben', ''),
   du('Abhilfe umsetzen', ''),
   warn('Kein Recht / kein Platz?', 'Person mit Vollzugriff fragen'))

sb('vers-spickzettel', 'Eine Runde Versand',
   erp('Liste ist schon da', 'je bezahlter Bestellung'),
   du('Picken', 'bis „0 offen“'),
   du('Packen', 'nach Bestellnummer'),
   du('Lieferschein + Label', 'Gewicht ansehen!'),
   du('Versendet ✓', 'erst wenn das Paket wirklich weg ist'))

# ---------------------------------------------------------------- Teil C
sb('pers-warum', 'Wofür Zeit erfasst wird',
   du('Du schreibst Zeit auf', 'zwei Klicks mit der Uhr'),
   erp('Der Preis stimmt', 'Handarbeit steckt in jedem Artikelpreis'),
   erp('Die Woche bleibt machbar', 'Richtwert gegen Ist'),
   erp('Der Lohn ist nachvollziehbar', 'Stunden × Stundenlohn'),
   ok('Nicht zur Kontrolle', ''))

sb('pers-anmelden', 'Zur Zeiterfassung',
   du('Adresse + /erp', 'anmelden'),
   du('„Zeit“ oben rechts', 'Uhrsymbol, auf jeder Seite'),
   ok('Zeitseite', 'Uhr, Nachtragen, Meine Woche'))

sb('pers-geraete', 'Wo bin ich angemeldet?',
   du('„Mehr“ öffnen', 'oben rechts'),
   du('„Angemeldete Geräte“', 'zeigt Gerät, Browser, Anmeldezeit und gültig bis'),
   erp('Jedes Gerät hat seine Anmeldung', 'Browser und App vom Home-Bildschirm getrennt; 14 Tage gültig'),
   warn('Gerät verloren oder fremd?', '„Alle anderen abmelden“ – sofort'),
   ok('Nur dieses Gerät bleibt angemeldet', 'die anderen melden sich neu an'))

sb('pers-uhr', 'Die Stoppuhr',
   du('Uhr starten', 'wenn du anfängst'),
   erp('Merkt sich den Startzeitpunkt', 'läuft auch bei zugeklapptem Laptop weiter'),
   du('Pause / Weiter', 'Pause zählt nicht'),
   erp('Merkt, wo du warst', 'Bereiche des ERP als Gedächtnisstütze'),
   du('Stoppen', ''))

sb('pers-stoppen', 'Uhr stoppen und buchen',
   du('„Stoppen und erfassen“', ''),
   du('Kategorie wählen', 'bei mehreren Bereichen schlägt das ERP nichts vor'),
   du('Stunden prüfen', 'Vorschlag = Laufzeit ohne Pausen'),
   warn('Mehr als 10 Stunden?', 'sieht nach vergessener Uhr aus – echte Zeit eintragen'),
   du('Tätigkeit beschreiben', ''),
   erp('Ein Eintrag', 'auf den Starttag gebucht'))

sb('pers-nachtragen', 'Zeit nachtragen',
   du('Datum', 'heute oder früher'),
   du('Kategorie, Stunden', 'Dezimal: 0,75 statt 0:45'),
   du('Tätigkeit', 'kurz'),
   erp('Eintrag + Wochensumme', 'gegen den Richtwert'))

sb('pers-kategorien', 'Die richtige Kategorie',
   du('Wo ging die meiste Zeit hin?', ''),
   du('Eine der zehn Kategorien', 'Produktion · Rüstzeit · Druckzeit · Versand · Konstruktion · Marketing · Vertrieb · Verwaltung · Wartung · Sonstiges'),
   erp('Auswertung nach Kategorie', ''),
   warn('Nicht dauernd „Sonstiges“', ''))

sb('pers-handy', 'Zeit am Handy',
   du('/betrieb-erfassen/ → Reiter Zeit', ''),
   du('Starten', 'Pause / Weiter möglich'),
   du('Stoppen', 'Kategorie, Stunden, Tätigkeit'),
   du('Buchen', ''),
   ok('Auch die Uhr oben im ERP', 'funktioniert am Handy'))

sb('pers-auftragszeit', 'Zeit am Auftrag und an der Platte',
   du('Auftrag starten', 'Uhr läuft am Auftrag'),
   du('Platte: Rüsten ▶ und Druck ▶', 'Zeiten hängen an der Platte'),
   erp('Ist-Zeit je Auftrag und Platte', ''),
   erp('Ist-Lohnkosten', 'Zeit × Stundenlohn'),
   ok('Soll gegen Ist', 'lohnt sich das Set beim aktuellen Preis?'))

sb('pers-urlaub', 'Urlaub und Krankheit',
   du('Urlaub beantragen', 'Zeitraum wählen'),
   erp('Mail an alle, die genehmigen dürfen', ''),
   du('Genehmigen / ablehnen', 'eigenes Recht'),
   du('Krankheit melden', 'gilt sofort'),
   erp('Kalender, Konten, Resturlaub', 'andere sehen nur „abwesend“'),
   erp('Vorschlag für die Lohnabrechnung', 'Tage × Stunden × Stundenlohn'))

sb('pers-benutzer', 'Wer sieht was',
   ext('Konto kommt aus WordPress', ''),
   du('Person wählen', 'Liste links, Filter Alle / Mit ERP-Zugriff'),
   erp('Karte der Person', 'WordPress-Rollen, Shop-Rolle, Hinweise'),
   warn('Vollzugriff ist nicht beschneidbar', 'so sperrt sich niemand aus'))

sb('pers-profile', 'Rechte vergeben',
   du('Person wählen', ''),
   du('Vorlage wählen', 'Werkstatt · Packtisch · Fertigung · Betriebsleitung · Alles einzeln'),
   erp('Vorschau „So sieht … das ERP“', 'Seiten nach Bereich'),
   du('Einzelrechte anpassen', 'Sehen und Ändern sind getrennt, Geld ist eigenes Recht'),
   du('Speichern', 'Leiste unten: „3 Änderungen … nicht gespeichert“'),
   ok('Rechte hängen am Menschen', 'nicht an der WordPress-Rolle'))

sb('pers-lohn', 'Einen Stundenlohn festlegen',
   du('Person öffnen', 'Mehr → Löhne & Protokoll'),
   du('€ je Stunde, Gilt ab, Bemerkung', ''),
   erp('Neue Zeile mit Stichtag', 'nichts wird überschrieben'),
   erp('Alte Stunden', 'bleiben mit dem damaligen Satz bewertet'),
   warn('Kein Lohn hinterlegt?', 'Stunden erscheinen als „ohne Lohn“'))

sb('pers-protokoll', 'Das Protokoll eines Nutzers',
   erp('Jeder Vorgang', 'Zeit, Vorgang, Begründung'),
   erp('Hash des Vorgängers', 'macht die Kette fälschungssicher'),
   du('Fehler zurückverfolgen', '„Wann ist der Bestand gekippt?“'),
   warn('Keine Leistungsmessung', ''))

sb('pers-stundensatz', 'Gerechnet gegen bezahlt',
   erp('Bezahlt', 'Lohnkosten ÷ bewertete Stunden'),
   erp('Gerechnet', 'kalkulatorischer Stundensatz in jedem Preis'),
   warn('Weicht deutlich ab?', 'rotes Schild'),
   du('Entscheidest du', 'Einstellungen → Kalkulation, mit Stichtag'))

sb('pers-neuer', 'Einen neuen Mitarbeiter anlegen',
   du('WordPress-Konto', 'Benutzer → Neu, Rolle „Abonnent“, Benachrichtigung'),
   du('Rechte', 'Benutzer & Rechte → Vorlage → Speichern'),
   du('Stundenlohn', 'falls bezahlt'),
   du('Uhr zeigen', 'Zeit oben rechts'),
   ok('Beim Ausscheiden', 'Vorlage „Kein Zugriff“, Konto nicht löschen'))

sb('pers-datenschutz', 'Was erfasst wird – und was nicht',
   erp('Erfasst', 'Datum, Kategorie, Stunden, Tätigkeit, Bereiche des ERP'),
   warn('Nicht erfasst', 'keine Tasten, Bildschirmfotos, Standortdaten, Klickstrecken'),
   erp('Löhne und Protokolle', 'nur mit dem passenden Recht'),
   ok('Export nach außen', 'ohne Namen von Geschäftskunden'))

sb('pers-fehler', 'Wenn bei der Zeit etwas nicht geht',
   du('Meldung lesen', ''),
   du('Tabelle unten', 'Beobachtung → Ursache → Abhilfe'),
   warn('Lohnkosten 0 €?', 'kein Stundenlohn hinterlegt'))

# ---------------------------------------------------------------- Teil D
svg('adm-aufbau', 'Wie das Plugin aufgebaut ist', '''
<svg class="sv" viewBox="0 0 760 330" role="img" aria-label="Das Plugin lebt in WordPress und WooCommerce und nutzt dieselbe Datenbank wie der Shop. Das ERP unter /erp, die klassischen Seiten, die Dienste im Netz und Claude greifen darauf zu.">
<rect class="sv-flaeche" x="10" y="10" width="740" height="310" rx="14"/>
<text class="sv-kopf" x="28" y="36">Eine WordPress-Installation</text>
<rect class="sv-box erp" x="30" y="56" width="200" height="86" rx="10"/>
<text class="sv-t" x="130" y="84">Lindenweg16 ERP</text>
<text class="sv-s" x="130" y="104">Plugin</text>
<text class="sv-s" x="130" y="122">Lager · Fertigung · Buchhaltung</text>
<rect class="sv-box" x="270" y="56" width="200" height="86" rx="10"/>
<text class="sv-t" x="370" y="84">WooCommerce</text>
<text class="sv-s" x="370" y="104">Shop, Bestellungen,</text>
<text class="sv-s" x="370" y="122">Zahlung, Action Scheduler</text>
<rect class="sv-box" x="510" y="56" width="220" height="86" rx="10"/>
<text class="sv-t" x="620" y="84">WordPress</text>
<text class="sv-s" x="620" y="104">Konten, Mediathek,</text>
<text class="sv-s" x="620" y="122">Theme lindenweg16</text>
<rect class="sv-box du" x="30" y="176" width="700" height="56" rx="10"/>
<text class="sv-t" x="380" y="200">Eine Datenbank – Bestellung im Shop und Buchung im Lager sind dasselbe</text>
<text class="sv-s" x="380" y="220">keine Zwischenschicht, kein nächtlicher Abgleich</text>
<line class="sv-l" x1="130" y1="142" x2="130" y2="176"/><line class="sv-l" x1="370" y1="142" x2="370" y2="176"/><line class="sv-l" x1="620" y1="142" x2="620" y2="176"/>
<rect class="sv-box ext" x="30" y="260" width="200" height="46" rx="10"/><text class="sv-t" x="130" y="288">Browser: /erp</text>
<rect class="sv-box ext" x="270" y="260" width="200" height="46" rx="10"/><text class="sv-t" x="370" y="288">Dienste im Betrieb (Pi)</text>
<rect class="sv-box ext" x="510" y="260" width="220" height="46" rx="10"/><text class="sv-t" x="620" y="288">Claude (lesend, MCP)</text>
<line class="sv-l" x1="130" y1="260" x2="130" y2="232"/><line class="sv-l" x1="370" y1="260" x2="370" y2="232"/><line class="sv-l" x1="620" y1="260" x2="620" y2="232"/>
</svg>''')

sb('adm-installation', 'Installieren und aktualisieren',
   du('WooCommerce aktiv?', 'sonst bricht die Aktivierung ab'),
   du('Plugin aktivieren', ''),
   erp('Legt an', 'Tabellen, Rollen lw16_manager / lw16_betrieb, geschütztes Belegverzeichnis'),
   du('Rechte vergeben, /erp öffnen', 'Permalinks nicht „Einfach“'),
   ext('Update', 'WordPress findet höhere Versionsnummer auf GitHub', ['Kanal: main oder Release', 'Sicherung der Programmdateien vorher']),
   erp('Schema-Abgleich', 'ergänzt Tabellen und Spalten, nichts geht verloren'),
   warn('Vor jedem Update: Datenbanksicherung', 'das Plugin hat keinen Papierkorb'))

sb('adm-reihenfolge', 'Einrichten in dieser Reihenfolge',
   du('Firma', 'Logo, Kleinunternehmer'),
   du('Kalkulation', 'Annahmen'),
   du('Farben', 'Attribut + Standardfarbe'),
   du('Lagerplätze', ''),
   du('Drucker', 'Maschinenstundensatz'),
   du('Kleinteile, Filament', ''),
   du('Artikel, Revisionen, Stücklisten', ''),
   du('Staffel', ''),
   du('Rechte', ''),
   warn('Livegang', 'ganz zum Schluss, Probedaten löschen'),
   hinweis='Jeder Schritt braucht, was der vorige angelegt hat.')

sb('adm-firmendaten', 'Firmendaten, DHL und Mails',
   du('Einstellungen → Plugin', 'Firma, Bank, Logo, Markenfarbe'),
   du('Kleinunternehmer?', 'mit Steuerberatung klären'),
   du('DHL: vier Angaben, zweimal', 'API-Key + Secret · Benutzer + Passwort – je Sandbox und Live'),
   ext('„DHL-Zugang prüfen“', 'meldet sich an, ohne ein Label zu erzeugen'),
   du('E-Mail-Vorlagen', 'Platzhalter wie {firmenname}'),
   warn('Passwörter erscheinen nie wieder', 'leeres Feld = unverändert'))

sb('adm-annahmen', 'Eine Annahme ändern',
   du('Neuen Wert eintragen', 'Punkt oder Komma'),
   du('Datum, ab dem er gilt', ''),
   du('Begründung', 'erscheint im Verlauf'),
   du('Festschreiben', ''),
   erp('Alter Wert endet am Vortag', 'bleibt stehen'),
   ok('„Gültig zum Stichtag“', 'jede alte Kalkulation lässt sich nachrechnen'))

sb('adm-farben', 'Farben und Lagerhoheit',
   du('Attribut pa_farbe in WooCommerce', 'ein Begriff je Farbe'),
   erp('Gespeichert wird der Slug', 'nie der Anzeigename'),
   du('Standardfarbe setzen', 'für Positionen ohne Farbe'),
   du('Lagerhoheit', 'erst einschalten, wenn Artikel mit Shop-Produkten verknüpft sind'),
   erp('Betrieb bucht die Abgänge', 'das alte Lager-Modul lässt diese in Ruhe'),
   du('Bestand 0 im Shop wählen', 'ausverkauft oder bestellbar, für alle Produkte'),
   erp('Regel gilt sofort in allen Shop-Produkten', 'auch bei Sets mit Bestand 0'),
   warn('Beide buchen = doppelt abgezogen', ''))

sb('adm-staffel', 'Rabatte für Händler',
   du('Stufen eintragen', 'ab welchem Wert welcher Rabatt'),
   du('Gültig ab + Begründung', ''),
   du('Festschreiben', ''),
   erp('Bestellung löst Staffel zum Bestelldatum auf', 'und schreibt sie fest'),
   ok('Alte Bestellungen bleiben, wie sie waren', ''))

sb('adm-staffel|Kommissionsware buchen', 'Kommissionsware buchen',
   du('Händler + Vorgang wählen', 'ausliefern · abrechnen · zurücknehmen'),
   du('Mengen je Farbe eintragen', 'leere Felder bleiben unberührt'),
   erp('Prüft alles', 'eine falsche Zeile = nichts wird gebucht'),
   erp('Bucht einmal', 'Abrechnen = ein offener Posten über die ganze Lieferung'),
   ok('Staffel greift auf den Gesamtwert', ''))

sb('adm-stammdaten', 'Stammdaten, Konfigurator und AR',
   du('Produkt anlegen', 'Beschaffungsweg, Shop-Verknüpfung, Standardplatz'),
   du('Konfigurator', 'Kunde wählt Teile'),
   erp('Warenkorb löst in echte Artikel auf', 'Lagerabgang + Kalkulation wie sonst'),
   du('AR: GLB-Modell, Maßstab 1 Einheit = 1 m', 'unkomprimiert'),
   ext('Besucher am Handy', 'Hinweis, AR-Seite, Kamera'))

sb('adm-stammdaten|Set-Vorschlag im Konfigurator', 'Wunschkonfiguration wird zum Set',
   du('Set als Artikel mit Stückliste', 'Basismodul + Module, ganze Stück, Shop-Produkt verknüpft'),
   ext('Kunde stellt zusammen', 'Länge und Module, Anordnung frei'),
   erp('Vergleicht mit allen Sets', 'gleiche Teile in gleicher Zahl, Position egal'),
   erp('Schlägt das Set vor', 'Setpreis gegen Einzelpreise, nur wenn nicht teurer'),
   ok('Eine Position zum Setpreis', 'Anordnung und Code an der Bestellung'))

sb('adm-stammdaten|Varianten: Farbe, Holz und Schuhsystem', 'Ein Shop-Produkt, mehrere Artikel',
   du('Je Typ oder Holz ein Artikel', 'eigene Stückliste, eigenes Druckteil oder Brett'),
   du('Shop-Produkt + Shop-Variante', 'z. B. Schuhsystem: SPD, Farbe bleibt frei'),
   ext('Kunde wählt im Shop', 'Farbe und Typ bzw. Holz, auch im Set'),
   erp('Variante → Artikel', 'Set: Module nach Wahl getauscht und gepackt'),
   ok('Richtiger Abgang und Bestand', 'je Variante, je Farbe, Set nach Modulen'))

sb('adm-stammdaten|Fotos und Texte je Variante', 'Fotos und Texte am Artikel, je Variante im Shop',
   du('Produkt öffnen, Reiter Fotos & Texte', '/erp → Produkt, z. B. M-SHR-SPDSL'),
   du('Texte schreiben, Fotos hochladen', 'erstes Foto = Hauptbild; optional nur bei Farbe/Holz'),
   ext('Kunde wählt die Variante', 'z. B. Schuhsystem SPD-SL'),
   erp('Tauscht Galerie und Texte', 'Set: dahinter die Hauptbilder seiner Module'),
   ok('Passend überall', 'Produktseite, Warenkorb, Bestellmail'))

sb('adm-stammdaten|AR-Ansicht „An deiner Wand ansehen“', 'AR in fünf Schritten',
   du('Modell vorbereiten', 'GLB, Meter, keine Kompression'),
   du('Am Produkt hinterlegen', 'Box „3D-Modell (AR)“'),
   du('Seite mit [l16_ar_ansicht]', 'als Ziel-Seite wählen'),
   du('Einstellungen', 'Sperrdauer, Verzögerung, Texte'),
   ext('Am Handy testen', 'mit Zollstock nachmessen'))

sb('adm-preise', 'Vom Kostenblock zum Shop-Preis',
   erp('Kalkulation', 'Material · Maschine · Handarbeit · Komponenten · Verpackung · Gebühr'),
   du('Zielmarge eintragen', 'Deckungsbeitrag II in Prozent'),
   erp('Vorschlag', 'oder „nicht erreichbar“ – das ist Information'),
   du('Als Artikelpreis übernehmen', ''),
   erp('Shop zieht nach', 'Normalpreis; ein laufendes Angebot bleibt'))

sb('adm-buchhaltung', 'Von der Rechnung zur EÜR',
   du('Beleg erfassen', 'Foto, PDF oder E-Rechnung; oder mehrere auf einmal'),
   erp('Liest Text im Browser', 'Datei verlässt das Gerät nicht'),
   du('Prüfen', 'Datum, Händler, Betrag, Konto (Suchfeld)'),
   du('Speichern / festschreiben', ''),
   erp('Hash-Kette', 'festgeschrieben = unveränderlich (GoBD)'),
   erp('EÜR, Journal, DATEV', 'rechnen aus denselben Belegen'),
   warn('Falsch? Stornieren + neu erfassen', ''))

sb('adm-buchhaltung|Dauerbuchungen und „Auf Rechnung warten“', 'Eine Dauerbuchung mit wartender Rechnung',
   erp('Termin ist fällig', ''),
   erp('Wartet auf die Rechnung', 'noch kein Beleg · Aufgabe auf „Heute“'),
   ext('Rechnung kommt', 'Abo, Telefon, Strom'),
   du('Hochladen oder fotografieren', 'Beleg-Erfassung mit erwartetem Betrag vorbelegt'),
   erp('Beleg entsteht', 'Quelle „Dauerbuchung“, Datei in der Hash-Kette'),
   warn('Kommt keine?', 'Termin mit Grund auf „Entfällt“ setzen – nichts wird gelöscht'))

sb('adm-bank', 'Vom Konto zur Zuordnung',
   ext('Bank', 'Kontoauszug, Vivid stündlich oder FinTS; Überweisungen mit Freigabe'),
   erp('Umsätze einlesen', 'Fingerabdruck verhindert Doppelte'),
   erp('Vorschläge', 'Betrag + Nummer im Zweck + Name'),
   du('Zuordnen', 'Auftrag · Shop-Bestellung · Beleg · ohne Zuordnung'),
   erp('Folge', 'Rechnung bezahlt · Zahlung in WooCommerce · verknüpft'),
   ok('Saldo → Liquidität', 'Live-Kontostand ist der Startwert'))

sb('adm-mahnwesen', 'Von der Erinnerung zur letzten Mahnung',
   erp('Offener Posten', 'B2B-Rechnung oder Shop-Vorkasse, mit Altersklasse'),
   du('Zahlungserinnerung', ''),
   du('1. Mahnung', 'neue Frist, Gebühr'),
   du('Letzte Mahnung', 'Verzugszinsen, 40 €-Pauschale bei Unternehmern'),
   erp('Mail + PDF', 'Kundenakte + Wiedervorlage + Protokoll'),
   warn('Mahnstopp', 'mit Grund und Enddatum nimmt den Posten heraus'),
   ok('Bezahlt', 'automatisch im Bankabgleich oder von Hand'))

sb('adm-steuer', 'Von den Belegen zur Voranmeldung',
   du('Kleinunternehmer?', 'Umsatzgrenzen § 19 UStG mit Hochrechnung'),
   erp('Regelbesteuerung', 'USt 19 % / 7 % aus Shop-Bestellungen (Kz 81, 86)'),
   du('Vorsteuer je Beleg', 'Satz wählen, Beleg bleibt unverändert'),
   erp('Zahllast (Kz 66)', 'je Monat oder Quartal, CSV'),
   erp('DATEV-Buchungsstapel', 'EXTF 700, SKR03, BU-Schlüssel 8 / 9'),
   ext('Steuerberatung', 'ersten Export gemeinsam prüfen'))

sb('adm-liquiditaet', 'Wie die Kurve entsteht',
   ext('Startwert', 'Live-Saldo der Vivid-Konten'),
   erp('+ Eingänge', 'offene Rechnungen zur Fälligkeit, Shop-Umsatz'),
   erp('− Ausgänge', 'Dauerbuchungen, Löhne, Einkäufe, USt-Zahllast'),
   erp('Zwölf Wochen', 'Mindestpuffer mit Warnung'),
   du('Was wäre wenn', 'Regler: Umsatz, Preise, späte Zahler, einmalige Ausgabe, Aushilfe …'),
   erp('Täglicher Überblick', 'morgens aufs Handy oder per Mail, nur wenn etwas zu tun ist'))

sb('adm-kasse', 'Marktkasse, Events und Shop-Bestellungen',
   du('Kassatag starten', 'Anlass, Kostenstelle, Wechselgeld'),
   du('Kacheln antippen → Kassieren', 'freier Betrag für Sonderfälle'),
   du('Tag abschließen', 'Kasse gezählt → Differenz'),
   erp('Tagesumsatz als Beleg', 'EÜR, Marketing und DATEV zählen ihn mit'),
   du('Shop-Bestellung erstatten', 'Menge je Position, Versand, freier Betrag'),
   warn('Rückzahlung ist endgültig', 'eigenes Recht, nur einzeln vergeben'))

sb('adm-kasse|Wie die Anmeldung abläuft', 'Eine Event-Anmeldung',
   ext('Besucher meldet sich an', 'Name, E-Mail, Einwilligung, Begleitpersonen'),
   erp('Bestätigungslink per Mail', 'bis dahin belegt die Anmeldung keinen Platz'),
   ext('Klickt auf den Link', ''),
   erp('Platz belegt – oder Warteschlange', 'Plätze zählen, nicht Anmeldungen'),
   ext('Absage über denselben Link', ''),
   erp('Erster der Warteliste rückt nach', 'Gruppen nur geschlossen'))

sb('adm-kasse|Weihnachts-Leiste im Shop', 'Die Leiste durch die Saison',
   du('Stichtag eintragen', 'Einstellungen → Plugin → Marketing'),
   erp('Ab 1. November', '„Bestellt bis … – rechtzeitig unterm Baum“'),
   erp('Nach dem Stichtag', 'Gutschein-Hinweis bis 23. Dezember'),
   ext('Kunde schließt die Leiste', 'bleibt für diese Phase zu'),
   ok('Ab 24. Dezember weg', 'nächstes Jahr wieder von selbst'))

sb('adm-kasse|Bewertungen von Gastkäufern', 'Vom Kauf zur Bewertung ohne Kundenkonto',
   ext('Kunde bestellt als Gast', ''),
   erp('Bewertungsmail nach 12 Tagen', 'je Produkt ein persönlicher Link'),
   ext('Klickt den Link', 'Formular offen, Name und E-Mail vorbelegt'),
   erp('Prüft die E-Mail gegen die Käufe', 'fremde Adresse wird abgelehnt'),
   ok('Bewertung mit „verifizierter Besitzer“', ''))

sb('adm-berichte', 'Ziele, Rückblick und Abschluss',
   du('Quartal wählen, Ziele eintragen', 'leer = kein Ziel'),
   erp('Rechnet beim Rasterwechsel um', 'Summen verteilt, Quoten bleiben'),
   erp('Stundenlohn', 'was pro gearbeiteter Stunde bleibt'),
   erp('Wochenrückblick', 'Freitag 16 Uhr per Mail, ein Tipp'),
   du('Monat abschließen', ''),
   ok('Werte eingefroren', 'ein Monatsbericht, der sich nachträglich ändert, ist keiner'))

sb('adm-live', 'Was die Wand zeigt',
   erp('Fragt jede Minute', 'hält den Bildschirm wach'),
   erp('Kennzahlen, Verkauf, Website', 'mit Zielchips'),
   erp('Produktion + Drucker', 'große Kacheln mit Fortschritt'),
   erp('Aufgaben aus „Heute“', 'Wandnutzer: alle, ohne persönliche Mails'),
   warn('Verbindung weg?', 'der letzte Stand bleibt stehen'))

sb('adm-live|Besucher', 'Wer ist gerade auf der Website – ohne Cookie',
   ext('Besucher öffnet eine Seite', 'ohne Einwilligungsbanner, nichts wird im Browser gespeichert'),
   erp('Seite meldet sich beim Öffnen', 'mit einer Zufallsnummer, die nur im Tab lebt; mit Live-Takt jede Minute'),
   erp('Server hält nur die Seite fest', 'Pfad, Titel, Bereich, Gerät – keine IP-Adresse, kein Browsername'),
   du('„Besucher“ ansehen', 'Verkauf → Besucher, Reiter Jetzt aktualisiert jede Minute'),
   warn('Tab zu oder 150 Sekunden still', 'die Seite verschwindet aus der Anzeige'),
   erp('Reiter „Verlauf“', 'Aufrufe nach Tag, Wochentag und Uhrzeit: wann ist viel los?'),
   erp('Reiter „Wege“', 'zählt nur Schritte von Seite A nach B je Tag, ohne zu merken, wer es war'),
   erp('Produkte, Kampagnen, Suche, Fehlerseiten', 'weitere anonyme Tageszähler, 90 Tage'))

sb('adm-pruefung', 'Zwei Prüfungen',
   du('Systemprüfung', 'nach größeren Änderungen'),
   erp('Sucht Widersprüche', 'zurückgezogene Revision, stillgelegte Position, Gerät ohne Daten'),
   du('Kettenprüfung', ''),
   erp('Jeder Eintrag enthält den Hash des Vorgängers', ''),
   warn('Bruch', 'die Meldung sagt, an welcher Stelle'))

sb('adm-pruefung|Serverlast', 'Was den Server unnötig belastet',
   du('Systemprüfung starten', 'Bereich „Serverlast“'),
   erp('Pi-Programm mit altem Long-Polling?', 'schickt noch wait > 0'),
   erp('Mehr als 500 Fehlschläge?', 'geplante Hintergrundaufgaben'),
   erp('Live-Takt an? Option über 1 MB?', 'jede offene Seite fragt jede Minute · großes Protokoll'),
   warn('Warnung mit Abhilfe', 'Pi aktualisieren, Ursache beheben, Häkchen entfernen'))

sb('adm-import', 'Daten aus einer Tabelle übernehmen',
   du('Blätter als CSV', 'Artikel zuerst, dann Druckjournal'),
   du('Datei lesen', 'Spalten den Feldern zuordnen'),
   du('Vorschau erstellen', 'Datei erneut wählen'),
   warn('Vorschau lesen', ''),
   du('Import jetzt durchführen', ''),
   ok('Verfahrensdokumentation', 'liest die Werte beim Erzeugen frisch – einmal jährlich als PDF ablegen'))

svg('adm-pi', 'Die Dienste holen ab – nichts wird hineingeschickt', '''
<svg class="sv" viewBox="0 0 760 340" role="img" aria-label="Raspberry Pi und Slicing-Rechner bauen ausgehende HTTPS-Verbindungen zur Website auf und fragen dort nach Aufträgen. Der Bambu-Drucker hängt im lokalen Netz am Pi. Optional klingelt WordPress über Home Assistant per MQTT, damit der Pi sofort nachfragt.">
<defs><marker id="pf-pi" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse"><path class="sv-pf" d="M0 0 L10 5 L0 10 z"/></marker></defs>
<rect class="sv-flaeche" x="10" y="10" width="740" height="320" rx="14"/>
<rect class="sv-box ext" x="30" y="40" width="170" height="76" rx="10"/>
<text class="sv-t" x="115" y="72">Bambu-Drucker</text><text class="sv-s" x="115" y="92">LAN-Modus</text>
<rect class="sv-box ext" x="290" y="40" width="170" height="76" rx="10"/>
<text class="sv-t" x="375" y="66">Raspberry Pi</text><text class="sv-s" x="375" y="86">Bambu-Bridge,</text><text class="sv-s" x="375" y="102">Etikettendrucker</text>
<line class="sv-l" x1="200" y1="78" x2="288" y2="78" marker-end="url(#pf-pi)" marker-start="url(#pf-pi)"/>
<text class="sv-s" x="245" y="68">LAN</text>
<rect class="sv-box ext" x="290" y="236" width="170" height="76" rx="10"/>
<text class="sv-t" x="375" y="262">Slicing-Rechner</text><text class="sv-s" x="375" y="282">OrcaSlicer, Docker</text><text class="sv-s" x="375" y="298">(x86, im Betrieb)</text>
<rect class="sv-box du" x="290" y="138" width="170" height="76" rx="10"/>
<text class="sv-t" x="375" y="164">Türklingel</text><text class="sv-s" x="375" y="184">Home Assistant</text><text class="sv-s" x="375" y="200">(optional, per MQTT)</text>
<rect class="sv-box erp" x="560" y="40" width="170" height="272" rx="10"/>
<text class="sv-t" x="645" y="70">Website</text><text class="sv-s" x="645" y="92">WordPress + ERP</text>
<text class="sv-s" x="645" y="130">Warteschlangen für</text><text class="sv-s" x="645" y="148">Etiketten, Bambu-</text><text class="sv-s" x="645" y="166">Aufträge und Slicing</text>
<text class="sv-s" x="645" y="204">Token: nur die</text><text class="sv-s" x="645" y="222">Prüfsumme wird</text><text class="sv-s" x="645" y="240">gespeichert</text>
<line class="sv-l" x1="460" y1="70" x2="558" y2="70" marker-end="url(#pf-pi)"/>
<text class="sv-s" x="509" y="60">fragt an</text>
<line class="sv-l" x1="460" y1="274" x2="558" y2="274" marker-end="url(#pf-pi)"/>
<text class="sv-s" x="509" y="264">fragt an</text>
<line class="sv-l strich" x1="558" y1="176" x2="462" y2="176" marker-end="url(#pf-pi)"/>
<text class="sv-s" x="509" y="166">klingelt</text>
<line class="sv-l strich" x1="375" y1="138" x2="375" y2="118" marker-end="url(#pf-pi)"/>
<text class="sv-s" x="405" y="132">sofort</text>
</svg>''', hinweis='Alle Pfeile gehen von innen nach außen: Pi und Slicing-Rechner fragen bei der Website an, nie umgekehrt. Kein Port am Router, kein offener Port auf dem Pi. Ohne Klingel fragen sie mit wachsenden Pausen nach (bis 60 s).')

sb('adm-pi|Lieferschein-Drucker (A4) einrichten', 'Den A4-Drucker für Lieferscheine einrichten',
   ext('setup-samsung.sh auf dem Pi', 'CUPS-Queue samsung_a4, A4, 600 dpi'),
   du('Drucker „a4“ anlegen', 'Mehr → Etikettendrucker, Token kopieren'),
   ext('Instanz haster-print@a4', 'a4.env mit Token und Queue'),
   du('Testseite „A4-Blatt“', ''),
   du('Einstellung einschalten', '„Lieferschein automatisch drucken“'),
   warn('Fehler?', 'zwei neue Versuche, dann „Fehler“ → „Erneut senden“'))

sb('adm-pi|Bambu-Lab-Drucker anbinden', 'Einen Bambu-Drucker anbinden',
   ext('LAN-Modus am Drucker', 'IP, Zugangscode, Seriennummer'),
   ext('Feste IP im Router', ''),
   du('„Bambu-Drucker anlegen“', 'ID, Name, IP, Code, Seriennummer, Gerät'),
   du('Token übernehmen', 'wird nur einmal angezeigt'),
   ext('install-bambu-bridge.sh auf dem Pi', ''),
   ok('Karte steht auf „Online“', 'nach etwa einer Minute'))

sb('adm-pi|Slicing-Worker für die Plattenanordnung', 'Automatisch slicen einrichten',
   ext('Worker-Rechner mit Docker', 'OrcaSlicer'),
   du('Worker-Token erzeugen', 'und in .env.slicing eintragen'),
   du('Drei Profile exportieren', 'Drucker · Filament · Prozess'),
   du('Material + Druckermodell zuordnen', 'hochladen'),
   du('Testplatte slicen', 'Druckvorschau in Bambu Studio ansehen'),
   warn('Fehlgeschlagen?', 'Grund steht unter dem Status → beheben → „Erneut slicen“'))

sb('adm-pi|Slicer-Einstellungen im ERP', 'Brim, Infill und Stützen im ERP einstellen',
   du('Profil wählen', '„Slicer-Einstellungen“ am Slicing-Profil'),
   du('Werte eintragen', 'leeres Feld = Wert aus der Profildatei'),
   erp('Setzt die Werte ein', 'beim Ausliefern des Prozessprofils an den Worker'),
   ok('Neue Platten slicen mit den Werten', 'schon geslicte bleiben unverändert'))

sb('adm-pi|Slicing-Worker fernsteuern', 'Den Slicing-Worker aus dem ERP steuern',
   ext('Worker meldet sich', 'jede Minute: Version, OrcaSlicer, letzter Fehler'),
   erp('Antwortet', 'mit Einstellungen und offenem Befehl'),
   du('Knopf drücken', 'Neustart · Protokoll holen · Aktualisieren'),
   ok('Worker führt aus', 'zwischen zwei Platten, in 1 bis 2 Minuten'))

sb('adm-pi|OCR-Worker für Belege', 'Belege genauer lesen lassen',
   du('Beleg hochladen oder fotografieren', 'die schnelle Erkennung füllt sofort vor'),
   erp('Auftrag für den OCR-Worker', 'nur wenn der Worker erreichbar ist'),
   ext('Worker auf dem Unraid-Server', 'holt den Auftrag ab, liest, schickt den Text'),
   ok('Felder werden verbessert', 'nach etwa 10 bis 60 Sekunden, nur ungeänderte Felder'),
   warn('Worker aus?', 'dann bleibt es bei der schnellen Erkennung'))

sb('adm-automatisch', 'Was ohne Zutun läuft',
   erp('Action Scheduler', 'gehört zu WooCommerce'),
   erp('Bei Ereignissen', 'Lagerabgang, Storno, „wieder verfügbar“'),
   erp('Zeitgesteuert', 'Bankabruf stündlich · Mails · Sendungsverfolgung · Wartung der Warteschlangen'),
   erp('Versetzt', 'Wartung und Mailabruf starten in verschiedenen Minuten'),
   warn('Ohne Besucher oder Cron', 'bleiben Aufgaben liegen → WooCommerce → Status → Geplante Aktionen'))

sb('adm-livegang', 'Sauber starten',
   du('Datenbanksicherung', 'es gibt keinen Papierkorb'),
   du('Beide Listen lesen', 'was bleibt · was gelöscht wird'),
   du('Bestätigen', 'gilt zehn Minuten'),
   warn('Jetzt endgültig löschen', 'genau einmal, am Tag vor dem Start'),
   ok('Hash-Kette beginnt bei null', ''))

sb('adm-sicherung', 'Was wann gesichert wird',
   du('Vor jedem Update', 'Datenbank'),
   du('Vor dem Livegang', 'Datenbank'),
   du('Vor „Alle Preise übertragen“', 'Datenbank'),
   du('Laufend', 'Datenbank + wp-content/uploads (Belege, Modelle, lw16-mail)'),
   ok('Wöchentlicher Datenexport per Mail', 'ersetzt keine Serversicherung'))

sb('adm-fehler', 'Wenn etwas nicht geht',
   du('Meldung zu Ende lesen', ''),
   du('Beobachtung in der Tabelle', ''),
   erp('Ursache + Abhilfe', ''),
   warn('Immer zuerst', 'WooCommerce aktiv? Permalinks gespeichert? Recht vorhanden?'))

sb('adm-mailbox', 'Von IONOS ins ERP und zurück',
   du('Postfach bei IONOS anlegen', ''),
   du('Mailbox → Postfächer', 'Bezeichnung, Adresse, Passwort, Besitzer'),
   du('Verbindung testen', 'Eingang und Ausgang müssen ein Häkchen haben'),
   erp('Holt Mails per IMAP', 'alle 30 Minuten (einstellbar), beim Öffnen, „Jetzt abrufen“'),
   du('Lesen, antworten, weiterleiten', 'Signatur + Layout der Shop-Mails'),
   ext('Gesendet über IONOS-SMTP', 'landet auch im Gesendet-Ordner bei IONOS'))

sb('adm-shopmails', 'Wie der Shop seine Mails sendet',
   du('Verkauf → Newsletter → Shop-Mails', 'Postfach wählen, Verbindung testen'),
   du('Testmail an dich', 'prüft den ganzen Weg wie eine echte Shop-Mail'),
   du('Häkchen setzen und speichern', 'ab dann gehen alle Shop-Mails über das Postfach'),
   erp('Setzt den Zugang beim Senden', 'Passwort liegt nur im Postfach, nicht doppelt'),
   ext('Gesendet über IONOS-SMTP', 'Bestellmails, Passwort-Reset, Rechnungen, Kontaktformular'),
   ok('Liste der letzten 50 Mails', 'mit Fehlertext, wenn etwas schiefgeht'))

sb('adm-google-feed', 'Wie deine Produkte zu Google kommen',
   du('Produkt pflegen', 'Bild, Beschreibung, Preis, SEO-Titel'),
   erp('Erzeugt den Feed', '/google-produkte.xml, immer aktuell'),
   du('Feed im Merchant Center eintragen', 'einmalig, Abruf täglich'),
   ext('Google prüft die Produkte', 'Fehler stehen im Merchant Center'),
   ok('Kostenlose Einträge', 'ohne Werbekosten'))

sb('adm-garage', 'Woher GARAGE-Einstieg und Verfügbarkeitstext kommen',
   du('Produkt „GARAGE“ pflegen', 'Preis, Bild, Varianten und Nachbestellung in WooCommerce'),
   erp('Startseite zeigt den GARAGE-Einstieg', 'Preis und Bild kommen aus dem Produkt'),
   erp('Produktseite fragt die Varianten', 'ist eine ohne Bestand bestellbar, gilt „Wird für dich gefertigt“'),
   ext('Kunde wählt Variante', 'Text und Kaufbutton passen zusammen'),
   ok('Genau ein Verfügbarkeitstext', 'keine Warteliste neben einer bestellbaren Variante'))

sb('adm-wand', 'Wie die Wand-Animation ihre Texte und Preise bekommt',
   du('Produkte pflegen', 'Name, Kurzbeschreibung, Preis und Veröffentlichung in WooCommerce'),
   erp('Startseite liest die Produkte', 'Kürzel am Anfang des Slugs: bsm, hmhr, bhr, fhr, mfa, shr'),
   erp('Wand baut sich beim Scrollen auf', 'fertige Wand, dann Stange, dann Modul für Modul'),
   ext('Besucher klickt', 'Link zum Produkt oder zu den Sets GARAGE und FULL STACK'),
   ok('Ohne Bewegung', 'fertige Wand mit Modulliste, auch ohne JavaScript'))

sb('adm-kontakt', 'Vom Kontaktformular ins ERP',
   ext('Besucher schreibt', 'Name, E-Mail, Nachricht, Einwilligung'),
   erp('Prüft den Spam-Schutz', 'Köderfeld, Mindestzeit, Links, Begrenzung je Adresse'),
   erp('Speichert die Anfrage', 'Verkauf → Kontaktanfragen'),
   erp('Sendet dir eine Mail', 'Antworten geht direkt an den Besucher'),
   du('Antworten', 'per Mail oder über den Link in der Liste'),
   ok('Als erledigt markieren', 'oder löschen, wenn nicht mehr nötig'))

sb('adm-chat', 'Vom Chat auf der Website zur Antwort',
   ext('Besucher schreibt', 'Sprechblase unten rechts'),
   erp('Speichert und meldet', 'Verkauf → Chat · Push · Mail beim neuen Chat'),
   erp('Chatbot antwortet', 'nur bei erkanntem Stichwort: Versand, Montage, Bestellstatus'),
   du('Antworten', 'im ERP, auch mit Textbaustein'),
   erp('Zeigt die Antwort im Chat', 'ungelesen nach 3 Minuten: zusätzlich per Mail'),
   ok('Als erledigt markieren', 'nach 12 Monaten löscht das ERP den Chat'))

sb('adm-claude', 'Wie Claude Shop und ERP liest',
   du('Schlüssel anlegen', 'ERP → Mehr → Claude-Zugang'),
   du('Adresse mit Schlüssel', 'in claude.ai als Connector eintragen'),
   ext('Claude fragt', 'Tagesüberblick, Bestellungen, Routen, Datenbank (lesend)'),
   erp('Prüft und begrenzt', 'nur SHA-256 gespeichert · SQL nur lesend · Drosselung'),
   ok('Morgenbericht', 'mit Handlungsanweisungen'),
   warn('Schlüssel verloren?', 'Löschen – er gilt sofort nicht mehr'))

sb('adm-erp', 'Offline, Storno, Deinstallation',
   ext('Netz weg', 'Buchungen werden vorgemerkt'),
   erp('Netz zurück', 'sie werden gesendet'),
   du('Bestellung storniert / erstattet', ''),
   erp('Rechnung storniert, Gegenbuchung, Lager zurück', 'nichts wird gelöscht'),
   warn('Ware schon beim Kunden?', 'Lagerrückbuchung abschalten, erst bei Retoure buchen'),
   warn('Plugin löschen', 'Daten bleiben (GoBD) – alles löschen nur mit LW16_REMOVE_ALL_DATA'))


# ---------------------------------------------------------------- Ausgabe
def render(key, spec):
    """HTML eines Schaubilds. Reine Funktion – der Generator schreibt sie ins Dokument."""
    kopf = '<div class="sb-kopf">Schaubild · %s</div>' % escape(spec['titel'])
    if 'svg' in spec:
        body = spec['svg'].strip()
        leg = ''
    else:
        items = []
        used = []
        for kind, titel, text, alt in spec['schritte']:
            if kind not in used:
                used.append(kind)
            li = '<li class="%s"><b>%s</b>' % (kind, escape(titel))
            if text:
                li += '<span>%s</span>' % escape(text)
            if alt:
                li += '<ul class="alt">%s</ul>' % ''.join('<li>%s</li>' % escape(a) for a in alt)
            items.append(li + '</li>')
        n = len(items)
        spalten = {1: 1, 2: 2, 3: 3, 4: 4, 5: 5, 6: 3, 7: 4, 8: 4, 9: 5, 10: 5}.get(n, 5)
        body = '<ol class="fluss c%d">\n\t' % spalten + '\n\t'.join(items) + '\n</ol>'
        order = ['du', 'erp', 'ext', 'warn', 'ok']
        leg = '<p class="sb-leg">%s</p>' % ' '.join(
            '<span class="%s">%s</span>' % (k, LEGENDE[k]) for k in order if k in used)
    unter = '<p class="sb-unter">%s</p>' % escape(spec['hinweis']) if spec.get('hinweis') else ''
    label = escape('Schaubild: ' + spec['titel'], quote=True)
    return '<figure class="schaubild" role="group" aria-label="%s">\n%s\n%s\n%s%s\n</figure>' % (
        label, kopf, body, leg, ('\n' + unter) if unter else '')
