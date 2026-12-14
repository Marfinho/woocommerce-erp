#!/usr/bin/env python3
"""
Haster/Lindenweg16 Headless-Slicing-Worker.

Holt angeordnete, aber noch ungeslicte Druckplatten (Projekt-3MF, aus der
Plattenanordnung in WordPress) über die Slicing-Warteschlange
(lw16-slicing/v1) ab, slict sie mit OrcaSlicer im CLI-Modus anhand der
hinterlegten Profile und lädt das Ergebnis zurück hoch. WordPress reiht
die fertige Druckdatei danach automatisch in die Bambu-Warteschlange ein
(siehe Nesting\\SlicingService::forward_to_bambu_queue()) - ab dort läuft
alles wie ein manuell hochgeladener Druckauftrag weiter.

Slicer-Aufruf (siehe run_slicer() und SLICER_ARGS_TEMPLATE in
.env.slicing.example): Das Muster folgt der OrcaSlicer-CLI ab Version 2.x
(https://github.com/OrcaSlicer/OrcaSlicer/wiki/cli_mode) und wurde gegen
das Verhalten von OrcaSlicer 2.4.2 abgeglichen:

  * "--load-settings printer.json;process.json" lädt Drucker- UND
    Prozessprofil (Semikolon-getrennt), "--load-filaments filament.json"
    das Filamentprofil. Ein früherer Aufruf mit "--load" scheiterte live
    mit "Invalid option --load" - dieses Flag kennt OrcaSlicer nicht.
  * "--allow-newer-file": Die zusammengesetzte Platte trägt die
    Versionskennung der Bambu-Studio-Projektdatei, aus der sie stammt.
    Ist die neuer als die OrcaSlicer-Version des Workers, bricht der
    Slicer ohne dieses Flag mit Code -24 (CLI_FILE_VERSION_NOT_SUPPORTED)
    ab - live so passiert.
  * "--outputdir": Dorthin schreibt OrcaSlicer neben der Ausgabedatei
    eine result.json mit Fehlercode und Klartext-Grund. Die wird hier
    ausgewertet, damit in WordPress ein verständlicher Fehler steht statt
    nur "run found error, return -24". Achtung: OrcaSlicer hängt
    --outputdir stumpf vor den --export-3mf-Pfad, deshalb wird dort nur
    der Dateiname übergeben, kein absoluter Pfad.
  * "--slice 1": Die Plattenanordnung legt alles auf Platte 1, und die
    Bambu-Bridge startet später genau Metadata/plate_1.gcode.
  * "--arrange 0": Die Platzierung aus der WordPress-Plattenanordnung
    bleibt, wie sie ist. Zwischenzeitlich lief der Worker mit
    "--arrange 1" (OrcaSlicer ordnet selbst an), weil die Anordnung die
    Sperrecke des Druckers nicht kannte. Das kostete aber Teile: OrcaSlicer
    ordnet nach der konvexen Hülle an - bei einer T- oder L-Form ein
    riesiges Vieleck -, ineinandergeschobene Teile passten dann nicht mehr,
    das überzählige landete neben dem Bett bzw. auf Platte 2 und wurde
    nicht mitgeslict (live: Brillenhalter, 2 geplant, 1 gedruckt).
    Inzwischen kennt die Anordnung die Sperrflächen (Nesting\\BedKeepOut,
    bed_exclude_area im ausgelieferten Druckerprofil), und
    check_plate_layout() prüft vor jedem Slicen selbst, dass sich keine
    Teile überschneiden und alle auf dem Bett außerhalb der Sperrfläche
    liegen - sonst scheitert der Auftrag mit einer klaren Meldung, statt
    still Teile wegzulassen.

Vor dem produktiven Einsatz unbedingt mit einer einzelnen, unkritischen
Platte von Hand gegenprüfen (Ergebnis-3MF in Bambu Studio öffnen und die
erzeugten Druckdaten ansehen), bevor ein automatisch geslicter Auftrag
ungeprüft auf einen echten Drucker geht.

Fragt wie die Bambu-Bridge in Abständen nach Aufträgen: 5 s, im Leerlauf
verdoppelt bis 60 s, nach einem Auftrag sofort wieder 5 s. WordPress
antwortet sofort (Long-Polling gibt es seit Plugin 0.111.0 nicht mehr).

Aufruf:
    python3 slicing_worker.py

Konfiguration ausschliesslich über Umgebungsvariablen / .env.slicing
(siehe .env.slicing.example).
"""

from __future__ import annotations

import json
import logging
import os
import re
import shlex
import shutil
import signal
import subprocess
import sys
import threading
import time
import zipfile
import xml.etree.ElementTree as ET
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


_load_dotenv(Path(__file__).resolve().parent / ".env.slicing")


def _env_bool(name: str, default: bool) -> bool:
    val = os.environ.get(name)
    if val is None:
        return default
    return val.strip().lower() in ("1", "true", "yes", "on")


# Standard-Aufrufvorlage, siehe Modulkommentar. Platzhalter:
#   {input}     absoluter Pfad der zu slicenden Projekt-3MF
#   {printer}   absoluter Pfad des Druckerprofils (JSON)
#   {process}   absoluter Pfad des Prozessprofils (JSON)
#   {filament}  absoluter Pfad des Filamentprofils (JSON)
#   {output}    DATEINAME (ohne Pfad) der Ergebnis-3MF - landet in {workdir}
#   {workdir}   absoluter Pfad des Arbeitsverzeichnisses dieses Auftrags
#   {logfile}   absoluter Pfad der Slicer-Logdatei im Arbeitsverzeichnis
# Die Vorlage wird wie eine Kommandozeile in Einzelargumente zerlegt und
# erst danach werden die Platzhalter eingesetzt - Pfade mit Leerzeichen
# bleiben dadurch ein Argument.
DEFAULT_SLICER_ARGS_TEMPLATE = (
    "{input} "
    "--load-settings {printer};{process} "
    "--load-filaments {filament} "
    "--arrange 0 "
    "--slice 1 "
    "--allow-newer-file "
    "--outputdir {workdir} "
    "--export-3mf {output} "
    "--debug 2 "
    "--logfile {logfile}"
)


class Config:
    """Alle Einstellungen an einer Stelle, mit sinnvollen Defaults."""

    WORDPRESS_URL = os.environ.get("WORDPRESS_URL", "").rstrip("/")
    API_TOKEN = os.environ.get("API_TOKEN", "")

    # Long-Polling ist abgeschafft (Plugin 0.111.0): WordPress antwortet auf
    # GET /jobs sofort und ignoriert "wait". LONG_POLL_ENABLED=true schickt
    # nur noch wait=LONG_POLL_TIMEOUT mit (die Systemprüfung meldet das als
    # veralteten Client); die Pause macht der Worker in jedem Fall selbst.
    LONG_POLL_ENABLED = _env_bool("LONG_POLL_ENABLED", False)
    LONG_POLL_TIMEOUT = int(os.environ.get("LONG_POLL_TIMEOUT", "25"))
    SHORT_POLL_WAIT = int(os.environ.get("SHORT_POLL_WAIT", "0"))
    FALLBACK_POLL_INTERVAL = int(os.environ.get("FALLBACK_POLL_INTERVAL", "5"))

    # Leerlauf: Nach jeder leeren Antwort (204) verdoppelt sich die Pause
    # bis zur nächsten Abfrage - von FALLBACK_POLL_INTERVAL bis
    # IDLE_POLL_MAX. Sobald ein Job kommt, geht es wieder schnell. Jeder
    # Aufruf startet auf dem Webspace WordPress komplett.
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

    REQUEST_TIMEOUT = int(os.environ.get("REQUEST_TIMEOUT", "35"))
    MAX_RETRY_DELAY = int(os.environ.get("MAX_RETRY_DELAY", "30"))

    DOWNLOAD_DIRECTORY = Path(os.environ.get("DOWNLOAD_DIRECTORY", "/var/lib/slicing-worker"))
    LOG_LEVEL = os.environ.get("LOG_LEVEL", "INFO").upper()

    # Pfad zum Slicer-Kommandozeilenprogramm.
    SLICER_CLI = os.environ.get("SLICER_CLI", "/usr/bin/orca-slicer")

    # Aufrufvorlage, siehe DEFAULT_SLICER_ARGS_TEMPLATE. Nur anpassen,
    # wenn eine andere OrcaSlicer-Version andere Flags braucht.
    SLICER_ARGS_TEMPLATE = os.environ.get("SLICER_ARGS_TEMPLATE", "").strip() or DEFAULT_SLICER_ARGS_TEMPLATE

    # Vor dem Slicen prüfen, dass sich die Teile der Platte nicht
    # überschneiden und auf dem Bett außerhalb der Sperrfläche liegen
    # (siehe check_plate_layout()). Nur zur Fehlersuche abschalten.
    PLATE_LAYOUT_CHECK = _env_bool("PLATE_LAYOUT_CHECK", True)

    # Wie lange ein einzelner Slice-Lauf höchstens dauern darf, bevor der
    # Worker ihn abbricht und als fehlgeschlagen meldet (Sekunden). Eine
    # sehr komplexe Mehrteile-Platte kann mehrere Minuten brauchen.
    SLICER_TIMEOUT = int(os.environ.get("SLICER_TIMEOUT", "600"))

    # Wie oft ein Download (Platte, Profile) bei Netzfehlern wiederholt
    # wird, bevor der Auftrag als fehlgeschlagen gemeldet wird.
    DOWNLOAD_ATTEMPTS = int(os.environ.get("DOWNLOAD_ATTEMPTS", "3"))

    # Arbeitsverzeichnisse erfolgreicher Aufträge werden sofort gelöscht;
    # die fehlgeschlagener Aufträge bleiben so viele Tage zur Diagnose
    # liegen (Slicer-Log, result.json, Eingabedateien). 0 = sofort löschen.
    KEEP_FAILED_JOBS_DAYS = int(os.environ.get("KEEP_FAILED_JOBS_DAYS", "7"))

    API_NAMESPACE = "lw16-slicing/v1"

    @classmethod
    def validate(cls) -> None:
        missing = [
            name
            for name, val in (
                ("WORDPRESS_URL", cls.WORDPRESS_URL),
                ("API_TOKEN", cls.API_TOKEN),
            )
            if not val
        ]
        if missing:
            sys.exit(
                "Fehlende Konfiguration: %s. Bitte .env.slicing prüfen "
                "(siehe .env.slicing.example)." % ", ".join(missing)
            )
        if not Path(cls.SLICER_CLI).is_file():
            log.warning(
                "SLICER_CLI (%s) wurde beim Start nicht gefunden - falls das kein "
                "Tippfehler ist, bitte den Pfad in .env.slicing prüfen.",
                cls.SLICER_CLI,
            )
        try:
            build_slicer_command(
                cls.SLICER_ARGS_TEMPLATE,
                cls.SLICER_CLI,
                input_path=Path("/x/in.3mf"),
                output_name="out.3mf",
                printer_json=Path("/x/printer.json"),
                filament_json=Path("/x/filament.json"),
                process_json=Path("/x/process.json"),
                work_dir=Path("/x"),
                logfile=Path("/x/slicer.log"),
            )
        except (KeyError, ValueError, IndexError) as exc:
            sys.exit(
                "SLICER_ARGS_TEMPLATE in .env.slicing ist ungültig (%s). Erlaubte "
                "Platzhalter: {input} {printer} {process} {filament} {output} "
                "{workdir} {logfile}." % exc
            )


