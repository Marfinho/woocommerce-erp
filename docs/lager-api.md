# Lager-API (ERP ⇄ Lager-Hub)

Version 1.0 · Stand 1.12.2026

Die Schnittstelle zwischen dem ERP-Plugin (lindenweg16.de, IONOS) und dem Lager-Hub (Heimnetz, Unraid). Beide Projekte richten sich nach diesem Dokument. Änderungen nur mit Versionssprung und in beiden Repos gleichzeitig.

## 1. Grundsätze

- **Nur der Hub ruft das ERP auf.** Das ERP ruft den Hub nie auf. Es verlinkt nur auf Hub-Seiten (Abschnitt 9).
- **Führung der Daten**
  - ERP: Artikelstamm, Sets/Stücklisten, Gesamtbestand, WooCommerce-Bestand, Bestellungen, Picklisten (Soll).
  - Hub: Behälter, Lagerplätze, Mengen pro Behälter, Reservierungen, Pick-Ergebnisse (Ist).
- **Last:** GET-Endpunkte unterstützen ETag/304. Schreiben geschieht gebündelt, idempotent und in einer Transaktion. Der Hub sendet höchstens 1 Request pro 10 s.
- **Zielzeiten (Serverzeit IONOS):** 304-Antwort < 80 ms, `POST sync` mit 50 Buchungen < 400 ms.

## 2. Basis, Authentifizierung, Formate

- Basis-URL: `https://lindenweg16.de/wp-json/lw16/v1/lager`
- Auth: HTTP Basic mit WordPress-Anwendungspasswort des Benutzers `lagerhub`. Rolle mit genau der Capability `lw16_lager_sync`. Nur HTTPS.
- Content-Type: `application/json; charset=utf-8`
- Zeitstempel: ISO 8601 in UTC mit `Z`, z. B. `2026-12-01T13:05:22Z`
- Mengen: ganze Zahlen (Stück). Gewichte in Gramm als Dezimalzahl.
- IDs: Artikel und Picklisten haben numerische ERP-IDs. Behälter haben String-IDs `L16-B-000123` (vergibt der Hub). Buchungen haben eine UUID v4 (vergibt der Hub).
- Header vom Hub: `User-Agent: lager-hub/<version>`
- Timeout Hub-seitig: 10 s.

## 3. Caching mit ETag

Alle GET-Endpunkte mit Listen liefern `ETag`. Der Hub sendet beim nächsten Abruf `If-None-Match`. Hat sich nichts geändert, antwortet das ERP mit `304 Not Modified` ohne Body. Das ERP bildet den ETag aus einer einzigen indizierten Abfrage, z. B. `MAX(geaendert)` + Anzahl, **bevor** es Daten lädt.

## 4. Fehlerformat

```json
{ "code": "lager_version_konflikt", "message": "Pickliste 123 hat Version 4, gesendet wurde 3.", "data": { "status": 409 } }
```

| HTTP | code | Bedeutung |
|---|---|---|
| 400 | `lager_ungueltig` | Payload fehlerhaft, `data.felder` nennt die Felder |
| 401/403 | `rest_forbidden` | Anmeldung fehlt oder Capability fehlt |
| 404 | `lager_nicht_gefunden` | ID unbekannt |
| 409 | `lager_version_konflikt` | Version passt nicht (Picklisten) |
| 413 | `lager_zu_gross` | zu viele Einträge in einem Request |
| 429 | `lager_zu_schnell` | Rate-Limit, Header `Retry-After` in Sekunden |
| 500 | `lager_intern` | Fehler im ERP, Hub wiederholt mit Backoff |

## 5. Endpunkte

### 5.1 `GET /status`

Health-Check. Kein ETag.

```json
{ "api": "1.0", "zeit": "2026-12-01T13:05:22Z", "picklisten_offen": 2, "letzter_sync": "2026-12-01T13:00:04Z" }
```

