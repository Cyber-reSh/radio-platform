#!/usr/bin/env bash
# Prüft deploy.sh mit einer Attrappe für docker: Reihenfolge Encoder bauen → Sicherung → Pull → Migration → Start →
# Gesundheit, Abbruch ohne Änderung bei fehlgeschlagenem Bau oder fehlgeschlagener Sicherung, Rückweg bei ungesunder
# Version, Altports, Quelle des Encoders, Bestätigung bei restore, Icecast mit dem Digest seines Abbilds.
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$HERE/../deploy.sh"
FAILURES=0
report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
mkdir -p "$WORK/bin" "$WORK/state"

# Attrappe: schreibt jeden Aufruf in calls.log; Verhalten über MOCK_FAIL (Teilstring eines Aufrufs) und MOCK_UNHEALTHY.
# calls.log.pins hält je Aufruf fest, welches Icecast-Abbild Compose genannt bekam („tag“: das Tag der Version).
# MOCK_ICECAST_DIGEST: Digest, unter dem das Icecast-Abbild auf dem Server liegt; MOCK_RUNNING_ICECAST: Abbild des
# laufenden Icecast-Containers; MOCK_WITH_ICECAST=1 nennt Icecast auch in der Liste aller Abbilder.
# MOCK_PLAN: Ausgabe des Probelaufs „--dry-run up -d“; MOCK_PLAN_FAIL=1 lässt ihn scheitern. In calls.log steht er als „preview“.
# MOCK_BUILD_HELP: Hilfe von „docker build“ (Vorgabe: mit --resource).
# MOCK_ICECAST_CONTENT und MOCK_RUNNING_CONTENT: Kennung des Inhalts im Label des neuen Abbilds und des laufenden
# Containers.
cat > "$WORK/bin/docker" <<'MOCK'
#!/usr/bin/env bash
args="$*"
version="${RADIO_VERSION:-}"
if [[ "$args" == *" --dry-run up -d" ]]; then
  echo "v=$version preview" >> "$MOCK_LOG"; printf '%s\n' "${MOCK_PLAN:-}"; [ -z "${MOCK_PLAN_FAIL:-}" ]; exit $?
fi
echo "v=$version ${args#*-f * -f * }" >> "$MOCK_LOG"
echo "${RADIO_ICECAST_IMAGE:-tag} v=$version ${args#*-f * -f * }" >> "$MOCK_LOG.pins"
if [ -n "${MOCK_FAIL:-}" ] && [[ "$args" == *"$MOCK_FAIL"* ]]; then exit 1; fi
case "$args" in
  "build --help") echo "${MOCK_BUILD_HELP-      --resource stringArray          Resource limits for build}" ;;
  *" pg_dump "*) printf 'PGDMP-attrappe' ;;
  *" config --images icecast"*) echo "ghcr.io/x/radio-platform-icecast:$version" ;;
  *" config --images recorder"*) echo "postgres:17"; echo "ghcr.io/x/radio-platform-control:$version" ;;
  *" config --images"*) for r in ghcr.io/x/radio-platform-control radio-platform-encoder; do echo "$r:$version"; done; echo "traefik:v3.6"
    [ -z "${MOCK_WITH_ICECAST:-}" ] || echo "${RADIO_ICECAST_IMAGE:-ghcr.io/x/radio-platform-icecast:$version}" ;;
  "image inspect "*"Config.Env"*)
    # Versionen aus MOCK_WITHOUT_RECORDER kennen den Mitschnitt noch nicht.
    echo PATH=/usr/bin
    [[ " ${MOCK_WITHOUT_RECORDER:-} " == *" ${args##*:} "* ]] || echo RECORDINGS_DIR=/recordings ;;
  "image inspect "*)
    [[ "$args" == *" ghcr.io/x/radio-platform-icecast:"* ]] || exit 1
    if [[ "$args" == *"Config.Labels"* ]]; then
      [[ "$args" == *'"radio-platform.content-id"'* ]] || exit 1
      echo "${MOCK_ICECAST_CONTENT:-}"; exit 0
    fi
    [ -n "${MOCK_ICECAST_DIGEST:-}" ] || exit 0
    # Dasselbe Abbild liegt auch unter einem fremden Namen vor; gefragt ist der Digest des eigenen.
    echo "ghcr.io/mirror/radio-platform-icecast@sha256:$(printf '0%.0s' $(seq 64))"
    echo "ghcr.io/x/radio-platform-icecast@sha256:$MOCK_ICECAST_DIGEST" ;;
  *" ps -q icecast"*) [ -z "${MOCK_RUNNING_ICECAST:-}" ] || echo c0ffee ;;
  "inspect --format "*)
    if [[ "$args" == *"Config.Labels"* ]]; then
      [[ "$args" == *'"radio-platform.content-id"'* ]] || exit 1
      echo "${MOCK_RUNNING_CONTENT:-}"
    else
      echo "${MOCK_RUNNING_ICECAST:-}"
    fi ;;
  "image ls "*) for t in ${MOCK_IMAGE_TAGS:-}; do echo "$t"; done ;;
  *" pg_restore --list"*) cat > /dev/null ;;
  *" pg_restore "*) cat > /dev/null ;;
  *" ps --format "*)
    for s in traefik postgres control icecast encoder balancer logrotate vector; do
      if [ "${MOCK_UNHEALTHY:-}" = "$version" ] && [ "$s" = control ]; then echo "$s running unhealthy"; else echo "$s running healthy"; fi
    done
    echo "worker running "; echo "recorder ${MOCK_RECORDER_STATE:-running} "
    # Dienste der Edge-Server (compose.edges.yaml); MOCK_EAS_STATE lässt eas ausfallen.
    echo "consul running healthy"; echo "eas ${MOCK_EAS_STATE:-running healthy}"; echo "edge-certificate running "
    # Annahme von Video (compose.video.yaml); MOCK_VIDEO_STATE lässt sie ausfallen.
    echo "video-ingest ${MOCK_VIDEO_STATE:-running} " ;;
esac
exit 0
MOCK
chmod +x "$WORK/bin/docker"

cat > "$WORK/.env" <<ENV
PLATFORM_DOMAIN=radio.test
DEPLOY_STATE_DIR=$WORK/state
DEPLOY_HEALTH_TIMEOUT=10
DEPLOY_HEALTH_POLL_SECONDS=5
LEGACY_LISTENER_PORTS=8040, 8000
ENCODER_PORT_RANGE=8100-8299
INGEST_LEGACY_PORT=8010
BACKUP_KEEP=2
INGEST_TOKEN=0123456789abcdef0123456789abcdef
SERVICE_CPU_WEIGHTS=off
DEPLOY_BUILD_CPU_WEIGHT=off
ENV

run() { PATH="$WORK/bin:$PATH" MOCK_LOG="$WORK/calls.log" DEPLOY_ENV_FILE="$WORK/.env" DEPLOY_PORTS_FILE="$WORK/ports.yaml" DEPLOY_TRAEFIK_ENV_FILE="$WORK/traefik.env" bash "$SCRIPT" "$@"; }
echo 'CF_DNS_API_TOKEN=test-token' > "$WORK/traefik.env"
calls() { cut -d' ' -f2- "$WORK/calls.log" | sed -E 's/^(compose )?//' | awk '{print $1, $2, $3}'; }

# Erste Installation: keine Sicherung, dann Pull, Migration, Start, Prüfung.
: > "$WORK/calls.log"
out="$(run deploy 0.1.0 2>&1)"; rc=$?
report $rc "erste installation läuft durch" "$out"
order="$(grep -oE 'build encoder|pg_dump|pull|run --rm migrate|up -d|ps --format' "$WORK/calls.log" | uniq | tr '\n' ',')"
[ "$order" = "build encoder,pull,run --rm migrate,up -d,ps --format," ]
report $? "reihenfolge ohne sicherung bei erster installation" "$order"
order="$(grep -oE 'entrypoint chown migrate -R control:control /geoip|run --rm migrate' "$WORK/calls.log" | uniq | tr '\n' ',')"
[ "$order" = "entrypoint chown migrate -R control:control /geoip,run --rm migrate," ]
report $? "volume für geoip gehört control, vor der migration" "$order"
# Mit cap_drop ALL darf auch root keine Besitzer ändern: Der Schritt holt sich CHOWN ausdrücklich zurück.
grep -q -- '--user root --cap-add CHOWN --entrypoint chown migrate -R control:control /geoip' "$WORK/calls.log"
report $? "der schritt für das geoip-volume bekommt die fähigkeit CHOWN" "$(grep 'chown' "$WORK/calls.log" | head -2)"
grep -q '^v=0.1.0 build encoder$' "$WORK/calls.log"
report $? "encoder wird für 0.1.0 gebaut" "$(cat "$WORK/calls.log")"
grep ' pull' "$WORK/calls.log" | grep -q -- '--ignore-buildable'
report $? "pull lässt den gebauten encoder aus" "$(grep ' pull' "$WORK/calls.log")"
[ "$(cat "$WORK/state/current-version")" = 0.1.0 ]
report $? "aktuelle version 0.1.0 gemerkt"
grep -q '"8040:8040"' "$WORK/ports.yaml" && grep -q '"8000:8000"' "$WORK/ports.yaml" \
  && grep -q 'BALANCER_LISTEN: "0.0.0.0:8080,0.0.0.0:8040,0.0.0.0:8000"' "$WORK/ports.yaml"
report $? "altports 8040 und 8000 freigegeben" "$(cat "$WORK/ports.yaml")"
# Die Altports gibt Traefik frei, damit jede Hörerverbindung im Zugriffsprotokoll steht.
[ "$(sed -n '/^  traefik:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -c '"80[04]0:80[04]0"')" = 2 ] \
  && ! sed -n '/^  balancer:/,$p' "$WORK/ports.yaml" | grep -q 'ports:'
report $? "altports liegen bei traefik, nicht beim verteiler" "$(cat "$WORK/ports.yaml")"
# Zuspielung ohne TLS über Traefik (hier 8010 statt der Vorgabe 8000); die Ports der Sendeprogramme bleiben zu.
sed -n '/^  traefik:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q '"8010:8010"' && ! grep -q '8100-8299' "$WORK/ports.yaml"
report $? "zuspielung ohne tls bei traefik, encoder-ports zu" "$(cat "$WORK/ports.yaml")"

# Update: Sicherung zuerst, mit alter Version; Prüfung der Sicherung; dann neue Version.
: > "$WORK/calls.log"
out="$(run deploy 0.2.0 2>&1)"; rc=$?
report $rc "update auf 0.2.0 läuft durch" "$out"
order="$(grep -oE 'build encoder|pg_dump|pg_restore --list|pull|run --rm migrate|up -d|ps --format' "$WORK/calls.log" | uniq | tr '\n' ',')"
[ "$order" = "build encoder,pg_dump,pg_restore --list,pull,run --rm migrate,up -d,ps --format," ]
report $? "reihenfolge bau → sicherung → prüfung → pull → migration → start → gesundheit" "$order"
grep 'pg_dump' "$WORK/calls.log" | grep -q '^v=0.1.0 '
report $? "sicherung läuft mit der alten version"
ls "$WORK/state/backup/"radio-*-0.1.0.dump > /dev/null 2>&1
report $? "sicherungsdatei mit version im namen"
[ "$(cat "$WORK/state/previous-version")" = 0.1.0 ] && [ "$(cat "$WORK/state/current-version")" = 0.2.0 ]
report $? "vorige 0.1.0, aktuelle 0.2.0"

# Anmeldelink: reicht Konto und Gültigkeit an control weiter; ohne Konto kommt ein Hinweis statt eines Aufrufs.
: > "$WORK/calls.log"
run login-link betrieb@example.org > /dev/null 2>&1 && run login-link betrieb@example.org 90 > /dev/null 2>&1 \
  && run login-link betrieb@example.org --unlock > /dev/null 2>&1
rc=$?
[ $rc -eq 0 ] && grep -q 'exec -T control php bin/console app:login-link -- betrieb@example.org$' "$WORK/calls.log" \
  && grep -q 'exec -T control php bin/console app:login-link --minutes=90 -- betrieb@example.org$' "$WORK/calls.log" \
  && grep -q 'exec -T control php bin/console app:login-link --unlock -- betrieb@example.org$' "$WORK/calls.log"
