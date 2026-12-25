#!/usr/bin/env bash
# Edge-Server als Container gegen den Gesamtlauf des Origin (deploy/test/compose.yaml). Der Test spielt eas: Er lässt
# control Zugangsdaten ausstellen und legt die Startdaten ab. Alles Weitere macht der Edge-Server wie im Betrieb: Paket
# bei control abholen, setup.sh holt Einstellungen und Zertifikat und startet die Dienste.
#   Schritt 1: Der Edge-Server startet, reicht /e2e/mp3 weiter, nss meldet Hörer und Bandbreite, das Zugriffsprotokoll
#              kommt bei control an, ein erneuertes Zertifikat gilt ohne Neustart. Ein HLS-Segment kommt mit gültigem
#              Link über den Edge-Server und steht danach mit Sitzung, Weg und Player in der Statistik.
#   Schritt 2: Der Origin fällt aus (EDGE_TEST_OUTAGE_SECONDS). Der Edge-Server bleibt gesund, verbindet sich danach
#              von selbst neu, und Hörer bekommen wieder Programm.
# Braucht Docker mit dem Compose-Plugin, curl und jq.
# Umgebung: CONTROL_IMAGE, ICECAST_IMAGE, BALANCER_IMAGE, NSS_IMAGE, TOOLS_IMAGE, BUILD=0 (nicht bauen), KEEP=1 (nicht
# aufräumen), EDGE_TEST_OUTAGE_SECONDS (Vorgabe 20, 5 bis 300), EDGE_TEST_WAIT_SECONDS (Vorgabe 90, 30 bis 600).
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
export CONTROL_IMAGE="${CONTROL_IMAGE:-radio-platform-control:test}"
export ICECAST_IMAGE="${ICECAST_IMAGE:-radio-platform-icecast:test}"
export BALANCER_IMAGE="${BALANCER_IMAGE:-radio-platform-balancer:test}"
export NSS_IMAGE="${NSS_IMAGE:-radio-platform-nss:test}"
TOOLS_IMAGE="${TOOLS_IMAGE:-radio-platform-encoder-tools:test}"
OUTAGE="${EDGE_TEST_OUTAGE_SECONDS:-20}"
WAIT="${EDGE_TEST_WAIT_SECONDS:-90}"
PROJECT="radio-edge-e2e-$$-$RANDOM"
EDGE_PROJECT="$PROJECT-edge"
ORIGIN=(docker compose -p "$PROJECT" -f "$ROOT/deploy/test/compose.yaml" -f "$ROOT/deploy/edge/tests/origin.test.yaml")
HOSTNAME_EDGE=edge-test-a1b2c3d4
FQDN="$HOSTNAME_EDGE.edge.radio.test"
NSS_TOKEN=e2e-nss-token-0123456789
EAS=(-H 'Authorization: Bearer e2e-eas-token-0123456789')
PASSWORD='E2E-Pruefung-mit-langem-Satz'
FAILURES=0
WORK="$(mktemp -d)"
EDGE_DIR="$WORK/edge"

report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }
die() { echo "FEHLER $1"; FAILURES=$((FAILURES + 1)); exit 1; }
for value in "$OUTAGE:EDGE_TEST_OUTAGE_SECONDS:5:300" "$WAIT:EDGE_TEST_WAIT_SECONDS:30:600"; do
  IFS=: read -r number name min max <<< "$value"
  [[ "$number" =~ ^[0-9]+$ ]] && [ "$number" -ge "$min" ] && [ "$number" -le "$max" ] \
    || die "$name muss eine ganze Zahl von $min bis $max sein (Sekunden), ist aber „$number“."
done
for tool in curl jq; do command -v "$tool" > /dev/null 2>&1 || die "$tool fehlt. Der Test ruft control vom Rechner aus auf und liest die Antworten; installiere $tool."; done

edge_compose() { COMPOSE_PROJECT_NAME="$EDGE_PROJECT" COMPOSE_FILE="$EDGE_DIR/compose.yaml:$ROOT/deploy/edge/tests/compose.test.yaml" EDGE_TEST_ORIGIN_NETWORK="${PROJECT}_default" "$@"; }
setup() { edge_compose sh "$EDGE_DIR/setup.sh" "$@"; }
edge_docker() { edge_compose docker compose --project-directory "$EDGE_DIR" --env-file "$EDGE_DIR/.env" --env-file "$EDGE_DIR/.env.control" --env-file "$EDGE_DIR/.env.local" "$@"; }