### 5.2 `GET /artikel?seit=<ISO>&limit=<n>&nach=<id>`

Lagerrelevante Artikel, die sich seit `seit` geändert haben. `limit` max. 500, Standard 500. Pagination über `nach` (letzte ID der vorigen Seite). Ohne `seit`: alle.

```json
{
  "artikel": [
    {
      "id": 812,
      "sku": "MFA",
      "name": "Multifunktionsablage",
      "typ": "fertig",
      "lagergefuehrt": true,
      "aktiv": true,
      "woo_produkt_id": 455,
      "woo_bestand": 14,
      "erp_bestand": 14,
      "set_komponenten": null,
      "geaendert": "2026-11-28T09:12:00Z"
    },
    {
      "id": 901,
      "sku": "SET-GARAGE",
      "name": "Set GARAGE",
      "typ": "set",
      "lagergefuehrt": false,
      "aktiv": true,
      "woo_produkt_id": 470,
      "woo_bestand": null,
      "erp_bestand": null,
      "set_komponenten": [
        { "artikel_id": 800, "sku": "BSM", "menge": 1 },
        { "artikel_id": 805, "sku": "HMHR", "menge": 1 },
        { "artikel_id": 806, "sku": "SHR-SPD", "menge": 1 },
        { "artikel_id": 812, "sku": "MFA", "menge": 1 }
      ],
      "geaendert": "2026-10-14T18:40:00Z"
    }
  ],
  "naechste_seite": null,
  "stand": "2026-12-01T13:05:22Z"
}
```

`typ`: `fertig` | `halbzeug` | `filament` | `set` | `sonstig`. Der Hub speichert `stand` und schickt ihn beim nächsten Abruf als `seit`.

### 5.3 `GET /picklisten?status=<liste>&seit=<ISO>`

`status`: kommagetrennt, Standard `offen,in_arbeit`. Liefert Listen mit Positionen.

```json
{
  "picklisten": [
    {
      "id": 123,
      "typ": "auftrag",
      "status": "offen",
      "version": 1,
      "bestellungen": [ { "order_id": 5021, "nummer": "5021", "kunde": "M. Beispiel" } ],
      "erstellt": "2026-12-01T12:58:10Z",
      "geaendert": "2026-12-01T12:58:10Z",
      "positionen": [
        {
          "id": 9001,
          "artikel_id": 800,
          "sku": "BSM",
          "bezeichnung": "Basismodul",
          "menge_soll": 1,
          "menge_ist": null,
          "herkunft": [ { "order_id": 5021, "menge": 1, "aus": "Set GARAGE" } ]
        },
        {
          "id": 9004,
          "artikel_id": 812,
          "sku": "MFA",
          "bezeichnung": "Multifunktionsablage",
          "menge_soll": 2,
          "menge_ist": null,
          "herkunft": [
            { "order_id": 5021, "menge": 1, "aus": "Set GARAGE" },
            { "order_id": 5021, "menge": 1, "aus": "einzeln" }
          ]
        }
      ]
    }
  ],
  "stand": "2026-12-01T13:05:22Z"
}
```

- `typ`: `auftrag` (eine Bestellung) | `sammel` (mehrere Bestellungen, `bestellungen` hat mehrere Einträge).
- `status`: `offen` | `in_arbeit` | `fertig` | `fehlmenge` | `storniert`.
- Sets sind bereits in Einzelartikel aufgelöst, gleiche Artikel zusammengefasst. `herkunft` zeigt, woher die Menge kommt (für die Packliste je Bestellung).
- Der Hub ruft diesen Endpunkt nur als Fallback alle 15 min auf (abschaltbar).

### 5.4 `GET /picklisten/{id}`

Eine Liste im selben Format wie ein Eintrag aus 5.3 (ohne Hülle `picklisten`), mit ETag. Diesen Endpunkt ruft der Hub auf, wenn im ERP „Im Lager picken“ geklickt wurde.

