#!/usr/bin/env bash
# Zwischenspeicher für HLS auf dem Edge-Server (Dienst hls-cache aus deploy/edge/compose.yaml) gegen einen
# nachgestellten Origin: Viele gleichzeitige Abrufe eines neuen Segments erzeugen einen Abruf am Origin, abgelaufene
# und gefälschte Links enden mit 403 und Text, und dieselben festen Prüfwerte wie im Test des Verteilers
# (services/balancer/tests/hls.rs) werden gleich bewertet.
# Braucht Docker mit dem Compose-Plugin und jq.
# Umgebung: TOOLS_IMAGE (Python und curl, Vorgabe radio-platform-encoder-tools:test), HLS_CACHE_IMAGE, KEEP=1 (nicht
# aufräumen), HLS_CACHE_TEST_REQUESTS (gleichzeitige Abrufe, Vorgabe 50, 2 bis 500), HLS_CACHE_TEST_DELAY_MS (Antwortzeit
# des Origin, Vorgabe 800, 100 bis 5000), HLS_CACHE_TEST_WAIT_SECONDS (Warten auf den Start, Vorgabe 60, 10 bis 600).
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
EDGE="$ROOT/deploy/edge"
TOOLS_IMAGE="${TOOLS_IMAGE:-radio-platform-encoder-tools:test}"
REQUESTS="${HLS_CACHE_TEST_REQUESTS:-50}"
DELAY_MS="${HLS_CACHE_TEST_DELAY_MS:-800}"
WAIT="${HLS_CACHE_TEST_WAIT_SECONDS:-60}"
PROJECT="rp-hls-cache-$$-$RANDOM"
# Derselbe Schlüssel und dieselben Prüfwerte wie in services/balancer/tests/hls.rs.
KEY=0123456789abcdef0123456789abcdef
SESSION=AAECAwQFBgcICQoLDA0ODw
FIXED_VALID='/hls/visador/aac-96/42.aac?session=AAECAwQFBgcICQoLDA0ODw&expires=4102444800&signature=f59b2b8f241406e1146ce3f93428f539ef3e65dde32e6a3cc29c9d30aa8a5bad'
FIXED_EXPIRED='/hls/visador/he-aac-48/7.aac?session=_-8AAQIDBAUGBwgJCgsMDQ&expires=1000000000&signature=e7bff74f10c1b13846ec4ba36dfe4ab4d674d7caf281e4d932fe9e16c1ad4320'
EXPIRED_TEXT='Der Link ist abgelaufen. Lade die Wiedergabeliste neu.'
INVALID_TEXT='Der Link ist ungültig. Lade die Wiedergabeliste neu.'
FAILURES=0
WORK="$(mktemp -d)"

report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }
die() { echo "FEHLER $1"; FAILURES=$((FAILURES + 1)); exit 1; }
for value in "$REQUESTS:HLS_CACHE_TEST_REQUESTS:2:500" "$DELAY_MS:HLS_CACHE_TEST_DELAY_MS:100:5000" "$WAIT:HLS_CACHE_TEST_WAIT_SECONDS:10:600"; do
  IFS=: read -r number name min max <<< "$value"
  [[ "$number" =~ ^[0-9]+$ ]] && [ "$number" -ge "$min" ] && [ "$number" -le "$max" ] \
    || die "$name muss eine ganze Zahl von $min bis $max sein, ist aber „$number“."
done
command -v jq > /dev/null 2>&1 || die "jq fehlt. Der Test liest damit die Zählung des nachgestellten Origin; installiere jq."

