#!/usr/bin/env python3
"""
Haster/Lindenweg16 Druck-Client für den Raspberry Pi.

Fragt in Abständen (10 s, im Leerlauf bis 60 s) bei der WordPress-/
WooCommerce-Instanz nach Druckjobs und holt sie ab (DHL-Versandlabels ebenso wie Artikel-/Lagerplatz-Etiketten und
andere Etiketten aus der Druck-Warteschlange), lädt das jeweilige PDF
herunter und übergibt es unverändert (kein Skalieren, kein "fit to
page") an den Drucker. Ein Client bedient genau einen Drucker
(PRINTER_ID) – was er druckt, entscheidet allein die Warteschlange auf
der WordPress-Seite, nicht der Client.

Zwei Druckwege (PRINT_BACKEND in .env):
- "cups" (Standard): PDF per lp/CUPS an PRINTER_NAME.
- "brother_ql": Direktdruck per USB an einen Brother-QL-Etiketten-
  drucker, ohne CUPS/PPD – für Modelle wie den QL-710W, die CUPS/
  Gutenprint nicht unterstützt.

Netzwerk: Der Pi baut ausschließlich ausgehende HTTPS-Verbindungen zum
WordPress-Server auf (Pull-Client). Es wird kein eingehender Port
benötigt, keine Portfreigabe am Router, unabhängig davon, in welchem
Netzwerk der Pi gerade steht.

Aufruf:
    python3 haster_print_client.py

Mehrere Drucker am selben Pi: je Drucker eine Instanz mit eigener
Konfigurationsdatei, z. B. HASTER_ENV_FILE=/opt/haster-print/a4.env
(systemd-Vorlage haster-print@.service, siehe README "Mehrere Drucker").

Konfiguration ausschließlich über Umgebungsvariablen / .env (siehe
.env.example). Kein Konfigurationswert enthält eine lokale Adresse des
Pi selbst – ein Umzug in ein anderes Netzwerk erfordert keine Änderung
auf der WordPress-Seite.
"""

from __future__ import annotations

import logging
import os
import re
import subprocess
import sys
import threading
import time
from pathlib import Path
from typing import Optional

import requests

try:  # Nur für die Türklingel (optional) - fehlt es, wird nur nachgefragt.
    import paho.mqtt.client as _MQTT
except ImportError:  # pragma: no cover
    _MQTT = None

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


# HASTER_ENV_FILE wählt die Konfigurationsdatei (eine je Drucker-Instanz).
# Ohne Angabe gilt wie bisher die .env neben diesem Skript.
_load_dotenv(Path(os.environ.get("HASTER_ENV_FILE") or (Path(__file__).resolve().parent / ".env")))


def _env_bool(name: str, default: bool) -> bool:
    val = os.environ.get(name)
    if val is None:
        return default
    return val.strip().lower() in ("1", "true", "yes", "on")


