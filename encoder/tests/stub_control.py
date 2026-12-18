#!/usr/bin/env python3
"""Steht im Prüflauf für control: nimmt Meldungen des Encoders an und schreibt sie als JSON-Zeilen nach /work/events.jsonl."""
import json
import os
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

TOKEN = os.environ.get("CONTROL_TOKEN", "")
EVENTS = os.environ.get("EVENTS_FILE", "/work/events.jsonl")


class Handler(BaseHTTPRequestHandler):
    def do_POST(self):
        if self.path != "/api/internal/encoder/events":
            self.send_response(404)
            self.end_headers()
            return
        if self.headers.get("Authorization") != "Bearer " + TOKEN:
            self.send_response(401)
            self.end_headers()
            return
        body = self.rfile.read(int(self.headers.get("Content-Length", "0")))
        try:
            text = body.decode("utf-8")
            valid = True
        except UnicodeDecodeError:
            text = body.decode("utf-8", errors="replace")
            valid = False
        try:
            event = json.loads(text)
        except ValueError:
            event = None
        with open(EVENTS, "a", encoding="utf-8") as fh:
            fh.write(json.dumps({"valid_utf8": valid, "event": event, "raw": text}, ensure_ascii=False) + "\n")
        self.send_response(204)
        self.end_headers()

    def log_message(self, fmt, *args):
        sys.stderr.write("stub: " + fmt % args + "\n")


if __name__ == "__main__":
    ThreadingHTTPServer(("0.0.0.0", 8080), Handler).serve_forever()
