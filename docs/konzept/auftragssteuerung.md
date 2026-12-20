# Konzept: Auftrags- und Produktionssteuerung

Stand 19.12.2026, Plugin 0.143.0. Entwurf zur Abstimmung, noch nichts umgesetzt.

> **Ausgeklammert (Entscheidung des Nutzers, 19.12.2026):** Der Etikettendruck bleibt, wie er ist, über den Drucker `a4`. Druckerwahl, Druck-Warteschlange und Pi-Client werden in keiner Etappe verändert. Das ERP reiht das Label nach dem Erzeugen weiter so ein wie heute.

Kennzeichnung in diesem Dokument:

- **[Code]** steht so im Plugin-Code und wurde dort gelesen.
- **[Live]** wurde im Shop lindenweg16.de nur lesend beobachtet (Datenbank, 19.12.2026).
- **[Annahme]** muss noch geprüft oder entschieden werden.

---

## 1. Bestandsaufnahme

### 1.1 Was der Shop heute zeigt [Live]

| Punkt | Befund |
|---|---|
| Bestellungen | 5 insgesamt (4 storniert, 1 abgeschlossen). Echte Last gibt es noch nicht, deshalb kann man gut umbauen. |
| Artikelstamm | 50 Artikel: 11 Druck, 11 Montage, **28 Zukauf**. Zukauf ist also kein Randfall. |
| Sollbestände | 16 Einträge in `lw16_stock_targets` (Artikel + Farbe + `target_qty`). Ein Mindestbestand fehlt. |
| 3D-Drucker | 1 Bambu-Drucker `x1c_1`, angebunden über die Bambu-Bridge. `bed_clear` = 1. |
| Bambu-Jobs | 11 fertig, 4 fehlgeschlagen, 9 abgebrochen; 49 angeordnete Platten (`bambu_plate_jobs`). |
| Etikettendrucker | Angelegt: `eg_dhl`, `a4`, `test`. Laut Nutzer laufen die Etiketten über `a4`, und das bleibt so. |
| DHL | 7 Labels erzeugt. Der Weg ist also schon mindestens im Test gelaufen. |
| Picklisten | 8 Listen im Modul Betrieb, 0 im Lager-Hub. Der Hub ist offenbar nicht im Einsatz. |

### 1.2 Wiederverwendbar, nach Thema

**Auflösung von Sets und Konfigurator**

- [Code] `OrderLines::for_item()` → `Variants::lines()` löst eine Bestellposition in Artikel + Farbe auf. Sets mit wählbaren Modulen werden in Module zerlegt. `BomResolver` löst Stücklisten rekursiv auf (Rohling → Halbzeug → Modul).
- [Code] Der Konfigurator legt jedes Modul als eigene Bestellposition an. An der Position stehen lesbar Gruppe, Position, Anordnung und Konfigurationscode (`CartIntegration::save_to_order`).
- **Lücke [Code]:** Die Auflösung läuft bei **jedem Aufruf neu gegen den heutigen Katalog** (`OrderLines::context()`). Es gibt keine eingefrorene Zusammensetzung am Auftrag. Ändert sich eine Stückliste oder Variantenzuordnung, ändern sich auch Reservierung, Pickliste und Bedarf alter, noch offener Aufträge.
- **Neu:** Snapshot der aufgelösten Zeilen beim Eingang (Tabelle `lw16_order_lines`: Auftrag, Position, Artikel, Farbe, Menge, Herkunft Set/Einzeln, Stücklistenstand). Alle Leser (Reservierung, Pickliste, Bedarf, Versandgewicht) lesen ab dann nur diese Tabelle.

**Bestand und Reservierung**

- [Code] Bestand ist ein Bewegungskonto (`StockLedger`, `StockRepository`); einen Bestandswert, der wegdriften kann, gibt es nicht. Kommissionsware ist getrennt geführt.
- [Code] `StockOwnership`: Für Artikel in `lw16_articles` bucht nur Betrieb, nicht das ältere Inventory-Modul. `WooStockSync` schaltet den WooCommerce-Lagerabzug für diese Produkte ab und schreibt den freien Bestand in den Shop. **Doppelabzug ist damit schon geregelt.**
- [Code] `OrderAllocation`: verbindliche Reservierung je Auftrag, Artikel und Farbe, verteilt nach Bestellnummer (FIFO). Bereits Zugesagtes bleibt am Auftrag. Die Sperre ist `SELECT … FOR UPDATE` auf einer Optionszeile; gleichzeitige Bestellungen sind also serialisiert.
- [Code] Reserviert werden Aufträge in `processing` **und** `on-hold`, also auch unbezahlte Vorkasse. `pending` reserviert nicht.
- [Code] `ShopStock` rechnet den freien Bestand (physisch − reserviert).
- **Lücken:** Die Reservierungen liegen als ein JSON in einer Option. Das funktioniert, ist aber schwer abfragbar (kein „welche Aufträge warten auf Teil X“ per SQL) und wird mit jedem Statuswechsel komplett neu gerechnet. Eine Vorrangregel außer der Bestellnummer gibt es nicht. Physisch / reserviert / frei wird nicht durchgängig nebeneinander angezeigt.

