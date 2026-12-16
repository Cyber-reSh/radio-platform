#!/usr/bin/env bash
# Gesamtlauf: control → encoder-agent → Liquidsoap → Icecast. Legt über die API einen Betreiber und einen Sender an,
# sendet eine MP3-Quelle und prüft Streams, Meldungen in der Datenbank und den Neustart nach einer Änderung.
# Umgebung: CONTROL_IMAGE, ENCODER_IMAGE, ICECAST_IMAGE, TOOLS_IMAGE, BUILD=0 (nicht bauen), KEEP=1 (nicht aufräumen).
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && { pwd -W 2>/dev/null || pwd; })"
export CONTROL_IMAGE="${CONTROL_IMAGE:-radio-platform-control:test}"
export ENCODER_IMAGE="${ENCODER_IMAGE:-radio-platform-encoder:test}"
export ICECAST_IMAGE="${ICECAST_IMAGE:-radio-platform-icecast:test}"
TOOLS_IMAGE="${TOOLS_IMAGE:-radio-platform-encoder-tools:test}"
PROJECT="radio-e2e-$$"
COMPOSE=(docker compose -p "$PROJECT" -f "$ROOT/deploy/test/compose.yaml")
FAILURES=0
PASSWORD='E2E-Pruefung-mit-langem-Satz'

cleanup() {
  if [ "$FAILURES" -gt 0 ]; then
    for service in control worker encoder; do
      echo "--- Protokoll $service (Ende)"
      "${COMPOSE[@]}" logs --no-color --tail 40 "$service" 2>&1 | sed 's/^/    /'
    done
  fi
  [ "${KEEP:-0}" = 1 ] && { echo "Behalten: Compose-Projekt $PROJECT"; return; }
  docker ps -aq --filter "label=rp-e2e=$PROJECT" | xargs -r docker rm -f >/dev/null 2>&1
  "${COMPOSE[@]}" down -v --remove-orphans >/dev/null 2>&1
}
trap cleanup EXIT

report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }
die() { echo "FEHLER $1"; FAILURES=$((FAILURES + 1)); exit 1; }
tools() { docker run --rm --label "rp-e2e=$PROJECT" --network "${PROJECT}_default" -v "$PROJECT-work:/work" "$TOOLS_IMAGE" "$@"; }
check() {
  local out rc
  out="$(tools python3 /opt/it/checks.py "$@" 2>&1)"; rc=$?
  if [ $rc -eq 0 ]; then printf '%s\n' "$out" | tail -n 1; else printf '%s\n' "$out"; FAILURES=$((FAILURES + 1)); fi
}
api() { # api METHOD PFAD [JSON] → Antwortkörper; Exit 1 bei HTTP-Fehler
  tools sh -c 'curl -sS --fail-with-body -b /work/cookies -c /work/cookies -H "Content-Type: application/json" -H "Accept: application/json" -X "$1" "http://control:8080$2" ${3:+--data "$3"}' sh "$@"
}
sql() { "${COMPOSE[@]}" exec -T postgres psql -U radio -d radio -tAc "$1"; }
json() { docker run --rm -i "$TOOLS_IMAGE" python3 -c 'import json,sys; d=json.load(sys.stdin); print(eval(sys.argv[1], {"d": d}))' "$1"; }

if [ "${BUILD:-1}" = 1 ]; then
  docker build -q -f "$ROOT/control/docker/Dockerfile" -t "$CONTROL_IMAGE" "$ROOT" >/dev/null || die "control-Abbild ließ sich nicht bauen"
  docker build -q -f "$ROOT/encoder/Dockerfile" -t "$ENCODER_IMAGE" "$ROOT" >/dev/null || die "Encoder-Abbild ließ sich nicht bauen"
  docker build -q -f "$ROOT/icecast/Dockerfile" -t "$ICECAST_IMAGE" "$ROOT" >/dev/null || die "Icecast-Abbild ließ sich nicht bauen"
  docker build -q -f "$ROOT/encoder/tests/tools.Dockerfile" -t "$TOOLS_IMAGE" "$ROOT" >/dev/null || die "Hilfsabbild ließ sich nicht bauen"