cleanup() {
  if [ "$FAILURES" -gt 0 ]; then
    for service in traefik icecast nss vector; do
      echo "--- Edge-Server, Protokoll $service (Ende)"
      [ -f "$EDGE_DIR/.env.local" ] && edge_docker logs --no-color --tail 25 "$service" 2>&1 | sed 's/^/    /'
    done
    for service in control traefik icecast; do
      echo "--- Origin, Protokoll $service (Ende)"
      "${ORIGIN[@]}" logs --no-color --tail 25 "$service" 2>&1 | sed 's/^/    /'
    done
  fi
  [ "${KEEP:-0}" = 1 ] && { echo "Behalten: Compose-Projekte $PROJECT und $EDGE_PROJECT, Ordner $WORK"; return; }
  docker ps -aq --filter "label=rp-edge-e2e=$PROJECT" | xargs -r docker rm -f > /dev/null 2>&1
  [ -f "$EDGE_DIR/.env.local" ] && edge_docker down -v --remove-orphans > /dev/null 2>&1
  "${ORIGIN[@]}" down -v --remove-orphans > /dev/null 2>&1
  rm -rf "$WORK"
}
trap cleanup EXIT

# Wartet bis zu $1 Sekunden, bis der Befehl dahinter gelingt.
wait_for() { local limit="$1"; shift; for _ in $(seq 1 "$limit"); do "$@" && return 0; sleep 1; done; return 1; }
api() { # api METHODE PFAD [JSON] → Antwortkörper; Exit ungleich 0 bei HTTP-Fehler
  curl -sS --fail-with-body -b "$WORK/cookies" -c "$WORK/cookies" -H 'Content-Type: application/json' -H 'Accept: application/json' -X "$1" "$CONTROL$2" ${3:+--data "$3"}
}
sql() { "${ORIGIN[@]}" exec -T postgres psql -U radio -d radio -tAc "$1"; }
# Hilfscontainer im Netz des Edge-Servers: Hörer und Abfragen kommen dort an wie von außen.
edge_tools() { docker run --rm --label "rp-edge-e2e=$PROJECT" --network "${EDGE_PROJECT}_default" "$TOOLS_IMAGE" "$@"; }
# Bytes, die ein Hörer in $1 Sekunden am Edge-Server bekommt.
listen() { edge_tools curl -s -o /dev/null -w '%{size_download}' --max-time "$1" -A "${2:-EdgeTest/1.0}" "http://traefik/e2e/mp3?src=edgetest" 2> /dev/null; }
hears() { local bytes; bytes="$(listen 4)"; [ "${bytes:-0}" -ge 30000 ]; }
nss_query() { docker run --rm --label "rp-edge-e2e=$PROJECT" --network "${EDGE_PROJECT}_default" -e NSS_TOKEN="${1-$NSS_TOKEN}" "$NSS_IMAGE" /usr/local/bin/nss --query http://traefik 2>&1; }
nss_retire() { docker run --rm --label "rp-edge-e2e=$PROJECT" --network "${EDGE_PROJECT}_default" -e NSS_TOKEN="${1-$NSS_TOKEN}" "$NSS_IMAGE" /usr/local/bin/nss --retire http://traefik 2>&1; }
# Legt für control ein selbst signiertes Zertifikat der Edge-Domain ab, wie es sonst der Dienst edge-certificate tut.
new_certificate() {
  "${ORIGIN[@]}" exec -T control php -r '
    $key = openssl_pkey_new(["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => "prime256v1"]);
    $csr = openssl_csr_new(["commonName" => "*.edge.radio.test"], $key, ["digest_alg" => "sha256"]);
    $cert = openssl_csr_sign($csr, null, $key, 30, ["digest_alg" => "sha256"], random_int(1, PHP_INT_MAX));
    openssl_x509_export($cert, $certPem); openssl_pkey_export($key, $keyPem);
    @mkdir("/app/var/edge", 0700, true);
    file_put_contents("/app/var/edge/edge.pem.new", $certPem.$keyPem); rename("/app/var/edge/edge.pem.new", "/app/var/edge/edge.pem");'
}
# Zertifikat, das der Edge-Server gerade ausliefert, als Fingerabdruck.
served_fingerprint() { edge_tools sh -c 'echo | openssl s_client -connect traefik:443 -servername "$1" 2>/dev/null | openssl x509 -noout -fingerprint -sha256 2>/dev/null' sh "$FQDN"; }
file_fingerprint() { "${ORIGIN[@]}" exec -T control sh -c 'openssl x509 -noout -fingerprint -sha256 -in /app/var/edge/edge.pem'; }

if [ "${BUILD:-1}" = 1 ]; then
  docker build -q -f "$ROOT/control/docker/Dockerfile" -t "$CONTROL_IMAGE" "$ROOT" > /dev/null || die "control-Abbild ließ sich nicht bauen"
  docker build -q -f "$ROOT/icecast/Dockerfile" -t "$ICECAST_IMAGE" "$ROOT" > /dev/null || die "Icecast-Abbild ließ sich nicht bauen"
  docker build -q -f "$ROOT/balancer/Dockerfile" -t "$BALANCER_IMAGE" "$ROOT" > /dev/null || die "balancer-Abbild ließ sich nicht bauen"
  docker build -q -f "$ROOT/nss/Dockerfile" -t "$NSS_IMAGE" "$ROOT" > /dev/null || die "nss-Abbild ließ sich nicht bauen"
  docker build -q -f "$ROOT/encoder/tests/tools.Dockerfile" -t "$TOOLS_IMAGE" "$ROOT" > /dev/null || die "Hilfsabbild ließ sich nicht bauen"
fi

# Der Origin ohne Encoder: Die Quelle sendet direkt an Icecast. Die Edge-Server bekommen freie Ports der lokalen Adresse,
# kurze Abstände für Relay und Messung und die Abbilder dieses Laufs.
export E2E_ORIGIN_PUBLIC_URL=http://origin.radio.test
export E2E_EDGE_ENV='EDGE_HTTP_PUBLISH=127.0.0.1:0,EDGE_HTTPS_PUBLISH=127.0.0.1:0,RELAY_UPDATE_SECONDS=2,NSS_INTERVAL_MS=500,ICECAST_MAX_CLIENTS=50'
out="$("${ORIGIN[@]}" up -d --wait --wait-timeout 180 control worker icecast balancer traefik 2>&1)"
report $? "origin startet (control, worker, icecast, balancer, traefik)" "$out"
port="$("${ORIGIN[@]}" port control 8080 2> /dev/null)"; port="${port##*:}"
[ -n "$port" ] || die "control hat keinen Port auf der lokalen Adresse bekommen"
CONTROL="http://127.0.0.1:$port"

code="$("${ORIGIN[@]}" exec -T control php bin/console app:setup-code | tr -d '\r\n')"
api POST /api/setup "{\"code\":\"$code\",\"name\":\"E2E Betrieb\",\"email\":\"betrieb@example.org\",\"password\":\"$PASSWORD\"}" > /dev/null
report $? "ersteinrichtung mit einrichtungscode"
api POST /api/stations '{"slug":"e2e","name":"E2E-Sender"}' > /dev/null
report $? "sender angelegt"
api POST /api/edges/groups '{"name":"test","capacity_tx_mbit":1000,"capacity_rx_mbit":1000,"scale_up_percent":70,"scale_down_percent":30,"min_active":1,"max_nodes":3,"min_spare":0,"max_spare":1,"server_type":"cpx31","location":"nbg1"}' > /dev/null
report $? "knotengruppe angelegt"

# Quelle: sendet einen Ton als MP3 direkt an den Icecast des Origin und verbindet sich nach jedem Abbruch neu.
docker run -d --name "$PROJECT-source" --label "rp-edge-e2e=$PROJECT" --network "${PROJECT}_default" "$TOOLS_IMAGE" sh -c '
  while :; do
    ffmpeg -nostdin -loglevel error -re -f lavfi -i "sine=frequency=440:sample_rate=44100" -ac 2 -c:a libmp3lame -b:a 128k \
      -content_type audio/mpeg -f mp3 "icecast://source:e2e-icecast-source@icecast:8000/e2e/mp3"
    sleep 1
  done' > /dev/null
source_on() { local status; status="$("${ORIGIN[@]}" exec -T control curl -fsS http://icecast:8000/status-json.xsl 2> /dev/null)"; grep -q '/e2e/mp3' <<< "$status"; }
wait_for 30 source_on
report $? "die quelle sendet /e2e/mp3 an den icecast des origin"

# --- Schritt 1 ---
# Wie eas: Zugangsdaten für den neuen Server bei control holen.
values="$(curl -sS --fail-with-body "${EAS[@]}" -H 'Content-Type: application/json' -X POST "$CONTROL/api/internal/edges/$HOSTNAME_EDGE/credentials" --data '{"group":"test"}')"
report $? "control stellt dem edge-server zugangsdaten aus" "$values"
EDGE_TOKEN="$(jq -r '.values.EDGE_TOKEN' <<< "$values")"
RELAY_PASSWORD="$(jq -r '.values.RELAY_PASSWORD' <<< "$values")"
out="$(jq -r '.values.CONTROL_URL' <<< "$values")"
[ "$out" = http://control:8080 ]
report $? "die zugangsdaten nennen die adresse von control" "$out"
EDGE=(-H "Authorization: Bearer $EDGE_TOKEN")

# Ohne Zertifikat erklärt control, was fehlt.
out="$(curl -sS -o "$WORK/no-cert" -w '%{http_code}' "${EDGE[@]}" "$CONTROL/api/edge/certificate"; jq -r '.error.code' "$WORK/no-cert")"
[ "$out" = "503certificate_missing" ]
report $? "ohne zertifikat antwortet control mit 503 und dem grund" "$out $(cat "$WORK/no-cert")"
new_certificate
report $? "zertifikat der edge-domain liegt bei control"
first_fingerprint="$(file_fingerprint)"

# Wie die Startdaten (cloud-init): .env ablegen, Paket bei control abholen und entpacken.
mkdir -p "$EDGE_DIR"
( umask 077; printf '%s\n' "CONTROL_URL=$CONTROL" "EDGE_TOKEN=$EDGE_TOKEN" "RELAY_PASSWORD=$RELAY_PASSWORD" "EDGE_HOSTNAME=$HOSTNAME_EDGE" "EDGE_FQDN=$FQDN" NODE_GROUP=test "NSS_TOKEN=$NSS_TOKEN" > "$EDGE_DIR/.env" )
curl -fsS "${EDGE[@]}" -o "$WORK/bundle.tar.gz" "$CONTROL/api/edge/bundle" && tar -xzf "$WORK/bundle.tar.gz" -C "$EDGE_DIR"
report $? "das paket des edge-servers kommt von control"
missing=""
for file in setup.sh compose.yaml traefik/dynamic.yml icecast/entrypoint.sh icecast/icecast.xml.template hls/entrypoint.sh hls/hls.js hls/nginx.conf.template vector.yaml logrotate.sh; do [ -s "$EDGE_DIR/$file" ] || missing+=" $file"; done
[ -z "$missing" ] && [ ! -e "$EDGE_DIR/tests" ] && [ ! -e "$EDGE_DIR/cloud-init.yaml.tmpl" ] && [ -x "$EDGE_DIR/setup.sh" ]
report $? "das paket enthält die dateien des edge-servers und nichts für tests" "fehlt:$missing"
for file in compose.yaml setup.sh traefik/dynamic.yml icecast/icecast.xml.template hls/hls.js hls/nginx.conf.template; do
  cmp -s "$EDGE_DIR/$file" "$ROOT/deploy/edge/$file" || { report 1 "das paket entspricht deploy/edge ($file)"; break; }
done

out="$(setup start 2>&1)"
report $? "setup.sh holt einstellungen und zertifikat und startet die dienste" "$out"
out="$(edge_docker ps --format '{{.Service}} {{.State}}' 2> /dev/null | sort | tr '\n' ',')"
[ "$out" = "hls-cache running,icecast running,logrotate running,nss running,traefik running,vector running," ]
report $? "alle dienste des edge-servers laufen" "$out"
grep -qx 'ORIGIN_URL=http://origin.radio.test' "$EDGE_DIR/.env.control" && grep -qx "ICECAST_IMAGE=$ICECAST_IMAGE" "$EDGE_DIR/.env.control" \
  && grep -qx "NSS_IMAGE=$NSS_IMAGE" "$EDGE_DIR/.env.control" && grep -qx 'RELAY_UPDATE_SECONDS=2' "$EDGE_DIR/.env.control"
report $? "einstellungen von control: origin, abbilder und werte aus EDGE_ENV" "$(cat "$EDGE_DIR/.env.control")"
[ "$(stat -c '%a' "$EDGE_DIR/.env.local")" = 600 ] && grep -q '^RELAY_AUTH=.\{20,\}' "$EDGE_DIR/.env.local" && grep -q '^ICECAST_ADMIN_PASSWORD=[0-9a-f]\{48\}$' "$EDGE_DIR/.env.local"
report $? "passwörter des servers sind erzeugt und nur für den besitzer lesbar" "$(stat -c '%a' "$EDGE_DIR/.env.local")"
[ "$(served_fingerprint)" = "$first_fingerprint" ] && [ -n "$first_fingerprint" ]
report $? "der edge-server liefert das zertifikat von control aus" "$(served_fingerprint) / $first_fingerprint"

wait_for "$WAIT" hears
report $? "der edge-server reicht /e2e/mp3 weiter" "bytes in 4 s: $(listen 4)"
out="$(edge_tools sh -c 'curl -s --max-time 4 -o /tmp/edge.mp3 "http://traefik/e2e/mp3"; ffprobe -v error -select_streams a:0 -show_entries stream=codec_name,sample_rate -of csv=p=0 /tmp/edge.mp3' 2>&1)"
[ "$out" = "mp3,44100" ]
report $? "am edge-server kommt mp3 mit 44,1 kHz an" "$out"
out="$(edge_tools curl -sk --max-time 4 -o /dev/null -w '%{http_code} %{size_download}' --connect-to "$FQDN:443:traefik:443" "https://$FQDN/e2e/mp3")"
[ "${out%% *}" = 200 ] && [ "${out##* }" -ge 30000 ]
report $? "derselbe stream über https" "$out"
out="$(edge_tools curl -s --max-time 5 -o /tmp/health -w '%{http_code}' http://traefik/healthz)"
[ "$out" = 200 ]
report $? "die prüfadresse /healthz antwortet" "$out"
out="$(edge_tools sh -c 'curl -s --max-time 5 http://traefik/healthz | grep -ciE "listeners|e2e|icestats"')"
[ "$out" = 0 ]
report $? "die prüfadresse nennt weder streams noch hörer" "$out treffer"
for path in /admin/stats /admin/listclients?mount=/e2e/mp3 /status-json.xsl /status.xsl; do
  out="$(edge_tools curl -s --max-time 5 -o /dev/null -w '%{http_code}' "http://traefik$path")"
  [ "$out" = 404 ]
  report $? "der edge-server sperrt $path" "$out"
done
# Nach außen gibt nur Traefik Ports frei, und nur die für Hörer. Der Weg zum Origin (8001) bleibt im Netz des Servers.
out="$(for id in $(edge_docker ps -q); do docker inspect --format '{{index .Config.Labels "com.docker.compose.service"}} {{json .NetworkSettings.Ports}}' "$id"; done \
  | while read -r service ports; do printf '%s=%s ' "$service" "$(jq -r 'to_entries | map(select(.value != null) | .key) | sort | join("+")' <<< "$ports")"; done | tr ' ' '\n' | sort | tr '\n' ' ')"
[ "$out" = "hls-cache= icecast= logrotate= nss= traefik=443/tcp+80/tcp vector= " ]
report $? "nach außen sind nur die ports der hörer offen" "$out"

# nss über Traefik, so wie eas ihn abfragt: Hörer und Bandbreite zum Hören.
listen 12 'EdgeTest-Lang/1.0' > /dev/null & listener_pid=$!
sleep 4
out="$(nss_query)"
[ "$(jq -r '.listeners' <<< "$out" 2> /dev/null)" -ge 1 ] 2> /dev/null && [ "$(jq -r '.tx_bps' <<< "$out")" -ge 60000 ]
report $? "nss meldet hörer und gesendete bandbreite" "$out"
out="$(nss_query falsches-kennwort-0123456789)"
grep -q 'NSS_TOKEN' <<< "$out" && ! grep -q 'tx_bps' <<< "$out"
report $? "nss lehnt ein falsches kennwort mit erklärung ab" "$out"
wait "$listener_pid"

# Live-Zahlen: Zwei Hörer am Edge-Server. Der Test spielt eas und meldet control, was nss je Mount nennt. Am Origin
# zählt Icecast den Abruf des Edge-Servers als Hörer; in der Live-Zahl stehen die zwei Hörer und dieser Abruf nicht.
api PATCH /api/settings/live.poll_interval_seconds '{"value":2}' > /dev/null
report $? "abfrage der live-daten auf 2 sekunden gestellt"
listen 60 'EdgeTest-Live-A/1.0' > /dev/null & live_a=$!
listen 60 'EdgeTest-Live-B/1.0' > /dev/null & live_b=$!
two_listeners() { out="$(nss_query)"; [ "$(jq -r '.mounts["/e2e/mp3"]' <<< "$out" 2> /dev/null)" = 2 ]; }
wait_for 15 two_listeners
report $? "nss nennt die hörer je mount" "$out"
now="$(date +%s)"
code="$(curl -sS -o "$WORK/report" -w '%{http_code}' "${EAS[@]}" -H 'Content-Type: application/json' -X POST "$CONTROL/api/internal/edges/events" --data "$(jq -cn \
  --arg host "$HOSTNAME_EDGE" --argjson mounts "$(jq -c '.mounts' <<< "$out")" --argjson now "$now" \
  '{sent_at: $now, nodes: [{hostname: $host, group: "test", state: "active", since: $now, addresses: [], tx_bps: 256000, rx_bps: 1000, listeners: ([$mounts[]] | add), mounts: $mounts, message: null}], groups: [], problems: []}')")"
[ "$code" = 204 ]
report $? "control nimmt den bericht mit hörern je mount an" "$code $(cat "$WORK/report")"
live_counts() { live="$(api GET /api/stations/e2e/live | jq -c '[.live.listeners_total, (.streams[] | select(.template == "mp3") | .listeners)]')"; [ "$live" = "[2,2]" ]; }
wait_for 20 live_counts
origin_count="$("${ORIGIN[@]}" exec -T control curl -fsS http://icecast:8000/status-json.xsl | jq -c '[.icestats.source] | flatten | map(select(.listenurl | endswith("/e2e/mp3")) | .listeners)')"
[ "$live" = "[2,2]" ] && [ "$origin_count" = "[1]" ]
report $? "die live-zahl nennt die zwei hörer am edge-server und zählt dessen abruf am origin nicht mit" "live: $live, icecast am origin: $origin_count"

# Abbau: Bevor eas einen Server löscht, bittet es nss, die Hörer zu trennen. Erst mit dem Ende der Verbindung schreibt
# Icecast sie ins Zugriffsprotokoll; ohne diesen Schritt fehlte die letzte Verbindung jedes Hörers in der Statistik.
out="$(nss_retire)"
[ "$(jq -c . <<< "$out" 2> /dev/null)" = '{"mounts":1,"listeners":2}' ]
report $? "nss trennt auf bitte alle hörer des servers" "$out"
released() { ! kill -0 "$live_a" 2> /dev/null && ! kill -0 "$live_b" 2> /dev/null; }
wait_for 15 released
report $? "die getrennten hörer sind weg, bevor ihre zeit abläuft"
wait "$live_a" "$live_b"
logged() { [ "$(sql "select count(*) from stats_connections where node = '$HOSTNAME_EDGE' and user_agent like 'EdgeTest-Live-%'" 2> /dev/null)" -ge 2 ]; }
wait_for 30 logged
report $? "ihre verbindungen stehen danach in der statistik" "$(sql "select user_agent, round(extract(epoch from ended_at - started_at)) from stats_connections where node = '$HOSTNAME_EDGE'" | tr '\n' ' ')"
wait_for 30 hears
report $? "der server holt den stream danach von selbst wieder ab"
out="$(nss_retire falsches-kennwort)"
grep -q 'lehnt die Abfrage ab' <<< "$out"
report $? "ohne das kennwort trennt niemand hörer" "$out"
# Die Befehle der Anleitung für die Arbeit auf dem Server.
out="$(setup stats 2>&1)"
[ "$(jq -r '.listeners' <<< "$out" 2> /dev/null)" = 0 ] && [ "$(jq -r '.mounts | has("/e2e/mp3")' <<< "$out" 2> /dev/null)" = true ]
report $? "setup.sh stats zeigt die messwerte des servers" "$out"
out="$(setup retire 2>&1)"
[ "$(jq -r '.listeners' <<< "$out" 2> /dev/null)" = 0 ] && [ "$(jq -r '.mounts >= 1' <<< "$out" 2> /dev/null)" = true ]
report $? "setup.sh retire trennt die hörer von hand" "$out"
wait_for 30 hears
report $? "nach dem trennen von hand läuft der stream wieder"

# HLS: Ein Segment über den Edge-Server. Der Encoder läuft in diesem Test nicht; die Dateien liegen so im gemeinsamen
# Volume, wie er sie schreibt (eine Liste je Qualität, die Segmente im Ordner der Qualität).
grep -q '^HLS_SIGNING_KEY=.\{32,\}$' "$EDGE_DIR/.env.control"
report $? "der schlüssel für hls kommt mit den einstellungen von control"
api PATCH /api/stations/e2e '{"hls_enabled":true}' > /dev/null
report $? "hls ist für den sender eingeschaltet"
HLS_PLAYER=11111111-2222-4333-8444-555555555555
balancer_get() { "${ORIGIN[@]}" exec -T control curl -s --max-time 10 -H 'Host: e2e.out.radio.test' "http://balancer:8080$1"; }
hls_master() { master="$(balancer_get "/hls/live.m3u8?src=app&player=$HLS_PLAYER")"; grep -q '\.m3u8?session=' <<< "$master"; }
wait_for 30 hls_master
report $? "der verteiler nennt die qualitäten des senders" "$master"
variant_link="$(grep -m 1 '\.m3u8?session=' <<< "$master")"
variant="${variant_link%%.m3u8*}"
out="$(docker run --rm --label "rp-edge-e2e=$PROJECT" --user 0 -v "${PROJECT}_hls:/hls" -e VARIANT="$variant" "$TOOLS_IMAGE" sh -c '
  set -e
  mkdir -p "/hls/e2e/$VARIANT"
  for n in 7 8; do
    ffmpeg -nostdin -loglevel error -f lavfi -i "sine=frequency=440:sample_rate=44100" -t 4 -ac 2 -c:a aac -b:a 96k -f adts "/hls/e2e/$VARIANT/$n.aac"
  done
  printf "#EXTM3U\n#EXT-X-TARGETDURATION:4\n#EXT-X-VERSION:3\n#EXT-X-MEDIA-SEQUENCE:7\n#EXTINF:4.000,\n7.aac\n#EXTINF:4.000,\n8.aac\n" > "/hls/e2e/$VARIANT.m3u8"
  chmod -R a+rX /hls/e2e' 2>&1)"
report $? "liste und segmente liegen bereit, wie der encoder sie schreibt" "$out"
media="$(balancer_get "/hls/$variant_link")"
segment="$(grep -m 1 '^https\?://' <<< "$media")"
rest="${segment#*://}"; target="/${rest#*/}"
case "$target" in "/hls/e2e/$variant/7.aac?session="*"&expires="*"&signature="*"&src=app&player=$HLS_PLAYER") true ;; *) false ;; esac
report $? "die medienliste nennt signierte links mit weg und player" "$media"
# Weg „app“ steht in den Vorgaben der Verbreitungswege, VLC in denen der Player-Erkennung.
edge_hls() { edge_tools curl -sk --max-time 10 -A 'VLC/3.0.20 EdgeTest-HLS' --connect-to "$FQDN:443:traefik:443" "$@"; }
out="$(edge_hls -o /dev/null -w '%{http_code} %{size_download}' "https://$FQDN$target")"
[ "${out%% *}" = 200 ] && [ "${out##* }" -ge 20000 ]
report $? "das segment kommt über den edge-server" "$out"
out="$(edge_tools sh -c 'curl -sk --max-time 10 -A "VLC/3.0.20 EdgeTest-HLS" --connect-to "$1:443:traefik:443" -o /tmp/segment.aac "https://$1$2"; ffprobe -v error -select_streams a:0 -show_entries stream=codec_name,sample_rate -of csv=p=0 /tmp/segment.aac' sh "$FQDN" "$target" 2>&1)"
[ "$out" = "aac,44100" ]
report $? "ein zweiter abruf liefert dasselbe segment als aac mit 44,1 kHz" "$out"
out="$(edge_tools curl -s --max-time 10 -A 'VLC/3.0.20 EdgeTest-HLS' -o /dev/null -w '%{http_code}' "http://traefik$target")"
[ "$out" = 200 ]
report $? "dasselbe segment ohne verschlüsselung" "$out"
out="$(edge_hls -w ' %{http_code}' "https://$FQDN$(sed -E 's/signature=([0-9a-f])/signature=\1\1/' <<< "$target")")"
[ "${out##* }" = 403 ] && grep -q 'Der Link ist ungültig. Lade die Wiedergabeliste neu.' <<< "$out"
report $? "ein veränderter link endet am edge-server mit 403 und text" "$out"
out="$(edge_hls -o /dev/null -w '%{http_code}' "https://$FQDN/hls/e2e/$variant/7.aac")"
[ "$out" = 403 ]
report $? "ohne signatur gibt der edge-server kein segment heraus" "$out"
out="$(edge_docker exec -T traefik cat /logs/access.log 2> /dev/null | grep -m 1 "\"RequestPath\":\"/hls/e2e/$variant/7.aac")"
grep -q 'session=' <<< "$out" && grep -q 'src=app' <<< "$out" && grep -q "player=$HLS_PLAYER" <<< "$out" && grep -q 'EdgeTest-HLS' <<< "$out"
report $? "das zugriffsprotokoll des edge-servers nennt sitzung, weg und player" "$out"
hls_counted() { [ "$(sql "select count(*) from stats_connections where node = '$HOSTNAME_EDGE' and hls_variant = '$variant' and hls_session is not null" 2> /dev/null)" -ge 3 ]; }
wait_for "$WAIT" hls_counted
report $? "die abrufe des segments stehen als hls in der statistik" "$(sql "select node, hls_variant, count(*) from stats_connections group by 1, 2" | tr '\n' ' ')"
out="$(sql "select protocol || ' ' || coalesce(channel, '-') || ' ' || coalesce(player::text, '-') from stats_sessions where protocol = 'hls'" | sort -u | tr '\n' ',')"
[ "$out" = "hls app VLC," ]
report $? "daraus entsteht eine hls-sitzung mit weg und erkanntem player" "$out"

# Zugriffsprotokoll: Der Hörer von eben steht unter dem Namen des Edge-Servers in der Statistik; die Abrufe des Relays
# stehen am Origin nicht im Protokoll.
counted() { [ "$(sql "select count(*) from stats_connections where node = '$HOSTNAME_EDGE'" 2> /dev/null)" -ge 1 ]; }
wait_for "$WAIT" counted
report $? "hörer des edge-servers kommen in der statistik an" "zeilen: $(sql "select node, count(*) from stats_connections group by node")"
out="$("${ORIGIN[@]}" exec -T traefik cat /logs/access.log 2> /dev/null)"
! grep -q '_edge' <<< "$out"
report $? "abrufe des relays stehen am origin nicht im zugriffsprotokoll" "$(grep -m 2 '_edge' <<< "$out")"
out="$(api GET /api/edges | jq -r '.certificate.state')"
[ "$out" = ok ]
report $? "die oberfläche sieht ein gültiges zertifikat" "$out"

# Erneuertes Zertifikat: refresh holt es, Traefik liefert es ohne Neustart aus; ein zweiter Lauf ändert nichts.
started_before="$(docker inspect --format '{{.State.StartedAt}}' $(edge_docker ps -q traefik icecast) | tr '\n' ' ')"
new_certificate; second_fingerprint="$(file_fingerprint)"
out="$(setup refresh 2>&1)"
[ $? -eq 0 ] && grep -q 'erneuert' <<< "$out" && [ "$second_fingerprint" != "$first_fingerprint" ]
report $? "refresh holt das erneuerte zertifikat" "$out"
renewed() { [ "$(served_fingerprint)" = "$second_fingerprint" ]; }
wait_for 20 renewed
report $? "traefik liefert das erneuerte zertifikat aus" "$(served_fingerprint) / $second_fingerprint"
out="$(setup refresh 2>&1)"
grep -q 'unverändert' <<< "$out"
report $? "ein zweiter refresh lässt alles, wie es ist" "$out"
[ "$(docker inspect --format '{{.State.StartedAt}}' $(edge_docker ps -q traefik icecast) | tr '\n' ' ')" = "$started_before" ]
report $? "dabei startet kein dienst neu"

# --- Schritt 2: Der Origin fällt aus und kommt zurück. ---
"${ORIGIN[@]}" stop icecast > /dev/null 2>&1
report $? "icecast des origin angehalten"
silent() { ! hears; }
wait_for 30 silent
report $? "ohne origin gibt es am edge-server kein programm"
sleep "$OUTAGE"
out="$(edge_tools curl -s --max-time 5 -o /dev/null -w '%{http_code}' http://traefik/healthz)"
[ "$out" = 200 ]
report $? "der edge-server bleibt während des ausfalls gesund" "$out"
out="$(nss_query)"
[ "$(jq -r '.listeners' <<< "$out" 2> /dev/null)" = 0 ]
report $? "nss meldet während des ausfalls weiter (keine hörer)" "$out"
"${ORIGIN[@]}" start icecast > /dev/null 2>&1
report $? "icecast des origin läuft wieder"
wait_for "$WAIT" hears
report $? "nach dem ausfall verbindet sich der edge-server neu, hörer bekommen wieder programm" "bytes in 4 s: $(listen 4)"
listen 10 'EdgeTest-Danach/1.0' > /dev/null & listener_pid=$!
sleep 4
out="$(nss_query)"
[ "$(jq -r '.listeners' <<< "$out" 2> /dev/null)" -ge 1 ] 2> /dev/null
report $? "nss meldet nach dem ausfall wieder hörer" "$out"
wait "$listener_pid"
[ "$(docker inspect --format '{{.State.StartedAt}}' $(edge_docker ps -q traefik icecast) | tr '\n' ' ')" = "$started_before" ]
report $? "die dienste des edge-servers liefen dabei durch"

# Der Abruf am Origin gelingt nur mit dem Passwort dieses Servers. Gefragt wird über den Namen des Origin: „traefik“
# heißt im gemeinsamen Netz dieses Tests auch der Traefik des Edge-Servers.
relay_code() { "${ORIGIN[@]}" exec -T control curl -s -o /dev/null -w '%{http_code}' -u "$HOSTNAME_EDGE:$1" http://origin.radio.test/_edge/e2e/mp3 --max-time "${2:-10}"; }
out="$(relay_code "$RELAY_PASSWORD" 3) $(relay_code falsches-passwort)"
[ "$out" = "200 401" ]
report $? "der origin gibt streams nur mit dem passwort des servers ab" "$out"

# Abbau: eas widerruft die Zugangsdaten. Der Server bekommt danach nichts mehr und erfährt den Grund.
code="$(curl -sS -o /dev/null -w '%{http_code}' "${EAS[@]}" -X DELETE "$CONTROL/api/internal/edges/$HOSTNAME_EDGE/credentials")"
[ "$code" = 204 ]
report $? "eas widerruft die zugangsdaten" "$code"
out="$(setup refresh 2>&1)"; rc=$?
[ "$rc" -ne 0 ] && grep -q 'widerrufen' <<< "$out" && grep -q '401' <<< "$out"
report $? "ein widerrufener server bekommt kein zertifikat mehr und erfährt warum" "$out"
out="$(relay_code "$RELAY_PASSWORD")"
[ "$out" = 401 ]
report $? "ein widerrufener server bekommt am origin keinen stream mehr" "$out"

# Firewall: Die Regeln nennen die Ports der Hörer und, wenn gesetzt, den für SSH. Geladen werden sie hier nicht.
mkdir -p "$WORK/fw"; cp "$EDGE_DIR/.env" "$WORK/fw/.env"
printf '%s\n' 'ORIGIN_URL=http://origin.radio.test' > "$WORK/fw/.env.control"
out="$(EDGE_DIR="$WORK/fw" sh "$EDGE_DIR/setup.sh" firewall --print 2>&1)"
grep -q 'policy drop' <<< "$out" && grep -qF 'tcp dport { 80, 443 } accept' <<< "$out"
report $? "firewall: in der vorgabe sind nur 80 und 443 offen" "$out"
printf '%s\n' EDGE_HTTP_PUBLISH=8080 EDGE_HTTPS_PUBLISH=8443 EDGE_SSH_PORT=2222 >> "$WORK/fw/.env.control"
out="$(EDGE_DIR="$WORK/fw" sh "$EDGE_DIR/setup.sh" firewall --print 2>&1)"
grep -qF 'tcp dport { 8080, 8443, 2222 } accept' <<< "$out"
report $? "firewall: andere ports und ssh aus den einstellungen" "$out"
printf '%s\n' EDGE_SSH_PORT=70000 >> "$WORK/fw/.env.control"
out="$(EDGE_DIR="$WORK/fw" sh "$EDGE_DIR/setup.sh" firewall --print 2>&1)"; rc=$?
[ "$rc" -ne 0 ] && grep -q 'EDGE_SSH_PORT muss ein Port zwischen 1 und 65535 sein, ist aber 70000' <<< "$out"
report $? "firewall: ein port außerhalb der grenzen wird erklärt" "$out"
# Fehlende Startdaten erklärt setup.sh, bevor es etwas tut.
rm "$WORK/fw/.env"
out="$(EDGE_DIR="$WORK/fw" sh "$EDGE_DIR/setup.sh" start 2>&1)"; rc=$?
[ "$rc" -ne 0 ] && grep -q "Die Datei $WORK/fw/.env fehlt" <<< "$out"
report $? "setup.sh erklärt fehlende startdaten" "$out"

if [ "$FAILURES" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; fi