**Pickliste und Kommissionieren**

- [Code] `AutoPickliste` legt bei `processing` automatisch eine Pickliste an (sortiert nach Lagerplatz) und storniert sie bei Storno. `lw16_picklist_items` hat `qty_required`, `qty_picked`, `picked_by`, `picked_at`; die Restmenge ergibt sich daraus.
- [Code] `OrderPicking`: eigener Bestellstatus `wc-kommissioniert`. Gescannt wird je Position, der Zählstand liegt an der Bestellung (Handy und Packtisch sehen denselben Stand).
- [Code] Ablauf heute in `Screens`: kommissionieren → „Gepackt“ (`_lw16_erp_packed_at`) → „Versendet“ (`mark_shipped`: bucht Abgang, Status `completed`, Versandmail).
- [Code] Der Lager-Hub (`Lager/Picklisten`) kann bereits „fehlmenge“ mit Ist < Soll melden, mit Versionszähler gegen Konflikte. [Live] Er wird nicht genutzt.
- **Lücken:** Keine Übernahme durch eine Person (es gibt kein Feld „bearbeitet von“ am Auftrag, nur `picked_by` je Zeile). Eine Fehlmenge im Betrieb-Weg löst keinen Folgeprozess aus. Zwei Pickwege (Betrieb und Lager-Hub) existieren nebeneinander, dazu das alte `Inventory/PickListGenerator`.

**Montage und Prüfung**

- [Code] `Assembly` + `WorkOrderRepository`: Fertigungsaufträge für Halbzeuge und Module mit Materialliste, Uhr, Fertigmeldung und Buchung. Ein Auftrag entsteht erst, wenn alle Teile da sind.
- **Lücke:** Das gilt für die Fertigung aufs Lager. Ein Schritt „Montage/Prüfung für *diesen Kundenauftrag* vor dem Versand“ fehlt.

**DHL, Etikettendruck, Dokumente, Versand**

- [Code] `DhlShipping::create_label()`: Label über die DHL-API, Ablage als Datei, `lw16_shipping_labels`, Porto aus Vertragspreisen, Sandbox vorhanden (`DhlSandbox`).
- [Code] Gewicht: gewogenes Bauteilgewicht aus dem Artikelstamm, sonst Shop-Gewicht, plus Verpackungszuschlag aus den Einstellungen. Produkt (Paket/Warenpost) aus Formular oder Standard. **Paketmaße gibt es nicht.**
- [Code] Nach erfolgreichem Label und Ablage: `PrintQueueService::maybe_enqueue_for_label()` → Druckauftrag an den eingestellten Drucker (im Betrieb `a4`, bleibt so). Der Pi holt ihn per Pull ab (`haster_print_client.py`, CUPS oder brother_ql). Der Claim ist ein bedingtes UPDATE, kein Job wird zweimal ausgeliefert.
- [Code] Lieferschein/Versandbogen gehen an den A4-Drucker (`lieferschein_druck_drucker`).
- [Code] Rechnung: `AccountingModule` erzeugt sie bei `completed` und storniert sie bei `cancelled`/`refunded`.
- [Code] Versandmail mit Tracking: `Versandmail::nach_versand()` in `mark_shipped`.
- [Code] `DhlTracking` + Cron aktualisieren den Sendungsstatus; `ShippingMonitor` zeigt Auffälligkeiten.
- **Lücken bei der Idempotenz [Code]:**
  - Der Schutz gegen ein zweites Label ist nur die Abfrage `DhlLabelRepository::for_order()` **vor** dem API-Aufruf, ohne Sperre. Zwei Klicks oder zwei Stapel-Läufe kurz hintereinander können beide durchkommen und zwei Sendungen kaufen.
  - Eine Antwort, die nicht eindeutig ist (Timeout nach dem Absenden), wird als Fehler behandelt. Ein erneuter Versuch erzeugt dann womöglich eine zweite Sendung.
  - Etikettendruck und Nachdruck: ausgeklammert, bleibt wie heute.

**Produktion**