logging.basicConfig(
    level=getattr(logging, "INFO", logging.INFO),
    format="%(asctime)s %(levelname)-8s %(message)s",
)
log = logging.getLogger("slicing-worker")
log.setLevel(getattr(logging, Config.LOG_LEVEL, logging.INFO))


def redact(text: str) -> str:
    """Token nie im Klartext loggen."""
    if not Config.API_TOKEN:
        return text
    return text.replace(Config.API_TOKEN, "***redacted***")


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
                "User-Agent": f"slicing-worker/{WORKER_VERSION}",
            }
        )
        self.base = f"{Config.WORDPRESS_URL}/wp-json/{Config.API_NAMESPACE}"

    def get_jobs(self, wait: int) -> Optional[requests.Response]:
        try:
            return self.session.get(
                f"{self.base}/jobs",
                params={"wait": wait, "_": int(time.time() * 1000)},
                timeout=Config.REQUEST_TIMEOUT,
            )
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei GET /jobs: %s", redact(str(exc)))
            return None

    def _post(self, path: str, **kwargs) -> Optional[requests.Response]:
        try:
            return self.session.post(f"{self.base}/{path}", timeout=kwargs.pop("timeout", 15), **kwargs)
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei POST %s: %s", path, redact(str(exc)))
            return None

    def claim(self, job_id: int) -> bool:
        r = self._post(f"jobs/{job_id}/claim")
        return r is not None and r.status_code == 200

    def mark_slicing(self, job_id: int) -> None:
        self._post(f"jobs/{job_id}/slicing")

    def complete(self, job_id: int, result_path: Path) -> bool:
        try:
            with open(result_path, "rb") as fh:
                r = self.session.post(
                    f"{self.base}/jobs/{job_id}/complete",
                    files={"datei": (result_path.name, fh, "model/3mf")},
                    timeout=120,
                )
            if r.status_code != 200:
                log.error("complete(%s) abgelehnt: HTTP %s %s", job_id, r.status_code, redact(r.text[:300]))
            return r.status_code == 200
        except (requests.RequestException, OSError) as exc:
            log.warning("Netzwerkfehler bei complete(%s): %s", job_id, redact(str(exc)))
            return False

    def fail(self, job_id: int, message: str) -> bool:
        WORKER_STATE["last_error"] = f"Auftrag {job_id}: {message}"
        WORKER_STATE["last_error_at"] = int(time.time())
        r = self._post(f"jobs/{job_id}/failed", data={"message": message[:1000]})
        return r is not None and r.status_code == 200

    def download_file(self, url: str, target: Path) -> bool:
        try:
            with self.session.get(url, timeout=60, stream=True) as r:
                if r.status_code != 200:
                    log.error("Download von %s fehlgeschlagen: HTTP %s", url, r.status_code)
                    return False
                target.parent.mkdir(parents=True, exist_ok=True)
                tmp = target.with_suffix(target.suffix + ".part")
                with open(tmp, "wb") as fh:
                    for chunk in r.iter_content(chunk_size=262144):
                        fh.write(chunk)
                tmp.replace(target)
                return True
        except (requests.RequestException, OSError) as exc:
            log.warning("Netzwerkfehler beim Download (%s): %s", url, redact(str(exc)))
            return False

    def download_with_retry(self, url: str, target: Path) -> bool:
        """Download mit einigen Wiederholungen - ein kurzer Netz-Schluckauf
        soll nicht gleich den ganzen Auftrag kosten."""
        attempts = max(1, Config.DOWNLOAD_ATTEMPTS)
        for attempt in range(1, attempts + 1):
            if self.download_file(url, target):
                return True
            if attempt < attempts:
                time.sleep(3 * attempt)
        return False

    def download_job_file(self, job_id: int, target: Path) -> bool:
        return self.download_with_retry(f"{self.base}/jobs/{job_id}/file", target)

    def download_profile(self, job_id: int, kind: str, target: Path) -> bool:
        return self.download_with_retry(f"{self.base}/jobs/{job_id}/profile/{kind}", target)


# ---------------------------------------------------------------------
# Profile auflösen
# ---------------------------------------------------------------------
#
# Ein aus OrcaSlicer/Bambu Studio exportiertes Benutzerprofil ist meist nur
# eine Differenzdatei: "from": "User", "inherits": "<Systemprofil>" und die
# paar geänderten Werte. Der OrcaSlicer-CLI löst so ein "inherits" NUR auf,
# wenn die Datei in seinem eigenen Profilverzeichnis liegt - eine lose
# übergebene Datei lehnt er mit "Preset was not found in the loaded bundle"
# ab (Rückgabecode -5, live so passiert). Ein aufgelöstes Profil OHNE
# "inherits" und mit "from": "User" scheitert danach an der
# Kompatibilitätsprüfung (-17), weil der CLI den Systemnamen des Druckers
# gegen die Liste "compatible_printers" des Prozessprofils vergleicht und
# ein Benutzerprofil ohne "inherits" keinen Systemnamen hat.
#
# Deshalb macht der Worker es so, wie OrcaSlicer seine Herstellerprofile
# liest: Er löst die Vererbungskette gegen die in der AppImage mitgelieferten
# Systemprofile (resources/profiles/<Hersteller>/...) selbst auf, schreibt je
# Auftrag ein kleines eigenes Herstellerpaket (Manifest LW16.json plus
# machine/filament/process-Dateien mit "from": "system", ohne "inherits")
# und trägt den Druckernamen in "compatible_printers" von Filament- und
# Prozessprofil ein. Schlüssel, die die OrcaSlicer-Version im Worker nicht
# kennt, verwirft der CLI beim Laden von selbst.

PROFILE_TYPES = {
    "machine": ("machine_list", "printer"),
    "filament": ("filament_list", "filament"),
    "process": ("process_list", "process"),
}
META_KEYS = ("inherits", "instantiation", "from", "type", "name", "version")


def find_profiles_dir() -> Optional[Path]:
    """Verzeichnis mit den Herstellerpaketen (BBL.json, BBL/...) finden."""
    candidates = []
    if os.environ.get("ORCA_PROFILES_DIR"):
        candidates.append(Path(os.environ["ORCA_PROFILES_DIR"]))
    candidates += [
        Path("/opt/orca-profiles"),
        Path("/opt/orcaslicer/resources/profiles"),
        Path("/opt/orcaslicer/usr/resources/profiles"),
        Path("/opt/orcaslicer/usr/share/OrcaSlicer/profiles"),
    ]
    try:
        cli = Path(Config.SLICER_CLI).resolve()
        candidates.append(cli.parent.parent / "resources" / "profiles")
    except OSError:
        pass
    for path in candidates:
        if path.is_dir() and any(path.glob("*.json")):
            return path
    return None


def load_vendor_index(profiles_dir: Path) -> dict:
    """Profilname -> Datei, je Typ, über alle Herstellermanifeste."""
    index = {"machine": {}, "filament": {}, "process": {}, "machine_model": {}}
    manifests = sorted(profiles_dir.glob("*.json"), key=lambda p: (p.stem == "OrcaFilamentLibrary", p.name))
    for manifest in manifests:
        try:
            data = json.loads(manifest.read_text(encoding="utf-8", errors="replace"))
        except (OSError, ValueError):
            continue
        if not isinstance(data, dict):
            continue
        vendor_dir = profiles_dir / manifest.stem
        lists = {"machine": "machine_list", "filament": "filament_list", "process": "process_list", "machine_model": "machine_model_list"}
        for kind, list_key in lists.items():
            for entry in data.get(list_key, []) or []:
                if isinstance(entry, dict) and entry.get("name") and entry.get("sub_path"):
                    index[kind].setdefault(entry["name"], vendor_dir / entry["sub_path"])
    return index


def _read_json(path: Path) -> dict:
    data = json.loads(path.read_text(encoding="utf-8", errors="replace"))
    if not isinstance(data, dict):
        raise ValueError(f"{path.name}: kein JSON-Objekt")
    return data


def flatten_profile(user_json: dict, kind: str, index: dict) -> dict:
    """Vererbungskette eines Profils auflösen: Wurzel zuerst, jede Ebene
    überschreibt die Werte der vorigen (dieselbe Regel wie OrcaSlicers
    PresetBundle::load_vendor_preset)."""
    chain = [user_json]
    seen = {user_json.get("name", "")}
    parent = user_json.get("inherits", "")
    while parent:
        if parent in seen:
            raise ValueError(f"Vererbungsschleife bei '{parent}'")
        seen.add(parent)
        path = index[kind].get(parent)
        if path is None or not path.is_file():
            # Vertauschte Dateien erkennen: Ein exportiertes Benutzerprofil
            # traegt oft keinen "type"-Schluessel, das Elternprofil verraet
            # aber, was es ist.
            for other_kind, other_index in index.items():
                if other_kind != kind and other_kind in PROFILE_TYPES and parent in other_index:
                    raise ValueError(
                        f"als {PROFILE_TYPES[kind][1]}-Profil wurde ein {PROFILE_TYPES[other_kind][1]}-Profil "
                        f"hochgeladen (es erbt von '{parent}') - Drucker-, Filament- und Prozessdatei vertauscht?"
                    )
            raise ValueError(
                f"das {PROFILE_TYPES[kind][1]}-Profil erbt von '{parent}', dieses Systemprofil "
                "kennt die OrcaSlicer-Version im Worker nicht (Profil in OrcaSlicer neu "
                "exportieren oder Worker mit neuerer OrcaSlicer-Version bauen)"
            )
        node = _read_json(path)
        chain.append(node)
        parent = node.get("inherits", "")

    merged: dict = {}
    for level in reversed(chain):
        for key, value in level.items():
            if key in ("inherits", "instantiation"):
                continue
            merged[key] = value

    merged["type"] = kind
    merged["name"] = user_json.get("name") or merged.get("name") or PROFILE_TYPES[kind][1]
    merged["from"] = "system"
    merged["instantiation"] = "true"
    merged.pop("inherits", None)
    return merged


