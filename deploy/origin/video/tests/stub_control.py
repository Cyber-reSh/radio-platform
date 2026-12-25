#!/usr/bin/env python3
"""Steht im Prüflauf der Videokodierung (transcode.sh) für control.

Beantwortet die drei Aufrufe der Annahme: Anmeldung (wie IngestAuth), Kodierplan (die Datei /work/plan.txt, die der
Prüflauf aus tests/plans/ wählt) und Meldungen. Jede Anfrage steht als JSON-Zeile in /work/requests.jsonl.
"""
import base64
import ipaddress
import json
import os
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlsplit

TOKEN = os.environ["INTERNAL_TOKEN_VIDEO"]
KEY = os.environ["STREAM_KEY"]
SLUG = os.environ.get("STATION_SLUG", "demo")
WORK = os.environ.get("WORK_DIR", "/work")
BASIC = "Basic " + base64.b64encode(("video:" + TOKEN).encode()).decode()


def record(entry):
    with open(os.path.join(WORK, "requests.jsonl"), "a", encoding="utf-8") as fh:
        fh.write(json.dumps(entry, ensure_ascii=False) + "\n")


def loopback(address):
    try:
        return ipaddress.ip_address(address).is_loopback
    except ValueError:
        return False


class Handler(BaseHTTPRequestHandler):
    def answer(self, status, body=b"", content_type="application/json"):
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def authorized(self):
        return self.headers.get("Authorization") in (BASIC, "Bearer " + TOKEN)

    def do_GET(self):
        url = urlsplit(self.path)
        prefix = "/api/internal/video/transcode/"
        if not url.path.startswith(prefix):
            return self.answer(404)
        if not self.authorized():
            return self.answer(401)
        record({"kind": "transcode", "station": url.path[len(prefix):], "query": url.query})
        plan = os.path.join(WORK, "plan.txt")
        if url.path[len(prefix):] != SLUG or not os.path.exists(plan):
            return self.answer(404, b'{"error":{"code":"video_off","message":"Kein Plan im Pruefstand."}}')
        with open(plan, "rb") as fh:
            self.answer(200, fh.read(), "text/plain; charset=utf-8")

    def do_POST(self):
        body = self.rfile.read(int(self.headers.get("Content-Length", "0")))
        try:
            data = json.loads(body.decode("utf-8"))
        except ValueError:
            data = None
        if not self.authorized() or not isinstance(data, dict):
            return self.answer(401)
        if self.path == "/api/internal/video/events":
            record({"kind": "event", "event": data})
            return self.answer(204)
        if self.path != "/api/internal/video/auth":
            return self.answer(404)
        action, protocol, path = data.get("action"), data.get("protocol"), data.get("path")
        key = data.get("password") or data.get("token") or parse_qs(data.get("query") or "").get("key", [""])[0]
        if action == "read":
            status = 200 if protocol == "rtsp" and loopback(data.get("ip") or "") else 403
        elif action == "publish":
            status = 200 if path == "live/" + SLUG and key == KEY else 401
        else:
            status = 403
        record({"kind": "auth", "action": action, "protocol": protocol, "path": path, "ip": data.get("ip"), "status": status})
        self.answer(status, b"{}")

    def log_message(self, fmt, *args):
        sys.stderr.write("stub: " + fmt % args + "\n")


if __name__ == "__main__":
    ThreadingHTTPServer(("0.0.0.0", 8080), Handler).serve_forever()
