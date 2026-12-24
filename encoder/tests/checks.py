#!/usr/bin/env python3
"""Einzelprüfungen für encoder/tests/integration.sh. Jede Prüfung gibt eine Zeile „OK …“ oder „FEHLER …“ aus
und endet mit Exit 0 oder 1."""
import array
import base64
import json
import math
import os
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

WORK = os.environ.get("WORK_DIR", "/work")


def ok(name, detail=""):
    print("OK %s%s" % (name, (": " + detail) if detail else ""))
    sys.exit(0)


def fail(name, detail):
    print("FEHLER %s: %s" % (name, detail))
    sys.exit(1)


# Demuxer von FFmpeg je Content-Type des Streams. Der Mitschnitt beginnt mitten in einem Frame; ohne Vorgabe rät
# FFmpeg das Format und hält MP3 dann gelegentlich für ein Bild- oder Videoformat (Probe mit Wert 25,
# „misdetection possible“).
DEMUXERS = {"audio/mpeg": "mp3", "audio/aac": "aac", "audio/aacp": "aac"}


def read_stream(url, seconds, skip=0.0, headers=None):
    """Liest einen Stream; die ersten `skip` Sekunden (Burst beim Verbinden) werden verworfen.
    Liefert Daten, gelesene Sekunden und den Demuxer passend zum Content-Type (None, wenn unbekannt)."""
    request = urllib.request.Request(url, headers={"User-Agent": "radio-platform-integration", **(headers or {})})
    with urllib.request.urlopen(request, timeout=15) as response:
        content_type = (response.headers.get("Content-Type") or "").split(";")[0].strip().lower()
        start = time.monotonic()
        data = bytearray()
        while True:
            chunk = response.read(4096)
            if not chunk:
                break
            now = time.monotonic() - start
            if now >= skip:
                data += chunk
            if now >= skip + seconds:
                break
    return bytes(data), time.monotonic() - start - skip, DEMUXERS.get(content_type)


def demuxer_args(demuxer):
    return ["-f", demuxer] if demuxer else []


def probe(path, demuxer=None):
    """Erster Audiostrom per ffprobe; bei leerem Ergebnis steht die Meldung von ffprobe unter „error“."""
    out = subprocess.run(["ffprobe", "-v", "error", "-select_streams", "a:0", "-show_entries",
                          "stream=codec_name,profile,sample_rate,channels", "-of", "json", *demuxer_args(demuxer), path],
                         capture_output=True, text=True)
    streams = json.loads(out.stdout or "{}").get("streams", [])
    return streams[0] if streams else {"error": out.stderr.strip()[-300:]}


def packet_kbps(path, demuxer=None):
    """Bitrate aus Paketgröße und Spieldauer der Pakete. Unabhängig davon, wie schnell Icecast liefert
    (Puffer beim Verbinden, Aufholen nach einer Verzögerung)."""
    out = subprocess.run(["ffprobe", "-v", "error", "-select_streams", "a:0", "-show_entries",
                          "packet=size,duration_time", "-of", "json", *demuxer_args(demuxer), path], capture_output=True, text=True)
    size, duration = 0, 0.0
    for packet in json.loads(out.stdout or "{}").get("packets", []):
        try:
            size += int(packet["size"])
            duration += float(packet["duration_time"])
        except (KeyError, ValueError):
            continue
    return size * 8 / duration / 1000 if duration > 0 else 0.0