class Config:
    """Alle Einstellungen an einer Stelle, mit sinnvollen Defaults."""

    WORDPRESS_URL = os.environ.get("WORDPRESS_URL", "").rstrip("/")
    API_TOKEN = os.environ.get("API_TOKEN", "")
    PRINTER_ID = os.environ.get("PRINTER_ID", "eg_dhl")
    PRINTER_NAME = os.environ.get("PRINTER_NAME", "DHL_PRINTER")

    # Long-Polling ist abgeschafft (Plugin 0.111.0): WordPress antwortet auf
    # GET /jobs sofort und ignoriert "wait". Früher hielt jede wartende
    # Anfrage einen PHP-Prozess bis zu 30 s fest - auf dem Shared Hosting
    # fehlten die dann den Besuchern. LONG_POLL_ENABLED=true schickt nur
    # noch wait=LONG_POLL_TIMEOUT mit (die Systemprüfung meldet das als
    # veralteten Client); die Pause zwischen den Abfragen macht der Client
    # in jedem Fall selbst.
    LONG_POLL_ENABLED = _env_bool("LONG_POLL_ENABLED", False)
    LONG_POLL_TIMEOUT = int(os.environ.get("LONG_POLL_TIMEOUT", "25"))
    REQUEST_TIMEOUT = int(os.environ.get("REQUEST_TIMEOUT", "20"))
    MAX_RETRY_DELAY = int(os.environ.get("MAX_RETRY_DELAY", "30"))
    FALLBACK_POLL_INTERVAL = int(os.environ.get("FALLBACK_POLL_INTERVAL", "10"))

    # Leerlauf: Nach jeder leeren Antwort (204) verdoppelt sich die Pause
    # bis zur nächsten Abfrage - von FALLBACK_POLL_INTERVAL (10 s) bis
    # IDLE_POLL_MAX (60 s). Nach einem Job geht es sofort wieder mit 10 s
    # los. Jeder Aufruf startet auf dem Webspace WordPress komplett.
    IDLE_POLL_MAX = int(os.environ.get("IDLE_POLL_MAX", "60"))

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

    DOWNLOAD_DIRECTORY = Path(os.environ.get("DOWNLOAD_DIRECTORY", "/var/lib/haster-print"))

    # Trockenlauf: fragt die Warteschlange ab und loggt, was gedruckt
    # würde (inkl. lp-Befehl) - claimt nichts, lädt nichts, druckt nichts
    # und ändert keinen Job. Zum Prüfen von Verbindung und Token.
    DRY_RUN = _env_bool("DRY_RUN", False)

    # Nach dem Übergeben an CUPS warten, bis der Auftrag die Warteschlange
    # verlassen hat (höchstens CUPS_JOB_TIMEOUT Sekunden). Bleibt er hängen
    # (Drucker aus, Papier leer, Queue gestoppt), wird er in CUPS
    # abgebrochen und als Fehler gemeldet - sonst käme er nach dem
    # automatischen neuen Versuch doppelt heraus.
    CUPS_WAIT_FOR_COMPLETION = _env_bool("CUPS_WAIT_FOR_COMPLETION", True)
    CUPS_JOB_TIMEOUT = int(os.environ.get("CUPS_JOB_TIMEOUT", "180"))
    CUPS_POLL_INTERVAL = float(os.environ.get("CUPS_POLL_INTERVAL", "2"))

    # Versandbogen (A4-Klebebogen mit zwei Etiketten 210 x 148 mm): Feinkorrektur,
    # falls der Drucker das Bild etwas versetzt druckt. Millimeter, positiv =
    # nach rechts bzw. unten. Gilt für Label und Lieferschein gleichermaßen.
    VERSANDBOGEN_OFFSET_X_MM = float(os.environ.get("VERSANDBOGEN_OFFSET_X_MM", "0"))
    VERSANDBOGEN_OFFSET_Y_MM = float(os.environ.get("VERSANDBOGEN_OFFSET_Y_MM", "0"))
    LOG_LEVEL = os.environ.get("LOG_LEVEL", "INFO").upper()

    API_NAMESPACE = "lw16-print-queue/v1"

    # "cups" (Standard): PDF unverändert per lp/CUPS an PRINTER_NAME.
    # "brother_ql": Direktdruck per USB an einen Brother-QL-Etiketten-
    # drucker, ohne CUPS/PPD – für Modelle, die CUPS/Gutenprint nicht
    # unterstützt (z. B. QL-710W). Siehe README, Abschnitt "Brother QL
    # über brother_ql (ohne CUPS)".
    PRINT_BACKEND = os.environ.get("PRINT_BACKEND", "cups").strip().lower()

    BROTHER_QL_MODEL = os.environ.get("BROTHER_QL_MODEL", "QL-710W")
    BROTHER_QL_LABEL = os.environ.get("BROTHER_QL_LABEL", "29x90")
    BROTHER_QL_USB_IDENTIFIER = os.environ.get(
        "BROTHER_QL_USB_IDENTIFIER", "usb://0x04f9:0x2043"
    )

    @classmethod
    def validate(cls) -> None:
        missing = [
            name
            for name, val in (
                ("WORDPRESS_URL", cls.WORDPRESS_URL),
                ("API_TOKEN", cls.API_TOKEN),
                ("PRINTER_ID", cls.PRINTER_ID),
            )
            if not val
        ]
        if missing:
            sys.exit(
                "Fehlende Konfiguration: %s. Bitte .env prüfen (siehe .env.example)."
                % ", ".join(missing)
            )


logging.basicConfig(
    level=getattr(logging, Config.LOG_LEVEL, logging.INFO),
    format="%(asctime)s %(levelname)-8s %(message)s",
)
log = logging.getLogger("haster-print")