fi

"${COMPOSE[@]}" up -d --wait --wait-timeout 180 >/dev/null 2>&1
report $? "stack startet (control, worker, encoder, icecast)"
docker volume create --label "rp-e2e=$PROJECT" "$PROJECT-work" >/dev/null

tools sh -c 'ffmpeg -nostdin -loglevel error -f lavfi -i "anoisesrc=d=40:c=pink:a=0.2:seed=7" -f lavfi -i "sine=frequency=440:duration=40" \
  -filter_complex "[0][1]amix=inputs=2,aformat=channel_layouts=stereo" -ar 44100 -c:a libmp3lame -b:a 128k /work/source-128k.mp3'

code="$("${COMPOSE[@]}" exec -T control php bin/console app:setup-code | tr -d '\r\n')"
api POST /api/setup "{\"code\":\"$code\",\"name\":\"E2E Betrieb\",\"email\":\"betrieb@example.org\",\"password\":\"$PASSWORD\"}" >/dev/null
report $? "ersteinrichtung mit einrichtungscode"
api POST /api/stations '{"slug":"e2e","name":"E2E-Sender"}' >/dev/null
report $? "sender angelegt"
api PATCH /api/stations/e2e '{"source_codec":"mp3","source_bitrate":128}' >/dev/null
report $? "quelle als mp3 128 kbps eingetragen"
connection="$(api GET /api/stations/e2e/connection)"
port="$(printf '%s' "$connection" | json 'd["port"]')"
source_password="$(printf '%s' "$connection" | json 'd["password"]')"
[ -n "$port" ] && [ -n "$source_password" ]
report $? "zugangsdaten der quelle (port $port)"

wait_status() { # wait_status AUSDRUCK SEKUNDEN
  tools python3 - "$1" "$2" <<'PY'
import json, sys, time, urllib.request
expr, limit = sys.argv[1], int(sys.argv[2])
deadline = time.time() + limit
last = None
while time.time() < deadline:
    try:
        last = json.load(urllib.request.urlopen("http://encoder:9100/status", timeout=5))
        if eval(expr, {"s": {x["station"]: x for x in last}}):
            sys.exit(0)
    except Exception as err:
        last = str(err)
    time.sleep(1)
print(last)
sys.exit(1)
PY
}
out="$(wait_status 's.get("e2e", {}).get("state") == "running"' 30)"
report $? "agent startet liquidsoap für e2e" "$out"

docker run -d --label "rp-e2e=$PROJECT" --network "${PROJECT}_default" -v "$PROJECT-work:/work" "$TOOLS_IMAGE" \
  ffmpeg -nostdin -loglevel warning -re -stream_loop -1 -i /work/source-128k.mp3 -c copy -content_type audio/mpeg \
  -legacy_icecast 1 -f mp3 "icecast://source:$source_password@encoder:$port/live" >/dev/null
sleep 6
tools curl -sf -o /dev/null "http://source:$source_password@encoder:$port/admin/metadata?mode=updinfo&mount=/live&song=Gesamtlauf%20-%20Erster%20Titel"
report $? "titel gesetzt"

check mount http://icecast:8000/e2e/aac-low aac HE-AACv2 48
check mount http://icecast:8000/e2e/aac-high aac LC 128
check mount http://icecast:8000/e2e/mp3 mp3 - 128
check passthrough http://icecast:8000/e2e/mp3 /work/source-128k.mp3

[ "$(sql "select count(*) from source_events where type='source_connected'")" -ge 1 ]
report $? "datenbank: source_connected gespeichert"
sleep 2
[ "$(sql "select count(*) from track_plays where title='Erster Titel' and artist='Gesamtlauf'")" -ge 1 ]
report $? "datenbank: titel gespeichert"

api PATCH /api/stations/e2e '{"source_bitrate":96}' >/dev/null
out="$(wait_status 's.get("e2e", {}).get("restarts", 0) >= 1 and s["e2e"]["state"] == "running"' 30)"
report $? "änderung der quelle startet liquidsoap neu" "$out"

if [ "$FAILURES" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; fi
