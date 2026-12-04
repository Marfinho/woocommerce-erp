#!/usr/bin/env python3
"""
Haster/Lindenweg16 Bambu-Lab-Bridge für den Raspberry Pi.

Verbindet einen Bambu-Lab-3D-Drucker im LAN-Modus (kein Bambu-Cloud-Login
nötig) mit der Bambu-Warteschlange von WordPress/WooCommerce
(lw16-bambu/v1). Eine Bridge-Instanz bedient genau einen Drucker – wie
beim Etikettendrucker-Client bestimmt allein die Warteschlange auf der
WordPress-Seite, was gedruckt wird, nicht die Bridge.

Zwei Aufgaben laufen nebenläufig:

1. Ein MQTT-Client verbindet sich dauerhaft zum Drucker (Port 8883, TLS,
   Benutzer "bblp", Passwort = LAN-Zugangscode vom Display) und liest den
   laufenden Statusreport (Zustand, Fortschritt, Restzeit, Temperaturen).
   Dieser Status geht nur bei einer echten Änderung an POST /status,
   sonst höchstens alle STATUS_HEARTBEAT (120) Sekunden als Lebenszeichen.

2. Die Hauptschleife holt wartende Druckaufträge ab (GET /jobs in
   Abständen: 5 s, im Leerlauf bis 60 s – WordPress antwortet sofort,
   Long-Polling gibt es seit Plugin 0.111.0 nicht mehr), lädt die geslicte 3MF-Datei herunter,
   überträgt sie per FTPS auf den Drucker (Port 990, derselbe Benutzer/
   Zugangscode) und löst den Druck per MQTT-Kommando aus. Der weitere
   Fortschritt wird dann aus dem MQTT-Report des laufenden Jobs abgelesen.

Wichtig zum Netzwerk: Anders als beim Etikettendrucker-Client (reiner
Pull-Client zu WordPress) braucht diese Bridge zusätzlich eine
ausgehende Verbindung IM LOKALEN NETZ zum Drucker (MQTT + FTPS). Bridge
und Drucker müssen deshalb im selben Netzwerk stehen – ein Umzug des
Druckers in ein anderes Netz erfordert, die IP in der .env anzupassen
(oder eine feste IP/Reservierung im Router einzurichten).

Das LAN-Protokoll ist von Bambu Lab nicht offiziell dokumentiert; die
hier verwendeten Topics/Kommandos entsprechen dem öffentlich
bekannten und breit genutzten Reverse-Engineering (u. a. Home-Assistant-
und OctoPrint-Integrationen). Ein Firmware-Update kann Details ändern -
dann hilft ein Blick in deren aktuelle Quellen.

Aufruf:
    python3 bambu_bridge.py

Konfiguration ausschließlich über Umgebungsvariablen / .env (siehe
.env.bambu.example).
"""

from __future__ import annotations

import hashlib
import itertools
import json
import logging
import os
import socket
import ssl
import subprocess
import sys
import tempfile
import threading
import time
import zipfile
from ftplib import FTP, FTP_TLS, error_perm
from pathlib import Path
from typing import Optional

import requests

try:
    import paho.mqtt.client as mqtt
    _MQTT = mqtt
except ImportError:  # pragma: no cover - Laufzeitfehler, keine Testabdeckung nötig
    sys.exit(
        "Paket 'paho-mqtt' fehlt. Installieren mit: "
        "pip install -r requirements-bambu.txt"
    )

# ---------------------------------------------------------------------
# Konfiguration
# ---------------------------------------------------------------------


def _load_dotenv(path: Path) -> None:
    """Minimaler .env-Loader – keine externe Abhängigkeit nötig."""
    if not path.is_file():
        return
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, _, value = line.partition("=")
        key = key.strip()
        value = value.strip().strip('"').strip("'")
        os.environ.setdefault(key, value)


_load_dotenv(Path(__file__).resolve().parent / ".env.bambu")


def _env_bool(name: str, default: bool) -> bool:
    val = os.environ.get(name)
    if val is None:
        return default
    return val.strip().lower() in ("1", "true", "yes", "on")


class Config:
    """Alle Einstellungen an einer Stelle, mit sinnvollen Defaults."""

    WORDPRESS_URL = os.environ.get("WORDPRESS_URL", "").rstrip("/")
    API_TOKEN = os.environ.get("API_TOKEN", "")
    PRINTER_ID = os.environ.get("PRINTER_ID", "bambu_p1s_1")

    BAMBU_IP = os.environ.get("BAMBU_IP", "")
    BAMBU_ACCESS_CODE = os.environ.get("BAMBU_ACCESS_CODE", "")
    BAMBU_SERIAL = os.environ.get("BAMBU_SERIAL", "")

    # Wie oft der zuletzt gelesene MQTT-Status LOKAL auf Änderungen geprüft
    # wird (kein Aufruf bei WordPress, siehe STATUS_HEARTBEAT).
    STATUS_INTERVAL = int(os.environ.get("STATUS_INTERVAL", "10"))

    # Der Status wird alle STATUS_INTERVAL Sekunden nur LOKAL geprüft und
    # bloß bei einer Änderung (Zustand, Fortschritt, Fehler, AMS …) an
    # WordPress geschickt - sonst höchstens alle STATUS_HEARTBEAT Sekunden
    # als Lebenszeichen. Online hält den Drucker in WordPress auch die
    # Job-Abfrage (mindestens alle IDLE_POLL_MAX Sekunden); WordPress zählt
    # ihn erst nach 180 s ohne jeden Kontakt als offline.
    STATUS_HEARTBEAT = int(os.environ.get("STATUS_HEARTBEAT", "120"))

    # Leerlauf: Nach jeder leeren Antwort (204) wird die Pause bis zur
    # nächsten Job-Abfrage verdoppelt - von FALLBACK_POLL_INTERVAL bis
    # IDLE_POLL_MAX. Sobald ein Job kommt, geht es wieder schnell. Spart auf
    # kleinem Webspace den Großteil der Aufrufe (jeder startet WordPress).
    IDLE_POLL_MAX = int(os.environ.get("IDLE_POLL_MAX", "60"))

    # Schneller abfragen, solange ein Druck läuft oder ein Auftrag erwartet
    # wird (WordPress meldet wartende Aufträge, während die Platte noch
    # belegt ist, mit dem Kopf "X-LW16-Erwartet: 1"): Die Pause wächst dann
    # nur bis BUSY_POLL_MAX statt bis IDLE_POLL_MAX - der nächste Auftrag
    # geht kurz nach dem Abräumen der Platte los.
    BUSY_POLL_MAX = int(os.environ.get("BUSY_POLL_MAX", "15"))

    # --- Türklingel (Home Assistant / MQTT) -----------------------------
    # WordPress klingelt bei einem neuen Auftrag über einen Webhook von
    # Home Assistant, das die Klingel per MQTT (Mosquitto-Add-on) weitergibt.
    # Das Programm holt den Auftrag dann sofort und fragt sonst nur alle
    # DOORBELL_FALLBACK Sekunden selbst nach. Leerer Host = keine Klingel.
    DOORBELL_MQTT_HOST = os.environ.get("DOORBELL_MQTT_HOST", "").strip()
    DOORBELL_MQTT_PORT = int(os.environ.get("DOORBELL_MQTT_PORT", "1883"))
    DOORBELL_MQTT_USER = os.environ.get("DOORBELL_MQTT_USER", "")
    DOORBELL_MQTT_PASSWORD = os.environ.get("DOORBELL_MQTT_PASSWORD", "")
    DOORBELL_MQTT_TLS = _env_bool("DOORBELL_MQTT_TLS", False)
    DOORBELL_TOPIC = os.environ.get("DOORBELL_TOPIC", "lw16/klingel").strip().rstrip("/")
    DOORBELL_FALLBACK = int(os.environ.get("DOORBELL_FALLBACK", "300"))

    # Long-Polling ist abgeschafft (Plugin 0.111.0): WordPress antwortet auf
    # GET /jobs sofort und ignoriert "wait" - eine wartende Anfrage hielt
    # früher bis zu 30 s einen der knappen PHP-Prozesse fest.
    # LONG_POLL_ENABLED=true schickt nur noch wait=LONG_POLL_TIMEOUT mit (die
    # Systemprüfung meldet das als veralteten Client), SHORT_POLL_WAIT wird
    # sonst geschickt (Standard 0). Die Pause zwischen den Abfragen macht
    # die Bridge in jedem Fall selbst: ab FALLBACK_POLL_INTERVAL (5 s).
    LONG_POLL_ENABLED = _env_bool("LONG_POLL_ENABLED", False)
    LONG_POLL_TIMEOUT = int(os.environ.get("LONG_POLL_TIMEOUT", "25"))
    SHORT_POLL_WAIT = int(os.environ.get("SHORT_POLL_WAIT", "0"))
    FALLBACK_POLL_INTERVAL = int(os.environ.get("FALLBACK_POLL_INTERVAL", "5"))

    # Wie lange nach dem Startkommando auf einen laufenden Druckzustand
    # gewartet wird, bevor der Job als fehlgeschlagen gilt. Der Drucker
    # prüft die Datei, fährt hoch und nivelliert - das dauert.
    PRINT_START_TIMEOUT = int(os.environ.get("PRINT_START_TIMEOUT", "300"))

    # Wie lange auf die Antwort des Druckers auf das Startkommando gewartet
    # wird. Kommt keine (ältere Firmware antwortet nicht immer), gilt wie
    # bisher allein der Druckzustand - nur eine ausdrückliche Ablehnung
    # lässt den Auftrag sofort scheitern.
    START_ACK_TIMEOUT = int(os.environ.get("START_ACK_TIMEOUT", "30"))

    # Ein MQTT-Bericht, der älter ist, gilt nicht mehr als aktueller
    # Druckerzustand. Vor dem Annehmen eines Auftrags fordert die Bridge
    # deshalb einen frischen Bericht an und wartet höchstens FRESH_REPORT_
    # TIMEOUT Sekunden darauf.
    STALE_REPORT_SECONDS = int(os.environ.get("STALE_REPORT_SECONDS", "120"))
    FRESH_REPORT_TIMEOUT = int(os.environ.get("FRESH_REPORT_TIMEOUT", "15"))

    # Fortschritt wird bei jeder Prozent-Änderung gemeldet, sonst aber
    # spätestens alle so vielen Sekunden - das hält das Lease auf dem Server
    # am Leben, auch wenn der Druck lange pausiert (Filament leer).
    PROGRESS_HEARTBEAT_SECONDS = int(os.environ.get("PROGRESS_HEARTBEAT_SECONDS", "300"))

    # Meldet der Drucker nach Druckbeginn so lange "IDLE", ohne dass ein
    # FINISH/FAILED kam (Strom weg, Neustart), wird der Auftrag "unklar".
    IDLE_GRACE_SECONDS = int(os.environ.get("IDLE_GRACE_SECONDS", "120"))

    # Höchstgröße einer heruntergeladenen 3MF - dieselbe Grenze, die der
    # Server beim Einreihen setzt (BambuService::MAX_FILE_BYTES).
    MAX_DOWNLOAD_BYTES = int(os.environ.get("MAX_DOWNLOAD_MB", "200")) * 1024 * 1024

    REQUEST_TIMEOUT = int(os.environ.get("REQUEST_TIMEOUT", "35"))
    MAX_RETRY_DELAY = int(os.environ.get("MAX_RETRY_DELAY", "30"))

    # Ein einzelner kurzer Netzwerk-Aussetzer (schwaches WLAN-Signal, ein
    # kurzer Hakler am Router) soll nicht sofort den ganzen Druckauftrag
    # scheitern lassen - der FTPS-Upload zum Drucker ist der Schritt, der
    # am ehesten mitten in der Übertragung durch so einen Aussetzer
    # abbricht (im Gegensatz zu den kurzen Steuerbefehlen davor). Deshalb
    # hier ein paar automatische Versuche mit kurzer Pause, bevor der Job
    # endgültig als fehlgeschlagen gemeldet wird.
    FTPS_UPLOAD_RETRIES = int(os.environ.get("FTPS_UPLOAD_RETRIES", "3"))
    FTPS_UPLOAD_RETRY_DELAY = int(os.environ.get("FTPS_UPLOAD_RETRY_DELAY", "5"))

    # Bei Bedarf den kompletten FTP-Befehlsdialog mitschreiben (siehe
    # upload_via_ftps) - zur Fehlersuche bei Uploads, die mitten in der
    # Übertragung abbrechen.
    FTPS_DEBUG = _env_bool("FTPS_DEBUG", False)

    DOWNLOAD_DIRECTORY = Path(os.environ.get("DOWNLOAD_DIRECTORY", "/var/lib/bambu-bridge"))
    LOG_LEVEL = os.environ.get("LOG_LEVEL", "INFO").upper()

    API_NAMESPACE = "lw16-bambu/v1"
    MQTT_PORT = 8883
    FTPS_PORT = 990
    # RTSPS (X1-Serie). P1/A1 nutzen ein anderes, hier nicht implementiertes
    # Protokoll (proprietäres JPEG-Framing auf Port 6000) - siehe Kommentar
    # bei capture_snapshot().
    CAMERA_PORT = int(os.environ.get("CAMERA_PORT", "322"))

    # Regelmäßiges Kamera-Standbild statt Dauerstream (siehe capture_
    # snapshot()/camera_loop()) - einfacher und robuster als ein
    # durchgehender Video-Relay-Dienst, für die Admin-Übersicht reicht das.
    CAMERA_ENABLED = _env_bool("CAMERA_ENABLED", True)

    # Fingerabdruck (SHA-256, hex) des Druckerzertifikats, optional mehrere
    # durch Komma getrennt. Leer: Die Bridge merkt sich das Zertifikat je
    # Dienst beim ersten Kontakt (Trust on first use, siehe CertPinStore).
    BAMBU_CERT_FINGERPRINT = os.environ.get("BAMBU_CERT_FINGERPRINT", "")
    CAMERA_SNAPSHOT_INTERVAL = int(os.environ.get("CAMERA_SNAPSHOT_INTERVAL", "10"))

    # Standbilder nur schicken, solange in WordPress jemand das Live-Bild
    # ansieht (Feld "camera" in der Antwort auf /status und /snapshot).
    # Ältere WordPress-Versionen ohne dieses Feld bekommen weiter Bilder.
    CAMERA_ONLY_WHEN_WATCHED = _env_bool("CAMERA_ONLY_WHEN_WATCHED", True)

    @classmethod
    def validate(cls) -> None:
        missing = [
            name
            for name, val in (
                ("WORDPRESS_URL", cls.WORDPRESS_URL),
                ("API_TOKEN", cls.API_TOKEN),
                ("PRINTER_ID", cls.PRINTER_ID),
                ("BAMBU_IP", cls.BAMBU_IP),
                ("BAMBU_ACCESS_CODE", cls.BAMBU_ACCESS_CODE),
                ("BAMBU_SERIAL", cls.BAMBU_SERIAL),
            )
            if not val
        ]
        if missing:
            sys.exit(
                "Fehlende Konfiguration: %s. Bitte .env.bambu prüfen "
                "(siehe .env.bambu.example)." % ", ".join(missing)
            )

        if not cls.WORDPRESS_URL.lower().startswith("https://"):
            # Das Bearer-Token geht bei jeder Anfrage mit. Über http wäre es
            # für jeden im selben Netz mitlesbar - und mit ihm ließen sich
            # Druckaufträge abgreifen und Statusmeldungen fälschen.
            log.warning(
                "WORDPRESS_URL ist keine https-Adresse - das API-Token ginge "
                "im Klartext über das Netz. Nur für lokale Tests vertretbar."
            )