### 5.5 `POST /picklisten/{id}/status`

Der Hub meldet, dass er mit dem Picken beginnt oder abbricht. Das Ergebnis selbst kommt über `sync`.

Request:
```json
{ "status": "in_arbeit", "version": 1 }
```
Erlaubt: `in_arbeit`, `offen` (Abbruch, zurück). Antwort `200` mit der Liste in aktueller Version, bei falscher Version `409`. Ist die Liste inzwischen `storniert`, antwortet das ERP mit `409` und `data.status = "storniert"`. Der Hub bricht dann ab und schaltet die LEDs aus.

### 5.6 `POST /sync`

Ein Bündel vom Hub: Buchungen, aktuelle Lagerorte und Pick-Ergebnisse. Max. 200 Buchungen, 500 Orte, 20 Picklisten pro Request (sonst `413`). Das ERP verarbeitet alles in **einer** Transaktion.

Request:
```json
{
  "hub_zeit": "2026-12-01T13:10:00Z",
  "buchungen": [
    {
      "uuid": "6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33",
      "zeit": "2026-12-01T13:07:41Z",
      "artikel_id": 812,
      "menge_delta": -2,
      "art": "kommission",
      "behaelter_id": "L16-B-000123",
      "pickliste_id": 123,
      "order_id": 5021,
      "quelle": "station"
    },
    {
      "uuid": "0b7d5f2e-1c3a-4e9b-8f6d-2a4c6e8b0d1f",
      "zeit": "2026-12-01T13:09:02Z",
      "artikel_id": 830,
      "menge_delta": 150,
      "art": "zugang",
      "behaelter_id": "L16-B-000140",
      "pickliste_id": null,
      "order_id": null,
      "quelle": "station"
    }
  ],
  "orte": [
    {
      "artikel_id": 812,
      "menge_physisch": 11,
      "orte": [
        { "behaelter_id": "L16-B-000123", "boden": "A3", "start_mm": 420, "menge": 4 },
        { "behaelter_id": "L16-B-000131", "boden": "A5", "start_mm": 110, "menge": 7 }
      ]
    }
  ],
  "picklisten": [
    {
      "id": 123,
      "version": 2,
      "status": "fertig",
      "positionen": [ { "id": 9001, "menge_ist": 1 }, { "id": 9004, "menge_ist": 2 } ]
    }
  ]
}
```

`art` und die Wirkung im ERP:

| art | ERP-Bestand | WooCommerce-Bestand | Zweck |
|---|---|---|---|
| `zugang` | + | + (nur `typ = fertig`) | Einlagern, Produktion |
| `entnahme` | − | − (nur `fertig`) | Entnahme ohne Bestellung (Eigenbedarf, Ausschuss) |
| `kommission` | **unverändert** | **unverändert** | Pick zu einer Bestellung; Woo hat schon bei der Bestellung abgezogen. `order_id` Pflicht |
| `inventur` | ± | ± (nur `fertig`) | Differenz aus Zählung |
| `korrektur` | ± | ± (nur `fertig`) | manuelle Korrektur im Hub |

- Woo-Bestand wird **einmal pro Artikel und Request** gesetzt (Summe der Deltas), nicht pro Buchung.
- `orte` ersetzt den Lagerort-Snapshot des Artikels vollständig. Artikel, die nicht im Bündel stehen, bleiben unverändert. `menge_physisch` ist die Summe in allen Behältern.
- `picklisten` setzt `menge_ist` und den Status. Erlaubt sind `fertig` und `fehlmenge`. Bei `fehlmenge` ist mindestens eine Position mit `menge_ist < menge_soll` enthalten. Das ERP kann daraus eine Aufgabe erzeugen.

