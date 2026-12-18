#!/usr/bin/env bash
# Prüft Traefik mit dem Start aus compose.yaml und traefik/dynamic.yml: Altports aus LEGACY_LISTENER_PORTS werden
# Eingänge und landen beim selben Port des Verteilers, das Zugriffsprotokoll enthält Hörer-Abrufe samt Parametern,
# aber keine Oberfläche, und Traefik öffnet die Datei nach USR1 neu.
# Braucht Docker. Abbilder über TRAEFIK_IMAGE, PYTHON_IMAGE, ALPINE_IMAGE.
set -uo pipefail
export MSYS_NO_PATHCONV=1
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ORIGIN="${TRAEFIK_TEST_ORIGIN:-$HERE/..}"
TRAEFIK_IMAGE="${TRAEFIK_IMAGE:-traefik:v3.6}"
PYTHON_IMAGE="${PYTHON_IMAGE:-python:3.13-alpine}"
ALPINE_IMAGE="${ALPINE_IMAGE:-alpine:3.22}"
RUN="traefiktest-$$"
FAILURES=0
report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }
cleanup() {
  docker rm -f "$RUN-traefik" "$RUN-backend" > /dev/null 2>&1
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
        self.send_response(200); self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)
    def log_message(self, *a): pass
for port in (8080, 8000, 8040):
    threading.Thread(target=http.server.ThreadingHTTPServer(("0.0.0.0", port), H).serve_forever).start()'
docker run -d --name "$RUN-backend" --network "$RUN" --network-alias control --network-alias balancer --network-alias icecast \
  "$PYTHON_IMAGE" python -c "$backend" > /dev/null

# Start wie in compose.yaml: Eingänge aus LEGACY_LISTENER_PORTS, dazu die festen Schalter des Zugriffsprotokolls.
start="$(sed -n '/^  traefik:/,/^    command:/p' "$ORIGIN/compose.yaml" | sed -n '/- |/,/- traefik$/p' | sed '1d;$d' | sed 's/^        //; s/\$\$/$/g')"
args=(--entrypoints.web.address=:80 --entrypoints.websecure.address=:443 --providers.file.filename=/etc/traefik/dynamic.yml
  --accesslog=true --accesslog.filepath=/logs/access.log --accesslog.format=json --accesslog.filters.statuscodes=200-299
  --accesslog.fields.headers.defaultmode=drop --accesslog.fields.headers.names.User-Agent=keep
  --accesslog.fields.headers.names.Referer=keep)
for a in "${args[@]}"; do
  grep -qF -- "- ${a%%=*}" "$ORIGIN/compose.yaml" || report 1 "compose.yaml setzt $a"
done
docker run -d --name "$RUN-traefik" --network "$RUN" -v "$RUN-logs:/logs" \
  -e PLATFORM_DOMAIN=radio.test -e PLATFORM_HOST=stream.radio.test -e APP_HOST=app.radio.test -e ORIGIN_HOST=origin.radio.test \
  -e TRAEFIK_HSTS_SECONDS=0 -e "LEGACY_LISTENER_PORTS=8040, 8000" \
  --entrypoint sh "$TRAEFIK_IMAGE" -c "mkdir -p /etc/traefik && cat > /etc/traefik/dynamic.yml <<'YML'
$(cat "$ORIGIN/traefik/dynamic.yml")
YML
$start" traefik "${args[@]}" > /dev/null

get() { docker run --rm --network "$RUN" "$ALPINE_IMAGE" wget -q -O - -U "$3" --header "Host: $2" "http://$RUN-traefik$1" 2>&1; }
until=$((SECONDS + 30))
until get :8040/ stream.radio.test probe | grep -q port= || [ "$SECONDS" -ge "$until" ]; do sleep 1; done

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
out="$(docker run --rm --network "$RUN" "$ALPINE_IMAGE" wget -q -O - --no-check-certificate -U 'Browser/1.0' \
  --header 'Host: app.radio.test' "https://$RUN-traefik/api/me" 2>&1)"
[ "$out" = "port=8080 path=/api/me" ]
report $? "oberfläche antwortet über https" "$out"
get '/visador/mp3' origin.radio.test 'Origin/1.0' > /dev/null
sleep 2

log="$(docker run --rm -v "$RUN-logs:/logs" "$ALPINE_IMAGE" cat /logs/access.log 2>&1)"
printf '%s\n' "$log" | grep -q '"RequestPath":"/visador.mp3?src=radiode"' && printf '%s\n' "$log" | grep -q '"request_User-Agent":"TestPlayer/1.0"'
report $? "zugriffsprotokoll hat pfad samt parametern und user-agent" "$log"
printf '%s\n' "$log" | grep -q '"RouterName":"legacy-8040@file"' && printf '%s\n' "$log" | grep -q '"RouterName":"origin@file\|"RouterName":"origin-http@file'
report $? "altport und origin stehen im protokoll" "$log"
! printf '%s\n' "$log" | grep -q 'app.radio.test\|/api/me\|Browser/1.0'
report $? "oberfläche steht nicht im protokoll" "$log"
! printf '%s\n' "$log" | grep -q '"request_Host"\|"request_Accept'
report $? "übrige kopfzeilen fehlen" "$log"

# USR1: Traefik ist PID 1 und schreibt danach in eine neue Datei.
docker exec "$RUN-traefik" sh -c 'mv /logs/access.log /logs/access.log.old && kill -USR1 1'
sleep 2
get '/after/rotate' stream.radio.test 'Hoerer/3.0' > /dev/null
sleep 2
new="$(docker run --rm -v "$RUN-logs:/logs" "$ALPINE_IMAGE" cat /logs/access.log 2>&1)"
printf '%s' "$new" | grep -q '/after/rotate' && ! docker run --rm -v "$RUN-logs:/logs" "$ALPINE_IMAGE" grep -q after /logs/access.log.old
report $? "nach usr1 schreibt traefik in die neue datei" "$new"
[ "$(docker exec "$RUN-traefik" cat /proc/1/comm)" = traefik ]
report $? "traefik läuft als pid 1"

if [ "$FAILURES" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; fi
