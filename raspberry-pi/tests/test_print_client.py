"""Tests: Etikettendrucker-Client mit A4-Drucker (Lieferschein).

Geprüft wird ohne echtes CUPS: der lp-Aufruf für Etikett und A4, das
Warten auf den CUPS-Auftrag (fertig, Queue gestoppt, hängt), endgültige
Fehler und der Trockenlauf.

Aufruf im Ordner raspberry-pi:
    python3 -m pytest tests
"""

import subprocess
from pathlib import Path

import haster_print_client as hp


class Clock:
    """Uhr, die bei jedem sleep() vorrückt."""

    def __init__(self):
        self.now = 0.0

    def __call__(self):
        return self.now

    def sleep(self, seconds):
        self.now += seconds


def runner_for(pending_rounds, printer_out="printer samsung_a4 is idle.  enabled since x", rc=0):
    """Ersatz für subprocess.run: Der Auftrag steht ``pending_rounds`` Abfragen
    lang in der Warteschlange. Merkt sich alle Aufrufe."""
    calls = []
    state = {"rounds": pending_rounds}

    def run(cmd, timeout=10):
        calls.append(cmd)
        if cmd[:2] == ["lpstat", "-o"]:
            out = ""
            if state["rounds"] > 0:
                state["rounds"] -= 1
                out = "samsung_a4-12   pi   1024   Fr 04 Dez 2026 10:00:00\n"
            return subprocess.CompletedProcess(cmd, 0, out, "")
        if cmd[:2] == ["lpstat", "-p"]:
            return subprocess.CompletedProcess(cmd, rc, printer_out, "")
        return subprocess.CompletedProcess(cmd, 0, "", "")

    return run, calls


# ---------------------------------------------------------------------
# lp-Aufruf
# ---------------------------------------------------------------------


def test_a4_wird_erkannt():
    assert hp.is_a4(210, 297)
    assert hp.is_a4(297, 210)
    assert hp.is_a4(209, 298)
    assert not hp.is_a4(103, 199)
    assert not hp.is_a4(62, 29)


def test_a4_bekommt_benanntes_medium_einseitig():
    cmd = hp.cups_command("samsung_a4", Path("/tmp/ls.pdf"), 210, 297)
    assert cmd[:3] == ["lp", "-d", "samsung_a4"]
    assert "media=A4" in cmd
    assert "sides=one-sided" in cmd
    assert "scaling=100" in cmd
    assert not any(o.startswith("media=Custom") for o in cmd)
    assert cmd[-1] == "/tmp/ls.pdf"


def test_etikett_bleibt_custom_medium_wie_bisher():
    cmd = hp.cups_command("DHL_PRINTER", Path("/tmp/l.pdf"), 103, 199)
    assert "media=Custom.292x564" in cmd
    assert "orientation-requested=3" in cmd
    assert "fit-to-page=false" in cmd


def test_auftragsnummer_aus_lp_ausgabe():
    assert hp.parse_request_id("request id is samsung_a4-12 (1 file(s))") == "samsung_a4-12"
    assert hp.parse_request_id("Anfrage-ID ist x") == ""


# ---------------------------------------------------------------------
# Warten auf CUPS
# ---------------------------------------------------------------------


def test_auftrag_fertig_ist_erfolg():
    run, calls = runner_for(pending_rounds=2)
    clock = Clock()
    ok, msg = hp.wait_for_cups_job("samsung_a4-12", "samsung_a4", 60, 2, run, clock, clock.sleep)
    assert ok, msg
    assert not any(c[0] == "cancel" for c in calls)


def test_haengender_auftrag_wird_abgebrochen_und_gemeldet():
    run, calls = runner_for(pending_rounds=10_000)
    clock = Clock()
    ok, msg = hp.wait_for_cups_job("samsung_a4-12", "samsung_a4", 30, 2, run, clock, clock.sleep)
    assert not ok
    assert "nicht innerhalb von 30 s" in msg
    assert ["cancel", "samsung_a4-12"] in calls
    assert clock.now >= 30


def test_gestoppte_queue_ist_fehler_mit_grund():
    run, calls = runner_for(
        pending_rounds=10_000,
        printer_out="printer samsung_a4 disabled since Fr 04 Dez 2026 -\n\tbackend errors\n",
    )
    clock = Clock()
    ok, msg = hp.wait_for_cups_job("samsung_a4-12", "samsung_a4", 180, 2, run, clock, clock.sleep)
    assert not ok
    assert "gestoppt" in msg and "backend errors" in msg
    assert ["cancel", "samsung_a4-12"] in calls
    # Sofort erkannt, nicht erst nach dem Zeitlimit.
    assert clock.now == 0


def test_fehlende_queue_ist_fehler():
    run, _ = runner_for(pending_rounds=0, printer_out="lpstat: Invalid destination name", rc=1)
    clock = Clock()
    ok, msg = hp.wait_for_cups_job("x-1", "samsung_a4", 60, 2, run, clock, clock.sleep)
    assert not ok
    assert "Invalid destination" in msg


# ---------------------------------------------------------------------
# Fehlerarten, Trockenlauf
# ---------------------------------------------------------------------


def test_format_fehler_sind_endgueltig_cups_fehler_nicht():
    assert hp.is_final_error("Seitenbreite des Labels (100px) passt nicht zum eingestellten Format X")
    assert hp.is_final_error("PDF konnte nicht gerastert werden: kaputt")
    assert not hp.is_final_error("Drucker samsung_a4 hat den Auftrag nicht innerhalb von 180 s gedruckt")


class FakeApi:
    def __init__(self):
        self.calls = []

    def __getattr__(self, name):
        def record(*args, **kwargs):
            self.calls.append((name, args, kwargs))
            return True

        return record


def test_trockenlauf_aendert_keinen_job(monkeypatch, caplog):
    monkeypatch.setattr(hp.Config, "DRY_RUN", True)
    monkeypatch.setattr(hp.Config, "PRINT_BACKEND", "cups")
    monkeypatch.setattr(hp.Config, "PRINTER_NAME", "samsung_a4")
    api = FakeApi()
    with caplog.at_level("INFO", logger="haster-print"):
        hp.process_job(api, {"id": 7, "order_id": 1001, "source": "delivery_note", "width_mm": 210, "height_mm": 297, "filename": "ls.pdf"})
    assert api.calls == []
    assert "TROCKENLAUF" in caplog.text
    assert "Lieferschein 7" in caplog.text
    assert "media=A4" in caplog.text


def test_druckfehler_wird_mit_endgueltig_kennzeichen_gemeldet(monkeypatch, tmp_path):
    monkeypatch.setattr(hp.Config, "DRY_RUN", False)
    monkeypatch.setattr(hp.Config, "PRINT_BACKEND", "cups")
    monkeypatch.setattr(hp.Config, "DOWNLOAD_DIRECTORY", tmp_path)
    monkeypatch.setattr(hp, "print_via_cups", lambda *a: (False, "Drucker aus"))
    api = FakeApi()
    hp.process_job(api, {"id": 8, "order_id": 1, "width_mm": 210, "height_mm": 297})
    names = [c[0] for c in api.calls]
    assert names == ["claim", "download_file", "mark_printing", "fail"]
    assert api.calls[-1][2] == {"final": False}
