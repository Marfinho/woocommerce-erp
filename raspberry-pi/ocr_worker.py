#!/usr/bin/env python3
"""OCR-Worker für Belege (Lindenweg16 ERP).

Läuft als Docker-Container auf dem Unraid-Server im Heimnetz. Der Worker ruft
das ERP selbst ab (wie slicing_worker.py), es gibt keinen offenen Port:

  1. GET  /wp-json/lw16-ocr/v1/jobs              wartende Aufträge (gilt als Lebenszeichen)
  2. POST /jobs/<id>/claim                       Auftrag annehmen
  3. GET  /jobs/<id>/file                        Foto oder PDF laden
  4. POST /jobs/<id>/complete {text, engine}     erkannten Text zurückschicken
     POST /jobs/<id>/failed   {error}            bei Fehlern

Der Worker liefert nur Text. Betrag, Datum und Händler zieht das ERP selbst aus
dem Text. Die Datei bleibt nur für die Dauer der Erkennung im Container.

Engine: PaddleOCR (PP-OCRv5, Sprache Deutsch). Die Modelle liegen schon im Image.
"""

from __future__ import annotations

import logging
import os
import statistics
import sys
import tempfile
import time
from pathlib import Path
from typing import Callable, Optional

import requests

WORKER_VERSION = "1.0.0"
ENGINE_NAME = "paddleocr"

log = logging.getLogger("ocr-worker")


class Config:
    WORDPRESS_URL = os.environ.get("WORDPRESS_URL", "").rstrip("/")
    API_TOKEN = os.environ.get("API_TOKEN", "")
    # Abfrage: sofort wieder nach einem Auftrag, sonst Schritt für Schritt bis zur Obergrenze.
    POLL_MIN = float(os.environ.get("POLL_MIN", "5"))
    POLL_MAX = float(os.environ.get("POLL_MAX", "30"))
    MAX_PAGES = int(os.environ.get("MAX_PAGES", "3"))
    REQUEST_TIMEOUT = float(os.environ.get("REQUEST_TIMEOUT", "30"))
    # Längste Bildkante vor der Erkennung. Mehr Pixel kosten Zeit, bringen bei Belegen wenig.
    MAX_SIDE = int(os.environ.get("MAX_SIDE", "2400"))

    @classmethod
    def validate(cls) -> list:
        fehler = []
        if not cls.WORDPRESS_URL.startswith(("http://", "https://")):
            fehler.append("WORDPRESS_URL fehlt oder beginnt nicht mit https://")
        if len(cls.API_TOKEN) < 20 or cls.API_TOKEN == "change-me":
            fehler.append("API_TOKEN fehlt (im ERP unter Buchhaltung, Belege, OCR-Worker erzeugen)")
        return fehler


def redact(text: str) -> str:
    return text.replace(Config.API_TOKEN, "***") if Config.API_TOKEN else text


# ---------------------------------------------------------------------------
# Reine Logik (ohne Netz und ohne Modelle, getestet in tests/test_ocr_worker.py)
# ---------------------------------------------------------------------------


def next_pause(current: float, got_job: bool, lo: float, hi: float) -> float:
    """Wartezeit bis zur nächsten Abfrage: nach einem Auftrag kurz, sonst verdoppeln bis zur Obergrenze."""
    if got_job:
        return lo
    return min(hi, max(lo, current * 2))


def lines_from_boxes(items: list) -> str:
    """Erkannte Textstücke mit Rahmen zu Zeilen zusammensetzen.

    items: Liste aus (punkte, text), punkte = [[x, y], ...]. Stücke mit gleicher Höhe
    kommen in eine Zeile (links nach rechts), damit „Summe  17,39“ zusammenbleibt.
    """
    boxen = []
    for punkte, text in items:
        text = (text or "").strip()
        if not text or not punkte:
            continue
        ys = [float(p[1]) for p in punkte]
        xs = [float(p[0]) for p in punkte]
        boxen.append({"cy": (min(ys) + max(ys)) / 2, "h": max(ys) - min(ys), "x": min(xs), "text": text})
    if not boxen:
        return ""

    hoehe = statistics.median(b["h"] for b in boxen) or 10.0
    boxen.sort(key=lambda b: b["cy"])

    zeilen: list = []
    for b in boxen:
        if zeilen and abs(b["cy"] - zeilen[-1]["cy"]) <= 0.6 * hoehe:
            z = zeilen[-1]
            z["parts"].append(b)
            z["cy"] = sum(p["cy"] for p in z["parts"]) / len(z["parts"])
        else:
            zeilen.append({"cy": b["cy"], "parts": [b]})

    return "\n".join("  ".join(p["text"] for p in sorted(z["parts"], key=lambda p: p["x"])) for z in zeilen)