Antwort `200`:
```json
{
  "ok": ["6f1c0e4a-8d2b-4b7e-9a51-1f0c2b7d9e33"],
  "doppelt": ["0b7d5f2e-1c3a-4e9b-8f6d-2a4c6e8b0d1f"],
  "fehler": [ { "uuid": "…", "code": "lager_nicht_gefunden", "message": "Artikel 999 unbekannt" } ],
  "picklisten": [ { "id": 123, "status": "fertig", "version": 3 } ],
  "stand": "2026-12-01T13:10:01Z"
}
```

- **Idempotenz:** Eine UUID, die schon verarbeitet ist, landet in `doppelt` und wird nicht erneut gebucht. Der Hub markiert `ok` und `doppelt` als gesendet.
- **Teilfehler:** Fehlerhafte Buchungen landen in `fehler`, der Rest wird gebucht. Der Hub zeigt sie in `/sync` an und schickt sie erst nach Korrektur erneut.
- Bei `500` wird **nichts** gebucht (Rollback). Der Hub wiederholt mit Backoff 1, 2, 5, 15 min.

### 5.7 `POST /etiketten`

Behälteretiketten über die vorhandene Druckwarteschlange drucken.

Request:
```json
{
  "drucker_id": "test",
  "etiketten": [
    { "behaelter_id": "L16-B-000123", "artikel_sku": "MFA", "artikel_name": "Multifunktionsablage", "zeile2": "Sektion A" }
  ]
}
```

- Max. 50 Etiketten pro Request. `drucker_id` optional, sonst Standarddrucker aus den ERP-Einstellungen.
- Format **Brother DK-11201, 90 × 29 mm**: QR-Code 22 × 22 mm links (Inhalt nur `behaelter_id`, ECC M, 2 mm Ruhezone), rechts `behaelter_id` groß, darunter Artikelname, SKU und `zeile2`.
- Alle Etiketten als **ein** mehrseitiges PDF und **ein** Job in der Druckwarteschlange, `source = "lager_label"`.

Antwort `201`:
```json
{ "job_id": 19, "seiten": 1, "status": "pending" }
```

## 6. Ablauf Picken

```
ERP                                   Hub (LAN)                         Station/Regal
 │ Bestellung → processing             │                                    │
 │ Pickliste 123 anlegen (offen)       │                                    │
 │ Button „Im Lager picken“ ──Link──►  │ /picken/123 geöffnet               │
 │ ◄── GET /picklisten/123 ─────────── │                                    │
 │ ◄── POST /picklisten/123/status ─── │ in_arbeit, Schritte planen         │
 │                                     │ ── MQTT led/set (blau) ──────────► │
 │                                     │ ◄── Station: Scan, Wiegung ─────── │
 │                                     │ Buchung „kommission“ (Queue)       │
 │ ◄── POST /sync (30 s nach Ende) ─── │ Liste fertig                       │
 │ Pickliste fertig, Lagerorte neu     │                                    │
```

## 7. Ablauf Einlagern und Inventur

Läuft vollständig im Hub. Das ERP erfährt das Ergebnis über den nächsten `POST /sync` (Buchungen `zugang` bzw. `inventur` und neue `orte`).

## 8. Zeitplan des Hubs

| Aufruf | Wann | Typische Antwort |
|---|---|---|
| `GET /artikel?seit=` | alle 15 min | 304 |
| `GET /picklisten?status=offen` | alle 15 min (Fallback, abschaltbar) | 304 |
| `GET /picklisten/{id}` | beim Öffnen von `/picken/{id}` | 200 |
| `POST /picklisten/{id}/status` | Start/Abbruch eines Picks | 200 |
| `POST /sync` | alle 5 min, wenn die Queue nicht leer ist; 30 s nach Pick-Ende | 200 |
| `POST /etiketten` | auf Klick | 201 |
| `GET /status` | beim Start des Hubs und auf Klick in `/sync` | 200 |

Bei 50 Lagerbewegungen pro Tag sind das rund 200 Aufrufe pro Tag, die meisten davon 304.

