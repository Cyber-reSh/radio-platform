#!/usr/bin/env bash
# Gesamtlauf: control → encoder-agent → Liquidsoap → Icecast → balancer. Legt über die API einen Betreiber und einen
# Sender an, sendet eine MP3-Quelle und prüft Streams, Verteiler, Live-Daten, Statusseiten, Meldungen in der Datenbank,
# die Hörerstatistik über Traefik und Vector, den Mitschnitt sowie den Neustart nach einer Änderung samt Überbrückung für
# die Hörer.
# Umgebung: CONTROL_IMAGE, ENCODER_IMAGE, ICECAST_IMAGE, BALANCER_IMAGE, TOOLS_IMAGE, BUILD=0 (nicht bauen), KEEP=1 (nicht aufräumen),
# CSP_CHECK=required (die Prüfung der Oberfläche im Browser ist Pflicht; ohne Browser oder Node gilt sie sonst als übersprungen).
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && { pwd -W 2>/dev/null || pwd; })"
export CONTROL_IMAGE="${CONTROL_IMAGE:-radio-platform-control:test}"
export ENCODER_IMAGE="${ENCODER_IMAGE:-radio-platform-encoder:test}"
export ICECAST_IMAGE="${ICECAST_IMAGE:-radio-platform-icecast:test}"
export BALANCER_IMAGE="${BALANCER_IMAGE:-radio-platform-balancer:test}"
TOOLS_IMAGE="${TOOLS_IMAGE:-radio-platform-encoder-tools:test}"
PROJECT="radio-e2e-$$-$RANDOM"
COMPOSE=(docker compose -p "$PROJECT" -f "$ROOT/deploy/test/compose.yaml")
FAILURES=0
PASSWORD='E2E-Pruefung-mit-langem-Satz'

RESULTS="$(mktemp -d)"

cleanup() {
  rm -rf "$RESULTS"
  if [ "$FAILURES" -gt 0 ]; then
    for service in control worker recorder encoder icecast balancer traefik vector; do
      echo "--- Protokoll $service (Ende)"
      "${COMPOSE[@]}" logs --no-color --tail 40 "$service" 2>&1 | sed 's/^/    /'
    done
    echo "--- Protokoll Testquelle (Ende)"
    docker logs --tail 20 "$PROJECT-source" 2>&1 | sed 's/^/    /'
  fi
  [ "${KEEP:-0}" = 1 ] && { echo "Behalten: Compose-Projekt $PROJECT"; return; }
  docker ps -aq --filter "label=rp-e2e=$PROJECT" | xargs -r docker rm -f >/dev/null 2>&1
  "${COMPOSE[@]}" down -v --remove-orphans >/dev/null 2>&1
  # Das Arbeitsvolume legt der Lauf selbst an, außerhalb von Compose.
  docker volume rm "$PROJECT-work" >/dev/null 2>&1 || true
}
trap cleanup EXIT

report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }
die() { echo "FEHLER $1"; FAILURES=$((FAILURES + 1)); exit 1; }
# Wartet bis zu $1 Sekunden, bis der Befehl dahinter gelingt.
wait_for() { local limit="$1"; shift; for _ in $(seq 1 "$limit"); do "$@" && return 0; sleep 1; done; return 1; }
# Die Hilfscontainer liegen in beiden Netzen: im allgemeinen Netz und im Netz des Encoders, den sie direkt ansprechen.
tools() { docker run --rm --label "rp-e2e=$PROJECT" --network "${PROJECT}_default" --network "${PROJECT}_encoding" -v "$PROJECT-work:/work" "$TOOLS_IMAGE" "$@"; }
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
  docker build -q -f "$ROOT/balancer/Dockerfile" -t "$BALANCER_IMAGE" "$ROOT" >/dev/null || die "balancer-Abbild ließ sich nicht bauen"
  docker build -q -f "$ROOT/encoder/tests/tools.Dockerfile" -t "$TOOLS_IMAGE" "$ROOT" >/dev/null || die "Hilfsabbild ließ sich nicht bauen"
fi

# Gewartet wird auf die Dienste, die dauerhaft laufen; migrate endet nach der Migration von selbst.
out="$("${COMPOSE[@]}" up -d --wait --wait-timeout 180 control worker recorder encoder icecast balancer traefik vector 2>&1)"
report $? "stack startet (control, worker, recorder, encoder, icecast, balancer, traefik, vector)" "$out"
docker volume create --label "rp-e2e=$PROJECT" "$PROJECT-work" >/dev/null

tools sh -c 'ffmpeg -nostdin -loglevel error -f lavfi -i "anoisesrc=d=40:c=pink:a=0.2:seed=7" -f lavfi -i "sine=frequency=440:duration=40" \
  -filter_complex "[0][1]amix=inputs=2,aformat=channel_layouts=stereo" -ar 44100 -c:a libmp3lame -b:a 128k /work/source-128k.mp3'

