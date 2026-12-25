#!/usr/bin/env bash
# Abnahme von Video über Edge-Server: Origin (deploy/test/compose.yaml) mit der Annahme aus
# deploy/origin/compose.video.yaml, echtem Consul und eas und einer Attrappe der Hetzner-API. eas bestellt zwei Server;
# dieser Test startet für jeden einen Edge-Server als Container. Ein Testbild kommt per RTMP, der Lastgenerator
# (services/loadgen) spielt die Zuschauer über HLS.
#   Schritt 1: Zwei Edge-Server laufen, der Sender schaltet Video ein und sendet ein Testbild.
#   Schritt 2: Der Verteiler nennt die Qualitäten, die Segmentlinks zeigen auf beide Edge-Server, ein Player (ffmpeg)
#              bekommt Bild und Ton, die Seite für Zuschauer steht.
#   Schritt 3: Die Zuschauer sehen ohne Abbruch zu, verteilt auf beide Edge-Server.
#   Schritt 4: Die Statistik führt jeden Zuschauer als eine Sitzung, getrennt von den Hörern.
#   Schritt 5: Das Bild endet; der Verteiler meldet es, statt alte Segmente zu nennen.
# Braucht Docker mit dem Compose-Plugin, curl und jq.
# Umgebung: CONTROL_IMAGE, ICECAST_IMAGE, BALANCER_IMAGE, NSS_IMAGE, EAS_IMAGE, LOADGEN_IMAGE, TOOLS_IMAGE,
# VIDEO_INGEST_IMAGE (Vorgabe wie compose.video.yaml), BUILD=0 (nicht bauen), KEEP=1 (nicht aufräumen),
# VIDEO_E2E_VIEWERS (Vorgabe 200, 1 bis 2000: Zuschauer), VIDEO_E2E_HOLD_SECONDS (Vorgabe 60, 20 bis 3600: so lange
# sehen alle zugleich zu), VIDEO_E2E_WAIT_SECONDS (Vorgabe 240, 60 bis 1800: so lange wartet der Test auf jeden
# Schritt), VIDEO_E2E_RAMP_PER_SECOND (Vorgabe 10, 1 bis 1000: neue Zuschauer je Sekunde),
# VIDEO_E2E_SOURCE_SIZE (Vorgabe 640x360), VIDEO_E2E_SOURCE_FPS (Vorgabe 15, 5 bis 60), VIDEO_E2E_SOURCE_KBPS (Vorgabe
# 800, 100 bis 20000): Bild, das die Quelle sendet, VIDEO_E2E_LADDER (Vorgabe 360:500,240:250: Qualitäten des Senders;
# klein, damit Kodierung und Bandbreite auf einen Rechner passen), VIDEO_E2E_CPU_SHARES (Vorgabe 4096, 2 bis 262144:
# Gewicht von Quelle und Kodierung bei knapper Rechenzeit).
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
VIEWERS="${VIDEO_E2E_VIEWERS:-200}"
HOLD="${VIDEO_E2E_HOLD_SECONDS:-60}"
WAIT="${VIDEO_E2E_WAIT_SECONDS:-240}"
RAMP="${VIDEO_E2E_RAMP_PER_SECOND:-10}"
SOURCE_SIZE="${VIDEO_E2E_SOURCE_SIZE:-640x360}"
SOURCE_FPS="${VIDEO_E2E_SOURCE_FPS:-15}"
SOURCE_KBPS="${VIDEO_E2E_SOURCE_KBPS:-800}"
LADDER="${VIDEO_E2E_LADDER:-360:500,240:250}"
CPU_SHARES="${VIDEO_E2E_CPU_SHARES:-4096}"
AGENT=radio-loadgen-video
PROJECT="radio-video-e2e-$$-$RANDOM"
ORIGIN=(docker compose -p "$PROJECT" -f "$ROOT/deploy/test/compose.yaml" -f "$ROOT/deploy/origin/compose.edges.yaml"
  -f "$ROOT/deploy/origin/compose.video.yaml" -f "$HERE/origin.test.yaml" -f "$HERE/scale.test.yaml" -f "$HERE/video.test.yaml")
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
for value in "$VIEWERS:VIDEO_E2E_VIEWERS:1:2000" "$HOLD:VIDEO_E2E_HOLD_SECONDS:20:3600" "$WAIT:VIDEO_E2E_WAIT_SECONDS:60:1800" \
  "$RAMP:VIDEO_E2E_RAMP_PER_SECOND:1:1000" "$SOURCE_FPS:VIDEO_E2E_SOURCE_FPS:5:60" "$SOURCE_KBPS:VIDEO_E2E_SOURCE_KBPS:100:20000" \
  "$CPU_SHARES:VIDEO_E2E_CPU_SHARES:2:262144"; do
  IFS=: read -r number name min max <<< "$value"
  [[ "$number" =~ ^[0-9]+$ ]] && [ "$number" -ge "$min" ] && [ "$number" -le "$max" ] \
    || die "$name muss eine ganze Zahl von $min bis $max sein, ist aber „$number“."