report $? "anmeldelink für ein konto, mit und ohne gültigkeit, mit freigabe" "$(cat "$WORK/calls.log")"
: > "$WORK/calls.log"
out="$(run login-link betrieb@example.org --entsperren 2>&1)"; rc=$?
[ $rc -ne 0 ] && grep -qF -- '--entsperren' <<< "$out" && ! grep -q 'login-link' "$WORK/calls.log"
report $? "anmeldelink mit unbekannter angabe: verständlicher hinweis" "$out"
: > "$WORK/calls.log"
out="$(run login-link 2>&1)"; rc=$?
[ $rc -ne 0 ] && grep -qF 'E-Mail-Adresse des Kontos' <<< "$out" && ! grep -q 'login-link' "$WORK/calls.log"
report $? "anmeldelink ohne konto: verständlicher hinweis" "$out"
out="$(run hilfe 2>&1)"
grep -qF 'deploy.sh setup-code' <<< "$out" && grep -qF 'deploy.sh login-link' <<< "$out" && ! grep -qF 'Einstellungen stehen in .env' <<< "$out"
report $? "übersicht nennt alle befehle" "$out"

# Bau des Encoders scheitert: keine Sicherung, kein Pull, keine Migration, Version unverändert.
: > "$WORK/calls.log"
out="$(MOCK_FAIL='build encoder' run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -ne 0 ] && ! grep -qE 'pg_dump| pull| migrate| up -d' "$WORK/calls.log" && [ "$(cat "$WORK/state/current-version")" = 0.2.0 ]
report $? "fehlgeschlagener bau bricht vor jeder änderung ab" "$out"
grep -q "Encoder für Version 0.3.0 ließ sich nicht bauen.*Tag v0.3.0.*Es läuft weiter 0.2.0" <<< "$out"
report $? "meldung nennt tag und laufende version" "$out"

# Fehlgeschlagene Sicherung: kein Pull, keine Migration, Version unverändert.
: > "$WORK/calls.log"
out="$(MOCK_FAIL=pg_dump run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -ne 0 ] && ! grep -qE ' pull| migrate| up -d' "$WORK/calls.log" && [ "$(cat "$WORK/state/current-version")" = 0.2.0 ]
report $? "fehlgeschlagene sicherung bricht vor jeder änderung ab" "$out"
grep -q "Sicherung der Datenbank ist fehlgeschlagen" <<< "$out"
report $? "meldung nennt die sicherung" "$out"

# Unlesbare Sicherung: Abbruch, Datei bleibt zur Ansicht.
: > "$WORK/calls.log"
out="$(MOCK_FAIL='pg_restore --list' run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -ne 0 ] && ! grep -q ' pull' "$WORK/calls.log" && ls "$WORK/state/backup/"*.broken > /dev/null 2>&1
report $? "unlesbare sicherung bricht ab und bleibt liegen" "$out"

# Migration scheitert: alte Version läuft weiter, kein Start der neuen.
: > "$WORK/calls.log"
out="$(MOCK_FAIL='run --rm migrate' run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -ne 0 ] && ! grep -q ' up -d' "$WORK/calls.log" && [ "$(cat "$WORK/state/current-version")" = 0.2.0 ]
report $? "fehlgeschlagene migration startet die neue version nicht" "$out"

# Neue Version ungesund: automatisch zurück auf 0.2.0, Hinweis auf restore.
: > "$WORK/calls.log"
out="$(MOCK_UNHEALTHY=0.3.0 run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -ne 0 ] && grep 'up -d' "$WORK/calls.log" | tail -n 1 | grep -q '^v=0.2.0 ' && [ "$(cat "$WORK/state/current-version")" = 0.2.0 ]
report $? "ungesunde version führt zurück auf 0.2.0" "$out"
grep -q "deploy.sh restore .*radio-.*-0.2.0.dump --yes" <<< "$out"
report $? "meldung nennt die sicherung für restore" "$out"

# Aufbewahrung: BACKUP_KEEP=2 lässt die zwei neuesten Sicherungen.
[ "$(ls -1 "$WORK/state/backup/"radio-*.dump | wc -l | tr -d ' ')" -le 2 ]
report $? "aufbewahrung nach BACKUP_KEEP"

cp -a "$WORK/state" "$WORK/state.saved"
# Aufräumen: laufende und vorige Version bleiben, mit DEPLOY_IMAGE_KEEP aufgefüllt; fremde Abbilder bleiben unberührt.
prune_run() {
  echo 0.2.0 > "$WORK/state/current-version"; : > "$WORK/calls.log"
  MOCK_IMAGE_TAGS="0.1.0 0.2.0 0.2.1 0.3.0 latest" run deploy 0.3.0 >/dev/null 2>&1
  grep -oE '^v= image rm [^ ]+' "$WORK/calls.log" | sed 's/^v= image rm //' | sort | tr '\n' ','
}
removed="$(prune_run)"
[ "$removed" = "ghcr.io/x/radio-platform-control:0.1.0,ghcr.io/x/radio-platform-control:0.2.1,radio-platform-encoder:0.1.0,radio-platform-encoder:0.2.1," ]
report $? "aufräumen behält laufende und vorige version" "$removed"
removed="$(DEPLOY_IMAGE_KEEP=3 prune_run)"
[ "$removed" = "ghcr.io/x/radio-platform-control:0.1.0,radio-platform-encoder:0.1.0," ]
report $? "aufräumen folgt DEPLOY_IMAGE_KEEP=3" "$removed"
removed="$(DEPLOY_IMAGE_KEEP=0 prune_run)"
[ -z "$removed" ]
report $? "DEPLOY_IMAGE_KEEP=0 behält alle abbilder" "$removed"
prune_run >/dev/null; grep -q '^v= builder prune -f --max-used-space 10gb$' "$WORK/calls.log"
report $? "build-cache wird auf die vorgabe begrenzt" "$(grep builder "$WORK/calls.log")"
DEPLOY_BUILD_CACHE_MAX=500mb prune_run >/dev/null; grep -q -- '--max-used-space 500mb$' "$WORK/calls.log"
report $? "build-cache folgt DEPLOY_BUILD_CACHE_MAX" "$(grep builder "$WORK/calls.log")"
DEPLOY_BUILD_CACHE_MAX=0 prune_run >/dev/null; ! grep -q 'builder prune' "$WORK/calls.log"
report $? "DEPLOY_BUILD_CACHE_MAX=0 lässt den cache unberührt"
out="$(DEPLOY_IMAGE_KEEP=1 run status 2>&1)"; rc=$?
[ $rc -ne 0 ] && grep -q "DEPLOY_IMAGE_KEEP muss 0" <<< "$out"
report $? "DEPLOY_IMAGE_KEEP=1 wird mit meldung abgelehnt" "$out"
# Gewicht beim Bau des Encoders: Die Vorgabe und ein anderer Wert gehen als Grenze an „docker build“, „off“ und ein
# Docker ohne --resource bauen über Compose.
grep -v '^DEPLOY_BUILD_CPU_WEIGHT=' "$WORK/.env" > "$WORK/.env.weight"
weight_run() { : > "$WORK/calls.log"; PATH="$WORK/bin:$PATH" MOCK_LOG="$WORK/calls.log" DEPLOY_ENV_FILE="$WORK/.env.weight" DEPLOY_PORTS_FILE="$WORK/ports.yaml" DEPLOY_TRAEFIK_ENV_FILE="$WORK/traefik.env" bash "$SCRIPT" "$@" 2>&1; }
build_calls() { grep -E '^v=[0-9.]* build ' "$WORK/calls.log" | grep -v -- '--help$'; }
keep_version="$(cat "$WORK/state/current-version")"
out="$(weight_run deploy "$keep_version")"; rc=$?
[ $rc -eq 0 ] && [ "$(build_calls)" = "v= build --resource cpu-shares=128 -f encoder/Dockerfile -t radio-platform-encoder:$keep_version https://github.com/Cyber-reSh/radio-platform.git#v$keep_version" ]
report $? "der encoder wird mit niedrigem cpu-gewicht gebaut (vorgabe 128)" "$(build_calls; echo "$out" | tail -3)"
order="$(grep -oE 'build --resource|pg_dump|run --rm migrate|up -d' "$WORK/calls.log" | uniq | tr '\n' ',')"
[ "$order" = "build --resource,pg_dump,run --rm migrate,up -d," ]
report $? "der bau mit gewicht kommt vor sicherung, migration und start" "$order"
out="$(DEPLOY_BUILD_CPU_WEIGHT=512 ENCODER_IMAGE=mirror/encoder ENCODER_SOURCE=ssh://git.example/radio.git weight_run deploy "$keep_version")"
[ "$(build_calls)" = "v= build --resource cpu-shares=512 -f encoder/Dockerfile -t mirror/encoder:$keep_version ssh://git.example/radio.git#v$keep_version" ]
report $? "gewicht, name des abbilds und quelle folgen den einstellungen" "$(build_calls)"
# Der Bau steht auch in compose.yaml (Rückweg, wenn ein Abbild fehlt). Beide Stellen müssen dasselbe bauen.
encoder_block="$(sed -n '/^  encoder:/,/^    environment:/p' "$(dirname "$SCRIPT")/compose.yaml")"
grep -qF 'image: ${ENCODER_IMAGE:-radio-platform-encoder}:${RADIO_VERSION}' <<< "$encoder_block" \
  && grep -qF 'context: ${ENCODER_SOURCE:-https://github.com/Cyber-reSh/radio-platform.git}#v${RADIO_VERSION}' <<< "$encoder_block" \
  && grep -qE '^      dockerfile: encoder/Dockerfile$' <<< "$encoder_block" \
  && [ "$(printf '%s\n' "$encoder_block" | sed -n '/^    build:/,/^    [a-z]/p' | grep -cE '^      [a-z_]+:')" -eq 2 ]
report $? "compose.yaml baut dasselbe abbild aus derselben quelle, ohne weitere bau-angaben" "$encoder_block"
out="$(DEPLOY_BUILD_CPU_WEIGHT=off weight_run deploy "$keep_version")"
[ "$(build_calls)" = "v=$keep_version build encoder" ]
report $? "DEPLOY_BUILD_CPU_WEIGHT=off baut über compose ohne gewicht" "$(build_calls)"
out="$(MOCK_BUILD_HELP='--tag stringArray' weight_run deploy "$keep_version")"; rc=$?
[ $rc -eq 0 ] && [ "$(build_calls)" = "v=$keep_version build encoder" ] && grep -q 'Hinweis: .*--resource' <<< "$out" && grep -q 'DEPLOY_BUILD_CPU_WEIGHT=off' <<< "$out"
report $? "ein docker ohne --resource baut ohne gewicht weiter und meldet das" "$(build_calls; echo "$out" | head -4)"
out="$(MOCK_FAIL='build --resource' weight_run deploy 9.9.9)"; rc=$?
[ $rc -ne 0 ] && grep -q 'ließ sich nicht bauen' <<< "$out" && ! grep -qE 'pg_dump|migrate|up -d' "$WORK/calls.log"
report $? "fehlgeschlagener bau mit gewicht bricht vor jeder änderung ab" "$out"
for bad in 1 262145 viel 0128; do
  out="$(DEPLOY_BUILD_CPU_WEIGHT=$bad weight_run status)"; rc=$?
  [ $rc -ne 0 ] && grep -q "DEPLOY_BUILD_CPU_WEIGHT muss" <<< "$out" && grep -qF "„$bad“" <<< "$out"
  report $? "DEPLOY_BUILD_CPU_WEIGHT=$bad wird mit meldung abgelehnt" "$out"
done