code="$("${COMPOSE[@]}" exec -T control php bin/console app:setup-code | tr -d '\r\n')"
api POST /api/setup "{\"code\":\"$code\",\"name\":\"E2E Betrieb\",\"email\":\"betrieb@example.org\",\"password\":\"$PASSWORD\"}" >/dev/null
report $? "ersteinrichtung mit einrichtungscode"
meta_version="$(api GET /api/meta | json 'd["version"]')"
[ "$meta_version" = "$(tr -d '[:space:]' < "$ROOT/VERSION")" ]
report $? "oberfläche nennt die version aus VERSION" "gemeldet: $meta_version"
api POST /api/stations '{"slug":"e2e","name":"E2E-Sender"}' >/dev/null
report $? "sender angelegt"
# Doppelt abgeschickt (Issue 196): Vier gleiche Anfragen gleichzeitig ergeben einen Eintrag und drei verständliche Hinweise.
out="$(tools sh -c 'for i in 1 2 3 4; do curl -sS -o "/work/double-$i" -w "%{http_code}\n" -b /work/cookies -H "Content-Type: application/json" --data "{\"slug\":\"e2e-double\",\"name\":\"Doppelt\",\"codec\":\"mp3\",\"bitrate\":128,\"samplerate\":44100,\"channels\":2,\"add_to_new_stations\":false}" http://control:8080/api/stream-templates & done; wait' | sort | tr '\n' ' ')"
[ "$out" = '201 409 409 409 ' ]
report $? "vier gleiche anfragen gleichzeitig: eine gilt, drei bekommen einen hinweis" "$out"
api PATCH /api/stations/e2e '{"source_codec":"mp3","source_bitrate":128}' >/dev/null
report $? "quelle als mp3 128 kbps eingetragen"
# Neue Sender nehmen die Zuspielung nur mit TLS an; die Adresse ohne TLS gibt es erst mit der Erlaubnis des Senders.
connection="$(api GET /api/stations/e2e/connection)"
out="$(printf '%s' "$connection" | json '(d["ingest_legacy"], d["ingest_plain_available"], d["ingest_plain_allowed"])')"
[ "$out" = '(None, True, False)' ]
report $? "neuer sender zeigt keine adresse ohne tls" "$out"
api PATCH /api/stations/e2e '{"ingest_plain_allowed":true}' >/dev/null
report $? "zuspielung ohne tls für den sender erlaubt"
connection="$(api GET /api/stations/e2e/connection)"
port="$(printf '%s' "$connection" | json 'd["port"]')"
ingest_host="$(printf '%s' "$connection" | json 'd["ingest"]["host"]')"
legacy_host="$(printf '%s' "$connection" | json 'd["ingest_legacy"]["host"]')"
[ "$ingest_host" = e2e.in.radio.test ] && [ "$legacy_host" = e2e.in-legacy.radio.test ]
report $? "adressen der zuspielung je sender" "$ingest_host $legacy_host"
source_password="$(printf '%s' "$connection" | json 'd["password"]')"
[ -n "$port" ] && [ -n "$source_password" ]
report $? "zugangsdaten der quelle (port $port)"

# Netztrennung (Issue 67): Der Encoder verarbeitet fremde Audiodaten und erreicht nur, was er braucht.
reaches() { "${COMPOSE[@]}" exec -T "$1" bash -c "exec 3<>/dev/tcp/$2/$3" >/dev/null 2>&1; }
reaches encoder control 8080 && reaches encoder icecast 8000
report $? "der encoder erreicht control und icecast"
! reaches encoder postgres 5432 && ! reaches encoder traefik 80
report $? "der encoder erreicht weder die datenbank noch traefik"
! reaches balancer postgres 5432 && ! reaches icecast postgres 5432 && reaches control postgres 5432
report $? "die datenbank ist nur für control erreichbar"
out="$("${COMPOSE[@]}" exec -T control sh -c 'grep -E "CapEff|NoNewPrivs" /proc/self/status' | tr -s '\t\n' '  ')"
grep -q 'CapEff: 0000000000000000' <<< "$out" && grep -q 'NoNewPrivs: 1' <<< "$out"
report $? "control läuft ohne fähigkeiten und ohne neue rechte" "$out"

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

# Die Quelle verbindet sich wie ein Sendeprogramm immer wieder neu: Der Agent meldet „läuft“, sobald der Prozess
# gestartet ist, der Harbor lauscht erst etwas später, und jeder Neustart von Liquidsoap trennt die Quelle.
# Sie sendet wie ein Sendeprogramm an die Adresse des Senders mit TLS: Traefik → Gateway im Verteiler → Harbor. Der
# ganze Lauf hält die Verbindung damit weit länger offen als die Lesefrist von Traefik.
docker run -d --name "$PROJECT-source" --label "rp-e2e=$PROJECT" --network "${PROJECT}_default" -v "$PROJECT-work:/work" \
  "$TOOLS_IMAGE" sh -c 'while :; do
    ffmpeg -nostdin -loglevel warning -re -stream_loop -1 -i /work/source-128k.mp3 -c copy -content_type audio/mpeg \
      -legacy_icecast 1 -tls 1 -f mp3 "icecast://source:$1@$2:443/live"
    echo "Testquelle: Verbindung beendet, neuer Versuch"; sleep 1
  done' source "$source_password" "$ingest_host" >/dev/null
set_title() { tools curl -sf -o /dev/null "http://source:$source_password@encoder:$port/admin/metadata?mode=updinfo&mount=/live&song=Gesamtlauf%20-%20Erster%20Titel"; }
wait_for 30 set_title
report $? "titel gesetzt"

# Der Encoder schaltet den mp3-Stream erst nach dem Verbinden der Quelle von der Stille auf die Durchleitung um.
passthrough_active() { "${COMPOSE[@]}" logs --no-color encoder 2>&1 | grep 'durchleitung:3\] Switch to quelle' > /dev/null; }
wait_for 60 passthrough_active
report $? "der encoder leitet die quelle durch"
# Der Mitschnitt läuft ab hier nebenher; geprüft wird er weiter unten.
api PATCH /api/settings/recording.refresh_seconds '{"value":5}' >/dev/null && api PATCH /api/stations/e2e/recording '{"enabled":true}' >/dev/null
report $? "mitschnitt eingeschaltet"
sleep 4

# Vier Hörer gleichzeitig: Die Messungen stören einander nicht. Gemeldet wird in fester Reihenfolge.
measurements=('mount http://icecast:8000/e2e/aac-low aac HE-AACv2 48' 'mount http://icecast:8000/e2e/aac-high aac LC 128'
  'mount http://icecast:8000/e2e/mp3 mp3 - 128' 'passthrough http://icecast:8000/e2e/mp3 /work/source-128k.mp3')
pids=()
for i in "${!measurements[@]}"; do
  read -r -a args <<< "${measurements[$i]}"
  ( FAILURES=0; check "${args[@]}"; exit "$FAILURES" ) > "$RESULTS/measurement-$i" 2>&1 < /dev/null & pids+=("$!")
done
for i in "${!measurements[@]}"; do wait "${pids[$i]}" || FAILURES=$((FAILURES + 1)); cat "$RESULTS/measurement-$i"; done

[ "$(sql "select count(*) from source_events where type='source_connected'")" -ge 1 ]
report $? "datenbank: source_connected gespeichert"
sleep 2
[ "$(sql "select count(*) from track_plays where title='Erster Titel' and artist='Gesamtlauf'")" -ge 1 ]
report $? "datenbank: titel gespeichert"

# Verteiler: Weiterleitung mit Abfrage, Wiedergabeliste, deutscher 404, Durchleitung.
STREAM_HOST='stream.radio.test'
out="$(tools curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -H "Host: $STREAM_HOST" 'http://balancer:8080/e2e/mp3?src=web')"
[ "$out" = '302 https://origin.radio.test/e2e/mp3?src=web' ]
report $? "balancer leitet /e2e/mp3 mit ?src= weiter" "$out"
out="$(tools curl -s -H "Host: $STREAM_HOST" http://balancer:8080/e2e/aac-high.m3u)"
grep -q '^https://stream.radio.test/e2e/aac-high$' <<< "$out"
report $? "balancer liefert die wiedergabeliste" "$out"
out="$(tools curl -s -w ' %{http_code}' -H "Host: $STREAM_HOST" http://balancer:8080/gibtsnicht/mp3)"
case "$out" in "Diesen Stream gibt es nicht."*" 404") true ;; *) false ;; esac
report $? "balancer antwortet bei unbekannten adressen mit deutschem text" "$out"
api PATCH /api/stations/e2e/streams/mp3 '{"delivery_mode":"proxy"}' >/dev/null
report $? "mp3-stream auf durchleitung gestellt"
sleep 4
tools sh -c "curl -s --max-time 5 -H 'Host: $STREAM_HOST' http://balancer:8080/e2e/mp3 -o /work/proxy.mp3; ffprobe -v error -select_streams a:0 -show_entries stream=codec_name -of csv=p=0 /work/proxy.mp3" | grep -qx mp3
report $? "balancer leitet den mp3-stream durch"

