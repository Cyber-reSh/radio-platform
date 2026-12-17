# Attrappe für POST /api/ingest/access-log: antwortet den ersten MOCK_FAILURES Anfragen mit 503, danach mit 202.
# Angenommene Lieferungen landen als eine Zeile je Ereignis in /out/accepted.jsonl, abgelehnte zählt /out/rejected.
import json
import os
from http.server import BaseHTTPRequestHandler, HTTPServer

failures = int(os.environ.get("MOCK_FAILURES", "2"))
token = os.environ["MOCK_TOKEN"]
state = {"seen": 0}


class Handler(BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get("Content-Length", "0")))
        if self.headers.get("Authorization") != "Bearer " + token:
            self.send_response(401)
            self.end_headers()
            return
        state["seen"] += 1
        if state["seen"] <= failures:
            with open("/out/rejected", "a") as f:
                f.write("1\n")
            self.send_response(503)
            self.end_headers()
            return
        events = json.loads(body)
        with open("/out/accepted.jsonl", "a") as f:
            for event in events:
                f.write(json.dumps(event) + "\n")
        self.send_response(202)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(json.dumps({"accepted": len(events)}).encode())

    def log_message(self, *args):
        pass


os.makedirs("/out", exist_ok=True)
HTTPServer(("0.0.0.0", 8080), Handler).serve_forever()
