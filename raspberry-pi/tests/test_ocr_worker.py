"""Tests für ocr_worker.py: Zeilenbau, Abfragepause, Ablauf eines Auftrags (ohne Modelle, ohne Netz)."""

import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))
import ocr_worker as w  # noqa: E402


def box(x, y, breite, hoehe=20):
    return [[x, y], [x + breite, y], [x + breite, y + hoehe], [x, y + hoehe]]


def test_zeilen_stuecke_gleicher_hoehe_stehen_zusammen():
    items = [
        (box(300, 102, 80), "17,39"),
        (box(20, 100, 120), "Summe EUR"),
        (box(20, 40, 200), "Bauhaus Müller GmbH"),
    ]
    assert w.lines_from_boxes(items) == "Bauhaus Müller GmbH\nSumme EUR  17,39"


def test_zeilen_leer_und_leerzeichen():
    assert w.lines_from_boxes([]) == ""
    assert w.lines_from_boxes([(box(0, 0, 10), "   ")]) == ""


def test_zeilen_getrennte_zeilen_bleiben_getrennt():
    items = [(box(0, 0, 50), "A"), (box(0, 40, 50), "B")]
    assert w.lines_from_boxes(items) == "A\nB"


def test_pause_nach_auftrag_kurz_sonst_verdoppeln_bis_obergrenze():
    assert w.next_pause(30, True, 5, 30) == 5
    assert w.next_pause(5, False, 5, 30) == 10
    assert w.next_pause(20, False, 5, 30) == 30
    assert w.next_pause(30, False, 5, 30) == 30


class FakeApi:
    def __init__(self, jobs, claim_ok=True, download_ok=True, complete_ok=True, src=None):
        self.jobs, self.claim_ok, self.download_ok, self.complete_ok, self.src = jobs, claim_ok, download_ok, complete_ok, src
        self.completed, self.failed = [], []

    def get_jobs(self):
        j, self.jobs = self.jobs, []
        return j

    def claim(self, job_id):
        return self.claim_ok

    def download(self, job_id, target):
        if self.download_ok and self.src:
            Path(target).write_bytes(Path(self.src).read_bytes())
        return self.download_ok

    def complete(self, job_id, text):
        self.completed.append((job_id, text))
        return self.complete_ok

    def fail(self, job_id, error):
        self.failed.append((job_id, error))


class FakeEngine:
    def __init__(self, text="Summe 17,39", error=None):
        self.text, self.error, self.seen = text, error, []

    def read(self, image):
        self.seen.append(Path(image).name)
        if self.error:
            raise self.error
        return self.text


@pytest.fixture
def png(tmp_path):
    from PIL import Image

    p = tmp_path / "x.png"
    Image.new("RGB", (3000, 1000), "white").save(p)
    return p


def test_auftrag_wird_gelesen_und_gemeldet(png):
    api, eng = FakeApi([], src=png), FakeEngine()
    assert w.process_job(api, eng, {"id": "a" * 24, "ext": "png"}) is True
    assert api.completed == [("a" * 24, "Summe 17,39")]
    assert eng.seen == ["seite1.png"]


def test_vergebener_auftrag_wird_uebersprungen(png):
    api, eng = FakeApi([], claim_ok=False, src=png), FakeEngine()
    assert w.process_job(api, eng, {"id": "b" * 24, "ext": "png"}) is False
    assert api.completed == [] and api.failed == []


def test_fehler_der_engine_wird_gemeldet_und_der_worker_laeuft_weiter(png):
    api, eng = FakeApi([], src=png), FakeEngine(error=RuntimeError("kaputt"))
    assert w.process_job(api, eng, {"id": "c" * 24, "ext": "png"}) is True
    assert api.failed and "kaputt" in api.failed[0][1]


def test_download_fehler_wird_gemeldet(png):
    api = FakeApi([], download_ok=False, src=png)
    w.process_job(api, FakeEngine(), {"id": "d" * 24, "ext": "png"})
    assert api.failed and not api.completed


def test_pdf_wird_seitenweise_gelesen(tmp_path):
    pdfium = pytest.importorskip("pypdfium2")
    pdf = pdfium.PdfDocument.new()
    for _ in range(5):
        pdf.new_page(200, 300)
    src = tmp_path / "x.pdf"
    pdf.save(str(src))
    api, eng = FakeApi([], src=src), FakeEngine()
    w.process_job(api, eng, {"id": "e" * 24, "ext": "pdf"})
    assert eng.seen == ["seite1.png", "seite2.png", "seite3.png"]  # MAX_PAGES = 3
    assert api.completed[0][1].count("Summe") == 3


def test_grosses_bild_wird_verkleinert(png, tmp_path):
    from PIL import Image

    out = w.pages_as_images(png, tmp_path, 3, 2400)
    assert max(Image.open(out[0]).size) == 2400


def test_schleife_fragt_mit_wachsender_pause_ab(png):
    pausen = []
    api = FakeApi([{"id": "f" * 24, "ext": "png"}], src=png)
    w.run(api=api, engine=FakeEngine(), sleep=pausen.append, loops=3)
    assert len(api.completed) == 1
    assert pausen == [5.0, 10.0, 20.0]