# Live-Daten über den Worker und Statusseiten im alten Format.
api PATCH /api/settings/live.poll_interval_seconds '{"value":2}' >/dev/null
report $? "abfrage der live-daten auf 2 sekunden gestellt"
live=""
for _ in $(seq 1 20); do
  live="$(api GET /api/stations/e2e/live)"
  printf '%s' "$live" | json 'd["live"] is not None and d["live"]["source_connected"] and d["live"]["current_title"] == "Gesamtlauf - Erster Titel" and d["live"]["encoder_state"] == "running"' | grep -qx True && break
  sleep 1
done
printf '%s' "$live" | json 'd["live"]["source_connected"] and d["live"]["encoder_state"] == "running"' | grep -qx True
report $? "live-daten: quelle verbunden, encoder läuft, titel bekannt" "$live"
out="$(tools curl -s http://control:8080/status/e2e/currentsong)"
[ "$out" = 'Gesamtlauf - Erster Titel' ]
report $? "statusseite currentsong" "$out"
out="$(tools curl -s http://control:8080/status/e2e/shoutcast-7)"
grep -Eq '^<html><body>[0-9]+,1,[0-9]+,[0-9]+,[0-9]+,128,Gesamtlauf - Erster Titel</body></html>$' <<< "$out"
report $? "statusseite 7.html" "$out"