done
[[ "$SOURCE_SIZE" =~ ^[1-9][0-9]{2,3}x[1-9][0-9]{2,3}$ ]] || die "VIDEO_E2E_SOURCE_SIZE nennt Breite und Höhe des Testbilds, etwa 640x360, ist aber „$SOURCE_SIZE“."
[[ "$LADDER" =~ ^[0-9]+:[0-9]+(,[0-9]+:[0-9]+){0,4}$ ]] || die "VIDEO_E2E_LADDER nennt ein bis fünf Qualitäten als Bildhöhe:kbit/s, durch Komma getrennt, etwa 360:500,240:250, ist aber „$LADDER“."
for tool in curl jq; do command -v "$tool" > /dev/null 2>&1 || die "$tool fehlt. Der Test ruft control vom Rechner aus auf und liest die Antworten; installiere $tool."; done
LADDER_JSON="$(jq -cR 'split(",")' <<< "$LADDER")"
QUALITIES="$(jq -r 'map(split(":")[0] + "p") | sort | join(",")' <<< "$LADDER_JSON")"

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
    sleep 1
  done
}

cleanup() {
  [ -n "$CLOUD_PID" ] && kill "$CLOUD_PID" 2> /dev/null
  if [ "$FAILURES" -gt 0 ]; then
    for log in "$CLOUD"/*.log; do
      [ -e "$log" ] || continue
      echo "--- Edge-Server $(basename "$log" .log), Start"; tail -n 15 "$log" | sed 's/^/    /'
    done
    for service in video-ingest balancer eas control; do
      echo "--- Origin, Protokoll $service (Ende)"
      "${ORIGIN[@]}" logs --no-color --tail 30 "$service" 2>&1 | sed 's/^/    /'
    done
    for name in source viewers; do
      echo "--- $name (Ende)"; docker logs --tail 8 "$PROJECT-$name" 2>&1 | sed 's/^/    /'
    done
  fi
  [ "${KEEP:-0}" = 1 ] && { echo "Behalten: Compose-Projekt $PROJECT, Edge-Projekte $PROJECT-…, Ordner $WORK"; return; }
  docker ps -aq --filter "label=rp-video-e2e=$PROJECT" | xargs -r docker rm -f > /dev/null 2>&1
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
# Hilfscontainer im Netz des Origin: Dort gelten die Namen des Senders und der Edge-Server wie sonst im DNS.
tools() { docker run --rm --label "rp-video-e2e=$PROJECT" --network "${PROJECT}_default" "$TOOLS_IMAGE" "$@"; }
# Edge-Server, die Consul als gesund kennt, mit ihrem Zustand: „name zustand“ je Zeile.
consul_edges() { "${ORIGIN[@]}" exec -T control curl -fsS 'http://consul:8500/v1/health/service/edge?passing=true' 2> /dev/null | jq -r '.[] | "\(.Service.Meta.hostname) \(.Service.Tags | map(select(startswith("state="))) | first // "state=?" | sub("state="; ""))"' 2> /dev/null; }
active_edges() { consul_edges | grep -c ' active$'; }
cloud_servers() { find "$CLOUD" -maxdepth 1 -name '*.json' | wc -l | tr -d ' '; }
new_certificate() {
  "${ORIGIN[@]}" exec -T control php -r '
    $key = openssl_pkey_new(["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => "prime256v1"]);
    $csr = openssl_csr_new(["commonName" => "*.edge.radio.test"], $key, ["digest_alg" => "sha256"]);
    $cert = openssl_csr_sign($csr, null, $key, 30, ["digest_alg" => "sha256"], random_int(1, PHP_INT_MAX));
    openssl_x509_export($cert, $certPem); openssl_pkey_export($key, $keyPem);
    @mkdir("/app/var/edge", 0700, true);
    file_put_contents("/app/var/edge/edge.pem.new", $certPem.$keyPem); rename("/app/var/edge/edge.pem.new", "/app/var/edge/edge.pem");'
}
MASTER='http://e2e.out.radio.test/video/live.m3u8'
watch() { tools curl -s --max-time 10 -A "${2:-VideoTest/1.0}" "$1"; }

if [ "${BUILD:-1}" = 1 ]; then
  for image in "control/docker/Dockerfile $CONTROL_IMAGE" "icecast/Dockerfile $ICECAST_IMAGE" "balancer/Dockerfile $BALANCER_IMAGE" \
    "nss/Dockerfile $NSS_IMAGE" "eas/Dockerfile $EAS_IMAGE" "loadgen/Dockerfile $LOADGEN_IMAGE" "encoder/tests/tools.Dockerfile $TOOLS_IMAGE"; do
    read -r dockerfile tag <<< "$image"
    docker build -q -f "$ROOT/$dockerfile" -t "$tag" "$ROOT" > /dev/null || die "Das Abbild $tag ließ sich nicht bauen ($dockerfile)."
  done
fi

# Einstellungen des Laufs: Edge-Server ohne TLS im Netz des Tests, kurze Takte, die Attrappe als Anbieter. Die Annahme
# von Video gibt ihre Ports nur auf der lokalen Adresse frei; die Quelle sendet im Netz des Tests.
mkdir -p "$CLOUD" "$EDGES"
export SCALE_CLOUD_DIR="$CLOUD" HCLOUD_TOKEN=video-cloud-token-0123456789 RADIO_VERSION=0.0.0-test PLATFORM_DOMAIN=radio.test
export EDGE_DOMAIN=edge.radio.test INTERNAL_TOKEN_EAS=e2e-eas-token-0123456789 EAS_NSS_TOKEN=video-nss-token-0123456789
export INTERNAL_TOKEN_VIDEO=e2e-video-token-0123456789 VIDEO_RTMP_PORT=127.0.0.1:0 VIDEO_SRT_PORT=127.0.0.1:0
# Im Betrieb weicht die Kodierung den übrigen Diensten des Origin (VIDEO_CPU_SHARES=256). Hier teilen sich Origin,
# Edge-Server und Zuschauer einen Rechner: Mit dem kleinen Gewicht fällt die Kodierung hinter die Echtzeit zurück, sobald
# die Zuschauer kommen, und die Annahme trennt sie. Der Lauf fragt, ob die Auslieferung hält, und gibt ihr deshalb Vorrang.
export VIDEO_CPU_SHARES="$CPU_SHARES"
export EAS_CLOUD_PROVIDER=hetzner EAS_DNS_PROVIDER=mock EAS_EDGE_SCHEME=http EAS_EDGE_PORT=80
export EAS_TICK_SECONDS=1 EAS_SCALE_COOLDOWN_SECONDS=5 EAS_REPORT_SECONDS=5 EAS_CLOUD_SYNC_SECONDS=10 EAS_RETRY_BACKOFF_SECONDS=2
export EAS_NSS_RECONNECT_SECONDS=1 EAS_STATS_MAX_AGE_SECONDS=6 EAS_EDGE_CHECK_INTERVAL_SECONDS=2 EAS_PROVISION_TIMEOUT_SECONDS=300
export BALANCER_EDGE_REFRESH_SECONDS=1 BALANCER_EDGE_POOL_MAX_AGE_SECONDS=30
export E2E_ORIGIN_PUBLIC_URL=http://origin.radio.test
export E2E_EDGE_ENV='EDGE_HTTP_PUBLISH=127.0.0.1:0,EDGE_HTTPS_PUBLISH=127.0.0.1:0,RELAY_UPDATE_SECONDS=2,NSS_INTERVAL_MS=1000'

out="$("${ORIGIN[@]}" up -d --wait --wait-timeout 240 consul fake-cloud control worker icecast balancer traefik vector video-ingest 2>&1)"
require $? "origin startet mit consul, der attrappe der cloud und der annahme von video" "$(tail -n 5 <<< "$out")"
port="$("${ORIGIN[@]}" port control 8080 2> /dev/null)"; port="${port##*:}"
[ -n "$port" ] || die "control hat keinen Port auf der lokalen Adresse bekommen"
CONTROL="http://127.0.0.1:$port"
cloud_loop & CLOUD_PID=$!

# --- Schritt 1: zwei Edge-Server, der Sender sendet Bild ---
code="$("${ORIGIN[@]}" exec -T control php bin/console app:setup-code | tr -d '\r\n')"
api POST /api/setup "{\"code\":\"$code\",\"name\":\"E2E Betrieb\",\"email\":\"betrieb@example.org\",\"password\":\"$PASSWORD\"}" > /dev/null
report $? "ersteinrichtung mit einrichtungscode"
api POST /api/stations '{"slug":"e2e","name":"E2E-Sender"}' > /dev/null
report $? "sender angelegt"
new_certificate
report $? "zertifikat der edge-domain liegt bei control"
out="$(api POST /api/edges/groups '{"name":"test","capacity_tx_mbit":1000,"capacity_rx_mbit":1000,"scale_up_percent":70,"scale_down_percent":30,"min_active":2,"max_nodes":2,"min_spare":0,"max_spare":0,"server_type":"cpx31","location":"nbg1"}')"
report $? "knotengruppe angelegt (zwei server)" "$out"
out="$("${ORIGIN[@]}" up -d --wait --wait-timeout 120 eas 2>&1)"
require $? "eas startet" "$(tail -n 5 <<< "$out")"
two_active() { [ "$(active_edges)" = 2 ]; }
wait_for "$WAIT" two_active
require $? "eas bestellt zwei server, consul meldet beide gesund und aktiv" "server: $(cloud_servers), consul: $(consul_edges | tr '\n' ',')"
mapfile -t EDGE_NAMES < <(consul_edges | sed -n 's/ active$//p' | sort)

state="$(api POST /api/stations/e2e/video/key)"
report $? "der sender bekommt einen streamschlüssel" "$(jq -c 'del(.key, .ingest)' <<< "$state" 2> /dev/null)"
publish="$(jq -r '.ingest.rtmp.url' <<< "$state" 2> /dev/null | sed -E 's|^rtmp://[^/]+/|rtmp://video-ingest:1935/|')"
out="$(api PATCH /api/stations/e2e/video "{\"enabled\":true,\"ladder\":$LADDER_JSON}")"
[ "$(jq -r '.enabled' <<< "$out" 2> /dev/null)" = true ] && [ "$(jq -c '.ladder' <<< "$out")" = "$LADDER_JSON" ]
require $? "video ist für den sender eingeschaltet, mit der leiter $LADDER" "$out"
# Der Verteiler kennt den Kanal mit seiner nächsten Tabelle.
offline() { out="$(tools curl -s --max-time 10 -w '\n%{http_code}' "$MASTER?src=probe")"; [ "$(tail -n 1 <<< "$out")" = 404 ] && grep -q 'kein Bild' <<< "$out"; }
wait_for 30 offline
report $? "ohne bild antwortet der verteiler mit 404 und sagt, dass der sender gerade nicht überträgt" "$out"
# Sitzungen zählen ab einer Mindestdauer; der Lauf ist kürzer als die Vorgabe des Betriebs.
api PATCH /api/settings/stats.min_session_duration '{"value":10}' > /dev/null
report $? "mindestdauer einer sitzung auf 10 sekunden gestellt"
# Quelle: Testbild mit Ton, im Netz der Annahme; verbindet sich nach jedem Abbruch neu.
docker run -d --name "$PROJECT-source" --label "rp-video-e2e=$PROJECT" --network "${PROJECT}_encoding" --cpu-shares "$CPU_SHARES" \
  -e PUBLISH="$publish" -e SIZE="$SOURCE_SIZE" -e FPS="$SOURCE_FPS" -e KBPS="$SOURCE_KBPS" "$TOOLS_IMAGE" sh -c '
  while :; do
    ffmpeg -nostdin -loglevel error -re -f lavfi -i "testsrc2=size=$SIZE:rate=$FPS" -f lavfi -i "sine=frequency=440:sample_rate=48000" \
      -c:v libx264 -preset ultrafast -tune zerolatency -pix_fmt yuv420p -g "$((FPS * 2))" -b:v "${KBPS}k" -c:a aac -b:a 96k -ac 2 \
      -f flv "$PUBLISH"
    sleep 1
  done' > /dev/null
report $? "die quelle sendet ein testbild ($SOURCE_SIZE, $SOURCE_FPS bilder je sekunde) per rtmp"
connected() { [ "$(api GET /api/stations/e2e/video 2> /dev/null | jq -r '.connected' 2> /dev/null)" = true ]; }
wait_for 60 connected
require $? "control kennt die laufende übertragung" "$(api GET /api/stations/e2e/video | jq -c '{connected, protocol, last_rejected}')"

# --- Schritt 2: Listen, Links und ein Player ---
listed() { master="$(watch "$MASTER?src=probe")"; [ "$(grep -c '\.m3u8?session=' <<< "$master")" = "$(jq 'length' <<< "$LADDER_JSON")" ]; }
wait_for "$WAIT" listed
require $? "der verteiler nennt jede qualität des senders" "$master"
out="$(grep '\.m3u8?session=' <<< "$master" | sed 's/\.m3u8.*//' | sort | tr '\n' ',')"
[ "$out" = "$QUALITIES," ]
report $? "die hauptliste nennt die qualitäten $QUALITIES" "$out"
variant_link="$(grep -m 1 '\.m3u8?session=' <<< "$master")"
# Jeder Abruf der Hauptliste ist ein neuer Zuschauer; der Verteiler verteilt sie auf die Edge-Server.
hosts=""
for _ in $(seq 1 12); do
  link="$(watch "$MASTER?src=probe" | grep -m 1 '\.m3u8?session=')"
  hosts+="$(watch "${MASTER%live.m3u8}$link" | grep -m 1 '^https\?://' | sed -E 's|^https?://([^/]+)/.*|\1|')"$'\n'
done
out="$(sort -u <<< "$hosts" | sed '/^$/d' | tr '\n' ',')"
[ "$out" = "$(printf '%s.edge.radio.test,' "${EDGE_NAMES[@]}")" ]
report $? "die segmentlinks zeigen auf beide edge-server" "$out"
media="$(watch "${MASTER%live.m3u8}$variant_link")"
segment="$(grep -m 1 '^https\?://' <<< "$media")"
case "$segment" in *"/video/e2e/"*".ts?session="*"&expires="*"&signature="*"&src=probe") true ;; *) false ;; esac
report $? "die medienliste nennt signierte links mit dem weg des zuschauers" "$segment"
out="$(tools curl -s --max-time 10 -o /dev/null -w '%{http_code} %{size_download}' "$segment")"
[ "${out%% *}" = 200 ] && [ "${out##* }" -ge 2000 ]
report $? "das segment kommt über den edge-server" "$out"
out="$(tools curl -s --max-time 10 -o /dev/null -w '%{http_code}' "$(sed -E 's/signature=([0-9a-f])/signature=\1\1/' <<< "$segment")")"
[ "$out" = 403 ]
report $? "ein veränderter link wird am edge-server abgelehnt" "$out"
# Ein Player: ffmpeg liest die Hauptliste, folgt den Listen und Links und entpackt Bild und Ton.
out="$(tools sh -c 'ffprobe -v error -user_agent "VideoTest-Player/1.0" -show_entries stream=codec_type,codec_name,height -of csv=p=0 "$1" | sort -u | tr "\n" " "' sh "$MASTER?src=player" 2>&1)"
expected="$(jq -r 'map("h264,video," + split(":")[0]) | sort | join(" ")' <<< "$LADDER_JSON")"
grep -q 'aac,audio' <<< "$out" && [ "$(grep -o 'h264,video,[0-9]*' <<< "$out" | sort -u | tr '\n' ' ' | sed 's/ $//')" = "$expected" ]
report $? "ein player bekommt bild in jeder qualität und ton" "$out"
out="$(tools sh -c 'ffmpeg -nostdin -v error -user_agent "VideoTest-Player/1.0" -i "$1" -t 4 -map 0:v:0 -map 0:a:0 -f null - 2>&1; echo "exit $?"' sh "$MASTER?src=player")"
[ "$(tail -n 1 <<< "$out")" = "exit 0" ]
report $? "der player spielt vier sekunden bild und ton ohne fehler" "$out"
page="$(tools curl -s --max-time 10 -w '\n%{http_code}' 'http://e2e.out.radio.test/player/video')"
script="$(grep -o '/player/video-[0-9a-z.]*\.js' <<< "$page" | head -n 1)"
[ "$(tail -n 1 <<< "$page")" = 200 ] && grep -q "data-source=\"[^\"]*e2e\.out\.radio\.test/video/live\.m3u8" <<< "$page" && [ -n "$script" ]
report $? "die seite für zuschauer nennt die hauptliste des senders" "$(tail -n 1 <<< "$page") $script"
out="$(tools curl -s --max-time 10 -o /dev/null -w '%{http_code} %{size_download}' "http://e2e.out.radio.test$script")"
[ "${out%% *}" = 200 ] && [ "${out##* }" -ge 500 ]
report $? "das skript der seite wird ausgeliefert" "$out"

