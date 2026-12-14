# Haster/Lindenweg16 Druck-Client (Raspberry Pi)

Holt Druckjobs aus der Druck-Warteschlange von WordPress/WooCommerce ab und
druckt sie über CUPS auf einem lokal per USB angeschlossenen
Etikettendrucker – DHL-Versandlabels ebenso wie Artikel- und
Lagerplatz-Etiketten oder andere Etiketten aus dem Plugin. Ein Client
bedient genau einen Drucker; mehrere Drucker (z. B. einen für DHL-Labels
am Packtisch, einen fürs Lager) bedeuten mehrere registrierte Drucker im
Backend und entsprechend mehrere laufende Client-Instanzen – auf einem
oder auf mehreren Raspberry Pis, siehe unten.

Wie Versandlabel und Lieferschein zusammenspielen (Bestand, Ablauf,
Schnittstelle): [PRINTING.md](PRINTING.md). Einrichtung des A4-Druckers für
Lieferscheine: Abschnitt [„Lieferschein-Drucker (A4)“](#lieferschein-drucker-a4).

**Wichtig zum Netzwerk:** Der Pi baut ausschließlich eine ausgehende
HTTPS-Verbindung zum WordPress-Server auf ("Pull"-Client). Es wird **keine
Portfreigabe am Router** benötigt und **kein eingehender Port** geöffnet –
weder auf dem Pi noch auf dem Server. Solange der Pi Internetzugang hat,
funktioniert er unverändert weiter, egal in welchem Netzwerk er steht.

## Installation

### 1. Raspberry Pi OS installieren

Raspberry Pi Imager verwenden, "Raspberry Pi OS Lite" (64-Bit) empfohlen.
SSH beim Flashen aktivieren, dann den Pi per SSH erreichen.

### 2. System aktualisieren

```bash
sudo apt update && sudo apt full-upgrade -y
```

**Hinweis zum Benutzernamen:** Die Beispielbefehle in dieser Anleitung
verwenden `pi` als Benutzername. Auf aktuellen Raspberry Pi OS-Images
(Bookworm und neuer) gibt es diesen Standardbenutzer nicht mehr – es
zählt der Benutzer, den man beim Flashen selbst festgelegt hat. Vor dem
Copy-Paste einmal mit `whoami` den eigenen Benutzernamen prüfen und
überall `pi` dadurch ersetzen (auch in `haster-print.service`, Schritt 9).

### 2b. Bei WLAN: Energiesparmodus abschalten (dringend empfohlen)

Läuft der Pi über WLAN statt Kabel, schaltet der WLAN-Chip standardmäßig
zwischendurch kurz in den Stromsparmodus – dabei können laufende
Verbindungen (egal ob zum Etikettendrucker-Server, zur Bambu-Bridge oder
zu WordPress) mit einem harten `Connection reset by peer` abreißen, auch
mitten in einer Übertragung. Das äußert sich als sporadische,
scheinbar zusammenhanglose Netzwerkfehler in den Logs beider Bridges.

Prüfen:

```bash
iwconfig wlan0 | grep -i power
```

Steht dort `Power Management:on`, dauerhaft abschalten:

```bash
sudo tee /etc/systemd/system/wifi-powersave-off.service > /dev/null <<'UNIT'
[Unit]
Description=WLAN-Energiesparmodus dauerhaft abschalten (verhindert sporadische Verbindungsabbrueche)
After=network.target

[Service]
Type=oneshot
ExecStart=/sbin/iw dev wlan0 set power_save off
RemainAfterExit=yes

[Install]
WantedBy=multi-user.target
UNIT

sudo systemctl daemon-reload
sudo systemctl enable --now wifi-powersave-off.service
```

Ein einfaches `iw wlan0 set power_save off` von Hand reicht nur bis zum
nächsten Neustart – der Dienst oben setzt es bei jedem Boot neu.

### 3. CUPS installieren

Nur nötig für den CUPS-Druckweg (Standard, `PRINT_BACKEND=cups`). Wird
stattdessen `brother_ql` verwendet (siehe Abschnitt weiter unten), kann
dieser Schritt komplett übersprungen werden.

```bash
sudo apt install -y cups python3-venv python3-pip
sudo usermod -aG lpadmin $(whoami)
```

Web-Oberfläche von außerhalb des Pi erreichbar machen (optional, für die
Einrichtung praktisch):

```bash
sudo cupsctl --remote-admin --remote-any --share-printers
sudo systemctl restart cups
```

### 4. Drucker einrichten

Drucker per USB anschließen, dann entweder über die CUPS-Weboberfläche
(`http://<pi-adresse>:631/admin`) oder per Kommandozeile einrichten. Der
Name, den der Drucker dabei bekommt, ist `PRINTER_NAME` in der `.env`.

```bash
lpinfo -v            # verfügbare Geräte auflisten
sudo lpadmin -p DHL_PRINTER -E -v usb://... -m everywhere
```

Es wird **kein bestimmtes Druckermodell vorausgesetzt** – jeder Drucker, der
sich als CUPS-Drucker einrichten lässt (auch generische Thermodrucker über
`everywhere` bzw. ein passendes PPD), funktioniert.

Für Thermolabel-Drucker: In den CUPS-Druckereinstellungen die Medien-/
Papiergröße möglichst nicht auf A4 vorgeben – der Client übergibt die
Seitengröße ohnehin explizit je Druckjob (103×199 mm für das DHL-Format
910-300-610), damit das Label 1:1 ohne Skalierung herauskommt.

### 5. Drucker testen

```bash
echo "Testseite" | lp -d DHL_PRINTER
```

### 6. Python-Abhängigkeiten installieren

Im `raspberry-pi`-Ordner des Checkouts ausführen (dort liegen
`haster_print_client.py` & Co.):

```bash
SRC="$(pwd)"
sudo mkdir -p /opt/haster-print
sudo chown $(whoami):$(whoami) /opt/haster-print
cp "$SRC"/haster_print_client.py "$SRC"/requirements.txt "$SRC"/.env.example /opt/haster-print/
cd /opt/haster-print
python3 -m venv venv
venv/bin/pip install -r requirements.txt
```

Bei `PRINT_BACKEND=brother_ql` (siehe unten) zusätzlich `requirements-brother-ql.txt`
mitkopieren und installieren (weiterhin in `/opt/haster-print`, `$SRC` ist
noch aus dem Befehl oben gesetzt):

```bash
cp "$SRC"/requirements-brother-ql.txt /opt/haster-print/
venv/bin/pip install -r requirements-brother-ql.txt
```

### 7./8. `.env` konfigurieren und Token eintragen

Im WordPress-Backend unter **Lindenweg16 → Betrieb → Druck-Warteschlange: Drucker** einen
Drucker anlegen (z. B. Drucker-ID `eg_dhl`, Name „EG DHL"). Das dabei
angezeigte Token wird **nur einmalig** angezeigt – sofort übernehmen.

```bash
cp .env.example .env
nano .env
```

Mindestens ausfüllen:

```env
WORDPRESS_URL=https://IHRE-DOMAIN.de
API_TOKEN=<das einmalig angezeigte Token>
PRINTER_ID=eg_dhl
PRINTER_NAME=DHL_PRINTER
```

### 9. systemd-Service installieren

`haster-print.service` enthält `User=pi` – vor dem Kopieren durch den
eigenen Benutzernamen ersetzen (siehe Hinweis in Schritt 3):

```bash
sed "s/User=pi/User=$(whoami)/" haster-print.service | sudo tee /etc/systemd/system/haster-print.service
sudo systemctl daemon-reload
sudo systemctl enable haster-print
```

### 10. Dienst starten

```bash
sudo systemctl start haster-print
sudo systemctl status haster-print
journalctl -u haster-print -f
```

Der Dienst startet nach jedem Neustart des Pi automatisch wieder
(`systemctl enable`), auch nach einem Stromausfall.

### 11. Testlabel aus WordPress drucken

Im WordPress-Backend unter **Lindenweg16 → Betrieb → Druck-Warteschlange: Drucker** bei dem
angelegten Drucker auf **„Testlabel drucken"** klicken. Der Pi holt den
Job beim nächsten Kontakt ab (mit Türklingel sofort, sonst nach höchstens
`IDLE_POLL_MAX` Sekunden, Standard 60) und
druckt ein Label mit dem Text „HASTER HAKEN / TESTLABEL / KEINE
VERSENDUNG" – es entsteht dabei keine echte DHL-Sendung.

## Betrieb

### Abfrage-Takt (kein Long Polling mehr)

Seit Plugin **0.111.0** antwortet WordPress auf `GET /jobs` **sofort**:
`200` mit der Liste, wenn Jobs warten, sonst `204`. Long Polling gibt es
nicht mehr – eine wartende Anfrage hielt auf dem Shared Hosting bis zu 30 s
einen der knappen PHP-Prozesse besetzt, und Besucher des Shops mussten auf
einen freien warten (Antwortzeiten von 0,8 auf 2,5 s, gelegentlich
HTTP 500). Der Parameter `wait` wird noch angenommen, aber ignoriert; schickt
ein Client `wait` > 0, meldet die **Systemprüfung** im ERP ihn als veraltet.

Der Client fragt deshalb in Abständen selbst nach:

- nach einer leeren Antwort **10 s** Pause (`FALLBACK_POLL_INTERVAL`),
  jede weitere leere Antwort verdoppelt die Pause bis **60 s**
  (`IDLE_POLL_MAX`),
- nach einem Job sofort die nächste Abfrage und danach wieder ab 10 s.

Empfohlen zusätzlich: die Türklingel über Home Assistant (`DOORBELL_MQTT_HOST`,
siehe `.env.example` und Abschnitt „Türklingel“ weiter unten). Mit Klingel kommt ein
Job sofort an; ohne Klingel spätestens nach `IDLE_POLL_MAX` Sekunden.

```env
LONG_POLL_ENABLED=false
FALLBACK_POLL_INTERVAL=10
IDLE_POLL_MAX=60
```

`LONG_POLL_ENABLED=true` aus einer alten `.env` schadet nicht mehr (der
Server wartet ohnehin nicht), wird aber im Log und in der Systemprüfung
angemahnt – bitte auf `false` setzen. PHP-`max_execution_time` und
Proxy-Timeouts müssen für die Pi-Clients nicht mehr erhöht werden.

### Netzwerkfehler und Backoff

Ist der WordPress-Server nicht erreichbar, wartet der Client mit
exponentiellem Backoff (1 s, 2 s, 4 s, 8 s, 16 s, danach `MAX_RETRY_DELAY`)
und versucht es erneut – ohne den Server mit Anfragen zu fluten. Sobald
eine Verbindung wieder klappt, wird der Backoff zurückgesetzt. Kein
Druckjob geht dabei verloren: Er bleibt in der Warteschlange, bis der Pi
wieder Kontakt hat.

### Umzug in ein anderes Netzwerk

Der Pi benötigt ausschließlich `WORDPRESS_URL`, `API_TOKEN`, `PRINTER_ID`
und `PRINTER_NAME`. Er kennt und braucht seine eigene lokale IP-Adresse
nicht als Konfigurationswert – ein Umzug in ein anderes Netzwerk (Haus A
→ Haus B → Büro → Lager) erfordert keine Änderung auf der
WordPress-Seite, solange der Pi Internetzugang hat.

### Mehrere Drucker

Jeder Drucker bekommt eine eigene Drucker-ID und ein eigenes Token im
Backend, und jeder Client-Prozess bedient genau eine Drucker-ID – er
druckt, was in der Warteschlange für diese ID liegt, egal ob DHL-Label,
Artikel- oder Lagerplatz-Etikett. Zwei gängige Aufbauten:

**Ein Pi, zwei Drucker** – empfohlen, wenn beide Drucker nah beieinander
stehen (z. B. Packtisch und Lager im selben Raum oder Gebäude): Beide
Drucker per USB an denselben Pi, in CUPS als zwei separate Drucker
einrichten (Schritt 4, zweimal mit unterschiedlichem `-p NAME`). Dann
reicht **eine** Installation in `/opt/haster-print` mit der systemd-Vorlage
`haster-print@.service`: Jede Instanz liest ihre eigene Datei
`/opt/haster-print/<instanz>.env` (`PRINTER_ID`/`PRINTER_NAME`
unterschiedlich), z. B. `haster-print@a4` → `a4.env`. Der bisherige
Einzeldienst `haster-print` (liest `.env`) läuft daneben unverändert weiter.
Günstiger und weniger zu warten als ein zweiter Pi.

```bash
sed "s/User=pi/User=$(whoami)/" haster-print@.service | sudo tee /etc/systemd/system/haster-print@.service
sudo systemctl daemon-reload
sudo systemctl enable --now haster-print@a4
```

(Früher: zwei Kopien von `/opt/haster-print` mit je eigener Unit – das
funktioniert weiterhin.)

**Zwei separate Pis** – sinnvoll, wenn die Drucker weit auseinander
stehen (unterschiedliche Räume, Stockwerke oder Standorte): ein
eigenständiger Pi direkt am jeweiligen Drucker, jeder mit eigener
Installation nach dieser Anleitung und eigener `.env`. Kein
USB-Kabel quer durchs Gebäude nötig, und fällt ein Pi aus, druckt der
andere trotzdem weiter.

In beiden Fällen ändert sich am WordPress-Backend nichts weiter: Jeder
Drucker wird dort einmal angelegt, unabhängig davon, wie viele Pis dahinterstehen.

### Lieferschein-Drucker (A4)

Ein A4-Laser am selben Pi druckt bei jeder versandfertigen Bestellung den
Lieferschein, das DHL-Label kommt wie bisher am Etikettendrucker – erst der
Lieferschein, dann das Label. Hier am Beispiel **Samsung SCX-4200** (nur USB,
Treiber `splix`). Hintergrund: [PRINTING.md](PRINTING.md).

**1. Drucker in CUPS einrichten** (Queue `samsung_a4`, A4, 600 dpi,
einseitig, nicht Standarddrucker). Das Skript ist idempotent, erneut
ausführen schadet nicht:

```bash
cd raspberry-pi
sudo ./setup-samsung.sh
lp -d samsung_a4 testseite.pdf
```

Findet es den Drucker oder das PPD nicht: `lpinfo -v` bzw.
`lpinfo -m | grep -i 4200` ansehen und mit `DEVICE_URI=…` bzw.
`PPD_MODEL=…` vor dem Aufruf übersteuern.

**2. Drucker im ERP anlegen und Token holen:** Profilmenü →
Etikettendrucker → „Neuen Drucker anlegen“, Drucker-ID `a4`, Name z. B.
„Lieferscheine Packtisch“. Das Token erscheint **nur einmal** – sofort
kopieren. Es gilt ausschließlich für die Druck-Schnittstelle und nur für die
Jobs dieses Druckers. Verloren oder verraten: „Token neu erzeugen“.

**3. Client-Instanz für den A4-Drucker** (Programm aus Schritt 6 ist schon
in `/opt/haster-print`; bei einem Update `haster_print_client.py` neu
hineinkopieren):

```bash
cp haster_print_client.py /opt/haster-print/
cp .env.a4.example /opt/haster-print/a4.env
nano /opt/haster-print/a4.env      # WORDPRESS_URL, API_TOKEN, PRINTER_ID=a4, PRINTER_NAME=samsung_a4
sed "s/User=pi/User=$(whoami)/" haster-print@.service | sudo tee /etc/systemd/system/haster-print@.service
sudo systemctl daemon-reload
sudo systemctl enable --now haster-print@a4
journalctl -u haster-print@a4 -f
```

Erst ausprobieren ohne zu drucken: `DRY_RUN=true` in `a4.env` – der Client
loggt dann nur, was er drucken würde (mit dem `lp`-Befehl), und lässt die
Jobs liegen. Danach wieder `false` und `sudo systemctl restart haster-print@a4`.

**4. Testseite aus dem ERP:** Beim Drucker `a4` das Format „A4-Blatt“
wählen und „Testetikett drucken“.

**5. Einschalten:** Einstellungen → Plugin → „Automatischer DHL-Druck“:
„Lieferschein automatisch drucken“ anhaken, Drucker-ID `a4`. Ab jetzt:
Bestellung auf „Kommissioniert“ (oder DHL-Label erzeugt) → Lieferschein
am A4-Drucker; das Label wartet bis zu 10 Minuten auf ihn.

**Fehlerverhalten:** Der Client wartet, bis CUPS den Auftrag erledigt hat.
Ist die Queue gestoppt oder hängt der Auftrag länger als
`CUPS_JOB_TIMEOUT` (180 s) – Drucker aus, Papier leer –, bricht er ihn ab und
meldet einen Fehler. Das ERP versucht es nach 1 und nach 2 Minuten erneut;
nach dem dritten Versuch bleibt der Auftrag auf „Fehler“ und lässt sich im
ERP mit „Erneut senden“ neu anstoßen. Grenze: Nimmt der Drucker die Daten
an und meldet erst danach „Papier leer“, sieht CUPS über USB davon oft
nichts – dann gilt der Auftrag als gedruckt und kommt heraus, sobald Papier
nachgelegt ist.

#### Versandbogen: Label und Lieferschein auf einem Klebebogen

Statt Lieferschein auf Papier und Label am Etikettendrucker kann der
A4-Drucker beides auf **einen A4-Klebebogen mit zwei Etiketten (je
210 × 148 mm, für Laser)** drucken: oben das DHL-Label (gedreht,
unverkleinert), unten der Lieferschein im Format A5 quer. Ein langer
Lieferschein läuft auf den Etiketten des nächsten Bogens weiter; beim
zweiten Paket einer Bestellung trägt der Bogen nur das Label. Es liegen
also immer nur Klebebögen im Drucker. Gedruckt wird, sobald das Label
entsteht.

Einmalig auf dem Pi (PyMuPDF setzt den Bogen zusammen):

```bash
cp ~/woocommerce-erp/raspberry-pi/{haster_print_client.py,requirements-versandbogen.txt} /opt/haster-print/
cd /opt/haster-print && venv/bin/pip install -r requirements-versandbogen.txt
sudo systemctl restart haster-print@a4
```

Im ERP: Einstellungen → Plugin → „Versandbogen“ anhaken (Drucker-ID wie bei
„Lieferschein automatisch drucken“, also `a4`). Sitzt der Druck auf den
Etiketten etwas daneben: `VERSANDBOGEN_OFFSET_X_MM` / `VERSANDBOGEN_OFFSET_Y_MM`
in `a4.env` (Millimeter, positiv = nach rechts/unten), dann Dienst neu starten.

**Fehlersuche:**

```bash
lpstat -p                          # Zustand aller Queues (idle, printing, disabled)
lpstat -o samsung_a4               # hängende Aufträge in CUPS
sudo cupsenable samsung_a4         # gestoppte Queue wieder starten
journalctl -u haster-print@a4 -f   # Client des A4-Druckers
journalctl -u haster-print -f      # Client des Etikettendruckers
```

Im ERP unter Profilmenü → Etikettendrucker: Reiter „Drucker“ zeigt Online
und „Letzter Kontakt“ (Heartbeat bei jeder Abfrage), Reiter „Aufträge“ Art,
Versuche, Fehlermeldung und „Neuer Versuch ab …“.

### Brother QL über brother_ql (ohne CUPS)

Manche Brother-QL-Modelle (u. a. der QL-710W) lassen sich unter Linux
über CUPS **nicht** sauber einrichten: `-m everywhere` funktioniert nur
über IPP/Netzwerk (nicht USB), und weder Gutenprint noch Brothers
eigenes `.deb`-Treiberpaket (nur i386, läuft nicht auf einem ARM-Pi)
liefern ein passendes PPD. Für diese Fälle druckt der Client stattdessen
direkt per USB mit der Python-Bibliothek [`brother_ql`](https://github.com/pklaus/brother_ql) –
CUPS wird dabei komplett umgangen, Schritt 3–5 dieser Anleitung entfallen.

**1. Abhängigkeiten installieren** (siehe Schritt 6 oben):

```bash
cd /opt/haster-print
venv/bin/pip install -r requirements-brother-ql.txt
```

**2. USB-Zugriff ohne root erlauben.** Der Dienst läuft nicht als root –
ohne udev-Regel bekommt `brother_ql` beim Senden „Permission denied".
Vendor-/Produkt-ID mit `lsusb` ermitteln (Zeile z. B.
`Bus 001 Device 004: ID 04f9:2043 Brother Industries, Ltd`) und eine
Regel für genau diese IDs anlegen:

```bash
lsusb | grep -i brother
sudo tee /etc/udev/rules.d/99-brother-ql.rules <<'EOF'
SUBSYSTEM=="usb", ATTR{idVendor}=="04f9", ATTR{idProduct}=="2043", MODE="0666"
EOF
sudo udevadm control --reload-rules
sudo udevadm trigger
```

(idVendor/idProduct ggf. an die `lsusb`-Ausgabe anpassen, falls
abweichend von 04f9:2043.)

**3. `.env` konfigurieren:**

```env
PRINT_BACKEND=brother_ql
BROTHER_QL_MODEL=QL-710W
# Muss zur eingelegten Rolle passen (siehe LabelSheet::rolls() im Plugin):
# DK-11201 (29x90mm, gestanzt)  -> 29x90
# DK-11209 (62x29mm, gestanzt)  -> 62x29
# DK-22205 (endlos, 62mm breit) -> 62
BROTHER_QL_LABEL=29x90
BROTHER_QL_USB_IDENTIFIER=usb://0x04f9:0x2043
```

`PRINTER_NAME` bleibt in der `.env` stehen, wird bei diesem Backend aber
nicht verwendet – es wird kein CUPS-Drucker benötigt.

**4. Testen.** Schritt 9/10 (systemd-Service) wie gewohnt einrichten,
dann Schritt 11 (Testlabel im Backend anklicken). Bei Problemen zeigt
`journalctl -u haster-print -f` die genaue Fehlermeldung – häufigste
Ursachen: udev-Regel fehlt/IDs falsch (`Permission denied` oder
`Errno 13`), oder `BROTHER_QL_LABEL` passt nicht zur eingelegten Rolle
(der Client meldet dann selbst eine Grössenabweichung, statt schief zu
drucken).

**Wichtig:** Das konfigurierte `BROTHER_QL_LABEL` muss zur *physisch
eingelegten* Rolle passen – die Software kann das nicht automatisch
erkennen. Ein Drucker, der auf diesem Weg betrieben wird, sollte im
Backend nur für die eine dazu passende Etikettenart (z. B.
Artikel-/Lagerplatz-Etiketten im Standardformat) ausgewählt werden,
nicht für DHL-Labels anderer Grösse.

### Token neu erzeugen

Falls ein Token in falsche Hände geraten ist: im Admin bei „Token neu
erzeugen" klicken (das alte Token wird sofort ungültig) und die `.env`
auf dem Pi mit dem neuen Wert aktualisieren, dann:

```bash
sudo systemctl restart haster-print
```

## Manueller End-to-End-Test

```
WooCommerce-Testbestellung anlegen
        ↓
DHL-Label erzeugen (Einstellung "Automatisch drucken" muss aktiv sein)
        ↓
Lindenweg16 → Betrieb → Druck-Warteschlange: Jobs: neuer Eintrag "Wartend"
        ↓
Pi erkennt den Job (journalctl -u haster-print -f zeigt "Job … verfügbar")
        ↓
Pi lädt das PDF herunter und übergibt es an CUPS
        ↓
Etikett kommt am Drucker heraus
        ↓
Lindenweg16 → Betrieb → Druck-Warteschlange: Jobs: Eintrag wechselt auf "Gedruckt"
```

## Bambu-Lab-Bridge (3D-Drucker)

Zweiter, unabhängiger Dienst in diesem Ordner: `bambu_bridge.py`
verbindet einen Bambu-Lab-3D-Drucker im **LAN-Modus** (kein
Bambu-Cloud-Login) mit der Bambu-Warteschlange von WordPress
(`Lindenweg16 → Betrieb → Bambu-Lab-Drucker`). Sie holt geslicte
Druckdateien (`.gcode.3mf`) in Abständen ab (siehe „Abfrage-Takt der
Bridge“ unten), lädt sie per **implizitem FTPS** (Port 990) auf den Drucker,
startet den Druck per MQTT und meldet Fortschritt sowie Live-Status
(Temperaturen, Restzeit) laufend zurück.

**Anders als beim Etikettendrucker-Client** genügt hier kein reiner
Internetzugang: Die Bridge braucht zusätzlich eine Verbindung im
**lokalen Netz** zum Drucker (MQTT Port 8883, FTPS Port 990) – Bridge und
Drucker müssen also im selben Netzwerk stehen. Für den Weg zu WordPress
gilt weiterhin: nur ausgehende HTTPS-Verbindungen, kein eingehender Port.

### Schnellinstallation

Am Drucker zuerst LAN-Modus aktivieren und in WordPress einen Drucker
anlegen (Schritte 1–2 unten), danach führt
[`install-bambu-bridge.sh`](install-bambu-bridge.sh) durch den Rest:
Python-Umgebung, Abhängigkeiten, Konfiguration (fragt IP/Zugangscode/
Token interaktiv ab) und den systemd-Dienst. Es erkennt eine bestehende
Etikettendrucker-Installation (`haster-print`) automatisch, lässt sie
unangetastet und übernimmt daraus sogar `WORDPRESS_URL` als Vorschlag.
Erneutes Ausführen ist unbedenklich (fragt, ob eine vorhandene
Konfiguration erhalten bleiben soll).

```bash
cd raspberry-pi
./install-bambu-bridge.sh
```

Wer lieber jeden Schritt einzeln nachvollziehen (oder das Skript nicht
nutzen) möchte, findet ihn im Folgenden unverändert von Hand beschrieben.

### 1. Am Drucker: LAN-Modus und Entwicklermodus aktivieren

Am Display: Einstellungen → LAN-Modus (bzw. „LAN Only Mode") aktivieren.
Notiert werden IP-Adresse, Zugangscode und Seriennummer – alle drei
stehen dort auf einem Bildschirm.

**Zusätzlich den Entwicklermodus („Developer Mode“) einschalten.** Seit
der Firmware mit Bambus Autorisierungssystem (X1-Serie ab 01.08.03.00,
P1/A1 mit späteren Updates) nimmt der Drucker Druckstarts von Fremdsoftware
nur noch im Entwicklermodus an. Ohne ihn liest die Bridge zwar den Status,
aber jeder Auftrag scheitert mit „Drucker hat den Druck nicht begonnen“
bzw. einer Ablehnung des Startkommandos.

Folgen des LAN- und Entwicklermodus: **Bambu Cloud und die Bambu Handy App
funktionieren nicht mehr**, Bambu leistet für diesen Modus keinen Support.
Bambu Studio im selben Netz funktioniert weiter (LAN-Druck). Drucke aus
der Ferne laufen dann über das ERP (Bambu-Lab-Drucker → Aufträge →
Datei hochladen).

Eine feste IP-Reservierung im Router (DHCP-Reservierung anhand der
MAC-Adresse des Druckers) verhindert, dass sich die Adresse nach einem
Neustart des Druckers ändert und die `.env.bambu` dadurch veraltet.

### 2. Im WordPress-Backend: Drucker anlegen

Unter **Lindenweg16 → Betrieb → Bambu-Lab-Drucker** einen Drucker
anlegen (Drucker-ID, Name, IP, Seriennummer wie in Schritt 1 notiert).
Das dabei angezeigte Token wird **nur einmalig** angezeigt – sofort
übernehmen.

Den **LAN-Zugangscode speichert WordPress nicht** (ab Version 0.53.0;
ältere, früher gespeicherte Codes löscht das Update). Er gehört nur in
die `.env.bambu` auf dem Pi – der Server braucht ihn nie, und bei einem
kompromittierten Webhoster läge er sonst mit in der Datenbank.

### 3. Python-Abhängigkeiten installieren

```bash
SRC="$(pwd)"
sudo mkdir -p /opt/bambu-bridge
sudo chown $(whoami):$(whoami) /opt/bambu-bridge
cp "$SRC"/bambu_bridge.py "$SRC"/requirements-bambu.txt "$SRC"/.env.bambu.example /opt/bambu-bridge/
cd /opt/bambu-bridge
python3 -m venv venv
venv/bin/pip install -r requirements-bambu.txt
```

Für das Kamera-Standbild (nur X1-Serie, siehe Abschnitt weiter unten)
zusätzlich:

```bash
sudo apt install -y ffmpeg
```

### 4. `.env.bambu` konfigurieren

```bash
cp .env.bambu.example .env.bambu
nano .env.bambu
```

Mindestens ausfüllen: `WORDPRESS_URL`, `API_TOKEN` (aus Schritt 2),
`PRINTER_ID` (dieselbe Drucker-ID wie im Backend), `BAMBU_IP`,
`BAMBU_ACCESS_CODE`, `BAMBU_SERIAL`.

### 5. systemd-Service installieren

`bambu-bridge.service` enthält `User=pi` – vor dem Kopieren durch den
eigenen Benutzernamen ersetzen:

```bash
sed "s/User=pi/User=$(whoami)/" bambu-bridge.service | sudo tee /etc/systemd/system/bambu-bridge.service
sudo systemctl daemon-reload
sudo systemctl enable bambu-bridge
sudo systemctl start bambu-bridge
sudo systemctl status bambu-bridge
journalctl -u bambu-bridge -f
```

### 6. Test

Im WordPress-Backend unter **Lindenweg16 → Betrieb → Bambu-Lab-Drucker**
sollte der Drucker nach kurzer Zeit als „Online" mit Live-Status
erscheinen. Über den Reiter **„Aufträge"** lässt sich eine geslicte
`.gcode.3mf`-Datei hochladen und einreihen – oder eine Druckdatei wählen,
die ohnehin schon an einer aktiven Artikelrevision hängt („Aus der
Modellablage einreihen"). Die Bridge holt sie beim nächsten Kontakt ab,
überträgt sie und startet den Druck. Fortschritt und Restzeit erscheinen
live in der Druckerkarte, bis der Auftrag als „Fertig" markiert wird.

Meldet die Karte **„Drucker nicht erreichbar"**, läuft die Bridge, findet
aber den Drucker im LAN nicht: Gerät aus, IP geändert (DHCP-Reservierung
im Router setzen) oder Zugangscode falsch. Startet ein Auftrag nicht
innerhalb von `PRINT_START_TIMEOUT` Sekunden (Standard 300), gilt er als
fehlgeschlagen und blockiert die Warteschlange nicht weiter.

Der LAN-Zugangscode ist das Passwort des Druckers – wer ihn kennt, kann
im selben Netz Dateien aufspielen und Drucke auslösen. Er wird deshalb
nur Benutzern mit der Berechtigung zur Druckerverwaltung angezeigt und
nach dem Speichern nicht mehr in die Seite zurückgeschrieben.

### Update einspielen

`bambu_bridge.py` läuft NICHT aus dem geklonten Repository, sondern aus
einer eigenen Kopie unter `/opt/bambu-bridge/bambu_bridge.py` (siehe
Schnellinstallation oben) – ein `git pull` im Repository-Verzeichnis
aktualisiert diese Kopie NICHT von selbst. Nach einem `git pull` also
zusätzlich:

```bash
cp ~/woocommerce-erp/raspberry-pi/bambu_bridge.py /opt/bambu-bridge/bambu_bridge.py
sudo systemctl restart bambu-bridge
```

Zur Kontrolle, dass der neue Stand wirklich läuft (Beispiel mit einer
Funktion, die es erst seit einer bestimmten Änderung gibt):

```bash
grep -c find_ams_tray_for_filament /opt/bambu-bridge/bambu_bridge.py
```

Ein Neustart mitten in einem laufenden Druck lässt die Bridge die
Fortschritts-Verfolgung für den gerade laufenden Auftrag verlieren (der
Druck selbst läuft am Drucker unabhängig weiter) – der Auftrag bleibt
dann in der „Aufträge"-Liste auf seinem letzten Stand hängen, bis
entweder ein späterer MQTT-Report ihn doch noch abschließt oder die
automatische Wartung ihn nach `BambuJobRepository::LOCK_TIMEOUT_MINUTES`
(180 Minuten) wieder freigibt. Updates deshalb nach Möglichkeit
zwischen zwei Aufträgen einspielen.

### Mehrere Bambu-Drucker

Jeder Drucker bekommt eine eigene Drucker-ID und ein eigenes Token,
genau wie bei den Etikettendruckern. Für mehrere Bambu-Drucker am selben
Raspberry Pi mehrere Kopien von `/opt/bambu-bridge` mit je eigener
`.env.bambu` und eigener systemd-Unit anlegen (kopiert aus
`bambu-bridge.service` mit angepasstem `WorkingDirectory` und
`ExecStart`) – dieselbe Bauform wie bei mehreren Etikettendruckern an
einem Pi (siehe oben, Abschnitt „Mehrere Drucker").

### Abfrage-Takt der Bridge

Wie beim Etikettendrucker-Client antwortet WordPress sofort (seit Plugin
0.111.0, kein Long Polling mehr). Die Bridge fragt nach einer leeren
Antwort nach **5 s** wieder (`FALLBACK_POLL_INTERVAL`), danach mit
verdoppelter Pause bis **60 s** (`IDLE_POLL_MAX`). **Schneller** – höchstens
alle `BUSY_POLL_MAX` Sekunden (15) – fragt sie nur, solange am Drucker ein
Druck läuft oder WordPress meldet, dass Aufträge auf diesen Drucker warten
(Antwortkopf `X-LW16-Erwartet: 1`, z. B. weil die Platte noch nicht als
abgeräumt bestätigt ist). Nach einem Auftrag geht es sofort wieder ab 5 s.
Der Slicing-Worker fragt genauso (5 s bis 60 s, nach einem Auftrag wieder 5 s).

**Leerlauf und Last auf dem Webspace.** Jede Abfrage startet auf dem
Webspace WordPress samt WooCommerce komplett. Damit drei Programme auf dem
Pi im Leerlauf nicht alle paar Sekunden anklopfen (im November 2026 waren
das rund 1.800 Aufrufe pro Stunde, bis der Webspace mit 500/503
ausstieg), gilt seit 0.76.2 für alle drei:

- **Leerlauf:** Nach jeder leeren Antwort (`204`) verdoppelt sich die
  Pause bis zur nächsten Abfrage – `FALLBACK_POLL_INTERVAL`, dann 10, 20,
  40 … bis `IDLE_POLL_MAX` (alle drei 60 s; Etiketten beginnen bei 10 s).
  Sobald ein Job kommt, geht es wieder im kurzen Takt weiter.
- **Status (Bambu):** Wird alle `STATUS_INTERVAL` Sekunden nur lokal
  geprüft und bloß bei einer echten Änderung gemeldet, sonst alle
  `STATUS_HEARTBEAT` Sekunden (seit 0.111.0: 120) als Lebenszeichen.
- **Kamera (Bambu):** Standbilder gehen nur hoch, solange in WordPress
  jemand das Live-Bild ansieht und bis zu zwei Minuten danach
  (`CAMERA_ONLY_WHEN_WATCHED`). Das erste frische Bild kann deshalb bis
  zu einer Minute dauern.
- **Serverfehler:** Bei `500`/`503` wartet das Programm wirklich immer
  länger (1, 2, 4 … 30 s) und beachtet einen `Retry-After`-Header – bis
  0.76.1 fragte es gerade bei Überlast jede Sekunde nach.

**Keine `.htaccess`-Drossel.** Ein Versuch, die Abfragen per
`mod_rewrite` (`R=429`, Zeitbedingungen) in der `.htaccess` abzuweisen,
hat auf dem IONOS-Webspace die ganze Seite mit Fehler 500 lahmgelegt
(November 2026). Die Entlastung gehört in die Pi-Programme (oben) und in
die Türklingel (unten).

### Türklingel über Home Assistant (statt ständig nachzufragen)

Seit 0.76.3 können Bambu-Bridge, Slicing-Worker und Etikettendrucker-Client
auf eine **Klingel** warten, statt WordPress laufend zu fragen: Kommt ein
neuer Auftrag (oder öffnet jemand das Kamerabild), ruft WordPress einen
Webhook von Home Assistant auf, Home Assistant gibt das per MQTT im
Heimnetz an den Pi weiter, und der Pi holt sich den Auftrag sofort – wie
bisher mit seinem Token. Die Klingel enthält keine Daten, nur den Kanal
(`bambu`, `slicing`, `etikett`, `kamera`) und ggf. die Drucker-ID.

Mit verbundener Klingel fragt jedes Programm nur noch alle
`DOORBELL_FALLBACK` Sekunden (Standard 300) selbst nach, für den Fall,
dass eine Klingel verloren geht. Ist Home Assistant oder der Broker weg,
geht es automatisch zurück auf das normale Nachfragen (`IDLE_POLL_MAX`).

**1. MQTT-Benutzer anlegen.** Das Mosquitto-Add-on meldet über die
Benutzer von Home Assistant an: Einstellungen → Personen → Benutzer →
neuer Benutzer, z. B. `lw16-pi` (nur lokal anmelden, kein Admin).

**2. Automation in Home Assistant anlegen** (Einstellungen →
Automationen → neu → ⋮ → In YAML bearbeiten). Die `webhook_id` ist ein
Geheimnis – eine lange, zufällige Zeichenkette verwenden:

```yaml
alias: LW16 Türklingel
description: WordPress meldet neue Aufträge an die Programme auf dem Raspberry Pi.
triggers:
  - trigger: webhook
    webhook_id: lw16-HIER-EINE-LANGE-ZUFAELLIGE-ZEICHENKETTE
    allowed_methods:
      - POST
    local_only: false   # wichtig: sonst kommt der Aufruf aus dem Internet nicht an
conditions:
  - condition: template
    value_template: >-
      {{ trigger.json is defined and trigger.json.channel in ['bambu', 'slicing', 'etikett', 'kamera'] }}
actions:
  - action: mqtt.publish
    data:
      topic: "lw16/klingel/{{ trigger.json.channel }}"
      payload: "{{ trigger.json.printer | default('') }}"
      qos: 1
mode: queued
max: 20
```

**3. Adresse über Nabu Casa holen.** Einstellungen → Home Assistant Cloud
→ Webhooks: bei der Automation „LW16 Türklingel“ einschalten und die
Adresse `https://hooks.nabu.casa/…` kopieren. (Geht auch:
`https://<deine-adresse>.ui.nabu.casa/api/webhook/<webhook_id>`.)

**4. In WordPress eintragen:** Betrieb → Bambu-Lab-Drucker → ganz unten
„Türklingel über Home Assistant“ → Adresse einfügen → „Speichern und
Testklingel“.

**5. Auf dem Pi** in jede `.env` (`.env.bambu`, `.env.slicing`, `.env`):

```env
DOORBELL_MQTT_HOST=192.168.178.10   # IP von Home Assistant
DOORBELL_MQTT_PORT=1883
DOORBELL_MQTT_USER=lw16-pi
DOORBELL_MQTT_PASSWORD=...
```

Slicing-Worker und Etikettendrucker-Client brauchen dafür `paho-mqtt`
(steht jetzt in `requirements.txt` bzw. `requirements-slicing.txt`; die
Bridge hat es ohnehin). Fehlt es, laufen sie wie bisher ohne Klingel.
Danach die Dienste neu starten. Im Log steht dann „Türklingel verbunden“,
bei der Testklingel „Klingel: bambu (test)“.

### Ist-Druckzeit im Druckjournal

Ist ein Bambu-Job aus einem Fertigungsauftrag entstanden (z. B. künftig
direkt aus „Artikel & Revisionen" heraus eingereiht), trägt ein
erfolgreich abgeschlossener Druck seine tatsächliche Druckzeit
automatisch in die Ist-vs-Plan-Auswertung unter „Produktionsplanung" ein
– ohne die manuelle Eingabe, die dort für rein manuell geführte
Druckaufträge weiterhin nötig ist. Die Ist-Arbeitszeit (Verpacken,
Stützstrukturen entfernen …) bleibt in jedem Fall eine manuelle Eingabe,
da sie sich aus dem Druckerstatus nicht ableiten lässt.

### AMS-Filamente, Kamera-Standbild, "Druckfarm"

Die Bridge liest aus demselben MQTT-Report, der Status/Temperaturen
liefert, auch die AMS-Belegung (Material, Farbe, Restmenge je Fach) mit
und meldet sie beim normalen Status-Heartbeat – kein eigener Kanal, kein
zusätzlicher Verbindungsaufbau. Im Admin erscheint sie direkt auf der
Druckerkarte.

Zusätzlich holt die Bridge alle `CAMERA_SNAPSHOT_INTERVAL` Sekunden
(Standard 10s) ein einzelnes JPEG-Standbild und lädt es hoch – kein
Dauerstream, nur ein regelmäßiges Bild, und nur solange jemand das
Live-Bild ansieht (`CAMERA_ONLY_WHEN_WATCHED=true`, siehe oben). Abschalten mit
`CAMERA_ENABLED=false` in `.env.bambu`.

**Nur die X1-Serie (X1C/X1E) wird unterstützt.** Sie liefert ihre
Kamera per RTSPS (RTSP über TLS, Port 322) – dafür braucht die Bridge
zusätzlich **`ffmpeg`** auf dem Pi:

```bash
sudo apt install -y ffmpeg
```

P1/A1-Drucker nutzen ein anderes, proprietäres Protokoll (JPEG-Framing
auf Port 6000) – das ist hier (noch) nicht implementiert, dort bleibt
das Kamera-Feld auf der Druckerkarte leer.

Beides erscheint auf der Druckerkarte unter „Bambu-Lab-Drucker" sowie
auf der eigenständigen Übersichtsseite **Fertigung → Druckfarm** (reine
Live-Ansicht ohne Verwaltungsformulare, für die Werkstatt-Anzeige) –
beide aktualisieren sich automatisch alle paar Sekunden per AJAX, ohne
manuelles Neuladen.

### Filament-Auswahl beim Einreihen

Wo ein Druckauftrag von Hand eingereiht wird (Bambu-Lab-Drucker →
Aufträge), steht – sofern der Drucker
gerade eine AMS-Belegung meldet – eine zusätzliche Auswahl „welches
Filament" zur Verfügung. Sie gilt für den **gesamten** Druckauftrag
(ein Material für die ganze Platte, kein Mehrfarb-/Mehrmaterial-Mapping
pro Bauteil – dafür weiterhin manuell in Bambu Studio slicen).

Ohne Auswahl sucht die Bridge das Fach selbst: Sie liest Filament-ID
**und Farbe** aus der Druckdatei und nimmt das passende, nicht leere
Fach (bei mehreren das vollste). Die Filament-ID allein reicht nicht – sie
steht für die Sorte (z. B. „Bambu PLA Matte“) und ist für alle Farben
gleich. Liegt das Filament nicht im AMS oder ist die Wahl nicht eindeutig,
startet der Druck **nicht**; der Auftrag scheitert mit einer Meldung, was
fehlt. Nur ohne Filament-Angabe in der Datei oder ohne AMS am Drucker
druckt der Drucker wie bisher mit dem eingelegten bzw. externen Filament.

### Sicherer Ablauf: Platte frei, unklare Aufträge, Neustart

- **„Platte ist frei“:** Sobald der Drucker einen Druck beginnt – auch
  einen privaten, am Display oder aus Bambu Studio gestarteten –, gilt
  seine Platte als belegt. Die Warteschlange liefert dann keinen Auftrag
  aus, bis jemand die Platte geräumt und im ERP bestätigt hat (Knopf
  „Platte ist frei“ an der Druckerkarte unter Bambu-Lab-Drucker oder beim
  Rüsten einer Werkstatt-Platte). Ein neu angelegter Drucker muss einmal
  freigegeben werden.
- **„Unklar“:** Weiß niemand sicher, wie ein Druck ausging (Bridge lange
  ohne Lebenszeichen, Drucker nach einem Neustart im Leerlauf), wird der
  Auftrag „unklar“ statt erneut gedruckt. Er sperrt die Warteschlange
  dieses Druckers, bis die Bridge ihn doch noch abschließt oder jemand ihn
  unter Bambu-Lab-Drucker → Aufträge klärt („Als fertig markieren“ bzw. „Als
  fehlgeschlagen markieren“). Gebucht wird erst bei der Ist-Meldung der
  Werkstatt-Platte im Workflow.
- **Neustart der Bridge/des Pi mitten im Druck:** Die Bridge merkt sich
  den laufenden Auftrag in `/var/lib/bambu-bridge/active-job.json` und
  gleicht ihn beim Start mit dem Drucker ab: läuft er noch, verfolgt sie
  ihn weiter; ist er fertig, meldet sie ihn ab; passt nichts, wird er
  unklar.
- **Endmeldungen gehen nicht verloren:** „Fertig“, „fehlgeschlagen“ und
  „unklar“ landen zuerst in `/var/lib/bambu-bridge/outbox.json` und
  werden wiederholt, bis WordPress sie annimmt.
- **Startbestätigung:** Lehnt der Drucker das Startkommando ab, scheitert
  der Auftrag sofort mit dem Grund des Druckers. Vor jedem Auftrag fordert
  die Bridge einen frischen Statusbericht an; ohne Verbindung zum Drucker
  nimmt sie keinen Auftrag an.

Neue, optionale Einstellungen in `.env.bambu` (Standardwerte genügen):
`START_ACK_TIMEOUT` (30), `STALE_REPORT_SECONDS` (120),
`FRESH_REPORT_TIMEOUT` (15), `PROGRESS_HEARTBEAT_SECONDS` (300),
`IDLE_GRACE_SECONDS` (120).

Die Logik ist mit Tests abgedeckt (ohne Drucker, ohne paho-mqtt):

```bash
pip install pytest requests
python3 -m pytest tests
```

### Zertifikat des Druckers

Der Drucker weist sich mit einem Zertifikat aus, das sich gegen keine
öffentliche CA prüfen lässt. Die Bridge merkt sich deshalb beim ersten
Kontakt den Fingerabdruck je Dienst (MQTT, FTPS, Kamera) in
`/var/lib/bambu-bridge/printer-cert.json` und verweigert danach jedes
andere Zertifikat – bevor der Zugangscode gesendet wird. Ein Gerät im
Netz, das sich als Drucker ausgibt, bekommt ihn so nicht.

Im Log steht beim ersten Start „Zertifikat des Druckers (mqtt)
festgeschrieben: …“. Meldet die Bridge später „legt ein anderes
Zertifikat vor als bekannt“, ist das entweder ein Angriff oder ein neues
Gerät bzw. ein Firmware-Update, das das Zertifikat erneuert hat. Wenn
sicher ist, dass der Drucker der richtige ist:

```bash
sudo rm /var/lib/bambu-bridge/printer-cert.json
sudo systemctl restart bambu-bridge
```

Wer den Fingerabdruck lieber fest vorgibt, trägt ihn als
`BAMBU_CERT_FINGERPRINT` in `.env.bambu` ein (dann wird nichts gemerkt).

Für die Kamera ruft die Bridge `ffmpeg` auf, das selbst kein Zertifikat
festschreiben kann. Die Bridge prüft das Zertifikat auf Port 322 deshalb
vorher selbst. Bekannte Einschränkung: Der Zugangscode steht in der
Kommandozeile von ffmpeg und ist für andere Benutzer auf dem Pi per `ps`
sichtbar. Auf einem Pi, der nur für die Bridge da ist, ist das
unkritisch; sonst `CAMERA_ENABLED=false` setzen.

### Druckermodell

Die Bridge leitet das Modell aus der Seriennummer ab (z. B. `00M…` =
X1C, `01P…` = P1S) und meldet es mit. WordPress übernimmt es nur, wenn
beim Drucker noch kein Modell eingetragen ist – ein eingetragenes hat
Vorrang, weil die Slicing-Profile am genauen Wortlaut hängen.

### Unsicherheiten des LAN-Protokolls

Bambu Lab dokumentiert das LAN-MQTT-/FTPS-Protokoll nicht offiziell. Die
hier verwendeten Topics und Kommandos entsprechen dem öffentlich
bekannten, breit genutzten Reverse-Engineering (u. a. aus
Home-Assistant- und OctoPrint-Integrationen) und funktionieren zum
Zeitpunkt dieser Anleitung mit aktueller Firmware. Ein künftiges
Firmware-Update **kann** Details ändern – meldet die Bridge dauerhaft
Verbindungsfehler nach einem Firmware-Update, lohnt ein Blick in die
aktuellen Quellen dieser Projekte.

## Headless-Slicing-Worker (Plattenanordnung → automatischer Druck)

Dritter, unabhängiger Dienst in diesem Ordner: `slicing_worker.py`
schliesst die Kette **Bedarf → Plattenanordnung → automatisch slicen →
Bambu-Warteschlange** ab. Im ERP-Workflow („Plan freigeben") werden
Artikel und Mengen automatisch auf dem virtuellen Druckbett angeordnet
(konturbasiertes Nesting anhand der tatsächlichen Bauteilform, nicht nur
des Begrenzungsrechtecks) – das Ergebnis ist je Platte eine
zusammengesetzte, noch ungeslicte Projekt-3MF. Geslict wird beim
Freigeben („Automatisch slicen und an den Drucker") oder später von der
Seite der Platte aus. Dieser Worker holt sie ab, slict sie mit einem
Kommandozeilen-Slicer (OrcaSlicer) anhand hinterlegter Profile und lädt
das Ergebnis zurück hoch; WordPress reiht die fertige Druckdatei danach
automatisch in die ganz normale Bambu-Warteschlange ein.

**Anordnung:** Der Worker übernimmt die Platzierung aus der
Plattenanordnung in WordPress (`--arrange 0`). OrcaSlicer selbst ordnet
nach der konvexen Hülle an – ineinandergeschobene T- oder L-Formen passen
dann nicht mehr, und das überzählige Teil fiele still weg. Vor jedem
Slicen prüft der Worker, dass sich keine Teile überschneiden und alle auf
dem Bett außerhalb der Sperrfläche liegen (Kalibrierlinie und Sperrecke
der X1/P1); sonst scheitert der Auftrag mit einer Meldung, welches Teil
das Problem ist.

**Wichtiger Vorbehalt:** Der Slicer-Aufruf ist gegen OrcaSlicer 2.4.2
abgeglichen (`--load-settings` für Drucker- und Prozessprofil,
`--load-filaments` für das Filamentprofil, `--arrange 0`, `--allow-newer-file`, siehe
Kommentar in `slicing_worker.py`) und lässt sich über
`SLICER_ARGS_TEMPLATE` in `.env.slicing` an eine andere Version
anpassen. Vor dem produktiven Einsatz trotzdem mit einer unkritischen
Testplatte von Hand kontrollieren (Ergebnis-3MF in Bambu Studio öffnen,
Druckdaten ansehen), bevor ein automatisch geslicter Auftrag ungeprüft
auf einen echten Drucker geht.

**Läuft nicht auf dem Bambu-Pi selbst** – OrcaSlicer braucht x86_64,
der Pi ist ARM. Ein eigener Server im selben Netz (oder irgendwo mit
Zugriff auf die WordPress-Seite) übernimmt diesen Dienst, per Docker
(empfohlen) oder manuell installiert.

### 1. OrcaSlicer installieren

**Per Docker (empfohlen):** übernimmt zugleich Python-Abhängigkeiten
und Dienst-Start (Schritte 3 und 5 unten entfallen damit) –

```bash
cd raspberry-pi
cp .env.slicing.example .env.slicing
nano .env.slicing   # mindestens WORDPRESS_URL, API_TOKEN (siehe Schritt 2) eintragen
docker compose -f docker-compose.slicing-worker.yml up -d --build
docker compose -f docker-compose.slicing-worker.yml logs -f
```

`slicing-worker.Dockerfile` lädt beim Bauen die OrcaSlicer-Linux-AppImage
von GitHub, entpackt sie (kein FUSE im Container nötig) und startet sie
beim Slicen unter einer virtuellen Anzeige (`xvfb-run`) – OrcaSlicer ist
im "CLI-Modus" technisch dieselbe Anwendung wie mit Fenster, nur ohne
sichtbare Oberfläche, und braucht trotzdem denselben grafischen Unterbau.
Die Version steht fest in `docker-compose.slicing-worker.yml` (v2.4.2).
Wechseln: `ORCASLICER_VERSION=v2.5.3` in eine `.env` neben der
Compose-Datei schreiben und neu bauen (Tag-Namen siehe
[Releases](https://github.com/OrcaSlicer/OrcaSlicer/releases)).

**Fernsteuerung aus dem ERP (ab Worker 2.0.0, Plugin 0.128.0):** Der
Worker schickt jede Minute ein Lebenszeichen und holt Einstellungen und
Befehle ab (ERP → Bambu-Lab-Drucker → Reiter *Slicing-Worker*). Neustart,
Protokoll holen und ein Update des Worker-Programms gehen von dort aus,
ohne Zugang zum Pi. Ein Update lädt nur `slicing_worker.py` aus dem
Plugin (nach Knopfdruck, mit Prüfsumme) und legt es im Volume unter
`/data/worker-code` ab. Neue Python-Pakete oder eine andere
OrcaSlicer-Version brauchen weiter einen Neubau des Images; ein Neubau
verwirft die geladene Fassung.

Mit Docker weiter bei Schritt 2 (Profile hochladen), Schritt 4
(`.env.slicing`) ist mit obigem `nano .env.slicing` schon erledigt.

**Ohne Docker:** auf dem Rechner, der slicen soll (ein eigener x86_64-
Rechner, siehe oben – nicht der Bambu-Pi), die
[OrcaSlicer](https://github.com/SoftFever/OrcaSlicer)-AppImage bzw. das
passende Paket für die eigene Plattform installieren. Den Pfad zum
Programm für Schritt 4 notieren.

### 2. Slicing-Profile exportieren und hochladen

In OrcaSlicer bzw. Bambu Studio für jedes verwendete Material × Drucker
das Drucker-, Filament- und Prozessprofil exportieren (Rechtsklick auf
das Profil → „Export"). Unter **Lindenweg16 → Betrieb →
Bambu-Lab-Drucker → Reiter „Slicing-Profile"** die drei Dateien je
Material/Druckermodell hochladen und dort auch das Worker-Token
erzeugen (**„Token neu erzeugen"**, wird nur einmalig angezeigt).

### 3. Python-Abhängigkeiten installieren (nur ohne Docker)

```bash
SRC="$(pwd)"
sudo mkdir -p /opt/slicing-worker
sudo chown $(whoami):$(whoami) /opt/slicing-worker
cp "$SRC"/slicing_worker.py "$SRC"/requirements-slicing.txt "$SRC"/.env.slicing.example /opt/slicing-worker/
cd /opt/slicing-worker
python3 -m venv venv
venv/bin/pip install -r requirements-slicing.txt
```

### 4. `.env.slicing` konfigurieren (nur ohne Docker)

Mit Docker schon in Schritt 1 erledigt.

```bash
cp .env.slicing.example .env.slicing
nano .env.slicing
```

Mindestens ausfüllen: `WORDPRESS_URL`, `API_TOKEN` (aus Schritt 2),
`SLICER_CLI` (Pfad aus Schritt 1, dort einkommentieren).

### 5. systemd-Service installieren (nur ohne Docker)

```bash
sed "s/User=pi/User=$(whoami)/" slicing-worker.service | sudo tee /etc/systemd/system/slicing-worker.service
sudo systemctl daemon-reload
sudo systemctl enable slicing-worker
sudo systemctl start slicing-worker
sudo systemctl status slicing-worker
journalctl -u slicing-worker -f
```

### 6. Test

Im Workflow eine kleine Testplatte freigeben und auf ihrer Seite
„Automatisch slicen und an den Drucker" tippen. Der Worker holt sie beim nächsten Kontakt
ab; im Log (Docker: `docker compose -f docker-compose.slicing-worker.yml
logs -f`, ohne Docker: `journalctl -u slicing-worker -f`) ist der
Slicer-Aufruf und sein Ergebnis zu sehen. Nach Erfolg erscheint die
Platte im Reiter „Aufträge" als neuer Bambu-Druckauftrag.

### Fehlersuche

Scheitert ein Slice-Lauf, zeigt die Seite der Platte im Workflow
**Slicen fehlgeschlagen**, und direkt darunter steht der Grund, den
der Worker gemeldet hat (OrcaSlicer-Fehlercode mit Erklärung, dazu der
Klartext des Slicers). Nach Behebung der Ursache genügt **„Erneut
slicen"** – die Platte muss nicht neu angeordnet werden. Steht eine
Platte lange auf „Wird geslict" mit dem Hinweis „wartet seit … auf den
Slicing-Worker", läuft der Worker nicht oder sein Token stimmt nicht
(Worker-Log prüfen).

Je fehlgeschlagenem Auftrag bleibt im Arbeitsverzeichnis des Workers
(Docker: Volume `/data`, sonst `DOWNLOAD_DIRECTORY`) ein Ordner
`job-<ID>` mit den Eingabedateien, `slicer.log` (Warnungen/Fehler von
OrcaSlicer), `result.json` (Fehlercode und Klartext-Grund) und
`slicer-output.txt` (vollständige Konsolenausgabe samt Aufruf) liegen –
standardmässig 7 Tage (`KEEP_FAILED_JOBS_DAYS`). Mit Docker:

```bash
docker compose -f docker-compose.slicing-worker.yml exec slicing-worker sh -c 'ls /data; cat /data/job-*/result.json'
```

Typische Ursachen:

| Meldung / Code | Ursache | Abhilfe |
| --- | --- | --- |
| `Invalid option --load` | alter Worker-Aufruf, OrcaSlicer kennt `--load` nicht | Worker aktualisieren (dieser Stand nutzt `--load-settings`/`--load-filaments`) |
| `-24` Unsupported 3MF version | Projektdatei stammt aus neuerer Bambu-Studio-Version als der OrcaSlicer im Worker | ist mit `--allow-newer-file` im Standardaufruf behoben; alternativ `--build-arg ORCASLICER_VERSION=…` auf eine neuere Version |
| `-5` Profil ungültig | eines der drei Profil-JSON lässt sich nicht laden. Der Klartext dahinter sagt, welches: „Preset was not found in the loaded bundle" hiess früher, dass ein Benutzerprofil mit `inherits` übergeben wurde (der CLI löst das für lose Dateien nicht auf, der Worker tut es seit diesem Stand selbst, siehe unten) | Profil in OrcaSlicer neu exportieren und unter „Slicing-Profile" ersetzen; bei „kennt die OrcaSlicer-Version im Worker nicht" den Worker mit `--build-arg ORCASLICER_VERSION=…` neuer bauen |
| „Slicing-Profile unbrauchbar: … erbt von …" | das Elternprofil (`inherits`) gibt es in der OrcaSlicer-Version des Workers nicht, oder Drucker-/Filament-/Prozessdatei sind vertauscht | siehe Meldung; Profile in der Reihenfolge Drucker, Filament, Prozess hochladen |
| `-50` Platte leer / Objekt nicht im Druckraum | Druckbettmass des Druckers in WordPress passt nicht zum Druckerprofil, oder Teile ragen über den Rand | Bettmass beim Drucker prüfen, Sicherheitsabstand erhöhen |
| `-18` ungültige Parameterwerte in der 3MF (z. B. `tree_support_wall_count: -1 not in range`) | die Projektdatei der Platte trägt Werte einer neueren Bambu-Studio-Version, die diese OrcaSlicer-Version nicht kennt; der Worker entfernt seit diesem Stand alle Projektwerte ohne Profilzuordnung vor dem Slicen | die Meldung nennt den Schlüssel; kommt er aus einem der drei Profile, dort korrigieren |
| `-2` ungültige Parameter | andere OrcaSlicer-Version mit anderen Flags | `orca-slicer --help` im Container ansehen, `SLICER_ARGS_TEMPLATE` anpassen |

### Wie der Worker die Profile aufbereitet

Ein aus OrcaSlicer exportiertes Benutzerprofil ist meist nur eine
Differenzdatei: `"from": "User"`, `"inherits": "Bambu PLA Matte @BBL X1C"`
und die paar geänderten Werte. Der OrcaSlicer-CLI löst so ein `inherits`
nur für Dateien in seinem eigenen Profilverzeichnis auf; eine lose
übergebene Datei lehnt er ab (`-5`, „Preset was not found in the loaded
bundle"). Der Worker löst die Vererbungskette deshalb selbst gegen die
Herstellerprofile der installierten OrcaSlicer-Version auf
(`ORCA_PROFILES_DIR`, im Docker-Image `/opt/orca-profiles`), schreibt je
Auftrag ein kleines eigenes Profilpaket (`job-<ID>/profiles/LW16.json`
samt `LW16/machine|filament|process/`) und übergibt diese Dateien an den
Slicer. Die Dateien bleiben bei einem Fehlschlag zur Diagnose liegen.

Vor dem Slicen bereinigt der Worker ausserdem `Metadata/project_settings.config`
der Platte: Alle Schlüssel, die weder in den drei Profilen noch zu den
projektbezogenen Angaben (Betttyp, Filamentfarben, Spülvolumen,
Wischturmposition) gehören, werden entfernt, damit OrcaSlicer dafür
seine eigenen Standardwerte nimmt. Die Projektdatei stammt aus der
Bambu-Studio-Datei des ersten Bauteils und enthält sonst Werte einer
womöglich neueren Version, die der Slicer als ungültig ablehnt (`-18`).
Die entfernten Schlüssel stehen im Worker-Log.

### Ohne Worker: Plattenanordnung + manuelles Slicen

Auch ohne diesen Dienst ist die Plattenanordnung nutzbar: Auf der Seite
einer freigegebenen Platte im Workflow lässt sich die zusammengesetzte,
ungeslicte Projekt-3MF herunterladen, von Hand in Bambu Studio slicen und
am Drucker starten. Der Workflow erkennt den Druck am Dateinamen und
schaltet die Platte weiter; gebucht wird bei der Ist-Meldung.
