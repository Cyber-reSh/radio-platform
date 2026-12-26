#!/usr/bin/env bash
# Prüft Traefik mit dem Start aus compose.yaml und traefik/dynamic.yml: Altports aus LEGACY_LISTENER_PORTS werden
# Eingänge und landen beim selben Port des Verteilers, das Zugriffsprotokoll enthält Hörer-Abrufe samt Parametern,
# aber keine Oberfläche, und Traefik öffnet die Datei nach USR1 neu. Dazu die Adressen je Sender: <kürzel>.OUT_DOMAIN
# geht über HTTP und HTTPS zum Verteiler, die Zuspielung über <kürzel>.INGEST_DOMAIN (TLS) und INGEST_LEGACY_PORT als
# TCP zum Gateway, auch länger als die Lesefrist von Traefik. Mit EDGE_DOMAIN holen Edge-Server die Streams angemeldet
# unter /_edge/ ab, und Namen unter EDGE_DOMAIN landen beim Icecast des Origin.
# Braucht Docker. Abbilder über TRAEFIK_IMAGE, PYTHON_IMAGE, ALPINE_IMAGE.
set -uo pipefail
export MSYS_NO_PATHCONV=1
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ORIGIN="${TRAEFIK_TEST_ORIGIN:-$HERE/..}"
TRAEFIK_IMAGE="${TRAEFIK_IMAGE:-traefik:v3.6}"
PYTHON_IMAGE="${PYTHON_IMAGE:-python:3.13-alpine}"
ALPINE_IMAGE="${ALPINE_IMAGE:-alpine:3.22}"
RUN="traefiktest-$$-$RANDOM"
FAILURES=0
report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }
RESULTS="$(mktemp -d)"
cleanup() {
  rm -rf "$RESULTS"
  docker rm -f "$RUN-traefik" "$RUN-traefik-bare" "$RUN-backend" "$RUN-client" "$RUN-source" "$RUN-source-legacy" > /dev/null 2>&1
  docker volume rm "$RUN-logs" > /dev/null 2>&1
  docker network rm "$RUN" > /dev/null 2>&1
}
trap "${KEEP:+:} cleanup" EXIT
docker network create "$RUN" > /dev/null
docker volume create "$RUN-logs" > /dev/null

# Attrappe für control, balancer und icecast: antwortet mit dem Port, auf dem die Anfrage ankam.
backend='import http.server, threading
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        body = ("port=%d path=%s\n" % (self.server.server_address[1], self.path)).encode()
        # control prüft die Zugangsdaten eines Edge-Servers; hier gilt genau ein Paar.
        if self.path == "/api/edge/relay-auth" and self.headers.get("Authorization") != "Basic ZWRnZS1ub3JkLWExOnJlbGF5":
            self.send_response(401); self.send_header("Content-Length", "0"); self.end_headers(); return
        self.send_response(200); self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)
    def log_message(self, *a): pass
for port in (8080, 8000, 8040):
    threading.Thread(target=http.server.ThreadingHTTPServer(("0.0.0.0", port), H).serve_forever).start()
# Gateway der Zuspielung (Port 9000): schickt alles zurück, was ankommt.
import socketserver
class E(socketserver.BaseRequestHandler):
    def handle(self):
        # Traefik muss die Adresse des Absenders per PROXY-Protokoll v2 voranstellen; ohne Kopf kommt nichts zurück.
        head = b""
        while len(head) < 16:
            head += self.request.recv(16 - len(head))
        if head[:12] != b"\r\n\r\n\x00\r\nQUIT\n": return
        rest = int.from_bytes(head[14:16], "big")
        while rest:
            rest -= len(self.request.recv(rest))
        while True:
            data = self.request.recv(65536)
            if not data: break
            self.request.sendall(data)