- [Code] `DemandPlanner`: Bedarf aus offenen Aufträgen + Sollbestand (+ Merkliste, weich), über alle Stufen, verrechnet mit Bestand und „in Arbeit“ (`RunRepository::in_work()`).
- [Code] `PlateService` / `Nesting/*`: ordnet Teile dynamisch auf der Platte an (`RasterPacker`, `PlateComposer`, Ausschlusszonen, Kippung), erzeugt die Projekt-3MF. `SlicingService` + `slicing_worker.py` slicen im Hintergrund, `SlicingProfileRepository` hält die Druckprofile.
- [Code] `PlateSchedule` / `PlateQueue`: Reihenfolge nach Zeitfenstern; Platten für Bestellungen zuerst.
- [Code] `BambuJobRepository`: Zustände `wartet_fach → queued → claimed → uploading → printing → completed | failed | cancelled`, dazu `unklar`, wenn der Ausgang nach einem Verbindungsabbruch nicht feststeht. `unklar` sperrt den Drucker, bis jemand klärt. **Das ist genau die gewünschte Vorsicht.**
- [Code] „Platte frei“: `bed_clear` am Drucker. Die Bridge bekommt nur einen Job, wenn `bed_clear = 1` **und** kein aktiver Job läuft. Zurückgesetzt wird es, sobald der Drucker einen Druckbeginn meldet.
- [Code] `RunFlow`: Werkstatt-Platte `freigegeben → ruesten → druckt → zu_melden → erledigt | abgebrochen`. Bei der Ist-Meldung bucht `PrintJobRepository` den Zugang.
- [Code] `Procurement`: Bestellen → Unterwegs → Eingegangen, mit Lagerbuchung.
- **Fehler in der Mengenlogik [Code, nicht im Test nachgestellt]:** Der Sollbestand-Bedarf ist `target_qty − physischer Bestand`. Danach zieht der Planer den Bestand **noch einmal** ab (`need = gross − have − in_work`). Mit dem Beispiel aus der Anforderung (3 Aufträge, 2 im Regal, Soll 5 frei) ergibt das: brutto 3 + (5 − 2) = 6, netto 6 − 2 = **4**. Richtig wäre **6** (1 für Aufträge + 5 fürs Lager). Außerdem rechnet die Planungsstufe je Artikel, nicht je Farbe.
- **Lücken:** Kein Mindestbestand (nur Soll). Die Planung startet nicht von selbst (nur Anzeige). Es fehlt eine Zuordnung „welche Datei/Profil/Stück je Platte/Drucker je Artikelvariante“ als Stammdatum. „Platte frei“ ist ein Merker, keine einmalige Freigabe: Endet ein Job, bevor der Drucker einen Start meldet (z. B. Abbruch beim Hochladen), bleibt `bed_clear = 1` stehen und der nächste Job darf auf eine womöglich belegte Platte. Eine Freigabe fertiger Teile an wartende Aufträge geschieht heute nur indirekt über die Neuberechnung der Reservierung.

**Oberfläche und Regeln**

- [Code] `ProcessState::shipping()` ist bereits eine gemeinsame Regel (`pick`/`pack`/`send`/`done`/`blocked`) für Auftragsakte und Aufgaben. `ProcessCases` hat Klärfälle mit `claim`/`resolve`.
- [Code] `Tasks` („Heute“) sammelt Aufgaben über alle Bereiche.
- **Stichproben statt Gesamtmenge [Code]:** `OrderProcess::tasks()` holt nur die 8 ältesten offenen Bestellungen, die Versandansicht 100, der Startseiten-Block die 6 neuesten. Kennzahlen wie „ältester Auftrag“ oder „überfällig“ beruhen damit auf einer Teilmenge.
- [Code] Die Regel „ein Label ist kein Versand“ ist schon eingehalten: `done` entsteht nur über `completed`, und `mark_shipped` setzt `completed`.

### 1.3 Zusammenfassung

| Baustein | Vorhanden | Umbau | Neu |
|---|---|---|---|
| Set-/Konfigurator-Auflösung | Regeln (`Variants`, `BomResolver`) | — | Snapshot am Auftrag |
| Bestand / Doppelabzug | Bewegungskonto, `StockOwnership`, `WooStockSync` | — | — |
| Reservierung | `OrderAllocation` mit Sperre | eigene Tabelle, Vorrangregel | Anzeige physisch/reserviert/frei, erwartete Verfügbarkeit |
| Pickliste | `AutoPickliste`, `OrderPicking`, Hub-Fehlmenge | einen Pickweg festlegen | Übernahme, Fehlmenge → Folgeprozess |
| Montage/QS | `Assembly`, `WorkOrderRepository` | — | Auftragsschritt vor Versand |
| DHL-Label | `DhlShipping`, Sandbox | Sperre + Idempotenzschlüssel | Zustand „Label unklar“, Abgleich |
| Etikettendruck | Druck-Warteschlange + Pi, Drucker `a4` | — | ausgeklammert |
| Dokumente/Mail | Rechnung, Lieferschein, Versandmail | Zeitpunkte festziehen | — |
| Bedarfsplanung | `DemandPlanner` | Mengenfehler beheben, je Farbe | Mindestbestand, Automatik, Vorschlagsliste ohne Doppelung |
| Platten/Slicing | Nesting, Slicing-Worker, Profile | — | Druckstammdaten je Variante |
| Bambu-Start | Bridge, `bed_clear`, `unklar` | Freigabe als einmaliges Token | — |
| Einbuchung | `RunFlow`, `PrintJobRepository` | Ausschuss → Restbedarf | Zuteilung an Aufträge + Freigabe zum Picken |
| Zukauf | `Procurement` | Bezug zum Kundenauftrag | Liefertermin am Auftrag |
| Cockpit | `Tasks`, `ProcessState` | eine Zustandsregel für alles | Arbeitslisten Aufträge/Produktion ohne Stichprobe |