def mount(args):
    """mount URL codec profile kbps: Codec und Profil per ffprobe, Bitrate aus den Paketen (±20 %)."""
    url, codec, profile, kbps = args[0], args[1], args[2], int(args[3])
    name = "mount %s" % url.rsplit("8000", 1)[-1]
    try:
        data, _, demuxer = read_stream(url, 8, skip=4)
    except OSError as err:
        fail(name, "Stream nicht abrufbar (%s)" % err)
    if not data:
        fail(name, "Stream liefert keine Daten")
    with tempfile.NamedTemporaryFile(suffix=".bin", dir=WORK, delete=False) as fh:
        fh.write(data)
    info = probe(fh.name, demuxer)
    measured = packet_kbps(fh.name, demuxer)
    details = "codec=%s profile=%s rate=%s ch=%s %.0f kbps" % (info.get("codec_name"), info.get("profile"), info.get("sample_rate"), info.get("channels"), measured)
    if info.get("error"):
        details += " (ffprobe: %s)" % info["error"]
    if info.get("codec_name") != codec:
        fail(name, "erwartet Codec %s, gefunden %s" % (codec, details))
    if profile != "-" and info.get("profile") != profile:
        fail(name, "erwartet Profil %s, gefunden %s" % (profile, details))
    if abs(measured - kbps) > kbps * 0.2:
        fail(name, "erwartet etwa %d kbps, gemessen %s" % (kbps, details))
    ok(name, details)


def passthrough(args):
    """passthrough URL QUELLDATEI: 8 KB aus dem Mitschnitt stehen Byte für Byte in der (geschleiften) Quelldatei."""
    url, source = args
    name = "durchleitung %s" % url.rsplit("8000", 1)[-1]
    data, _, _ = read_stream(url, 10, skip=2)
    if len(data) < 32768:
        fail(name, "zu wenig Daten im Mitschnitt (%d Bytes)" % len(data))
    # Die Quelle läuft in Schleife: Ein Ausschnitt kann über das Dateiende reichen, darum zweimal aneinander.
    # Drei Stellen, damit ein einzelner Wechsel der Quelle die Prüfung nicht kippt; neu kodiert passt keine.
    looped = open(source, "rb").read() * 2
    for fraction in (0.25, 0.5, 0.75):
        start = int(len(data) * fraction)
        if data[start:start + 8192] in looped:
            ok(name, "8 KB unverändert gefunden")
    fail(name, "Mitschnitt enthält keine unveränderten Bytes der Quelle, der Stream wird neu kodiert")


def audible(args, headers=None, name=None):
    """audible URL [SEKUNDEN]: Der Stream liefert hörbaren Ton (mittlere Lautstärke über -45 dB)."""
    url = args[0]
    seconds = int(args[1]) if len(args) > 1 else 5
    name = name or "ton %s" % url.rsplit("8000", 1)[-1]
    try:
        data, measured, demuxer = read_stream(url, seconds, skip=2, headers=headers)
    except OSError as err:
        fail(name, "Stream nicht abrufbar (%s)" % err)
    if measured < seconds * 0.8 or not data:
        fail(name, "Stream bricht nach %.1f s ab" % measured)
    with tempfile.NamedTemporaryFile(suffix=".bin", dir=WORK, delete=False) as fh:
        fh.write(data)
    out = subprocess.run(["ffmpeg", "-nostdin", "-hide_banner", *demuxer_args(demuxer), "-i", fh.name, "-af", "volumedetect", "-f", "null", "-"], capture_output=True, text=True)
    mean = None
    for line in out.stderr.splitlines():
        if "mean_volume:" in line:
            mean = float(line.split("mean_volume:")[1].split("dB")[0])
    if mean is None:
        fail(name, "Ton nicht auswertbar: " + out.stderr.strip().splitlines()[-1] if out.stderr else "keine Ausgabe")
    if mean < -45:
        fail(name, "nur Stille (%.1f dB)" % mean)
    ok(name, "%.1f dB über %.0f s" % (mean, measured))


