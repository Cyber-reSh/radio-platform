#!/usr/bin/env bash
# Lasttest der Edge-Server mit einer Attrappe als Cloud: Origin (deploy/test/compose.yaml), echtes Consul und eas
# (deploy/origin/compose.edges.yaml) und eine Attrappe der Hetzner-API. eas bestellt dort Server; dieser Test startet
# für jeden einen Edge-Server als Container. Der Lastgenerator (services/loadgen) spielt die Hörer.
#   Schritt 1: eas bestellt den ersten Server, der Verteiler schickt Hörer dorthin.
#   Schritt 2: Die Last steigt in Wellen; eas nimmt einen zweiten und dritten Server dazu, neue Hörer verteilen sich.
#   Schritt 3: Die Gruppe braucht weniger Server; eas trennt die Hörer zweier Server und löscht sie. Die Hörer
#              verbinden sich neu und landen auf dem verbleibenden Server.
#   Schritt 4: Kein Hörer blieb ohne Ton, und die Statistik führt jeden Hörer als eine Sitzung.
#   Schritt 5: eas startet neu und findet seine Server wieder.
# Braucht Docker mit dem Compose-Plugin, curl und jq.
# Umgebung: CONTROL_IMAGE, ICECAST_IMAGE, BALANCER_IMAGE, NSS_IMAGE, EAS_IMAGE, LOADGEN_IMAGE, TOOLS_IMAGE, BUILD=0
# (nicht bauen), KEEP=1 (nicht aufräumen), SCALE_WAIT_SECONDS (Vorgabe 240, 60 bis 1800: so lange wartet der Test auf
# jeden Schritt), SCALE_WAVES (Vorgabe 6,6,12,6: Hörer je Welle, vier Zahlen von 1 bis 500),
# SCALE_CAPACITY_MBIT (Vorgabe 2, 1 bis 1000: Bandbreite je Server, aus der eas die Auslastung rechnet),
# SCALE_BURST_BYTES (Vorgabe 8192, 0 bis 1048576: Startpuffer, den Icecast einem neuen Hörer schickt. Die Vorgabe des
# Betriebs, 131072, füllte die kleine Bandbreite des Tests schon mit zwei neuen Hörern je Sekunde).
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
HERE="$ROOT/deploy/edge/tests"
export CONTROL_IMAGE="${CONTROL_IMAGE:-radio-platform-control:test}"
export ICECAST_IMAGE="${ICECAST_IMAGE:-radio-platform-icecast:test}"
export BALANCER_IMAGE="${BALANCER_IMAGE:-radio-platform-balancer:test}"
export NSS_IMAGE="${NSS_IMAGE:-radio-platform-nss:test}"
export EAS_IMAGE="${EAS_IMAGE:-radio-platform-eas:test}"
export TOOLS_IMAGE="${TOOLS_IMAGE:-radio-platform-encoder-tools:test}"
LOADGEN_IMAGE="${LOADGEN_IMAGE:-radio-platform-loadgen:test}"
WAIT="${SCALE_WAIT_SECONDS:-240}"
WAVES="${SCALE_WAVES:-6,6,12,6}"
CAPACITY="${SCALE_CAPACITY_MBIT:-2}"
BURST="${SCALE_BURST_BYTES:-8192}"
PROJECT="radio-scale-$$-$RANDOM"
ORIGIN=(docker compose -p "$PROJECT" -f "$ROOT/deploy/test/compose.yaml" -f "$ROOT/deploy/origin/compose.edges.yaml"
  -f "$HERE/origin.test.yaml" -f "$HERE/scale.test.yaml")
PASSWORD='E2E-Pruefung-mit-langem-Satz'
FAILURES=0
WORK="$(mktemp -d)"
CLOUD="$WORK/cloud"
EDGES="$WORK/edges"
CLOUD_PID=""