---

## 2. Entscheidungen

Der Sollprozess unten rechnet mit dem **Vorschlag** je Frage. Jede Antwort, die abweicht, ändert die markierten Stellen.

| # | Frage | Vorschlag | Was davon abhängt |
|---|---|---|---|
| E1 | Wann wird reserviert? | Bei Eingang für `processing` **und** `on-hold` (wie heute). Unbezahlte Vorkasse gibt nach N Tagen (Vorschlag 7) frei und geht in „Klären“. | Shop-Bestand, Doppelverkauf |
| E2 | Geänderte / stornierte Aufträge | Storno: Reservierung frei, Pickliste storniert, Gepicktes zurück ins Regal als Aufgabe. Änderung nach Pickbeginn: nie still umschreiben, sondern Klärfall am Auftrag (wie Hub-`flag`). | Ausnahmen |
| E3 | Verkauf bei Fehlbestand | Erlaubt für Druck- und Montageartikel (Lieferzeit im Shop über `Promise`), nicht für Zukauf ohne offene Lieferantenbestellung. | Shop, Planung |
| E4 | Teilweises Picken | **Kein Picken vor Vollständigkeit.** Freigabe zum Picken erst, wenn alles reserviert ist. Begründung: Ein-Personen-Betrieb, kein halb gepacktes Zwischenlager. | Pickliste, Lagerfläche |
| E5 | Teilversand | Nur auf Knopfdruck als Ausnahme (zweites Label gibt es schon). Standard: kein Teilversand. | DHL, Rechnung |
| E6 | Vorrang bei Konkurrenz | Bezahlt vor unbezahlt, dann nach Eingang (FIFO). Manueller „Vorziehen“-Schalter je Auftrag. | Reservierung, Druckreihenfolge |
| E7 | Montage / QS | Merkmal je Artikel: `braucht_montage`, `braucht_pruefung`. [Annahme] Konfigurator-Haken (Stange + Module) brauchen Montage vor Versand. | Auftragsschritt |
| E8 | Drucker und Verbindung | [Live] 1 × X1C über Bambu-Bridge (LAN, Pi). Slicer: Orca/Bambu-CLI im Slicing-Worker. Teile **dynamisch** anordnen (vorhanden), Plattenvorlagen nur als Ausnahme. | Produktion |
| E9 | „Platte frei“ | **Genau ein Druck je Freigabe.** Die Freigabe wird beim Claim verbraucht. | Bambu-Start |
| E10 | Etikettendrucker | **Entschieden:** bleibt `a4`, unverändert. Ausgeklammert. | — |
| E11 | Versandart, Gewicht, Maße | Versandart: Standard je Land in den Einstellungen, Übersteuerung je Auftrag. Gewicht: Artikelstamm + Verpackung (vorhanden). Maße: Kartongröße je Verpackung aus `Verpackung`, Auswahl automatisch nach Inhalt, überschreibbar. | DHL |
| E12 | Dokumente | Lieferschein: beim Druck des Versandbogens (vorhanden). Rechnung: bei „Als versendet markieren“ (`completed`, vorhanden). Tracking-Mail: bei „Als versendet markieren“. Abschluss = versendet; Zustellung wird nur angezeigt. | Buchhaltung, Kundenkommunikation |
| E13 | Zukauf | Fehlteil eines Zukaufartikels → Karte „Bestellen“ im Einkauf mit Bezug zum Kundenauftrag; Liefertermin der Lieferantenbestellung = erwartete Verfügbarkeit am Auftrag. | Einkauf |
| E14 | Pickweg | Einen behalten: Betrieb (`AutoPickliste` + `OrderPicking`), aus dem Hub nur die Fehlmengenmeldung übernehmen. | Aufräumen |

---

## 3. Sollprozess

### 3.1 Auftrag: Zustände

Ein Auftrag hat **genau einen** Arbeitszustand, berechnet von **einer** Regel (`OrderFlow::state()`, Nachfolger von `ProcessState::shipping`). Cockpit, Liste, Akte und Sammelaktionen fragen nur diese Regel.

