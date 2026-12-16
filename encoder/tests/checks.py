#!/usr/bin/env python3
"""Einzelprüfungen für encoder/tests/integration.sh. Jede Prüfung gibt eine Zeile „OK …“ oder „FEHLER …“ aus
und endet mit Exit 0 oder 1."""
import json
import os
import subprocess
import sys
import tempfile
import time
import urllib.request

WORK = os.environ.get("WORK_DIR", "/work")


def ok(name, detail=""):
    print("OK %s%s" % (name, (": " + detail) if detail else ""))
    sys.exit(0)


def fail(name, detail):
    print("FEHLER %s: %s" % (name, detail))
    sys.exit(1)


def read_stream(url, seconds, skip=0.0):
    """Liest einen Stream; die ersten `skip` Sekunden (Burst beim Verbinden) werden verworfen."""
    request = urllib.request.Request(url, headers={"User-Agent": "radio-platform-integration"})
    with urllib.request.urlopen(request, timeout=15) as response:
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
    return bytes(data), time.monotonic() - start - skip


def probe(path):
    out = subprocess.run(["ffprobe", "-v", "error", "-select_streams", "a:0", "-show_entries",
                          "stream=codec_name,profile,sample_rate,channels", "-of", "json", path],
                         capture_output=True, text=True)
    streams = json.loads(out.stdout or "{}").get("streams", [])
    return streams[0] if streams else {}


def packet_kbps(path):
    """Bitrate aus Paketgröße und Spieldauer der Pakete. Unabhängig davon, wie schnell Icecast liefert
    (Puffer beim Verbinden, Aufholen nach einer Verzögerung)."""
    out = subprocess.run(["ffprobe", "-v", "error", "-select_streams", "a:0", "-show_entries",
                          "packet=size,duration_time", "-of", "json", path], capture_output=True, text=True)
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
        data, _ = read_stream(url, 8, skip=4)
    except OSError as err:
        fail(name, "Stream nicht abrufbar (%s)" % err)
    if not data:
        fail(name, "Stream liefert keine Daten")
    with tempfile.NamedTemporaryFile(suffix=".bin", dir=WORK, delete=False) as fh:
        fh.write(data)
    info = probe(fh.name)
    measured = packet_kbps(fh.name)
    details = "codec=%s profile=%s rate=%s ch=%s %.0f kbps" % (info.get("codec_name"), info.get("profile"), info.get("sample_rate"), info.get("channels"), measured)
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
    data, _ = read_stream(url, 10, skip=2)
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


def audible(args):
    """audible URL [SEKUNDEN]: Der Stream liefert hörbaren Ton (mittlere Lautstärke über -45 dB)."""
    url = args[0]
    seconds = int(args[1]) if len(args) > 1 else 5
    name = "ton %s" % url.rsplit("8000", 1)[-1]
    try:
        data, measured = read_stream(url, seconds, skip=2)
    except OSError as err:
        fail(name, "Stream nicht abrufbar (%s)" % err)
    if measured < seconds * 0.8 or not data:
        fail(name, "Stream bricht nach %.1f s ab" % measured)
    with tempfile.NamedTemporaryFile(suffix=".bin", dir=WORK, delete=False) as fh:
        fh.write(data)
    out = subprocess.run(["ffmpeg", "-nostdin", "-hide_banner", "-i", fh.name, "-af", "volumedetect", "-f", "null", "-"], capture_output=True, text=True)
    mean = None
    for line in out.stderr.splitlines():
        if "mean_volume:" in line:
            mean = float(line.split("mean_volume:")[1].split("dB")[0])
    if mean is None:
        fail(name, "Ton nicht auswertbar: " + out.stderr.strip().splitlines()[-1] if out.stderr else "keine Ausgabe")
    if mean < -45:
        fail(name, "nur Stille (%.1f dB)" % mean)
    ok(name, "%.1f dB über %.0f s" % (mean, measured))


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


if __name__ == "__main__":
    command, rest = sys.argv[1], sys.argv[2:]
    {"mount": mount, "passthrough": passthrough, "audible": audible, "event": event}[command](rest)