logging.basicConfig(
    level=getattr(logging, Config.LOG_LEVEL, logging.INFO),
    format="%(asctime)s %(levelname)-8s %(message)s",
)
log = logging.getLogger("bambu-bridge")


def redact(text: str) -> str:
    """Token und Zugangscode nie im Klartext loggen."""
    for secret in (Config.API_TOKEN, Config.BAMBU_ACCESS_CODE):
        if secret:
            text = text.replace(secret, "***redacted***")
    return text


def _safe_int(wert) -> Optional[int]:
    """Bambu liefert AMS-Werte je nach Firmware mal als Zahl, mal als
    Zahl-in-String - robust in beide Richtungen parsen statt bei jeder
    Variante einzeln zu prüfen."""
    try:
        return int(wert)
    except (TypeError, ValueError):
        return None


# Modell nach den ersten drei Zeichen der Seriennummer - so in den
# bekannten Bambu-Integrationen hinterlegt. Unbekannte Präfixe ergeben
# einfach kein Modell; dann gilt der in WordPress eingetragene Wert.
SERIEN_PRAEFIX_MODELL = {
    "00M": "X1C",
    "03W": "X1E",
    "01S": "P1P",
    "01P": "P1S",
    "030": "A1 mini",
    "039": "A1",
}


def model_from_serial(serial: str) -> str:
    """Druckermodell aus der Seriennummer ableiten (leer, wenn unbekannt)."""
    return SERIEN_PRAEFIX_MODELL.get(str(serial or "").strip().upper()[:3], "")


def _safe_float(wert) -> Optional[float]:
    try:
        return float(wert)
    except (TypeError, ValueError):
        return None


# ---------------------------------------------------------------------
# Geteilter Live-Status (vom MQTT-Thread geschrieben, von der
# Hauptschleife gelesen) - ein einfaches Lock genügt, da nur kurze
# Zuweisungen geschützt werden, keine Wartezeit.
# ---------------------------------------------------------------------


# Zustände, die der Drucker meldet, während ein Druck läuft. PREPARE
# deckt das Vorbereiten ab (Datei prüfen, aufheizen, nivellieren), PAUSE
# einen unterbrochenen, aber nicht beendeten Druck. Nur wenn einer dieser
# Zustände nach dem Startkommando gesehen wurde, ist ein anschließendes
# FINISH auch wirklich das Ende DIESES Jobs (siehe warte_auf_druckstart).
DRUCKT_ZUSTAENDE = ("PREPARE", "RUNNING", "PAUSE", "SLICING")

# print_error-Code, den die Firmware beim Abbrechen am Display meldet
# (0x0300400C, "Druckauftrag abgebrochen") - so in den bekannten Bambu-
# Integrationen hinterlegt; am X1C zu bestätigen. Ein anderer Code führt
# einfach zur allgemeinen FAILED-Meldung, also kein Risiko.
ABGEBROCHEN_FEHLERCODES = (50348044,)

# Endmeldungen, die die Bridge bei Verbindungsproblemen puffert und
# wiederholt (siehe Outbox).
ENDMELDUNGEN = ("complete", "failed", "unclear")

# Nur zum einmaligen Loggen, ob/wie der AMS-Report erkannt wird (siehe
# _on_mqtt_message) - kein State, der irgendwo sonst gebraucht wird.
_AMS_LOG_STATE = {"erkannt": False, "unerwartetes_format": False}


class PrinterState:
    """Letzter aus dem MQTT-Report gelesener Druckerzustand."""

    def __init__(self) -> None:
        self._lock = threading.Lock()
        self.connected = False
        self.gcode_state = ""  # z. B. IDLE, RUNNING, PAUSE, FINISH, FAILED
        self.progress_percent: Optional[int] = None
        self.remaining_minutes: Optional[int] = None
        self.nozzle_temp: Optional[float] = None
        self.bed_temp: Optional[float] = None
        self.printer_model = model_from_serial(Config.BAMBU_SERIAL)
        self.last_error = ""
        # Name der Datei, die der Drucker gerade geladen hat/druckt
        # (subtask_name bzw. gcode_file) - damit ordnet das ERP den Druck
        # der richtigen Platte zu. Bambu sendet Teilreports; der Wert bleibt
        # daher bis zum nächsten Dateinamen stehen.
        self.current_file = ""
        # AMS-Belegung (Material/Farbe/Restmenge je Fach) - siehe
        # _on_mqtt_message(). None solange noch kein AMS-Report kam (z. B.
        # Drucker ohne AMS), dann bleibt es auch dauerhaft None.
        self.ams: Optional[list] = None
        # Zeitpunkt (time.monotonic) des letzten MQTT-Berichts - ohne ihn
        # ließe sich ein veralteter Zustand nicht von einem aktuellen
        # unterscheiden (z. B. nach einem Verbindungsabbruch).
        self.last_report_at: Optional[float] = None
        self.print_error_code: Optional[int] = None
        # Antworten des Druckers auf eigene Kommandos: sequence_id ->
        # (Ergebnis in Großbuchstaben, Grund).
        self.command_results: dict = {}

    def update(self, **kwargs) -> None:
        with self._lock:
            for key, value in kwargs.items():
                setattr(self, key, value)

    def snapshot(self) -> dict:
        with self._lock:
            return {
                "connected": self.connected,
                "gcode_state": self.gcode_state,
                "progress_percent": self.progress_percent,
                "remaining_minutes": self.remaining_minutes,
                "nozzle_temp": self.nozzle_temp,
                "bed_temp": self.bed_temp,
                "printer_model": self.printer_model,
                "last_error": self.last_error,
                "current_file": self.current_file,
                "ams": self.ams,
                "print_error_code": self.print_error_code,
                "report_age": None if self.last_report_at is None else time.monotonic() - self.last_report_at,
            }

    def record_command_result(self, sequence_id: str, result: str, reason: str) -> None:
        with self._lock:
            self.command_results[sequence_id] = (result, reason)
            # Nicht endlos wachsen lassen - es zählt nur das letzte Kommando.
            if len(self.command_results) > 20:
                for key in list(self.command_results)[:-20]:
                    del self.command_results[key]

    def last_report_time(self) -> Optional[float]:
        with self._lock:
            return self.last_report_at

    def command_result(self, sequence_id: str) -> Optional[tuple]:
        with self._lock:
            return self.command_results.get(sequence_id)


def is_fresh(snap: dict, max_age: Optional[float] = None) -> bool:
    """Beschreibt dieser Schnappschuss den aktuellen Druckerzustand?
    Nur mit MQTT-Verbindung und einem Bericht jünger als max_age."""
    max_age = Config.STALE_REPORT_SECONDS if max_age is None else max_age
    age = snap.get("report_age")
    return bool(snap.get("connected")) and age is not None and age <= max_age


STATE = PrinterState()


# ---------------------------------------------------------------------
# MQTT (Live-Status + Druckbefehl)
# ---------------------------------------------------------------------


def _on_mqtt_connect(client, userdata, flags, rc, properties=None):  # noqa: ANN001 - paho-Signatur
    if rc == 0:
        log.info("MQTT verbunden mit %s.", Config.BAMBU_IP)
        STATE.update(connected=True)
        client.subscribe(f"device/{Config.BAMBU_SERIAL}/report")
        # Ein "pushall" fordert den Drucker auf, den vollständigen Status
        # einmal komplett zu senden, statt auf die nächste Änderung zu
        # warten - sonst zeigt die Bridge nach einem (Neu-)Verbinden bis
        # zur nächsten Änderung "unbekannt".
        client.publish(
            f"device/{Config.BAMBU_SERIAL}/request",
            json.dumps({"pushing": {"sequence_id": "0", "command": "pushall"}}),
        )
    else:
        log.error("MQTT-Verbindung fehlgeschlagen (rc=%s) - Zugangscode/IP prüfen.", rc)
        STATE.update(connected=False)


def _on_mqtt_disconnect(client, userdata, rc, properties=None):  # noqa: ANN001 - paho-Signatur
    log.warning("MQTT-Verbindung getrennt (rc=%s).", rc)
    STATE.update(connected=False)