report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }
die() { echo "FEHLER $1"; FAILURES=$((FAILURES + 1)); exit 1; }
# Wie report; ohne diesen Schritt hat der Rest des Laufs keine Grundlage und endet hier.
require() { report "$@"; [ "$1" -eq 0 ] || { echo "Der Lauf endet hier: Ohne diesen Schritt lässt sich der Rest nicht prüfen."; exit 1; }; }
for value in "$WAIT:SCALE_WAIT_SECONDS:60:1800" "$CAPACITY:SCALE_CAPACITY_MBIT:1:1000" "$BURST:SCALE_BURST_BYTES:0:1048576"; do
  IFS=: read -r number name min max <<< "$value"
  [[ "$number" =~ ^[0-9]+$ ]] && [ "$number" -ge "$min" ] && [ "$number" -le "$max" ] \
    || die "$name muss eine ganze Zahl von $min bis $max sein, ist aber „$number“."
done
IFS=, read -r -a WAVE <<< "$WAVES"
[ "${#WAVE[@]}" -eq 4 ] || die "SCALE_WAVES muss vier Zahlen nennen, durch Komma getrennt, etwa 6,6,12,6, ist aber „$WAVES“."
TOTAL=0
for count in "${WAVE[@]}"; do
  [[ "$count" =~ ^[0-9]+$ ]] && [ "$count" -ge 1 ] && [ "$count" -le 500 ] \
    || die "SCALE_WAVES muss vier Zahlen von 1 bis 500 nennen, etwa 6,6,12,6, ist aber „$WAVES“."
  TOTAL=$((TOTAL + count))
done
for tool in curl jq; do command -v "$tool" > /dev/null 2>&1 || die "$tool fehlt. Der Test ruft control vom Rechner aus auf und liest die Antworten; installiere $tool."; done

# Ein Edge-Server je bestelltem Server: eigener Ordner, eigenes Compose-Projekt.
edge_env() { COMPOSE_PROJECT_NAME="$PROJECT-$1" COMPOSE_FILE="$EDGES/$1/compose.yaml:$HERE/compose.test.yaml:$HERE/compose.scale.yaml" EDGE_TEST_ORIGIN_NETWORK="${PROJECT}_default" EDGE_TEST_CHECKS_NETWORK="${PROJECT}_edge-checks" "${@:2}"; }
edge_docker() { edge_env "$1" docker compose --project-directory "$EDGES/$1" --env-file "$EDGES/$1/.env" --env-file "$EDGES/$1/.env.control" --env-file "$EDGES/$1/.env.local" "${@:2}"; }
# Was bei Hetzner cloud-init tut: Startdaten ablegen, Paket bei control abholen, setup.sh starten.
start_edge() {
  local file="$1" id name dir token
  id="$(basename "$file" .json)"; name="$(jq -r .name "$file")"; dir="$EDGES/$name"
  mkdir -p "$dir"
  ( umask 077; jq -r .user_data "$file" \
      | sed -n '/^  - path: \/opt\/edge\/\.env$/,/^  - path: \/opt\/edge\/bootstrap\.sh$/p' \
      | sed -n 's/^      \([A-Z_][A-Z0-9_]*=.*\)$/\1/p' | sed "s|^CONTROL_URL=.*|CONTROL_URL=$CONTROL|" > "$dir/.env" )
  token="$(sed -n 's/^EDGE_TOKEN=//p' "$dir/.env")"
  if [ -n "$token" ] && curl -fsS -H "Authorization: Bearer $token" -o "$dir/bundle.tar.gz" "$CONTROL/api/edge/bundle" \
    && tar -xzf "$dir/bundle.tar.gz" -C "$dir" && edge_env "$name" sh "$dir/setup.sh" start; then
    echo "$name" > "$CLOUD/$id.ready"
  else
    echo "$name" > "$CLOUD/$id.failed"
  fi
}
stop_edge() {
  local file="$1" id name
  id="$(basename "$file" .deleted)"; name="$(jq -r .name "$file")"
  for _ in $(seq 1 120); do [ -e "$CLOUD/$id.ready" ] || [ -e "$CLOUD/$id.failed" ] && break; sleep 1; done
  [ -f "$EDGES/$name/.env.local" ] && edge_docker "$name" down -v --remove-orphans
  echo "$name" > "$CLOUD/$id.gone"
}
cloud_loop() {
  local file id
  while :; do
    for file in "$CLOUD"/*.json; do
      [ -e "$file" ] || continue
      id="$(basename "$file" .json)"
      [ -e "$CLOUD/$id.started" ] && continue
      : > "$CLOUD/$id.started"
      start_edge "$file" > "$CLOUD/$id.log" 2>&1 &
    done
    for file in "$CLOUD"/*.deleted; do
      [ -e "$file" ] || continue
      id="$(basename "$file" .deleted)"
      [ -e "$CLOUD/$id.stopping" ] && continue
      : > "$CLOUD/$id.stopping"
      stop_edge "$file" >> "$CLOUD/$id.log" 2>&1 &
    done
    sleep 1
  done
}

cleanup() {
  [ -n "$CLOUD_PID" ] && kill "$CLOUD_PID" 2> /dev/null
  if [ "$FAILURES" -gt 0 ]; then
    for log in "$CLOUD"/*.log; do
      [ -e "$log" ] || continue
      echo "--- Edge-Server $(basename "$log" .log), Start und Ende"; tail -n 15 "$log" | sed 's/^/    /'
    done
    for service in eas consul control balancer fake-cloud; do
      echo "--- Origin, Protokoll $service (Ende)"
      "${ORIGIN[@]}" logs --no-color --tail 30 "$service" 2>&1 | sed 's/^/    /'
    done
    docker ps -aq --filter "label=rp-scale=$PROJECT" --filter "label=rp-scale-role=loadgen" | while read -r id; do
      echo "--- Lastgenerator $id (Ende)"; docker logs --tail 8 "$id" 2>&1 | sed 's/^/    /'
    done
  fi
  [ "${KEEP:-0}" = 1 ] && { echo "Behalten: Compose-Projekt $PROJECT, Edge-Projekte $PROJECT-…, Ordner $WORK"; return; }
  docker ps -aq --filter "label=rp-scale=$PROJECT" | xargs -r docker rm -f > /dev/null 2>&1
  for dir in "$EDGES"/*/; do
    [ -f "$dir.env.local" ] && edge_docker "$(basename "$dir")" down -v --remove-orphans > /dev/null 2>&1
  done
  "${ORIGIN[@]}" down -v --remove-orphans > /dev/null 2>&1
  rm -rf "$WORK"
}
trap cleanup EXIT