# Fremde Dienste (Traefik, Datenbank, Protokolle): Ein neues Abbild startet sie neu. deploy.sh sagt das vor dem ersten
# Eingriff an, und DEPLOY_UPDATE_BASE_IMAGES=0 holt beim Ausrollen nur die Abbilder der Plattform.
base_run() { : > "$WORK/calls.log"; run deploy "$keep_version" 2>&1; }
plan_line() { printf ' Container radio-platform-%s-1 %s \n' "$1" "$2"; }
out="$(MOCK_PLAN="$(plan_line traefik Recreate; plan_line traefik Recreated; plan_line postgres Running; plan_line vector Running)" base_run)"; rc=$?
[ $rc -eq 0 ] && grep -q '^Traefik startet .*neu.*Hörer.*getrennt' <<< "$out" && ! grep -qE '^(Die Datenbank|vector|logrotate) startet' <<< "$out"
report $? "neues abbild von traefik: ansage, dass die hörer getrennt werden" "$out"
order="$(grep -oE 'pg_dump|pull|preview|run --rm (--no-deps )?|up -d' "$WORK/calls.log" | uniq | tr '\n' ',')"
[ "$order" = "pg_dump,pull,preview,run --rm --no-deps ,run --rm ,up -d," ]
report $? "die ansage kommt nach dem holen und vor dem ersten eingriff" "$order"
out="$(MOCK_PLAN="$(plan_line postgres Recreate; plan_line vector Recreate; plan_line traefik Running)" base_run)"
grep -q '^Die Datenbank startet .*neu.*Streams laufen weiter' <<< "$out" && grep -q '^vector startet .*neu' <<< "$out" && ! grep -q '^Traefik startet' <<< "$out"
report $? "neues abbild der datenbank und von vector: ansage, dass die streams weiterlaufen" "$out"
out="$(MOCK_PLAN="$(for s in traefik postgres logrotate vector; do plan_line $s Running; done; plan_line control Recreate)" base_run)"
! grep -qE '^(Traefik|Die Datenbank|logrotate|vector|control) startet' <<< "$out"
report $? "bleiben die fremden dienste stehen, gibt es keine ansage" "$out"
out="$(MOCK_PLAN_FAIL=1 base_run)"; rc=$?
[ $rc -eq 0 ] && grep -q '^Hinweis: .*Probelauf' <<< "$out"
report $? "ein gescheiterter probelauf hält das ausrollen nicht an und wird gemeldet" "$out"
ice="$(printf 'a%.0s' $(seq 64))"
ice_run() { MOCK_ICECAST_DIGEST="$ice" MOCK_RUNNING_ICECAST="ghcr.io/x/radio-platform-icecast@sha256:$ice" base_run; }
out="$(MOCK_PLAN="$(plan_line traefik Recreate)" ice_run)"
grep -q 'Icecast läuft weiter' <<< "$out" && ! grep -q 'Hörer bleiben verbunden' <<< "$out"
report $? "startet traefik neu, verspricht die ansage zu icecast keine durchgehende verbindung" "$out"
out="$(MOCK_PLAN="$(plan_line traefik Running)" ice_run)"
grep -q 'Icecast läuft weiter und die Hörer bleiben verbunden' <<< "$out"
report $? "bleibt traefik stehen, bleibt die ansage zu icecast" "$out"
base_run >/dev/null; grep -q "^v=$keep_version pull --ignore-buildable$" "$WORK/calls.log"
report $? "vorgabe: das ausrollen holt alle abbilder" "$(grep pull "$WORK/calls.log")"
DEPLOY_UPDATE_BASE_IMAGES=0 base_run >/dev/null; pulled="$(sed -n "s/^v=$keep_version pull --ignore-buildable //p" "$WORK/calls.log")"
[ "$pulled" = "migrate control worker recorder icecast balancer" ]
report $? "DEPLOY_UPDATE_BASE_IMAGES=0 holt nur die abbilder der plattform" "$(grep pull "$WORK/calls.log")"
services="$(sed -n '/^services:/,/^networks:\|^volumes:/p' "$(dirname "$SCRIPT")/compose.yaml" | sed -nE 's/^  ([a-z-]+):$/\1/p' | sort | tr '\n' ' ')"
known="$(printf '%s\n' $pulled encoder traefik postgres logrotate vector | sort | tr '\n' ' ')"
[ -n "$services" ] && [ "$services" = "$known" ]
report $? "jeder dienst aus compose.yaml ist als eigener oder fremder dienst bekannt" "compose: $services / deploy.sh: $known"

# Mitschnitt (Issue 178): Steht sein Dienst, bleibt die neue Version aktiv und deploy.sh sagt es. Eine ältere Version
# ohne Mitschnitt startet beim Rückweg ohne ihn.
out="$(base_run)"
! grep -q 'Mitschnitt' <<< "$out" && ! grep -q -- '--scale' "$WORK/calls.log"
report $? "läuft der mitschnitt, sagt das ausrollen nichts dazu" "$out"
out="$(MOCK_RECORDER_STATE=restarting base_run)"; rc=$?
[ $rc -eq 0 ] && grep -q 'Hinweis: Der Mitschnitt (Dienst „recorder“) läuft nicht' <<< "$out" && grep -q 'läuft\.$' <<< "$out"
report $? "ein stehender mitschnitt hält das ausrollen nicht an und wird gemeldet" "$out"
out="$(MOCK_WITHOUT_RECORDER="$keep_version" base_run)"; rc=$?
[ $rc -eq 0 ] && grep -q "^v=$keep_version up -d --scale recorder=0" "$WORK/calls.log" && grep -q "Version $keep_version kennt den Mitschnitt noch nicht" <<< "$out"
report $? "eine version ohne mitschnitt startet ohne seinen dienst" "$out $(grep 'up -d' "$WORK/calls.log")"
echo 'RECORDINGS_PATH=aufnahmen' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?; [ $rc -ne 0 ] && grep -q 'RECORDINGS_PATH muss leer oder ein ganzer Pfad' <<< "$out"
report $? "RECORDINGS_PATH ohne ganzen pfad wird erklärt" "$out"
echo "RECORDINGS_PATH=$WORK/fehlt" >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?; [ $rc -ne 0 ] && grep -q "Den Ordner $WORK/fehlt aus RECORDINGS_PATH gibt es nicht" <<< "$out"
report $? "ein fehlender ordner für den mitschnitt wird erklärt" "$out"
echo "RECORDINGS_PATH=$WORK/state" >> "$WORK/.env"
run render > /dev/null 2>&1
report $? "ein vorhandener ordner für den mitschnitt wird angenommen"
echo 'RECORDINGS_PATH=' >> "$WORK/.env"

out="$(DEPLOY_UPDATE_BASE_IMAGES=ja run status 2>&1)"; rc=$?
[ $rc -ne 0 ] && grep -q "DEPLOY_UPDATE_BASE_IMAGES muss 0" <<< "$out"
report $? "DEPLOY_UPDATE_BASE_IMAGES=ja wird mit meldung abgelehnt" "$out"

out="$(DEPLOY_BUILD_CACHE_MAX=viel run status 2>&1)"; rc=$?
[ $rc -ne 0 ] && grep -q "DEPLOY_BUILD_CACHE_MAX muss 0" <<< "$out"
report $? "DEPLOY_BUILD_CACHE_MAX=viel wird mit meldung abgelehnt" "$out"
out="$(MOCK_IMAGE_TAGS="0.1.0 0.2.0 0.3.0" MOCK_FAIL="image rm" run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && grep -q "ließ sich nicht entfernen" <<< "$out"
report $? "fehlgeschlagenes entfernen hält das ausrollen nicht an" "$out"
rm -rf "$WORK/state" && mv "$WORK/state.saved" "$WORK/state"

# Icecast läuft über ein Ausrollen weiter (Issue 158): Liegt das Abbild der Version mit Digest auf dem Server, nennt
# deploy.sh es Compose mit diesem Digest. Bleibt er gleich, lässt Compose den Container stehen.
cp -a "$WORK/state" "$WORK/state.saved"
ICE=ghcr.io/x/radio-platform-icecast
D1="$(printf 'a%.0s' $(seq 64))"; D2="$(printf 'b%.0s' $(seq 64))"
fresh() { rm -rf "$WORK/state"; cp -a "$WORK/state.saved" "$WORK/state"; : > "$WORK/calls.log"; : > "$WORK/calls.log.pins"; }
# Abbild, das Compose beim letzten Aufruf mit diesem Befehl genannt bekam.
pinned() { grep -E "^[^ ]+ v=[0-9.]* $1" "$WORK/calls.log.pins" | tail -n 1 | cut -d' ' -f1; }
fresh; out="$(MOCK_ICECAST_DIGEST=$D1 MOCK_RUNNING_ICECAST="$ICE@sha256:$D1" run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(pinned 'up -d')" = "$ICE@sha256:$D1" ]
report $? "icecast startet mit dem digest seines abbilds" "$(grep 'up -d' "$WORK/calls.log.pins"; echo "$out")"
[ "$(pinned 'pull')" = tag ] && [ "$(pinned 'build encoder')" = tag ]
report $? "geholt wird das abbild über das tag der version" "$(grep -E ' pull| build' "$WORK/calls.log.pins")"
grep -q "Das Abbild von Icecast ist in Version 0.3.0 unverändert: Icecast läuft weiter und die Hörer bleiben verbunden" <<< "$out"
report $? "gleicher digest: meldung, dass icecast weiterläuft" "$out"
[ "$(pinned 'ps --format')" = "$ICE@sha256:$D1" ]
report $? "die gesundheitsprüfung sieht dieselbe angabe wie der start" "$(grep 'ps --format' "$WORK/calls.log.pins" | tail -2)"
fresh; out="$(MOCK_ICECAST_DIGEST=$D2 MOCK_RUNNING_ICECAST="$ICE@sha256:$D1" run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(pinned 'up -d')" = "$ICE@sha256:$D2" ] \
  && grep -q "Das Abbild von Icecast hat sich mit Version 0.3.0 geändert: Icecast startet neu" <<< "$out"
report $? "anderer digest: neues abbild und meldung zum neustart" "$out"
fresh; out="$(MOCK_ICECAST_DIGEST=$D1 MOCK_RUNNING_ICECAST="$ICE:0.2.0" run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && grep -q "hat sich mit Version 0.3.0 geändert" <<< "$out"
report $? "erster lauf mit digest: der container lief noch mit dem tag und startet einmal neu" "$out"
# Zwei Versionen kurz nacheinander gebaut: gleicher Inhalt (Kennung im Label), verschiedene Digests. Icecast läuft
# aus diesem Inhalt schon, sein Abbild bleibt die Angabe und der Container bleibt stehen.
fresh; out="$(MOCK_ICECAST_DIGEST=$D2 MOCK_ICECAST_CONTENT=inhalt-a MOCK_RUNNING_ICECAST="$ICE@sha256:$D1" MOCK_RUNNING_CONTENT=inhalt-a run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(pinned 'up -d')" = "$ICE@sha256:$D1" ] && grep -q "ist in Version 0.3.0 unverändert" <<< "$out"
report $? "gleicher inhalt, anderer digest: das laufende abbild bleibt" "$(grep 'up -d' "$WORK/calls.log.pins"; echo "$out")"
fresh; out="$(MOCK_ICECAST_DIGEST=$D2 MOCK_ICECAST_CONTENT=inhalt-b MOCK_RUNNING_ICECAST="$ICE@sha256:$D1" MOCK_RUNNING_CONTENT=inhalt-a run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(pinned 'up -d')" = "$ICE@sha256:$D2" ] && grep -q "hat sich mit Version 0.3.0 geändert" <<< "$out"
report $? "anderer inhalt: das neue abbild gilt" "$(grep 'up -d' "$WORK/calls.log.pins"; echo "$out")"
fresh; out="$(MOCK_ICECAST_DIGEST=$D2 MOCK_ICECAST_CONTENT=inhalt-a MOCK_RUNNING_ICECAST="$ICE@sha256:$D1" run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(pinned 'up -d')" = "$ICE@sha256:$D2" ]
report $? "laufendes abbild ohne kennung: das neue abbild gilt" "$(grep 'up -d' "$WORK/calls.log.pins")"
fresh; out="$(MOCK_ICECAST_DIGEST=$D2 MOCK_RUNNING_ICECAST="$ICE@sha256:$D1" run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(pinned 'up -d')" = "$ICE@sha256:$D2" ]
report $? "zwei abbilder ohne kennung gelten nicht als gleich" "$(grep 'up -d' "$WORK/calls.log.pins")"
# Lief der Container noch mit einem Tag, bleibt es beim Digest des neuen Abbilds: Ein Tag fiele dem Aufräumen zum Opfer.
fresh; out="$(MOCK_ICECAST_DIGEST=$D2 MOCK_ICECAST_CONTENT=inhalt-a MOCK_RUNNING_ICECAST="$ICE:0.2.0" MOCK_RUNNING_CONTENT=inhalt-a run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(pinned 'up -d')" = "$ICE@sha256:$D2" ]
report $? "gleicher inhalt, aber der container lief mit einem tag: das neue abbild mit digest gilt" "$(grep 'up -d' "$WORK/calls.log.pins")"
fresh; out="$(MOCK_ICECAST_DIGEST=$D2 MOCK_ICECAST_CONTENT=inhalt-a MOCK_RUNNING_ICECAST="ghcr.io/mirror/radio-platform-icecast@sha256:$D1" MOCK_RUNNING_CONTENT=inhalt-a run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(pinned 'up -d')" = "$ICE@sha256:$D2" ]
report $? "gleicher inhalt aus einer anderen ablage: das abbild der eingestellten ablage gilt" "$(grep 'up -d' "$WORK/calls.log.pins")"
grep -qF "CONTENT_LABEL=radio-platform.content-id" "$SCRIPT" \
  && grep -qF "radio-platform.content-id={0}" "$HERE/../../../.github/workflows/images.yml"