def _on_mqtt_message(client, userdata, msg):  # noqa: ANN001 - paho-Signatur
    try:
        payload = json.loads(msg.payload.decode("utf-8"))
    except (ValueError, UnicodeDecodeError):
        return

    printer = payload.get("print")
    if not isinstance(printer, dict):
        return

    updates: dict = {"last_report_at": time.monotonic()}

    # Antwort auf ein eigenes Kommando (z. B. project_file): Die Firmware
    # schickt dieselbe sequence_id mit einem "result" zurück.
    if printer.get("command") == "project_file" and "result" in printer:
        STATE.record_command_result(
            str(printer.get("sequence_id", "")),
            str(printer.get("result") or "").strip().upper(),
            str(printer.get("reason") or "").strip(),
        )

    if "gcode_state" in printer:
        updates["gcode_state"] = str(printer["gcode_state"]).upper()
    if "mc_percent" in printer:
        try:
            updates["progress_percent"] = int(printer["mc_percent"])
        except (TypeError, ValueError):
            pass
    if "mc_remaining_time" in printer:
        try:
            updates["remaining_minutes"] = int(printer["mc_remaining_time"])
        except (TypeError, ValueError):
            pass
    if "nozzle_temper" in printer:
        try:
            updates["nozzle_temp"] = float(printer["nozzle_temper"])
        except (TypeError, ValueError):
            pass
    if "bed_temper" in printer:
        try:
            updates["bed_temp"] = float(printer["bed_temper"])
        except (TypeError, ValueError):
            pass

    # Dateiname des laufenden/geladenen Jobs. subtask_name ist der
    # Projektname (ohne Endung), gcode_file der Pfad der Druckdatei.
    datei = str(printer.get("subtask_name") or "").strip()
    if not datei:
        datei = os.path.basename(str(printer.get("gcode_file") or "").replace("\\", "/")).strip()
    if datei:
        updates["current_file"] = datei[:255]

    # print_error ist bei Bambu ein numerischer Fehlercode, 0 = kein Fehler.
    fehler_code = printer.get("print_error")
    if "print_error" in printer:
        updates["print_error_code"] = _safe_int(fehler_code)
    if fehler_code:
        updates["last_error"] = f"Fehlercode {fehler_code}"
    elif "gcode_state" in printer and str(printer["gcode_state"]).upper() not in ("FAILED",):
        updates["last_error"] = ""

    # AMS-Belegung (Material/Farbe/Restmenge je Fach) - eigenes, schlankes
    # Format statt der rohen Bambu-Struktur durchzureichen, damit WordPress
    # nicht an Firmware-Eigenheiten (mal String, mal Zahl) hängenbleibt.
    ams_report = printer.get("ams")
    if isinstance(ams_report, dict) and not isinstance(ams_report.get("ams"), list) and not _AMS_LOG_STATE["unerwartetes_format"]:
        # Der Drucker sendet einen "ams"-Schlüssel, aber nicht in der
        # erwarteten Form - einmalig mit Inhalt loggen, damit sich ein
        # abweichendes Firmware-Format überhaupt diagnostizieren lässt.
        log.warning("AMS-Report in unerwartetem Format erhalten: %s", json.dumps(ams_report)[:300])
        _AMS_LOG_STATE["unerwartetes_format"] = True

    if isinstance(ams_report, dict) and isinstance(ams_report.get("ams"), list):
        einheiten = []
        for einheit in ams_report["ams"]:
            if not isinstance(einheit, dict):
                continue
            faecher = []
            for fach in einheit.get("tray", []) or []:
                if not isinstance(fach, dict):
                    continue
                faecher.append(
                    {
                        "id": _safe_int(fach.get("id")),
                        "type": str(fach.get("tray_type") or "").strip(),
                        "color": str(fach.get("tray_color") or "").strip(),
                        "remain": _safe_int(fach.get("remain")),
                        # Bambus eigene Filament-ID (z. B. "GFA01") -
                        # dieselbe ID, die auch in Metadata/project_settings.
                        # config der Druckdatei als "filament_ids" steht. Sie
                        # bezeichnet die Sorte, nicht die Farbe; die
                        # Fach-Erkennung vergleicht deshalb beides (siehe
                        # choose_ams_tray()).
                        "tray_info_idx": str(fach.get("tray_info_idx") or "").strip(),
                    }
                )
            einheiten.append(
                {
                    "id": _safe_int(einheit.get("id")),
                    "humidity": _safe_float(einheit.get("humidity")),
                    "temp": _safe_float(einheit.get("temp")),
                    "trays": faecher,
                }
            )
        if einheiten:
            updates["ams"] = einheiten
            if not _AMS_LOG_STATE["erkannt"]:
                log.info("AMS erkannt: %d Einheit(en).", len(einheiten))
                _AMS_LOG_STATE["erkannt"] = True
    elif ams_report is None and not _AMS_LOG_STATE["erkannt"] and not _AMS_LOG_STATE["unerwartetes_format"]:
        # Ganz ohne "ams"-Schlüssel im Report meldet der Drucker vermutlich
        # kein AMS (oder noch keinen vollständigen Report gesendet) - auch
        # das einmalig sichtbar machen, statt stillschweigend nichts zu tun.
        log.debug("Report enthält (noch) keinen AMS-Abschnitt.")

    if updates:
        STATE.update(**updates)


def start_mqtt_client() -> "mqtt.Client":
    """MQTT-Client aufbauen und im Hintergrund verbunden halten.

    Das Zertifikat des Druckers wird festgeschrieben (siehe CertPinStore) -
    der Zugangscode geht erst raus, wenn der Drucker sich mit dem bekannten
    Zertifikat ausgewiesen hat.
    """
    client = mqtt.Client(client_id=f"lw16-bambu-bridge-{Config.PRINTER_ID}", protocol=mqtt.MQTTv311)
    client.username_pw_set("bblp", Config.BAMBU_ACCESS_CODE)

    client.tls_set_context(_printer_ssl_context("mqtt"))

    client.on_connect = _on_mqtt_connect
    client.on_disconnect = _on_mqtt_disconnect
    client.on_message = _on_mqtt_message

    client.reconnect_delay_set(min_delay=1, max_delay=Config.MAX_RETRY_DELAY)
    client.connect_async(Config.BAMBU_IP, Config.MQTT_PORT, keepalive=30)
    client.loop_start()

    return client


def normalize_rgb(wert) -> str:
    """Farbe auf sechs Hex-Ziffern (RRGGBB, Großbuchstaben) bringen.

    Der MQTT-Report liefert "RRGGBBAA" (z. B. "000000FF"), die Druckdatei
    "#RRGGBB" oder "#RRGGBBAA" - verglichen wird nur der Farbanteil.
    """
    text = "".join(ch for ch in str(wert or "") if ch in "0123456789abcdefABCDEF")
    return text[:6].upper() if len(text) >= 6 else ""


def read_target_filament(local_path: Path) -> tuple[Optional[str], str]:
    """Bambu-Filament-ID (z. B. "GFA01") und Farbe des ersten Filaments,
    wie der Slicing-Worker sie in Metadata/project_settings.config
    hinterlegt hat ("filament_ids", "filament_colour").

    Grundlage für die automatische AMS-Fach-Erkennung in choose_ams_tray().
    (None, "") bei einer nicht lesbaren Datei oder ohne diese Felder (z. B.
    eine fremde Druckdatei ohne unser Profil-Handling)."""
    try:
        with zipfile.ZipFile(local_path) as zf:
            config = json.loads(zf.read("Metadata/project_settings.config").decode("utf-8", errors="replace"))
    except (OSError, KeyError, ValueError, zipfile.BadZipFile):
        return None, ""

    if not isinstance(config, dict):
        return None, ""

    ids = config.get("filament_ids")
    filament_id = ids[0].strip() if isinstance(ids, list) and ids and isinstance(ids[0], str) and ids[0].strip() else None

    farben = config.get("filament_colour")
    farbe = normalize_rgb(farben[0]) if isinstance(farben, list) and farben else ""

    return filament_id, farbe


def choose_ams_tray(ams_snapshot: Optional[list], filament_id: str, farbe: str = "") -> tuple[Optional[int], str]:
    """Physisches AMS-Fach (globale Nummer: Einheit * 4 + Fach-Index,
    dieselbe Zählweise wie ams_mapping) für das Filament der Druckdatei
    wählen - der automatische Ersatz für das, was Bambu Studio beim
    manuellen Drucken per RFID-Erkennung macht.

    Die Filament-ID (tray_info_idx) bezeichnet nur die Sorte, z. B. "Bambu
    PLA Matte" - sie ist für alle Farben dieser Sorte gleich. Deshalb wird
    zusätzlich die Farbe verglichen; ohne Farbe in der Datei ist die Wahl
    nur eindeutig, wenn alle passenden Fächer dieselbe Farbe tragen. Leere
    Fächer (Restmenge 0) scheiden aus; unter mehreren gleichwertigen gewinnt
    das vollste.

    Rückgabe (Fach, ""), oder (None, Begründung), wenn kein Fach passt oder
    die Wahl nicht eindeutig ist - der Aufrufer lässt den Auftrag dann mit
    dieser Begründung scheitern, statt mit dem falschen Filament zu drucken.
    """
    kandidaten = []
    for einheit in ams_snapshot or []:
        einheit_id = einheit.get("id")
        if einheit_id is None:
            continue
        for fach in einheit.get("trays", []) or []:
            if fach.get("id") is None or fach.get("tray_info_idx") != filament_id:
                continue
            if fach.get("remain") == 0:
                continue
            kandidaten.append((einheit_id * 4 + fach["id"], normalize_rgb(fach.get("color")), fach.get("remain")))

    beschreibung = filament_id + (f" in Farbe #{farbe}" if farbe else "")

    if farbe:
        kandidaten = [k for k in kandidaten if k[1] == farbe]
    elif len({k[1] for k in kandidaten}) > 1:
        return None, (
            f"Filament {filament_id} liegt in mehreren Farben im AMS, und die Druckdatei nennt keine Farbe - "
            "bitte beim Einreihen das AMS-Fach wählen."
        )

    if not kandidaten:
        return None, (
            f"Filament {beschreibung} liegt in keinem AMS-Fach (oder das Fach ist leer). "
            "Bitte einlegen oder beim Einreihen ein Fach wählen."
        )

    def fuellstand(kandidat) -> int:
        rest = kandidat[2]
        return rest if isinstance(rest, int) and rest >= 0 else -1

    return max(kandidaten, key=fuellstand)[0], ""


def decide_ams_tray(job: dict, ams_snapshot: Optional[list], local_path: Path) -> tuple[Optional[int], str]:
    """AMS-Fach für den Start eines Auftrags festlegen.

    - Ein beim Einreihen in WordPress gewähltes Fach gilt immer.
    - Sonst automatisch über die Filament-ID der Druckdatei (choose_ams_tray()).
    - Ohne Filament-ID in der Datei oder ohne AMS am Drucker startet der
      Druck wie bisher mit dem eingelegten/externen Filament (None, "").

    Rückgabe (Fach oder None, Fehlermeldung). Eine Fehlermeldung heißt:
    nicht starten.
    """
    manuell = job.get("ams_tray_id")
    if manuell is not None:
        return _safe_int(manuell), ""

    filament_id, farbe = read_target_filament(local_path)
    if not filament_id or ams_snapshot is None:
        return None, ""

    return choose_ams_tray(ams_snapshot, filament_id, farbe)


_SEQUENZ = itertools.count(int(time.time()) % 1_000_000 * 100)


def next_sequence_id() -> str:
    """Eigene, fortlaufende sequence_id je Kommando - nur so lässt sich die
    Antwort des Druckers genau diesem Kommando zuordnen."""
    return str(next(_SEQUENZ))


def request_pushall(client: "mqtt.Client") -> None:
    """Den Drucker um einen vollständigen Statusbericht bitten."""
    client.publish(
        f"device/{Config.BAMBU_SERIAL}/request",
        json.dumps({"pushing": {"sequence_id": next_sequence_id(), "command": "pushall"}}),
    )


def send_print_command(client: "mqtt.Client", remote_filename: str, ams_tray_id: Optional[int] = None, sequence_id: str = "0") -> None:
    """Druck der zuvor per FTPS hochgeladenen Datei anstoßen.

    "project_file" ist das von Bambu Studio selbst verwendete Kommando,
    um eine bereits auf dem Drucker liegende (S)3MF-Druckdatei zu
    starten.

    ams_tray_id ist entweder das beim Einreihen in WordPress manuell
    gewählte AMS-Fach, oder das automatisch anhand der Filament-ID der Druckdatei erkannte Fach (siehe
    decide_ams_tray()) -
    "globale" Fach-Nummer: AMS-Einheit * 4 + Fach-Index, dieselbe
    Zählweise, die ams_mapping selbst erwartet. Bleibt es None (weder
    manuell gewählt noch automatisch erkannt), startet der Druck wie
    bisher mit dem gerade eingelegten/externen Filament (use_ams=false) -
    ein automatischer AMS-Wechsel ohne Sichtprüfung vor Ort wäre riskant,
    falls die Zuordnung nicht sicher feststeht.

    ams_mapping bildet die Filament-IDs IM G-CODE auf physische AMS-
    Fächer ab. Diese Anbindung erzeugt nur Ein-Material-Druckdateien
    (siehe SlicingService::enqueue_plate() auf der PHP-Seite - "echtes
    Mehrmaterial-Slicing mit AMS-Zuordnung leistet dieser Worker nicht"),
    deshalb genügt ein einzelner Eintrag: Filament-ID 0 im G-Code zeigt
    auf das gewählte physische Fach.
    """
    command = {
        "print": {
            "sequence_id": sequence_id,
            "command": "project_file",
            "param": "Metadata/plate_1.gcode",
            "project_id": "0",
            "profile_id": "0",
            "task_id": "0",
            "subtask_id": "0",
            "subtask_name": remote_filename,
            "url": f"file:///sdcard/{remote_filename}",
            "bed_type": "auto",
            "timelapse": False,
            "bed_leveling": True,
            "flow_cali": False,
            "vibration_cali": False,
            "layer_inspect": False,
            "use_ams": ams_tray_id is not None,
        }
    }

    if ams_tray_id is not None:
        command["print"]["ams_mapping"] = [ams_tray_id]

    client.publish(f"device/{Config.BAMBU_SERIAL}/request", json.dumps(command))