| Zustand | Bedeutung | Nächster Schritt | Wer | Blockade |
|---|---|---|---|---|
| `neu` | übernommen, Snapshot geschrieben | automatisch reservieren | ERP | — |
| `wartet_zahlung` | `on-hold`, Ware reserviert | Zahlung abwarten / nach N Tagen klären | ERP / Inhaber | Zahlung |
| `wartet_teile` | nicht alles reserviert | nichts tun; Fehlteile laufen in Produktion/Einkauf | ERP | Liste Fehlteile + erwartetes Datum |
| `pickbereit` | alles reserviert, Pickliste fertig | „Übernehmen“ | Lager (frei) | — |
| `in_kommissionierung` | übernommen von Person X | picken, scannen | Person X | — |
| `fehlmenge` | beim Picken fehlte etwas | Bestand korrigiert, neu verteilt | ERP → ggf. Person | Teil, Menge |
| `montage` | Artikel mit Montage/QS | Montage/Prüfung bestätigen | Person X | — |
| `versandbereit` | gepickt (und montiert) | „Versand vorbereiten“ | Person X | — |
| `label_fehler` | DHL lehnt ab | Daten korrigieren, neu versuchen | Person X | DHL-Meldung |
| `label_unklar` | Antwort fehlt, Sendung womöglich gekauft | „Abgleichen“ (ERP fragt DHL), dann weiter | ERP / Person X | — |
| `wartet_uebergabe` | Label gedruckt, Paket gepackt | „Als versendet markieren“ | Person X | — |
| `versendet` | übergeben (`completed`) | — (Tracking läuft) | ERP | — |
| `klaeren` | Storno nach Pick, Änderung, Retoure, lange unbezahlt | entscheiden | Inhaber | Grund |

**Übergänge und Auslöser**

| Von → Nach | Auslöser | Was das ERP dabei tut |
|---|---|---|
| — → `neu` | WooCommerce `processing`/`on-hold` | Snapshot der Zeilen, Auftragsdatensatz |
| `neu` → `pickbereit` / `wartet_teile` / `wartet_zahlung` | automatisch, unter Sperre | reservieren nach Vorrang (E6); Fehlteile an Planung bzw. Einkauf |
| `wartet_teile` → `pickbereit` | Wareneingang (Druck, Montage, Zukauf) | Teile nach Vorrang zuteilen; Pickliste anlegen; Auftrag erscheint in „Picken“ |
| `pickbereit` → `in_kommissionierung` | Knopf „Übernehmen“ | `assigned_to`, `assigned_at`; Pickliste öffnet sich |
| `in_kommissionierung` → `fehlmenge` | Fehlmenge gemeldet | Bestandskorrektur auf dem Platz; Reservierung neu verteilt; Restbedarf an Planung |
| `fehlmenge` → `pickbereit` / `wartet_teile` | automatisch nach Neuverteilung | — |
| `in_kommissionierung` → `montage` / `versandbereit` | alle Zeilen gescannt | Status `kommissioniert`, Lagerabgang wie heute |
| `montage` → `versandbereit` | „Montage/Prüfung erledigt“ | Zeiteintrag |
| `versandbereit` → `wartet_uebergabe` | „Versand vorbereiten“ | Sperre + Idempotenzschlüssel; Label; Ablage; Druck wie heute (unverändert) |
| `versandbereit` → `label_fehler` / `label_unklar` | DHL-Antwort | Meldung speichern |
| `label_unklar` → `wartet_uebergabe` / `versandbereit` | „Abgleichen“ | DHL nach Referenz fragen: Sendung übernehmen oder freigeben |
| `wartet_uebergabe` → `versendet` | „Als versendet markieren“ | Zeitpunkt, Person, Tracking; `completed`; Rechnung; Tracking-Mail |
| beliebig → `klaeren` | Storno, Änderung nach Pickbeginn, Retoure | Mengen freigeben, Aufgabe „Zurücklegen“ |

**Schutz gegen doppelte DHL-Sendung**

1. Vor dem API-Aufruf wird eine Zeile `lw16_shipping_labels` mit Zustand `angefragt` und einem Schlüssel `auftrag-paketnummer` angelegt (eindeutiger Index). Ein zweiter Klick scheitert am Index und zeigt den laufenden Versuch.
2. Die DHL-Referenz (`refNo`) ist dieser Schlüssel.
3. Antwort ok → `erzeugt`. Antwort Fehler mit klarer DHL-Meldung → `fehler`, Zeile wird freigegeben. Keine oder unlesbare Antwort → `unklar`; ein neues Label ist gesperrt, bis abgeglichen ist.
4. Stapelaktionen nutzen denselben Weg.

### 3.2 Produktion: Zustände

**Bedarfszeile** je Artikel + Farbe (neu, Tabelle `lw16_supply_demand`, eine Zeile je Artikel/Farbe, wird überschrieben statt ergänzt, damit nichts doppelt entsteht):

```
Auftragsbedarf  = max(0, Bedarf offener Aufträge − physischer Bestand)
Lagerbedarf     = max(0, Sollbestand frei − max(0, physisch − Auftragsbedarf gesamt))
                  nur wenn frei < Mindestbestand oder Auftragsbedarf > 0
Brutto          = Auftragsbedarf + Lagerbedarf
Netto           = max(0, Brutto − geplant − laufend)
```

