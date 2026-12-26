#!/usr/bin/env python3
"""Hilfen für cache.sh: nachgestellter Origin für HLS-Segmente, Links signieren, viele Abrufe zugleich.

  hls_cache_probe.py origin PORT DELAY_MS MAX_AGE   Origin: zählt Abrufe je Pfad, antwortet nach DELAY_MS
  hls_cache_probe.py link KEY PATH SESSION EXPIRES  Abfrage eines signierten Links
  hls_cache_probe.py burst COUNT BASE PATH KEY TTL  COUNT Abrufe zugleich, jeder mit eigenem Sitzungsschlüssel
"""
import base64
import hashlib
import hmac
import json
import os
import sys
import threading
import time
import urllib.error
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer


def signature(key, path, session, expires):
    return hmac.new(key.encode(), f"{path}\n{session}\n{expires}".encode(), hashlib.sha256).hexdigest()


def link(key, path, session, expires):
    return f"session={session}&expires={expires}&signature={signature(key, path, session, expires)}"


def new_session():
    return base64.urlsafe_b64encode(os.urandom(16)).decode().rstrip("=")


def origin(port, delay_ms, max_age):
    lock = threading.Lock()
    seen = {}

    class Handler(BaseHTTPRequestHandler):
        protocol_version = "HTTP/1.1"

        def log_message(self, *args):
            pass

        def answer(self, status, body, headers=()):
            data = body.encode()
            self.send_response(status)
            self.send_header("Content-Length", str(len(data)))
            for name, value in headers:
                self.send_header(name, value)
            self.end_headers()
            self.wfile.write(data)

        def do_GET(self):
            path, _, query = self.path.partition("?")
            if path == "/_stats":
                with lock:
                    self.answer(200, json.dumps(seen), [("Content-Type", "application/json")])
                return
            with lock:
                entry = seen.setdefault(path, {"count": 0, "queries": []})
                entry["count"] += 1
                entry["queries"].append(query)
            time.sleep(delay_ms / 1000)
            if "/missing/" in path:
                self.answer(404, "Diesen Stream gibt es nicht.\n", [("Cache-Control", "no-store"), ("Content-Type", "text/plain; charset=utf-8")])
                return
            self.answer(200, f"segment:{path}", [
                ("Content-Type", "video/mp2t" if path.endswith(".ts") else "audio/aac"),
                ("Cache-Control", f"public, max-age={max_age}"),
                ("Access-Control-Allow-Origin", "*"),
            ])

    ThreadingHTTPServer(("0.0.0.0", port), Handler).serve_forever()


def burst(count, base, path, key, ttl):
    expires = int(time.time()) + ttl
    start = threading.Barrier(count)
    results = [None] * count

    def fetch(index):
        url = f"{base}{path}?{link(key, path, new_session(), expires)}&src=web&player=p{index}"
        start.wait()
        try:
            with urllib.request.urlopen(url, timeout=30) as response:
                results[index] = (response.status, response.read().decode())
        except urllib.error.HTTPError as error:
            results[index] = (error.code, error.read().decode())
        except Exception as error:  # Verbindungsfehler zählen als eigener Ausgang
            results[index] = (0, str(error))

    threads = [threading.Thread(target=fetch, args=(i,)) for i in range(count)]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join()
    statuses = {}
    for status, _ in results:
        statuses[str(status)] = statuses.get(str(status), 0) + 1
    print(json.dumps({"statuses": statuses, "bodies": sorted({body for _, body in results})}))


def main():
    command = sys.argv[1] if len(sys.argv) > 1 else ""
    if command == "origin" and len(sys.argv) == 5:
        origin(int(sys.argv[2]), int(sys.argv[3]), int(sys.argv[4]))
    elif command == "link" and len(sys.argv) == 6:
        print(link(sys.argv[2], sys.argv[3], sys.argv[4], sys.argv[5]))
    elif command == "burst" and len(sys.argv) == 7:
        burst(int(sys.argv[2]), sys.argv[3], sys.argv[4], sys.argv[5], int(sys.argv[6]))
    else:
        sys.exit(__doc__)


if __name__ == "__main__":
    main()