wait_for() { local limit="$1"; shift; for _ in $(seq 1 "$limit"); do "$@" && return 0; sleep 1; done; return 1; }
api() { curl -sS --fail-with-body -b "$WORK/cookies" -c "$WORK/cookies" -H 'Content-Type: application/json' -H 'Accept: application/json' -X "$1" "$CONTROL$2" ${3:+--data "$3"}; }
sql() { "${ORIGIN[@]}" exec -T postgres psql -U radio -d radio -tAc "$1"; }
tools() { docker run --rm --label "rp-scale=$PROJECT" --network "${PROJECT}_default" "$TOOLS_IMAGE" "$@"; }
# Edge-Server, die Consul als gesund kennt, mit ihrem Zustand: „name zustand“ je Zeile.
consul_edges() { "${ORIGIN[@]}" exec -T control curl -fsS 'http://consul:8500/v1/health/service/edge?passing=true' 2> /dev/null | jq -r '.[] | "\(.Service.Meta.hostname) \(.Service.Tags | map(select(startswith("state="))) | first // "state=?" | sub("state="; ""))"' 2> /dev/null; }
active_edges() { consul_edges | grep -c ' active$'; }
cloud_servers() { find "$CLOUD" -maxdepth 1 -name '*.json' | wc -l | tr -d ' '; }
cloud_files() { find "$CLOUD" -maxdepth 1 -name "*.$1" | wc -l | tr -d ' '; }
edge_listeners() { api GET /api/edges 2> /dev/null | jq -c '[.nodes[] | select(.state == "active" or .state == "draining") | .listeners // 0]' 2> /dev/null; }
live_total() { api GET /api/stations/e2e/live 2> /dev/null | jq -r '.live.listeners_total // 0' 2> /dev/null; }
# Startet eine Welle Hörer; sie bleiben, bis der Test sie beendet.
wave() { # wave NUMMER HÖRER
  docker run -d --name "$PROJECT-wave$1" --label "rp-scale=$PROJECT" --label rp-scale-role=loadgen --network "${PROJECT}_default" \
    -e LOADGEN_URL='http://stream.radio.test/e2e/mp3?src=loadgen' -e LOADGEN_STAGES="$2:3600" -e LOADGEN_RAMP_PER_SECOND=2 \
    -e LOADGEN_USER_AGENT="radio-loadgen-w$1" -e LOADGEN_RECONNECT_DELAY_MS=500 -e LOADGEN_LOST_AFTER_MS=15000 \
    -e LOADGEN_STALL_TIMEOUT_MS=8000 -e LOADGEN_REPORT_SECONDS=10 "$LOADGEN_IMAGE" > /dev/null
}
new_certificate() {
  "${ORIGIN[@]}" exec -T control php -r '
    $key = openssl_pkey_new(["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => "prime256v1"]);
    $csr = openssl_csr_new(["commonName" => "*.edge.radio.test"], $key, ["digest_alg" => "sha256"]);
    $cert = openssl_csr_sign($csr, null, $key, 30, ["digest_alg" => "sha256"], random_int(1, PHP_INT_MAX));
    openssl_x509_export($cert, $certPem); openssl_pkey_export($key, $keyPem);
    @mkdir("/app/var/edge", 0700, true);
    file_put_contents("/app/var/edge/edge.pem.new", $certPem.$keyPem); rename("/app/var/edge/edge.pem.new", "/app/var/edge/edge.pem");'
}

if [ "${BUILD:-1}" = 1 ]; then
  for image in "control/docker/Dockerfile $CONTROL_IMAGE" "icecast/Dockerfile $ICECAST_IMAGE" "balancer/Dockerfile $BALANCER_IMAGE" \
    "nss/Dockerfile $NSS_IMAGE" "eas/Dockerfile $EAS_IMAGE" "loadgen/Dockerfile $LOADGEN_IMAGE" "encoder/tests/tools.Dockerfile $TOOLS_IMAGE"; do
    read -r dockerfile tag <<< "$image"
    docker build -q -f "$ROOT/$dockerfile" -t "$tag" "$ROOT" > /dev/null || die "Das Abbild $tag ließ sich nicht bauen ($dockerfile)."
  done
fi

# Einstellungen des Laufs: Edge-Server ohne TLS im Netz des Tests, kurze Takte, die Attrappe als Anbieter.
mkdir -p "$CLOUD" "$EDGES"
export SCALE_CLOUD_DIR="$CLOUD" HCLOUD_TOKEN=scale-cloud-token-0123456789 RADIO_VERSION=0.0.0-test PLATFORM_DOMAIN=radio.test
export EDGE_DOMAIN=edge.radio.test INTERNAL_TOKEN_EAS=e2e-eas-token-0123456789 EAS_NSS_TOKEN=scale-nss-token-0123456789
export EAS_CLOUD_PROVIDER=hetzner EAS_DNS_PROVIDER=mock EAS_EDGE_SCHEME=http EAS_EDGE_PORT=80
export EAS_TICK_SECONDS=1 EAS_SCALE_COOLDOWN_SECONDS=5 EAS_REPORT_SECONDS=5 EAS_CLOUD_SYNC_SECONDS=10 EAS_RETRY_BACKOFF_SECONDS=2
export EAS_NSS_RECONNECT_SECONDS=1 EAS_STATS_MAX_AGE_SECONDS=6 EAS_EDGE_CHECK_INTERVAL_SECONDS=2 EAS_PROVISION_TIMEOUT_SECONDS=300
# Mit EAS_RETIRE_FLUSH_SECONDS=0 löscht eas ohne Trennen; der Lauf zeigt dann, was in der Statistik fehlt.
export EAS_NODE_LOST_SECONDS=60 EAS_RETIRE_FLUSH_SECONDS="${EAS_RETIRE_FLUSH_SECONDS:-10}"
export BALANCER_EDGE_REFRESH_SECONDS=1 BALANCER_EDGE_POOL_MAX_AGE_SECONDS=30
export E2E_ORIGIN_PUBLIC_URL=http://origin.radio.test
export E2E_EDGE_ENV="EDGE_HTTP_PUBLISH=127.0.0.1:0,EDGE_HTTPS_PUBLISH=127.0.0.1:0,RELAY_UPDATE_SECONDS=2,NSS_INTERVAL_MS=1000,ICECAST_MAX_CLIENTS=600,ICECAST_BURST_SIZE=$BURST"

out="$("${ORIGIN[@]}" up -d --wait --wait-timeout 240 consul fake-cloud control worker icecast balancer traefik vector 2>&1)"
require $? "origin startet mit consul und der attrappe der cloud" "$(tail -n 5 <<< "$out")"
port="$("${ORIGIN[@]}" port control 8080 2> /dev/null)"; port="${port##*:}"
[ -n "$port" ] || die "control hat keinen Port auf der lokalen Adresse bekommen"
CONTROL="http://127.0.0.1:$port"
cloud_loop & CLOUD_PID=$!

code="$("${ORIGIN[@]}" exec -T control php bin/console app:setup-code | tr -d '\r\n')"
api POST /api/setup "{\"code\":\"$code\",\"name\":\"E2E Betrieb\",\"email\":\"betrieb@example.org\",\"password\":\"$PASSWORD\"}" > /dev/null
report $? "ersteinrichtung mit einrichtungscode"
api POST /api/stations '{"slug":"e2e","name":"E2E-Sender"}' > /dev/null
report $? "sender angelegt"
api PATCH /api/settings/live.poll_interval_seconds '{"value":2}' > /dev/null
report $? "abfrage der live-daten auf 2 sekunden gestellt"
new_certificate
report $? "zertifikat der edge-domain liegt bei control"
docker run -d --name "$PROJECT-source" --label "rp-scale=$PROJECT" --network "${PROJECT}_default" "$TOOLS_IMAGE" sh -c '
  while :; do
    ffmpeg -nostdin -loglevel error -re -f lavfi -i "sine=frequency=440:sample_rate=44100" -ac 2 -c:a libmp3lame -b:a 128k \
      -content_type audio/mpeg -f mp3 "icecast://source:e2e-icecast-source@icecast:8000/e2e/mp3"
    sleep 1
  done' > /dev/null
source_on() { local status; status="$("${ORIGIN[@]}" exec -T control curl -fsS http://icecast:8000/status-json.xsl 2> /dev/null)"; grep -q '/e2e/mp3' <<< "$status"; }
wait_for 30 source_on
report $? "die quelle sendet /e2e/mp3 an den icecast des origin"

# --- Schritt 1: der erste Server ---
out="$(api POST /api/edges/groups "{\"name\":\"test\",\"capacity_tx_mbit\":$CAPACITY,\"capacity_rx_mbit\":1000,\"scale_up_percent\":70,\"scale_down_percent\":30,\"min_active\":1,\"max_nodes\":3,\"min_spare\":0,\"max_spare\":0,\"server_type\":\"cpx31\",\"location\":\"nbg1\"}")"
report $? "knotengruppe angelegt (je server $CAPACITY mbit/s, höchstens 3 server)" "$out"
out="$("${ORIGIN[@]}" up -d --wait --wait-timeout 120 eas 2>&1)"
require $? "eas startet" "$(tail -n 5 <<< "$out")"
one_active() { [ "$(active_edges)" = 1 ]; }
wait_for "$WAIT" one_active
require $? "eas bestellt den ersten server, consul meldet ihn gesund und aktiv" "server: $(cloud_servers), consul: $(consul_edges | tr '\n' ',')"
first="$(consul_edges | sed -n 's/ active$//p' | head -n 1)"
redirected() { out="$(tools curl -s -o /dev/null -w '%{http_code} %{redirect_url}' 'http://stream.radio.test/e2e/mp3?src=probe')"; [ "$out" = "302 http://$first.edge.radio.test/e2e/mp3?src=probe" ]; }
wait_for 30 redirected
report $? "der verteiler schickt hörer zum edge-server" "$out"

# --- Schritt 2: die Last steigt ---
STARTED="$(date +%s)"
wave 1 "${WAVE[0]}"
report $? "welle 1: ${WAVE[0]} hörer"
sum=0
counted() { [ "$(edge_listeners | jq 'add // 0')" = "$sum" ]; }
sum="${WAVE[0]}"; wait_for 60 counted
report $? "eas meldet die hörer des ersten servers an control" "hörer je server: $(edge_listeners)"
for step in 2 3; do
  count="${WAVE[$((step - 1))]}"; sum=$((sum + count))
  wave "$step" "$count"
  report $? "welle $step: $count weitere hörer"
  grown() { [ "$(active_edges)" = "$step" ]; }
  wait_for "$WAIT" grown
  report $? "eas nimmt server $step dazu, sobald die auslastung über der schwelle liegt" "server: $(cloud_servers), consul: $(consul_edges | tr '\n' ','), hörer je server: $(edge_listeners)"
done
wave 4 "${WAVE[3]}"; sum=$((sum + WAVE[3]))
report $? "welle 4: ${WAVE[3]} weitere hörer"
all_live() { [ "$(live_total)" = "$TOTAL" ]; }
wait_for 90 all_live
report $? "die live-ansicht zählt alle $TOTAL hörer über origin und edge-server" "live: $(live_total), hörer je server: $(edge_listeners)"
spread="$(edge_listeners)"
[ "$(jq 'length' <<< "$spread")" = 3 ] && [ "$(jq 'map(select(. > 0)) | length' <<< "$spread")" = 3 ]
report $? "jeder der drei server trägt hörer" "$spread"
[ "$(cloud_servers)" = 3 ] && [ "$(cloud_files deleted)" = 0 ]
report $? "eas hat genau drei server bestellt und keinen wieder gelöscht" "vorhanden: $(cloud_servers), gelöscht: $(cloud_files deleted)"

# --- Schritt 3: die Gruppe braucht weniger Server ---
# Mit zehnfacher Bandbreite je Server liegt die Auslastung unter der Schwelle. Die Schwelle für das Auslaufen steht so
# hoch, dass ein Server sofort geht, obwohl noch Hörer verbunden sind: Sie müssen umziehen.
api PATCH /api/settings/edges.drain_listener_threshold '{"value":100000}' > /dev/null \
  && api PATCH /api/edges/groups/test "{\"capacity_tx_mbit\":$((CAPACITY * 10))}" > /dev/null
report $? "gruppe braucht weniger server (bandbreite je server verzehnfacht)"
shrunk() { [ "$(active_edges)" = 1 ] && [ "$(cloud_servers)" = 1 ]; }
wait_for "$WAIT" shrunk
report $? "eas trennt die hörer zweier server und löscht sie" "server: $(cloud_servers), consul: $(consul_edges | tr '\n' ',')"
wait_for 90 all_live
report $? "alle $TOTAL hörer hören wieder, jetzt über den verbleibenden server" "live: $(live_total), hörer je server: $(edge_listeners)"
gone() { [ "$(cloud_files gone)" = "$(cloud_files deleted)" ]; }
wait_for 120 gone
report $? "die container der gelöschten server sind entfernt" "gelöscht: $(cloud_files deleted), entfernt: $(cloud_files gone)"
[ "$(cloud_files deleted)" = 2 ]
report $? "eas hat genau zwei server gelöscht" "$(cloud_files deleted)"

# --- Schritt 4: kein Hörer verloren, eine Sitzung je Hörer ---
ELAPSED=$(( $(date +%s) - STARTED ))
summaries="[]"
for step in 1 2 3 4; do
  docker kill -s INT "$PROJECT-wave$step" > /dev/null 2>&1
  docker wait "$PROJECT-wave$step" > /dev/null 2>&1
  line="$(docker logs "$PROJECT-wave$step" 2> /dev/null | tail -n 1)"
  summaries="$(jq -c --argjson line "${line:-null}" '. + [$line]' <<< "$summaries" 2> /dev/null || echo "$summaries")"
done
totals="$(jq -c '{waves: length, at_end: (map(.listeners_at_end) | add), lost: (map(.lost) | add), interruptions: (map(.interruptions) | add), moves: (map(.moves) | add), failed: (map(.failed_connects) | add), max_gap_ms: (map(.max_gap_ms) | max), hosts: (map(.hosts | to_entries) | add | group_by(.key) | map({key: .[0].key, value: (map(.value) | add)}) | from_entries)}' <<< "$summaries" 2> /dev/null)"
[ "$(jq -r '.waves' <<< "$totals")" = 4 ] && [ "$(jq -r '.at_end' <<< "$totals")" = "$TOTAL" ]
report $? "der lastgenerator meldet am ende alle $TOTAL hörer verbunden" "$totals"
[ "$(jq -r '.lost' <<< "$totals")" = 0 ]
report $? "kein hörer blieb länger als 15 sekunden ohne ton" "$totals"
[ "$(jq -r '.moves >= 1 and .interruptions >= .moves' <<< "$totals")" = true ]
report $? "hörer der gelöschten server sind auf einen anderen server umgezogen" "$totals"
[ "$(jq -r '.max_gap_ms < 15000' <<< "$totals")" = true ]
report $? "die längste pause beim umzug liegt unter 15 sekunden" "$(jq -r '.max_gap_ms' <<< "$totals") ms"

sessions_ready() {
  [ "$(sql "select count(distinct user_agent) from stats_sessions where user_agent like 'radio-loadgen-w%'" 2> /dev/null)" = "$TOTAL" ] \
    && [ "$(sql "select count(*) from stats_dirty_hours" 2> /dev/null)" = 0 ]
}
wait_for 120 sessions_ready
report $? "die statistik kennt alle $TOTAL hörer" "$(sql "select count(distinct user_agent) from stats_sessions where user_agent like 'radio-loadgen-w%'") hörer, $(sql "select count(*) from stats_connections where user_agent like 'radio-loadgen-w%'") verbindungen"
out="$(sql "select count(*) from stats_sessions where user_agent like 'radio-loadgen-w%'")"
[ "$out" = "$TOTAL" ]
report $? "jeder hörer zählt als eine sitzung, auch nach dem umzug" "$out sitzungen, mehrfach: $(sql "select user_agent, count(*) from stats_sessions where user_agent like 'radio-loadgen-w%' group by 1 having count(*) > 1" | tr '\n' ' ')"
out="$(sql "select count(distinct node) from stats_connections where user_agent like 'radio-loadgen-w%'")"
[ "${out:-0}" -ge 3 ]
report $? "auch die verbindungen der gelöschten server stehen in der statistik" "$(sql "select node, count(*) from stats_connections where user_agent like 'radio-loadgen-w%' group by 1 order by 1" | tr '\n' ' ')"
# Die Hörer der ersten Welle haben den ganzen Lauf gehört; fehlte die Zeit an einem gelöschten Server, wäre ihre
# Sitzung deutlich kürzer.
out="$(sql "select coalesce(min(duration_seconds), 0) from stats_sessions where user_agent like 'radio-loadgen-w1 %'")"
[ "${out:-0}" -ge $((ELAPSED - 45)) ]
report $? "die sitzungen der ersten welle decken den ganzen lauf" "kürzeste: $out s, lauf: $ELAPSED s"

# --- Schritt 5: eas startet neu ---
before="$(consul_edges | sort | tr '\n' ',')"
ordered="$(( $(cloud_servers) + $(cloud_files deleted) ))"
"${ORIGIN[@]}" restart eas > /dev/null 2>&1
report $? "eas neu gestartet"
sleep 20
[ "$(cloud_servers)" = 1 ] && [ "$(consul_edges | sort | tr '\n' ',')" = "$before" ] && [ "$(( $(cloud_servers) + $(cloud_files deleted) ))" = "$ordered" ]
report $? "eas findet seinen server wieder und bestellt keinen zweiten" "server: $(cloud_servers), bestellt vorher: $ordered, jetzt: $(( $(cloud_servers) + $(cloud_files deleted) )), consul vorher: $before, jetzt: $(consul_edges | sort | tr '\n' ',')"
state="$(api GET /api/edges | jq -c '{eas: .eas.state, problems: (.problems // []), nodes: [.nodes[] | select(.state == "active") | .hostname] | length}')"
[ "$(jq -r '.eas == "ok" and (.problems | length) == 0 and .nodes == 1' <<< "$state")" = true ]
report $? "die seite „edge-server“ zeigt einen aktiven server und keine störung" "$state"

echo "Ergebnis: $TOTAL Hörer, Lauf $ELAPSED s, Lastgenerator $totals"
if [ "$FAILURES" -gt 0 ]; then echo "$FAILURES Prüfungen fehlgeschlagen."; exit 1; fi
echo "Alle Prüfungen bestanden."