socketserver.ThreadingTCPServer.allow_reuse_address = True
threading.Thread(target=socketserver.ThreadingTCPServer(("0.0.0.0", 9000), E).serve_forever).start()'
docker run -d --name "$RUN-backend" --network "$RUN" --network-alias control --network-alias balancer --network-alias icecast \
  "$PYTHON_IMAGE" python -c "$backend" > /dev/null

# Alle Abrufe kommen aus einem Container, der offen bleibt: Ein eigener Container je Abruf kostet mehr als der Abruf.
docker run -d --name "$RUN-client" --network "$RUN" -v "$RUN-logs:/logs" "$ALPINE_IMAGE" sleep 3600 > /dev/null
client() { docker exec "$RUN-client" "$@"; }

# Start wie in compose.yaml: Eingänge aus LEGACY_LISTENER_PORTS, dazu die festen Schalter des Zugriffsprotokolls.
start="$(sed -n '/^  traefik:/,/^    command:/p' "$ORIGIN/compose.yaml" | sed -n '/- |/,/- traefik$/p' | sed '1d;$d' | sed 's/^        //; s/\$\$/$/g')"
args=(--entrypoints.web.address=:80 --entrypoints.websecure.address=:443 --entrypoints.web.forwardedHeaders.insecure=true --providers.file.filename=/etc/traefik/dynamic.yml
  --accesslog=true --accesslog.filepath=/logs/access.log --accesslog.format=json --accesslog.filters.statuscodes=200-299
  --accesslog.fields.headers.defaultmode=drop --accesslog.fields.headers.names.User-Agent=keep
  --accesslog.fields.headers.names.Referer=keep)
for a in "${args[@]}"; do
  case "$a" in *forwardedHeaders.insecure*) continue ;; esac
  grep -qF -- "- ${a%%=*}" "$ORIGIN/compose.yaml" || report 1 "compose.yaml setzt $a"
done
docker run -d --name "$RUN-traefik" --network "$RUN" --network-alias traefik -v "$RUN-logs:/logs" \
  -e PLATFORM_DOMAIN=radio.test -e PLATFORM_HOST=stream.radio.test -e APP_HOST=app.radio.test -e ORIGIN_HOST=origin.radio.test \
  -e TRAEFIK_HSTS_SECONDS=100 -e "TRAEFIK_CSP=default-src 'self'; script-src 'self'; frame-ancestors 'none'" -e "LEGACY_LISTENER_PORTS=8040, 8000" -e 'ORIGIN_BLOCKED_PATH_REGEX=(?i)(\.xsl|/geheim)$' \
  -e OUT_DOMAIN=out.radio.test -e INGEST_DOMAIN=in.radio.test -e INGEST_LEGACY_PORT=8010 -e INGEST_GATEWAY_PORT=9000 \
  -e EDGE_DOMAIN=edge.radio.test \
  --entrypoint sh "$TRAEFIK_IMAGE" -c "mkdir -p /etc/traefik && cat > /etc/traefik/dynamic.yml <<'YML'
$(cat "$ORIGIN/traefik/dynamic.yml")
YML
$start" traefik "${args[@]}" > /dev/null

get() { client wget -q -O - -U "$3" --header "Host: $2" "http://$RUN-traefik$1" 2>&1; }
until=$((SECONDS + 30))
until get :8040/ stream.radio.test probe | grep -q port= || [ "$SECONDS" -ge "$until" ]; do sleep 1; done

# Zuspielung: Kopf und Ton ohne Längenangabe kommen unverändert beim Gateway an, mit TLS über 443 (Servername) und
# ohne TLS über INGEST_LEGACY_PORT. Die TLS-Verbindung läuft länger als die Lesefrist von Traefik (60 s); sie beginnt
# deshalb hier und läuft neben den übrigen Prüfungen, ihr Ergebnis steht weiter unten.
source_client='import socket, ssl, sys, time
host, port, tls, seconds = sys.argv[1], int(sys.argv[2]), sys.argv[3] == "1", int(sys.argv[4])
raw = socket.create_connection(("traefik", port), timeout=20)
if tls:
    ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
    raw = ctx.wrap_socket(raw, server_hostname=host)