def prepare_profile_bundle(work_dir: Path, printer_json: Path, filament_json: Path, process_json: Path) -> tuple[Path, Path, Path]:
    """Die drei hochgeladenen Profile in ein eigenes Herstellerpaket im
    Arbeitsverzeichnis umsetzen (siehe Abschnittskommentar). Liefert die
    Pfade, die an --load-settings/--load-filaments gehen."""
    sources = {"machine": printer_json, "filament": filament_json, "process": process_json}
    raw = {}
    for kind, path in sources.items():
        try:
            raw[kind] = _read_json(path)
        except (OSError, ValueError) as exc:
            raise ValueError(f"{PROFILE_TYPES[kind][1]}-Profil ist kein lesbares JSON: {exc}") from exc
        declared = str(raw[kind].get("type") or "").lower()
        if declared and declared != kind:
            raise ValueError(
                f"als {PROFILE_TYPES[kind][1]}-Profil wurde eine Datei vom Typ '{declared}' hochgeladen "
                "(Drucker-, Filament- und Prozessprofil vertauscht?)"
            )

    needs_resolve = any(r.get("inherits") for r in raw.values())
    index = None
    if needs_resolve:
        profiles_dir = find_profiles_dir()
        if profiles_dir is None:
            raise ValueError(
                "die Profile erben von OrcaSlicer-Systemprofilen, aber das Profilverzeichnis "
                "der OrcaSlicer-Installation wurde nicht gefunden (ORCA_PROFILES_DIR in .env.slicing setzen)"
            )
        index = load_vendor_index(profiles_dir)
        log.info("Löse Profil-Vererbung gegen %s auf.", profiles_dir)

    flat = {}
    for kind, data in raw.items():
        flat[kind] = flatten_profile(data, kind, index) if index is not None else dict(data)
        if index is None:
            flat[kind].setdefault("type", kind)

    printer_name = str(flat["machine"].get("name") or "printer")
    for kind in ("filament", "process"):
        existing = flat[kind].get("compatible_printers") or []
        if not isinstance(existing, list):
            existing = [str(existing)]
        flat[kind]["compatible_printers"] = list(dict.fromkeys([str(p) for p in existing] + [printer_name]))

    machine = flat["machine"]
    if not machine.get("printer_variant"):
        nozzles = machine.get("nozzle_diameter") or []
        machine["printer_variant"] = str(nozzles[0]) if isinstance(nozzles, list) and nozzles else "0.4"
    model_name = str(machine.get("printer_model") or "")
    if not model_name:
        model_name = printer_name
        machine["printer_model"] = model_name

    bundle_root = work_dir / "profiles"
    vendor = "LW16"
    vendor_dir = bundle_root / vendor
    for sub in ("machine", "filament", "process"):
        (vendor_dir / sub).mkdir(parents=True, exist_ok=True)

    model = None
    if index is not None and index["machine_model"].get(model_name) and index["machine_model"][model_name].is_file():
        try:
            model = _read_json(index["machine_model"][model_name])
        except (OSError, ValueError):
            model = None
    if model is None:
        model = {
            "type": "machine_model",
            "name": model_name,
            "model_id": model_name,
            "nozzle_diameter": str(machine["printer_variant"]),
            "machine_tech": "FFF",
            "family": vendor,
        }
    # Der Lader prüft, dass die Düsenvariante des Druckers zum Modell passt.
    variants = [v for v in str(model.get("nozzle_diameter", "")).split(";") if v]
    if str(machine["printer_variant"]) not in variants:
        variants.append(str(machine["printer_variant"]))
    model["nozzle_diameter"] = ";".join(variants)

    files = {
        "model": vendor_dir / "machine" / "model.json",
        "machine": vendor_dir / "machine" / "printer.json",
        "filament": vendor_dir / "filament" / "filament.json",
        "process": vendor_dir / "process" / "process.json",
    }
    files["model"].write_text(json.dumps(model, ensure_ascii=False, indent=1), encoding="utf-8")
    for kind in ("machine", "filament", "process"):
        files[kind].write_text(json.dumps(flat[kind], ensure_ascii=False, indent=1), encoding="utf-8")

    manifest = {
        "name": "Lindenweg16",
        "version": "01.00.00.00",
        "description": "Vom Slicing-Worker je Auftrag erzeugtes Profilpaket",
        "machine_model_list": [{"name": model_name, "sub_path": "machine/model.json"}],
        "machine_list": [{"name": printer_name, "sub_path": "machine/printer.json"}],
        "filament_list": [{"name": str(flat["filament"].get("name") or "filament"), "sub_path": "filament/filament.json"}],
        "process_list": [{"name": str(flat["process"].get("name") or "process"), "sub_path": "process/process.json"}],
    }
    (bundle_root / f"{vendor}.json").write_text(json.dumps(manifest, ensure_ascii=False, indent=1), encoding="utf-8")

    return files["machine"], files["filament"], files["process"]


# Schluessel aus Metadata/project_settings.config der Platte, die keinem
# Profil zugeordnet sind, aber zum Projekt gehoeren und erhalten bleiben
# muessen (Betttyp, Filamentfarben und -zuordnung, Spuelvolumen,
# Wischturmposition, Presetnamen).
PROJECT_LEVEL_KEYS = frozenset({
    "curr_bed_type", "filament_colour", "filament_map", "filament_map_mode", "filament_self_index",
    "filament_ids", "flush_volumes_matrix", "flush_volumes_vector", "flush_multiplier",
    "wipe_tower_x", "wipe_tower_y", "printer_settings_id", "print_settings_id",
    "filament_settings_id", "inherits_group", "different_settings_to_system",
    "version", "from", "name", "is_custom_defined",
    "first_layer_print_sequence", "other_layers_print_sequence", "other_layers_print_sequence_nums",
})
PROJECT_CONFIG_ENTRY = "Metadata/project_settings.config"

# Diese drei PROJECT_LEVEL_KEYS sind selbst wieder pro-AMS-Filament-Slot-Listen
# (welcher Slot welches Filament/welche Farbe hat) - stehen aber nicht in
# printer.json/filament.json/process.json und werden deshalb von der
# Profil-Ueberschreibung in sanitize_project_config() gar nicht erst
# beruehrt. Bei einer aus einem mehrfarbigen Projekt stammenden Platte, die
# jetzt nur noch ein Filament laedt, muessen sie trotzdem auf genau einen
# Eintrag eingedampft werden - sonst bleibt z. B. filament_map=[1,2,3,4,5]
# stehen und der Slicer/Drucker erwartet eine AMS-Zuordnungstabelle mit
# fuenf Slots statt einem.
PER_FILAMENT_LIST_KEYS = ("filament_map", "filament_ids", "filament_colour")

# Reine Bookkeeping-/Identitaetsfelder DES PROFILS (nicht der eigentlichen
# Druckeinstellungen) - stehen in printer.json/filament.json/process.json,
# kommen aber in project_settings.config von Haus aus nicht vor (live
# geprueft). Sollen nicht als vermeintlich neue Projekteinstellung landen.
PROFILE_BOOKKEEPING_KEYS = frozenset({"type", "instantiation", "setting_id"})


def sanitize_project_config(input_path: Path, profile_paths: tuple[Path, ...]) -> list[str]:
    """Metadata/project_settings.config der Platte auf die Schluessel der
    drei Profile plus PROJECT_LEVEL_KEYS eindampfen.

    Die zusammengesetzte Platte traegt die Projekteinstellungen der
    Bambu-Studio-Datei, aus der das erste Bauteil stammt - komplett, mit
    allen Werten jener (oft neueren) Studio-Version. Beim Slicen ueberschreibt
    der CLI davon nur die Schluessel, die in den geladenen Profilen
    vorkommen; der Rest bleibt stehen und geht durch validate(). Live so
    gescheitert: Bambu Studio 2.5 schreibt "-1" (= automatisch) fuer
    raft_first_layer_expansion und tree_support_wall_count, OrcaSlicer 2.4.2
    erlaubt dort nur >= 0 (Code -18). Alles, was kein Profil setzt, soll
    deshalb aus dem Standard der installierten OrcaSlicer-Version kommen -
    das ist auch, was die GUI bei "neues Projekt mit diesen Profilen" taete.

    Jeder aus einem der drei Profile stammende Schluessel wird mit dem
    Wert AUS DEM PROFIL ueberschrieben, statt den (moeglicherweise
    veralteten) Wert aus der Projektdatei nur zu uebernehmen. Bambu Studio
    spiegelt praktisch jede Filamentprofil-Einstellung (Betttemperatur,
    Duesentemperatur, Filamenttyp, Luefterkurven, ...) als Liste mit
    einem Eintrag je frueher verwendetem AMS-Filament-Slot in der
    Projektdatei - stammt die Platte aus einem mehrfarbigen Projekt,
    bleiben dort mehrere, teils widerspruechliche Werte stehen (live so
    gefunden: hot_plate_temp=[60,55,55,55,90], gemischt PLA/ABS, bei
    nozzle_temperature sogar zehn statt fuenf Eintraege - pro
    Duesen-Variante verdoppelt). Nur das erste Element dieser Listen zu
    uebernehmen waere selbst dann noch geraten (stimmt zufaellig, wenn
    Slot 0 historisch das gewuenschte Material war) UND riskant fuers
    Erraten anhand der Listenlaenge (z. B. printable_area/
    print_compatible_printers sind ebenfalls Listen mit mehreren
    Eintraegen, haben aber nichts mit der Filamentanzahl zu tun - blind
    kuerzen wuerde dort die Druckbett-Geometrie zerstoeren). Stattdessen:
    jeder Schluessel, den eines der drei geladenen Profile selbst setzt,
    ist per Definition schon korrekt fuer genau dieses eine Filament -
    diesen Wert direkt uebernehmen macht Raten ueberfluessig.
    Reihenfolge printer -> filament -> process, damit bei (unerwarteter)
    Ueberschneidung das speziellste Profil zuletzt gewinnt. Ausnahme:
    PROJECT_LEVEL_KEYS gewinnt IMMER, auch wenn ein Profil zufaellig
    denselben Schluesselnamen fuer etwas anderes benutzt - live so
    gefunden: printer.json/filament.json/process.json tragen alle drei
    ein eigenes "version" (die Presetschema-Version des Profils, z. B.
    "2.5.0.14") sowie "name" und "from", was mit der gleichnamigen
    Projekteinstellung (Studio-/OrcaSlicer-Version der 3MF-Datei selbst)
    nichts zu tun hat - ungeprueft uebernommen fuehrte das zu einer
    Platte mit falscher Dateiversion, die OrcaSlicer nicht mehr parsen
    konnte (Fehler -6, std::bad_alloc beim Einlesen).

    Liefert die entfernten Schluessel (fuer das Log)."""
    import tempfile
    import zipfile

    profile_data: dict = {}
    for path in profile_paths:
        try:
            profile_data.update(_read_json(path))
        except (OSError, ValueError):
            pass
    allowed = set(PROJECT_LEVEL_KEYS) | set(profile_data.keys())

    try:
        with zipfile.ZipFile(input_path) as zin:
            names = zin.namelist()
            if PROJECT_CONFIG_ENTRY not in names:
                return []
            try:
                config = json.loads(zin.read(PROJECT_CONFIG_ENTRY).decode("utf-8", errors="replace"))
            except ValueError:
                return []
            if not isinstance(config, dict):
                return []
            dropped = sorted(k for k in config if k not in allowed)
            cleaned = {k: v for k, v in config.items() if k in PROJECT_LEVEL_KEYS}

            truncated = []
            for key in PER_FILAMENT_LIST_KEYS:
                value = cleaned.get(key)
                if isinstance(value, list) and len(value) > 1:
                    cleaned[key] = value[:1]
                    truncated.append(key)

            # PROJECT_LEVEL_KEYS gewinnt IMMER, auch wenn ein Profil zufaellig
            # denselben Schluesselnamen fuer etwas voelling anderes benutzt.
            # Live so gefunden: printer.json/filament.json/process.json tragen
            # alle drei ein eigenes "version" (die Bambu-Studio-Presetschema-
            # Version des PROFILS, z. B. "2.5.0.14") sowie "name" und "from" -
            # das hat nichts mit der gleichnamigen Projekteinstellung zu tun
            # (project_settings.config "version" ist die Studio-/OrcaSlicer-
            # Version, MIT der die 3MF geschrieben wurde; deswegen gibt es
            # ueberhaupt "--allow-newer-file"). Ungeprueft uebernommen fuehrte
            # das dazu, dass die Platte eine falsche Dateiversion trug und
            # OrcaSlicer die 3MF gar nicht mehr parsen konnte (Fehler -6,
            # std::bad_alloc beim Einlesen).
            overwritten = sorted(
                k for k, v in profile_data.items()
                if k not in PROJECT_LEVEL_KEYS and k not in PROFILE_BOOKKEEPING_KEYS and config.get(k) != v
            )
            for key, value in profile_data.items():
                if key not in PROJECT_LEVEL_KEYS and key not in PROFILE_BOOKKEEPING_KEYS:
                    cleaned[key] = value

            if not dropped and not overwritten and not truncated:
                return []

            if truncated:
                log.info(
                    "Projekteinstellungen der Platte: AMS-Zuordnung %s auf ein Filament eingedampft (Platte stammte aus einem mehrfarbigen Projekt).",
                    ", ".join(truncated),
                )

            if overwritten:
                log.info(
                    "Projekteinstellungen der Platte: %d Einstellung(en) durch die geladenen Profile ersetzt (waren fuer mehrere Filamente/eine andere Version gedacht), u. a. %s%s.",
                    len(overwritten),
                    ", ".join(overwritten[:12]),
                    ", …" if len(overwritten) > 12 else "",
                )

            tmp_fd, tmp_name = tempfile.mkstemp(prefix="plate-", suffix=".3mf", dir=str(input_path.parent))
            os.close(tmp_fd)
            with zipfile.ZipFile(tmp_name, "w", zipfile.ZIP_DEFLATED) as zout:
                for item in zin.infolist():
                    if item.filename == PROJECT_CONFIG_ENTRY:
                        zout.writestr(item, json.dumps(cleaned, ensure_ascii=False, indent=4))
                    else:
                        zout.writestr(item, zin.read(item.filename))
        Path(tmp_name).replace(input_path)
        return dropped
    except (OSError, zipfile.BadZipFile) as exc:
        log.warning("Projekteinstellungen der Platte konnten nicht bereinigt werden: %s", exc)
        return []