# ---------------------------------------------------------------------
# FTPS-Upload der 3MF-Datei an den Drucker
# ---------------------------------------------------------------------


class ImplicitFTP_TLS(FTP_TLS):
    """FTPS im *impliziten* Modus (TLS ab dem ersten Byte, Port 990).

    Python's ftplib kann von Haus aus nur *explizites* FTPS: connect()
    öffnet einen Klartext-Socket und liest die Begrüßungszeile, erst
    danach schaltet AUTH TLS auf Verschlüsselung um. Der Bambu-Drucker
    erwartet auf Port 990 aber sofort einen TLS-Handshake - gegen ihn
    bliebe ein Klartext-connect() bis zum Timeout hängen, und der Upload
    schlüge grundsätzlich fehl.

    Deshalb wird der Socket hier bereits beim Setzen umhüllt. Genau dieses
    Vorgehen nutzen auch die bekannten Bambu-Integrationen; FTP_TLS.login()
    erkennt einen bereits verschlüsselten Socket und lässt AUTH dann
    korrekterweise weg.
    """

    def __init__(self, *args, **kwargs) -> None:
        self._sock = None
        super().__init__(*args, **kwargs)

    @property
    def sock(self):
        """Der (bereits verschlüsselte) Steuerkanal."""
        return self._sock

    @sock.setter
    def sock(self, value) -> None:
        if value is not None and not isinstance(value, ssl.SSLSocket):
            value = self.context.wrap_socket(value, server_hostname=None)
        self._sock = value

    def ntransfercmd(self, cmd, rest=None):
        """Wie FTP_TLS.ntransfercmd, aber mit erzwungener Session-
        Wiederverwendung für den Datenkanal.

        Bambu-Drucker setzen intern vsftpd mit require_ssl_reuse (Schutz
        gegen FTP-Session-Hijacking) ein: der Datenkanal muss exakt die
        TLS-Sitzung des Kontrollkanals wiederverwenden, sonst lehnt der
        Drucker mit "522 SSL connection failed: session reuse required"
        ab. ftplib.FTP_TLS macht das eigentlich selbst (session=self.sock.
        session beim Wrap des Datenkanals) - in der auf dem Pi verwendeten
        Python-Version griff das aber nicht zuverlässig, die Standard-
        Methode lieferte denselben 522-Fehler. Deshalb hier bewusst
        dieselbe Wiederverwendung erzwungen, statt sich auf die geerbte
        Implementierung zu verlassen.
        """
        conn, size = FTP.ntransfercmd(self, cmd, rest)
        conn = self.context.wrap_socket(conn, server_hostname=self.host, session=self.sock.session)
        return conn, size

    def storbinary(self, cmd, fp, blocksize=8192, callback=None, rest=None):
        """Wie FTP_TLS.storbinary, aber ohne harten Fehler bei unsauberem
        TLS-Abschluss des Datenkanals.

        Eingebettete FTPS-Server schließen die Datenverbindung nach der
        Übertragung häufig einfach zu, ohne das vorgeschriebene
        close_notify zu senden. ftplib's unwrap() läuft dann in einen
        SSLError ("UNEXPECTED_EOF_WHILE_READING"), obwohl die Datei
        vollständig angekommen ist - die Bridge meldete den Job dann als
        fehlgeschlagen, während die Druckdatei in Wirklichkeit fertig auf
        dem Drucker liegt. Maßgeblich ist deshalb allein die abschließende
        Antwort des Servers auf dem Steuerkanal (voidresp: 226).
        """
        self.voidcmd("TYPE I")
        with self.transfercmd(cmd, rest) as conn:
            while True:
                buf = fp.read(blocksize)
                if not buf:
                    break
                conn.sendall(buf)
                if callback:
                    callback(buf)

            if isinstance(conn, ssl.SSLSocket):
                try:
                    conn.unwrap()
                except (ssl.SSLError, OSError):
                    pass

        return self.voidresp()


class CertPinStore:
    """Festgeschriebene Zertifikate des Druckers ("Trust on first use").

    Der Drucker weist sich im LAN mit einem Zertifikat aus, das sich gegen
    keine öffentliche CA prüfen lässt. Bisher lief deshalb jede Verbindung
    ohne Prüfung (CERT_NONE) - ein Gerät im selben Netz, das sich als
    Drucker ausgibt, hätte den Zugangscode abgreifen können. Jetzt merkt
    sich die Bridge beim ersten Kontakt den SHA-256-Fingerabdruck je Dienst
    (mqtt, ftps, rtsps) und verweigert danach jedes andere Zertifikat -
    noch bevor der Zugangscode gesendet wird.

    Ist BAMBU_CERT_FINGERPRINT gesetzt, gilt nur dieser Wert (bzw. diese
    Werte). Nach einem Druckertausch die Datei printer-cert.json löschen.
    """

    def __init__(self, path: Path, configured: str = "") -> None:
        self.path = path
        self.configured = {self.normalize(fp) for fp in configured.split(",") if self.normalize(fp)}
        self._lock = threading.Lock()
        self.last_mismatch = ""

    @staticmethod
    def normalize(fingerprint: str) -> str:
        return "".join(ch for ch in str(fingerprint or "").lower() if ch in "0123456789abcdef")

    @staticmethod
    def fingerprint(der: bytes) -> str:
        return hashlib.sha256(der).hexdigest()

    def verify(self, service: str, der: Optional[bytes]) -> None:
        """ssl.SSLError, wenn das Zertifikat nicht das bekannte ist."""
        if not der:
            raise ssl.SSLError(f"Drucker ({service}) hat kein Zertifikat vorgelegt.")

        fp = self.fingerprint(der)

        with self._lock:
            if self.configured:
                bekannt = self.configured
            else:
                gespeichert = _read_json(self.path, {})
                gespeichert = gespeichert if isinstance(gespeichert, dict) else {}
                if service not in gespeichert:
                    gespeichert[service] = fp
                    try:
                        _write_json_atomic(self.path, gespeichert)
                        log.info("Zertifikat des Druckers (%s) festgeschrieben: %s", service, fp)
                    except OSError as exc:
                        log.warning("Zertifikat (%s) konnte nicht gespeichert werden: %s", service, exc)
                    return
                bekannt = {self.normalize(gespeichert[service])}

            if fp in bekannt:
                self.last_mismatch = ""
                return

            self.last_mismatch = (
                f"Der Drucker ({service}) legt ein anderes Zertifikat vor als bekannt ({fp}). "
                "Verbindung verweigert. Nach einem Druckertausch /var/lib/bambu-bridge/printer-cert.json löschen."
            )
            log.error(self.last_mismatch)
            raise ssl.SSLError(self.last_mismatch)


CERT_PINS = CertPinStore(Config.DOWNLOAD_DIRECTORY / "printer-cert.json", Config.BAMBU_CERT_FINGERPRINT)


def _pinned_socket_class(service: str) -> type:
    """SSLSocket, der direkt nach dem Handshake das Zertifikat prüft - für
    paho (wickelt mit do_handshake_on_connect=False und ruft do_handshake()
    selbst auf) wie für ftplib (Handshake beim Einwickeln)."""

    class PinnedSSLSocket(ssl.SSLSocket):
        def do_handshake(self, block=False):  # noqa: ANN001 - Signatur von ssl.SSLSocket
            super().do_handshake(block)
            CERT_PINS.verify(service, self.getpeercert(binary_form=True))

    return PinnedSSLSocket


def _printer_ssl_context(service: str) -> ssl.SSLContext:
    """TLS-Kontext für die Verbindungen zum Drucker im LAN.

    Eine CA-Prüfung ist nicht möglich (siehe CertPinStore); stattdessen
    prüft der Socket nach dem Handshake den festgeschriebenen
    Fingerabdruck. Der Kontext wird bewusst explizit gebaut, damit diese
    Entscheidung im Code sichtbar ist und nicht von der Python-Version
    abhängt.
    """
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    context.check_hostname = False
    context.verify_mode = ssl.CERT_NONE
    context.sslsocket_class = _pinned_socket_class(service)
    return context


def verify_printer_certificate(service: str, port: int, timeout: float = 10.0) -> tuple[bool, str]:
    """Zertifikat eines Dienstes vorab prüfen - für ffmpeg (Kamera), das
    selbst keine Festschreibung kann: Erst wenn der Drucker auf diesem Port
    das bekannte Zertifikat zeigt, bekommt ffmpeg den Zugangscode."""
    try:
        with socket.create_connection((Config.BAMBU_IP, port), timeout=timeout) as raw:
            with _printer_ssl_context(service).wrap_socket(raw, server_hostname=None):
                return True, ""
    except (OSError, ssl.SSLError) as exc:
        return False, str(exc)


def upload_via_ftps(local_path: Path, remote_filename: str) -> tuple[bool, str]:
    """3MF-Datei per FTPS auf die interne SD-Karte des Druckers legen.

    Der Drucker bietet im LAN-Modus einen impliziten FTPS-Server (Port
    990, "bblp"/Zugangscode) - denselben, den auch Bambu Studio beim
    "Senden" einer Druckdatei verwendet.
    """
    ftp = None
    try:
        ftp = ImplicitFTP_TLS(context=_printer_ssl_context("ftps"))

        if Config.FTPS_DEBUG:
            # Schreibt den kompletten FTP-Befehlsdialog (connect/login/
            # PASV/STOR/Antworten) direkt ins stdout - unter systemd landet
            # das automatisch im Journal, vermischt mit den log.*-Zeilen.
            # ftplib maskiert den Zugangscode dabei selbst ("PASS ********"),
            # trotzdem nur bei Bedarf einschalten (FTPS_DEBUG=true in
            # .env.bambu), das Log wird dadurch deutlich gesprächiger.
            ftp.set_debuglevel(2)

        ftp.connect(Config.BAMBU_IP, Config.FTPS_PORT, timeout=30)
        ftp.login("bblp", Config.BAMBU_ACCESS_CODE)
        # Nach dem Login-Handshake auch die Datenverbindung verschlüsseln -
        # ohne prot_p() bliebe die eigentliche Dateiübertragung im Klartext.
        ftp.prot_p()

        with open(local_path, "rb") as fh:
            ftp.storbinary(f"STOR {remote_filename}", fh)

        ftp.quit()
        ftp = None
        return True, ""
    except error_perm as exc:
        return False, f"FTPS vom Drucker abgelehnt: {exc}"
    except (OSError, ssl.SSLError) as exc:
        return False, f"FTPS-Verbindung fehlgeschlagen: {exc}"
    finally:
        # Nach einem Fehler mitten in der Übertragung bleibt sonst eine
        # halboffene Verbindung stehen, die der Drucker erst nach seinem
        # eigenen Timeout aufräumt - der nächste Versuch liefe dann in
        # "zu viele Verbindungen".
        if ftp is not None:
            try:
                ftp.close()
            except OSError:
                pass


# ---------------------------------------------------------------------
# Kamera-Standbild
# ---------------------------------------------------------------------

# Die X1-Serie (X1C/X1E) liefert ihre Kamera per RTSPS (RTSP über TLS,
# Port 322) - ein Standardprotokoll, aber mit H.264-kodiertem Video statt
# einzelner JPEG-Frames. Das eigene, proprietäre JPEG-Framing-Protokoll
# auf Port 6000 (das bekannte Integrationen wie bambulabs_api nutzen)
# gehört zur P1/A1-Serie und wurde live gegen einen X1C ausprobiert -
# der Drucker antwortete mit einer kurzen, nicht auswertbaren Nutzlast
# statt echter Bilddaten (falsches Protokoll für dieses Modell).
#
# Statt einen RTSP-Client samt H.264-Decoder selbst zu schreiben, wird
# dafür ffmpeg genutzt (Kommandozeilen-Tool, muss auf dem Pi installiert
# sein: apt install ffmpeg) - dieselbe Vorgehensweise wie bei bekannten
# Bambu-Integrationen (z. B. go2rtc-Relays): einen einzelnen Frame aus
# dem Stream extrahieren, als JPEG speichern.