# Mitschnitt (Issue 178): Der Dienst „recorder“ hört am Icecast mit und schreibt ins Volume, control liefert die Dateien
# über Caddy aus. Er zählt dabei nicht als Hörer.
recording_ready() {
  recording="$(api GET /api/stations/e2e/recording)"
  printf '%s' "$recording" | json 'd["state"]["key"] == "recording" and d["used_bytes"] > 150000' | grep -qx True
}
wait_for 60 recording_ready
report $? "der mitschnitt läuft und legt ton ab" "$recording"
recorder_uncounted() {
  live="$(api GET /api/stations/e2e/live | json '(d["live"]["listeners_total"], [s["listeners"] for s in d["streams"] if s["template"] == "mp3"])')"
  mounted="$(tools curl -s http://icecast:8000/status-json.xsl | json '[s["listeners"] for s in (d["icestats"]["source"] if isinstance(d["icestats"]["source"], list) else [d["icestats"]["source"]]) if s["listenurl"].endswith("/e2e/mp3")]')"
  [ "$live" = '(0, [0])' ] && [ "$mounted" = '[1]' ]
}
wait_for 30 recorder_uncounted
report $? "icecast zählt den mitschnitt, die live-daten nicht" "live: $live, icecast: $mounted"
recorded_day="$(printf '%s' "$recording" | json 'd["recorded_days"][-1]')"
day="$(api GET "/api/stations/e2e/recordings?day=$recorded_day")"
file_url="$(printf '%s' "$day" | json 'd["files"][-1]["url"]')"
out="$(tools curl -s -b /work/cookies -D - -o /work/recorded.mp3 -r 1000-50999 "http://control:8080$file_url" | tr -d '\r')"
grep -q '^HTTP/1.1 206' <<< "$out" && grep -qi '^content-type: audio/mpeg$' <<< "$out" && grep -qi '^content-range: bytes 1000-50999/' <<< "$out" && ! grep -qi '^x-accel-redirect:' <<< "$out"
report $? "eine datei des mitschnitts lässt sich in teilen abrufen" "$out"
out="$(tools sh -c 'wc -c < /work/recorded.mp3; ffprobe -v error -select_streams a:0 -show_entries stream=codec_name -of csv=p=0 /work/recorded.mp3' | tr '\n' ' ')"
[ "$out" = '50000 mp3 ' ]
report $? "die datei enthält den ton des senders" "$out"
out="$(tools curl -s -o /dev/null -w '%{http_code}' "http://control:8080$file_url") $(tools curl -s -o /dev/null -w '%{http_code}' -H 'X-Accel-Redirect: /' "http://control:8080/recordings/")"
grep -Eq '^401 (404|200)$' <<< "$out" && ! tools curl -s "http://control:8080/recordings/" | grep -qi 'index of'
report $? "ohne anmeldung gibt es keine datei" "$out"
# Ausschnitt von vier Sekunden: Die Oberfläche holt genau diese Bytes und fügt sie aneinander.
span="$(printf '%s' "$day" | json '(lambda f, t: __import__("json").dumps({"from": (t.fromisoformat(f) + __import__("datetime").timedelta(seconds=2)).isoformat(), "to": (t.fromisoformat(f) + __import__("datetime").timedelta(seconds=6)).isoformat()}))(d["files"][-1]["from"], __import__("datetime").datetime)')"
excerpt="$(api POST /api/stations/e2e/recording-excerpts "$span")"
part="$(printf '%s' "$excerpt" | json '" ".join([str(len(d["parts"])), d["parts"][0]["url"], "%d-%d" % (d["parts"][0]["from_byte"], d["parts"][0]["to_byte"])])')"
read -r parts part_url part_range <<< "$part"
out="$(tools sh -c 'curl -s -b /work/cookies -o /work/excerpt.mp3 -r "$1" "http://control:8080$2"; ffprobe -v error -show_entries format=duration -of csv=p=0 /work/excerpt.mp3' sh "$part_range" "$part_url")"
[ "$parts" = 1 ] && awk -v d="$out" 'BEGIN { exit !(d > 3.8 && d < 4.2) }'
report $? "ein ausschnitt von vier sekunden ist vier sekunden lang" "$out sekunden, $excerpt"
# Beim Ausrollen endet der Dienst auf das Signal von Docker, statt bis zur Frist (10 Sekunden) zu warten.
started="$(date +%s)"; "${COMPOSE[@]}" stop recorder >/dev/null 2>&1; stopped=$(($(date +%s) - started))
[ "$stopped" -lt 9 ]
report $? "der mitschnitt endet auf das signal von docker" "$stopped sekunden"
"${COMPOSE[@]}" start recorder >/dev/null 2>&1
second_file() { [ "$(api GET "/api/stations/e2e/recordings?day=$recorded_day" | json 'len(d["files"])')" -ge 2 ]; }
wait_for 40 second_file
report $? "nach einem neustart schneidet er weiter mit"

# Altadressen: alter Shoutcast-Port 8040 mit Pfad / spielt den Stream, die Statusseite gibt es dort automatisch.
api POST /api/stations/e2e/aliases '{"port":8040,"path":"/","target_kind":"stream","stream":"mp3"}' >/dev/null
report $? "altadresse :8040/ angelegt"
sleep 4
tools sh -c "curl -s --max-time 5 'http://balancer:8040/;' -o /work/legacy.mp3; ffprobe -v error -select_streams a:0 -show_entries stream=codec_name -of csv=p=0 /work/legacy.mp3" | grep -qx mp3
report $? "alte shoutcast-adresse :8040/; spielt mp3"
out="$(tools curl -s http://balancer:8040/7.html)"
grep -Eq '^<html><body>[0-9]+,1,[0-9]+,[0-9]+,[0-9]+,128,Gesamtlauf - Erster Titel</body></html>$' <<< "$out"
report $? "statusseite 7.html über den alten port" "$out"
# Zuspielung ohne TLS über Traefik (8000): ein falscher Host wird mit deutschem Text abgewiesen, der richtige kommt
# beim Harbor an (der Sender ist schon verbunden, Liquidsoap lehnt die zweite Quelle ab).
out="$(tools sh -c 'printf "SOURCE /live HTTP/1.0\r\nHost: luebeck.in-legacy.radio.test\r\n\r\n" | curl -s --max-time 5 telnet://traefik:8000' 2>&1)"
grep -q 'Unter dieser Adresse nimmt die Plattform keinen Sender an' <<< "$out"
report $? "zuspielung ohne tls weist fremden host ab" "$out"
out="$(tools sh -c "printf 'SOURCE /live HTTP/1.0\r\nHost: $legacy_host:8000\r\nAuthorization: Basic c291cmNlOmZhbHNjaA==\r\n\r\n' | curl -s --max-time 5 telnet://traefik:8000" 2>&1)"
grep -q '^HTTP/1\.[01] 40[13]' <<< "$out" && ! grep -q 'Plattform' <<< "$out"
report $? "zuspielung ohne tls erreicht den harbor (falsches passwort wird abgelehnt)" "$out"
# Nimmt der Sender die Erlaubnis zurück, weist das Gateway den Eingang ohne TLS ab, sobald es die neue Tabelle hat.
api PATCH /api/stations/e2e '{"ingest_plain_allowed":false}' >/dev/null
plain_refused() {
  out="$(tools sh -c "printf 'SOURCE /live HTTP/1.0\r\nHost: $legacy_host:8000\r\nAuthorization: Basic c291cmNlOmZhbHNjaA==\r\n\r\n' | curl -s --max-time 5 telnet://traefik:8000" 2>&1)"
  grep -q '^HTTP/1\.[01] 403' <<< "$out" && grep -q 'nimmt die Zuspielung nur verschlüsselt an' <<< "$out"
}
wait_for 40 plain_refused
report $? "zuspielung ohne tls wird ohne erlaubnis des senders abgewiesen" "$out"
api PATCH /api/stations/e2e '{"ingest_plain_allowed":true}' >/dev/null