# --- Schritt 3: die Zuschauer ---
docker run -d --name "$PROJECT-viewers" --label "rp-video-e2e=$PROJECT" --network "${PROJECT}_default" \
  -e LOADGEN_URL="$MASTER?src=loadgen" -e LOADGEN_STAGES="$VIEWERS:86400" -e LOADGEN_RAMP_PER_SECOND="$RAMP" \
  -e LOADGEN_USER_AGENT="$AGENT" -e LOADGEN_RECONNECT_DELAY_MS=500 -e LOADGEN_LOST_AFTER_MS=15000 \
  -e LOADGEN_STALL_TIMEOUT_MS=12000 -e LOADGEN_REPORT_SECONDS=5 "$LOADGEN_IMAGE" > /dev/null
report $? "$VIEWERS zuschauer kommen, $RAMP je sekunde"
all_watching() { docker logs "$PROJECT-viewers" 2>&1 | grep 'Stand nach' | tail -n 1 | grep -q ": $VIEWERS von $VIEWERS "; }
wait_for "$WAIT" all_watching
report $? "alle $VIEWERS zuschauer sehen zu" "$(docker logs "$PROJECT-viewers" 2>&1 | tail -n 1)"
STARTED="$(date +%s)"
sleep "$HOLD"
all_watching
report $? "nach $HOLD sekunden sehen noch alle zu" "$(docker logs "$PROJECT-viewers" 2>&1 | tail -n 1)"
ELAPSED=$(( $(date +%s) - STARTED ))
docker kill -s INT "$PROJECT-viewers" > /dev/null 2>&1
docker wait "$PROJECT-viewers" > /dev/null 2>&1
summary="$(docker logs "$PROJECT-viewers" 2> /dev/null | tail -n 1)"
[ "$(jq -r '.listeners_at_end' <<< "$summary" 2> /dev/null)" = "$VIEWERS" ]
report $? "der lastgenerator meldet am ende alle $VIEWERS zuschauer verbunden" "$summary"
[ "$(jq -r '.lost == 0 and .interruptions == 0 and .failed_connects == 0' <<< "$summary" 2> /dev/null)" = true ]
report $? "kein zuschauer verlor das bild: kein abbruch, kein gescheiterter abruf" "$(jq -c '{lost, interruptions, failed_connects, reconnects, max_gap_ms, last_error}' <<< "$summary" 2> /dev/null)"
[ "$(jq -r --arg a "${EDGE_NAMES[0]}.edge.radio.test" --arg b "${EDGE_NAMES[1]}.edge.radio.test" '(.hosts | keys | sort) == ([$a, $b] | sort) and (.hosts | map(. > 0) | all)' <<< "$summary" 2> /dev/null)" = true ]
report $? "beide edge-server liefern den zuschauern segmente" "$(jq -c '.hosts' <<< "$summary" 2> /dev/null)"