report $? "deploy.sh und images.yml nennen dasselbe label für die kennung des inhalts"
# Ein selbst gebautes Abbild hat keinen Digest: Es gilt das Tag der Version, wie bisher.
fresh; out="$(run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(pinned 'up -d')" = tag ] && ! grep -q "Abbild von Icecast" <<< "$out"
report $? "ohne digest gilt das tag der version" "$out"
# Rückweg: DEPLOY_KEEP_ICECAST=0 nennt immer das Tag und fragt den Digest gar nicht erst ab.
fresh; out="$(DEPLOY_KEEP_ICECAST=0 MOCK_ICECAST_DIGEST=$D1 MOCK_RUNNING_ICECAST="$ICE@sha256:$D1" run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(pinned 'up -d')" = tag ] && ! grep -q 'image inspect.*radio-platform-icecast' "$WORK/calls.log" && ! grep -q "Abbild von Icecast" <<< "$out"
report $? "DEPLOY_KEEP_ICECAST=0 startet icecast mit dem tag der version" "$out"
out="$(DEPLOY_KEEP_ICECAST=ja run status 2>&1)"; rc=$?
[ $rc -ne 0 ] && grep -q "DEPLOY_KEEP_ICECAST muss 0 (Icecast startet bei jedem Ausrollen neu) oder 1 .* sein, ist aber „ja“" <<< "$out"
report $? "DEPLOY_KEEP_ICECAST=ja wird mit meldung abgelehnt" "$out"
# Auch der Rückweg nennt den Digest: Die vorige Version startet Icecast sonst wegen der anderen Angabe neu.
fresh; out="$(MOCK_UNHEALTHY=0.3.0 MOCK_ICECAST_DIGEST=$D1 run deploy 0.3.0 2>&1)"; rc=$?
[ $rc -ne 0 ] && grep 'up -d' "$WORK/calls.log.pins" | tail -n 1 | grep -q "^$ICE@sha256:$D1 v=0.2.0 "
report $? "automatischer rückweg startet die vorige version mit digest" "$(grep 'up -d' "$WORK/calls.log.pins")"
fresh; out="$(MOCK_ICECAST_DIGEST=$D1 run rollback 2>&1)"; rc=$?
[ $rc -eq 0 ] && grep 'up -d' "$WORK/calls.log.pins" | tail -n 1 | grep -q "^$ICE@sha256:$D1 v=0.1.0 "
report $? "rollback von hand startet mit digest" "$(grep 'up -d' "$WORK/calls.log.pins"; echo "$out")"
fresh; dump="$(ls -1 "$WORK/state/backup/"radio-*.dump | head -n 1)"
out="$(MOCK_ICECAST_DIGEST=$D1 run restore "$dump" --yes 2>&1)"; rc=$?
[ $rc -eq 0 ] && grep 'up -d' "$WORK/calls.log.pins" | tail -n 1 | grep -q "^$ICE@sha256:$D1 v=0.2.0 "
report $? "restore startet die dienste mit digest" "$(grep 'up -d' "$WORK/calls.log.pins"; echo "$out")"
# Aufräumen: Die alten Tags von Icecast fallen weiter weg, obwohl Compose das Abbild mit Digest kennt.
fresh
MOCK_WITH_ICECAST=1 MOCK_ICECAST_DIGEST=$D1 MOCK_IMAGE_TAGS="0.1.0 0.2.0 0.2.1 0.3.0 latest" run deploy 0.3.0 >/dev/null 2>&1
removed="$(grep -oE '^v= image rm [^ ]+' "$WORK/calls.log" | sed 's/^v= image rm //' | grep icecast | sort | tr '\n' ',')"
[ "$removed" = "$ICE:0.1.0,$ICE:0.2.1," ]
report $? "aufräumen entfernt alte tags von icecast" "$removed"
rm -rf "$WORK/state" && mv "$WORK/state.saved" "$WORK/state"
grep -qF 'image: ${RADIO_ICECAST_IMAGE:-${IMAGE_REGISTRY:-ghcr.io/cyber-resh}/radio-platform-icecast:${RADIO_VERSION}}' "$(dirname "$0")/../compose.yaml"
report $? "compose.yaml nimmt das icecast-abbild von deploy.sh, sonst das tag der version" "$(grep -n 'radio-platform-icecast' "$(dirname "$0")/../compose.yaml")"

# Rollback von Hand: vorige Version starten, Stände tauschen.
: > "$WORK/calls.log"
out="$(run rollback 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(cat "$WORK/state/current-version")" = 0.1.0 ] && [ "$(cat "$WORK/state/previous-version")" = 0.2.0 ] \
  && ! grep -qE 'pg_restore --no-owner|migrate' "$WORK/calls.log"
report $? "rollback startet 0.1.0 und lässt die datenbank" "$out"

# restore ohne --yes ändert nichts.
file="$(ls -1 "$WORK/state/backup/"radio-*.dump | head -n 1)"
: > "$WORK/calls.log"
out="$(run restore "$file" 2>&1)"; rc=$?
[ $rc -eq 2 ] && [ ! -s "$WORK/calls.log" ]
report $? "restore ohne --yes fragt nur nach" "$out"
: > "$WORK/calls.log"
out="$(run restore "$file" --yes 2>&1)"; rc=$?
restore_order() { grep -oE 'pg_dump|pg_restore --list|stop control|pg_restore --no-owner|run --rm migrate|up -d' "$WORK/calls.log" | uniq | tr '\n' ','; }
order="$(restore_order)"
[ $rc -eq 0 ] && [ "$order" = "pg_restore --list,pg_dump,pg_restore --list,stop control,pg_restore --no-owner,run --rm migrate,up -d," ]
report $? "restore prüft die datei, sichert, hält an, ersetzt, migriert, startet" "$order $out"
# Scheitert ein Schritt, laufen die Dienste danach mit dem Stand davor.
: > "$WORK/calls.log"
out="$(MOCK_FAIL='pg_restore --list' run restore "$file" --yes 2>&1)"; rc=$?
[ $rc -ne 0 ] && [ "$(restore_order)" = "pg_restore --list," ] && grep -q "ist leer oder unlesbar. Nichts wurde geändert" <<< "$out"
report $? "restore mit unlesbarer datei hält nichts an" "$(restore_order) $out"
: > "$WORK/calls.log"
out="$(MOCK_FAIL='pg_restore --no-owner' run restore "$file" --yes 2>&1)"; rc=$?
[ $rc -ne 0 ] && [[ "$(restore_order)" == *"stop control,pg_restore --no-owner,up -d," ]] && grep -q "blieb unverändert. Die Dienste laufen wieder" <<< "$out"
report $? "scheitert das ersetzen, starten die dienste wieder" "$(restore_order) $out"
: > "$WORK/calls.log"
out="$(MOCK_FAIL='run --rm migrate' run restore "$file" --yes 2>&1)"; rc=$?
[ $rc -ne 0 ] && [[ "$(restore_order)" == *"pg_restore --no-owner,run --rm migrate,pg_restore --no-owner,up -d," ]] && grep -q "Der Stand davor gilt wieder. Die Dienste laufen wieder" <<< "$out"
report $? "scheitert die migration, kommt der stand davor zurück" "$(restore_order) $out"
: > "$WORK/calls.log"
out="$(MOCK_FAIL=' stop control' run restore "$file" --yes 2>&1)"; rc=$?
[ $rc -ne 0 ] && [[ "$(restore_order)" == *"stop control,up -d," ]] && grep -q "ließen sich nicht anhalten. Nichts wurde geändert" <<< "$out"
report $? "lassen sich die dienste nicht anhalten, bleibt die datenbank unberührt" "$(restore_order) $out"

# Falsche Eingaben mit verständlicher Meldung.
out="$(run deploy latest 2>&1)"; grep -q "MAJOR.MINOR.PATCH" <<< "$out"
report $? "version ohne nummer wird erklärt" "$out"
sed -i 's/^LEGACY_LISTENER_PORTS=.*/LEGACY_LISTENER_PORTS=8150/' "$WORK/.env"
out="$(run render 2>&1)"; grep -q "Bereich der Sendeprogramme" <<< "$out"
report $? "altport im encoder-bereich wird abgelehnt" "$out"
sed -i 's/^LEGACY_LISTENER_PORTS=.*/LEGACY_LISTENER_PORTS=443/' "$WORK/.env"
out="$(run render 2>&1)"; grep -q "schon belegt" <<< "$out"
report $? "altport 443 wird abgelehnt" "$out"
sed -i 's/^LEGACY_LISTENER_PORTS=.*/LEGACY_LISTENER_PORTS=/' "$WORK/.env"
run render > /dev/null 2>&1 && ! grep -q '"80[04]0:' "$WORK/ports.yaml" && grep -q '"8010:8010"' "$WORK/ports.yaml"
report $? "ohne altports gibt traefik nur die zuspielung ohne tls frei" "$(cat "$WORK/ports.yaml")"
echo 'ENCODER_SOURCE=https://git.example/radio.git#main' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "ENCODER_SOURCE muss die Adresse eines Git-Repositorys sein" <<< "$out"
report $? "encoder-quelle mit # wird abgelehnt" "$out"
echo 'ENCODER_SOURCE=/srv/quelltext' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "ENCODER_SOURCE muss" <<< "$out"
report $? "encoder-quelle ohne git-adresse wird abgelehnt" "$out"
echo 'ENCODER_SOURCE=ssh://git.example/radio.git' >> "$WORK/.env"
run render > /dev/null 2>&1
report $? "eigene encoder-quelle per ssh wird angenommen"

# Worker-Betrieb von control (Issue 136): Vorgabe und andere Werte gelten, Werte außerhalb der Grenzen werden erklärt.
printf '%s\n' CONTROL_WORKERS=12 CONTROL_WORKER_MAX_REQUESTS=2000 DATABASE_IDLE_CHECK_SECONDS=30 >> "$WORK/.env"
run render > /dev/null 2>&1
report $? "eigene werte für worker, neustart und verbindungsprüfung werden angenommen"
printf '%s\n' CONTROL_WORKERS=0 CONTROL_WORKER_MAX_REQUESTS=0 DATABASE_IDLE_CHECK_SECONDS=0 >> "$WORK/.env"
run render > /dev/null 2>&1
report $? "0 schaltet worker-betrieb, neustart und verbindungsprüfung ab"
echo 'CONTROL_WORKERS=65' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "CONTROL_WORKERS muss eine ganze Zahl von 0 bis 64 sein" <<< "$out"
report $? "zu viele worker werden erklärt" "$out"
echo 'CONTROL_WORKERS=4' >> "$WORK/.env"
echo 'CONTROL_WORKER_MAX_REQUESTS=oft' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "CONTROL_WORKER_MAX_REQUESTS muss eine ganze Zahl von 0 bis 1000000 sein" <<< "$out"
report $? "neustart ohne zahl wird erklärt" "$out"
echo 'CONTROL_WORKER_MAX_REQUESTS=500' >> "$WORK/.env"
echo 'DATABASE_IDLE_CHECK_SECONDS=3601' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "DATABASE_IDLE_CHECK_SECONDS muss eine ganze Zahl von 0 bis 3600 sein" <<< "$out"
report $? "zu lange ruhezeit wird erklärt" "$out"
echo 'DATABASE_IDLE_CHECK_SECONDS=2' >> "$WORK/.env"
# Verbindung der Sitzungen (Issue 141): dauerhaft als Vorgabe, 0 als Rückweg, alles andere wird erklärt.
echo 'SESSION_DB_PERSISTENT=0' >> "$WORK/.env"
run render > /dev/null 2>&1
report $? "SESSION_DB_PERSISTENT=0 wird angenommen (neue verbindung je anfrage)"
echo 'SESSION_DB_PERSISTENT=ja' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "SESSION_DB_PERSISTENT muss 1 (Verbindung der Sitzungen bleibt bestehen) oder 0 (neue Verbindung je Anfrage) sein, ist aber „ja“" <<< "$out"
report $? "SESSION_DB_PERSISTENT=ja wird erklärt" "$out"
echo 'SESSION_DB_PERSISTENT=1' >> "$WORK/.env"
echo 'DATABASE_JIT=an' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "DATABASE_JIT muss eine ganze Zahl von 0 bis 1 sein" <<< "$out"
report $? "DATABASE_JIT=an wird erklärt" "$out"
echo 'DATABASE_JIT=0' >> "$WORK/.env"
grep -qF 'PGOPTIONS: -c jit=${DATABASE_JIT:-0}' "$(dirname "$SCRIPT")/compose.yaml" && grep -qx 'DATABASE_JIT=0' "$(dirname "$SCRIPT")/.env.example"
report $? "compose.yaml gibt DATABASE_JIT an die verbindung zur datenbank weiter"
echo 'AGENT_ROLLBACK_ATTEMPTS=21' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "AGENT_ROLLBACK_ATTEMPTS muss eine ganze Zahl von 0 bis 20 sein" <<< "$out"
report $? "AGENT_ROLLBACK_ATTEMPTS=21 wird erklärt" "$out"
echo 'AGENT_ROLLBACK_ATTEMPTS=3' >> "$WORK/.env"
for value in 15 8193 viel; do
  echo "HLS_VOLUME_MB=$value" >> "$WORK/.env"
  out="$(run render 2>&1)"; grep -q "HLS_VOLUME_MB muss eine ganze Zahl von 16 bis 8192 sein" <<< "$out"
  report $? "HLS_VOLUME_MB=$value wird erklärt" "$out"