# Hörer-Adresse je Sender: <kürzel>.out mit Stream, Playlist und erst mit Haken den Shoutcast-Pfaden.
out="$(tools curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -H 'Host: e2e.out.radio.test' 'http://traefik/aac-high?src=web')"
[ "$out" = '302 https://origin.radio.test/e2e/aac-high?src=web' ]
report $? "hörer-adresse e2e.out leitet zum stream" "$out"
out="$(tools curl -s -o /dev/null -w '%{http_code}' -H 'Host: e2e.out.radio.test' 'http://traefik/;')"
[ "$out" = 404 ]
report $? "ohne shoutcast-haken gibt es keine shoutcast-adresse" "$out"
api PATCH /api/stations/e2e/streams/aac-high '{"shoutcast":true}' >/dev/null
report $? "aac-high shoutcast-kompatibel geschaltet"
sleep 4
out="$(tools curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -H 'Host: e2e.out.radio.test' 'http://traefik/;')"
[ "$out" = '302 https://origin.radio.test/e2e/aac-high' ]
report $? "shoutcast-adresse e2e.out/; führt zum aac-stream" "$out"
out="$(tools curl -s -H 'Host: e2e.out.radio.test' 'http://traefik/listen.pls?sid=1')"
grep -q '^File1=https://e2e.out.radio.test/aac-high$' <<< "$out"
report $? "shoutcast-playlist listen.pls" "$out"
out="$(tools curl -s -H 'Host: e2e.out.radio.test' 'http://traefik/stats?sid=1')"
grep -q '<SONGTITLE>Gesamtlauf - Erster Titel</SONGTITLE>' <<< "$out" && grep -q '<STREAMSTATUS>1</STREAMSTATUS>' <<< "$out"
report $? "shoutcast-statusseite stats" "$out"

# Zwischenspeicher im Abbild, nicht im Volume für var/: sonst überlebt er Updates, und neue Routen fehlen (#44).
out="$("${COMPOSE[@]}" exec -T control php bin/console debug:container --parameter=kernel.cache_dir 2>&1 | tr -d '\r')"
grep -q '/app/cache/prod' <<< "$out"
report $? "zwischenspeicher liegt im abbild unter /app/cache" "$out"
# /geoip gehört control im Abbild; ein neues Volume übernimmt den Besitzer (#49).
"${COMPOSE[@]}" exec -T control sh -c 'test -w /geoip'
report $? "control darf in /geoip schreiben"