RTSPS_SNAPSHOT_URL = "rtsps://bblp:{code}@{ip}:{port}/streaming/live/1"

# Zeitpunkt der letzten erfolgreichen Zertifikatsprüfung der Kamera.
_KAMERA_ZERTIFIKAT: dict = {"geprueft": None}


def capture_snapshot(timeout: float = 10.0) -> tuple[Optional[bytes], str]:
    """Ein einzelnes JPEG-Standbild vom Drucker holen.

    Gibt immer einen Grund mit zurück (auch bei Erfolg: "ok") - camera_loop()
    loggt das gezielt bei jedem Wechsel, sonst liesse sich ein dauerhaft
    scheiterndes Kamera-Feature aus dem Log heraus nicht diagnostizieren
    (genau das Problem, das ohne diese Rückmeldung live aufgetreten ist).
    """
    # ffmpeg kann das Zertifikat nicht selbst prüfen - deshalb vorab (höchstens
    # einmal pro Minute), bevor der Zugangscode in der URL an ffmpeg geht.
    jetzt = time.monotonic()
    if _KAMERA_ZERTIFIKAT["geprueft"] is None or jetzt - _KAMERA_ZERTIFIKAT["geprueft"] > 60:
        ok, grund = verify_printer_certificate("rtsps", Config.CAMERA_PORT)
        if not ok:
            _KAMERA_ZERTIFIKAT["geprueft"] = None
            return None, f"Zertifikatsprüfung der Kamera fehlgeschlagen: {grund}"
        _KAMERA_ZERTIFIKAT["geprueft"] = jetzt

    url = RTSPS_SNAPSHOT_URL.format(
        code=Config.BAMBU_ACCESS_CODE, ip=Config.BAMBU_IP, port=Config.CAMERA_PORT
    )

    with tempfile.TemporaryDirectory() as tmp_dir:
        ziel = Path(tmp_dir) / "snapshot.jpg"

        try:
            ergebnis = subprocess.run(
                [
                    "ffmpeg",
                    "-y",
                    "-rtsp_transport", "tcp",
                    "-timeout", str(int(timeout * 1_000_000)),  # ffmpeg erwartet Mikrosekunden
                    "-i", url,
                    "-frames:v", "1",
                    "-q:v", "4",
                    str(ziel),
                ],
                capture_output=True,
                timeout=timeout + 5,
            )
        except FileNotFoundError:
            return None, "ffmpeg ist nicht installiert (sudo apt install ffmpeg auf dem Pi)."
        except subprocess.TimeoutExpired:
            return None, f"ffmpeg hat innerhalb von {timeout + 5:.0f}s keinen Frame geliefert."

        if 0 != ergebnis.returncode or not ziel.is_file():
            # Nur die letzte(n) Zeile(n) von stderr - ffmpeg ist sehr
            # gesprächig, die eigentliche Fehlerursache steht meist ganz
            # am Ende.
            zeilen = redact(ergebnis.stderr.decode("utf-8", errors="replace")).strip().splitlines()
            return None, "ffmpeg-Fehler: " + (zeilen[-1] if zeilen else f"Exit-Code {ergebnis.returncode}")

        try:
            return ziel.read_bytes(), "ok"
        except OSError as exc:
            return None, f"Standbild-Datei konnte nicht gelesen werden: {exc}"


def camera_loop(api: "ApiClient", stop_event: threading.Event) -> None:
    """Alle CAMERA_SNAPSHOT_INTERVAL Sekunden ein Standbild holen und
    hochladen - läuft unabhängig von MQTT/Job-Polling, ein Fehler hier
    bleibt lokal und stört den restlichen Betrieb nicht.

    Loggt nur bei einem Wechsel der Fehler-ART (erster Erfolg, erster
    Fehlschlag, oder eine andere Fehlerursache als beim letzten Mal) -
    sonst würde ein dauerhafter Fehler alle CAMERA_SNAPSHOT_INTERVAL
    Sekunden dieselbe Zeile ins Log schreiben. Verglichen wird dafür nur
    der Teil vor einer evtl. Klammer mit Diagnose-Details (z. B. rohe
    Bytes bei einem ungültigen JPEG) - die ändern sich von Bild zu Bild,
    auch wenn die eigentliche Fehlerursache dieselbe bleibt.
    """
    letzte_art = None

    while not stop_event.is_set():
        # Niemand sieht hin: kein Bild aufnehmen und nichts hochladen. Ob
        # jemand zuschaut, kommt mit der Antwort auf den Status.
        if Config.CAMERA_ONLY_WHEN_WATCHED and not api.camera_wanted:
            stop_event.wait(Config.CAMERA_SNAPSHOT_INTERVAL)
            continue

        bild, grund = capture_snapshot()
        art = grund.split(" (", 1)[0]

        if bild:
            hochgeladen = api.upload_snapshot(bild)
            if not hochgeladen:
                art = grund = "Standbild aufgenommen, aber Hochladen zu WordPress fehlgeschlagen."
            elif art != letzte_art:
                log.info("Kamera-Standbild erfolgreich aufgenommen und hochgeladen.")
        elif art != letzte_art:
            log.warning("Kein Kamera-Standbild verfügbar: %s", grund)

        letzte_art = art
        stop_event.wait(Config.CAMERA_SNAPSHOT_INTERVAL)


# ---------------------------------------------------------------------
# WordPress-REST-API
# ---------------------------------------------------------------------


class IdlePacer:
    """Pause zwischen leeren Job-Abfragen: beginnt bei ``base`` und
    verdoppelt sich nach jeder leeren Antwort bis ``maximum``; ``reset()``
    sobald es Arbeit gab."""

    def __init__(self, base: float, maximum: float) -> None:
        self.base = max(1.0, float(base))
        self.maximum = max(self.base, float(maximum))
        self.current = self.base

    def idle(self) -> float:
        """Pause für diese leere Antwort - die nächste wird länger."""
        delay = min(self.current, self.maximum)
        self.current = min(delay * 2, self.maximum)
        return delay

    def reset(self) -> None:
        self.current = self.base


def retry_after(response: Optional["requests.Response"], default: float) -> float:
    """Wartezeit aus dem Retry-After-Header (Sekunden), sonst ``default``.
    Höchstens 10 Minuten, damit ein kaputter Header die Bridge nicht
    lahmlegt."""
    try:
        value = float(response.headers.get("Retry-After", "")) if response is not None else 0.0
    except (TypeError, ValueError, AttributeError):
        value = 0.0
    return min(max(value, float(default)), 600.0)


def camera_flag(response: Optional["requests.Response"], current: bool) -> bool:
    """Feld "camera" aus einer Antwort von /status oder /snapshot. Fehlt es
    (ältere WordPress-Version), wird weiter fotografiert; ohne Antwort
    bleibt der bisherige Wert."""
    if response is None or response.status_code != 200:
        return current
    try:
        body = response.json()
    except ValueError:
        return current
    if not isinstance(body, dict) or "camera" not in body:
        return True
    return bool(body["camera"])


def job_expected(response: Optional["requests.Response"], gcode_state: str) -> bool:
    """Lohnt sich gerade eine schnelle Abfrage? Ja, wenn WordPress wartende
    Aufträge meldet (Kopf X-LW16-Erwartet) oder der Drucker gerade druckt -
    danach kann der nächste Auftrag bald kommen."""
    try:
        erwartet = response is not None and str(response.headers.get("X-LW16-Erwartet", "")) == "1"
    except AttributeError:
        erwartet = False
    return erwartet or str(gcode_state or "").upper() in BUSY_STATES


# Zustände des Druckers (gcode_state), in denen ein Druck läuft.
BUSY_STATES = ("PREPARE", "RUNNING", "PAUSE", "SLICING")


def status_signature(data: dict) -> tuple:
    """Was am Status eine sofortige Meldung wert ist. Temperaturen schwanken
    ständig und gehen nur mit dem Lebenszeichen mit."""
    return tuple(
        (key, data.get(key))
        for key in ("status", "progress_percent", "remaining_minutes", "printer_model", "error", "current_file", "ams")
    )


class Doorbell:
    """Lauscht per MQTT auf die Klingel aus WordPress (über Home Assistant).

    ``wait(seconds)`` ersetzt das Schlafen zwischen zwei Abfragen: Es kehrt
    sofort zurück, wenn es klingelt. Ohne DOORBELL_MQTT_HOST (oder ohne
    paho-mqtt) schläft es einfach - alles läuft wie ohne Klingel.
    """

    def __init__(self, wake_channels, printer_id: str = "", on_ring=None) -> None:
        self.wake_channels = tuple(wake_channels)
        self.printer_id = printer_id
        self.on_ring = on_ring  # Rückruf(kanal) für Kanäle, die nicht wecken (z. B. kamera)
        self.extra_channels = ()
        self.connected = False
        self._event = threading.Event()
        self._client = None

    @property
    def enabled(self) -> bool:
        return bool(Config.DOORBELL_MQTT_HOST) and _MQTT is not None

    def start(self, extra_channels=()) -> None:
        self.extra_channels = tuple(extra_channels)
        if not Config.DOORBELL_MQTT_HOST:
            return
        if _MQTT is None:
            log.warning("Türklingel: Paket 'paho-mqtt' fehlt - es wird nur nachgefragt (pip install paho-mqtt).")
            return

        client = _MQTT.Client(client_id=f"lw16-klingel-{os.getpid()}-{int(time.time())}", protocol=_MQTT.MQTTv311)
        if Config.DOORBELL_MQTT_USER:
            client.username_pw_set(Config.DOORBELL_MQTT_USER, Config.DOORBELL_MQTT_PASSWORD)
        if Config.DOORBELL_MQTT_TLS:
            client.tls_set()
        client.on_connect = self._on_connect
        client.on_disconnect = self._on_disconnect
        client.on_message = self._on_message
        client.reconnect_delay_set(min_delay=1, max_delay=60)
        client.connect_async(Config.DOORBELL_MQTT_HOST, Config.DOORBELL_MQTT_PORT, keepalive=60)
        client.loop_start()
        self._client = client

    def topics(self):
        return [f"{Config.DOORBELL_TOPIC}/{ch}" for ch in self.wake_channels + self.extra_channels]

    def _on_connect(self, client, userdata, flags, rc, properties=None):  # noqa: ANN001 - paho-Signatur
        if rc != 0:
            log.warning("Türklingel: MQTT-Anmeldung abgelehnt (rc=%s) - Benutzer/Passwort prüfen.", rc)
            return
        for topic in self.topics():
            client.subscribe(topic, qos=1)
        if not self.connected:
            log.info("Türklingel verbunden (%s:%s).", Config.DOORBELL_MQTT_HOST, Config.DOORBELL_MQTT_PORT)
        self.connected = True
        # Was während der Trennung geklingelt hat, ist verloren - einmal nachsehen.
        self._event.set()

    def _on_disconnect(self, client, userdata, rc, properties=None):  # noqa: ANN001 - paho-Signatur
        if self.connected:
            log.warning("Türklingel getrennt (rc=%s) - bis zur Rückkehr wird wieder öfter nachgefragt.", rc)
        self.connected = False

    def _on_message(self, client, userdata, msg):  # noqa: ANN001 - paho-Signatur
        self.handle(msg.topic, msg.payload)

    def handle(self, topic: str, payload) -> bool:
        """Eine Klingel verarbeiten. Gibt zurück, ob sie weckt."""
        channel = topic.rsplit("/", 1)[-1]
        try:
            target = (payload or b"").decode("utf-8", "replace").strip() if isinstance(payload, (bytes, bytearray)) else str(payload or "").strip()
        except Exception:  # noqa: BLE001 - kaputte Nutzlast ignorieren
            target = ""

        # Gilt die Klingel einem anderen Drucker? Dann nicht wecken.
        if self.printer_id and target and target not in (self.printer_id, "test"):
            return False

        log.info("Klingel: %s%s", channel, f" ({target})" if target else "")

        if channel in self.wake_channels:
            self._event.set()
            return True
        if self.on_ring is not None:
            self.on_ring(channel)
        return False

    def idle_max(self, default: float) -> float:
        """Längste Leerlauf-Pause: mit verbundener Klingel lang, sonst kurz."""
        return float(Config.DOORBELL_FALLBACK) if self.connected else float(default)

    def wait(self, seconds: float) -> bool:
        """Bis zu ``seconds`` warten; True, wenn es geklingelt hat."""
        if not self.enabled:
            time.sleep(seconds)
            return False
        rang = self._event.wait(seconds)
        self._event.clear()
        return rang