head = ("PUT /live HTTP/1.1\r\nHost: %s\r\nAuthorization: Basic c291cmNlOng=\r\nContent-Type: audio/mpeg\r\n\r\n" % host).encode()
raw.sendall(head)
sent = len(head); got = b""
end = time.time() + seconds
while True:
    chunk = bytes(range(256)) * 16
    raw.sendall(chunk); sent += len(chunk)
    while len(got) < sent:
        got += raw.recv(65536)
    if time.time() >= end: break
    time.sleep(1)
print("ok" if got.startswith(head) and len(got) == sent else "falsch %d von %d" % (len(got), sent))'
source() { docker run --rm --name "$1" --network "$RUN" "$PYTHON_IMAGE" python -c "$source_client" "${@:2}" 2>&1; }
source "$RUN-source" wismar.in.radio.test 443 1 75 > "$RESULTS/source" & source_pid=$!

out="$(get ':8040/visador.mp3?src=radiode' listen.visador.test 'TestPlayer/1.0')"
[ "$out" = "port=8040 path=/visador.mp3?src=radiode" ]
report $? "altport 8040 landet beim verteiler auf 8040 mit parametern" "$out"
out="$(get ':8000/live' listen.visador.test 'TestPlayer/1.0')"
[ "$out" = "port=8000 path=/live" ]
report $? "altport 8000 mit leerzeichen in der liste" "$out"
out="$(get '/wismar/aac?src=web' stream.radio.test 'Hoerer/2.0')"
[ "$out" = "port=8080 path=/wismar/aac?src=web" ]
report $? "hörer-adresse landet beim verteiler" "$out"
# Die Oberfläche antwortet über HTTPS mit 200 und fiele damit in den Filter der Statuscodes, stünde sie im Protokoll.
out="$(client wget -q -O - --no-check-certificate -U 'Browser/1.0' \
  --header 'Host: app.radio.test' "https://$RUN-traefik/api/me" 2>&1)"
[ "$out" = "port=8080 path=/api/me" ]
report $? "oberfläche antwortet über https" "$out"
# Origin: Streams gehen an Icecast. Statusseiten und Verwaltung von Icecast sind von außen gesperrt, die Liste der
# gesperrten Pfade kommt aus ORIGIN_BLOCKED_PATH_REGEX (hier mit dem zusätzlichen Pfad /geheim).
out="$(get '/visador/mp3' origin.radio.test 'Origin/1.0')"
[ "$out" = "port=8000 path=/visador/mp3" ]
report $? "origin reicht streams an icecast durch" "$out"
for path in /status-json.xsl /status.xsl /STATUS-JSON.XSL /server_version.xsl /admin/stats /admin /geheim; do
  out="$(get "$path" origin.radio.test 'Neugier/1.0')"
  ! grep -q 'port=' <<< "$out"
  report $? "origin sperrt $path" "$out"
done
grep -qF 'ORIGIN_BLOCKED_PATH_REGEX: ${ORIGIN_BLOCKED_PATH_REGEX:-(?i)\.xsl$$}' "$ORIGIN/compose.yaml"
report $? "compose.yaml sperrt in der vorgabe die xsl-seiten von icecast"

# Hinter einem vorgelagerten Proxy kommt die Oberfläche über HTTP mit X-Forwarded-Proto: https an.
behind_proxy() { client wget -q -S -O - -U 'Browser/1.0' \
  --header 'Host: app.radio.test' --header 'X-Forwarded-Proto: https' "http://$RUN-traefik$1" 2>&1; }
