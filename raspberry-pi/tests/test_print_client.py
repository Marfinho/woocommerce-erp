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


# ---------------------------------------------------------------------
# Versandbogen: Label + Lieferschein auf einem A4-Klebebogen
# ---------------------------------------------------------------------


def test_belegung_der_etiketten():
    # Label oben auf Bogen 1, Lieferschein darunter.
    assert hp.sheet_slots(1) == [(0, 0), (0, 1)]
    # Langer Lieferschein läuft auf den nächsten Etiketten weiter.
    assert hp.sheet_slots(3) == [(0, 0), (0, 1), (1, 0), (1, 1)]
    # Zweites Paket: nur das Label, die untere Hälfte bleibt frei.
    assert hp.sheet_slots(0) == [(0, 0)]


def test_haelften_teilen_a4_genau():
    top, bottom = hp.half_rect(0), hp.half_rect(1)
    assert top[0] == 0 and abs(top[2] - hp.A4_W) < 0.01
    assert abs(top[3] - bottom[1]) < 0.01
    assert abs(bottom[3] - hp.A4_H) < 0.01
    # Feinkorrektur verschiebt, ohne die Größe zu ändern.
    moved = hp.half_rect(0, 2, 1)
    assert abs(moved[0] - 2 * hp.MM) < 0.01 and abs((moved[3] - moved[1]) - (top[3] - top[1])) < 0.01


def _pdf(pm, path, size_mm, texts):
    doc = pm.open()
    for text in texts:
        page = doc.new_page(width=size_mm[0] * hp.MM, height=size_mm[1] * hp.MM)
        page.insert_text((20, 40), text, fontsize=12)
    doc.save(str(path))
    doc.close()


def _bbox_of(page, needle):
    hits = page.search_for(needle)
    assert hits, needle
    return hits[0]


def test_bogen_label_oben_unverkleinert_lieferschein_unten(tmp_path, monkeypatch):
    pm = __import__("pytest").importorskip("pymupdf")
    monkeypatch.setattr(hp.Config, "VERSANDBOGEN_OFFSET_X_MM", 0.0)
    monkeypatch.setattr(hp.Config, "VERSANDBOGEN_OFFSET_Y_MM", 0.0)
    label, note, out = tmp_path / "l.pdf", tmp_path / "n.pdf", tmp_path / "o.pdf"
    _pdf(pm, label, (103, 199), ["DHL-LABEL"])
    _pdf(pm, note, (210, 148.5), ["LIEFERSCHEIN S1", "LIEFERSCHEIN S2", "LIEFERSCHEIN S3"])

    assert hp.compose_shipping_sheet(label, note, out) == 2

    doc = pm.open(str(out))
    assert doc.page_count == 2
    assert abs(doc[0].rect.width - hp.A4_W) < 0.5 and abs(doc[0].rect.height - hp.A4_H) < 0.5
    half = hp.A4_H / 2
    assert _bbox_of(doc[0], "DHL-LABEL").y1 < half
    assert _bbox_of(doc[0], "LIEFERSCHEIN S1").y0 > half
    assert _bbox_of(doc[1], "LIEFERSCHEIN S2").y1 < half
    assert _bbox_of(doc[1], "LIEFERSCHEIN S3").y0 > half

    # Unverkleinert: Die Schrift des Labels behält ihre Größe.
    spans = [s for b in doc[0].get_text("dict")["blocks"] for line in b.get("lines", []) for s in line["spans"] if "DHL-LABEL" in s["text"]]
    assert spans and abs(spans[0]["size"] - 12) < 0.2


def test_bogen_ohne_lieferschein(tmp_path):
    pm = __import__("pytest").importorskip("pymupdf")
    label, out = tmp_path / "l.pdf", tmp_path / "o.pdf"
    _pdf(pm, label, (103, 199), ["NUR LABEL"])
    assert hp.compose_shipping_sheet(label, None, out) == 1


def test_zu_grosses_label_wird_abgelehnt_statt_verkleinert(tmp_path):
    pm = __import__("pytest").importorskip("pymupdf")
    label, out = tmp_path / "l.pdf", tmp_path / "o.pdf"
    _pdf(pm, label, (210, 297), ["A4-LABEL"])
    try:
        hp.compose_shipping_sheet(label, None, out)
    except ValueError as exc:
        assert hp.is_final_error(f"Versandbogen ließ sich nicht setzen: {exc}")
    else:
        raise AssertionError("A4-Label hätte abgelehnt werden müssen")


def test_versandbogen_laedt_beide_teile_und_druckt_a4(monkeypatch, tmp_path):
    __import__("pytest").importorskip("pymupdf")
    monkeypatch.setattr(hp.Config, "DRY_RUN", False)
    monkeypatch.setattr(hp.Config, "PRINT_BACKEND", "cups")
    monkeypatch.setattr(hp.Config, "DOWNLOAD_DIRECTORY", tmp_path)
    import pymupdf as pm

    class Api(FakeApi):
        def download_file(self, job_id, target, part=""):
            self.calls.append(("download_file", (job_id, part), {}))
            if part == "lieferschein":
                _pdf(pm, target, (210, 148.5), ["LS"])
            else:
                _pdf(pm, target, (103, 199), ["LABEL"])
            return True

    printed = {}
    monkeypatch.setattr(hp, "print_via_cups", lambda path, w, h: printed.update(path=path, w=w, h=h) or (True, "ok"))
    api = Api()
    hp.process_job(api, {"id": 9, "order_id": 1, "layout": "versandbogen", "parts": ["label", "lieferschein"], "width_mm": 210, "height_mm": 297, "filename": "l.pdf"})

    assert [c[1][1] for c in api.calls if c[0] == "download_file"] == ["", "lieferschein"]
    assert (printed["w"], printed["h"]) == (210, 297)
    assert pm.open(str(printed["path"])).page_count == 1
    assert api.calls[-1][0] == "complete"


def test_versandbogen_nicht_mit_brother_ql(monkeypatch, tmp_path):
    monkeypatch.setattr(hp.Config, "DRY_RUN", False)
    monkeypatch.setattr(hp.Config, "PRINT_BACKEND", "brother_ql")
    monkeypatch.setattr(hp.Config, "DOWNLOAD_DIRECTORY", tmp_path)
    api = FakeApi()
    hp.process_job(api, {"id": 10, "layout": "versandbogen", "parts": ["label"]})
    assert api.calls[-1][0] == "fail"
    assert api.calls[-1][2] == {"final": True}