# Player zum Einbetten: über die API anlegen, dann die öffentlichen Pfade auf der Hörer-Adresse über Traefik.
player="$(api POST /api/stations/e2e/players '{"name":"Gesamtlauf","src":"e2e-player","options":{"stream":"aac-high","fallback_stream":"mp3"}}')"
report $? "player über die api angelegt" "$player"
player_id="$(printf '%s' "$player" | json 'd["id"]')"
# Sendeplan: Eine Sendung läuft gerade. Der Player nennt sie; öffentlich wird der Plan erst mit der Freigabe.
show_id="$(api POST /api/stations/e2e/shows '{"name":"Prüfstunde","slots":[]}' | json 'd["id"]')"
out="$(api POST "/api/stations/e2e/shows/$show_id/exceptions" "{\"start\":\"$(date -d '-1 hour' +%FT%T%:z)\",\"end\":\"$(date -d '+1 hour' +%FT%T%:z)\"}")"
report $? "sendung im sendeplan angelegt" "$out"
out="$(tools curl -s -w ' %{http_code}' -H 'Host: e2e.out.radio.test' http://traefik/player/schedule.json)"
grep -q '"schedule_not_public"' <<< "$out" && grep -q ' 404$' <<< "$out"
report $? "sendeplan ohne freigabe: 404 mit erklärung" "$out"
api PATCH /api/stations/e2e/programme/publication '{"public":true}' >/dev/null
out="$(tools curl -s -H 'Host: e2e.out.radio.test' http://traefik/player/schedule.json)"
printf '%s' "$out" | json '[s["name"] for s in d["shows"]] == ["Prüfstunde"]' | grep -qx True
report $? "freigegebener sendeplan als json auf der hörer-adresse" "$out"
out="$(tools curl -s -D - -H 'Host: e2e.out.radio.test' 'http://traefik/player/schedule?theme=dark' | tr -d '\r')"
grep -q 'data-state="now"' <<< "$out" && grep -qi '^content-security-policy: .*frame-ancestors \*' <<< "$out" && ! grep -qi '^x-frame-options:' <<< "$out"
report $? "sendeplan als seite zum einbetten mit laufender sendung" "$(printf '%s' "$out" | head -n 20)"
out="$(tools curl -s -D - -o /dev/null -H 'Host: e2e.out.radio.test' -H 'Origin: https://www.sender.example' http://traefik/player.js | tr -d '\r')"
grep -q '^HTTP/1.1 200' <<< "$out" && grep -qi '^access-control-allow-origin: \*$' <<< "$out"
report $? "player.js auf der hörer-adresse mit cors" "$(printf '%s' "$out" | head -n 1)"
out="$(tools curl -s -H 'Host: e2e.out.radio.test' "http://traefik/player/$player_id.json")"
printf '%s' "$out" | json 'd["id"] and d["options"]["stream"] == "aac-high" and d["streams"]["aac-high"]["url"].endswith("/aac-high?src=e2e-player")' | grep -qx True
report $? "einstellungen des players als json" "$out"
out="$(tools curl -s -H 'Host: e2e.out.radio.test' "http://traefik/now-playing.json?player=$player_id")"
printf '%s' "$out" | json 'd["station"]["name"] != "" and "history" in d and d["show"]["name"] == "Prüfstunde"' | grep -qx True
report $? "now-playing mit sendername und laufender sendung" "$out"
# Titel und Pegel beantwortet der Verteiler aus dem Kurzzeitspeicher: Die Frist aus control (X-Edge-Cache) geht nicht
# an den Hörer, direkt bei control steht sie in der Antwort.
out="$(tools curl -s -D - -o /dev/null -H 'Host: e2e.out.radio.test' "http://traefik/now-playing.json?player=$player_id" | tr -d '\r')"
grep -q '^HTTP/1.1 200' <<< "$out" && ! grep -qi '^x-edge-cache:' <<< "$out" && grep -qi '^access-control-allow-origin: \*$' <<< "$out"
report $? "titel kommt über den verteiler (ohne frist-kopfzeile, mit cors)" "$out"
out="$(tools curl -s -D - -o /dev/null -H 'Host: e2e.out.radio.test' "http://control:8080/now-playing.json?player=$player_id" | tr -d '\r')"
grep -qi '^x-edge-cache: ttl-ms=5000, stale-ms=60000$' <<< "$out"
report $? "control nennt dem verteiler die frist für titel" "$out"
out="$(tools curl -s -w ' %{http_code}' -H 'Host: e2e.out.radio.test' 'http://traefik/now-playing/levels.json')"
grep -q '"peak"' <<< "$out" && grep -q ' 200$' <<< "$out"
report $? "pegel kommen über den verteiler" "$out"
out="$(tools curl -s -w ' %{http_code}' -H 'Host: fremd.out.radio.test' 'http://traefik/now-playing.json')"
grep -q '"station_not_found"' <<< "$out" && grep -q ' 404$' <<< "$out"
report $? "titel unter einer adresse ohne sender: 404 mit erklärung" "$out"
out="$(tools curl -s -w ' %{http_code}' -H 'Host: e2e.out.radio.test' "http://traefik/player/$player_id")"
grep -q '<radio-player data-player=' <<< "$out" && grep -q ' 200$' <<< "$out"
report $? "popup-seite des players" "$(printf '%s' "$out" | tail -c 40)"
out="$(tools curl -s -D - -o /dev/null -H "Host: $STREAM_HOST" -H 'Origin: https://www.sender.example' 'http://balancer:8080/e2e/aac-high?src=e2e-player' | tr -d '\r')"
grep -q '^HTTP/1.1 302' <<< "$out" && grep -qi '^access-control-allow-origin: \*$' <<< "$out"
report $? "weiterleitung des streams trägt cors" "$(printf '%s' "$out" | head -n 1)"
# Oberfläche im Browser (Issue 63): Jede Seite lädt angemeldet unter der Content-Security-Policy, die
# deploy/origin/compose.yaml ausliefert; Popup des Players und Sendeplan laden auf der Hörer-Adresse unter der
# Richtlinie, die sie selbst mitbringen. Vorher die Gegenprobe: Unter einer strengen Richtlinie muss der Prüfer Verstöße melden, sonst wäre
# sein „ohne Verstoß“ nichts wert. Der Browser läuft auf diesem Rechner und erreicht die Container über ihre Adressen
# im Netz des Prüfstands.
container_ip() { docker inspect "$PROJECT-$1-1" --format "{{(index .NetworkSettings.Networks \"${PROJECT}_default\").IPAddress}}"; }
csp_check() {
  command -v node >/dev/null 2>&1 || { echo 'Node fehlt auf diesem Rechner (gebraucht wird Version 22 oder neuer).'; return 3; }
  E2E_PASSWORD="$PASSWORD" node "$ROOT/tests/e2e/csp-check.mjs" --base "http://$(container_ip control):8080" \
    --map "MAP *.radio.test $(container_ip traefik)" --email betrieb@example.org --station e2e "$@" 2>&1
}
out="$(csp_check --policy "default-src 'none'" --routes /login --expect-violations)"; rc=$?
if [ $rc -eq 3 ] && [ "${CSP_CHECK:-auto}" != required ]; then
  echo "ÜBERSPRUNGEN oberfläche im browser gegen die content-security-policy: $(printf '%s' "$out" | tail -n 1) Mit CSP_CHECK=required zählt das als Fehler."