out="$(behind_proxy /api/me)"
for header in 'Strict-Transport-Security: max-age=100' 'X-Frame-Options: DENY' 'X-Content-Type-Options: nosniff' 'Referrer-Policy: same-origin' "Content-Security-Policy: default-src 'self'; script-src 'self'; frame-ancestors 'none'"; do
  grep -qi "$header" <<< "$out"
  report $? "oberfläche hinter dem proxy sendet $header" "$out"
done
out="$(behind_proxy /api/internal/traefik)"
! grep -q 'port=8080' <<< "$out" && grep -q '404' <<< "$out"
report $? "interne pfade sind hinter dem proxy gesperrt" "$out"

# Hörer-Adresse je Sender über HTTP und HTTPS; andere Ebenen gehen nicht dorthin.
out="$(get '/mp3?src=web' wismar.out.radio.test 'Hoerer/4.0')"
[ "$out" = "port=8080 path=/mp3?src=web" ]
report $? "hörer-adresse je sender über http" "$out"
out="$(client wget -q -S -O - --no-check-certificate --header 'Host: wismar.out.radio.test' \
  "https://$RUN-traefik/;" 2>&1)"
grep -q 'port=8080 path=/;' <<< "$out"
report $? "hörer-adresse je sender über https" "$out"
out="$(get '/mp3' a.wismar.out.radio.test 'Hoerer/4.0')"
! grep -q 'port=' <<< "$out"
report $? "zweite ebene unter OUT_DOMAIN geht nicht zum verteiler" "$out"

# Player auf der Hörer-Adresse: Datei, Einstellungen und Popup gehen an control, Titel und Pegel an den Verteiler
# (Kurzzeitspeicher), alles ohne Zugriffsprotokoll. Der Stream daneben geht weiter an den Verteiler.
for path in /player.js /player-0.9.0.js /player/0190a0b0-0000-7000-8000-000000000000.json /now-playing.json?player=x /now-playing/levels.json; do
  out="$(get "$path" wismar.out.radio.test 'Spieler/1.0')"
  [ "$out" = "port=8080 path=$path" ]
  report $? "player-pfad $path erreicht seinen dienst" "$out"
done
# Die Attrappe antwortet für control und Verteiler gleich; welcher Dienst Titel und Pegel bekommt, zeigt die Regel.
router_block() { sed -n "/^    $1:\$/,/^    [a-z-]*:\$/p" "$ORIGIN/traefik/dynamic.yml" | sed '$d'; }
for router in out-feed out-feed-http; do
  block="$(router_block "$router")"
  grep -q 'PathPrefix(`/now-playing`)' <<< "$block" && grep -q '^      service: balancer$' <<< "$block"
  report $? "$router schickt titel und pegel zum verteiler" "$block"
  grep -q 'accessLogs: false' <<< "$block"
  report $? "$router schreibt kein zugriffsprotokoll" "$block"
done
for router in out-player out-player-http; do
  block="$(router_block "$router")"
  grep -q '^      service: control$' <<< "$block" && ! grep -q 'now-playing' <<< "$block"
  report $? "$router führt titel und pegel nicht mehr an control" "$block"
done
out="$(client wget -q -O - --no-check-certificate --header 'Host: wismar.out.radio.test' \
  -U 'Spieler/1.0' "https://$RUN-traefik/player.js" 2>&1)"
[ "$out" = "port=8080 path=/player.js" ]
report $? "player-datei über https" "$out"