# ---------------------------------------------------------------------------
# Bilder vorbereiten
# ---------------------------------------------------------------------------


def pages_as_images(src: Path, work: Path, max_pages: int, max_side: int) -> list:
    """Foto oder PDF in Bilddateien (PNG) verwandeln, höchstens max_pages Seiten."""
    from PIL import Image, ImageOps

    out = []
    if src.suffix.lower() == ".pdf":
        import pypdfium2 as pdfium

        pdf = pdfium.PdfDocument(str(src))
        try:
            for i in range(min(len(pdf), max_pages)):
                img = pdf[i].render(scale=2.0).to_pil().convert("RGB")
                out.append(_save_scaled(img, work / f"seite{i + 1}.png", max_side))
        finally:
            pdf.close()
        return out

    with Image.open(src) as img:
        img = ImageOps.exif_transpose(img).convert("RGB")  # Handyfotos: Drehung aus den Metadaten
        out.append(_save_scaled(img, work / "seite1.png", max_side))
    return out


def _save_scaled(img, target: Path, max_side: int) -> Path:
    from PIL import Image

    longest = max(img.size)
    if longest > max_side:
        faktor = max_side / longest
        img = img.resize((int(img.width * faktor), int(img.height * faktor)), Image.LANCZOS)
    img.save(target)
    return target


# ---------------------------------------------------------------------------
# Engine
# ---------------------------------------------------------------------------


class PaddleEngine:
    """PaddleOCR 3.x mit deutschem Modell. Wird erst beim ersten Auftrag geladen."""

    def __init__(self) -> None:
        self._ocr = None

    def _load(self):
        if self._ocr is None:
            from paddleocr import PaddleOCR

            self._ocr = PaddleOCR(
                lang="de",
                use_doc_orientation_classify=False,
                use_doc_unwarping=False,
                use_textline_orientation=False,
                text_det_limit_type="max",
                text_det_limit_side_len=1920,
            )
        return self._ocr

    def read(self, image: Path) -> str:
        items = []
        for res in self._load().predict(str(image)):
            texts = res["rec_texts"]
            polys = res["rec_polys"]
            for poly, text in zip(polys, texts):
                items.append(([list(map(float, p)) for p in poly], str(text)))
        return lines_from_boxes(items)


# ---------------------------------------------------------------------------
# ERP-Zugriff
# ---------------------------------------------------------------------------