Beispiel aus der Anforderung: Aufträge 3, Regal 2, Soll 5 frei. Auftragsbedarf 1, frei nach Aufträgen 0, Lagerbedarf 5, brutto 6, abzüglich bereits Eingeplantem. Die Netto-Menge wird in **Auftragsmenge** (Priorität „gibt Kunden frei“) und **Lagermenge** (Priorität „füllt auf“) geteilt und so bis auf die Platte mitgeführt.

**Druckjob / Platte**

| Zustand | Bedeutung | Nächster Schritt | Wer |
|---|---|---|---|
| `geplant` | Bedarf einer Platte zugeordnet | anordnen + slicen | ERP |
| `slicing` | im Slicing-Worker | — | ERP |
| `slice_fehler` | Worker meldet Fehler | Profil/Datei prüfen | Person |
| `bereit` | G-Code da, wartet auf Drucker | „Platte frei“ am kompatiblen Drucker | Person |
| `druckt` | Bridge meldet Druck | — | Drucker |
| `unklar` | Ausgang unbekannt (vorhanden) | von Hand klären | Person |
| `fehlgeschlagen` | Abbruch / Fehler | Restbedarf neu rechnen | ERP |
| `abraeumen` | fertig, Teile auf der Platte | abräumen, Gutteile zählen | Person |
| `eingebucht` | Gutteile gebucht | Zuteilung an Aufträge | ERP |

**„Platte frei“ als einmalige Freigabe (E9):** Jede Meldung legt eine Freigabe-Zeile an (`printer`, `release_id`, `consumed_by_job` = leer). Der Claim der Bridge setzt in **einem** bedingten UPDATE `consumed_by_job = job` nur, wenn leer. Ohne unverbrauchte Freigabe gibt es keinen Job. Ein Verbindungsabbruch verbraucht nichts doppelt; ein abgebrochener Upload gibt die Freigabe nicht zurück (die Platte ist dann unbekannt → `unklar`).

**Einbuchung:** Gutteile buchen den Zugang; Ausschuss bucht nichts und erhöht den Restbedarf. Danach läuft die Zuteilung: Auftragsmenge an die wartenden Aufträge nach Vorrang (E6), Rest ins Lager. Ist ein Auftrag damit vollständig, geht er auf `pickbereit`.

### 3.3 Ausnahmen

| Ausnahme | Mengen | Wer handelt |
|---|---|---|
| Fehlbestand bei Eingang | Teil-Reservierung bleibt; Rest als Auftragsbedarf in Planung/Einkauf | ERP |
| Fehlmenge beim Picken | Platzbestand korrigiert (Inventurbuchung), Reservierung neu verteilt, ggf. anderer Platz | ERP, dann Picker |
| Storno vor Pick | Reservierung frei, Pickliste storniert, Lagerbedarf ggf. kleiner (geplante Platten bleiben, werden zu Lagermenge) | ERP |
| Storno nach Pick | Aufgabe „Zurücklegen“; Abgang wird storniert (`reverse_stock`, vorhanden) | Inhaber |
| Geänderte Bestellung | vor Pick: Snapshot neu, neu reservieren. Nach Pick: `klaeren` | ERP / Inhaber |
| Teillieferung (Ausnahme) | zweites Label, Zeilen am Paket markiert | Inhaber |
| Retoure | Wareneingang mit Prüfung → Lager oder Ausschuss; Gutschrift aus Buchhaltung | Inhaber |
| Label-Fehler | kein Label, Zeile frei, Meldung am Auftrag | Person X |
| Label unklar | neues Label gesperrt bis Abgleich | ERP / Person X |
| Druck fehlgeschlagen | Restbedarf neu, Platte neu geplant | ERP |

### 3.4 Durchlauf: normaler Auftrag

Bestellung #1001: 1 Haken-Set (Stange + 3 Module, aus Modulen geführt), bezahlt per PayPal. Alles auf Lager.

| Was passiert | Ansicht | Mitarbeiter sieht | ERP erledigt |
|---|---|---|---|
| Zahlung, Status `processing` | — | — | Snapshot: Stange, Modul A ×2, Modul B; Reservierung; Pickliste nach Lagerplatz |
| | Cockpit → „Aufträge“ | #1001 · **Übernehmen** · frei · keine Blockade · Eingang heute | — |
| Klick „Übernehmen“ | Auftragsdetail | Pickliste: Artikel, Platz, Soll, gepickt 0, Rest | `assigned_to` = Sven |
| Scannen | Pickliste | Rest zählt herunter | Zählstand an der Bestellung |
| Letzte Position | Detail | „Montage: Haken zusammenstecken“ (falls E7) → bestätigen | Status `kommissioniert`, Lagerabgang |
| „Versand vorbereiten“ | Detail | Versandart, Karton, Gewicht vorbelegt, änderbar | Label (idempotent), Ablage, Druck wie heute über `a4` |
| Etikett klebt | Detail / Liste | #1001 · **Als versendet markieren** · Sven | — |
| Klick | — | Auftrag verschwindet aus der Arbeitsliste | `completed`, Zeitpunkt, Person, Tracking; Rechnung; Tracking-Mail |