MODEL_CONFIG_ENTRY = "Metadata/model_settings.config"


def sanitize_model_settings(input_path: Path) -> int:
    """Metadata/model_settings.config auf ein einziges Filament eindampfen
    - das Gegenstueck zu sanitize_project_config() fuer die Objekt-Ebene.

    Ein <object>/<part> traegt dort ein eigenes "extruder"-Metadata (z. B.
    value="3"), wenn das Bauteil im Original-Bambu-Studio-Projekt einem
    bestimmten AMS-Filament-Slot zugewiesen war. Bleibt das stehen,
    waehrend das Projekt jetzt (siehe sanitize_project_config()) nur noch
    ein Filament kennt, verweist das Bauteil auf einen nicht existenten
    Extruder - live so beobachtet: viele "variant index out of range"-
    Warnungen beim Laden, gefolgt von std::bad_alloc beim eigentlichen
    Slicen (OrcaSlicer 2.4.2 verkraftet dieses Missverhaeltnis offenbar
    nicht). Alle extruder-Werte auf "1" setzen; die Platten-weiten
    "filament_maps"/"filament_volume_maps" (ein Wert je Filament-Slot,
    leerzeichengetrennt) ebenso auf ihren ersten Wert eindampfen.

    Liefert die Anzahl geaenderter Werte (0 = nichts zu tun, Datei bleibt
    unangetastet)."""
    import tempfile
    import xml.etree.ElementTree as ET
    import zipfile

    try:
        with zipfile.ZipFile(input_path) as zin:
            if MODEL_CONFIG_ENTRY not in zin.namelist():
                return 0
            xml_bytes = zin.read(MODEL_CONFIG_ENTRY)
    except (OSError, zipfile.BadZipFile) as exc:
        log.warning("Metadata/model_settings.config konnte nicht gelesen werden: %s", exc)
        return 0

    try:
        root = ET.fromstring(xml_bytes)
    except ET.ParseError as exc:
        log.warning("Metadata/model_settings.config ist kein gueltiges XML: %s", exc)
        return 0

    changed = 0
    for metadata in root.iter("metadata"):
        key = metadata.get("key")
        value = metadata.get("value")
        if value is None:
            continue
        if key == "extruder" and value != "1":
            metadata.set("value", "1")
            changed += 1
        elif key in ("filament_maps", "filament_volume_maps"):
            first = value.split()[:1]
            eingedampft = first[0] if first else value
            if eingedampft != value:
                metadata.set("value", eingedampft)
                changed += 1

    if not changed:
        return 0

    log.info(
        "Metadata/model_settings.config: %d Extruder-/Filament-Zuordnung(en) auf Filament 1 eingedampft.",
        changed,
    )

    tmp_fd, tmp_name = tempfile.mkstemp(prefix="plate-", suffix=".3mf", dir=str(input_path.parent))
    os.close(tmp_fd)
    try:
        with zipfile.ZipFile(input_path) as zin, zipfile.ZipFile(tmp_name, "w", zipfile.ZIP_DEFLATED) as zout:
            for item in zin.infolist():
                if item.filename == MODEL_CONFIG_ENTRY:
                    zout.writestr(item, ET.tostring(root, encoding="unicode", xml_declaration=True))
                else:
                    zout.writestr(item, zin.read(item.filename))
        Path(tmp_name).replace(input_path)
    except (OSError, zipfile.BadZipFile) as exc:
        log.warning("Metadata/model_settings.config konnte nicht geschrieben werden: %s", exc)
        try:
            os.unlink(tmp_name)
        except OSError:
            pass
        return 0

    return changed


# ---------------------------------------------------------------------
# Slicer-Aufruf
# ---------------------------------------------------------------------

# Rückgabecodes der OrcaSlicer-CLI (src/libslic3r/Utils.hpp, CLI_*) mit
# einer Erklärung, die dem Bediener in WordPress weiterhilft. Nicht
# aufgeführte Codes werden nur mit Nummer und dem englischen Klartext
# aus result.json gemeldet.
ORCA_EXIT_HINTS = {
    -1: "Slicer-Umgebung konnte nicht eingerichtet werden (Anzeige/OpenGL im Container prüfen)",
    -2: "ungültige Aufrufparameter - SLICER_ARGS_TEMPLATE passt nicht zur installierten OrcaSlicer-Version",
    -3: "Eingabedatei nicht gefunden",
    -5: "eines der drei Profile (Drucker/Filament/Prozess) ist ungültig oder kann nicht aufgelöst werden - Profil in OrcaSlicer neu exportieren",
    -6: "die Projekt-3MF der Platte lässt sich nicht lesen",
    -7: "Profil ist kein FDM-Profil",
    -13: "Ergebnis-3MF konnte nicht geschrieben werden",
    -14: "Speicher reicht nicht (Geometrie zu fein aufgelöst)",
    -15: "Druckerwechsel wird für diese 3MF nicht unterstützt",
    -16: "Druckerprofil passt nicht zur 3MF",
    -17: "Prozessprofil passt nicht zum Druckerprofil",
    -18: "ungültige Parameterwerte in der 3MF",
    -20: "Druckbett des Druckerprofils ist kleiner als das der Platte",
    -21: "automatisches Anordnen fehlgeschlagen",
    -24: "3MF stammt aus einer neueren Bambu-Studio-/OrcaSlicer-Version - '--allow-newer-file' fehlt im Aufruf",
    -50: "Platte ist leer oder ein Bauteil liegt nicht vollständig im Druckraum (Druckbettmass des Druckers und Sicherheitsabstand prüfen)",
    -51: "ungültige Slicing-Parameter im Profil",
    -52: "Bauteil ragt über den Druckbettrand hinaus",
    -58: "Slicen hat das Zeitlimit des Slicers überschritten",
    -59: "zu viele Dreiecke auf der Platte (Geometrie vereinfachen)",
    -61: "Filamentprofil passt nicht zum Druckbett-Typ",
    -62: "Filamente mit unverträglichen Temperaturen",
    -63: "Kollision bei sequenziellem Druck",
    -64: "Kollision im Layer-Druck",
    -66: "Filamente konnten nicht zugeordnet werden",
    -100: "Fehler beim Slicen",
    -101: "G-Code-Pfadkonflikte erkannt",
    -102: "G-Code-Pfad im nicht bedruckbaren Bereich",
}


# ---------------------------------------------------------------------
# Plattenanordnung vor dem Slicen prüfen
# ---------------------------------------------------------------------

NS_CORE = "{http://schemas.microsoft.com/3dmanufacturing/core/2015/02}"
NS_PROD = "{http://schemas.microsoft.com/3dmanufacturing/production/2015/06}"
IDENTITAET = [1.0, 0, 0, 0, 1.0, 0, 0, 0, 1.0, 0, 0, 0]


def parse_transform(text: str) -> list:
    """3MF-Transformation ("m00 m01 m02 m10 m11 m12 m20 m21 m22 tx ty tz",
    Zeilenvektor-Konvention) als Liste; leer/kaputt = Identität."""
    try:
        werte = [float(v) for v in str(text or "").split()]
    except ValueError:
        return list(IDENTITAET)
    return werte if len(werte) == 12 else list(IDENTITAET)