done
echo 'HLS_VOLUME_MB=64' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?; [ $rc -eq 0 ]
report $? "HLS_VOLUME_MB=64 gilt" "$out"
grep -qF 'o: size=${HLS_VOLUME_MB:-256}m,mode=1777' "$(dirname "$SCRIPT")/compose.yaml" && grep -qx 'HLS_VOLUME_MB=256' "$(dirname "$SCRIPT")/.env.example"
report $? "compose.yaml und .env.example nennen HLS_VOLUME_MB mit derselben vorgabe"
# Schlüssel für die Links von HLS: Fehlt er, erzeugt deploy.sh ihn einmal und trägt ihn in .env ein.
hls_key() { grep -E '^HLS_SIGNING_KEY=' "$WORK/.env" | tail -n 1 | cut -d= -f2-; }
cp "$WORK/.env" "$WORK/.env.before-hls"
grep -v '^HLS_SIGNING_KEY=' "$WORK/.env.before-hls" > "$WORK/.env"
# Die Datei endet ohne Zeilenumbruch: Der Schlüssel steht trotzdem in einer eigenen Zeile.
printf 'LAST_SETTING=bleibt' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?
key="$(hls_key)"
[ $rc -eq 0 ] && [[ "$key" =~ ^[0-9a-f]{64}$ ]] && [ "$(grep -c '^HLS_SIGNING_KEY=' "$WORK/.env")" = 1 ]
report $? "ohne HLS_SIGNING_KEY erzeugt deploy.sh einen schlüssel mit 64 zeichen" "rc $rc, ${#key} Zeichen, $out"
grep -qx 'LAST_SETTING=bleibt' "$WORK/.env"
report $? "die letzte zeile der .env bleibt, wie sie war"
grep -q "HLS_SIGNING_KEY fehlte. deploy.sh hat einen Schlüssel erzeugt und in $WORK/.env eingetragen." <<< "$out" && ! grep -qF "$key" <<< "$out"
report $? "die meldung nennt die datei und zeigt den schlüssel nicht" "$out"
out="$(run render 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(hls_key)" = "$key" ] && [ "$(grep -c '^HLS_SIGNING_KEY=' "$WORK/.env")" = 1 ] && ! grep -q "HLS_SIGNING_KEY" <<< "$out"
report $? "ein vorhandener schlüssel bleibt" "$out"
for value in kurz "$(printf 'a%.0s' $(seq 31))" 'mit leerzeichen und mehr als zweiunddreissig zeichen' "$(printf 'ä%.0s' $(seq 40))"; do
  grep -v '^HLS_SIGNING_KEY=' "$WORK/.env.before-hls" > "$WORK/.env"; echo "HLS_SIGNING_KEY=$value" >> "$WORK/.env"
  out="$(run render 2>&1)"; rc=$?
  [ $rc -ne 0 ] && grep -q "HLS_SIGNING_KEY muss mindestens 32 Zeichen aus Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich haben" <<< "$out" && grep -q "openssl rand -hex 32" <<< "$out" && [ "$(hls_key)" = "$value" ]
  report $? "HLS_SIGNING_KEY=${value:0:12}… wird erklärt und bleibt stehen" "$out"
done
# Aus der Umgebung gesetzt: Die Datei bleibt, wie sie ist.
grep -v '^HLS_SIGNING_KEY=' "$WORK/.env.before-hls" > "$WORK/.env"
out="$(HLS_SIGNING_KEY=0123456789abcdef0123456789abcdef run render 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ -z "$(hls_key)" ]
report $? "ein schlüssel aus der umgebung gilt, .env bleibt unverändert" "$out"
# Lässt sich die Datei nicht beschreiben, nennt die Meldung den Weg von Hand.
chmod a-w "$WORK/.env"
if [ -w "$WORK/.env" ]; then
  echo "OK (übersprungen) schreibschutz der .env wirkt hier nicht"
else
  out="$(run render 2>&1)"; rc=$?
  [ $rc -ne 0 ] && grep -q "HLS_SIGNING_KEY fehlt, und $WORK/.env lässt sich nicht beschreiben. Erzeuge den Schlüssel mit „openssl rand -hex 32“ und trage ihn dort ein." <<< "$out"
  report $? "ohne schreibrecht erklärt deploy.sh den weg von hand" "$out"
fi
chmod u+w "$WORK/.env"
cp "$WORK/.env.before-hls" "$WORK/.env"
grep -qF 'HLS_SIGNING_KEY: ${HLS_SIGNING_KEY:-}' "$(dirname "$SCRIPT")/compose.yaml" && grep -qx 'HLS_SIGNING_KEY=' "$(dirname "$SCRIPT")/.env.example"
report $? "compose.yaml gibt HLS_SIGNING_KEY an den verteiler, .env.example nennt ihn leer"
for name in CONTROL_WORKERS CONTROL_WORKER_MAX_REQUESTS DATABASE_IDLE_CHECK_SECONDS SESSION_DB_PERSISTENT; do
  grep -qF "$name: \${$name:-" "$(dirname "$SCRIPT")/compose.yaml"
  report $? "compose.yaml gibt $name an control weiter"
done
# Icecast (Issue 161): Jede Einstellung, die der Startbefehl des Abbilds liest, kommt über compose.yaml im Container an
# und steht in .env.example. ICECAST_TEMPLATE ist der Pfad der Vorlage im Abbild; den Rechnernamen setzt ORIGIN_HOST.
ICECAST_ENTRYPOINT="$(dirname "$SCRIPT")/../../icecast/entrypoint.sh"
icecast_settings="$({ grep -oE '^number ICECAST_[A-Z_]+' "$ICECAST_ENTRYPOINT" | cut -d' ' -f2; grep -oE '\$\{ICECAST_[A-Z_]+:-' "$ICECAST_ENTRYPOINT" | tr -d '${:-'; } | sort -u | grep -vx ICECAST_TEMPLATE)"
[ "$(printf '%s\n' "$icecast_settings" | grep -c .)" -ge 14 ]
report $? "der startbefehl von icecast nennt seine einstellungen (mindestens 14 gefunden)" "$icecast_settings"
for name in $icecast_settings STANDBY_SCAN_INTERVAL STANDBY_HOLD_CHECK_INTERVAL; do
  grep -qE "^      $name:" "$(dirname "$SCRIPT")/compose.yaml"
  report $? "compose.yaml gibt $name an icecast weiter"
  env_name="$name"; [ "$name" = ICECAST_HOSTNAME ] && env_name=ORIGIN_HOST
  grep -qE "^(# )?$env_name=" "$(dirname "$SCRIPT")/.env.example"
  report $? ".env.example beschreibt $env_name"
done

# Kurzzeitspeicher des Verteilers für Titel und Pegel (Issue 137): compose.yaml reicht jede Einstellung weiter.
for name in EDGE_CACHE_PATHS EDGE_CACHE_QUERY_PARAMS EDGE_CACHE_QUERY_VALUE_MAX EDGE_CACHE_MAX_ENTRIES EDGE_CACHE_MAX_TTL \
  EDGE_CACHE_MAX_STALE EDGE_CACHE_ERROR_TTL EDGE_CACHE_MAX_BODY_BYTES BALANCER_CONTROL_TIMEOUT; do
  grep -qF "$name: \${$name:-" "$(dirname "$SCRIPT")/compose.yaml"
  report $? "compose.yaml gibt $name an den verteiler weiter"
  grep -q "^$name=" "$(dirname "$SCRIPT")/.env.example"
  report $? ".env.example beschreibt $name"
done

# Einstellungen der Statistik: andere Werte als die Vorgabe werden angenommen, Werte außerhalb der Grenzen erklärt.
printf '%s\n' LOG_ROTATE_INTERVAL=600 LOG_RETENTION_DAYS=3 VECTOR_BUFFER_MAX_BYTES=536870912 VECTOR_BATCH_MAX_EVENTS=200 VECTOR_MAX_FIELD_LENGTH=500 >> "$WORK/.env"
run render > /dev/null 2>&1
report $? "eigene werte für rotation, aufbewahrung und vector werden angenommen"
echo 'LOG_RETENTION_DAYS=0' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "LOG_RETENTION_DAYS muss eine ganze Zahl von 1 bis 90 sein" <<< "$out"
report $? "aufbewahrung 0 wird erklärt" "$out"
echo 'LOG_RETENTION_DAYS=7' >> "$WORK/.env"
echo 'VECTOR_BATCH_MAX_EVENTS=6000' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "VECTOR_BATCH_MAX_EVENTS muss eine ganze Zahl von 1 bis 5000 sein" <<< "$out"
report $? "zu große lieferung wird erklärt" "$out"
echo 'VECTOR_BATCH_MAX_EVENTS=1000' >> "$WORK/.env"
echo 'VECTOR_MAX_FIELD_LENGTH=100' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "VECTOR_MAX_FIELD_LENGTH muss eine ganze Zahl von 200 bis 4000 sein" <<< "$out"
report $? "zu kurze angaben werden erklärt" "$out"
echo 'VECTOR_MAX_FIELD_LENGTH=1000' >> "$WORK/.env"
echo 'INGEST_TOKEN=kurz' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "INGEST_TOKEN fehlt oder ist kürzer als 32 Zeichen" <<< "$out"
report $? "zu kurzes ingest-token wird erklärt" "$out"

echo "INGEST_TOKEN=0123456789abcdef0123456789abcdef" >> "$WORK/.env"

# Zuspielung: Ports der Sendeprogramme nur mit ENCODER_PORTS_PUBLIC=1 offen, Konflikte werden erklärt.
echo 'ENCODER_PORTS_PUBLIC=1' >> "$WORK/.env"
run render > /dev/null 2>&1
sed -n '/^  encoder:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q '"8100-8299:8100-8299"'
report $? "encoder-ports mit ENCODER_PORTS_PUBLIC=1 offen" "$(cat "$WORK/ports.yaml")"
echo 'ENCODER_PORTS_PUBLIC=ja' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "ENCODER_PORTS_PUBLIC muss 0" <<< "$out"
report $? "ungültiger schalter für encoder-ports wird erklärt" "$out"
echo 'ENCODER_PORTS_PUBLIC=0' >> "$WORK/.env"
# Zone für Zertifikate eigener Domains über DNS-Alias.
echo 'ACME_ALIAS_DOMAIN=acme.radio.test' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?
report $rc "ACME_ALIAS_DOMAIN unter PLATFORM_DOMAIN wird angenommen" "$out"
echo 'ACME_ALIAS_DOMAIN=foo' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "ACME_ALIAS_DOMAIN „foo“ ist kein gültiger Domainname" <<< "$out"
report $? "ungültige alias-zone wird erklärt" "$out"
echo 'ACME_ALIAS_DOMAIN=acme.example.net' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "liegt nicht unter PLATFORM_DOMAIN (radio.test)" <<< "$out"
report $? "fremde alias-zone braucht die ausdrückliche freigabe" "$out"
echo 'ACME_ALIAS_DOMAIN_EXTERNAL=1' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?
report $rc "fremde alias-zone mit ACME_ALIAS_DOMAIN_EXTERNAL=1" "$out"
echo 'ACME_ALIAS_DOMAIN=' >> "$WORK/.env"
echo 'ACME_ALIAS_DOMAIN_EXTERNAL=0' >> "$WORK/.env"
# 8300 ist der Shoutcast-Port des letzten Senders (8299 + 1) und deshalb belegt.
sed -i 's/^LEGACY_LISTENER_PORTS=.*/LEGACY_LISTENER_PORTS=8040/' "$WORK/.env"
for bad in 443 8150 8300 8040 abc; do
  echo "INGEST_LEGACY_PORT=$bad" >> "$WORK/.env"
  out="$(run render 2>&1)"; rc=$?
  [ "$rc" -ne 0 ] && grep -q "INGEST_LEGACY_PORT" <<< "$out"
  report $? "INGEST_LEGACY_PORT $bad wird abgelehnt" "$out"
