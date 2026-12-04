# Drucken am Packtisch: Etikettendrucker und A4-Lieferschein

Kurzfassung, wie Versandlabel und Lieferschein vom ERP zum Papier kommen.
Einrichtung Schritt für Schritt: [README.md](README.md), Abschnitte
„Installation“ und „Lieferschein-Drucker (A4)“.

## Bestand (vor 0.112.0)

- **Kein Push, sondern Pull:** Auf dem Pi läuft `haster_print_client.py`
  als systemd-Dienst `haster-print` (`Restart=always`, Logs im journald).
  Er fragt WordPress über HTTPS ab: nach Arbeit alle 10 s, im Leerlauf
  verdoppelt bis 60 s; optional weckt ihn eine „Türklingel“ per MQTT sofort.
  Kein eingehender Port, keine Portfreigabe.
- **Ein Client = ein Drucker.** Jeder Drucker ist im ERP angelegt
  (Profilmenü → Etikettendrucker) mit stabiler Drucker-ID (z. B. `eg_dhl`)
  und eigenem Token. Das Token gilt nur für die Druck-Schnittstelle
  `lw16-print-queue/v1` und nur für die Jobs dieses Druckers; gespeichert
  wird nur sein SHA-256-Hash.
- **Druckweg:** CUPS (`lp -d <PRINTER_NAME>`, unskaliert, Seitengröße je
  Job) oder `brother_ql` direkt per USB für Brother-QL-Modelle ohne CUPS-Treiber.
- **Warteschlange im Plugin:** Tabelle `wp_lw16_print_queue_jobs`
  (`PrintQueue\PrintJobRepository`). Ablauf `queued → claimed → printing →
  printed | failed | cancelled`. Der Claim ist ein bedingtes UPDATE, zwei
  Clients bekommen nie denselben Job; ein Claim ohne Lebenszeichen wird nach
  10 Minuten wieder freigegeben.
- **Schnittstelle** (`/wp-json/lw16-print-queue/v1`, Bearer-Token):
  `GET /jobs` (offene Jobs, 200 oder 204), `POST /jobs/{id}/claim`,
  `GET /jobs/{id}/file` (PDF, nur nach Claim), `POST /jobs/{id}/printing`,
  `/complete`, `/failed` (`message`), `GET /status`. Das PDF kommt über die
  Job-ID, nie über einen Dateinamen oder eine URL mit Kundendaten.
- **Heartbeat:** Jede Anfrage des Clients setzt `last_seen_at` am Drucker;
  das ERP zeigt „Online“ (Kontakt in den letzten 90 s) und „Letzter Kontakt“.
- **DHL-Label:** `Dhl\DhlShipping::create_label()` holt das Label über die
  DHL Parcel DE Shipping API (Format `910-300-610`, 103 × 199 mm, PDF),
  legt es im geschützten Dokumentenordner ab (`wp_lw16_shipping_labels`) und
  ruft danach `PrintQueueService::maybe_enqueue_for_label()` – nur bei
  Einstellung „Automatisch drucken“ (`dhl_print_automatisch`).
- **Lieferschein:** `Production\PackingSlipGenerator` erzeugt ihn schon
  (CI-Kopf mit Logo und Firmendaten, Bestellnr., Datum, Lieferadresse,
  Positionen, Sets in ihre Module aufgelöst, keine Preise) – bisher nur zum
  Herunterladen am Versandboard.
- **Versandfertig:** eigener Bestellstatus `wc-kommissioniert`
  („Kommissioniert“, `Betrieb\OrderPicking`): Ware geholt und gescannt,
  als Nächstes wird gepackt.

## Neu (0.112.0)

```
Bestellung → „Kommissioniert“ ──► Lieferschein-PDF ──► Job delivery_note → Drucker „a4“ ──► samsung_a4 (CUPS)
DHL-Label erzeugt ──────────────► Job dhl_label → Drucker „eg_dhl“ (wartet auf den Lieferschein, max. 10 min)
```

- **Lieferschein automatisch:** Einstellung „Lieferschein automatisch
  drucken“ (`lieferschein_druck_automatisch`, Vorgabe aus) und Drucker-ID
  (`lieferschein_druck_drucker`, Vorgabe `a4`). Beim Wechsel auf
  „Kommissioniert“ – oder spätestens beim Erzeugen des DHL-Labels – entsteht
  der Lieferschein und ein Job mit `source = delivery_note`, 210 × 297 mm.
  Je Bestellung genau einmal; nochmal drucken über „Erneut senden“.
- **Reihenfolge:** Das Label bekommt `depends_on` = Lieferschein-Job und
  wird erst ausgeliefert, wenn der Lieferschein gedruckt oder endgültig
  gescheitert ist – höchstens 10 Minuten lang, damit ein ausgeschalteter
  A4-Drucker den Versand nicht aufhält.