def redact(text: str) -> str:
    """Token nie im Klartext loggen – auch nicht in einer Fehlermeldung,
    die zufällig die Autorisierungs-Kopfzeile enthält."""
    if not Config.API_TOKEN:
        return text
    return text.replace(Config.API_TOKEN, "***redacted***")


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
    Höchstens 10 Minuten."""
    try:
        value = float(response.headers.get("Retry-After", "")) if response is not None else 0.0
    except (TypeError, ValueError, AttributeError):
        value = 0.0
    return min(max(value, float(default)), 600.0)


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
                "User-Agent": "haster-print-client/1.0",
            }
        )
        self.base = f"{Config.WORDPRESS_URL}/wp-json/{Config.API_NAMESPACE}"

    def get_jobs(self, wait: int) -> Optional[requests.Response]:
        """Eine einzelne Job-Abfrage (der Server antwortet sofort). Gibt None
        bei Netzwerkfehler zurück, sonst die rohe Antwort (200 mit Jobs oder
        204 leer)."""
        try:
            return self.session.get(
                f"{self.base}/jobs",
                params={
                    "printer_id": Config.PRINTER_ID,
                    "wait": wait,
                    # Erzwingt eine je Anfrage eindeutige URL. Manche
                    # CDN-/Seiten-Caches (beobachtet: QUIC.cloud vor
                    # LiteSpeed) cachen GET-Antworten trotz
                    # Authorization-Header und ignorieren dabei sogar
                    # eigene "nie cachen"-Response-Header der API - ohne
                    # dieses Feld bekäme der Client sonst denselben
                    # eingefrorenen Zustand (z. B. dauerhaft "kein Job
                    # da") bei jeder weiteren Anfrage zurück, ganz ohne
                    # Fehlermeldung.
                    "_": int(time.time() * 1000),
                },
                timeout=Config.REQUEST_TIMEOUT,
            )
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei GET /jobs: %s", redact(str(exc)))
            return None

    def claim(self, job_id: int) -> bool:
        try:
            r = self.session.post(f"{self.base}/jobs/{job_id}/claim", timeout=15)
            return r.status_code == 200
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei claim(%s): %s", job_id, redact(str(exc)))
            return False

    def mark_printing(self, job_id: int) -> bool:
        try:
            r = self.session.post(f"{self.base}/jobs/{job_id}/printing", timeout=15)
            return r.status_code == 200
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei printing(%s): %s", job_id, redact(str(exc)))
            return False

    def complete(self, job_id: int) -> bool:
        """Darf beliebig oft wiederholt aufgerufen werden (Idempotenz)."""
        try:
            r = self.session.post(f"{self.base}/jobs/{job_id}/complete", timeout=15)
            return r.status_code == 200
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei complete(%s): %s", job_id, redact(str(exc)))
            return False

    def fail(self, job_id: int, message: str, final: bool = False) -> bool:
        """Darf beliebig oft wiederholt aufgerufen werden (Idempotenz).

        Der Server legt den Job bis zum dritten Versuch mit Pause wieder in
        die Warteschlange. ``final=True`` heißt: Ein neuer Versuch hilft
        nicht (kaputtes PDF, falsches Etikettenformat)."""
        try:
            data = {"message": message[:500]}
            if final:
                data["final"] = "1"
            r = self.session.post(
                f"{self.base}/jobs/{job_id}/failed",
                data=data,
                timeout=15,
            )
            if r.status_code == 200:
                try:
                    if r.json().get("status") == "queued":
                        log.info("Job %s kommt nach einer Pause erneut an die Reihe.", job_id)
                except ValueError:
                    pass
            return r.status_code == 200
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei failed(%s): %s", job_id, redact(str(exc)))
            return False

    def download_file(self, job_id: int, target: Path, part: str = "") -> bool:
        try:
            with self.session.get(
                f"{self.base}/jobs/{job_id}/file",
                params={"part": part} if part else None,
                timeout=30,
                stream=True,
            ) as r:
                if r.status_code != 200:
                    log.error("PDF-Download für Job %s fehlgeschlagen: HTTP %s", job_id, r.status_code)
                    return False
                target.parent.mkdir(parents=True, exist_ok=True)
                tmp = target.with_suffix(target.suffix + ".part")
                with open(tmp, "wb") as fh:
                    for chunk in r.iter_content(chunk_size=65536):
                        fh.write(chunk)
                tmp.replace(target)
                return True
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler beim PDF-Download (Job %s): %s", job_id, redact(str(exc)))
            return False


# ---------------------------------------------------------------------
# CUPS
# ---------------------------------------------------------------------


def is_a4(width_mm: int, height_mm: int) -> bool:
    """A4-Blatt (Lieferschein), hoch oder quer, ±2 mm."""
    w, h = sorted((int(width_mm), int(height_mm)))
    return abs(w - 210) <= 2 and abs(h - 297) <= 2


def cups_command(queue: str, pdf_path: Path, width_mm: int, height_mm: int) -> list[str]:
    """lp-Aufruf für einen Job.

    Etiketten: Seitengröße als Custom-Media in Punkten (1 mm = 72/25.4 pt),
    damit ein DHL-Rollenetikett 1:1 herauskommt statt auf A4 verkleinert
    zu werden. A4 (Lieferschein): benanntes Medium "A4" - das versteht
    jeder Bürodrucker-Treiber (z. B. splix für den Samsung SCX-4200),
    einseitig. In beiden Fällen ohne Skalieren.
    """
    if is_a4(width_mm, height_mm):
        options = ["media=A4", "sides=one-sided", "fit-to-page=false", "scaling=100"]
    else:
        factor = 72 / 25.4
        media = f"Custom.{round(width_mm * factor)}x{round(height_mm * factor)}"
        options = [f"media={media}", "fit-to-page=false", "scaling=100", "orientation-requested=3"]

    cmd = ["lp", "-d", queue]
    for option in options:
        cmd += ["-o", option]
    cmd.append(str(pdf_path))
    return cmd


def parse_request_id(output: str) -> str:
    """CUPS-Auftragsnummer aus der Ausgabe von lp ("request id is X (1 file(s))")."""
    match = re.search(r"request id is (\S+)", output or "")
    return match.group(1) if match else ""


def _run(cmd: list[str], timeout: int = 10) -> subprocess.CompletedProcess:
    return subprocess.run(cmd, capture_output=True, text=True, timeout=timeout, check=False)


def cups_job_pending(request_id: str, queue: str, runner=_run) -> bool:
    """Steht der Auftrag noch in der CUPS-Warteschlange (nicht abgeschlossen)?"""
    result = runner(["lpstat", "-o", queue])
    for line in (result.stdout or "").splitlines():
        parts = line.split()
        if parts and parts[0] == request_id:
            return True
    return False


def cups_printer_problem(queue: str, runner=_run) -> str:
    """Leer, wenn die Queue druckbereit ist; sonst eine kurze Beschreibung
    (gestoppt/deaktiviert, mit dem Grund, den CUPS dazu nennt)."""
    result = runner(["lpstat", "-p", queue])
    text = (result.stdout or "") + (result.stderr or "")
    first = text.strip().splitlines()[0] if text.strip() else ""
    if result.returncode != 0:
        return text.strip()[:300] or f"Drucker {queue} ist in CUPS nicht eingerichtet."
    if "disabled" in first or "deaktiviert" in first:
        reason = " ".join(line.strip() for line in text.strip().splitlines()[1:]).strip()
        return f"CUPS-Drucker {queue} ist gestoppt" + (f": {reason}" if reason else ".")
    return ""


def wait_for_cups_job(
    request_id: str,
    queue: str,
    timeout: float,
    interval: float = 2.0,
    runner=_run,
    clock=time.monotonic,
    sleep=time.sleep,
) -> tuple[bool, str]:
    """Warten, bis CUPS den Auftrag abgeschlossen hat.

    Fehler, wenn die Queue stoppt (z. B. USB-Kabel ab, Backend-Fehler)
    oder der Auftrag nach ``timeout`` Sekunden noch wartet (Drucker aus,
    Papier leer). In beiden Fällen wird der Auftrag in CUPS abgebrochen,
    damit er nach dem automatischen neuen Versuch nicht doppelt kommt.
    """
    deadline = clock() + max(1.0, float(timeout))
    while True:
        try:
            pending = cups_job_pending(request_id, queue, runner)
            problem = cups_printer_problem(queue, runner)
        except (OSError, subprocess.SubprocessError) as exc:
            return False, f"CUPS-Status nicht lesbar: {exc}"[:500]

        if not pending:
            if problem:
                return False, problem[:500]
            return True, f"CUPS-Auftrag {request_id} abgeschlossen."

        if problem or clock() >= deadline:
            try:
                runner(["cancel", request_id])
            except (OSError, subprocess.SubprocessError):
                pass
            if problem:
                return False, f"{problem} (Auftrag {request_id} abgebrochen)"[:500]
            return False, (
                f"Drucker {queue} hat den Auftrag nicht innerhalb von {int(timeout)} s "
                f"gedruckt (aus, Papier leer, Papierstau?) - Auftrag {request_id} abgebrochen."
            )

        sleep(interval)


def print_via_cups(pdf_path: Path, width_mm: int, height_mm: int) -> tuple[bool, str]:
    """PDF unskaliert an CUPS übergeben und auf das Ergebnis warten.

    Es wird bewusst kein bestimmtes Druckermodell vorausgesetzt – nur,
    dass PRINTER_NAME als CUPS-Drucker eingerichtet ist.
    """
    cmd = cups_command(Config.PRINTER_NAME, pdf_path, width_mm, height_mm)

    try:
        result = subprocess.run(
            cmd, capture_output=True, text=True, timeout=60, check=False
        )
    except FileNotFoundError:
        return False, "CUPS-Kommando 'lp' nicht gefunden – ist CUPS installiert?"
    except subprocess.TimeoutExpired:
        return False, "CUPS-Aufruf hat zu lange gedauert (Timeout)."

    if result.returncode != 0:
        message = (result.stderr or result.stdout or "unbekannter CUPS-Fehler").strip()
        return False, message[:500]

    request_id = parse_request_id(result.stdout)
    if not Config.CUPS_WAIT_FOR_COMPLETION or not request_id:
        return True, result.stdout.strip()

    return wait_for_cups_job(
        request_id,
        Config.PRINTER_NAME,
        Config.CUPS_JOB_TIMEOUT,
        Config.CUPS_POLL_INTERVAL,
    )


def cups_printer_model() -> str:
    """Freitext-Beschreibung des CUPS-Druckers, nur zur Anzeige im Admin."""
    try:
        result = subprocess.run(
            ["lpstat", "-l", "-p", Config.PRINTER_NAME],
            capture_output=True,
            text=True,
            timeout=10,
            check=False,
        )
        for line in result.stdout.splitlines():
            line = line.strip()
            if line.lower().startswith("description:"):
                return line.split(":", 1)[1].strip()
    except Exception:  # noqa: BLE001 - rein informativ, darf nie den Client stoppen
        pass
    return ""


# ---------------------------------------------------------------------
# Brother QL (Direktdruck per USB, ohne CUPS)
# ---------------------------------------------------------------------

# Bedruckbare Fläche je brother_ql-Bezeichner, in Pixeln bei 300dpi –
# direkt aus brother_ql.labels (Label.dots_printable) übernommen, NICHT
# aus der Rollenbreite/-länge in Millimetern gerechnet: Ein Etikett hat
# unbedruckbare Ränder, die brother_ql selbst kennt und die kleiner sind
# als das nominelle Rollenmass (z. B. 29×90mm-Rolle → 306×991 Punkte
# bedruckbar, nicht 343×1063 = 29mm/90mm × 300dpi/25.4). Höhe None heisst
# Endlosrolle: die Länge ist frei, brother_ql skaliert dort selbst.
#
# Bei einer Endlosrolle genügt die richtige Breite, brother_ql passt die
# Bildhöhe selbst an. Bei einem gestanzten Etikett (Höhe gesetzt)
# verlangt brother_ql dagegen exakte Pixelmasse und wirft sonst
# "Bad image dimensions" - deshalb wird unten vor dem Senden exakt auf
# dieses Mass skaliert.
_BROTHER_QL_DOTS_PRINTABLE = {
    "62x29": (696, 271),
    "29x90": (306, 991),
    "62": (696, None),
    "38": (413, None),
    "12": (106, None),
}


def _render_pdf_page(pdf_path: Path, dpi: int = 300):
    """Erste Seite des PDF als Graustufen-Bild, in der übergebenen DPI.

    Import von PyMuPDF/Pillow erst hier (nicht am Modulanfang), damit ein
    reiner CUPS-Client (PRINT_BACKEND=cups) diese Pakete gar nicht
    installiert haben muss.
    """
    import fitz  # PyMuPDF
    from PIL import Image

    doc = fitz.open(str(pdf_path))
    try:
        page = doc.load_page(0)
        zoom = dpi / 72.0  # PDF-Punkte sind 72 dpi.
        pix = page.get_pixmap(matrix=fitz.Matrix(zoom, zoom), colorspace=fitz.csGRAY)
        return Image.frombytes("L", (pix.width, pix.height), pix.samples)
    finally:
        doc.close()


def print_via_brother_ql(pdf_path: Path) -> tuple[bool, str]:
    """PDF per USB direkt an einen Brother-QL-Drucker rastern und senden.

    Umgeht CUPS/PPD komplett – nötig für Modelle, die weder von CUPS'
    "everywhere"-Treiber (nur IPP/Netzwerk) noch von Gutenprint erkannt
    werden (z. B. QL-710W). Das Etikettenformat (BROTHER_QL_LABEL) muss
    zur eingelegten Rolle passen; eine grobe Plausibilitätsprüfung
    verhindert, dass ein Label falscher Grösse (z. B. versehentlich ein
    DHL-Label auf diesem Drucker) unbemerkt schiefgeht.
    """
    try:
        image = _render_pdf_page(pdf_path)
    except Exception as exc:  # noqa: BLE001 - jede Ursache soll als Fehlermeldung zurück
        return False, f"PDF konnte nicht gerastert werden: {exc}"[:500]

    dots = _BROTHER_QL_DOTS_PRINTABLE.get(Config.BROTHER_QL_LABEL)
    if dots is None:
        return False, (
            f"Unbekanntes BROTHER_QL_LABEL '{Config.BROTHER_QL_LABEL}' – "
            "siehe README für gültige Bezeichner."
        )

    width_px, height_px = dots
    toleranz = 0.25  # Grosszügig - die Ränder sind modellabhängig unterschiedlich breit.

    if abs(image.width - width_px) > width_px * toleranz:
        return False, (
            f"Seitenbreite des Labels ({image.width}px) passt nicht zum "
            f"eingestellten Format BROTHER_QL_LABEL={Config.BROTHER_QL_LABEL} "
            f"(erwartet ca. {width_px}px) – falscher Drucker für diesen Job "
            "gewählt?"
        )

    if height_px is not None:
        if abs(image.height - height_px) > height_px * toleranz:
            return False, (
                f"Seitenhöhe des Labels ({image.height}px) passt nicht zum "
                f"eingestellten Format BROTHER_QL_LABEL={Config.BROTHER_QL_LABEL} "
                f"(erwartet ca. {height_px}px) – falscher Drucker für diesen "
                "Job gewählt?"
            )

        # Gestanztes Etikett: brother_ql verlangt exakte Pixelmasse (anders
        # als bei einer Endlosrolle, wo es selbst auf die Breite skaliert)
        # und wirft sonst "Bad image dimensions" statt zu drucken. Die
        # Plausibilitätsprüfung oben lässt Abweichungen bis 25% zu (z. B.
        # durch den unbedruckbaren Rand), das exakte Mass stellt erst
        # dieser Resize her.
        if image.size != (width_px, height_px):
            from PIL import Image

            resample = getattr(Image, "LANCZOS", None) or Image.Resampling.LANCZOS
            image = image.resize((width_px, height_px), resample)

    try:
        from brother_ql.raster import BrotherQLRaster
        from brother_ql.conversion import convert
        from brother_ql.backends.helpers import send

        qlr = BrotherQLRaster(Config.BROTHER_QL_MODEL)
        qlr.exception_on_warning = True

        instructions = convert(
            qlr=qlr,
            images=[image],
            label=Config.BROTHER_QL_LABEL,
            rotate=0,  # Das PDF liegt bereits fertig ausgerichtet vor.
            threshold=70.0,
            dither=False,
            compress=False,
            red=False,
            dpi_600=False,
            hq=True,
            cut=True,
        )

        send(
            instructions=instructions,
            printer_identifier=Config.BROTHER_QL_USB_IDENTIFIER,
            backend_identifier="pyusb",
            blocking=True,
        )
    except Exception as exc:  # noqa: BLE001 - USB-/Druckerfehler sollen als Fehlermeldung zurück
        return False, str(exc)[:500]

    return True, "brother_ql: Job gesendet."


# ---------------------------------------------------------------------
# Hauptschleife
# ---------------------------------------------------------------------


# ---------------------------------------------------------------------
# Versandbogen: Label + Lieferschein auf einem A4-Klebebogen
# ---------------------------------------------------------------------

MM = 72 / 25.4
A4_W, A4_H = 210 * MM, 297 * MM


def sheet_slots(note_pages: int, with_label: bool = True) -> list[tuple[int, int]]:
    """Wohin kommt was? Liste (Blatt, Hälfte) - Hälfte 0 oben, 1 unten.

    Erster Eintrag ist das Label (oben auf Blatt 0), danach die Seiten des
    Lieferscheins, eine je Etikett. Ein Lieferschein mit drei Seiten
    braucht so zwei Bögen: Label | S. 1 und S. 2 | S. 3.
    """
    count = note_pages + (1 if with_label else 0)
    return [(i // 2, i % 2) for i in range(count)]


def half_rect(half: int, offset_x_mm: float = 0.0, offset_y_mm: float = 0.0) -> tuple[float, float, float, float]:
    """Rechteck (x0, y0, x1, y1) in Punkten einer Bogenhälfte."""
    dx, dy = offset_x_mm * MM, offset_y_mm * MM
    top = half * A4_H / 2
    return (dx, top + dy, A4_W + dx, top + A4_H / 2 + dy)


def centered_rect(box: tuple[float, float, float, float], w: float, h: float) -> tuple[float, float, float, float]:
    """Rechteck der Größe w x h mittig in box - ohne Skalieren."""
    x0, y0, x1, y1 = box
    cx, cy = (x0 + x1) / 2, (y0 + y1) / 2
    return (cx - w / 2, cy - h / 2, cx + w / 2, cy + h / 2)


def _pymupdf():
    try:
        import pymupdf  # PyMuPDF >= 1.24
        return pymupdf
    except ImportError:
        import fitz  # ältere PyMuPDF

        return fitz


def compose_shipping_sheet(label_pdf: Path, note_pdf: Optional[Path], out_pdf: Path) -> int:
    """Label (obere Hälfte, unverkleinert, bei Bedarf gedreht) und die
    Lieferscheinseiten (je eine Etikettenhälfte) auf A4-Seiten setzen.
    Gibt die Zahl der Bögen zurück."""
    pm = _pymupdf()
    out = pm.open()
    label = pm.open(str(label_pdf))
    note = pm.open(str(note_pdf)) if note_pdf else None
    try:
        slots = sheet_slots(note.page_count if note else 0)
        sheets = max(s for s, _ in slots) + 1
        for _ in range(sheets):
            out.new_page(width=A4_W, height=A4_H)

        ox, oy = Config.VERSANDBOGEN_OFFSET_X_MM, Config.VERSANDBOGEN_OFFSET_Y_MM

        # Label: Hochformat (103 x 199 mm) quer legen, damit es in die
        # Hälfte (210 x 148 mm) passt. Nie skalieren - der Barcode muss
        # in Originalgröße bleiben.
        sheet, half = slots[0]
        lw, lh = label[0].rect.width, label[0].rect.height
        rotate = 90 if lh > lw else 0
        w, h = (lh, lw) if rotate else (lw, lh)
        box = half_rect(half, ox, oy)
        if w > box[2] - box[0] + 0.5 or h > box[3] - box[1] + 0.5:
            raise ValueError(f"Label {lw / MM:.0f} x {lh / MM:.0f} mm passt nicht auf ein Etikett 210 x 148 mm.")
        out[sheet].show_pdf_page(pm.Rect(*centered_rect(box, w, h)), label, 0, rotate=rotate)

        for page_no, (sheet, half) in enumerate(slots[1:]):
            out[sheet].show_pdf_page(pm.Rect(*half_rect(half, ox, oy)), note, page_no)

        out.save(str(out_pdf))
        return sheets
    finally:
        label.close()
        if note:
            note.close()
        out.close()


# Meldungen, bei denen ein neuer Versuch nichts ändert: Das PDF selbst
# oder das Format passt nicht. Dann gleich endgültig "Fehler".
_FINAL_MARKERS = (
    "PDF konnte nicht gerastert werden",
    "passt nicht zum eingestellten Format",
    "Unbekanntes BROTHER_QL_LABEL",
    "passt nicht auf ein Etikett",
    "Versandbogen braucht",
)


def is_final_error(message: str) -> bool:
    return any(marker in (message or "") for marker in _FINAL_MARKERS)


def describe_job(job: dict) -> str:
    art = {"delivery_note": "Lieferschein", "dhl_label": "DHL-Label", "test": "Testetikett", "versandbogen": "Versandbogen"}.get(
        job.get("source", ""), job.get("source") or "Job"
    )
    return f"{art} {job.get('id')} (Bestellung {job.get('order_id')})"


def prepare_shipping_sheet(api: ApiClient, job: dict, label_path: Path) -> tuple[bool, str]:
    """Lieferschein (falls Teil des Jobs) laden und mit dem schon geladenen
    Label zu einem A4-Bogen zusammensetzen. Ersetzt die Datei in label_path."""
    if Config.PRINT_BACKEND == "brother_ql":
        return False, "Versandbogen braucht einen A4-Drucker über CUPS, nicht brother_ql."

    note_path: Optional[Path] = None
    if "lieferschein" in (job.get("parts") or []):
        note_path = label_path.with_name(label_path.stem + "-lieferschein.pdf")
        if not api.download_file(int(job["id"]), note_path, part="lieferschein"):
            return False, "Lieferschein des Versandbogens ließ sich nicht laden."

    sheet_path = label_path.with_name(label_path.stem + "-bogen.pdf")
    try:
        sheets = compose_shipping_sheet(label_path, note_path, sheet_path)
    except ImportError:
        return False, "PyMuPDF fehlt auf dem Pi: venv/bin/pip install -r requirements-versandbogen.txt"
    except Exception as exc:  # noqa: BLE001 - jede Ursache als Fehlermeldung zurück
        return False, f"Versandbogen ließ sich nicht setzen: {exc}"[:500]

    sheet_path.replace(label_path)
    if note_path is not None:
        note_path.unlink(missing_ok=True)
    log.info("Versandbogen %s: %s Bogen.", job["id"], sheets)
    return True, ""


def process_job(api: ApiClient, job: dict) -> None:
    job_id = int(job["id"])
    filename = job.get("filename") or f"job-{job_id}.pdf"
    width_mm = int(job.get("width_mm", 103))
    height_mm = int(job.get("height_mm", 199))

    if Config.DRY_RUN:
        if Config.PRINT_BACKEND == "brother_ql":
            how = f"brother_ql {Config.BROTHER_QL_MODEL}/{Config.BROTHER_QL_LABEL}"
        else:
            how = " ".join(cups_command(Config.PRINTER_NAME, Config.DOWNLOAD_DIRECTORY / filename, width_mm, height_mm))
        log.info("TROCKENLAUF: %s würde gedruckt: %s - Job bleibt unverändert.", describe_job(job), how)
        return

    log.info("%s verfügbar – claime …", describe_job(job))

    if not api.claim(job_id):
        # Ein anderer Pi war schneller, oder der Job ist nicht mehr
        # verfügbar. Kein Fehlerzustand – einfach weiter zum nächsten Poll.
        # Kurze Pause, damit ein Job, der (aus welchem Grund auch immer,
        # z. B. einer veralteten zwischengespeicherten Serverantwort) bei
        # jedem Poll erneut als verfügbar gemeldet wird, den Server nicht
        # im Sekundenbruchteil-Takt mit Claim-Versuchen bombardiert.
        log.info("Job %s konnte nicht geclaimt werden (vermutlich schon vergeben).", job_id)
        time.sleep(2)
        return

    target = Config.DOWNLOAD_DIRECTORY / filename

    if not api.download_file(job_id, target):
        # PDF-Download fehlgeschlagen: Der Job bleibt bewusst NICHT als
        # "printed" markiert. Ein erneuter Versuch (nächster Poll, oder
        # nach Ablauf des Locks) kann ihn erneut claimen.
        log.error("PDF-Download für Job %s fehlgeschlagen – Job bleibt offen.", job_id)
        return

    if job.get("layout") == "versandbogen":
        ok, message = prepare_shipping_sheet(api, job, target)
        if not ok:
            log.error("Versandbogen %s: %s", job_id, message)
            api.fail(job_id, message, final=is_final_error(message))
            return
        width_mm, height_mm = 210, 297

    api.mark_printing(job_id)

    if Config.PRINT_BACKEND == "brother_ql":
        ok, message = print_via_brother_ql(target)
    else:
        ok, message = print_via_cups(target, width_mm, height_mm)

    if ok:
        log.info("Job %s gedruckt.", job_id)
        api.complete(job_id)
    else:
        log.error("Druck von Job %s fehlgeschlagen: %s", job_id, message)
        api.fail(job_id, message, final=is_final_error(message))


def run() -> None:
    Config.validate()
    Config.DOWNLOAD_DIRECTORY.mkdir(parents=True, exist_ok=True)

    api = ApiClient()
    backoff = 1
    pacer = IdlePacer(Config.FALLBACK_POLL_INTERVAL, Config.IDLE_POLL_MAX)
    doorbell = Doorbell(("etikett",), Config.PRINTER_ID)
    doorbell.start()

    log.info(
        "Haster-Print-Client gestartet: %s, Drucker-ID %s, Backend=%s, CUPS-Queue %s, Abfrage alle %s-%ss.",
        Config.WORDPRESS_URL,
        Config.PRINTER_ID,
        Config.PRINT_BACKEND,
        Config.PRINTER_NAME,
        Config.FALLBACK_POLL_INTERVAL,
        Config.IDLE_POLL_MAX,
    )
    if Config.DRY_RUN:
        log.warning("TROCKENLAUF (DRY_RUN=true): Es wird nichts geclaimt und nichts gedruckt.")
    if Config.LONG_POLL_ENABLED:
        log.warning(
            "LONG_POLL_ENABLED=true ist veraltet: WordPress wartet nicht mehr. "
            "Bitte in der .env auf false setzen oder die Zeile löschen."
        )

    while True:
        wait = Config.LONG_POLL_TIMEOUT if Config.LONG_POLL_ENABLED else 0
        response = api.get_jobs(wait)

        if response is None:
            # Netzwerkfehler: exponentieller Backoff, kein Datenverlust –
            # der Job bleibt in der Warteschlange, bis der Pi wieder da ist.
            log.info("Kein Kontakt zum Server – erneuter Versuch in %ss.", backoff)
            time.sleep(backoff)
            backoff = min(backoff * 2, Config.MAX_RETRY_DELAY)
            continue

        if response.status_code == 200:
            # Erfolgreiche Antwort: Backoff zurücksetzen. (Nicht schon vor
            # der Prüfung - sonst fragte der Client bei Serverfehlern im
            # Sekundentakt nach.)
            backoff = 1
            try:
                jobs = response.json().get("jobs", [])
            except ValueError:
                log.error("Antwort war kein gültiges JSON.")
                jobs = []

            if jobs:
                # Nach einem Job sofort wieder im kurzen Takt: Oft kommt das
                # nächste Etikett gleich hinterher.
                pacer.reset()

                for job in jobs:
                    process_job(api, job)

                if Config.DRY_RUN:
                    # Die Jobs bleiben liegen - nicht im Dauerfeuer nachfragen.
                    time.sleep(Config.IDLE_POLL_MAX)
                    continue

                # Gleich nachsehen, ob schon der nächste Job wartet.
                continue

        if response.status_code in (200, 204):
            backoff = 1
            # Nichts zu tun: Pause wird mit jeder leeren Antwort länger
            # (IdlePacer), bis IDLE_POLL_MAX. Der Server wartet nicht
            # (mehr) - ohne diese Pause fragte der Client im Dauerfeuer.
            pacer.maximum = doorbell.idle_max(Config.IDLE_POLL_MAX)
            if doorbell.wait(pacer.idle()):
                pacer.reset()
            continue

        if response.status_code == 401:
            log.error("Token abgelehnt (401). Bitte API_TOKEN in .env prüfen.")
            time.sleep(min(30, Config.MAX_RETRY_DELAY))
            continue

        if response.status_code == 429:
            pause = retry_after(response, Config.MAX_RETRY_DELAY)
            log.warning("Serverseitiges Ratenlimit erreicht – warte %ss.", pause)
            time.sleep(pause)
            continue

        if 500 <= response.status_code < 600:
            pause = retry_after(response, backoff)
            log.warning("Serverfehler (HTTP %s) – erneuter Versuch in %ss.", response.status_code, pause)
            time.sleep(pause)
            backoff = min(backoff * 2, Config.MAX_RETRY_DELAY)
            continue

        log.warning("Unerwarteter Status %s – erneuter Versuch in 5s.", response.status_code)
        time.sleep(5)


if __name__ == "__main__":
    try:
        run()
    except KeyboardInterrupt:
        log.info("Beendet.")