# Edge-Server (EDGE_DOMAIN): Sie holen Liste und Streams unter /_edge/ über HTTPS ab und melden sich dabei an.
edge() { # edge PFAD [ANMELDUNG] → Antwort über HTTPS an der Origin-Adresse
  client wget -q -O - --no-check-certificate -U 'Icecast-Relay/1.0' --header 'Host: origin.radio.test' \
    ${2:+--header "Authorization: Basic $2"} "https://$RUN-traefik$1" 2>&1
}
edge_login=ZWRnZS1ub3JkLWExOnJlbGF5
out="$(edge /_edge/admin/streamlist.txt "$edge_login")"
[ "$out" = "port=8080 path=/api/edge/streamlist" ]
report $? "edge: die liste der streams beantwortet control" "$out"
out="$(edge '/_edge/visador/mp3' "$edge_login")"
[ "$out" = "port=8000 path=/visador/mp3" ]
report $? "edge: ein angemeldeter abruf erreicht den stream am icecast" "$out"
out="$(edge '/_edge/visador/mp3')"
! grep -q 'port=' <<< "$out" && grep -q '401' <<< "$out"
report $? "edge: ohne anmeldung gibt es keinen stream" "$out"
out="$(edge '/_edge/visador/mp3' ZnJlbWQ6ZmFsc2No)"
! grep -q 'port=' <<< "$out"
report $? "edge: falsche zugangsdaten bekommen keinen stream" "$out"
# HLS-Segmente für den Zwischenspeicher der Edge-Server beantwortet der Verteiler (Port 8080), mit derselben Anmeldung.
out="$(edge '/_edge/hls/visador/aac-96/5.aac?session=s&expires=1&signature=x' "$edge_login")"
[ "$out" = "port=8080 path=/hls/visador/aac-96/5.aac?session=s&expires=1&signature=x" ]
report $? "edge: ein angemeldeter abruf eines hls-segments erreicht den verteiler" "$out"
out="$(edge '/_edge/hls/visador/aac-96/5.aac?session=s&expires=1&signature=x')"
! grep -q 'port=' <<< "$out" && grep -q '401' <<< "$out"
report $? "edge: ohne anmeldung gibt es kein hls-segment" "$out"
# Segmente mit Bild nehmen denselben Weg.
out="$(edge '/_edge/video/visador/720p/5.ts?session=s&expires=1&signature=x' "$edge_login")"
[ "$out" = "port=8080 path=/video/visador/720p/5.ts?session=s&expires=1&signature=x" ]
report $? "edge: ein angemeldeter abruf eines bildsegments erreicht den verteiler" "$out"
out="$(edge '/_edge/video/visador/720p/5.ts?session=s&expires=1&signature=x')"
! grep -q 'port=' <<< "$out" && grep -q '401' <<< "$out"
report $? "edge: ohne anmeldung gibt es kein bildsegment" "$out"
out="$(edge '/_edge/videos/visador/720p/5.ts' "$edge_login")"
[ "$out" = "port=8000 path=/videos/visador/720p/5.ts" ]
report $? "edge: ein pfad neben dem für bild bleibt beim icecast" "$out"
block="$(router_block edge-hls)"
grep -q '^      service: balancer$' <<< "$block" && grep -q 'middlewares: \[edge-relay-auth, edge-relay-path\]' <<< "$block" && grep -q 'accessLogs: false' <<< "$block"
report $? "edge: der weg für hls-segmente führt zum verteiler, mit anmeldung und ohne zugriffsprotokoll" "$block"
for path in /_edge/admin/stats /_edge/admin/listclients; do
  out="$(edge "$path" "$edge_login")"
  ! grep -q 'path=/admin' <<< "$out"
  report $? "edge: $path erreicht die verwaltung von icecast nicht" "$out"