- **Neue Versuche:** `POST /jobs/{id}/failed` legt den Job bis zum dritten
  Versuch wieder in die Warteschlange (Pause 1, dann 2 Minuten, Spalte
  `retry_at`); danach bleibt er „Fehler“. `final=1` macht den Fehler sofort
  endgültig (kaputtes PDF, falsches Etikettenformat). Testetiketten werden
  nicht wiederholt. „Erneut senden“ im ERP zählt die Versuche neu.
- **CUPS-Status:** Der Client wartet nach `lp` auf das Ende des Auftrags
  (`lpstat -o`). Ist die Queue gestoppt oder hängt der Auftrag länger als
  `CUPS_JOB_TIMEOUT` (180 s), bricht er ihn mit `cancel` ab und meldet den
  Fehler – so kommt nach dem neuen Versuch nichts doppelt.
- **A4 im Client:** Jobs mit 210 × 297 mm gehen mit `-o media=A4 -o
  sides=one-sided` an CUPS statt mit einem Custom-Format.
- **Mehrere Drucker an einem Pi:** systemd-Vorlage `haster-print@.service`;
  `haster-print@a4` liest `/opt/haster-print/a4.env` (`HASTER_ENV_FILE`).
- **Trockenlauf:** `DRY_RUN=true` loggt, was gedruckt würde (samt
  `lp`-Befehl), und lässt die Jobs unangetastet.

## Neu (0.113.0): Versandbogen

```
DHL-Label erzeugt ──► A5-Lieferschein ──► ein Job „versandbogen“ → Drucker „a4“
                                            Pi: Label oben, Lieferschein unten → A4-Klebebogen (2 × 210 × 148 mm)
```

- Einstellung `versandbogen_aktiv` (Vorgabe aus). Dann entsteht beim Label
  **ein** Job `source = versandbogen`: Hauptdatei das DHL-Label, zweite Datei
  (`extra_path`) der Lieferschein im Format A5 quer
  (`PackingSlipGenerator::generate( $id, '', 'a5' )`). Kein eigener
  Lieferschein bei „Kommissioniert“, kein Label am Etikettendrucker.
- `GET /jobs/{id}/file?part=lieferschein` liefert die zweite Datei; der Job
  trägt `layout: versandbogen` und `parts`.
- Der Client setzt mit PyMuPDF zusammen (`compose_shipping_sheet()`): Label
  gedreht und unverkleinert mittig in die obere Hälfte, jede
  Lieferscheinseite auf ein weiteres Etikett. Passt das Label nicht auf ein
  Etikett, wird es abgelehnt statt verkleinert.
- Je Bestellung nur ein Lieferschein: Das zweite Paket bekommt einen Bogen
  nur mit Label (`PrintQueueService::sheet_needs_note()`).

### Abweichungen von der ursprünglichen Planung

| Geplant | Umgesetzt | Warum |
|---|---|---|
| Neue Tabelle, Namespace `l16/v1/print`, Status `pending/done/error` | Bestehende Tabelle und `lw16-print-queue/v1` mit `queued/printed/failed` erweitert | Der Etikettendrucker läuft schon darüber; keine zweite Warteschlange |
| Signierte, kurzlebige PDF-URL | `GET /jobs/{id}/file` mit Bearer-Token, nur nach Claim | Gleich sicher, keine Daten in der URL, schon im Einsatz |
| Ein Agent für alle Drucker mit Mapping `label/a4 → Queue` | Je Drucker eine Instanz (`haster-print@a4`), Mapping = `PRINTER_NAME` in der Instanz-Datei | Bestehender Aufbau; Ausfall eines Druckers hält den anderen nicht auf |
| Dienst `l16-print-agent` | `haster-print` / `haster-print@a4` | Bestehende Namen |
| Abfrage alle 30 s | 10 s, im Leerlauf bis 60 s (einstellbar) | Bestehender, mit dem Webspace abgestimmter Takt |
| Schrift Bricolage Grotesque | Helvetica (wie alle Belege) | Der PDF-Baukasten des Plugins bettet keine Schriften ein; die Schrift liegt nur als WOFF2 vor |

## Fehlersuche

```bash
lpstat -p                         # Queues und Zustand (idle / printing / disabled)
lpstat -o samsung_a4              # hängende CUPS-Aufträge
cupsenable samsung_a4             # gestoppte Queue wieder starten
journalctl -u haster-print@a4 -f  # Client des A4-Druckers
journalctl -u haster-print -f     # Client des Etikettendruckers (Einzeldienst)
```

Im ERP: Profilmenü → Etikettendrucker → Reiter „Aufträge“ zeigt Art,
Versuche, Fehlermeldung und „Neuer Versuch ab …“; Reiter „Drucker“ zeigt
„Letzter Kontakt“.