done
sed -i 's/^LEGACY_LISTENER_PORTS=.*/LEGACY_LISTENER_PORTS=/' "$WORK/.env"
echo 'INGEST_LEGACY_PORT=0' >> "$WORK/.env"
run render > /dev/null 2>&1
! grep -q '"8010:8010"' "$WORK/ports.yaml"
report $? "INGEST_LEGACY_PORT=0 schaltet die zuspielung ohne tls ab" "$(cat "$WORK/ports.yaml")"

# Geteilter Server: ein anderer Proxy hält 80 und 443, Traefik hängt im fremden Netz und gibt nur Altports frei.
printf '%s\n' FRONT_PROXY_NETWORK=root_netbird FRONT_PROXY_TRUSTED_IPS=172.30.0.10/32 LEGACY_LISTENER_PORTS= >> "$WORK/.env"
run render > /dev/null 2>&1
report $? "vorgelagerter proxy wird angenommen" "$(cat "$WORK/ports.yaml")"
grep -q 'ports: !override' "$WORK/ports.yaml" && grep -q '^      \[\]$' "$WORK/ports.yaml" \
  && grep -q 'networks: \[default, front\]' "$WORK/ports.yaml" && grep -q '    name: root_netbird' "$WORK/ports.yaml" \
  && grep -q 'external: true' "$WORK/ports.yaml"
report $? "traefik ohne eigene ports im netz des proxys" "$(cat "$WORK/ports.yaml")"
echo 'LEGACY_LISTENER_PORTS=8040' >> "$WORK/.env"
run render > /dev/null 2>&1
sed -n '/^  traefik:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q '"8040:8040"' && ! grep -q '^      \[\]$' "$WORK/ports.yaml"
report $? "altports bleiben hinter dem proxy frei" "$(cat "$WORK/ports.yaml")"
echo 'FRONT_PROXY_TRUSTED_IPS=' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "FRONT_PROXY_TRUSTED_IPS fehlt" <<< "$out"
report $? "proxy ohne vertraute adressen wird erklärt" "$out"
printf '%s\n' 'FRONT_PROXY_TRUSTED_IPS=172.30.0.10/32' 'FRONT_PROXY_NETWORK=netz mit leerzeichen' >> "$WORK/.env"
out="$(run render 2>&1)"; grep -q "FRONT_PROXY_NETWORK muss der Name eines Docker-Netzes sein" <<< "$out"
report $? "ungültiger netzname wird erklärt" "$out"
printf '%s\n' FRONT_PROXY_NETWORK= LEGACY_LISTENER_PORTS= >> "$WORK/.env"
run render > /dev/null 2>&1
[ "$(grep -v '^#' "$WORK/ports.yaml")" = "services: {}" ]
report $? "ohne proxy, altports und grenzen bleibt die datei leer" "$(cat "$WORK/ports.yaml")"

# Speichergrenzen je Dienst.
echo 'SERVICE_MEMORY_LIMITS=encoder=2g, postgres=512m' >> "$WORK/.env"
run render > /dev/null 2>&1
sed -n '/^  encoder:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q 'mem_limit: 2g' \
  && sed -n '/^  postgres:/,$p' "$WORK/ports.yaml" | grep -q 'mem_limit: 512m'
report $? "speichergrenzen landen beim dienst" "$(cat "$WORK/ports.yaml")"
printf '%s\n' FRONT_PROXY_NETWORK=root_netbird >> "$WORK/.env"
run render > /dev/null 2>&1
grep -q '^    mem_limit: 512m$' "$WORK/ports.yaml" && grep -q '^networks:$' "$WORK/ports.yaml"
report $? "grenzen und proxy zusammen ergeben gültige abschnitte" "$(cat "$WORK/ports.yaml")"
echo 'FRONT_PROXY_NETWORK=' >> "$WORK/.env"
# Grenzen für traefik und balancer landen in deren Abschnitt, kein Dienst erscheint zweimal.
printf '%s\n' FRONT_PROXY_NETWORK=root_netbird LEGACY_LISTENER_PORTS=8040 'SERVICE_MEMORY_LIMITS=traefik=256m,balancer=128m,encoder=2g' >> "$WORK/.env"
run render > /dev/null 2>&1
report $? "grenzen für traefik und balancer neben proxy und altports" "$(cat "$WORK/ports.yaml")"
[ "$(grep -c '^  traefik:$' "$WORK/ports.yaml")" = 1 ] && [ "$(grep -c '^  balancer:$' "$WORK/ports.yaml")" = 1 ] \
  && sed -n '/^  traefik:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q 'mem_limit: 256m' \
  && sed -n '/^  balancer:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q 'mem_limit: 128m' \
  && sed -n '/^  balancer:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q 'BALANCER_LISTEN'
report $? "jeder dienst steht nur einmal in der datei" "$(cat "$WORK/ports.yaml")"
printf '%s\n' FRONT_PROXY_NETWORK= LEGACY_LISTENER_PORTS= 'SERVICE_MEMORY_LIMITS=encoder=1g,encoder=2g' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?
[ "$rc" -ne 0 ] && grep -q "nennt encoder zweimal" <<< "$out"
report $? "doppelter dienst bricht ab" "$out"
# Jeder Dienst bekommt seine Grenze genau einmal, auch worker und migrate.
echo 'SERVICE_MEMORY_LIMITS=traefik=1g,postgres=1g,control=1g,worker=1g,icecast=1g,encoder=1g,balancer=1g,logrotate=1g,vector=1g,recorder=1g,migrate=1g' >> "$WORK/.env"
run render > /dev/null 2>&1
dupes="$(grep -E '^  [a-z]+:$' "$WORK/ports.yaml" | sort | uniq -d)"
[ -z "$dupes" ] && [ "$(grep -c 'mem_limit: 1g' "$WORK/ports.yaml")" = 11 ]
report $? "alle dienste mit grenze stehen je einmal in der datei" "doppelt: $dupes $(cat "$WORK/ports.yaml")"
# render lässt compose die Dateien prüfen; lehnt compose sie ab, bricht render mit dessen Meldung ab.
echo 'SERVICE_MEMORY_LIMITS=' >> "$WORK/.env"
out="$(MOCK_FAIL='config --quiet' run render 2>&1)"; rc=$?
[ "$rc" -ne 0 ] && grep -q "compose kann die Einstellungen nicht lesen" <<< "$out"
report $? "abgelehnte compose-dateien brechen render ab" "$out"
grep -q 'v=0.0.0 config --quiet' "$WORK/calls.log" || grep -q 'config --quiet' "$WORK/calls.log"
report $? "render ruft die prüfung von compose auf" "$(tail -3 "$WORK/calls.log")"
echo 'SERVICE_MEMORY_LIMITS=datenbank=1g' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?; [ "$rc" -ne 0 ] && grep -q "SERVICE_MEMORY_LIMITS enthält „datenbank=1g“" <<< "$out"
report $? "unbekannter dienst bei speichergrenzen wird erklärt" "$out"
echo 'SERVICE_MEMORY_LIMITS=encoder=viel' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?; [ "$rc" -ne 0 ] && grep -q "Die Grenze für encoder" <<< "$out"
report $? "ungültige speichergrenze wird erklärt" "$out"
echo 'SERVICE_MEMORY_LIMITS=' >> "$WORK/.env"

# Zugangsdaten für Zertifikate (Issue 42): Ohne traefik.env erklärt render, was das bedeutet, und läuft weiter.
out="$(run render 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && ! grep -q 'traefik.env' <<< "$out"
report $? "mit traefik.env bleibt render ohne hinweis" "$out"
mv "$WORK/traefik.env" "$WORK/traefik.env.weg"
out="$(run render 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && grep -q 'Hinweis: .*traefik.env fehlt' <<< "$out" \
  && grep -q 'keine Zertifikate' <<< "$out" && grep -q 'selbst erzeugten Zertifikat' <<< "$out"
report $? "ohne traefik.env und ohne proxy warnt render vor fehlenden zertifikaten" "$out"
printf '%s\n' 'FRONT_PROXY_NETWORK=root_netbird' 'FRONT_PROXY_TRUSTED_IPS=172.30.0.10/32' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && grep -q 'Hinweis: .*traefik.env fehlt' <<< "$out" \
  && grep -q 'vorgelagerte Proxy' <<< "$out" && grep -q 'in.radio.test' <<< "$out"
report $? "ohne traefik.env hinter dem proxy nennt render die folge für die zuspielung mit tls" "$out"
printf '# nur ein Kommentar\n\n' > "$WORK/traefik.env"
out="$(run render 2>&1)"; grep -q 'Hinweis: .*traefik.env fehlt oder enthält keinen Wert' <<< "$out"
report $? "eine traefik.env ohne wert zählt wie eine fehlende" "$out"
mv "$WORK/traefik.env.weg" "$WORK/traefik.env"
echo 'FRONT_PROXY_NETWORK=' >> "$WORK/.env"

# Speicherverwaltung der Sender-Prozesse (Issue 138): Vorgabe und andere Werte gelten, Unsinn wird erklärt.
run render > /dev/null 2>&1
report $? "render läuft mit der vorgabe für ENCODER_OCAMLRUNPARAM"
echo 'ENCODER_OCAMLRUNPARAM=o=120' >> "$WORK/.env"
run render > /dev/null 2>&1
report $? "ein anderer wert für ENCODER_OCAMLRUNPARAM wird angenommen"
for value in 'o=5' 'o=999' 'v=0x400' 'viel'; do
  echo "ENCODER_OCAMLRUNPARAM=$value" >> "$WORK/.env"
  out="$(run render 2>&1)"; rc=$?; [ "$rc" -ne 0 ] && grep -q "ENCODER_OCAMLRUNPARAM muss die Form o=<Zahl von 10 bis 200> haben" <<< "$out" && grep -qF "„$value“" <<< "$out"
  report $? "ENCODER_OCAMLRUNPARAM=$value wird erklärt" "$out"
done
echo 'ENCODER_OCAMLRUNPARAM=o=60' >> "$WORK/.env"
grep -qF 'OCAMLRUNPARAM: ${ENCODER_OCAMLRUNPARAM:-o=60}' "$(dirname "$SCRIPT")/compose.yaml"
report $? "compose.yaml gibt die einstellung an den encoder weiter"

# CPU-Gewichte je Dienst (Issue 97): Ohne Angabe bekommen Encoder und Icecast bei Engpass den Vorrang.
sed -i '/^SERVICE_CPU_WEIGHTS=/d' "$WORK/.env"
run render > /dev/null 2>&1
sed -n '/^  encoder:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q 'cpu_shares: 4096' \
  && sed -n '/^  icecast:/,$p' "$WORK/ports.yaml" | grep -q 'cpu_shares: 4096' \
  && sed -n '/^  traefik:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q 'cpu_shares: 2048' \
  && sed -n '/^  balancer:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q 'cpu_shares: 2048' \
  && ! grep -q '^  postgres:$\|^  worker:$\|^  vector:$' "$WORK/ports.yaml"
report $? "ohne angabe bekommen encoder und icecast das höchste cpu-gewicht" "$(cat "$WORK/ports.yaml")"
printf '%s\n' 'SERVICE_CPU_WEIGHTS=encoder=8192, worker=256' 'SERVICE_MEMORY_LIMITS=encoder=2g' >> "$WORK/.env"
run render > /dev/null 2>&1
[ "$(grep -c '^  encoder:$' "$WORK/ports.yaml")" = 1 ] \
  && sed -n '/^  encoder:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q 'cpu_shares: 8192' \
  && sed -n '/^  encoder:/,/^  [a-z]/p' "$WORK/ports.yaml" | grep -q 'mem_limit: 2g' \
  && sed -n '/^  worker:/,$p' "$WORK/ports.yaml" | grep -q 'cpu_shares: 256' \
  && ! grep -q 'cpu_shares: 4096\|cpu_shares: 2048' "$WORK/ports.yaml"
