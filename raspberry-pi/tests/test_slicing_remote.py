"""Fernsteuerung des Slicing-Workers aus dem ERP (Lebenszeichen,
Einstellungen, Befehle, Update per Knopf)."""

import hashlib
import json

import pytest

import slicing_worker as sw


@pytest.fixture
def data_dir(tmp_path, monkeypatch):
    monkeypatch.setattr(sw.Config, "DOWNLOAD_DIRECTORY", tmp_path)
    return tmp_path


class Resp:
    def __init__(self, status, body=None, content=b""):
        self.status_code = status
        self._body = body
        self.content = content
        self.text = content.decode("utf-8", "replace") if content else json.dumps(body or {})

    def json(self):
        return self._body

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False


class Session:
    def __init__(self, posts=None, gets=None):
        self.headers = {}
        self.posts = posts or []
        self.gets = gets or []
        self.sent = []

    def post(self, url, json=None, timeout=None):
        self.sent.append((url, json))
        return self.posts.pop(0) if self.posts else Resp(200, {"interval": 60, "settings": {}, "command": None})

    def get(self, url, timeout=None):
        return self.gets.pop(0)


def remote(data_dir, session=None):
    r = sw.RemoteControl()
    r.session = session or Session()
    return r


# --- Einstellungen ---------------------------------------------------------


def test_einstellungen_aus_dem_erp_und_zurueck_auf_env(monkeypatch):
    for key, (attr, _lo, _hi) in sw.REMOTE_SETTINGS.items():
        monkeypatch.setattr(sw.Config, attr, sw._ENV_SETTINGS[key])
    applied = sw.apply_remote_settings({"slicer_timeout": 1200, "idle_poll_max": "30"})
    assert sw.Config.SLICER_TIMEOUT == 1200
    assert sw.Config.IDLE_POLL_MAX == 30
    assert applied["slicer_timeout"] == 1200

    sw.apply_remote_settings({})
    assert sw.Config.SLICER_TIMEOUT == sw._ENV_SETTINGS["slicer_timeout"]
    assert sw.Config.IDLE_POLL_MAX == sw._ENV_SETTINGS["idle_poll_max"]


def test_einstellungen_ausserhalb_der_grenzen_werden_ignoriert(monkeypatch):
    monkeypatch.setattr(sw.Config, "SLICER_TIMEOUT", sw._ENV_SETTINGS["slicer_timeout"])
    sw.apply_remote_settings({"slicer_timeout": 5, "download_attempts": "viele"})
    assert sw.Config.SLICER_TIMEOUT == sw._ENV_SETTINGS["slicer_timeout"]
    assert sw.Config.DOWNLOAD_ATTEMPTS == sw._ENV_SETTINGS["download_attempts"]


# --- Start des geladenen Programms ----------------------------------------


def test_geladenes_programm_startet_und_zaehlt_fehlstarts():
    state = {"sha256": "a" * 64, "version": "2.1.0", "builtin_sha": "b" * 64}
    action, new = sw.choose_loaded_code(state, True, "b" * 64)
    assert action == "start"
    assert new["starts_without_heartbeat"] == 1


def test_nach_drei_fehlstarts_laeuft_wieder_die_image_fassung():
    state = {"sha256": "a" * 64, "version": "2.1.0", "builtin_sha": "b" * 64, "starts_without_heartbeat": 3}
    action, new = sw.choose_loaded_code(state, True, "b" * 64)
    assert action == "rollback"
    assert new["disabled"] is True
    assert new["rollback_from"] == "2.1.0"
    assert sw.choose_loaded_code(new, True, "b" * 64)[0] == "skip"


def test_neu_gebautes_image_schlaegt_geladenes_programm():
    state = {"sha256": "a" * 64, "version": "2.1.0", "builtin_sha": "b" * 64}
    assert sw.choose_loaded_code(state, True, "c" * 64)[0] == "drop"


def test_kaputte_datei_wird_verworfen():
    state = {"sha256": "a" * 64, "version": "2.1.0", "builtin_sha": "b" * 64}
    assert sw.choose_loaded_code(state, False, "b" * 64)[0] == "drop"


def test_ohne_geladenes_programm_nichts_tun():
    assert sw.choose_loaded_code({}, False, "b" * 64)[0] == "skip"


# --- Lebenszeichen und Befehle --------------------------------------------


def test_lebenszeichen_meldet_version_und_pruefsumme(data_dir):
    r = remote(data_dir)
    sw.WORKER_STATE["last_error"] = "Auftrag 7: kaputt"
    p = r.payload()
    assert p["version"] == sw.WORKER_VERSION
    assert len(p["sha256"]) == 64
    assert p["code_source"] == "image"
    assert p["last_error"] == "Auftrag 7: kaputt"
    assert set(p["settings"]) == set(sw.REMOTE_SETTINGS)
    sw.WORKER_STATE["last_error"] = ""


def test_befehl_wird_fuer_die_hauptschleife_vorgemerkt_und_weckt(data_dir):
    r = remote(data_dir)
    geweckt = []
    r.on_command = lambda: geweckt.append(1)
    r.handle_answer({"interval": 60, "settings": {}, "command": {"id": "abc", "type": "restart"}})
    assert geweckt == [1]
    assert r.take_pending()["type"] == "restart"
    # Derselbe Befehl kommt bis zur Bestätigung noch einmal - nicht doppelt ausführen.
    r.handle_answer({"command": {"id": "abc", "type": "restart"}})
    assert r.take_pending() is None