def combine_transforms(innen: list, aussen: list) -> list:
    """Erst innen, dann aussen anwenden."""
    a, b = innen, aussen
    r = [0.0] * 12
    for row in range(3):
        for col in range(3):
            r[row * 3 + col] = sum(a[row * 3 + k] * b[k * 3 + col] for k in range(3))
    for col in range(3):
        r[9 + col] = sum(a[9 + k] * b[k * 3 + col] for k in range(3)) + b[9 + col]
    return r


def _objects_of(zf: zipfile.ZipFile, path: str, cache: dict) -> dict:
    """Objekte einer Modelldatei: id -> ("mesh", Punkte, Dreiecke) oder
    ("components", [(Pfad, objectid, Transformation), ...])."""
    if path in cache:
        return cache[path]
    objekte: dict = {}
    try:
        root = ET.fromstring(zf.read(path.lstrip("/")))
    except (KeyError, ET.ParseError):
        cache[path] = objekte
        return objekte
    for obj in root.iter(NS_CORE + "object"):
        oid = obj.get("id")
        mesh = obj.find(NS_CORE + "mesh")
        if mesh is not None:
            punkte = [(float(v.get("x", 0)), float(v.get("y", 0)), float(v.get("z", 0))) for v in mesh.iter(NS_CORE + "vertex")]
            dreiecke = [(int(t.get("v1", 0)), int(t.get("v2", 0)), int(t.get("v3", 0))) for t in mesh.iter(NS_CORE + "triangle")]
            objekte[oid] = ("mesh", punkte, dreiecke)
            continue
        teile = []
        for comp in obj.iter(NS_CORE + "component"):
            teile.append((comp.get(NS_PROD + "path") or path, comp.get("objectid"), parse_transform(comp.get("transform"))))
        objekte[oid] = ("components", teile)
    cache[path] = objekte
    return objekte


def _meshes_of(zf: zipfile.ZipFile, path: str, oid: str, transform: list, cache: dict, tiefe: int = 0) -> list:
    """Alle Netze eines Objekts samt aufgelöster Gesamt-Transformation."""
    if tiefe > 5:
        return []
    eintrag = _objects_of(zf, path, cache).get(oid)
    if not eintrag:
        return []
    if eintrag[0] == "mesh":
        return [(eintrag[1], eintrag[2], transform)]
    netze = []
    for sub_path, sub_id, sub_t in eintrag[1]:
        netze += _meshes_of(zf, sub_path, sub_id, combine_transforms(sub_t, transform), cache, tiefe + 1)
    return netze