report $? "eigene cpu-gewichte ersetzen die vorgabe und stehen neben der speichergrenze" "$(cat "$WORK/ports.yaml")"
printf '%s\n' 'SERVICE_MEMORY_LIMITS=' 'SERVICE_CPU_WEIGHTS=off' >> "$WORK/.env"
run render > /dev/null 2>&1
[ "$(grep -v '^#' "$WORK/ports.yaml")" = "services: {}" ]
report $? "off schaltet die cpu-gewichte ab" "$(cat "$WORK/ports.yaml")"
echo 'SERVICE_CPU_WEIGHTS=datenbank=10' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?; [ "$rc" -ne 0 ] && grep -q "SERVICE_CPU_WEIGHTS enthält „datenbank=10“" <<< "$out"
report $? "unbekannter dienst bei cpu-gewichten wird erklärt" "$out"
for value in 1 300000 viel; do
  echo "SERVICE_CPU_WEIGHTS=encoder=$value" >> "$WORK/.env"
  out="$(run render 2>&1)"; rc=$?; [ "$rc" -ne 0 ] && grep -q "Das Gewicht für encoder in SERVICE_CPU_WEIGHTS ist „$value“" <<< "$out"
  report $? "cpu-gewicht $value wird mit den grenzen erklärt" "$out"
done
echo 'SERVICE_CPU_WEIGHTS=encoder=10,encoder=20' >> "$WORK/.env"
out="$(run render 2>&1)"; rc=$?; [ "$rc" -ne 0 ] && grep -q "SERVICE_CPU_WEIGHTS nennt encoder zweimal" <<< "$out"
report $? "doppelter dienst bei cpu-gewichten bricht ab" "$out"
echo 'SERVICE_CPU_WEIGHTS=off' >> "$WORK/.env"