def test_neustart_meldet_ergebnis_und_beendet(data_dir):
    session = Session()
    r = remote(data_dir, session)
    r.handle_answer({"command": {"id": "r1", "type": "restart"}})
    with pytest.raises(SystemExit):
        r.run_pending()
    assert session.sent[-1][1]["done"]["id"] == "r1"
    # Bestätigt: Ergebnisdatei ist weg.
    assert not sw.done_file().exists()


def test_unbestaetigtes_ergebnis_ueberlebt_den_neustart(data_dir):
    session = Session(posts=[Resp(503)])
    r = remote(data_dir, session)
    r.handle_answer({"command": {"id": "r2", "type": "restart"}})
    with pytest.raises(SystemExit):
        r.run_pending()
    assert sw.done_file().exists()
    neu = remote(data_dir)
    assert neu.done["id"] == "r2"
    neu.handle_answer({"command": {"id": "r2", "type": "restart"}})
    assert neu.take_pending() is None


def test_protokoll_wird_sofort_hochgeladen(data_dir):
    session = Session()
    r = remote(data_dir, session)
    job = data_dir / "job-12"
    job.mkdir()
    (job / "result.json").write_text('{"return_code": -21}')
    r.handle_answer({"command": {"id": "l1", "type": "logs"}})
    url, body = session.sent[0]
    assert url.endswith("/worker/logs")
    assert "job-12" in body["text"] and "-21" in body["text"]
    assert r.done["ok"] is True


def test_protokoll_verraet_kein_token(data_dir, monkeypatch):
    monkeypatch.setattr(sw.Config, "API_TOKEN", "geheim-123")
    sw.log.info("Token geheim-123 im Text")
    assert "geheim-123" not in sw.collect_logs()


# --- Update per Knopf -----------------------------------------------------


NEUER_CODE = b'WORKER_VERSION = "9.9.9"\nprint("hallo")\n'


def test_update_prueft_die_pruefsumme(data_dir):
    session = Session(gets=[Resp(200, content=NEUER_CODE)])
    r = remote(data_dir, session)
    ok, msg = r.install_update({"id": "u1", "sha256": "0" * 64, "version": "9.9.9"})
    assert not ok and "Prüfsumme" in msg
    assert not (sw.code_dir() / sw.CODE_FILENAME).exists()


def test_update_legt_programm_und_zustand_ab(data_dir):
    sha = hashlib.sha256(NEUER_CODE).hexdigest()
    session = Session(gets=[Resp(200, content=NEUER_CODE)])
    r = remote(data_dir, session)
    ok, msg = r.install_update({"id": "u2", "sha256": sha, "version": "9.9.9"})
    assert ok, msg
    assert (sw.code_dir() / sw.CODE_FILENAME).read_bytes() == NEUER_CODE
    state = sw.read_code_state()
    assert state["sha256"] == sha
    assert state["builtin_sha"] == r.builtin_sha
    assert state["starts_without_heartbeat"] == 0


def test_update_ohne_gueltiges_python_wird_abgelehnt(data_dir):
    kaputt = b"def (:\n"
    session = Session(gets=[Resp(200, content=kaputt)])
    r = remote(data_dir, session)
    ok, msg = r.install_update({"id": "u3", "sha256": hashlib.sha256(kaputt).hexdigest(), "version": "1"})
    assert not ok and "Python" in msg


def test_update_ohne_freigabe_im_erp(data_dir):
    session = Session(gets=[Resp(409, content=b'{"message":"Im ERP ist kein Update freigegeben."}')])
    r = remote(data_dir, session)
    ok, msg = r.install_update({"id": "u4", "sha256": "a" * 64, "version": "1"})
    assert not ok and "409" in msg


def test_geladenes_programm_bestaetigt_seinen_start(data_dir, monkeypatch):
    sw.write_code_state({"sha256": "a" * 64, "version": "2", "starts_without_heartbeat": 2})
    monkeypatch.setenv("LW16_WORKER_DELEGATED", "1")
    r = remote(data_dir)
    assert r.beat() is True
    assert sw.read_code_state()["starts_without_heartbeat"] == 0


def test_start_uebergibt_an_das_geladene_programm(data_dir, monkeypatch):
    code = sw.code_dir() / sw.CODE_FILENAME
    code.parent.mkdir(parents=True)
    code.write_bytes(NEUER_CODE)
    _, own_sha = sw.builtin_info()
    sw.write_code_state({"sha256": hashlib.sha256(NEUER_CODE).hexdigest(), "version": "9.9.9", "builtin_sha": own_sha})
    monkeypatch.delenv("LW16_WORKER_DELEGATED", raising=False)
    aufrufe = []
    monkeypatch.setattr(sw.os, "execve", lambda exe, args, env: aufrufe.append((args, env)))
    sw.start_loaded_code()
    args, env = aufrufe[0]
    assert args[-1] == str(code)
    assert env["LW16_WORKER_DELEGATED"] == "1"
    assert env["LW16_BUILTIN_SHA"] == own_sha
    assert sw.read_code_state()["starts_without_heartbeat"] == 1


def test_start_ohne_geladenes_programm_bleibt_bei_der_image_fassung(data_dir, monkeypatch):
    monkeypatch.delenv("LW16_WORKER_DELEGATED", raising=False)
    monkeypatch.setattr(sw.os, "execve", lambda *a: pytest.fail("darf nicht übergeben"))
    sw.start_loaded_code()


def test_befehl_bricht_die_leerlauf_pause_ohne_klingel_ab(data_dir):
    import threading
    import time as _time

    r = remote(data_dir)
    bell = sw.Doorbell(("slicing",), "")
    assert not bell.enabled
    threading.Timer(0.1, lambda: r.handle_answer({"command": {"id": "w1", "type": "restart"}})).start()
    start = _time.monotonic()
    r.idle_wait(bell, 30)
    assert _time.monotonic() - start < 5