# --- Schritt 4: eine Sitzung je Zuschauer ---
sessions_ready() { [ "$(sql "select count(distinct user_agent) from stats_video_sessions where user_agent like '$AGENT %'" 2> /dev/null)" = "$VIEWERS" ]; }
wait_for 180 sessions_ready
report $? "die statistik kennt alle $VIEWERS zuschauer" "$(sql "select count(distinct user_agent) from stats_video_sessions where user_agent like '$AGENT %'") zuschauer, $(sql "select count(*) from stats_connections where video and user_agent like '$AGENT %'") abrufe von segmenten"
out="$(sql "select count(*) from stats_video_sessions where user_agent like '$AGENT %'")"
[ "$out" = "$VIEWERS" ]
report $? "jeder zuschauer zählt als eine sitzung" "$out sitzungen, mehrfach: $(sql "select user_agent, count(*) from stats_video_sessions where user_agent like '$AGENT %' group by 1 having count(*) > 1 limit 5" | tr '\n' ' ')"
out="$(sql "select count(*) from stats_sessions where user_agent like '$AGENT %'")"
[ "$out" = 0 ]
report $? "zuschauer stehen nicht bei den hörern" "$out sitzungen bei den hörern"
out="$(sql "select count(distinct node) from stats_connections where video and user_agent like '$AGENT %'")"
[ "$out" = 2 ]
report $? "die abrufe beider edge-server stehen in der statistik" "$(sql "select node, count(*) from stats_connections where video and user_agent like '$AGENT %' group by 1 order by 1" | tr '\n' ' ')"
covered() { [ "$(sql "select coalesce(min(duration_seconds), 0) from stats_video_sessions where user_agent like '$AGENT %'" 2> /dev/null)" -ge $((ELAPSED - 20)) ]; }
wait_for 120 covered
report $? "die sitzungen decken die zeit, in der alle zusahen" "kürzeste: $(sql "select min(duration_seconds) from stats_video_sessions where user_agent like '$AGENT %'") s, alle sahen zu: $ELAPSED s"
out="$(sql "select string_agg(distinct q, ',' order by q) from stats_video_sessions, jsonb_object_keys(hls_variants) q where user_agent like '$AGENT %'")"
[ "$out" = "$QUALITIES" ]
report $? "die sitzungen nennen die gesehenen qualitäten" "$out"
# Gestern bis morgen: Der Sender rechnet in seiner Zeitzone, der Lauf kann dort an einem anderen Tag liegen.
stats="$(api GET "/api/stations/e2e/video/stats?from=$(date -u -d yesterday +%F)&to=$(date -u -d tomorrow +%F)")"
out="$(sql "select count(*) from stats_video_sessions where counted and user_agent like '$AGENT %'")"
[ "$out" = "$VIEWERS" ]
report $? "jede dieser sitzungen zählt" "$out gezählt, ausgeschlossen: $(sql "select coalesce(excluded_reason, 'zu kurz'), count(*) from stats_video_sessions where not counted and user_agent like '$AGENT %' group by 1" | tr '\n' ' ')"
counted="$(sql "select count(*) from stats_video_sessions s join stations st on st.id = s.station_id where st.slug = 'e2e' and s.counted")"
[ "$(jq -r '.totals.sessions' <<< "$stats" 2> /dev/null)" = "$counted" ] && [ "$(jq -r '.totals.peak_concurrent' <<< "$stats" 2> /dev/null)" -ge "$VIEWERS" ]
report $? "die zahlen der oberfläche nennen diese sitzungen und den höchststand" "oberfläche: $(jq -c '.totals' <<< "$stats" 2> /dev/null), gezählt in der tabelle: $counted"

# --- Schritt 5: das Bild endet ---
docker rm -f "$PROJECT-source" > /dev/null 2>&1
report $? "die quelle beendet die übertragung"
wait_for "$WAIT" offline
report $? "ohne bild antwortet der verteiler wieder mit 404 und sagt, dass der sender nicht überträgt" "$out"
disconnected() { [ "$(api GET /api/stations/e2e/video 2> /dev/null | jq -r '.connected' 2> /dev/null)" = false ]; }
wait_for 60 disconnected
report $? "control zeigt den kanal als wartend" "$(api GET /api/stations/e2e/video | jq -c '{connected, connected_at}')"

echo "Ergebnis: $VIEWERS Zuschauer, alle zugleich $ELAPSED s, Lastgenerator $summary"
if [ "$FAILURES" -gt 0 ]; then echo "$FAILURES Prüfungen fehlgeschlagen."; exit 1; fi
echo "Alle Prüfungen bestanden."