## 9. Links vom ERP zum Hub

`HUB_URL` steht in den ERP-Einstellungen (Standard `http://lager.local`). Die Links funktionieren nur im Heimnetz.

| Link | Wo im ERP | Wirkung im Hub |
|---|---|---|
| `{HUB_URL}/picken/{pickliste_id}` | Bestellung (Metabox), Picklisten-Übersicht | Liste holen, Picken starten |
| `{HUB_URL}/zeigen?sku={sku}` | Artikel | LED blau am Behälter für 60 s |
| `{HUB_URL}/zeigen?behaelter={id}` | Lagerort-Anzeige | wie oben, für einen Behälter |
| `{HUB_URL}/etiketten?sku={sku}` | Artikel | neue Behälter für den Artikel anlegen und Etikett drucken |

## 10. Versionierung

Feld `api` in `GET /status`. Neue optionale Felder sind abwärtskompatibel und brauchen keinen Versionssprung. Umbenennen, Entfernen oder geänderte Bedeutung erhöhen die Hauptversion. Der Hub prüft beim Start `api` und stoppt den Sync bei einer anderen Hauptversion (Anzeige in `/sync`).

## 11. Umsetzung im ERP (Anhang, keine Vertragsänderung)

Dieser Abschnitt beschreibt, wie das ERP-Plugin die Schnittstelle umsetzt. Alles hier ist entweder Verhalten
hinter dem Vertrag oder ein **optionales** Zusatzfeld im Sinne von Abschnitt 10 (abwärtskompatibel, kein Versionssprung).

### 11.1 Optionale Zusatzfelder

| Wo | Feld | Bedeutung |
|---|---|---|
| `GET /status` | `erp_version` | Version des ERP-Plugins |
| `GET /artikel` | `erp_bestand_farben` | ERP-Bestand je Farbe, z. B. `{ "anthrazit": 4, "weiss": 10 }`. `erp_bestand` ist die Summe. |
| `GET /artikel` | `geloescht: true` | nur mit `seit`: Artikel wurde im ERP gelöscht |
| `GET /picklisten` | `weiter` | `true`, wenn mehr als `limit` (Standard und max. 500) Listen passen |
| Pickliste | `code`, `hinweis` | Listencode im ERP (`PL261201-01`); Hinweis, wenn sich die Bestellung geändert hat, während die Liste in Arbeit war (`bestellung_geaendert:<id>`, `bestellung_storniert:<id>`, `storniert_in_arbeit`, `in_sammelliste:<id>`) |
| Position | `farbe` | Farbe des Artikels (der ERP-Bestand wird je Artikel **und Farbe** geführt) |
| Position | `herkunft_text`, `lagerort`, `orte` | Lesbare Herkunft, lesbarer Lagerort und die zuletzt gemeldeten Orte |
| Buchung (Hub → ERP) | `farbe` | Farbe der Buchung. Fehlt sie, gilt die Standardfarbe des ERP. |
| Ort (Hub → ERP) | `farbe`, `behaelter_art` | Ort je Artikel und Farbe; Behälterart nur für die Anzeige („Karton“) |
| `POST /sync` → `fehler` | `pickliste_id` | Fehler eines Pick-Ergebnisses (statt `uuid`) |
| `POST /picklisten/{id}/status` → 409 | `data.version`, `data.listen_status` | aktuelle Version und Status der Liste |
| alle Antworten | Kopf `Server-Timing: app;dur=<ms>` | Serverzeit des Aufrufs (Messung der Zielzeiten) |

### 11.2 Verhalten

- **Laden:** Das Modul lädt seine REST-Klassen nur bei Pfaden unter `/wp-json/lw16/v1/lager/`. Im Shop laufen
  keine Hooks bei Seitenaufrufen, kein Cron, kein Action Scheduler, keine Assets. Einstellungen liegen in einer
  Option mit `autoload = no`.