class ApiClient:
    """Kapselt alle HTTP-Aufrufe gegen die WordPress-REST-API."""

    def __init__(self) -> None:
        self.session = requests.Session()
        self.session.headers.update(
            {
                "Authorization": f"Bearer {Config.API_TOKEN}",
                "User-Agent": "bambu-bridge/1.0",
            }
        )
        self.base = f"{Config.WORDPRESS_URL}/wp-json/{Config.API_NAMESPACE}"
        # Status nur bei Änderung oder als Lebenszeichen (siehe post_status()).
        self._last_status_sig: Optional[tuple] = None
        self._last_status_at = 0.0
        # Will gerade jemand das Kamerabild sehen? Bis zur ersten Antwort ja,
        # damit nach dem Start sofort ein aktuelles Bild da ist.
        self.camera_wanted = True

    def get_jobs(self, wait: int) -> Optional[requests.Response]:
        try:
            return self.session.get(
                f"{self.base}/jobs",
                params={"printer_id": Config.PRINTER_ID, "wait": wait, "_": int(time.time() * 1000)},
                timeout=Config.REQUEST_TIMEOUT,
            )
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei GET /jobs: %s", redact(str(exc)))
            return None

    def _post(self, path: str, **kwargs) -> Optional[requests.Response]:
        try:
            return self.session.post(f"{self.base}/{path}", timeout=15, **kwargs)
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei POST %s: %s", path, redact(str(exc)))
            return None

    def claim(self, job_id: int) -> bool:
        r = self._post(f"jobs/{job_id}/claim")
        return r is not None and r.status_code == 200

    def mark_uploading(self, job_id: int) -> None:
        self._post(f"jobs/{job_id}/uploading")

    def mark_printing(self, job_id: int) -> None:
        self._post(f"jobs/{job_id}/printing")

    def report_progress(self, job_id: int, progress_percent: int, remaining_minutes: int) -> None:
        self._post(
            f"jobs/{job_id}/progress",
            data={"progress_percent": progress_percent, "remaining_minutes": remaining_minutes},
        )

    def send_final(self, job_id: int, action: str, message: str = "") -> Optional[int]:
        """Endmeldung (complete/failed/unclear) senden. Gibt den HTTP-Status
        zurück, None bei Netzwerkfehler - die Outbox entscheidet damit, ob
        wiederholt werden muss."""
        data = {"message": message[:500]} if action != "complete" else None
        r = self._post(f"jobs/{job_id}/{action}", data=data)
        return None if r is None else r.status_code

    def release(self, job_id: int) -> bool:
        """Angenommenen, aber nie gestarteten Auftrag zurück in die
        Warteschlange geben (Drucker doch belegt, keine Verbindung)."""
        r = self._post(f"jobs/{job_id}/release")
        return r is not None and r.status_code == 200

    def get_active(self) -> tuple[bool, Optional[dict]]:
        """Den Auftrag, der diesen Drucker laut Server belegt.
        (True, Auftrag oder None) bei einer Antwort, (False, None) ohne."""
        try:
            r = self.session.get(
                f"{self.base}/jobs/active",
                params={"printer_id": Config.PRINTER_ID, "_": int(time.time() * 1000)},
                timeout=Config.REQUEST_TIMEOUT,
            )
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei GET /jobs/active: %s", redact(str(exc)))
            return False, None

        if r.status_code == 204:
            return True, None
        if r.status_code == 200:
            try:
                return True, r.json().get("job")
            except ValueError:
                return False, None
        log.warning("GET /jobs/active: unerwarteter Status %s", r.status_code)
        return False, None

    def post_status(self, now: Optional[float] = None) -> bool:
        """Status melden - aber nur, wenn sich etwas geändert hat oder das
        Lebenszeichen fällig ist (STATUS_HEARTBEAT). Gibt zurück, ob
        gesendet wurde."""
        data = self._status_data()
        now = time.monotonic() if now is None else now
        sig = status_signature(data)

        if sig == self._last_status_sig and now - self._last_status_at < Config.STATUS_HEARTBEAT:
            return False

        r = self._post("status", data=data)
        self.camera_wanted = camera_flag(r, self.camera_wanted)

        # Nur ein angekommener Status zählt - sonst beim nächsten Mal erneut.
        if r is not None and r.status_code == 200:
            self._last_status_sig = sig
            self._last_status_at = now
        return True

    def _status_data(self) -> dict:
        snap = STATE.snapshot()

        if not snap["connected"]:
            # Die Bridge läuft, erreicht aber den Drucker nicht (Gerät aus,
            # IP geändert, Zugangscode falsch). Früher wurde in dem Fall gar
            # nichts gemeldet - im Admin sah der Drucker dann weiter
            # "online" aus, weil schon das Job-Polling den Heartbeat setzt,
            # und Status/Temperaturen blieben auf dem letzten Stand stehen.
            # Deshalb wird der Ausfall jetzt ausdrücklich gemeldet.
            return {
                "status": "mqtt_getrennt",
                "error": CERT_PINS.last_mismatch or "Keine MQTT-Verbindung zum Drucker (Gerät, IP und Zugangscode prüfen).",
            }

        data = {
            "status": snap["gcode_state"] or "idle",
            "progress_percent": snap["progress_percent"],
            "remaining_minutes": snap["remaining_minutes"],
            "nozzle_temp": snap["nozzle_temp"],
            "bed_temp": snap["bed_temp"],
            "printer_model": snap["printer_model"],
            "error": snap["last_error"],
        }

        if snap["current_file"]:
            data["current_file"] = snap["current_file"]

        # Nur mitschicken, wenn schon mindestens ein AMS-Report da war -
        # sonst würde jeder Heartbeat vor dem ersten AMS-Report die zuletzt
        # bekannte Belegung in WordPress mit "nichts Neues" überschreiben
        # (siehe BambuRestApi::post_status() auf der PHP-Seite).
        if snap["ams"] is not None:
            data["ams"] = json.dumps(snap["ams"])

        return data

    def upload_snapshot(self, jpeg_bytes: bytes) -> bool:
        """Aktuelles Kamera-Standbild hochladen - rohe JPEG-Bytes im Body,
        kein Formularfeld (siehe BambuRestApi::post_snapshot() auf der
        PHP-Seite). camera_loop() nutzt den Rückgabewert nur fürs Log -
        ein Fehlschlag ist nicht kritisch, beim nächsten Intervall wird es
        einfach erneut versucht."""
        r = self._post("snapshot", data=jpeg_bytes, headers={"Content-Type": "image/jpeg"})
        self.camera_wanted = camera_flag(r, self.camera_wanted)
        return r is not None and r.status_code == 200

    def download_file(self, job_id: int, target: Path) -> bool:
        try:
            with self.session.get(f"{self.base}/jobs/{job_id}/file", timeout=60, stream=True) as r:
                if r.status_code != 200:
                    log.error("3MF-Download für Job %s fehlgeschlagen: HTTP %s", job_id, r.status_code)
                    return False
                target.parent.mkdir(parents=True, exist_ok=True)
                tmp = target.with_suffix(target.suffix + ".part")
                geladen = 0

                with open(tmp, "wb") as fh:
                    for chunk in r.iter_content(chunk_size=262144):
                        geladen += len(chunk)

                        # Dieselbe Grenze wie serverseitig. Ohne sie liefe die
                        # SD-Karte des Pi voll, sobald die Gegenstelle mehr
                        # schickt als vereinbart.
                        if geladen > Config.MAX_DOWNLOAD_BYTES:
                            log.error(
                                "3MF für Job %s überschreitet %s Byte - Abbruch.",
                                job_id,
                                Config.MAX_DOWNLOAD_BYTES,
                            )
                            fh.close()
                            tmp.unlink(missing_ok=True)
                            return False

                        fh.write(chunk)

                tmp.replace(target)
                return True
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler beim 3MF-Download (Job %s): %s", job_id, redact(str(exc)))
            # Bruchstück nicht liegen lassen - sonst sammeln sich nach
            # jedem Verbindungsabbruch halbe 3MF-Dateien auf dem Pi an.
            try:
                target.with_suffix(target.suffix + ".part").unlink(missing_ok=True)
            except OSError:
                pass
            return False


# ---------------------------------------------------------------------
# Statusmelder (eigener Thread: regelmäßiger Heartbeat, unabhängig vom
# aktuellen Job)
# ---------------------------------------------------------------------


def status_reporter_loop(api: ApiClient, stop_event: threading.Event) -> None:
    while not stop_event.is_set():
        api.post_status()
        stop_event.wait(Config.STATUS_INTERVAL)


# ---------------------------------------------------------------------
# Druckauftrag abwickeln
# ---------------------------------------------------------------------


def safe_local_name(filename: str, job_id: int) -> str:
    """Dateinamen aus der Serverantwort auf einen harmlosen Namen bringen.

    Der Server sanitisiert bereits (sanitize_file_name), aber die Bridge
    setzt den Namen in einen Pfad und in ein FTP-Kommando ein - beides
    darf nicht von einer fremden Antwort steuerbar sein. Deshalb hier
    unabhängig nochmal: keine Pfadanteile, keine Steuerzeichen (ein \\r\\n
    im Namen wäre sonst eine FTP-Kommandozeile), nur eine bekannte
    Zeichenmenge.
    """
    name = os.path.basename(str(filename).replace("\\", "/").strip())
    name = "".join(ch for ch in name if ch.isalnum() or ch in "._- ").strip(" .")

    if not name.lower().endswith(".3mf"):
        name = f"{name}.3mf" if name else f"job-{job_id}.3mf"

    # Der Drucker mag keine überlangen Namen auf der SD-Karte.
    if len(name) > 100:
        name = name[-100:].lstrip(" .-_") or f"job-{job_id}.3mf"

    return name


def file_belongs_to_job(dateiname: str, job_id: int) -> bool:
    """Gehört der vom Drucker gemeldete Dateiname zu diesem Auftrag? Die
    Bridge legt jede Druckdatei als "lw16-<Job-ID>-<Name>" auf den Drucker
    und startet sie unter diesem Namen (siehe process_job()) - dasselbe
    Merkmal prüft der Server (BambuJobRepository::file_belongs_to_job())."""
    name = os.path.basename(str(dateiname or "").replace("\\", "/")).strip().lower()
    return job_id > 0 and name.startswith(f"lw16-{job_id}-")


# ---------------------------------------------------------------------
# Dauerhafter Zustand auf dem Pi: aktiver Auftrag und gepufferte
# Endmeldungen. Beides überlebt einen Neustart der Bridge oder des Pi -
# vorher hielt die Bridge den laufenden Auftrag nur im Speicher und
# vergaß ihn beim Neustart.
# ---------------------------------------------------------------------


def _write_json_atomic(path: Path, data) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(path.suffix + ".tmp")
    tmp.write_text(json.dumps(data), encoding="utf-8")
    tmp.replace(path)


def _read_json(path: Path, default):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return default


class ActiveJobStore:
    """Merkt sich den Auftrag, den die Bridge gerade bearbeitet, samt
    Phase ("claimed", "starting", "printing"). "starting" heißt: Das
    Startkommando kann schon beim Drucker angekommen sein - nach einem
    Neustart darf der Auftrag dann nicht einfach zurück in die
    Warteschlange."""

    def __init__(self, path: Path) -> None:
        self.path = path

    def save(self, job_id: int, phase: str) -> None:
        _write_json_atomic(self.path, {"job_id": job_id, "phase": phase})

    def load(self) -> Optional[dict]:
        data = _read_json(self.path, None)
        return data if isinstance(data, dict) and isinstance(data.get("job_id"), int) else None

    def clear(self) -> None:
        try:
            self.path.unlink(missing_ok=True)
        except OSError as exc:
            log.warning("Zustandsdatei %s konnte nicht gelöscht werden: %s", self.path, exc)


