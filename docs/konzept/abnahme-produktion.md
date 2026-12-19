# Abnahme Produktion (Etappe 4): ein realer Druck auf `x1c_1`

Schritt-für-Schritt-Prüfung, die **du** durchführst. Sie ist vorbereitet, aber nicht ausgeführt:
Es wurde kein Druck ausgelöst und nichts im Live-Shop geschrieben. Artikel und Zeitpunkt wählst du.

## Vorbedingungen

- ERP auf Version 0.149.0 oder neuer (DB 81, Tabelle `lw16_bambu_bed_releases` vorhanden).
- Die Bridge auf dem Pi läuft und ist unverändert (nur Server-Seite wurde angepasst). `x1c_1` ist online (Bambu-Lab-Drucker → Status grün).
- Der Artikel ist ein **Druckartikel** (Beschaffung „druck“) mit vollständigen Druckstammdaten in der Produktakte (Karte „Druckdaten“): Projektdatei, Material und Farbe, Teile je Platte, Slicing-Profil für das Modell von `x1c_1`, `x1c_1` als kompatibler Drucker. Fehlt etwas, erscheint er in Heute → Arbeitslisten → Produktion als „Nicht planbar“.
- Filament in der passenden Farbe liegt im AMS bzw. auf der Rolle, Platte am Drucker ist leer und sauber.
- Der Artikel hat im Lager einen **Bestand von 0** (oder bekannt klein) in genau dieser Farbe. Merke dir den Bestand vorher.
- Automatisch planen ist in den Einstellungen an (Standard).
- **Testauftrag:** ein Auftrag mit genau diesem Artikel (Menge 1), als Testbestellung im Shop angelegt (nicht an einen echten Kunden). Er darf nicht versendet werden.
- Ein Etikettendruck ist nicht Teil der Abnahme (Drucker `a4` bleibt unberührt).

## Schritte und was du siehst

| # | Du tust | Ansicht | Erwartung |
|---|---|---|---|
| 1 | Testauftrag mit dem Artikel anlegen. | Heute → Arbeitslisten → Aufträge | Auftrag steht auf *wartet auf Ware*; Blockade nennt den Artikel. |
| 2 | Kurz warten (Neuberechnung am Ende der Anfrage). | Lager → Bestand, Zeile des Artikels | Bedarfszeile: Auftragsmenge 1 (plus Lagermenge, falls Sollbestand gesetzt), netto > 0. |
| 3 | Beobachten, nicht klicken. | Heute → Arbeitslisten → Produktion | Neue Platte „automatisch“, Priorität „gibt #Nr frei“, Zustand `geplant` → `slicing` → `bereit` (nach dem Slicen). Zweimal Neuberechnen erzeugt keine zweite Platte. |
| 4 | Prüfe die Plattenkarte. | `#/platte/<id>` | Nur **eine Farbe** auf der Platte, Menge passend zum Bedarf. |
| 5 | Am Drucker Platte kontrollieren, dann **„Platte frei“** melden (einmal, ruhig auch zweimal klicken). | Plattenkarte bzw. Bambu-Lab-Drucker | Eine Freigabe. Ein zweiter Klick ändert nichts (in `lw16_bambu_bed_releases` genau eine offene Zeile). |
| 6 | Auf den Start warten. | Produktion, Bambu-Lab-Drucker | Job wird geclaimt (Freigabe verbraucht, `consumed_by_job` gefüllt), dann `druckt` mit Restzeit und Prozent. Meldest du jetzt erneut „Platte frei“, startet nichts Zweites. |
| 7 | Druck abwarten. | Arbeitsliste Produktion | Zustand `druckt · noch … (…%)`. |
| 8 | Nach Ende: Platte abräumen. | Arbeitsliste Produktion | Zustand `abräumen`. |
| 9 | **Ist melden:** Gut- und Ausschussmenge je Position (bei einem Teil: 1 gut). | Plattenkarte → Ist melden | Meldung gebucht, Platte `erledigt`. |
| 10 | Bestand und Auftrag prüfen. | Lager → Bestand; Heute → Aufträge | Zugang gebucht, dem Testauftrag zugeteilt; **Auftrag wird `pickbereit`**. Restbestand = Zugang − 1. Die Produktions-Arbeitsliste ist leer. |

## Zusatzprüfungen (optional, getrennt durchführen)

- **Ausschuss:** Platte mit zwei Teilen planen, bei der Meldung 1 gut / 1 Ausschuss (Ursache Pflicht). Erwartung: Nur 1 wird gebucht, der Restbedarf (1) wird **einmal** neu gerechnet und als eine neue Platte geplant, nicht doppelt.
- **Abbruch am Drucker** (Druck von Hand stoppen): Job `failed`, Zeile `fehlgeschlagen`, Restbedarf sofort neu gerechnet; die Platte bleibt bis zur Meldung mit 0 gut offen. Der nächste Druck braucht eine **neue** „Platte frei“-Meldung.
- **Unklar:** Bridge während des Druckens kurz trennen. Zeile `unklar` mit Link „klären“, der Drucker bleibt gesperrt, bis geklärt ist.

## Danach aufräumen

- Testauftrag stornieren (Ware wird zurückgelegt) bzw. nicht versenden.
- Den gedruckten Testartikel bei Bedarf per Korrekturbuchung entfernen.

## Wenn etwas anders aussieht

- Kein Job startet: Gibt es eine offene Freigabe? (Ein Abbruch vor dem Druckstart gibt sie nicht zurück.)
- Platte erscheint nicht: Arbeitsliste Produktion, Zeile „Nicht planbar“ nennt die fehlende Druckstammdate.
- Auftrag bleibt wartend: Menge der Meldung (nur Gutteile zählen) und Vorrang anderer wartender Aufträge prüfen.