- **Modul aus:** Alle Endpunkte antworten `503` mit `code = lager_aus` und `Retry-After: 900`.
- **`pick`** wird als Alias für `kommission` angenommen und als `kommission` gespeichert.
- **Bestand:** Den Abgang einer Bestellung bucht das ERP genau einmal beim Status „kommissioniert“ bzw.
  „abgeschlossen“ (Bewegungskonto). `kommission` und jede Buchung mit `order_id` ändern deshalb keinen Bestand.
  `zugang`, `entnahme`, `inventur` und `korrektur` werden je Artikel, Farbe und Request zu **einer** Bewegung
  (Art „Korrektur“, Herkunft `lager_hub`) zusammengefasst. WooCommerce bekommt den verfügbaren Bestand daraus am
  Ende des Requests einmal je Artikel (WooStockSync). Welche Arten den Bestand ändern, ist im ERP einstellbar.
  Achtung: Gedruckte Ware bucht das ERP schon beim Fertigmelden zu, Zukaufware beim Wareneingang – wer beides
  zusätzlich im Hub als `zugang` bucht, nimmt `zugang` dort heraus.
- **Sync-Sperre:** Zwei gleichzeitige `POST /sync` laufen nacheinander. Wartet einer länger als 5 s, antwortet
  das ERP `429 lager_zu_schnell` mit `Retry-After: 10`.
- **Kein Rate-Limit pro Zeit:** Ein Zähler je Request kostete einen Schreibzugriff je Aufruf und damit die
  304-Zielzeit. `429` kommt deshalb nur von der Sync-Sperre.
- **`seit`** ist einschließlich (`>=`): Lieber einmal doppelt als einmal verpasst.
- **Picklisten** entstehen beim Wechsel in einen der eingestellten Status (Standard: `processing`), genau
  einmal je Bestellung. Ändert sich die Bestellung, wird eine offene Liste neu berechnet (`version` + 1); eine
  Liste in Arbeit wird nie still geändert, sondern bekommt einen `hinweis`. Storniert/erstattet/fehlgeschlagen
  setzt eine offene Liste auf `storniert`. Jede Änderung zählt `version` hoch und setzt `geaendert`.
- **Sets** werden mit derselben Regel aufgelöst wie die Lagerbuchung (Stückliste, wählbare Module je Variante),
  Sets in Sets rekursiv (max. 5 Ebenen). `aus` ist immer das äußerste Set.

### 11.3 Beispiel: Fehler bei falscher Version

```http
POST /wp-json/lw16/v1/lager/picklisten/123/status
{ "status": "in_arbeit", "version": 3 }

HTTP/1.1 409 Conflict
{ "code": "lager_version_konflikt", "message": "Pickliste 123 hat Version 4, gesendet wurde 3.",
  "data": { "status": 409, "version": 4, "listen_status": "offen" } }
```

Ist die Liste storniert, steht wie in 5.5 verlangt `data.status = "storniert"` (der HTTP-Status 409 steht dann
zusätzlich in `data.http`).

### 11.4 Druck-Agent (Etiketten)

Der Etiketten-Client (`raspberry-pi/haster_print_client.py`) fragt `GET /lw16-print-queue/v1/jobs` standardmäßig
per Long-Polling mit 25 s ab. Der Server prüft dabei jede Sekunde die Warteschlange und hält dauerhaft einen
PHP-Worker belegt. Empfohlen (nur Konfiguration am Pi, siehe `raspberry-pi/.env.example`):
`LONG_POLL_ENABLED=false`, `FALLBACK_POLL_INTERVAL=10`, `IDLE_POLL_MAX=60` und die Türklingel über Home Assistant
(`DOORBELL_MQTT_HOST`), damit ein neuer Job trotzdem sofort gedruckt wird. ETag/304 auf `/jobs` bringt nichts,
solange der Client kein `If-None-Match` schickt – deshalb nicht umgesetzt.