class Outbox:
    """Endmeldungen (fertig, fehlgeschlagen, unklar), die bei WordPress
    ankommen MÜSSEN. Vorher ging ein "fertig" verloren, wenn WordPress im
    Moment des Druckendes nicht erreichbar war - der Auftrag blieb dann
    "printing" und lief später womöglich ein zweites Mal. Jetzt wird jede
    Endmeldung erst auf der SD-Karte abgelegt und so lange wiederholt, bis
    der Server sie annimmt (200) oder endgültig ablehnt (404/409: Auftrag
    gibt es nicht mehr oder er wurde inzwischen von Hand geklärt)."""

    ENDGUELTIG = (200, 404, 409)

    def __init__(self, path: Path) -> None:
        self.path = path
        self._lock = threading.Lock()

    def _load(self) -> list:
        data = _read_json(self.path, [])
        return [e for e in data if isinstance(e, dict) and e.get("action") in ENDMELDUNGEN] if isinstance(data, list) else []

    def pending(self) -> list:
        with self._lock:
            return self._load()

    def add(self, job_id: int, action: str, message: str = "") -> None:
        with self._lock:
            events = [e for e in self._load() if e.get("job_id") != job_id]
            events.append({"job_id": job_id, "action": action, "message": message})
            _write_json_atomic(self.path, events)

    def flush(self, api: "ApiClient") -> bool:
        """Alle gepufferten Meldungen senden. True, wenn danach nichts mehr
        offen ist."""
        with self._lock:
            events = self._load()
            rest = []
            for event in events:
                status = api.send_final(int(event["job_id"]), event["action"], event.get("message", ""))
                if status in self.ENDGUELTIG:
                    if status != 200:
                        log.warning(
                            "Endmeldung %s für Job %s vom Server abgelehnt (HTTP %s) - verworfen.",
                            event["action"], event["job_id"], status,
                        )
                    continue
                rest.append(event)
            if rest != events:
                _write_json_atomic(self.path, rest)
            return not rest


def report_final(api: "ApiClient", outbox: Outbox, job_id: int, action: str, message: str = "") -> None:
    """Endmeldung puffern und sofort zu senden versuchen."""
    if action == "complete":
        log.info("Job %s: fertig.", job_id)
    elif action == "failed":
        log.error("Job %s: fehlgeschlagen - %s", job_id, message)
    else:
        log.warning("Job %s: unklar - %s", job_id, message)
    outbox.add(job_id, action, message)
    if not outbox.flush(api):
        log.warning("WordPress nicht erreichbar - Endmeldung für Job %s wird wiederholt.", job_id)


# ---------------------------------------------------------------------
# Druckerzustand prüfen
# ---------------------------------------------------------------------


def ensure_fresh_state(client: "mqtt.Client", timeout: Optional[float] = None) -> bool:
    """Einen frischen Statusbericht anfordern und darauf warten. Ohne
    MQTT-Verbindung oder ohne Antwort innerhalb von timeout Sekunden: False -
    dann ist der zuletzt gelesene Zustand nicht verlässlich (z. B. ein
    altes "FINISH", obwohl am Gerät längst etwas anderes läuft)."""
    timeout = Config.FRESH_REPORT_TIMEOUT if timeout is None else timeout
    if not STATE.snapshot()["connected"]:
        return False

    anfrage = time.monotonic()
    request_pushall(client)
    deadline = anfrage + timeout

    while time.monotonic() < deadline:
        time.sleep(0.5)
        zuletzt = STATE.last_report_time()
        if zuletzt is not None and zuletzt >= anfrage:
            return True

    return False


def warte_auf_druckstart(job_id: int, sequence_id: str) -> tuple[str, str]:
    """Warten, bis der Drucker den Druck tatsächlich begonnen hat.

    Rückgabe ("started", ""), ("failed", Grund) oder ("unclear", Grund).

    Wichtig, weil der zuletzt gelesene gcode_state nach einem vorherigen
    Druck noch auf FINISH steht: Würde die Fortschrittsschleife direkt
    nach dem Startkommando lauschen, sähe sie dieses alte FINISH und
    meldete den gerade erst beginnenden Job sofort als fertig - samt
    automatischer Ist-Zeit- und Bestandsbuchung auf der WordPress-Seite.
    Erst wenn der Drucker einen laufenden Zustand meldet, ist ein
    späteres FINISH/FAILED auch wirklich das dieses Jobs.

    Lehnt der Drucker das Startkommando ausdrücklich ab, scheitert der
    Auftrag sofort mit dessen Begründung. Bleibt die Antwort aus, zählt wie
    bisher allein der Druckzustand. Ist beim Timeout die Verbindung zum
    Drucker weg, ist offen, ob er doch gestartet hat - dann "unclear".
    """
    start = time.monotonic()
    deadline = start + Config.PRINT_START_TIMEOUT
    bestaetigt = False

    while time.monotonic() < deadline:
        time.sleep(2)
        antwort = STATE.command_result(sequence_id)
        if antwort and not bestaetigt:
            ergebnis, grund = antwort
            if ergebnis in ("SUCCESS", "OK"):
                bestaetigt = True
                log.info("Job %s: Drucker hat das Startkommando angenommen.", job_id)
            elif ergebnis:
                return "failed", f"Drucker hat den Start abgelehnt ({ergebnis}{': ' + grund if grund else ''})."

        snap = STATE.snapshot()
        if snap["gcode_state"] in DRUCKT_ZUSTAENDE:
            if snap["current_file"] and not file_belongs_to_job(snap["current_file"], job_id):
                return "failed", f"Am Drucker wurde stattdessen ein anderer Druck gestartet ({snap['current_file']})."
            return "started", ""

        if not bestaetigt and antwort is None and time.monotonic() - start > Config.START_ACK_TIMEOUT:
            # Keine Antwort auf das Kommando - kein Fehler, manche Firmware
            # antwortet nicht. Nur einmal ins Log.
            bestaetigt = True
            log.info("Job %s: keine Antwort auf das Startkommando - warte auf den Druckzustand.", job_id)

    if not is_fresh(STATE.snapshot()):
        return "unclear", (
            "Keine Verbindung zum Drucker, als der Druck hätte beginnen sollen - "
            "ob er gestartet wurde, ist unbekannt. Bitte am Drucker nachsehen."
        )

    return "failed", (
        "Drucker hat den Druck nicht begonnen (kein laufender Zustand "
        f"innerhalb von {Config.PRINT_START_TIMEOUT}s) - Druckdatei oder "
        "Druckerzustand am Gerät prüfen."
    )


class MonitorTracker:
    """Entscheidet während eines laufenden Drucks anhand des MQTT-Berichts,
    wie es weitergeht - ohne Seiteneffekte, damit es testbar ist.

    step() liefert ("wait", ""), ("complete", ""), ("failed", Grund) oder
    ("unclear", Grund). Früher kannte die Schleife nur FINISH und FAILED
    und hing bei allem anderen (Drucker nach Stromausfall im Leerlauf,
    anderer Druck am Display gestartet, Verbindung weg) für immer fest.
    """

    def __init__(self, job_id: int) -> None:
        self.job_id = job_id
        self.idle_since: Optional[float] = None
        self.last_progress_value: Optional[int] = None
        self.last_progress_at: Optional[float] = None
        self.last_pushall_at: Optional[float] = None

    def progress_due(self, snap: dict, now: float) -> bool:
        if not is_fresh(snap) or snap["progress_percent"] is None:
            return False
        if snap["progress_percent"] != self.last_progress_value:
            return True
        return self.last_progress_at is None or now - self.last_progress_at >= Config.PROGRESS_HEARTBEAT_SECONDS

    def mark_progress(self, snap: dict, now: float) -> None:
        self.last_progress_value = snap["progress_percent"]
        self.last_progress_at = now

    def pushall_due(self, snap: dict, now: float) -> bool:
        """Bei veraltetem Bericht trotz Verbindung höchstens alle 5 Minuten
        einen vollständigen Bericht anfordern."""
        if not snap["connected"] or is_fresh(snap):
            return False
        if self.last_pushall_at is not None and now - self.last_pushall_at < 300:
            return False
        self.last_pushall_at = now
        return True

    def step(self, snap: dict, now: float) -> tuple[str, str]:
        if not is_fresh(snap):
            # Kein aktueller Zustand: abwarten statt den letzten bekannten
            # für bare Münze zu nehmen. Der Druck läuft am Gerät weiter;
            # nach dem Wiederverbinden entscheidet der frische Bericht.
            # idle_since bleibt stehen: Ein Drucker im Leerlauf sendet oft
            # nur auf Anfrage (pushall) - sonst liefe die Schonfrist nie ab.
            return "wait", ""

        state = snap["gcode_state"]
        datei = snap["current_file"]
        fremd = bool(datei) and not file_belongs_to_job(datei, self.job_id)

        if state in DRUCKT_ZUSTAENDE:
            self.idle_since = None
            if fremd:
                return "failed", f"Am Drucker läuft inzwischen ein anderer Druck ({datei}) - dieser Auftrag wurde abgebrochen oder ersetzt."
            return "wait", ""

        if state == "FINISH":
            if fremd:
                return "unclear", f"Drucker meldet das Ende eines anderen Drucks ({datei}) - Ausgang dieses Auftrags unbekannt."
            return "complete", ""

        if state == "FAILED":
            if snap.get("print_error_code") in ABGEBROCHEN_FEHLERCODES:
                return "failed", "Druck am Drucker abgebrochen."
            return "failed", snap["last_error"] or "Drucker meldet FAILED (Fehlercode siehe Druckerdisplay)."

        # IDLE oder leer: Der Drucker druckt nicht mehr, hat aber kein Ende
        # gemeldet (Strom weg, Neustart). Kurz abwarten - Zustandswechsel
        # kommen nicht immer in einem Bericht -, dann "unklar".
        if self.idle_since is None:
            self.idle_since = now
        if now - self.idle_since >= Config.IDLE_GRACE_SECONDS:
            return "unclear", (
                f"Drucker steht im Leerlauf ({state or 'kein Zustand'}), ohne das Ende dieses Drucks gemeldet zu haben - "
                "etwa nach einem Stromausfall oder Neustart. Bitte am Drucker nachsehen."
            )
        return "wait", ""


def monitor_job(api: "ApiClient", outbox: Outbox, mqtt_client: "mqtt.Client", job_id: int) -> None:
    """Laufenden Druck verfolgen, bis er endet - kein fester Timeout, ein
    3D-Druck kann viele Stunden dauern."""
    tracker = MonitorTracker(job_id)
    war_veraltet = False

    while True:
        time.sleep(5)
        snap = STATE.snapshot()
        now = time.monotonic()

        if tracker.pushall_due(snap, now):
            request_pushall(mqtt_client)

        veraltet = not is_fresh(snap)
        if veraltet and not war_veraltet:
            log.warning("Job %s: kein aktueller Druckerzustand (MQTT getrennt oder still) - warte.", job_id)
        elif war_veraltet and not veraltet:
            log.info("Job %s: Druckerzustand wieder aktuell.", job_id)
        war_veraltet = veraltet

        if tracker.progress_due(snap, now):
            api.report_progress(job_id, snap["progress_percent"], snap["remaining_minutes"] or 0)
            tracker.mark_progress(snap, now)

        action, message = tracker.step(snap, now)
        if action != "wait":
            report_final(api, outbox, job_id, action, message)
            return