### 3.5 Durchlauf: Auftrag mit Fehlteil

Bestellung #1002: 2 × Modul B schwarz. Im Regal: 1 frei. Sollbestand Modul B schwarz: 5, Mindestbestand: 2.

| Was passiert | Ansicht | Mitarbeiter sieht | ERP erledigt |
|---|---|---|---|
| Eingang | Cockpit → „Aufträge“ | #1002 · wartet auf Teile · **Blockade: 1 × Modul B schwarz, voraussichtlich Mo 22.12.** | 1 reserviert. Bedarf: Auftrag 1, Lager 5 → brutto 6, netto 6. |
| | Cockpit → „Produktion“ | Platte „Modul B schwarz ×6“ · **Priorität: gibt #1002 frei** · slicing | Anordnen (dynamisch), Slicing, Platte `bereit` |
| Drucker leer | Produktion | `x1c_1` · **Platte frei melden** | — |
| Klick | — | „druckt, fertig ca. 16:40“ | Freigabe verbraucht, Bridge startet genau diesen Job |
| Druck fertig | Produktion | Platte · **Abräumen und zählen** | — |
| Abräumen: 5 gut, 1 Ausschuss | Ist-Meldung | — | 5 zugebucht; Restbedarf 1 (Lager) neu geplant; 1 an #1002 zugeteilt |
| | Cockpit → „Aufträge“ | #1002 · **Übernehmen** | Pickliste angelegt |
| weiter wie normaler Auftrag | | | |

Bestellt jemand in der Zwischenzeit nochmals Modul B schwarz, steigt nur die Bedarfszeile. Eine zweite Platte entsteht erst, wenn die geplante Menge nicht mehr reicht.

---

## 4. Etappen

Jede Etappe ist ein eigener PR mit Versionssprung, CHANGELOG und Kapitel in der Betriebsanleitung. Getestet wird mit Testaufträgen, DHL-Sandbox und dem Druckerprofil `test`.

**Etappe 0: Grundlagen (klein, vorab)**
- Mengenfehler im `DemandPlanner` beheben und je Farbe rechnen; Test mit dem Beispiel aus der Anforderung.
- Sperre und Idempotenzschlüssel in `DhlShipping::create_label()`, Zustand `unklar`.
- Arbeitslisten-Abfragen ohne `limit`-Stichprobe (Zählung per SQL über alle offenen Aufträge).

**Etappe 1: Erster durchgängiger Auftragsablauf**
1. Snapshot `lw16_order_lines` beim Eingang; alle Leser umstellen.
2. Reservierung in eigene Tabelle (`lw16_order_reservations`), Vorrangregel E6, Anzeige physisch/reserviert/frei.
3. `OrderFlow::state()` als einzige Zustandsregel; Cockpit, Liste, Akte und Stapel darauf umstellen.
4. „Übernehmen“ (`assigned_to`) und Pickliste mit Soll/gepickt/Rest im Auftragsdetail.
5. „Versand vorbereiten“: Versandart, Karton, Gewicht; Label und Ablage. Der Druck läuft unverändert über den bestehenden Weg (`a4`).
6. „Abgleichen“ bei unklarem Label.
7. „Als versendet markieren“ mit Person, Zeitpunkt, Tracking, Rechnung, Mail.
8. Abnahme: 3 Testaufträge (Einzelteil, Set, Konfigurator), Doppelklick und Timeout simuliert.

**Etappe 2: Fehlteile und Fehlmengen**
- `wartet_teile` mit konkretem Bedarf und erwarteter Verfügbarkeit (aus Plattenplan bzw. Lieferantenbestellung).
- Fehlmenge beim Picken → Bestandskorrektur → Neuverteilung.
- Zuteilung beim Wareneingang und automatische Freigabe zum Picken.
- Storno/Änderung mit `klaeren`.

**Etappe 3: Automatische Nachproduktion**
- Mindestbestand an `lw16_stock_targets`.
- Bedarfszeile je Artikel/Farbe mit Auftrags- und Lagermenge; Lauf nach jeder Bestandsänderung (gesammelt am Ende der Anfrage) und stündlich.
- Druckstammdaten je Variante: Datei, Material, Profil, Stück je Platte, kompatible Drucker.
- Automatisch anordnen und slicen; Priorität bis zur Platte durchgereicht.

**Etappe 4: Plattenfreigabe und Einbuchung**
- Freigabe als einmaliges Token beim Claim.
- Abräumen mit Gut/Ausschuss → Restbedarf → Zuteilung → Freigabe.
- Abnahme an einem realen Artikel (Vorschlag: ein Druckmodul mit Sollbestand, z. B. aus den 11 Druckartikeln): Bedarf → Slicing → „Platte frei“ → Druck auf `x1c_1` → Abräumen → Einbuchung → Testauftrag springt auf `pickbereit`.