else
  report $rc "gegenprobe: der browser-prüfer meldet verstöße gegen eine strenge richtlinie" "$out"
  out="$(csp_check --own-policy-pages "http://e2e.out.radio.test/player/$player_id,http://e2e.out.radio.test/player/schedule")"
  report $? "oberfläche, popup des players und sendeplan laden ohne verstoß gegen ihre content-security-policy" "$out"
  # Anmeldung ohne Passwort im selben Browser: einmaliger Link vom Server, danach ein Passkey.
  link="$("${COMPOSE[@]}" exec -T control php bin/console app:login-link betrieb@example.org | tr -d '\r' | grep -m1 '^https://')"
  passkey_origin="$(sed -n 's/^  PASSKEY_ORIGIN: //p' "$ROOT/deploy/test/compose.yaml")"
  out="$(node "$ROOT/tests/e2e/passkey-check.mjs" --base "http://$(container_ip control):8080" --origin "$passkey_origin" --link "$link" 2>&1)"
  report $? "anmeldelink und passkey melden im browser an" "$out"
fi

api PATCH "/api/stations/e2e/players/$player_id" '{"enabled":false}' >/dev/null
out="$(tools curl -s -w ' %{http_code}' -H 'Host: e2e.out.radio.test' "http://traefik/player/$player_id.json")"
grep -q 'player_not_found' <<< "$out" && grep -q ' 404$' <<< "$out"
report $? "abgeschalteter player antwortet mit 404" "$out"

out="$(tools curl -s -H 'Authorization: Bearer e2e-traefik-token' http://control:8080/api/internal/traefik)"
[ "$out" = '{}' ]
report $? "traefik bekommt ohne geprüfte domain keine router" "$out"

# Hörerstatistik: drei Hörer mit eigenem Player und Verbreitungsweg über Traefik, einer bricht früh ab. Traefik schreibt
# jede beendete Verbindung ins Zugriffsprotokoll, Vector liefert sie an control, der Worker bildet Sitzungen und
# verdichtet. Die Weiterleitung des Verteilers (302) zählt nicht, nur das Hören am Origin. Der mp3-Mount steht hier
# schon auf Durchleitung und würde endlos streamen, deshalb fragt der Aufruf den aac-low-Mount an.
# Die Testhörer bleiben 3 bis 8 Sekunden; die Vorgabe von 60 Sekunden Mindestdauer würde sie alle ausblenden.
api PATCH /api/settings/stats.min_session_duration '{"value":2}' >/dev/null
report $? "mindestdauer einer sitzung auf 2 sekunden gestellt"
tools sh -c '
  listen() { curl -s -o /dev/null --max-time "$1" -A "$2" -H "Host: origin.radio.test" -H "Referer:$4" "http://traefik$3"; }
  curl -s -o /dev/null --max-time 5 -H "Host: stream.radio.test" "http://traefik/e2e/aac-low?src=web"
  listen 8 "Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0" "/e2e/aac-high?src=web" " https://www.zeitung.example/radio?leser=7" &
  listen 8 "RadioApp/2.1 (Android 14)" "/e2e/mp3?src=app&site=sender.example" " https://stream.radio.test/" &
  listen 3 "VLC/3.0.20 LibVLC/3.0.20" "/e2e/aac-low?src=tunein" "" &
  wait'
report 0 "drei hörer über traefik (8 s, 8 s, abbruch nach 3 s)"
sessions_ready() { [ "$(sql "select count(*) from stats_sessions")" -ge 3 ] && [ "$(sql "select count(*) from stats_dirty_hours")" -eq 0 ]; }
wait_for 60 sessions_ready
report $? "vector liefert, worker bildet sitzungen" "$(sql "select count(*) from stats_sessions") sitzungen, $(sql "select count(*) from stats_connections") verbindungen"
# ipv6_prefix_bits hält fest, wie viele Bit einer Adresse im Monat zählten; die Spalte enthält eine Länge von 32 bis 128.
[ "$(sql "select count(*) from ingest_batches")" -eq 0 ] && [ "$(sql "select count(*) from stats_connections")" -ge 3 ] && [ "$(sql "select count(*) from stats_connections where listener_key !~ '^[0-9a-f]{64}$'")" -eq 0 ] \
  && [ "$(sql "select count(*) from information_schema.columns where table_name like 'stats_%' and column_name ~ '(^|_)(ip|client|address)' and column_name <> 'ipv6_prefix_bits'")" -eq 0 ]
report $? "datenbank: rohzeilen nach der verarbeitung gelöscht, keine adresse gespeichert"
today="$("${COMPOSE[@]}" exec -T control php -r 'echo date("Y-m-d");' | tr -d '\r')"
stats="$(api GET "/api/stations/e2e/stats?from=$today&to=$today&group=channel")"
printf '%s' "$stats" | json 'd["totals"]["sessions"] == 3 and 16 <= d["totals"]["listening_seconds"] <= 24 and d["totals"]["peak_concurrent"] >= 1' | grep -qx True
report $? "kennzahlen: 3 sitzungen, rund 19 sekunden hördauer" "$(printf '%s' "$stats" | json 'd["totals"]')"
printf '%s' "$stats" | json 'sorted((r["channel"], r["sessions"]) for r in d["rows"]) == [("app", 1), ("tunein", 1), ("web", 1)]' | grep -qx True
report $? "verbreitungswege aus ?src=: app, tunein, web" "$(printf '%s' "$stats" | json 'd["rows"]')"
players="$(api GET "/api/stations/e2e/stats?from=$today&to=$today&group=player")"
printf '%s' "$players" | json 'len(d["rows"]) == 3' | grep -qx True
report $? "drei player erkannt" "$(printf '%s' "$players" | json '[(r.get("player"), r["sessions"]) for r in d["rows"]]')"
sites="$(api GET "/api/stations/e2e/stats?from=$today&to=$today&group=site")"
printf '%s' "$sites" | json 'sorted((r["site"], r["sessions"]) for r in d["rows"]) == [("", 1), ("sender.example", 1), ("zeitung.example", 1)]' | grep -qx True \
  && [ "$(sql "select count(*) from stats_sessions where referer is not null")" -eq 0 ]