# Tägliche Sicherung auf einem anderen Server: Ohne Ziel gehört der Dienst nicht dazu. Mit Ziel prüft render die Werte,
# bevor sich etwas ändert. Den Betrieb mit echtem Compose prüft remote-backup.test.sh.
cp "$WORK/.env" "$WORK/.env.saved"
: > "$WORK/calls.log"; run deploy 0.4.0 > /dev/null 2>&1
! grep -q 'compose.backup.yaml' "$WORK/calls.log"
report $? "ohne ziel bleibt compose.backup.yaml außen vor" "$(grep -m 2 'compose.backup' "$WORK/calls.log")"
remote_env() { cp "$WORK/.env.saved" "$WORK/.env"; printf '%s\n' BACKUP_REPOSITORY=s3:https://s3.example.org/radio/origin BACKUP_PASSWORD=0123456789abcdef0123 BACKUP_S3_ACCESS_KEY=key BACKUP_S3_SECRET_KEY=secret "$@" >> "$WORK/.env"; }
remote_env; : > "$WORK/calls.log"; run deploy 0.5.0 > "$WORK/out" 2>&1
grep 'up -d' "$WORK/calls.log" | grep -q 'compose.backup.yaml' && grep ' pull' "$WORK/calls.log" | grep -q 'compose.backup.yaml'
report $? "mit ziel holt und startet das ausrollen auch die sicherung" "$(cat "$WORK/out")"
refused() {
  local expected="$1"; shift
  remote_env "$@"; out="$(run render 2>&1)"; rc=$?
  [ "$rc" -ne 0 ] && grep -qF -- "$expected" <<< "$out"
  report $? "sicherung: $* wird erklärt" "$out"
}
remote_env BACKUP_KEEP_DAILY=30 BACKUP_TIME=23:59 BACKUP_CHECK_INTERVAL_DAYS=0 BACKUP_MEMORY_LIMIT=512m; out="$(run render 2>&1)"
report $? "sicherung: andere werte in den grenzen gelten" "$out"
refused "BACKUP_PASSWORD fehlt oder ist kürzer als 20 Zeichen" BACKUP_PASSWORD=kurz
refused "fehlen BACKUP_S3_ACCESS_KEY oder BACKUP_S3_SECRET_KEY" BACKUP_S3_SECRET_KEY=
refused "BACKUP_REPOSITORY muss mit s3:https:// oder sftp: beginnen" BACKUP_REPOSITORY=/mnt/backup
refused "BACKUP_REPOSITORY muss mit s3:https:// oder sftp: beginnen" BACKUP_REPOSITORY=s3:https://s3.example.org
refused "backup-ssh/id_ed25519. Leg den privaten Schlüssel" BACKUP_REPOSITORY=sftp://radio@backup.example.org:2222/origin
refused "BACKUP_TIME muss eine Uhrzeit wie 03:15 sein, ist aber „3 Uhr“" "BACKUP_TIME=3 Uhr"
refused "BACKUP_KEEP_DAILY muss eine ganze Zahl von 1 bis 3650 sein" BACKUP_KEEP_DAILY=0
refused "BACKUP_CHECK_READ_PERCENT muss eine ganze Zahl von 1 bis 100 sein" BACKUP_CHECK_READ_PERCENT=101
refused "BACKUP_MEMORY_LIMIT muss 0 (keine Grenze)" BACKUP_MEMORY_LIMIT=viel
cp "$WORK/.env.saved" "$WORK/.env"

# Edge-Server: Ohne EDGE_DOMAIN gehören Consul, eas und der Zertifikatsdienst nicht dazu. Mit EDGE_DOMAIN prüft render
# die Werte, bevor sich etwas ändert.
: > "$WORK/calls.log"; run deploy 0.5.1 > /dev/null 2>&1
! grep -q 'compose.edges.yaml' "$WORK/calls.log"
report $? "ohne EDGE_DOMAIN bleibt compose.edges.yaml außen vor" "$(grep -m 2 'compose.edges' "$WORK/calls.log")"
edge_env() { cp "$WORK/.env.saved" "$WORK/.env"; printf '%s\n' EDGE_DOMAIN=edge.radio.example INTERNAL_TOKEN_EAS=0123456789abcdef0123456789abcdef EAS_NSS_TOKEN=fedcba9876543210fedcba98 HCLOUD_TOKEN=test-hcloud CLOUDFLARE_API_TOKEN=test-cf CLOUDFLARE_ZONE_ID=0123456789abcdef0123456789abcdef "$@" >> "$WORK/.env"; }
edge_env; : > "$WORK/calls.log"; run deploy 0.6.0 > "$WORK/out" 2>&1; rc=$?
[ "$rc" -eq 0 ] && grep 'up -d' "$WORK/calls.log" | grep -q 'compose.edges.yaml' && grep ' pull' "$WORK/calls.log" | grep -q 'compose.edges.yaml'
report $? "mit EDGE_DOMAIN holt und startet das ausrollen auch die dienste der edge-server" "$(cat "$WORK/out")"
# Ohne fremde Abbilder (DEPLOY_UPDATE_BASE_IMAGES=0) nennt das Holen die Dienste der Plattform; Consul holt der Start.
edge_env DEPLOY_UPDATE_BASE_IMAGES=0; : > "$WORK/calls.log"; run deploy 0.6.2 > "$WORK/out" 2>&1
pull="$(grep ' pull' "$WORK/calls.log")"
grep -q ' eas edge-certificate' <<< "$pull" && ! grep -q 'consul' <<< "$pull"
report $? "eas und der zertifikatsdienst stehen in der liste der abbilder der plattform" "$pull"
edge_env; : > "$WORK/calls.log"; out="$(MOCK_EAS_STATE='restarting ' run deploy 0.6.1 2>&1)"; rc=$?
[ "$rc" -ne 0 ] && grep -q 'eas' <<< "$out"
report $? "ein eas, der nicht läuft, gilt als fehlgeschlagenes ausrollen" "$out"
edge_refused() {
  local expected="$1"; shift
  edge_env "$@"; out="$(run render 2>&1)"; rc=$?
  [ "$rc" -ne 0 ] && grep -qF -- "$expected" <<< "$out"
  report $? "edge-server: $* wird erklärt" "$out"
}
edge_env EAS_TICK_SECONDS=10 EAS_EDGE_NAME_PREFIX=kante EDGE_CERTIFICATE_INTERVAL_SECONDS=600 EAS_DNS_PROVIDER=mock CLOUDFLARE_ZONE_ID=; out="$(run render 2>&1)"
report $? "edge-server: andere werte in den grenzen gelten" "$out"
edge_refused "EDGE_DOMAIN muss eine Domain sein, etwa edge.radio.example, ist aber „Edge Domain“" "EDGE_DOMAIN=Edge Domain"
edge_refused "INTERNAL_TOKEN_EAS fehlt oder ist kürzer als 16 Zeichen" INTERNAL_TOKEN_EAS=kurz
edge_refused "EAS_NSS_TOKEN fehlt, ist kürzer als 16 Zeichen oder enthält andere Zeichen" 'EAS_NSS_TOKEN=mit$dollar-0123456789'
edge_refused "EAS_NSS_TOKEN fehlt, ist kürzer als 16 Zeichen oder enthält andere Zeichen" EAS_NSS_TOKEN=
edge_refused "HCLOUD_TOKEN fehlt" HCLOUD_TOKEN=
edge_refused "CLOUDFLARE_API_TOKEN oder CLOUDFLARE_ZONE_ID fehlt" CLOUDFLARE_ZONE_ID=
edge_refused "EAS_CLOUD_PROVIDER kennt hetzner und mock (Attrappe für den lokalen Lauf), ist aber „aws“" EAS_CLOUD_PROVIDER=aws
edge_refused "EAS_DNS_PROVIDER kennt cloudflare und mock (Attrappe für den lokalen Lauf), ist aber „route53“" EAS_DNS_PROVIDER=route53
edge_refused "EDGE_CERTIFICATE_INTERVAL_SECONDS muss eine ganze Zahl von 60 bis 86400 sein" EDGE_CERTIFICATE_INTERVAL_SECONDS=5
edge_refused "BALANCER_EDGE_MIN_FREE_PERCENT muss eine ganze Zahl von 0 bis 90 sein" BALANCER_EDGE_MIN_FREE_PERCENT=95
edge_refused "BALANCER_EDGE_POOL_MAX_AGE_SECONDS muss eine ganze Zahl von 5 bis 3600 sein" BALANCER_EDGE_POOL_MAX_AGE_SECONDS=2
edge_refused "EDGE_ENV enthält den Eintrag „klein=1“" EDGE_ENV=klein=1
edge_refused "EDGE_ENV darf EDGE_TOKEN nicht setzen" EDGE_ENV=ICECAST_MAX_CLIENTS=5000,EDGE_TOKEN=abc
cp "$WORK/.env.saved" "$WORK/.env"
# Video: Ohne VIDEO_ENABLED=1 gehört die Annahme (compose.video.yaml) nicht dazu, und es entsteht kein Token.
cp "$WORK/.env.saved" "$WORK/.env"; : > "$WORK/calls.log"; run deploy 0.7.0 > /dev/null 2>&1
! grep -q 'compose.video.yaml' "$WORK/calls.log" && ! grep -q '^INTERNAL_TOKEN_VIDEO=' "$WORK/.env"
report $? "ohne VIDEO_ENABLED bleibt compose.video.yaml außen vor, und es entsteht kein token" "$(grep -m 2 'compose.video' "$WORK/calls.log")"
video_env() { cp "$WORK/.env.saved" "$WORK/.env"; printf '%s\n' "$@" >> "$WORK/.env"; }
video_token() { grep -E '^INTERNAL_TOKEN_VIDEO=' "$WORK/.env" | tail -n 1 | cut -d= -f2-; }
video_env VIDEO_ENABLED=1 INTERNAL_TOKEN_VIDEO=; : > "$WORK/calls.log"; run deploy 0.7.1 > "$WORK/out" 2>&1; rc=$?; token="$(video_token)"
[ "$rc" -eq 0 ] && grep 'up -d' "$WORK/calls.log" | grep -q 'compose.video.yaml' && [[ "$token" =~ ^[0-9a-f]{48}$ ]] && [ "$(grep -c '^INTERNAL_TOKEN_VIDEO=' "$WORK/.env")" = 1 ]
report $? "mit VIDEO_ENABLED=1 startet das ausrollen die annahme und erzeugt ihr token" "rc $rc, ${#token} Zeichen, $(cat "$WORK/out")"
grep -q "INTERNAL_TOKEN_VIDEO fehlte. deploy.sh hat ein Token erzeugt und in $WORK/.env eingetragen." "$WORK/out" && ! grep -qF "$token" "$WORK/out"
report $? "das erzeugte token der annahme wird gemeldet und nicht gezeigt" "$(cat "$WORK/out")"
: > "$WORK/calls.log"; out="$(run deploy 0.7.2 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && [ "$(video_token)" = "$token" ] && [ "$(grep -c '^INTERNAL_TOKEN_VIDEO=' "$WORK/.env")" = 1 ] && ! grep -q "INTERNAL_TOKEN_VIDEO" <<< "$out"
report $? "ein vorhandenes token der annahme bleibt beim nächsten ausrollen stehen" "rc $rc, $out"
out="$(MOCK_VIDEO_STATE=restarting run deploy 0.7.3 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && grep -q "Hinweis: Die Annahme von Video (Dienst „video-ingest“) läuft nicht. Die Streams sind davon nicht betroffen; den Grund zeigt „docker logs radio-platform-video-ingest-1“." <<< "$out"
report $? "eine annahme, die nicht läuft, ist ein hinweis und hält das ausrollen nicht auf" "rc $rc, $out"
video_env VIDEO_ENABLED=1 VIDEO_RTMP_PORT=11935 VIDEO_SRT_PORT=18890 INTERNAL_TOKEN_VIDEO=0123456789abcdef; out="$(run render 2>&1)"
report $? "video: andere ports und ein eigenes token in den grenzen gelten" "$out"
video_refused() {
  local expected="$1"; shift
  video_env "$@"; out="$(run render 2>&1)"; rc=$?
  [ "$rc" -ne 0 ] && grep -qF -- "$expected" <<< "$out"
  report $? "video: $* wird erklärt" "$out"
}
video_refused "VIDEO_ENABLED muss 0 (keine Annahme von Video) oder 1 sein, ist aber „ja“" VIDEO_ENABLED=ja
video_refused "VIDEO_RTMP_PORT muss ein Port von 1 bis 65535 sein, ist aber „70000“" VIDEO_ENABLED=1 VIDEO_RTMP_PORT=70000
video_refused "VIDEO_SRT_PORT muss ein Port von 1 bis 65535 sein, ist aber „srt“" VIDEO_ENABLED=1 VIDEO_SRT_PORT=srt
video_refused "Port 443 aus VIDEO_RTMP_PORT ist schon belegt (Traefik oder Verteiler)" VIDEO_ENABLED=1 VIDEO_RTMP_PORT=443
video_refused "Port 8150 aus VIDEO_RTMP_PORT liegt im Bereich der Sendeprogramme (8100-8299)" VIDEO_ENABLED=1 VIDEO_RTMP_PORT=8150
video_refused "INTERNAL_TOKEN_VIDEO muss mindestens 16 Zeichen aus Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich haben" VIDEO_ENABLED=1 INTERNAL_TOKEN_VIDEO=kurz
video_refused "INTERNAL_TOKEN_VIDEO muss mindestens 16 Zeichen aus Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich haben" VIDEO_ENABLED=1 'INTERNAL_TOKEN_VIDEO=mit@klammeraffe-0123456789'
video_env VIDEO_ENABLED=1 VIDEO_VOLUME_MB=2048 VIDEO_CPU_SHARES=1024 VIDEO_OFFLINE_KEEP_SECONDS=60 VIDEO_CONTROL_TIMEOUT_SECONDS=10 VIDEO_FFMPEG_LOG_LEVEL=info; out="$(run render 2>&1)"
report $? "video: andere werte für speicher, rechenanteil, aufräumfrist und protokoll in den grenzen gelten" "$out"
video_refused "VIDEO_VOLUME_MB muss eine ganze Zahl von 64 bis 65536 sein (MB für Listen und Segmente im Arbeitsspeicher), ist aber „32“" VIDEO_ENABLED=1 VIDEO_VOLUME_MB=32
video_refused "VIDEO_VOLUME_MB muss eine ganze Zahl von 64 bis 65536 sein (MB für Listen und Segmente im Arbeitsspeicher), ist aber „1g“" VIDEO_ENABLED=1 VIDEO_VOLUME_MB=1g
video_refused "VIDEO_CPU_SHARES muss eine ganze Zahl von 2 bis 4096 sein (Gewicht der Rechenzeit, andere Dienste zählen 1024), ist aber „0“" VIDEO_ENABLED=1 VIDEO_CPU_SHARES=0
video_refused "VIDEO_OFFLINE_KEEP_SECONDS muss eine ganze Zahl von 30 bis 86400 sein (Sekunden, nach denen ein Sender ohne Bild seinen Speicher freigibt), ist aber „5“" VIDEO_ENABLED=1 VIDEO_OFFLINE_KEEP_SECONDS=5
video_refused "VIDEO_CONTROL_TIMEOUT_SECONDS muss eine ganze Zahl von 1 bis 60 sein (Sekunden, die die Annahme auf control wartet), ist aber „0“" VIDEO_ENABLED=1 VIDEO_CONTROL_TIMEOUT_SECONDS=0
video_refused "VIDEO_FFMPEG_LOG_LEVEL muss error, warning oder info sein, ist aber „laut“" VIDEO_ENABLED=1 VIDEO_FFMPEG_LOG_LEVEL=laut
# Ausgeschaltet prüft deploy.sh die Werte der Annahme nicht: Ein alter Eintrag hält das Ausrollen nicht auf.
video_env VIDEO_ENABLED=0 VIDEO_RTMP_PORT=70000; out="$(run render 2>&1)"
report $? "video: ausgeschaltet bleiben die werte der annahme ungeprüft" "$out"
cp "$WORK/.env.saved" "$WORK/.env"
# Jede Einstellung aus compose.video.yaml steht in .env.example, und control bekommt Schalter, Token und Ports.
missing=""
for name in $(grep -ohE '\$\{[A-Z0-9_]+' "$HERE/../compose.video.yaml" | sed 's/^..//' | sort -u); do
  grep -qE "^#? ?$name=" "$HERE/../.env.example" || missing="$missing $name"
done
[ -z "$missing" ] && for name in INTERNAL_TOKEN_VIDEO VIDEO_ENABLED VIDEO_RTMP_PORT VIDEO_SRT_PORT; do grep -qE "^  $name: \\\$\{$name:-" "$HERE/../compose.yaml" || missing="$missing compose:$name"; done
[ -z "$missing" ]
report $? "einstellungen der annahme stehen in .env.example und erreichen control" "$missing"
grep -qE '^    image: \$\{VIDEO_INGEST_IMAGE:-bluenviron/mediamtx:[0-9]+\.[0-9]+\.[0-9]+-ffmpeg\}$' "$HERE/../compose.video.yaml" && [ -f "$HERE/../video/mediamtx.yml" ] && grep -qx 'authMethod: http' "$HERE/../video/mediamtx.yml"
report $? "die annahme nutzt ein abbild mit fester version samt ffmpeg und fragt control (authMethod http)"
# Jede Vorgabe der Annahme steht in compose.video.yaml, .env.example und deploy.sh mit demselben Wert.
missing=""
for pair in VIDEO_VOLUME_MB:512 VIDEO_CPU_SHARES:256 VIDEO_OFFLINE_KEEP_SECONDS:300 VIDEO_CONTROL_TIMEOUT_SECONDS:5 VIDEO_FFMPEG_LOG_LEVEL:warning; do
  name="${pair%%:*}"; value="${pair#*:}"
  grep -qF "\${$name:-$value}" "$HERE/../compose.video.yaml" || missing="$missing compose:$name"
  grep -qE "^#? ?$name=$value\$" "$HERE/../.env.example" || missing="$missing env:$name"
  grep -qE "^${name}_DEFAULT=$value\$" "$HERE/../deploy.sh" || missing="$missing deploy:$name"
done
[ -z "$missing" ]
report $? "vorgaben der annahme stimmen in compose.video.yaml, .env.example und deploy.sh überein" "$missing"
# ingest.sh kennt dieselben Vorgaben, falls ein Wert in der Umgebung fehlt.
missing=""
for pair in VIDEO_OFFLINE_KEEP_SECONDS:300 VIDEO_CONTROL_TIMEOUT_SECONDS:5 VIDEO_FFMPEG_LOG_LEVEL:warning; do
  grep -qF "\${${pair%%:*}:-${pair#*:}}" "$HERE/../video/ingest.sh" || missing="$missing ${pair%%:*}"
done
[ -z "$missing" ] && grep -qx '    runOnOnline: sh /opt/video/ingest.sh online' "$HERE/../video/mediamtx.yml" && grep -qx 'rtspAddress: 127.0.0.1:8554' "$HERE/../video/mediamtx.yml"
report $? "ingest.sh kennt die vorgaben, mediamtx.yml ruft es auf, und rtsp hört nur auf der eigenen adresse" "$missing"

# Jede Zahl der Edge-Dienste steht mit derselben Vorgabe in deploy.sh und in compose.edges.yaml.
differences=""
while read -r name default; do
  grep -qE "number_setting $name $default " "$HERE/../deploy.sh" || differences+=" $name"
done < <(sed -nE 's/^ +((EAS|EDGE|BALANCER_EDGE)_[A-Z_]+): \$\{(EAS|EDGE|BALANCER_EDGE)_[A-Z_]+:-([0-9]+)\}$/\1 \4/p' "$HERE/../compose.edges.yaml")
[ -z "$differences" ] && [ "$(grep -cE '^ +(EAS|EDGE|BALANCER_EDGE)_[A-Z_]+: \$\{(EAS|EDGE|BALANCER_EDGE)_[A-Z_]+:-[0-9]+\}$' "$HERE/../compose.edges.yaml")" -ge 16 ]
report $? "zahlen der edge-dienste haben in deploy.sh und compose.edges.yaml dieselbe vorgabe" "$differences"
# Jede Einstellung aus compose.edges.yaml und jede neue für control steht in .env.example (RADIO_VERSION setzt deploy.sh).
missing=""
for name in $(grep -ohE '\$\{[A-Z0-9_]+' "$HERE/../compose.edges.yaml" | sed 's/^..//' | sort -u) EDGE_CONTROL_URL EDGE_ENV EDGE_ICECAST_IMAGE EDGE_NSS_IMAGE; do
  [ "$name" != RADIO_VERSION ] || continue
  grep -qE "^(# )?$name=" "$HERE/../.env.example" || missing+=" $name"
done
[ -z "$missing" ]
report $? ".env.example beschreibt jede einstellung der edge-server" "$missing"
# Jede Einstellung der Sicherung steht mit derselben Vorgabe in deploy.sh, compose.backup.yaml, im Skript des Abbilds
# und in .env.example.
root="$HERE/../../.."; differences=""
while read -r name default; do
  for file in "$root/backup/radio-backup.sh" "$HERE/../deploy.sh"; do grep -qE "(number|number_setting) $name $default " "$file" || differences+=" $name in ${file##*/}"; done
  grep -qxF "$name=$default" "$HERE/../.env.example" || differences+=" $name in .env.example"
done < <(sed -nE 's/^ +(BACKUP_[A-Z_]+): \$\{BACKUP_[A-Z_]+:-([0-9]+)\}$/\1 \2/p' "$HERE/../compose.backup.yaml")
[ -z "$differences" ] && [ "$(grep -cE '^ +BACKUP_[A-Z_]+: \$\{BACKUP_[A-Z_]+:-[0-9]+\}$' "$HERE/../compose.backup.yaml")" -ge 9 ]
report $? "vorgaben der sicherung stimmen an allen stellen überein" "$differences"

# control sieht hinter Traefik die Adresse des Besuchers (Issue 61): sonst zählt die Anmeldesperre alle in einem Topf.
grep -qF 'TRUSTED_PROXIES: ${TRUSTED_PROXIES:-REMOTE_ADDR,${FRONT_PROXY_TRUSTED_IPS:-127.0.0.1/32}}' "$(dirname "$0")/../compose.yaml"
report $? "control vertraut traefik und dem vorgelagerten proxy" "$(grep -n TRUSTED_PROXIES "$(dirname "$0")/../compose.yaml")"

# Startpuffer und Warteschlange von Icecast sind einstellbar; ein zu kleiner Puffer verzögert den Start im Player.
grep -qF 'ICECAST_BURST_SIZE: ${ICECAST_BURST_SIZE:-131072}' "$(dirname "$0")/../compose.yaml" \
  && grep -qF 'ICECAST_QUEUE_SIZE: ${ICECAST_QUEUE_SIZE:-524288}' "$(dirname "$0")/../compose.yaml"
report $? "startpuffer von icecast kommt aus .env" "$(grep -n ICECAST_ "$(dirname "$0")/../compose.yaml")"

if [ "$FAILURES" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; fi