def process_job(api: ApiClient, mqtt_client: "mqtt.Client", job: dict, outbox: Outbox, store: ActiveJobStore) -> None:
    job_id = int(job["id"])
    filename = safe_local_name(job.get("filename") or "", job_id)

    # Vor der Annahme muss der Druckerzustand aktuell sein - sonst hielte
    # die Bridge einen Drucker für frei, den sie gar nicht erreicht, holte
    # sich den Auftrag, lüde die Datei hoch und liefe erst nach Minuten in
    # einen Timeout.
    if not ensure_fresh_state(mqtt_client):
        log.warning("Kein aktueller Druckerzustand (MQTT) - Job %s bleibt in der Warteschlange.", job_id)
        time.sleep(10)
        return

    # Druckt das Gerät gerade schon - etwa von Hand am Display gestartet -,
    # wird der Auftrag gar nicht erst angenommen: Er bleibt in der
    # Warteschlange stehen.
    laeuft = STATE.snapshot()["gcode_state"]

    if laeuft in DRUCKT_ZUSTAENDE:
        log.info("Drucker ist beschäftigt (%s) – Job %s bleibt in der Warteschlange.", laeuft, job_id)
        time.sleep(10)
        return

    log.info("Job %s verfügbar – claime …", job_id)

    if not api.claim(job_id):
        log.info("Job %s konnte nicht geclaimt werden (vermutlich schon vergeben).", job_id)
        time.sleep(2)
        return

    store.save(job_id, "claimed")
    local_path = Config.DOWNLOAD_DIRECTORY / filename

    try:
        if not api.download_file(job_id, local_path):
            # Ausdrücklich melden: Bliebe der Job "claimed", sperrte er die
            # Warteschlange dieses Druckers.
            report_final(api, outbox, job_id, "failed", "3MF-Datei konnte nicht von WordPress geladen werden.")
            return

        api.mark_uploading(job_id)
        log.info("Job %s: übertrage %s per FTPS an den Drucker …", job_id, filename)

        remote_filename = f"lw16-{job_id}-{filename}"
        ok, message = False, ""

        for versuch in range(1, Config.FTPS_UPLOAD_RETRIES + 1):
            ok, message = upload_via_ftps(local_path, remote_filename)

            if ok:
                break

            log.warning(
                "Upload für Job %s fehlgeschlagen (Versuch %s/%s): %s",
                job_id, versuch, Config.FTPS_UPLOAD_RETRIES, message,
            )

            if versuch < Config.FTPS_UPLOAD_RETRIES:
                time.sleep(Config.FTPS_UPLOAD_RETRY_DELAY)

        if not ok:
            report_final(api, outbox, job_id, "failed", message)
            return

        # Zweite Prüfung kurz vor dem Startkommando: Zwischen Annahme und
        # hier liegen Download und Übertragung, in denen jemand am Display
        # einen eigenen Druck gestartet haben kann. Der Auftrag hat den
        # Drucker dann nie erreicht und geht zurück in die Warteschlange.
        if not ensure_fresh_state(mqtt_client) or STATE.snapshot()["gcode_state"] in DRUCKT_ZUSTAENDE:
            grund = STATE.snapshot()["gcode_state"] or "kein aktueller Zustand"
            log.warning("Job %s: Drucker vor dem Start nicht frei (%s) - zurück in die Warteschlange.", job_id, grund)
            if not api.release(job_id):
                report_final(api, outbox, job_id, "failed", f"Drucker vor dem Start nicht frei ({grund}) - Auftrag nicht gestartet.")
            return

        ams_tray_id, ams_fehler = decide_ams_tray(job, STATE.snapshot()["ams"], local_path)
        if ams_fehler:
            report_final(api, outbox, job_id, "failed", ams_fehler)
            return
        if ams_tray_id is not None and job.get("ams_tray_id") is None:
            log.info("Job %s: AMS-Fach %s automatisch erkannt.", job_id, ams_tray_id)

        sequence_id = next_sequence_id()
        store.save(job_id, "starting")
        STATE.update(gcode_state="", progress_percent=0, remaining_minutes=None, last_error="", current_file="", print_error_code=None)
        send_print_command(mqtt_client, remote_filename, ams_tray_id, sequence_id)

        ergebnis, fehler = warte_auf_druckstart(job_id, sequence_id)

        if ergebnis != "started":
            report_final(api, outbox, job_id, ergebnis, fehler)
            return

        # Erst jetzt, mit bestätigtem Druckbeginn: Ab hier ist die Platte
        # belegt (der Server sperrt die Warteschlange bis "Platte ist frei").
        api.mark_printing(job_id)
        store.save(job_id, "printing")
        log.info("Job %s: Druck läuft, verfolge Fortschritt über MQTT.", job_id)

        monitor_job(api, outbox, mqtt_client, job_id)
    finally:
        store.clear()
        # Die 3MF liegt jetzt auf dem Drucker; die lokale Kopie auf dem Pi
        # wird nicht mehr gebraucht.
        try:
            local_path.unlink(missing_ok=True)
        except OSError as exc:
            log.warning("Temporäre Datei %s konnte nicht gelöscht werden: %s", local_path, exc)


def recovery_decision(job: dict, snap: dict, local_phase: Optional[str]) -> tuple[str, str]:
    """Was mit einem laut Server aktiven Auftrag nach einem Neustart der
    Bridge geschieht - reine Entscheidung, ohne Seiteneffekte.

    Rückgabe: ("monitor", ""), ("complete", ""), ("failed", Grund),
    ("unclear", Grund), ("release", "") oder ("leave", "").
    """
    job_id = int(job["id"])
    status = str(job.get("status") or "")
    state = snap["gcode_state"]
    unserer = file_belongs_to_job(snap["current_file"], job_id)

    if unserer and state in DRUCKT_ZUSTAENDE:
        return "monitor", ""
    if unserer and state == "FINISH":
        return "complete", ""
    if unserer and state == "FAILED":
        if snap.get("print_error_code") in ABGEBROCHEN_FEHLERCODES:
            return "failed", "Druck am Drucker abgebrochen."
        return "failed", snap["last_error"] or "Drucker meldet FAILED (Fehlercode siehe Druckerdisplay)."

    if status == "unklar":
        # Schon zur Klärung markiert, und der Drucker sagt nichts Neues dazu.
        return "leave", ""

    if status in ("claimed", "uploading") and local_phase != "starting":
        # Das Startkommando ist nie rausgegangen - der Auftrag hat den
        # Drucker nicht erreicht und darf zurück in die Warteschlange.
        return "release", ""

    return "unclear", (
        f"Nach einem Neustart der Bridge meldet der Drucker {state or 'keinen Zustand'}"
        + (f" mit der Datei {snap['current_file']}" if snap["current_file"] else "")
        + " - wie dieser Druck ausging, ist unbekannt. Bitte am Drucker nachsehen."
    )


def recover_active_job(api: ApiClient, mqtt_client: "mqtt.Client", outbox: Outbox, store: ActiveJobStore) -> None:
    """Nach dem Start der Bridge einen laut Server noch aktiven Auftrag
    wieder aufnehmen. Vorher vergaß die Bridge ihn - und der Server gab ihn
    nach drei Stunden erneut aus, obwohl er womöglich fertig auf der
    Platte lag."""
    outbox.flush(api)
    backoff = 1

    while True:
        beantwortet, job = api.get_active()
        if beantwortet:
            break
        time.sleep(backoff)
        backoff = min(backoff * 2, Config.MAX_RETRY_DELAY)

    lokal = store.load()

    if not job:
        store.clear()
        return

    job_id = int(job["id"])
    if any(int(e.get("job_id", 0)) == job_id for e in outbox.pending()):
        # Die Endmeldung liegt schon im Puffer und wird zugestellt.
        store.clear()
        return

    log.info("Job %s ist laut Server noch aktiv (%s) - gleiche mit dem Drucker ab …", job_id, job.get("status"))

    gemeldet = False
    while not ensure_fresh_state(mqtt_client, timeout=Config.FRESH_REPORT_TIMEOUT):
        if not gemeldet:
            log.warning("Job %s: Drucker nicht erreichbar - warte auf eine MQTT-Verbindung, bevor es weitergeht.", job_id)
            gemeldet = True
        time.sleep(10)

    phase = lokal.get("phase") if lokal and lokal.get("job_id") == job_id else None
    action, message = recovery_decision(job, STATE.snapshot(), phase)
    log.info("Job %s: Wiederaufnahme -> %s.", job_id, action)

    if action == "monitor":
        store.save(job_id, "printing")
        if job.get("status") != "printing":
            api.mark_printing(job_id)
        try:
            monitor_job(api, outbox, mqtt_client, job_id)
        finally:
            store.clear()
        return

    if action == "release":
        if not api.release(job_id):
            report_final(api, outbox, job_id, "failed", "Bridge wurde vor dem Druckstart neu gestartet.")
    elif action in ENDMELDUNGEN:
        report_final(api, outbox, job_id, action, message)

    store.clear()


def run() -> None:
    Config.validate()
    Config.DOWNLOAD_DIRECTORY.mkdir(parents=True, exist_ok=True)

    api = ApiClient()
    mqtt_client = start_mqtt_client()

    stop_event = threading.Event()
    reporter = threading.Thread(target=status_reporter_loop, args=(api, stop_event), daemon=True)
    reporter.start()

    if Config.CAMERA_ENABLED:
        camera = threading.Thread(target=camera_loop, args=(api, stop_event), daemon=True)
        camera.start()

    backoff = 1
    pacer = IdlePacer(Config.FALLBACK_POLL_INTERVAL, Config.IDLE_POLL_MAX)

    def _klingel(channel: str) -> None:
        # Jemand öffnet das Live-Bild: sofort wieder Standbilder schicken.
        if channel == "kamera":
            api.camera_wanted = True

    doorbell = Doorbell(("bambu",), Config.PRINTER_ID, on_ring=_klingel)
    doorbell.start(extra_channels=("kamera",))

    log.info(
        "Bambu-Bridge gestartet: %s, Drucker-ID %s, Bambu-IP %s, Abfrage alle %s-%ss.",
        Config.WORDPRESS_URL,
        Config.PRINTER_ID,
        Config.BAMBU_IP,
        Config.FALLBACK_POLL_INTERVAL,
        Config.IDLE_POLL_MAX,
    )
    if Config.LONG_POLL_ENABLED:
        log.warning(
            "LONG_POLL_ENABLED=true ist veraltet: WordPress wartet nicht mehr. "
            "Bitte in .env.bambu auf false setzen oder die Zeile löschen."
        )

    outbox = Outbox(Config.DOWNLOAD_DIRECTORY / "outbox.json")
    store = ActiveJobStore(Config.DOWNLOAD_DIRECTORY / "active-job.json")

    try:
        # Einen Auftrag, der beim letzten Beenden noch lief, zuerst wieder
        # aufnehmen - erst danach neue abholen.
        recover_active_job(api, mqtt_client, outbox, store)

        while True:
            # Offene Endmeldungen zuerst zustellen. Solange eine fehlt, hält
            # der Server den Auftrag für aktiv und liefert ohnehin nichts Neues.
            if outbox.pending() and not outbox.flush(api):
                log.info("Endmeldung noch nicht zugestellt – erneuter Versuch in %ss.", backoff)
                time.sleep(backoff)
                backoff = min(backoff * 2, Config.MAX_RETRY_DELAY)
                continue

            wait = Config.LONG_POLL_TIMEOUT if Config.LONG_POLL_ENABLED else Config.SHORT_POLL_WAIT
            response = api.get_jobs(wait)

            if response is None:
                log.info("Kein Kontakt zu WordPress – erneuter Versuch in %ss.", backoff)
                time.sleep(backoff)
                backoff = min(backoff * 2, Config.MAX_RETRY_DELAY)
                continue

            if response.status_code == 200:
                backoff = 1
                try:
                    jobs = response.json().get("jobs", [])
                except ValueError:
                    jobs = []

                if jobs:
                    pacer.reset()

                    for job in jobs:
                        process_job(api, mqtt_client, job, outbox, store)

                    # Gleich wieder fragen: Ein Auftrag war da, der nächste
                    # kann schon warten.
                    continue

            if response.status_code in (200, 204):
                backoff = 1
                # Nichts zu tun - die Pause wird mit jeder leeren Antwort
                # länger (IdlePacer): bis IDLE_POLL_MAX im Leerlauf, nur bis
                # BUSY_POLL_MAX, solange ein Druck läuft oder ein Auftrag
                # erwartet wird. Jeder Aufruf startet auf dem Webspace
                # WordPress komplett; im Leerlauf reicht einmal pro Minute.
                if job_expected(response, STATE.snapshot().get("gcode_state", "")):
                    pacer.maximum = max(pacer.base, float(Config.BUSY_POLL_MAX))
                else:
                    pacer.maximum = doorbell.idle_max(Config.IDLE_POLL_MAX)
                if doorbell.wait(pacer.idle()):
                    pacer.reset()
                continue

            if response.status_code == 401:
                log.error("Token abgelehnt (401). Bitte API_TOKEN in .env.bambu prüfen.")
                time.sleep(min(30, Config.MAX_RETRY_DELAY))
                continue

            if response.status_code == 429:
                pause = retry_after(response, Config.MAX_RETRY_DELAY)
                log.warning("Serverseitiges Ratenlimit erreicht – warte %ss.", pause)
                time.sleep(pause)
                continue

            if 500 <= response.status_code < 600:
                # Überlasteter Server: wirklich immer länger warten. Früher
                # wurde backoff vor dieser Stelle schon auf 1 zurückgesetzt -
                # die Bridge fragte dann gerade bei Überlast jede Sekunde.
                pause = retry_after(response, backoff)
                log.warning("Serverfehler (HTTP %s) – erneuter Versuch in %ss.", response.status_code, pause)
                time.sleep(pause)
                backoff = min(backoff * 2, Config.MAX_RETRY_DELAY)
                continue

            log.warning("Unerwarteter Status %s – erneuter Versuch in 5s.", response.status_code)
            time.sleep(5)
    finally:
        stop_event.set()
        mqtt_client.loop_stop()
        mqtt_client.disconnect()


if __name__ == "__main__":
    try:
        run()
    except KeyboardInterrupt:
        log.info("Beendet.")