report $? "zwei webseiten mit player, von der adresse bleibt nur der name" "$(printf '%s' "$sites" | json '[(r.get("site"), r["sessions"]) for r in d["rows"]]')"

# Überbrückung bei einem Neustart des Encoders (Issue 96): Der Agent legt je Format Stille ins Volume /standby, der
# Speiser im Icecast-Container hält damit je Stream einen versteckten Ausweich-Mount. Startet Liquidsoap neu, zieht
# Icecast den Hörer dorthin und danach zurück; die Verbindung bleibt bestehen.
icecast_admin() { tools curl -s --max-time 5 -u admin:e2e-icecast-admin "http://icecast:8000/admin/$1"; }
standby_ready() { icecast_admin listmounts | grep -q 'mount="/_standby/e2e/aac-high"'; }
standby_gone() { local list; list="$(icecast_admin listmounts)"; grep -q '<icestats>' <<< "$list" && ! grep -q 'mount="/_standby/' <<< "$list"; }
standby_peak() {
  icecast_admin stats | docker run --rm -i "$TOOLS_IMAGE" python3 -c 'import sys, xml.etree.ElementTree as ET
peaks = [s.findtext("listener_peak") or "0" for s in ET.fromstring(sys.stdin.read()).iter("source") if s.get("mount") == sys.argv[1]]
print(peaks[0] if peaks else "fehlt")' "$1"
}
# hold NAME SEKUNDEN: ein Hörer am Stream aac-high direkt am Origin. Er hört bis zu seiner eigenen Frist (curl endet
# dann mit 28) oder bis Icecast ihn trennt; Exit-Code und Bytes stehen danach in /work/NAME.txt.
hold() {
  docker run -d --name "$PROJECT-$1" --label "rp-e2e=$PROJECT" --network "${PROJECT}_default" -v "$PROJECT-work:/work" "$TOOLS_IMAGE" \
    sh -c 'size="$(curl -s -o /dev/null --max-time "$2" -w "%{size_download}" http://icecast:8000/e2e/aac-high)"; echo "$? $size" > "/work/$1.txt"' sh "$1" "$2" >/dev/null
}
held() { docker wait "$PROJECT-$1" >/dev/null; tools cat "/work/$1.txt" | tr -d '\r\n'; }

wait_for 90 standby_ready
report $? "ausweich-mount für aac-high steht bereit" "$(icecast_admin listmounts | tr -d '\n' | cut -c1-700)"
out="$("${COMPOSE[@]}" exec -T encoder sh -c 'ls /standby | sort | tr "\n" " "; stat -c "%U %a" /standby' | tr -d '\r')"
grep -Eq '^([0-9a-f]{64}\.bin ){3}manifest\.json encoder 755$' <<< "$out"
report $? "das volume gehört dem encoder: drei stille-dateien und das verzeichnis" "$out"
"${COMPOSE[@]}" exec -T icecast sh -c 'test -r /standby/manifest.json && ! touch /standby/probe 2>/dev/null'
report $? "icecast liest das volume und darf nicht hineinschreiben"
out="$(tools curl -s http://icecast:8000/status-json.xsl)"
grep -q '/e2e/aac-high' <<< "$out" && ! grep -q '_standby' <<< "$out"
report $? "die öffentliche statusseite zeigt die ausweich-mounts nicht" "$(printf '%s' "$out" | cut -c1-300)"

hold hold-on 30
sleep 4
api PATCH /api/stations/e2e '{"source_bitrate":96}' >/dev/null
out="$(wait_status 's.get("e2e", {}).get("restarts", 0) >= 1 and s["e2e"]["state"] == "running"' 30)"
report $? "änderung der quelle startet liquidsoap neu" "$out"
out="$(held hold-on)"
[ "${out%% *}" = 28 ] && [ "${out##* }" -ge 350000 ]
report $? "der hörer übersteht den neustart von liquidsoap (30 s verbunden, über 350 kb)" "curl-exit und bytes: $out"
out="$(standby_peak /_standby/e2e/aac-high)"
[ "$out" != fehlt ] && [ "$out" -ge 1 ]
report $? "der hörer lag während des neustarts auf dem ausweich-mount" "listener_peak: $out"

# Gegenprobe: Ohne Überbrückung trennt derselbe Neustart den Hörer. Danach wieder einschalten.
api PATCH /api/settings/encoder.standby_enabled '{"value":false}' >/dev/null
report $? "überbrückung in den einstellungen abgeschaltet"
wait_for 40 standby_gone
report $? "ohne überbrückung gibt es keinen ausweich-mount" "$(icecast_admin listmounts | tr -d '\n' | cut -c1-700)"
hold hold-off 30
sleep 4
api PATCH /api/stations/e2e '{"source_bitrate":128}' >/dev/null
out="$(wait_status 's.get("e2e", {}).get("restarts", 0) >= 2 and s["e2e"]["state"] == "running"' 30)"
report $? "zweite änderung startet liquidsoap erneut" "$out"
out="$(held hold-off)"
[ -n "$out" ] && [ "${out%% *}" != 28 ]
report $? "gegenprobe: ohne überbrückung trennt der neustart den hörer" "curl-exit und bytes: $out"
api PATCH /api/settings/encoder.standby_enabled '{"value":true}' >/dev/null
wait_for 120 standby_ready
report $? "wieder eingeschaltet steht der ausweich-mount erneut bereit" "$(icecast_admin listmounts | tr -d '\n' | cut -c1-700)"

if [ "$FAILURES" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; fi
