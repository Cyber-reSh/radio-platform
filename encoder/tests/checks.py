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


def hls_playlist(directory, variant):
    """Medienliste einer Qualität: ihre Zeilen und je Segment (Dauer, Datei, liegt hinter einer Sprungstelle)."""
    with open(os.path.join(directory, variant + ".m3u8"), encoding="utf-8") as fh:
        lines = [line.strip() for line in fh if line.strip()]
    segments, duration, jumped = [], 0.0, False
    for line in lines:
        if line == "#EXT-X-DISCONTINUITY":
            jumped = True
        elif line.startswith("#EXTINF:"):
            duration = float(line[len("#EXTINF:"):].split(",")[0])
        elif not line.startswith("#"):
            segments.append((duration, line, jumped))
    return lines, segments


def segment_title(path):
    """Titel aus dem ID3-Kopf eines Segments, leer ohne Titel."""
    out = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format_tags=title", "-of", "json", path], capture_output=True, text=True)
    return (json.loads(out.stdout or "{}").get("format", {}).get("tags", {}) or {}).get("title", "")


def hls_variant(args):
    """hls_variant ORDNER QUALITÄT PROFIL KBPS SEKUNDEN HÖCHSTZAHL: Liste und Segmente einer Qualität. Die Bitrate
    eines vollen Segments liegt höchstens 15 % neben der eingestellten."""
    directory, variant, profile, kbps, seconds, most = args[0], args[1], args[2], int(args[3]), int(args[4]), int(args[5])
    name = "hls %s" % variant
    try:
        lines, segments = hls_playlist(directory, variant)
    except OSError as err:
        fail(name, "Liste fehlt (%s)" % err)
    if not lines or lines[0] != "#EXTM3U":
        fail(name, "Liste beginnt nicht mit #EXTM3U: %s" % lines[:2])
    target = [int(line.split(":")[1]) for line in lines if line.startswith("#EXT-X-TARGETDURATION:")]
    if target != [seconds]:
        fail(name, "erwartet #EXT-X-TARGETDURATION:%d, gefunden %s" % (seconds, target))
    if not 3 <= len(segments) <= most:
        fail(name, "erwartet 3 bis %d Segmente in der Liste, gefunden %d" % (most, len(segments)))
    for _, entry, _ in segments:
        number, _, extension = entry.partition(".")
        if not number.isdigit() or extension != "aac":
            fail(name, "unerwarteter Eintrag in der Liste: %s" % entry)
        if not os.path.isfile(os.path.join(directory, variant, entry)):
            fail(name, "Segment %s steht in der Liste und fehlt im Ordner" % entry)
    full = [entry for duration, entry, _ in segments if duration >= seconds - 0.5]
    if not full:
        fail(name, "kein Segment mit voller Länge in der Liste: %s" % [round(d, 2) for d, _, _ in segments])
    path = os.path.join(directory, variant, full[-1])
    info = probe(path, "aac")
    measured = packet_kbps(path, "aac")
    details = "%d Segmente, %s: codec=%s profile=%s rate=%s ch=%s %.0f kbps" % (
        len(segments), full[-1], info.get("codec_name"), info.get("profile"), info.get("sample_rate"), info.get("channels"), measured)
    if info.get("codec_name") != "aac" or info.get("profile") != profile:
        fail(name, "erwartet AAC mit Profil %s, gefunden %s" % (profile, details))
    if abs(measured - kbps) > kbps * 0.15:
        fail(name, "erwartet etwa %d kbps, gemessen %s" % (kbps, details))
    ok(name, details)


def hls_title(args):
    """hls_title ORDNER QUALITÄT TITEL STATUS-URL MOUNT SEKUNDEN: Der Titel steht als ID3 in einem Segment der Liste,
    höchstens SEKUNDEN nachdem Icecast ihn für den Mount zeigt. Bei Icecast zählt das erste Wort des Titels, weil
    dessen Statusseite Umlaute je nach Zeichensatz anders schreibt."""
    directory, variant, title, status_url, mount_path, limit = args[0], args[1], args[2], args[3], args[4], float(args[5])
    name = "hls titel %s" % variant
    deadline = time.monotonic() + 45
    at_icecast = at_hls = None
    while time.monotonic() < deadline and (at_icecast is None or at_hls is None):
        now = time.monotonic()
        if at_icecast is None:
            try:
                with urllib.request.urlopen(status_url, timeout=5) as response:
                    sources = json.load(response).get("icestats", {}).get("source", [])
                for source in sources if isinstance(sources, list) else [sources]:
                    if source.get("listenurl", "").endswith(mount_path) and title.split(" ")[0] in (source.get("title") or ""):
                        at_icecast = now
            except (OSError, ValueError):
                pass
        if at_hls is None:
            try:
                _, segments = hls_playlist(directory, variant)
            except OSError:
                segments = []
            if any(title in segment_title(os.path.join(directory, variant, entry)) for _, entry, _ in segments[-3:]):
                at_hls = now
        time.sleep(0.5)
    if at_hls is None:
        fail(name, "kein Segment der Liste trägt den Titel „%s“" % title)
    if at_icecast is None:
        fail(name, "Icecast zeigt den Titel für %s nicht" % mount_path)
    if at_hls - at_icecast > limit:
        fail(name, "Titel erst %.1f s nach Icecast im Segment, erlaubt sind %.0f s" % (at_hls - at_icecast, limit))
    ok(name, "„%s“ im Segment %.1f s nach Icecast" % (title, at_hls - at_icecast))


def hls_resumed(args):
    """hls_resumed ORDNER LETZTE QUALITÄT…: Nach einem Neustart markiert jede Qualität die Sprungstelle, zählt hinter
    dem Segment LETZTE weiter, und jedes Segment der Liste liegt noch im Ordner."""
    directory, before, pending = args[0], int(args[1]), list(args[2:])
    name = "hls nach neustart"
    deadline = time.monotonic() + 60
    found = []
    while pending and time.monotonic() < deadline:
        for variant in list(pending):
            try:
                _, segments = hls_playlist(directory, variant)
            except OSError:
                continue
            if not any(jumped for _, _, jumped in segments):
                continue
            missing = [entry for _, entry, _ in segments if not os.path.isfile(os.path.join(directory, variant, entry))]
            if missing:
                fail(name, "%s: Segmente der Liste fehlen im Ordner: %s" % (variant, missing))
            last = int(segments[-1][1].split(".")[0])
            if last <= before:
                fail(name, "%s zählt nicht weiter: letztes Segment %d, vor dem Neustart %d" % (variant, last, before))
            kept = sum(1 for _, _, jumped in segments if not jumped)
            found.append("%s ab %d (%d ältere in der Liste)" % (variant, last, kept))
            pending.remove(variant)
        time.sleep(1)
    if pending:
        fail(name, "ohne #EXT-X-DISCONTINUITY in der Liste: %s" % ", ".join(pending))
    ok(name, "; ".join(found))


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
     "sound_meters": sound_meters, "preview": preview, "hls_variant": hls_variant, "hls_title": hls_title,
     "hls_resumed": hls_resumed}[command](rest)