class ApiClient:
    def __init__(self) -> None:
        self.session = requests.Session()
        self.session.headers.update(
            {"Authorization": f"Bearer {Config.API_TOKEN}", "User-Agent": f"ocr-worker/{WORKER_VERSION}"}
        )
        self.base = f"{Config.WORDPRESS_URL}/wp-json/lw16-ocr/v1"

    def get_jobs(self) -> Optional[list]:
        try:
            r = self.session.get(
                f"{self.base}/jobs",
                params={"version": WORKER_VERSION, "engine": ENGINE_NAME, "_": int(time.time() * 1000)},
                timeout=Config.REQUEST_TIMEOUT,
            )
        except requests.RequestException as exc:
            log.warning("Netzwerkfehler bei GET /jobs: %s", redact(str(exc)))
            return None
        if r.status_code == 401:
            log.error("Token abgelehnt (401). Bitte API_TOKEN in .env.ocr prüfen.")
            return None
        if r.status_code != 200:
            log.warning("GET /jobs: HTTP %s", r.status_code)
            return None
        try:
            return list(r.json().get("jobs", []))
        except ValueError:
            log.warning("GET /jobs: keine gültige Antwort (JSON erwartet)")
            return None

    def claim(self, job_id: str) -> bool:
        try:
            return self.session.post(f"{self.base}/jobs/{job_id}/claim", timeout=15).status_code == 200
        except requests.RequestException as exc:
            log.warning("claim(%s): %s", job_id, redact(str(exc)))
            return False

    def download(self, job_id: str, target: Path) -> bool:
        try:
            with self.session.get(f"{self.base}/jobs/{job_id}/file", timeout=60, stream=True) as r:
                if r.status_code != 200:
                    log.error("Download %s: HTTP %s", job_id, r.status_code)
                    return False
                with open(target, "wb") as fh:
                    for chunk in r.iter_content(65536):
                        fh.write(chunk)
            return True
        except (requests.RequestException, OSError) as exc:
            log.warning("Download %s: %s", job_id, redact(str(exc)))
            return False

    def complete(self, job_id: str, text: str) -> bool:
        try:
            r = self.session.post(
                f"{self.base}/jobs/{job_id}/complete", json={"text": text, "engine": ENGINE_NAME}, timeout=30
            )
            return r.status_code == 200
        except requests.RequestException as exc:
            log.warning("complete(%s): %s", job_id, redact(str(exc)))
            return False

    def fail(self, job_id: str, error: str) -> None:
        try:
            self.session.post(f"{self.base}/jobs/{job_id}/failed", json={"error": error[:300]}, timeout=15)
        except requests.RequestException as exc:
            log.warning("failed(%s): %s", job_id, redact(str(exc)))


def process_job(api, engine, job: dict) -> bool:
    """Einen Auftrag abarbeiten. True, wenn ein Ergebnis oder ein Fehler gemeldet wurde."""
    job_id = str(job.get("id", ""))
    if not job_id or not api.claim(job_id):
        return False  # schon vergeben oder verschwunden

    with tempfile.TemporaryDirectory(prefix="ocr-") as tmp:
        work = Path(tmp)
        src = work / f"beleg.{(job.get('ext') or 'jpg').lower()}"
        if not api.download(job_id, src):
            api.fail(job_id, "Datei konnte nicht geladen werden")
            return True
        try:
            images = pages_as_images(src, work, Config.MAX_PAGES, Config.MAX_SIDE)
            text = "\n".join(t for t in (engine.read(img) for img in images) if t)
        except Exception as exc:  # noqa: BLE001 - jede Störung wird dem ERP gemeldet, der Worker läuft weiter
            log.exception("Auftrag %s fehlgeschlagen", job_id)
            api.fail(job_id, f"{type(exc).__name__}: {exc}")
            return True

    if not api.complete(job_id, text):
        log.warning("Ergebnis für %s wurde nicht angenommen", job_id)
    else:
        log.info("Auftrag %s fertig (%d Zeichen)", job_id, len(text))
    return True


def run(api=None, engine=None, sleep: Callable[[float], None] = time.sleep, loops: Optional[int] = None) -> None:
    api = api or ApiClient()
    engine = engine or PaddleEngine()
    pause = Config.POLL_MIN
    n = 0
    while loops is None or n < loops:
        n += 1
        jobs = api.get_jobs()
        if jobs is None:
            pause = min(Config.POLL_MAX * 2, max(pause * 2, 10.0))  # Fehler: länger warten
        else:
            erledigt = False
            for job in jobs:
                erledigt = process_job(api, engine, job) or erledigt
            pause = next_pause(pause, erledigt, Config.POLL_MIN, Config.POLL_MAX)
        sleep(pause)


def main() -> int:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    fehler = Config.validate()
    if fehler:
        for f in fehler:
            log.error(f)
        return 2
    log.info("OCR-Worker %s (%s) ruft %s ab", WORKER_VERSION, ENGINE_NAME, Config.WORDPRESS_URL)
    run()
    return 0


if __name__ == "__main__":
    sys.exit(main())