def tone(args):
    """tone URL HERTZ [SEKUNDEN]: Im Stream klingt vor allem ein Sinuston dieser Höhe. So ist hörbar, welche Quelle läuft."""
    url, hertz = args[0], float(args[1])
    seconds = int(args[2]) if len(args) > 2 else 4
    name = "ton %s bei %.0f Hz" % (url.rsplit("8000", 1)[-1], hertz)
    try:
        data, _, demuxer = read_stream(url, seconds, skip=2)
    except OSError as err:
        fail(name, "Stream nicht abrufbar (%s)" % err)
    rate = 8000
    out = subprocess.run(["ffmpeg", "-nostdin", "-v", "error", *demuxer_args(demuxer), "-i", "pipe:0", "-ac", "1", "-ar", str(rate), "-f", "s16le", "pipe:1"], input=data, capture_output=True)
    samples = array.array("h", out.stdout[:len(out.stdout) // 2 * 2])
    # Anteil des Tons an der ganzen Leistung, je Viertelsekunde nach Goertzel gerechnet.
    size, shares = rate // 4, []
    for start in range(0, len(samples) - size + 1, size):
        block = samples[start:start + size]
        total = sum(x * x for x in block)
        if total == 0:
            shares.append(0.0)
            continue
        factor, last, before = 2 * math.cos(2 * math.pi * hertz / rate), 0.0, 0.0
        for x in block:
            last, before = x + factor * last - before, last
        power = last * last + before * before - factor * last * before
        shares.append(2 * power / size / total)
    if len(shares) < seconds * 2:
        fail(name, "zu wenig Ton im Mitschnitt (%d Bytes)" % len(data))
    share = sorted(shares)[len(shares) // 2]
    if share < 0.6:
        fail(name, "Anteil nur %.0f %%, es läuft etwas anderes" % (share * 100))
    ok(name, "Anteil %.0f %%" % (share * 100))


def event(args):
    """event STATION TYP [TEXT]: Die Steuerung hat die Meldung erhalten; TEXT muss als gültiges UTF-8 darin stehen."""
    station, kind = args[0], args[1]
    text = args[2] if len(args) > 2 else None
    name = "meldung %s %s%s" % (station, kind, (" „%s“" % text) if text else "")
    deadline = time.monotonic() + 15
    seen = []
    while time.monotonic() < deadline:
        seen = []
        if os.path.exists(os.path.join(WORK, "events.jsonl")):
            with open(os.path.join(WORK, "events.jsonl"), encoding="utf-8") as fh:
                seen = [json.loads(line) for line in fh if line.strip()]
        for entry in seen:
            ev = entry.get("event") or {}
            if ev.get("station") == station and ev.get("type") == kind:
                if text is None:
                    ok(name)
                if text in json.dumps(ev.get("data"), ensure_ascii=False):
                    if not entry["valid_utf8"]:
                        fail(name, "Meldung ist kein gültiges UTF-8")
                    ok(name, json.dumps(ev.get("data"), ensure_ascii=False)[:160])
        time.sleep(1)
    matching = [e.get("raw", "")[:200] for e in seen if (e.get("event") or {}).get("station") == station]
    fail(name, "nicht erhalten; Meldungen dieses Senders: %s" % (matching or "keine"))


def socket_command(path, line, timeout=5):
    """Schickt einen Befehl an den Steuer-Socket von Liquidsoap und liefert die Antwort ohne die Zeile END."""
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as sock:
        sock.settimeout(timeout)
        sock.connect(path)
        sock.sendall((line + "\n").encode("utf-8"))
        data = b""
        while not data.rstrip().endswith(b"END"):
            chunk = sock.recv(65536)
            if not chunk:
                break
            data += chunk
        sock.sendall(b"quit\n")
    return data.decode("utf-8").rstrip().removesuffix("END").strip()


def sound_payload(active, on_air=None, draft=None):
    return json.dumps({"on_air": on_air or {}, "draft": draft or {}, "active": active, "ramp_ms": 300.0,
                       "draft_ramp_ms": 300.0, "meter_window_ms": 400.0, "meter_hold_seconds": 30.0,
                       "preview_idle_seconds": 20.0})


def sound_apply(args):
    """sound_apply SOCKET an|aus|grenzen: Werte über den Socket setzen; „grenzen“ muss abgelehnt werden."""
    path, mode = args[0], args[1]
    name = "klang über den socket: %s" % mode
    try:
        if mode == "grenzen":
            reply = socket_command(path, "sound.apply " + sound_payload(True, {"input_gain": 40.0, "agc_target": -14.0}, {"unbekannt": 1.0}))
            if not reply.startswith("error") or "input_gain" not in reply or "unbekannt" not in reply:
                fail(name, "nicht abgelehnt: %s" % reply[:200])
            after = json.loads(socket_command(path, "sound.meters"))
            ok(name, "abgelehnt, Sendung weiter bei processed=%s" % after["air"]["processed"])
        active = mode == "an"
        reply = socket_command(path, "sound.apply " + sound_payload(active, {"agc_target": -14.0, "agc_up": 2.0, "eq_enabled": 1.0, "eq_bass_gain": 3.0, "stereo_enabled": 1.0, "stereo_width": 0.2}, {"input_gain": 6.0}))
        if reply.startswith("error"):
            fail(name, reply[:200])
    except OSError as err:
        fail(name, "Socket nicht erreichbar (%s)" % err)
    ok(name, reply[:120])


def sound_meters(args):
    """sound_meters SOCKET an|aus: Pegel kommen, und die Sendung ist bearbeitet bzw. unbearbeitet."""
    path, mode = args[0], args[1]
    name = "pegel bei klang %s" % mode
    try:
        socket_command(path, "sound.meters")
        time.sleep(4)
        meters = json.loads(socket_command(path, "sound.meters"))
    except (OSError, ValueError) as err:
        fail(name, "keine Messwerte (%s)" % err)
    short = meters["input"]["short"]
    if meters["measuring_seconds"] < 3 or short is None or short < -60:
        fail(name, "Messung läuft nicht: %s" % json.dumps(meters)[:300])
    processed = meters["air"]["processed"]
    if mode == "an" and (processed < 0.99 or meters["air"]["agc_gain"] is None):
        fail(name, "Sendung nicht bearbeitet: %s" % json.dumps(meters["air"]))
    # Ein leiser Eingang (Prüfquelle um −27 LUFS) muss mit Regelverstärker lauter herauskommen. Ein Verlust in der
    # Kette (etwa durch stereo.width aus Liquidsoap 2.4.7) zeigt sich hier, „hörbar“ allein sieht ihn nicht.
    if mode == "an" and (meters["air"]["short"] is None or meters["air"]["short"] < short):
        fail(name, "Sendung leiser als der Eingang: Eingang %.1f LUFS, Sendung %s LUFS" % (short, meters["air"]["short"]))
    if mode == "aus" and processed > 0.01:
        fail(name, "Sendung noch bearbeitet: %s" % json.dumps(meters["air"]))
    ok(name, "Eingang %.1f LUFS, Sendung %s LUFS, Regelverstärker %s dB" % (short, meters["air"]["short"], meters["air"]["agc_gain"]))


def preview(args):
    """preview SOCKET URL TOKEN: Vorhören startet über den Socket, ohne Token abgelehnt, mit Token hörbar."""
    path, url, token = args
    name = "vorhören"
    try:
        state = json.loads(socket_command(path, "sound.preview start"))
    except (OSError, ValueError) as err:
        fail(name, "lässt sich nicht starten (%s)" % err)
    if not state.get("active"):
        fail(name, "nicht aktiv: %s" % state)
    time.sleep(1)
    for headers, label in ((None, "ohne Token"), ({"Authorization": "Basic " + base64.b64encode(b"control:falsch").decode()}, "mit falschem Token")):
        try:
            read_stream(url, 1, headers=headers)
            fail(name, "%s abgespielt" % label)
        except urllib.error.HTTPError as err:
            if err.code not in (401, 403):
                fail(name, "%s: Status %s statt 401" % (label, err.code))
        except OSError:
            pass
    audible([url, "4"], headers={"Authorization": "Basic " + base64.b64encode(("control:" + token).encode()).decode()}, name="vorhören mit token")


if __name__ == "__main__":
    command, rest = sys.argv[1], sys.argv[2:]
    {"mount": mount, "passthrough": passthrough, "audible": audible, "tone": tone, "event": event, "sound_apply": sound_apply,
     "sound_meters": sound_meters, "preview": preview}[command](rest)