**Etappe 5: Zukauf und Ausnahmen**
- Fehlteil Zukauf → Bestellkarte mit Auftragsbezug, Liefertermin am Auftrag, Teilwareneingänge.
- Retoure, Teillieferung.
- Aufräumen: zweiten Pickweg (Hub) und `Inventory/PickListGenerator` stilllegen.

**Später:** zweite Person (die Felder `assigned_to` sind ab Etappe 1 da, die Oberfläche braucht dann nur einen Filter „meine / alle“).

---

## 5. Umsetzungsstand

Stand: Etappe 0–5 umgesetzt, als gestapelte Pull Requests (jeder gegen den Vorgänger). Version 0.150.0, Datenbank 82.

| Etappe | PR | Version | Inhalt |
|---|---|---|---|
| 0 | #273 | 0.144.0 | Mengenformel je Farbe, DHL-Sperre gegen Doppelsendung, Arbeitslisten ohne Stichprobe |
| 1a | #274 | 0.145.0 | Snapshot `lw16_order_lines`, Reservierung mit Vorrang, `OrderFlow`, Übernehmen, Pickliste |
| 1b | #275 | 0.146.0 | Versand vorbereiten, Abgleich unklarer Labels, „Als versendet markieren“ |
| 2 | #276 | 0.147.0 | Fehlteile mit Erwartung, Fehlmenge beim Picken, Zuteilung beim Wareneingang (`OrderIntake`), Storno mit Zurücklegen |
| 3 | #277 | 0.148.0 | Mindestbestand, Bedarfszeile (`SupplyDemand`), Druckstammdaten, automatisch planen (`AutoPlanner`), Arbeitsliste Produktion |
| 4 | #278 | 0.149.0 | „Platte frei“ als einmalige Freigabe, Farbtrennung, Restbedarf nach Ausschuss, Abnahmeunterlage |
| 5 | #279 | 0.150.0 | Zukauf mit Auftragsbezug und Teilwareneingängen, Verspätung als Blockade, Teillieferung, Retoure, ein Pickweg |

### Vom Nutzer bestätigt (20.12.2026)

- „Überfällig“ heißt: Eingang älter als 3 Tage (Filter `lw16_erp_versand_frist_tage`).
- Vorrang E6 wirkt nur auf freie Ware. Was einem Auftrag zugesagt ist, bleibt dort, auch wenn später ein bezahlter Auftrag dieselbe Ware braucht.

### Etappe 5 im Einzelnen

- **E13 Zukauf:** Bestellung merkt die Kundenaufträge (`purchases.order_ids`), Liefertermin pflegbar, Teileingänge als Zeilen (`purchase_receipts`), Auftragsakte zeigt Bestellung, Termin und Teilmengen; überfällige Lieferung ist eine Blockade in der Arbeitsliste.
- **E5 Teillieferung:** nur als Ausnahme und nur vor dem Kommissionieren (der Lagerabgang entsteht beim Kommissionieren für den ganzen Auftrag; vorher lässt er sich auf das Versendete beschränken). Reservierung und Pickliste rechnen das Versendete heraus; abgeschlossen ist der Auftrag erst mit dem Rest. Rechnung: `AccountingModule` erzeugt sie beim Status „abgeschlossen“, also einmal für den ganzen Auftrag; keine Doppelrechnung.
- **Retoure:** je Position Prüfung (Lager / Ausschuss) als Fall unter „Reklamationen“ mit Wareneingang über den vorhandenen Weg; die Gutschrift bleibt im Fall.
- **E14 Aufräumen:** Pickweg des Lager-Hubs legt nur Listen an, wenn der Hub eingeschaltet ist (Standard aus); `Inventory\PickListGenerator` ist stillgelegt (Option/Filter). Nichts gelöscht.

### Offen

- **Teilrechnung je Sendung** (Rechnung pro Teillieferung) ist nicht umgesetzt; wäre eine Änderung der Buchhaltungslogik (GoBD, Rechnungsnummern) und gehört in eine eigene Etappe.
- **Teillieferung nach dem Kommissionieren** (Ware ist schon gebucht) und für Aufträge mit Montage ist nicht vorgesehen.
- **Abnahme am realen Artikel** (Etappe 4, `abnahme-produktion.md`) steht aus; ebenso ein Probelauf der Teillieferung, der Retoure und des Teilwareneingangs mit echtem Shop (die Tests decken die reinen Regeln ab, nicht die Datenbank-Buchungen).
- Etikettendruck bewusst ausgeklammert (`a4`, `PrintQueueService`, Pi-Client unverändert).
- Alte Hub-Listen und Inventory-Picklisten bleiben als Daten erhalten; Tabellen und Code können nach einer Beobachtungszeit entfernt werden.
- Zweite Person: Filter „meine / alle“ in der Arbeitsliste (Felder `assigned_to` sind da).