def _raster_footprint(netze: list, zelle: float) -> set:
    """Grundriss von oben als Menge von Rasterzellen (Zellmittelpunkt liegt
    in mindestens einem Dreieck). Zwei Teile, die sich nicht überschneiden,
    teilen nie eine Zelle - ein Mittelpunkt liegt in höchstens einem Teil."""
    zellen = set()
    for punkte, dreiecke, t in netze:
        xy = [(x * t[0] + y * t[3] + z * t[6] + t[9], x * t[1] + y * t[4] + z * t[7] + t[10]) for x, y, z in punkte]
        for i1, i2, i3 in dreiecke:
            try:
                a, b, c = xy[i1], xy[i2], xy[i3]
            except IndexError:
                continue
            x0, x1 = min(a[0], b[0], c[0]), max(a[0], b[0], c[0])
            y0, y1 = min(a[1], b[1], c[1]), max(a[1], b[1], c[1])
            for gy in range(int(y0 // zelle), int(y1 // zelle) + 1):
                py = (gy + 0.5) * zelle
                for gx in range(int(x0 // zelle), int(x1 // zelle) + 1):
                    px = (gx + 0.5) * zelle
                    d1 = (px - b[0]) * (a[1] - b[1]) - (a[0] - b[0]) * (py - b[1])
                    d2 = (px - c[0]) * (b[1] - c[1]) - (b[0] - c[0]) * (py - c[1])
                    d3 = (px - a[0]) * (c[1] - a[1]) - (c[0] - a[0]) * (py - a[1])
                    if not ((d1 < 0 or d2 < 0 or d3 < 0) and (d1 > 0 or d2 > 0 or d3 > 0)):
                        zellen.add((gx, gy))
    return zellen


def plate_footprints(input_path: Path, zelle: float = 1.0) -> list:
    """Grundriss jeder Platzierung (<build><item>) der Platte."""
    cache: dict = {}
    with zipfile.ZipFile(input_path) as zf:
        try:
            root = ET.fromstring(zf.read("3D/3dmodel.model"))
        except (KeyError, ET.ParseError):
            return []
        build = root.find(NS_CORE + "build")
        if build is None:
            return []
        teile = []
        for nummer, item in enumerate(build.iter(NS_CORE + "item"), start=1):
            if item.get("printable", "1") == "0":
                continue
            netze = _meshes_of(zf, "/3D/3dmodel.model", item.get("objectid"), parse_transform(item.get("transform")), cache)
            teile.append((nummer, _raster_footprint(netze, zelle)))
        return teile


def _point_in_polygon(x: float, y: float, polygon: list) -> bool:
    innen = False
    j = len(polygon) - 1
    for i in range(len(polygon)):
        xi, yi = polygon[i]
        xj, yj = polygon[j]
        if (yi > y) != (yj > y) and x < (xj - xi) * (y - yi) / ((yj - yi) or 1e-12) + xi:
            innen = not innen
        j = i
    return innen


def _profile_polygon(werte) -> list:
    punkte = []
    for eintrag in werte or []:
        if isinstance(eintrag, str) and "x" in eintrag:
            try:
                x, y = (float(v) for v in eintrag.split("x", 1))
            except ValueError:
                continue
            punkte.append((x, y))
    return punkte


def check_plate_layout(input_path: Path, printer_json: Path, zelle: float = 1.0) -> str:
    """Leer, wenn die Platte so geslict werden kann, sonst die Begründung.

    Prüft je Teil, dass es ganz im druckbaren Bereich (printable_area) und
    außerhalb der Sperrfläche (bed_exclude_area) liegt, und dass sich keine
    zwei Teile überschneiden. Lässt sich die Platte nicht auswerten, wird
    nicht blockiert (leere Rückgabe) - OrcaSlicer lehnt dann selbst ab, was
    außerhalb des Betts liegt.
    """
    try:
        teile = plate_footprints(input_path, zelle)
    except (OSError, zipfile.BadZipFile, ValueError) as exc:
        log.warning("Plattenprüfung übersprungen (Datei nicht auswertbar): %s", exc)
        return ""

    teile = [(n, z) for n, z in teile if z]
    if not teile:
        log.warning("Plattenprüfung übersprungen: keine auswertbare Geometrie gefunden.")
        return ""

    try:
        profil = json.loads(printer_json.read_text(encoding="utf-8", errors="replace"))
    except (OSError, ValueError):
        profil = {}
    bett = _profile_polygon(profil.get("printable_area")) or [(0, 0), (256, 0), (256, 256), (0, 256)]
    sperre = _profile_polygon(profil.get("bed_exclude_area"))
    bx0, bx1 = min(p[0] for p in bett), max(p[0] for p in bett)
    by0, by1 = min(p[1] for p in bett), max(p[1] for p in bett)

    for nummer, zellen in teile:
        for gx, gy in zellen:
            px, py = (gx + 0.5) * zelle, (gy + 0.5) * zelle
            if not (bx0 <= px <= bx1 and by0 <= py <= by1):
                return f"Teil {nummer} der Platte ragt über das Druckbett hinaus - bitte die Platte neu anordnen."
            if len(sperre) >= 3 and _point_in_polygon(px, py, sperre):
                return f"Teil {nummer} der Platte liegt in der Sperrfläche des Druckers (Kalibrierlinie/Sperrecke vorn) - bitte die Platte neu anordnen."

    for i in range(len(teile)):
        for j in range(i + 1, len(teile)):
            if teile[i][1] & teile[j][1]:
                return f"Teil {teile[i][0]} und Teil {teile[j][0]} der Platte überschneiden sich - bitte die Platte neu anordnen."

    return ""


def build_slicer_command(
    template: str,
    slicer_cli: str,
    *,
    input_path: Path,
    output_name: str,
    printer_json: Path,
    filament_json: Path,
    process_json: Path,
    work_dir: Path,
    logfile: Path,
) -> list[str]:
    """Aufrufvorlage in eine Argumentliste umsetzen (siehe
    DEFAULT_SLICER_ARGS_TEMPLATE). Erst zerlegen, dann Platzhalter
    einsetzen - so bleibt ein Pfad mit Leerzeichen ein einziges Argument
    und '{printer};{process}' ein einziges Semikolon-Argument."""
    values = {
        "input": str(input_path),
        "output": output_name,
        "printer": str(printer_json),
        "filament": str(filament_json),
        "process": str(process_json),
        "workdir": str(work_dir),
        "logfile": str(logfile),
    }
    args = [token.format_map(values) for token in shlex.split(template)]
    if not args:
        raise ValueError("leere Vorlage")
    return [slicer_cli] + args


def _tail(text: str, limit: int = 600) -> str:
    text = (text or "").strip()
    return text if len(text) <= limit else "…" + text[-limit:]


_HINT_RE = re.compile(r"error|invalid|not found|can not|cannot|failed|unsupported|not compatible|Param values", re.I)


def _console_hints(stderr: str, stdout: str, limit: int = 500) -> str:
    """Die aussagekraeftigen Zeilen der Konsolenausgabe: alles, was nach
    einem Grund aussieht, plus die Zeilen direkt nach "Param values in
    3mf/config error:" (dort stehen Schluessel und Grund). Die reine
    Abschlusszeile "run found error, return N, exit..." traegt nichts bei."""
    lines = [line.strip() for line in (stderr + "\n" + stdout).splitlines() if line.strip()]
    picked: list[str] = []
    grab_following = 0
    for line in lines:
        if "run found error" in line or "found error, exit" in line:
            continue
        if grab_following > 0:
            picked.append(line)
            grab_following -= 1
            continue
        if _HINT_RE.search(line):
            picked.append(line)
            if line.startswith("Param values"):
                grab_following = 6
    if not picked:
        return _tail(stderr, limit) or _tail(stdout, limit)
    text = " | ".join(picked[-8:])
    return text if len(text) <= limit else text[:limit] + "…"


def describe_slicer_failure(work_dir: Path, returncode: Optional[int], stdout: str, stderr: str) -> str:
    """Eine für den Bediener verständliche Fehlermeldung zusammensetzen:
    zuerst der Klartext aus OrcaSlicers result.json (siehe --outputdir im
    Modulkommentar), ergänzt um die letzten Zeilen der Slicer-Logdatei
    bzw. der Konsolenausgabe."""
    code = returncode
    reason = ""

    result_json = work_dir / "result.json"
    if result_json.is_file():
        try:
            data = json.loads(result_json.read_text(encoding="utf-8", errors="replace"))
            if isinstance(data, dict):
                if isinstance(data.get("return_code"), int):
                    code = data["return_code"]
                reason = str(data.get("error_string") or "").strip()
                plate = data.get("plate_index")
                if reason and isinstance(plate, int) and plate > 0:
                    reason = f"Platte {plate}: {reason}"
        except (OSError, ValueError):
            pass

    parts = []
    if code is not None:
        hint = ORCA_EXIT_HINTS.get(code)
        parts.append(f"OrcaSlicer-Fehler {code}" + (f" ({hint})" if hint else ""))
    if reason:
        parts.append(reason)

    # Die Konsolenausgabe immer mitnehmen: Bei Profilfehlern (-5) oder
    # ungueltigen Werten (-18, "Param values in 3mf/config error: <key>:
    # <grund>") steht der eigentliche Grund nur dort, result.json sagt
    # bloss "invalid". Achtung: xvfb-run leitet die Fehlerausgabe des
    # Slicers in die Standardausgabe um ("$@" 2>&1) - deshalb beide
    # Kanaele durchsuchen und nicht nur stderr.
    console = _console_hints(stderr, stdout)
    if console:
        parts.append(console)

    logfile = work_dir / "slicer.log"
    if logfile.is_file():
        try:
            lines = [
                line
                for line in logfile.read_text(encoding="utf-8", errors="replace").splitlines()
                if "[error]" in line or "[fatal]" in line
            ]
            if lines:
                parts.append("Log: " + _tail(" | ".join(lines[-5:]), 400))
        except OSError:
            pass

    return " - ".join(parts) if parts else "unbekannter Slicer-Fehler"


def run_slicer(
    input_path: Path,
    output_path: Path,
    printer_json: Path,
    filament_json: Path,
    process_json: Path,
) -> tuple[bool, str]:
    """OrcaSlicer aufrufen. output_path muss im selben Verzeichnis wie
    input_path liegen (dem Arbeitsverzeichnis des Auftrags) - siehe
    Modulkommentar zu --outputdir."""
    work_dir = input_path.parent
    logfile = work_dir / "slicer.log"

    # Reste eines früheren Versuchs würden die Auswertung verfälschen.
    for stale in (work_dir / "result.json", logfile, output_path):
        try:
            stale.unlink()
        except FileNotFoundError:
            pass
        except OSError as exc:
            log.warning("Konnte %s nicht entfernen: %s", stale, exc)

    try:
        cmd = build_slicer_command(
            Config.SLICER_ARGS_TEMPLATE,
            Config.SLICER_CLI,
            input_path=input_path,
            output_name=output_path.name,
            printer_json=printer_json,
            filament_json=filament_json,
            process_json=process_json,
            work_dir=work_dir,
            logfile=logfile,
        )
    except (KeyError, ValueError, IndexError) as exc:
        return False, f"SLICER_ARGS_TEMPLATE ist ungültig: {exc}"

    log.info("Starte Slicer: %s", " ".join(shlex.quote(c) for c in cmd))

    try:
        # Eigene Prozessgruppe: Bei Zeitüberschreitung muss die ganze
        # Gruppe weg (xvfb-run-Wrapper, Xvfb und der eigentliche Slicer),
        # nicht nur der direkte Kindprozess - sonst blieben verwaiste
        # Slicer-Prozesse mit voller CPU-Last liegen.
        proc = subprocess.Popen(
            cmd,
            cwd=str(work_dir),
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
            encoding="utf-8",
            errors="replace",
            start_new_session=True,
        )
    except FileNotFoundError:
        return False, f"Slicer-Programm nicht gefunden: {Config.SLICER_CLI}"
    except OSError as exc:
        return False, f"Slicer konnte nicht gestartet werden: {exc}"

    timed_out = False
    try:
        stdout, stderr = proc.communicate(timeout=Config.SLICER_TIMEOUT)
    except subprocess.TimeoutExpired:
        timed_out = True
        try:
            os.killpg(proc.pid, signal.SIGKILL)
        except (ProcessLookupError, PermissionError, OSError):
            proc.kill()
        stdout, stderr = proc.communicate()

    try:
        (work_dir / "slicer-output.txt").write_text(
            f"$ {' '.join(shlex.quote(c) for c in cmd)}\n\n--- stdout ---\n{stdout}\n--- stderr ---\n{stderr}\n",
            encoding="utf-8",
        )
    except OSError:
        pass

    log.debug("Slicer stdout:\n%s", stdout)
    log.debug("Slicer stderr:\n%s", stderr)

    if timed_out:
        return False, f"Slicer hat das Zeitlimit ({Config.SLICER_TIMEOUT}s) überschritten und wurde abgebrochen."

    if proc.returncode != 0:
        return False, describe_slicer_failure(work_dir, proc.returncode, stdout, stderr)

    if not output_path.is_file():
        return False, (
            f"Slicer meldete Erfolg, aber die Ergebnisdatei {output_path.name} fehlt - "
            + describe_slicer_failure(work_dir, None, stdout, stderr)
        )

    if output_path.stat().st_size == 0:
        return False, f"Slicer hat eine leere Ergebnisdatei ({output_path.name}) erzeugt."

    return True, ""


# ---------------------------------------------------------------------
# Arbeitsverzeichnisse
# ---------------------------------------------------------------------


def remove_work_dir(work_dir: Path) -> None:
    try:
        shutil.rmtree(work_dir)
    except FileNotFoundError:
        pass
    except OSError as exc:
        log.warning("Arbeitsverzeichnis %s konnte nicht gelöscht werden: %s", work_dir, exc)


def prune_old_work_dirs() -> None:
    """Liegengebliebene Arbeitsverzeichnisse (fehlgeschlagene oder
    abgebrochene Aufträge) nach KEEP_FAILED_JOBS_DAYS entfernen, damit das
    Datenvolumen nicht unbegrenzt wächst."""
    cutoff = time.time() - max(0, Config.KEEP_FAILED_JOBS_DAYS) * 86400
    try:
        candidates = list(Config.DOWNLOAD_DIRECTORY.glob("job-*"))
    except OSError:
        return
    for path in candidates:
        try:
            if path.is_dir() and path.stat().st_mtime < cutoff:
                log.info("Entferne altes Arbeitsverzeichnis %s.", path)
                remove_work_dir(path)
        except OSError:
            continue


# ---------------------------------------------------------------------
# Druckauftrag abwickeln
# ---------------------------------------------------------------------


def process_job(api: ApiClient, job: dict) -> None:
    job_id = int(job["id"])
    filename = Path(str(job.get("filename") or "")).name or f"plate-{job_id}.3mf"

    log.info("Slicing-Auftrag %s verfügbar – claime …", job_id)

    if not api.claim(job_id):
        log.info("Auftrag %s konnte nicht geclaimt werden (vermutlich schon vergeben).", job_id)
        time.sleep(2)
        return

    work_dir = Config.DOWNLOAD_DIRECTORY / f"job-{job_id}"
    # Reste eines früheren Versuchs desselben Auftrags (z. B. nach
    # "Erneut slicen" in WordPress) nicht mit dem neuen Lauf vermischen.
    remove_work_dir(work_dir)
    work_dir.mkdir(parents=True, exist_ok=True)

    input_path = work_dir / filename
    printer_json = work_dir / "printer.json"
    filament_json = work_dir / "filament.json"
    process_json = work_dir / "process.json"
    output_path = work_dir / f"sliced-{filename}"

    downloads = (
        ("Projekt-3MF", lambda: api.download_job_file(job_id, input_path)),
        ("Druckerprofil", lambda: api.download_profile(job_id, "printer", printer_json)),
        ("Filamentprofil", lambda: api.download_profile(job_id, "filament", filament_json)),
        ("Prozessprofil", lambda: api.download_profile(job_id, "process", process_json)),
    )

    for label, download in downloads:
        if download():
            continue
        # Früher blieb der Auftrag hier einfach "claimed" liegen, bis der
        # Server das Lease nach 30 Minuten zurücksetzte - in WordPress war
        # derweil nichts zu sehen. Jetzt wird der Grund gemeldet, und die
        # Platte lässt sich dort sofort erneut einreihen.
        message = f"{label} konnte nicht vom Server heruntergeladen werden (nach {max(1, Config.DOWNLOAD_ATTEMPTS)} Versuchen)."
        log.error("Auftrag %s: %s", job_id, message)
        api.fail(job_id, message)
        return

    api.mark_slicing(job_id)

    try:
        printer_json, filament_json, process_json = prepare_profile_bundle(work_dir, printer_json, filament_json, process_json)
    except ValueError as exc:
        message = f"Slicing-Profile unbrauchbar: {exc}"
        log.error("Auftrag %s: %s", job_id, message)
        api.fail(job_id, message)
        return

    dropped = sanitize_project_config(input_path, (printer_json, filament_json, process_json))
    if dropped:
        log.info(
            "Projekteinstellungen der Platte bereinigt: %d Schlüssel ohne Profilzuordnung entfernt (%s%s).",
            len(dropped),
            ", ".join(dropped[:12]),
            ", …" if len(dropped) > 12 else "",
        )
    sanitize_model_settings(input_path)

    if Config.PLATE_LAYOUT_CHECK:
        problem = check_plate_layout(input_path, printer_json)
        if problem:
            log.error("Auftrag %s: %s", job_id, problem)
            api.fail(job_id, problem)
            prune_old_work_dirs()
            return

    slice_ok, message = run_slicer(input_path, output_path, printer_json, filament_json, process_json)

    if not slice_ok:
        log.error("Slicen für Auftrag %s fehlgeschlagen: %s", job_id, message)
        log.error("Diagnosedateien liegen in %s (slicer.log, result.json, slicer-output.txt).", work_dir)
        api.fail(job_id, message)
        prune_old_work_dirs()
        return

    log.info("Auftrag %s geslict, lade Ergebnis hoch …", job_id)

    if api.complete(job_id, output_path):
        log.info("Auftrag %s abgeschlossen.", job_id)
        remove_work_dir(work_dir)
    else:
        log.error("Ergebnis-Upload für Auftrag %s fehlgeschlagen.", job_id)
        api.fail(job_id, "Ergebnis-Upload nach erfolgreichem Slicen fehlgeschlagen (Upload-Grösse/Timeout des Webservers prüfen).")

    prune_old_work_dirs()


# ---------------------------------------------------------------------
# Fernsteuerung aus dem ERP
# ---------------------------------------------------------------------
#
# Der Pi steht im Heimnetz; das ERP kommt nicht an ihn heran. Deshalb
# meldet sich der Worker selbst: Ein Hintergrund-Thread schickt jede Minute
# ein Lebenszeichen (POST worker/heartbeat) mit Version, Prüfsumme dieses
# Programms, OrcaSlicer-Version und letztem Fehler. Die Antwort trägt die
# im ERP gepflegten Einstellungen (siehe REMOTE_SETTINGS) und höchstens
# einen Befehl:
#
#   restart     beenden; Docker (restart: unless-stopped) bzw. systemd
#               (Restart=always) startet den Worker neu
#   logs        Protokoll und letzte Fehlerordner hochladen
#   update      dieses Programm in der Fassung aus dem Plugin laden
#               (GET worker/code), Prüfsumme gegen den Befehl prüfen und
#               damit neu starten - nur nach Knopfdruck im ERP
#   reset_code  geladenes Programm verwerfen, wieder die Image-Fassung
#
# Neustart, Update und Rücksetzen laufen in der Hauptschleife zwischen zwei
# Aufträgen, nie mitten in einem Slice-Lauf.
#
# Das geladene Programm liegt in DOWNLOAD_DIRECTORY/worker-code (im Docker-
# Volume, übersteht Neustarts). Beim Start übergibt die Image-Fassung per
# exec an diese Datei (start_loaded_code()), wenn ihre Prüfsumme stimmt.
# Startet sie MAX_FAILED_STARTS-mal, ohne ein Lebenszeichen durchzubringen,
# bleibt die Image-Fassung aktiv und meldet das ERP als "rollback_from".
# Wird das Image neu gebaut (andere Image-Fassung), verfällt das geladene
# Programm: ein Neubau ist immer der neuere Stand.
#
# Neue Python-Pakete oder eine andere OrcaSlicer-Version kommen so NICHT auf
# den Pi - dafür bleibt ein Neubau des Images nötig.

# Version dieses Programms. Bei jeder Änderung an dieser Datei anheben: Das
# ERP zeigt sie an und bietet ein Update an, sobald die Prüfsumme der Datei
# im Plugin von der laufenden abweicht.
WORKER_VERSION = "2.0.1"

HEARTBEAT_INTERVAL = 60
MAX_FAILED_STARTS = 3
CODE_DIRNAME = "worker-code"
CODE_FILENAME = "slicing_worker.py"
CODE_STATE_FILENAME = "state.json"
MAX_LOG_UPLOAD = 200_000

# Einstellungen, die das ERP vorgeben darf: Schlüssel -> (Config-Attribut,
# kleinster, größter Wert). Fehlt ein Schlüssel in der Antwort, gilt wieder
# der Wert aus der Umgebung (.env.slicing).
REMOTE_SETTINGS = {
    "slicer_timeout": ("SLICER_TIMEOUT", 60, 3600),
    "idle_poll_max": ("IDLE_POLL_MAX", 10, 600),
    "keep_failed_jobs_days": ("KEEP_FAILED_JOBS_DAYS", 0, 60),
    "download_attempts": ("DOWNLOAD_ATTEMPTS", 1, 10),
}
_ENV_SETTINGS = {key: getattr(Config, attr) for key, (attr, _lo, _hi) in REMOTE_SETTINGS.items()}

# Laufzeitstand für das Lebenszeichen (Hauptschleife schreibt, Thread liest).
WORKER_STATE = {"busy_job": 0, "last_error": "", "last_error_at": 0, "started_at": int(time.time())}


def file_sha256(path: Path) -> str:
    import hashlib

    digest = hashlib.sha256()
    with open(path, "rb") as fh:
        for chunk in iter(lambda: fh.read(65536), b""):
            digest.update(chunk)
    return digest.hexdigest()


def code_dir() -> Path:
    return Config.DOWNLOAD_DIRECTORY / CODE_DIRNAME


def done_file() -> Path:
    """Ergebnis des letzten Befehls, bis das ERP es bestätigt hat."""
    return Config.DOWNLOAD_DIRECTORY / "worker-befehl.json"


def read_code_state() -> dict:
    try:
        data = json.loads((code_dir() / CODE_STATE_FILENAME).read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


def write_code_state(state: dict) -> None:
    path = code_dir() / CODE_STATE_FILENAME
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(state), encoding="utf-8")
    tmp.replace(path)


def running_from_erp() -> bool:
    return os.environ.get("LW16_WORKER_DELEGATED") == "1"


def builtin_info() -> tuple[str, str]:
    """Version und Prüfsumme der Image-Fassung (auch im geladenen Programm)."""
    if running_from_erp():
        return os.environ.get("LW16_BUILTIN_VERSION", ""), os.environ.get("LW16_BUILTIN_SHA", "")
    return WORKER_VERSION, file_sha256(Path(__file__).resolve())


def choose_loaded_code(state: dict, code_ok: bool, builtin_sha: str) -> tuple[str, dict]:
    """Entscheiden, ob das geladene Programm starten darf (reine Logik).

    Gibt ("start" | "skip" | "rollback" | "drop", neuer Zustand) zurück.
    """
    if not state or state.get("disabled"):
        return "skip", state
    if not code_ok:
        return "drop", {}
    if state.get("builtin_sha") and state.get("builtin_sha") != builtin_sha:
        # Image neu gebaut: Der Neubau ist der neuere Stand.
        return "drop", {}
    if state.get("sha256") == builtin_sha:
        return "drop", {}
    starts = int(state.get("starts_without_heartbeat", 0))
    if starts >= MAX_FAILED_STARTS:
        new = dict(state, disabled=True, rollback_from=str(state.get("version", "")))
        return "rollback", new
    return "start", dict(state, starts_without_heartbeat=starts + 1)


def start_loaded_code() -> None:
    """Beim Start der Image-Fassung: an das aus dem ERP geladene Programm
    übergeben, wenn es gültig ist. Kehrt nur zurück, wenn nicht."""
    if running_from_erp():
        return
    state = read_code_state()
    if not state:
        return
    code = code_dir() / CODE_FILENAME
    try:
        code_ok = code.is_file() and file_sha256(code) == state.get("sha256")
    except OSError:
        code_ok = False
    own_version, own_sha = builtin_info()
    action, new_state = choose_loaded_code(state, code_ok, own_sha)

    if action == "skip":
        return
    if action == "drop":
        log.info("Geladenes Worker-Programm verworfen (Image neu gebaut, gleich oder beschädigt).")
        shutil.rmtree(code_dir(), ignore_errors=True)
        return
    write_code_state(new_state)
    if action == "rollback":
        log.error(
            "Geladene Worker-Version %s startete %d-mal ohne Lebenszeichen - es läuft wieder die Image-Fassung %s.",
            state.get("version"), MAX_FAILED_STARTS, own_version,
        )
        return

    log.info("Starte Worker-Version %s aus dem ERP (Image-Fassung %s).", state.get("version"), own_version)
    env = dict(os.environ, LW16_WORKER_DELEGATED="1", LW16_BUILTIN_VERSION=own_version, LW16_BUILTIN_SHA=own_sha)
    for handler in logging.getLogger().handlers:
        handler.flush()
    os.execve(sys.executable, [sys.executable, str(code)], env)


def apply_remote_settings(values) -> dict:
    """ERP-Einstellungen übernehmen; fehlende oder ungültige Werte fallen auf
    die Umgebung zurück. Gibt die nun gültigen Werte zurück."""
    values = values if isinstance(values, dict) else {}
    applied = {}
    for key, (attr, lo, hi) in REMOTE_SETTINGS.items():
        value = _ENV_SETTINGS[key]
        raw = values.get(key)
        if isinstance(raw, (int, float, str)) and str(raw).strip().lstrip("-").isdigit():
            number = int(str(raw).strip())
            if lo <= number <= hi:
                value = number
        if getattr(Config, attr) != value:
            log.info("Einstellung aus dem ERP: %s = %s.", attr, value)
        setattr(Config, attr, value)
        applied[key] = value
    return applied


def orca_version() -> str:
    """OrcaSlicer-Version, die der Image-Bau notiert (slicing-worker.Dockerfile)."""
    for path in (os.environ.get("ORCASLICER_VERSION_FILE", ""), "/opt/orcaslicer/LW16_VERSION"):
        if not path:
            continue
        try:
            text = Path(path).read_text(encoding="utf-8").strip()
        except OSError:
            continue
        if text:
            return text[:40]
    return ""


class LogBuffer(logging.Handler):
    """Die letzten Protokollzeilen im Speicher, für „Protokoll holen“."""

    def __init__(self, size: int = 500) -> None:
        super().__init__()
        from collections import deque

        self.lines = deque(maxlen=size)
        self.setFormatter(logging.Formatter("%(asctime)s %(levelname)-8s %(message)s"))

    def emit(self, record: logging.LogRecord) -> None:
        try:
            self.lines.append(self.format(record))
        except Exception:  # noqa: BLE001 - Protokoll darf nie den Worker stoppen
            pass


LOG_BUFFER = LogBuffer()
log.addHandler(LOG_BUFFER)


def _tail_file(path: Path, lines: int) -> str:
    try:
        text = path.read_text(encoding="utf-8", errors="replace")
    except OSError:
        return ""
    return "\n".join(text.splitlines()[-lines:])


def collect_logs(limit: int = MAX_LOG_UPLOAD) -> str:
    """Protokoll des Workers plus die 3 jüngsten Fehlerordner."""
    parts = ["== Worker-Protokoll (letzte Zeilen) ==", "\n".join(LOG_BUFFER.lines)]
    try:
        dirs = sorted(
            (p for p in Config.DOWNLOAD_DIRECTORY.glob("job-*") if p.is_dir()),
            key=lambda p: p.stat().st_mtime,
            reverse=True,
        )[:3]
    except OSError:
        dirs = []
    for job_dir in dirs:
        parts.append(f"\n== {job_dir.name} ==")
        for name, count in (("result.json", 50), ("slicer-output.txt", 80), ("slicer.log", 120)):
            text = _tail_file(job_dir / name, count)
            if text:
                parts.append(f"-- {name} --\n{text}")
    text = redact("\n".join(parts))
    if len(text) > limit:
        text = text[-limit:]
    return text


class RemoteControl:
    """Lebenszeichen-Thread und Befehle aus dem ERP."""

    def __init__(self) -> None:
        self.session = requests.Session()
        self.session.headers.update(
            {"Authorization": f"Bearer {Config.API_TOKEN}", "User-Agent": f"slicing-worker/{WORKER_VERSION}"}
        )
        self.base = f"{Config.WORDPRESS_URL}/wp-json/{Config.API_NAMESPACE}"
        self.interval = HEARTBEAT_INTERVAL
        self.lock = threading.Lock()
        self.pending: Optional[dict] = None  # Befehl für die Hauptschleife
        self.handled: set = set()  # schon angenommene Befehls-IDs
        self.done: Optional[dict] = None  # Ergebnis für das nächste Lebenszeichen
        self.applied = apply_remote_settings({})
        self.on_command = None  # weckt die Hauptschleife (Türklingel)
        self._wake = threading.Event()  # weckt die Leerlauf-Pause ohne Klingel
        self.own_sha = file_sha256(Path(__file__).resolve())
        self.builtin_version, self.builtin_sha = builtin_info()
        self.confirmed = False
        try:
            done = json.loads(done_file().read_text(encoding="utf-8"))
            if isinstance(done, dict) and done.get("id"):
                self.done = done
                self.handled.add(done["id"])
        except (OSError, ValueError):
            pass

    # --- Lebenszeichen -------------------------------------------------

    def payload(self) -> dict:
        state = read_code_state() if not running_from_erp() else {}
        data = {
            "version": WORKER_VERSION,
            "sha256": self.own_sha,
            "code_source": "erp" if running_from_erp() else "image",
            "builtin_version": self.builtin_version,
            "orca_version": orca_version(),
            "arch": __import__("platform").machine(),
            "python": __import__("platform").python_version(),
            "started_at": WORKER_STATE["started_at"],
            "busy_job": WORKER_STATE["busy_job"],
            "last_error": WORKER_STATE["last_error"][:1000],
            "last_error_at": WORKER_STATE["last_error_at"],
            "rollback_from": str(state.get("rollback_from", "")) if state.get("disabled") else "",
            "settings": self.applied,
        }
        with self.lock:
            if self.done:
                data["done"] = self.done
        return data

    def beat(self) -> bool:
        payload = self.payload()
        try:
            r = self.session.post(f"{self.base}/worker/heartbeat", json=payload, timeout=Config.REQUEST_TIMEOUT)
        except requests.RequestException as exc:
            log.debug("Lebenszeichen nicht zugestellt: %s", redact(str(exc)))
            return False
        if r.status_code == 404:
            # Plugin zu alt für die Fernsteuerung - selten nachfragen.
            self.interval = 900
            return False
        if r.status_code != 200:
            log.debug("Lebenszeichen abgelehnt: HTTP %s", r.status_code)
            return False
        try:
            answer = r.json()
        except ValueError:
            return False
        with self.lock:
            if self.done and payload.get("done") == self.done:
                self.done = None
                try:
                    done_file().unlink()
                except OSError:
                    pass
        self.confirm_start()
        self.handle_answer(answer if isinstance(answer, dict) else {})
        return True

    def confirm_start(self) -> None:
        """Das geladene Programm lebt: Fehlstart-Zähler zurücksetzen."""
        if self.confirmed or not running_from_erp():
            return
        self.confirmed = True
        state = read_code_state()
        if state.get("starts_without_heartbeat"):
            state["starts_without_heartbeat"] = 0
            write_code_state(state)

    def handle_answer(self, answer: dict) -> None:
        try:
            self.interval = min(900, max(15, int(answer.get("interval", HEARTBEAT_INTERVAL))))
        except (TypeError, ValueError):
            self.interval = HEARTBEAT_INTERVAL
        self.applied = apply_remote_settings(answer.get("settings"))
        command = answer.get("command")
        if not isinstance(command, dict) or not command.get("id") or command.get("id") in self.handled:
            return
        self.handled.add(command["id"])
        log.info("Befehl aus dem ERP: %s.", command.get("type"))
        if command.get("type") == "logs":
            ok = self.upload_logs()
            self.finish(command, ok, "Protokoll hochgeladen." if ok else "Upload des Protokolls gescheitert.")
            return
        with self.lock:
            self.pending = command
        self._wake.set()
        if self.on_command is not None:
            self.on_command()

    def finish(self, command: dict, ok: bool, message: str) -> None:
        """Ergebnis merken - auch über einen Neustart hinweg, damit derselbe
        Befehl nach dem Neustart nicht noch einmal läuft."""
        done = {"id": command.get("id"), "ok": bool(ok), "message": message[:500]}
        with self.lock:
            self.done = done
        try:
            done_file().parent.mkdir(parents=True, exist_ok=True)
            done_file().write_text(json.dumps(done), encoding="utf-8")
        except OSError as exc:
            log.warning("Befehlsergebnis nicht gespeichert: %s", exc)

    def upload_logs(self) -> bool:
        try:
            r = self.session.post(f"{self.base}/worker/logs", json={"text": collect_logs()}, timeout=60)
            return r.status_code == 200
        except requests.RequestException as exc:
            log.warning("Protokoll-Upload gescheitert: %s", redact(str(exc)))
            return False

    def loop(self) -> None:
        while True:
            try:
                self.beat()
            except Exception as exc:  # noqa: BLE001 - der Thread darf nie sterben
                log.warning("Lebenszeichen-Fehler: %s", redact(str(exc)))
            time.sleep(self.interval)

    def start(self) -> None:
        threading.Thread(target=self.loop, name="lebenszeichen", daemon=True).start()

    # --- Befehle in der Hauptschleife ----------------------------------

    def idle_wait(self, doorbell: "Doorbell", seconds: float) -> bool:
        """Leerlauf-Pause, die ein neuer Befehl abbricht. Mit Klingel weckt
        on_command die Klingel; ohne Klingel schliefe Doorbell.wait() per
        time.sleep() bis zu IDLE_POLL_MAX (höchstens 600 s) - ein Befehl
        müsste dann so lange warten. True, wenn es geklingelt hat."""
        if doorbell.enabled:
            return doorbell.wait(seconds)
        self._wake.wait(seconds)
        self._wake.clear()
        return False

    def take_pending(self) -> Optional[dict]:
        with self.lock:
            command, self.pending = self.pending, None
        return command

    def run_pending(self) -> None:
        """Offenen Befehl ausführen (zwischen zwei Aufträgen)."""
        command = self.take_pending()
        if not command:
            return
        kind = command.get("type")
        if kind == "restart":
            self.exit_after(command, True, "Worker startet neu.")
        elif kind == "update":
            ok, message = self.install_update(command)
            if ok:
                self.exit_after(command, True, message)
            else:
                log.error("Update gescheitert: %s", message)
                self.finish(command, False, message)
                self.beat()
        elif kind == "reset_code":
            shutil.rmtree(code_dir(), ignore_errors=True)
            self.exit_after(command, True, "Geladenes Programm verworfen, Worker startet mit der Image-Fassung.")
        else:
            self.finish(command, False, f"Unbekannter Befehl: {kind}")
            self.beat()

    def exit_after(self, command: dict, ok: bool, message: str) -> None:
        """Ergebnis melden und beenden; Docker/systemd startet neu."""
        self.finish(command, ok, message)
        self.beat()
        log.info("%s", message)
        for handler in logging.getLogger().handlers:
            handler.flush()
        sys.exit(0)

    def install_update(self, command: dict) -> tuple[bool, str]:
        expected = str(command.get("sha256", "")).lower()
        version = str(command.get("version", ""))
        if not re.fullmatch(r"[0-9a-f]{64}", expected):
            return False, "Befehl ohne gültige Prüfsumme."
        target_dir = code_dir()
        target_dir.mkdir(parents=True, exist_ok=True)
        tmp = target_dir / (CODE_FILENAME + ".neu")
        try:
            with self.session.get(f"{self.base}/worker/code", timeout=60) as r:
                if r.status_code != 200:
                    return False, f"Download abgelehnt (HTTP {r.status_code}): {redact(r.text[:200])}"
                tmp.write_bytes(r.content)
        except (requests.RequestException, OSError) as exc:
            return False, f"Download gescheitert: {redact(str(exc))}"
        if file_sha256(tmp) != expected:
            tmp.unlink(missing_ok=True)
            return False, "Prüfsumme der geladenen Datei stimmt nicht."
        try:
            compile(tmp.read_text(encoding="utf-8"), str(tmp), "exec")
        except (SyntaxError, ValueError, UnicodeDecodeError) as exc:
            tmp.unlink(missing_ok=True)
            return False, f"Geladene Datei ist kein gültiges Python: {exc}"
        tmp.replace(target_dir / CODE_FILENAME)
        write_code_state(
            {
                "sha256": expected,
                "version": version,
                "builtin_sha": self.builtin_sha,
                "builtin_version": self.builtin_version,
                "installed_at": int(time.time()),
                "starts_without_heartbeat": 0,
            }
        )
        return True, f"Version {version} geladen, Worker startet neu."


# ---------------------------------------------------------------------
# Hauptschleife
# ---------------------------------------------------------------------


def run() -> None:
    Config.validate()
    Config.DOWNLOAD_DIRECTORY.mkdir(parents=True, exist_ok=True)
    prune_old_work_dirs()

    api = ApiClient()
    backoff = 1
    pacer = IdlePacer(Config.FALLBACK_POLL_INTERVAL, Config.IDLE_POLL_MAX)
    doorbell = Doorbell(("slicing",), "")
    doorbell.start()

    # Fernsteuerung: Lebenszeichen im Hintergrund, Befehle zwischen zwei
    # Aufträgen. Ein neuer Befehl weckt die Hauptschleife über die Klingel.
    remote = RemoteControl()
    remote.on_command = doorbell._event.set
    remote.start()

    log.info(
        "Slicing-Worker gestartet: %s, Abfrage alle %s-%ss, Slicer=%s.",
        Config.WORDPRESS_URL,
        Config.FALLBACK_POLL_INTERVAL,
        Config.IDLE_POLL_MAX,
        Config.SLICER_CLI,
    )
    if Config.LONG_POLL_ENABLED:
        log.warning(
            "LONG_POLL_ENABLED=true ist veraltet: WordPress wartet nicht mehr. "
            "Bitte in .env.slicing auf false setzen oder die Zeile löschen."
        )

    while True:
        remote.run_pending()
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
                # Nach einem Auftrag sofort wieder im kurzen Takt.
                pacer.reset()

                for job in jobs:
                    WORKER_STATE["busy_job"] = int(job.get("id") or 0) if isinstance(job, dict) else 0
                    try:
                        process_job(api, job)
                    finally:
                        WORKER_STATE["busy_job"] = 0

                continue

        if response.status_code in (200, 204):
            backoff = 1
            # Nichts zu tun: Pause wird mit jeder leeren Antwort länger
            # (IdlePacer), bis IDLE_POLL_MAX. Der Server wartet nicht mehr -
            # ohne diese Pause fragte der Worker im Dauerfeuer.
            pacer.maximum = doorbell.idle_max(Config.IDLE_POLL_MAX)
            if remote.idle_wait(doorbell, pacer.idle()):
                pacer.reset()
            continue

        if response.status_code == 401:
            log.error("Token abgelehnt (401). Bitte API_TOKEN in .env.slicing prüfen.")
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
        start_loaded_code()
        run()
    except KeyboardInterrupt:
        log.info("Beendet.")