# Werte, die compose.yaml für die anderen Dienste verlangt; hier startet nur hls-cache.
cat > "$WORK/env" <<ENV
ORIGIN_URL=http://origin.invalid
RELAY_AUTH=unused
ICECAST_IMAGE=unused
NSS_IMAGE=unused
EDGE_FQDN=edge.radio.test
EDGE_HOSTNAME=edge-test
EDGE_TOKEN=unused
CONTROL_URL=http://control.invalid
NSS_TOKEN=unused
ICECAST_ADMIN_PASSWORD=unused
ICECAST_SOURCE_PASSWORD=unused
ENV
compose() { local project="$1"; shift; docker compose -p "$project" --project-directory "$EDGE" --env-file "$WORK/env" -f "$EDGE/compose.yaml" "$@"; }
NETWORK="${PROJECT}_default"
tools() { docker run --rm --network "$NETWORK" -v "$EDGE/tests:/it:ro" "$TOOLS_IMAGE" "$@"; }
probe() { tools python3 /it/hls_cache_probe.py "$@"; }
# fetch PFAD_UND_ABFRAGE [DIENST]: Kopfzeilen nach $WORK/headers, Inhalt nach $WORK/body, Ausgabe ist der Status.
fetch() { tools curl -s --path-as-is -o /dev/stderr -D /dev/stdout -w '\nstatus=%{http_code}\n' "http://${2:-hls-cache}:8080$1" > "$WORK/headers" 2> "$WORK/body"; sed -n 's/^status=//p' "$WORK/headers"; }
header() { grep -i "^$1:" "$WORK/headers" | tr -d '\r' | cut -d' ' -f2-; }
stats() { tools curl -sf http://traefik:8001/_stats; }
origin_count() { stats | jq -r --arg path "$1" '.[$path].count // 0'; }
origin_total() { stats | jq -r '[.[].count] | add // 0'; }
now() { date +%s; }
signed() { printf '%s?%s' "$1" "$(probe link "$KEY" "$1" "${3:-$SESSION}" "$2")"; }
# refused NAME ADRESSE TEXT [STATUS]: Der Edge-Server lehnt ab, mit Text, und fragt den Origin nicht.
refused() {
  local before status
  before="$(origin_total)"
  status="$(fetch "$2")"
  [ "$status" = "${4:-403}" ] && [ "$(cat "$WORK/body")" = "$3" ] && [ "$(origin_total)" = "$before" ]
  report $? "$1" "Status $status, Antwort „$(head -c 200 "$WORK/body")“"
}

cleanup() {
  if [ "$FAILURES" -gt 0 ]; then
    echo "--- Protokoll hls-cache (Ende)"
    compose "$PROJECT" logs --no-color --tail 30 hls-cache 2>&1 | sed 's/^/    /'
  fi
  if [ "${KEEP:-0}" = 1 ]; then echo "Behalten: Compose-Projekte $PROJECT und $PROJECT-off, Ordner $WORK"; return; fi
  docker rm -f "$PROJECT-origin" > /dev/null 2>&1
  compose "$PROJECT-check" down -v --remove-orphans > /dev/null 2>&1
  compose "$PROJECT-off" down -v --remove-orphans > /dev/null 2>&1
  compose "$PROJECT" down -v --remove-orphans > /dev/null 2>&1
  rm -rf "$WORK"
}
trap cleanup EXIT

# Der Zwischenspeicher startet vor dem Origin: Er sucht dessen Adresse erst beim Abruf.
HLS_SIGNING_KEY="$KEY" compose "$PROJECT" up -d --no-deps hls-cache > "$WORK/up.log" 2>&1 \
  || { cat "$WORK/up.log"; die "Der Dienst hls-cache ließ sich nicht starten."; }
docker run -d --name "$PROJECT-origin" --network "$NETWORK" --network-alias traefik -v "$EDGE/tests:/it:ro" "$TOOLS_IMAGE" \
  python3 /it/hls_cache_probe.py origin 8001 "$DELAY_MS" 24 > /dev/null || die "Der nachgestellte Origin ließ sich nicht starten."
ready=1
for _ in $(seq 1 "$WAIT"); do
  [ "$(fetch /healthz)" = 204 ] && stats > /dev/null 2>&1 && { ready=0; break; }
  sleep 1
done
report $ready "hls-cache und der nachgestellte Origin antworten"
[ $ready -eq 0 ] || exit 1
out="$(compose "$PROJECT" exec -T hls-cache id -u 2>&1)"
[ "$out" = 101 ]
report $? "hls-cache läuft ohne root" "$out"
! compose "$PROJECT" logs --no-color hls-cache 2>&1 | grep -E '\[(warn|error|crit|emerg)\]' > /dev/null
report $? "nginx startet ohne warnung" "$(compose "$PROJECT" logs --no-color hls-cache 2>&1 | grep -E '\[(warn|error|crit|emerg)\]' | head -n 3)"

# Viele Hörer rufen dasselbe neue Segment zugleich ab, jeder mit eigenem Link.
path=/hls/visador/aac-96/100.aac
out="$(probe burst "$REQUESTS" http://hls-cache:8080 "$path" "$KEY" 120)"
[ "$(jq -r --arg n "$REQUESTS" '.statuses["200"] == ($n | tonumber) and (.bodies | length) == 1 and .bodies[0] == "segment:/hls/visador/aac-96/100.aac"' <<< "$out")" = true ]
report $? "$REQUESTS gleichzeitige abrufe bekommen alle das segment" "$out"
count="$(origin_count "$path")"
[ "$count" = 1 ]
report $? "dafür fragt der edge-server den origin genau einmal" "$count Abrufe am Origin"

# Ein späterer Abruf mit neuem Link kommt aus dem Speicher; die Kopfzeilen stimmen.
status="$(fetch "$(signed "$path" "$(($(now) + 120))" BBECAwQFBgcICQoLDA0ODw)&src=web&player=p-1")"
[ "$status" = 200 ] && [ "$(cat "$WORK/body")" = "segment:$path" ] && [ "$(origin_count "$path")" = 1 ]
report $? "ein späterer abruf kommt aus dem speicher" "Status $status, $(origin_count "$path") Abrufe am Origin"
[ "$(header Access-Control-Allow-Origin)" = '*' ] && [ "$(grep -ci '^access-control-allow-origin:' "$WORK/headers")" = 1 ]
report $? "die freigabe für fremde seiten steht genau einmal da" "$(grep -i '^access-control' "$WORK/headers" | tr -d '\r' | tr '\n' ' ')"
[ "$(header Cache-Control)" = 'public, max-age=24' ] && [ "$(header Content-Type)" = audio/aac ]
report $? "haltedauer und typ kommen vom origin" "$(header Cache-Control), $(header Content-Type)"

# Abgelaufen: 403 mit Text, auch wenn das Segment im Speicher liegt.
refused "abgelaufener link endet mit 403 und text" "$(signed "$path" "$(($(now) - 1))")" "$EXPIRED_TEXT"
[ "$(header Content-Type)" = 'text/plain; charset=utf-8' ] && [ "$(header Cache-Control)" = no-store ] && [ "$(header Access-Control-Allow-Origin)" = '*' ]
report $? "die ablehnung ist text, bleibt in keinem speicher und ist für den player lesbar" "$(header Content-Type), $(header Cache-Control), $(header Access-Control-Allow-Origin)"
# Die Grenze der Frist auf die Sekunde, mit fester Uhr: Bis zur genannten Sekunde gilt der Link, danach nicht mehr.
image="$(docker inspect -f '{{.Config.Image}}' "$(compose "$PROJECT" ps -q hls-cache)")"
verdict() { docker run --rm --entrypoint njs -e K="$1" -e T="$2" -e N="$3" -v "$EDGE/hls:/edge:ro" "$image" -c 'import hls from "/edge/hls.js"; console.log(hls.verdict(process.env.K, process.env.T, Number(process.env.N)))' 2>&1; }
out="$(verdict "$KEY" "$FIXED_EXPIRED" 999999999) $(verdict "$KEY" "$FIXED_EXPIRED" 1000000000) $(verdict "$KEY" "$FIXED_EXPIRED" 1000000001)"
[ "$out" = "ok ok expired" ]
report $? "bis zur genannten sekunde gilt der link, eine sekunde später ist er abgelaufen" "$out"
out="$(verdict "" "$FIXED_VALID" 0) $(verdict "$KEY" "$FIXED_VALID" 4102444800) $(verdict "anderer-schluessel-0123456789abcdef" "$FIXED_VALID" 0) $(verdict "$KEY" "${FIXED_VALID%d}e" 4102444801)"
[ "$out" = "off ok invalid invalid" ]
report $? "ohne schlüssel aus, mit fremdem schlüssel ungültig, signatur zählt vor der frist" "$out"

# Gefälscht: 403 mit Text, der Origin wird nicht gefragt.
expires="$(($(now) + 120))"
good="$(probe link "$KEY" "$path" "$SESSION" "$expires")"
signature="${good##*signature=}"
other=/hls/visador/aac-96/101.aac
if [ "${signature: -1}" = 0 ]; then wrong="${signature%?}1"; else wrong="${signature%?}0"; fi
refused "falsche signatur" "$path?session=$SESSION&expires=$expires&signature=$wrong" "$INVALID_TEXT"
refused "signatur in großbuchstaben" "$path?session=$SESSION&expires=$expires&signature=$(tr a-f A-F <<< "$signature")" "$INVALID_TEXT"
refused "signatur eines anderen segments" "$other?$good" "$INVALID_TEXT"
refused "andere sitzung" "$path?session=BBECAwQFBgcICQoLDA0ODw&expires=$expires&signature=$signature" "$INVALID_TEXT"
refused "verlängerte frist" "$path?session=$SESSION&expires=$((expires + 3600))&signature=$signature" "$INVALID_TEXT"
refused "verlängerte frist zählt als ungültig, auch wenn sie abgelaufen wäre" "$path?session=$SESSION&expires=$(($(now) - 600))&signature=$signature" "$INVALID_TEXT"
refused "ohne signatur" "$path?session=$SESSION&expires=$expires" "$INVALID_TEXT"
refused "ohne alles" "$path" "$INVALID_TEXT"
refused "frist mit vorzeichen" "$path?session=$SESSION&expires=+$expires&signature=$signature" "$INVALID_TEXT"
refused "frist mit führender null" "$path?session=$SESSION&expires=0$expires&signature=$signature" "$INVALID_TEXT"
refused "frist mit 16 stellen" "$(signed "$path" 1000000000000000)" "$INVALID_TEXT"
refused "sitzung in fremder form" "$(signed "$path" "$expires" kurz)" "$INVALID_TEXT"
refused "kodierter pfad" "/hls/visador/aac-96/%31%30%30.aac?$good" "$INVALID_TEXT"
refused "pfad mit umweg" "/hls/visador/x/../aac-96/100.aac?$good" "$INVALID_TEXT"
refused "datei, die kein segment ist" "$(signed /hls/visador/aac-96.state "$expires")" "$INVALID_TEXT"
refused "liste über den edge-server" "$(signed /hls/visador/aac-96.m3u8 "$expires")" "$INVALID_TEXT"
refused "adresse außerhalb von hls" "/visador/mp3" "Diese Adresse gibt es auf dem Edge-Server nicht. Prüfe die Adresse oder frag beim Sender nach." 404

# Feste Prüfwerte: derselbe Link wie im Test des Verteilers, gleich bewertet.
status="$(fetch "$FIXED_VALID")"
[ "$status" = 200 ] && [ "$(cat "$WORK/body")" = "segment:/hls/visador/aac-96/42.aac" ]
report $? "fester prüfwert mit ferner frist gilt" "Status $status, $(head -c 120 "$WORK/body")"
refused "fester prüfwert mit vergangener frist ist abgelaufen, nicht ungültig" "$FIXED_EXPIRED" "$EXPIRED_TEXT"
refused "fester prüfwert mit einem geänderten zeichen ist ungültig" "${FIXED_VALID%d}e" "$INVALID_TEXT"

# Video: Segmente mit Bild laufen über denselben Speicher, unter eigenem Pfad und mit eigener Endung.
picture=/video/visador/720p/100.ts
status="$(fetch "$(signed "$picture" "$expires")")"
[ "$status" = 200 ] && [ "$(cat "$WORK/body")" = "segment:$picture" ] && [ "$(origin_count "$picture")" = 1 ]
report $? "ein segment mit bild kommt mit gültigem link vom origin" "Status $status, $(head -c 120 "$WORK/body"), $(origin_count "$picture") Abrufe am Origin"
[ "$(header Content-Type)" = video/mp2t ] && [ "$(header Cache-Control)" = 'public, max-age=24' ] && [ "$(header Access-Control-Allow-Origin)" = '*' ]
report $? "typ, haltedauer und freigabe des bildsegments stimmen" "$(header Content-Type), $(header Cache-Control), $(header Access-Control-Allow-Origin)"
status="$(fetch "$(signed "$picture" "$expires" BBECAwQFBgcICQoLDA0ODw)&src=web")"
[ "$status" = 200 ] && [ "$(origin_count "$picture")" = 1 ]
report $? "der nächste zuschauer bekommt das bildsegment aus dem speicher" "Status $status, $(origin_count "$picture") Abrufe am Origin"
refused "bildsegment ohne signatur" "$picture" "$INVALID_TEXT"
refused "abgelaufener link auf ein bildsegment" "$(signed "$picture" "$(($(now) - 1))")" "$EXPIRED_TEXT"
refused "die signatur eines hörfunk-segments gilt nicht für bild" "$picture?$(probe link "$KEY" /hls/visador/720p/100.ts "$SESSION" "$expires")" "$INVALID_TEXT"
refused "tonsegment unter dem pfad für bild" "$(signed /video/visador/720p/100.aac "$expires")" "$INVALID_TEXT"
refused "bildsegment unter dem pfad für hörfunk" "$(signed /hls/visador/720p/100.ts "$expires")" "$INVALID_TEXT"
refused "liste für bild über den edge-server" "$(signed /video/visador/720p/index.m3u8 "$expires")" "$INVALID_TEXT"
refused "halb geschriebenes bildsegment" "$(signed /video/visador/720p/100.ts.tmp "$expires")" "$INVALID_TEXT"
refused "bildsegment mit umweg im pfad" "/video/visador/x/../720p/100.ts?$(probe link "$KEY" "$picture" "$SESSION" "$expires")" "$INVALID_TEXT"
refused "adresse neben dem pfad für bild" "/videos/visador/720p/100.ts" "Diese Adresse gibt es auf dem Edge-Server nicht. Prüfe die Adresse oder frag beim Sender nach." 404

# Was der Origin nicht hat, bleibt nicht im Speicher.
missing=/hls/missing/aac-96/5.aac
first="$(fetch "$(signed "$missing" "$expires")")"; second="$(fetch "$(signed "$missing" "$expires")")"
[ "$first" = 404 ] && [ "$second" = 404 ] && [ "$(origin_count "$missing")" = 2 ]
report $? "ein fehlendes segment bleibt 404 und wird jedes mal neu gefragt" "$first, $second, $(origin_count "$missing") Abrufe am Origin"

# Ohne Schlüssel ist HLS auf dem Server aus.
compose "$PROJECT-off" up -d --no-deps hls-cache > "$WORK/up-off.log" 2>&1
docker network connect --alias hls-cache-off "$NETWORK" "$(compose "$PROJECT-off" ps -q hls-cache)" > /dev/null 2>&1
off=1
for _ in $(seq 1 "$WAIT"); do [ "$(fetch /healthz hls-cache-off)" = 204 ] && { off=0; break; }; sleep 1; done
status="$(fetch "$FIXED_VALID" hls-cache-off)"
[ $off -eq 0 ] && [ "$status" = 404 ] && [ "$(cat "$WORK/body")" = 'HLS ist auf diesem Server nicht eingerichtet. Frag beim Betreiber der Plattform nach.' ]
report $? "ohne schlüssel antwortet der edge-server mit 404 und text" "Status $status, $(head -c 160 "$WORK/body")"
compose "$PROJECT-off" logs --no-color hls-cache 2>&1 | grep -F "HLS_SIGNING_KEY ist leer, HLS bleibt auf diesem Server aus" > /dev/null
report $? "das protokoll nennt den fehlenden schlüssel"

# Einstellungen außerhalb der Grenzen: Der Dienst startet nicht und sagt, welcher Wert es ist.
for setting in HLS_CACHE_MAX_MB=viel HLS_CACHE_MAX_MB=15 HLS_CACHE_INACTIVE_SECONDS=9 HLS_CACHE_LOCK_SECONDS=61 HLS_CACHE_CONNECTIONS=63 HLS_CACHE_LOG_LEVEL=laut HLS_CACHE_RESOLVE_SECONDS=0 'HLS_CACHE_RESOLVER=kein namensdienst'; do
  out="$(env "$setting" HLS_SIGNING_KEY="$KEY" docker compose -p "$PROJECT-check" --project-directory "$EDGE" --env-file "$WORK/env" -f "$EDGE/compose.yaml" run --rm --no-deps -T hls-cache 2>&1)"; rc=$?
  [ $rc -eq 64 ] && grep -F "hls-cache: ${setting%%=*} muss" <<< "$out" > /dev/null && grep -F "EDGE_ENV am Origin" <<< "$out" > /dev/null
  report $? "$setting wird erklärt" "rc $rc, $(tail -n 2 <<< "$out" | tr '\n' ' ')"
done
docker compose -p "$PROJECT-check" --project-directory "$EDGE" --env-file "$WORK/env" -f "$EDGE/compose.yaml" down -v --remove-orphans > /dev/null 2>&1
# Andere Werte als die Vorgaben gelten.
out="$(HLS_CACHE_MAX_MB=32 HLS_CACHE_INACTIVE_SECONDS=30 HLS_CACHE_LOCK_SECONDS=2 HLS_SIGNING_KEY="$KEY" docker compose -p "$PROJECT-check" --project-directory "$EDGE" --env-file "$WORK/env" -f "$EDGE/compose.yaml" run --rm --no-deps -T --entrypoint sh hls-cache -c 'sed "s/^exec nginx.*/cat \/tmp\/nginx.conf/" /edge/entrypoint.sh | sh' 2>&1)"
grep -F 'max_size=32m' <<< "$out" > /dev/null && grep -F 'inactive=30s' <<< "$out" > /dev/null && grep -F 'proxy_cache_lock_timeout 2s;' <<< "$out" > /dev/null && grep -F 'proxy_cache_key $uri;' <<< "$out" > /dev/null
report $? "andere werte als die vorgaben stehen in der konfiguration" "$(grep -E 'max_size|inactive|lock_timeout' <<< "$out" | tr '\n' ' ')"
docker compose -p "$PROJECT-check" --project-directory "$EDGE" --env-file "$WORK/env" -f "$EDGE/compose.yaml" down -v --remove-orphans > /dev/null 2>&1

if [ "$FAILURES" -gt 0 ]; then echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; fi
echo "Alle Prüfungen bestanden."