done
out="$(client wget -q -O - -U 'Icecast-Relay/1.0' --header 'Host: origin.radio.test' --header "Authorization: Basic $edge_login" "http://$RUN-traefik/_edge/visador/mp3" 2>&1)"
[ "$out" != "port=8000 path=/visador/mp3" ]
report $? "edge: ohne tls gibt es den weg der relays nicht" "$out"
# Namen unter EDGE_DOMAIN, die auf den Origin zeigen (abgebauter Edge-Server): derselbe Stream vom Icecast des Origin.
out="$(get '/visador/mp3?src=app' edge-nord-a1.edge.radio.test 'Hoerer/5.0')"
[ "$out" = "port=8000 path=/visador/mp3?src=app" ]
report $? "edge: ein name unter EDGE_DOMAIN bekommt den stream vom origin" "$out"
out="$(client wget -q -O - --no-check-certificate -U 'Hoerer/5.1' --header 'Host: edge-nord-a1.edge.radio.test' "https://$RUN-traefik/visador/aac" 2>&1)"
[ "$out" = "port=8000 path=/visador/aac" ]
report $? "edge: dasselbe über https" "$out"
for path in /admin/stats /status-json.xsl /geheim; do
  out="$(get "$path" edge-nord-a1.edge.radio.test 'Neugier/2.0')"
  ! grep -q 'port=' <<< "$out"
  report $? "edge: ein name unter EDGE_DOMAIN sperrt $path" "$out"
done
out="$(get '/visador/mp3' a.edge-nord-a1.edge.radio.test 'Hoerer/5.0')"
! grep -q 'port=' <<< "$out"
report $? "edge: zweite ebene unter EDGE_DOMAIN geht nirgends hin" "$out"

# Zuspielung über TLS seit dem Start der Prüfungen (oben), über den Altport hier.
wait "$source_pid"
out="$(cat "$RESULTS/source")"
[ "$out" = ok ]
report $? "zuspielung mit tls über 443 erreicht das gateway, auch nach 75 s" "$out"
out="$(source "$RUN-source-legacy" wismar.in-legacy.radio.test 8010 0 3)"
[ "$out" = ok ]
report $? "zuspielung ohne tls über INGEST_LEGACY_PORT (8010) erreicht das gateway" "$out"
sleep 2

log="$(client cat /logs/access.log 2>&1)"
grep -q '"RequestPath":"/visador.mp3?src=radiode"' <<< "$log" && grep -q '"request_User-Agent":"TestPlayer/1.0"' <<< "$log"
report $? "zugriffsprotokoll hat pfad samt parametern und user-agent" "$log"
grep -q '"RouterName":"legacy-8040@file"' <<< "$log" && grep -q '"RouterName":"origin@file\|"RouterName":"origin-http@file' <<< "$log"
report $? "altport und origin stehen im protokoll" "$log"
! grep -q 'Spieler/1.0' <<< "$log"
report $? "abrufe des players stehen nicht im protokoll" "$log"
grep -q '"RequestPath":"/mp3?src=web"' <<< "$log"
report $? "stream auf der hörer-adresse steht im protokoll" "$log"
! grep -q 'app.radio.test\|/api/me\|Browser/1.0' <<< "$log"
report $? "oberfläche steht nicht im protokoll" "$log"
! grep -q '"request_Host"\|"request_Accept' <<< "$log"
report $? "übrige kopfzeilen fehlen" "$log"
# Abrufe der Edge-Server sind Zubringer; gezählt wird, wer am Namen eines Edge-Servers zuhört.
! grep -q '"RouterName":"edge-relay@file"\|"RouterName":"edge-streamlist@file"\|"RouterName":"edge-hls@file"\|/api/edge/' <<< "$log"
report $? "abrufe der edge-server stehen nicht im protokoll" "$log"
grep -q '"RequestPath":"/visador/mp3?src=app"' <<< "$log" && grep -q '"RouterName":"edge-fallback-http@file"' <<< "$log"
report $? "hörer an einem namen unter EDGE_DOMAIN stehen im protokoll" "$log"

# Ein Traefik ohne ORIGIN_BLOCKED_PATH_REGEX (etwa der laufende Container, während beim Aktualisieren schon die neue
# dynamic.yml im Ordner liegt) reicht die Origin-Adresse weiter durch: Die Regel hängt die Sperre nur mit Wert an.
docker run -d --name "$RUN-traefik-bare" --network "$RUN" \
  -e PLATFORM_DOMAIN=radio.test -e PLATFORM_HOST=stream.radio.test -e APP_HOST=app.radio.test -e ORIGIN_HOST=origin.radio.test \
  -e TRAEFIK_HSTS_SECONDS=100 -e OUT_DOMAIN=out.radio.test -e INGEST_DOMAIN=in.radio.test -e INGEST_GATEWAY_PORT=9000 \
  --entrypoint sh "$TRAEFIK_IMAGE" -c "mkdir -p /etc/traefik && cat > /etc/traefik/dynamic.yml <<'YML'
