#!/usr/bin/env python3
"""Attrappe der Hetzner-Cloud-API für scale.sh.

eas bestellt und löscht hier Server wie bei Hetzner. Die Attrappe legt je Server eine Datei im Ordner
FAKE_CLOUD_STATE ab (<id>.json, nach dem Löschen <id>.deleted); scale.sh startet und entfernt dazu passend einen
Edge-Server als Container.

Umgebung: FAKE_CLOUD_TOKEN (Pflicht), FAKE_CLOUD_STATE (Vorgabe /state), FAKE_CLOUD_LISTEN (Vorgabe 0.0.0.0:8080),
FAKE_CLOUD_SERVER_LIMIT (Vorgabe 10, 1 bis 1000): mehr Server lehnt die Attrappe mit resource_limit_exceeded ab.
"""

import json
import os
import sys
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

STATE = os.environ.get("FAKE_CLOUD_STATE", "/state")
TOKEN = os.environ.get("FAKE_CLOUD_TOKEN", "")
LOCK = threading.Lock()


def setting(name, default, low, high):
    raw = os.environ.get(name, str(default))
    if not raw.isdigit() or not low <= int(raw) <= high:
        sys.exit(f"{name} muss eine ganze Zahl von {low} bis {high} sein, etwa {default}, ist aber „{raw}“.")
    return int(raw)


LIMIT = setting("FAKE_CLOUD_SERVER_LIMIT", 10, 1, 1000)


def stored(suffix):
    """Alle Server mit dieser Endung (.json = vorhanden, .deleted = gelöscht), nach Nummer geordnet."""
    found = []
    for name in os.listdir(STATE):
        stem, dot, ending = name.partition(".")
        if dot and ending == suffix and stem.isdigit():
            with open(os.path.join(STATE, name), encoding="utf-8") as handle:
                found.append(json.load(handle))
    return sorted(found, key=lambda server: server["id"])


def public(server):
    number = server["id"]
    return {
        "id": number,
        "name": server["name"],
        "status": "running",
        "labels": server["labels"],
        "public_net": {
            "ipv4": {"ip": f"192.0.2.{number % 250 + 1}"},
            "ipv6": {"ip": f"2001:db8:0:{number:x}::/64"},
        },
    }


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *_):
        pass

    def answer(self, status, body):
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def refuse(self, status, code, message):
        self.answer(status, {"error": {"code": code, "message": message}})

    def allowed(self):
        if TOKEN and self.headers.get("Authorization") == f"Bearer {TOKEN}":
            return True
        self.refuse(401, "unauthorized", "unable to authenticate")
        return False

    def do_GET(self):
        if not self.allowed():
            return
        url = urlparse(self.path)
        if url.path != "/v1/servers":
            return self.refuse(404, "not_found", "unknown path")
        wanted = [pair.split("=", 1) for pair in parse_qs(url.query).get("label_selector", [""])[0].split(",") if "=" in pair]
        with LOCK:
            servers = [s for s in stored("json") if all(s["labels"].get(key) == value for key, value in wanted)]
        self.answer(200, {"servers": [public(s) for s in servers], "meta": {"pagination": {"next_page": None}}})

    def do_POST(self):
        if not self.allowed():
            return
        if urlparse(self.path).path != "/v1/servers":
            return self.refuse(404, "not_found", "unknown path")
        try:
            body = json.loads(self.rfile.read(int(self.headers.get("Content-Length", "0"))))
            name, labels, user_data = body["name"], body.get("labels") or {}, body.get("user_data") or ""
        except (ValueError, KeyError, TypeError):
            return self.refuse(422, "invalid_input", "name is required")
        with LOCK:
            existing = stored("json")
            if len(existing) >= LIMIT:
                return self.refuse(403, "resource_limit_exceeded", "server limit exceeded")
            if any(server["name"] == name for server in existing):
                return self.refuse(409, "uniqueness_error", "server name is already used")
            number = 1 + max([s["id"] for s in existing + stored("deleted")], default=0)
            server = {"id": number, "name": name, "labels": labels, "user_data": user_data}
            target = os.path.join(STATE, f"{number}.json")
            with open(target + ".tmp", "w", encoding="utf-8") as handle:
                json.dump(server, handle)
            os.replace(target + ".tmp", target)
        print(f"Server {number} „{name}“ angelegt.", flush=True)
        self.answer(201, {"server": public(server), "action": {"status": "running"}})

    def do_DELETE(self):
        if not self.allowed():
            return
        parts = urlparse(self.path).path.split("/")
        if len(parts) != 4 or parts[:3] != ["", "v1", "servers"] or not parts[3].isdigit():
            return self.refuse(404, "not_found", "unknown path")
        source = os.path.join(STATE, f"{parts[3]}.json")
        with LOCK:
            if not os.path.exists(source):
                return self.refuse(404, "not_found", "server not found")
            os.replace(source, os.path.join(STATE, f"{parts[3]}.deleted"))
        print(f"Server {parts[3]} gelöscht.", flush=True)
        self.answer(200, {"action": {"status": "success"}})


def main():
    if not TOKEN:
        sys.exit("FAKE_CLOUD_TOKEN fehlt. Setze das Kennwort, das eas als HCLOUD_TOKEN mitschickt.")
    host, _, port = os.environ.get("FAKE_CLOUD_LISTEN", "0.0.0.0:8080").rpartition(":")
    if not host or not port.isdigit():
        sys.exit("FAKE_CLOUD_LISTEN muss Adresse und Port nennen, etwa 0.0.0.0:8080.")
    os.makedirs(STATE, exist_ok=True)
    print(f"Attrappe der Cloud hört auf {host}:{port}, höchstens {LIMIT} Server.", flush=True)
    ThreadingHTTPServer((host, int(port)), Handler).serve_forever()


if __name__ == "__main__":
    main()