$(cat "$ORIGIN/traefik/dynamic.yml")
YML
exec traefik --entrypoints.web.address=:80 --entrypoints.websecure.address=:443 --providers.file.filename=/etc/traefik/dynamic.yml" > /dev/null
bare() { client wget -q -O - --header "Host: origin.radio.test" "http://$RUN-traefik-bare$1" 2>&1; }
until=$((SECONDS + 30))
until bare /visador/mp3 | grep -q port= || [ "$SECONDS" -ge "$until" ]; do sleep 1; done
out="$(bare /visador/mp3)"
[ "$out" = "port=8000 path=/visador/mp3" ]
report $? "origin ohne ORIGIN_BLOCKED_PATH_REGEX reicht streams weiter durch" "$out"
out="$(bare /admin/stats)"
! grep -q 'port=' <<< "$out"
report $? "origin ohne ORIGIN_BLOCKED_PATH_REGEX sperrt /admin weiter" "$out"
# Ohne EDGE_DOMAIN gibt es weder den Weg der Relays noch Namen für Edge-Server.
out="$(client wget -q -O - --no-check-certificate --header 'Host: origin.radio.test' --header "Authorization: Basic $edge_login" "https://$RUN-traefik-bare/_edge/visador/mp3" 2>&1)"
[ "$out" != "port=8000 path=/visador/mp3" ]
report $? "ohne EDGE_DOMAIN gibt es den weg der relays nicht" "$out"
out="$(client wget -q -O - --header 'Host: edge-nord-a1.edge.radio.test' "http://$RUN-traefik-bare/visador/mp3" 2>&1)"
! grep -q 'port=' <<< "$out"
report $? "ohne EDGE_DOMAIN führt ein edge-name nirgends hin" "$out"
# Ohne TRAEFIK_CSP (etwa der laufende Container beim Aktualisieren) antwortet die Oberfläche weiter, nur ohne die Kopfzeile.
out="$(client wget -q -S -O - --no-check-certificate --header 'Host: app.radio.test' "https://$RUN-traefik-bare/api/me" 2>&1)"
grep -q 'port=8080 path=/api/me' <<< "$out" && ! grep -qi 'Content-Security-Policy' <<< "$out"
report $? "oberfläche ohne TRAEFIK_CSP antwortet ohne die kopfzeile" "$out"
grep -qF "TRAEFIK_CSP: \"\${TRAEFIK_CSP:-default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline';" "$ORIGIN/compose.yaml" \
  && grep -qF "frame-ancestors 'none'; object-src 'none'; base-uri 'self'; form-action 'self'}\"" "$ORIGIN/compose.yaml"
report $? "compose.yaml bringt eine strenge richtlinie als vorgabe mit"

# USR1: Traefik ist PID 1 und schreibt danach in eine neue Datei.
docker exec "$RUN-traefik" sh -c 'mv /logs/access.log /logs/access.log.old && kill -USR1 1'
sleep 2
get '/after/rotate' stream.radio.test 'Hoerer/3.0' > /dev/null
sleep 2
new="$(client cat /logs/access.log 2>&1)"
grep -q '/after/rotate' <<< "$new" && ! client grep -q after /logs/access.log.old
report $? "nach usr1 schreibt traefik in die neue datei" "$new"
[ "$(docker exec "$RUN-traefik" cat /proc/1/comm)" = traefik ]
report $? "traefik läuft als pid 1"

if [ "$FAILURES" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; fi
