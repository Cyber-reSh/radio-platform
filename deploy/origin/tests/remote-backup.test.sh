#!/usr/bin/env bash
# Prüft die Sicherung auf einem anderen Server über deploy.sh mit echtem Docker Compose: einrichten, sichern, auflisten,
# zurückholen, Rückweg auf eine Version ohne Sicherung und Abschalten. compose.backup.yaml und deploy.sh sind die echten
# Dateien; statt der Plattform laufen Platzhalter, dazu PostgreSQL und ein S3-Speicher.
# Umgebung: BACKUP_IMAGE (Abbild der Sicherung), S3_IMAGE, POSTGRES_IMAGE, KEEP=1 (nicht aufräumen).
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BACKUP_IMAGE="${BACKUP_IMAGE:-radio-platform-backup:test}"
S3_IMAGE="${S3_IMAGE:-versity/versitygw:v1.12.0@sha256:6c597c8e9f7aa4ea25ebc1c414349949d1b385a08eac84705e1ec2a876bb8158}"
POSTGRES_IMAGE="${POSTGRES_IMAGE:-postgres:17-alpine}"
export COMPOSE_PROJECT_NAME="rp-rb-$$-$RANDOM"
REGISTRY="$COMPOSE_PROJECT_NAME.invalid"
FAILURES=0
report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }

WORK="$(mktemp -d)"
dc() { RADIO_VERSION="${VERSION:-0.2.0}" docker compose --project-directory "$WORK/deploy" --env-file "$WORK/deploy/.env" -f "$WORK/deploy/compose.yaml" "$@"; }
cleanup() {
  if [ "${KEEP:-0}" = 1 ]; then echo "Behalten: Projekt $COMPOSE_PROJECT_NAME, Ordner $WORK"; return; fi
  dc -f "$WORK/deploy/compose.backup.yaml" down -v --remove-orphans -t 1 > /dev/null 2>&1
  docker image rm "$REGISTRY/radio-platform-backup:0.2.0" > /dev/null 2>&1
  rm -rf "$WORK"
}
trap cleanup EXIT

mkdir -p "$WORK/deploy" "$WORK/state"
cp "$HERE/../deploy.sh" "$HERE/../compose.backup.yaml" "$WORK/deploy/"
docker tag "$BACKUP_IMAGE" "$REGISTRY/radio-platform-backup:0.2.0" || { echo "FEHLER Das Abbild $BACKUP_IMAGE fehlt. Bau es mit „docker build -f backup/Dockerfile -t $BACKUP_IMAGE .“"; exit 1; }
cat > "$WORK/deploy/compose.yaml" <<'YAML'
x-stub: &stub
  image: ${POSTGRES_IMAGE}
  entrypoint: [sleep, infinity]
  init: true
services:
  postgres:
    image: ${POSTGRES_IMAGE}
    networks: [db]
    environment: { POSTGRES_USER: "${POSTGRES_USER}", POSTGRES_PASSWORD: "${POSTGRES_PASSWORD}", POSTGRES_DB: "${POSTGRES_DB}" }
    volumes: [pgdata:/var/lib/postgresql/data]
    healthcheck: { test: [CMD, pg_isready, -h, 127.0.0.1, -U, "${POSTGRES_USER}"], interval: 1s, retries: 60 }
  migrate:
    image: ${POSTGRES_IMAGE}
    networks: [db]
    profiles: [migrate]
    entrypoint: [psql, -X, -q, -v, ON_ERROR_STOP=1, "postgresql://${POSTGRES_USER}:${POSTGRES_PASSWORD}@postgres/${POSTGRES_DB}", -c, "CREATE TABLE added_later (id int); INSERT INTO schema_versions VALUES ('2')"]
  s3:
    image: ${S3_IMAGE}
    command: [posix, /data]
    environment: { ROOT_ACCESS_KEY: integration, ROOT_SECRET_KEY: integration-secret }
    volumes: [s3:/data]
  control:
    <<: *stub
    environment: { BACKUP_ENABLED: "${BACKUP_REPOSITORY:+1}" }
    volumes: [fallback:/fallback, backup-state:/backup-state:ro]
  worker: *stub
  traefik: *stub
  icecast: *stub
  encoder: *stub
  balancer: *stub
  logrotate: *stub
  vector: *stub
networks: { db: { internal: true } }
volumes: { pgdata: , fallback: , s3: , backup-state: }
YAML
cat > "$WORK/deploy/.env" <<ENV
PLATFORM_DOMAIN=radio.test
DEPLOY_STATE_DIR=$WORK/state
DEPLOY_HEALTH_TIMEOUT=60
DEPLOY_HEALTH_POLL_SECONDS=1
INGEST_TOKEN=0123456789abcdef0123456789abcdef
INGEST_LEGACY_PORT=0
SERVICE_CPU_WEIGHTS=off
IMAGE_REGISTRY=$REGISTRY
POSTGRES_IMAGE=$POSTGRES_IMAGE
S3_IMAGE=$S3_IMAGE
POSTGRES_USER=radio
POSTGRES_DB=platform
POSTGRES_PASSWORD=radio-test
ENV
echo 'CF_DNS_API_TOKEN=test-token' > "$WORK/deploy/traefik.env"
echo 0.2.0 > "$WORK/state/current-version"; echo 0.1.0 > "$WORK/state/previous-version"
run() { bash "$WORK/deploy/deploy.sh" "$@" 2>&1; }
sql() { dc exec -T postgres psql -XAtq -v ON_ERROR_STOP=1 -U radio platform -c "$1"; }
running() { docker ps --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME" --filter "label=com.docker.compose.service=$1" --format '{{.ID}}'; }

dc up -d --wait > /dev/null 2>&1 || { echo "FEHLER Die Platzhalter starten nicht: $(dc ps -a)"; exit 1; }
dc exec -T s3 mkdir -p /data/radio
sql "CREATE TABLE users (id int PRIMARY KEY, is_operator boolean); INSERT INTO users VALUES (1, true);
     CREATE TABLE schema_versions (version text); INSERT INTO schema_versions VALUES ('1');
     CREATE TABLE stations (id serial PRIMARY KEY, name text); INSERT INTO stations (name) VALUES ('Prüfsender');
     CREATE TABLE sessions (id int, at date, PRIMARY KEY (id, at)) PARTITION BY RANGE (at);
     CREATE TABLE sessions_202612 PARTITION OF sessions FOR VALUES FROM ('2026-12-01') TO ('2027-01-01'); INSERT INTO sessions VALUES (1, '2026-12-24')"
dc exec -T control sh -c 'mkdir -p /fallback/visador && echo Ersatz > "/fallback/visador/Nacht über.mp3"'

run render > /dev/null
out="$(run status)"; rc=$?; [ $rc -eq 0 ] && grep -qF 'Nicht eingerichtet. Fällt dieser Server aus' <<< "$out"
report $? "ohne ziel sagt status, dass die sicherung fehlt" "$out"
out="$(run remote-backup)"; rc=$?; [ $rc -ne 0 ] && grep -qF 'Trag BACKUP_REPOSITORY und BACKUP_PASSWORD in .env ein' <<< "$out"
report $? "ohne ziel nennt remote-backup die einstellungen" "$out"

cat >> "$WORK/deploy/.env" <<'ENV'
BACKUP_REPOSITORY=s3:http://s3:7070/radio/origin
BACKUP_PASSWORD=integration-password-0123456789
BACKUP_S3_ACCESS_KEY=integration
BACKUP_S3_SECRET_KEY=integration-secret
ENV
out="$(run remote-backup)"; rc=$?; [ $rc -eq 0 ] && grep -qE 'Letzte Sicherung [0-9a-f]{8} vom' <<< "$out"
report $? "remote-backup richtet den dienst ein und sichert" "$out"
[ "$(dc exec -T control sh -c 'grep -c last_success_at /backup-state/status.json; printenv BACKUP_ENABLED' | tr '\n' ' ')" = "1 1 " ]
report $? "control sieht den stand der sicherung"
out="$(run remote-list)"; rc=$?; id="$(grep -oE '^[0-9a-f]{8}' <<< "$out" | head -n 1)"; [ $rc -eq 0 ] && [ -n "$id" ]
report $? "remote-list nennt die kennung" "$out"
out="$(run status)"; grep -qF "Letzte Sicherung $id" <<< "$out"
report $? "status nennt die letzte sicherung" "$out"

# Verlust: Sender gelöscht, Ersatzdatei weg, dazu eine Tabelle aus einer neueren Version.
sql "DELETE FROM stations; CREATE TABLE added_later (id int); INSERT INTO schema_versions VALUES ('2')"
dc exec -T control sh -c 'rm -r /fallback/visador'
out="$(run remote-restore "$id")"; rc=$?; [ $rc -eq 2 ] && grep -qF "deploy.sh remote-restore $id --yes" <<< "$out" && [ "$(sql 'SELECT count(*) FROM stations')" = 0 ]
report $? "remote-restore ohne --yes ändert nichts" "$out"
out="$(run remote-restore ../etc --yes)"; rc=$?; [ $rc -ne 0 ] && grep -qF 'deploy.sh remote-list' <<< "$out"
report $? "eine falsche kennung wird erklärt" "$out"
out="$(run remote-restore 00000000 --yes)"; rc=$?; [ $rc -ne 0 ] && grep -qF 'Nichts wurde geändert' <<< "$out" && [ -n "$(running control)" ]
report $? "eine unbekannte kennung ändert nichts" "$out"
out="$(run remote-restore latest --yes)"; rc=$?
report $rc "remote-restore läuft durch" "$out"
[ "$(sql "SELECT (SELECT string_agg(name, ',') FROM stations) || ' ' || (SELECT string_agg(version, ',') FROM schema_versions)")" = "Prüfsender 1,2" ]
report $? "der sender ist zurück und die migration lief auf dem alten schema" "$(sql 'SELECT * FROM stations; SELECT * FROM schema_versions')"
[ "$(sql "INSERT INTO stations (name) VALUES ('neu') RETURNING id")" = 2 ]
report $? "der zähler der tabelle geht weiter"
[ "$(dc exec -T control sh -c 'cat "/fallback/visador/Nacht über.mp3"')" = Ersatz ]
report $? "die ersatzdatei ist zurück"
ls "$WORK/state/backup/"radio-*-0.2.0.dump > /dev/null 2>&1 && ls "$WORK/state/backup/"remote-*.dump > /dev/null 2>&1 && ! ls "$WORK/state/backup/"*.tar > /dev/null 2>&1
report $? "der stand davor und die geholte sicherung liegen auf dem server" "$(ls "$WORK/state/backup")"

# Scheitert das Zurückspielen, bleibt die Datenbank, wie sie war.
source <(sed -n '/^replace_database() {/,/^}/p' "$HERE/../deploy.sh")
compose() { shift; dc "$@"; }
DB_USER=radio; DB_NAME=platform
dump="$(ls "$WORK/state/backup/"remote-*.dump | head -n 1)"; head -c $(($(wc -c < "$dump") - 200)) "$dump" > "$WORK/cut.dump"
replace_database 0.2.0 "$WORK/cut.dump" > /dev/null 2>&1; rc=$?
[ $rc -ne 0 ] && [ "$(sql 'SELECT count(*) FROM stations')" = 2 ]
report $? "eine unvollständige datei lässt die datenbank unverändert" "rc=$rc"

# restore mit einer Sicherung von diesem Server: Tabellen in Teilen nach Monat, dazu eine Tabelle aus einer neueren Version.
content() { sql "SELECT (SELECT string_agg(name, ',' ORDER BY id) FROM stations) || ' ' || (SELECT string_agg(version, ',' ORDER BY version) FROM schema_versions) || ' ' || (SELECT count(*) FROM sessions)"; }
before="$(content)"
control_id="$(running control)"
out="$(run restore "$WORK/cut.dump" --yes)"; rc=$?
[ $rc -ne 0 ] && grep -qF 'ist leer oder unlesbar. Nichts wurde geändert' <<< "$out" && [ "$(content)" = "$before" ] && [ "$(running control)" = "$control_id" ]
report $? "restore mit einem abgeschnittenen inhaltsverzeichnis hält nichts an" "$(content) $out"
# Hier ist nur das Ende der Daten weg; das Verzeichnis der Sicherung liest sich noch.
head -c $(($(wc -c < "$dump") - 10)) "$dump" > "$WORK/cut-data.dump"
out="$(run restore "$WORK/cut-data.dump" --yes)"; rc=$?
[ $rc -ne 0 ] && grep -qF 'blieb unverändert. Die Dienste laufen wieder' <<< "$out" && [ "$(content)" = "$before" ] && [ -n "$(running control)" ]
report $? "restore mit einer unvollständigen datei ändert nichts und startet die dienste wieder" "$(content) $out"
newer="$(ls "$WORK/state/backup/"radio-*-0.2.0.dump | head -n 1)"
out="$(run restore "$newer" --yes)"; rc=$?
[ $rc -ne 0 ] && grep -qF 'Der Stand davor gilt wieder. Die Dienste laufen wieder' <<< "$out" && [ "$(content)" = "$before" ] && [ -n "$(running control)" ]
report $? "scheitert die migration, holt restore den stand davor zurück" "$(content) $out"
out="$(run restore "$dump" --yes)"; rc=$?
report $rc "restore läuft durch" "$out"
[ "$(content)" = "Prüfsender 1,2 1" ] && [ -n "$(running control)" ]
report $? "die sicherung ist zurück, die migration lief, die dienste laufen" "$(content)"

# Rückweg auf 0.1.0: Für diese Version gibt es kein Abbild der Sicherung.
out="$(run rollback)"; rc=$?; [ $rc -eq 0 ] && grep -qF 'Version 0.1.0 startet ohne die tägliche Sicherung' <<< "$out" && [ -z "$(running backup)" ] && [ -n "$(running control)" ]
report $? "der rückweg auf eine version ohne sicherung gelingt" "$out"
out="$(run remote-backup)"; rc=$?; [ $rc -ne 0 ] && grep -qF 'Version 0.1.0 hat keine Sicherung auf einem anderen Server' <<< "$out"
report $? "dort nennt remote-backup den grund" "$out"
out="$(run rollback)"; rc=$?; [ $rc -eq 0 ] && [ -n "$(running backup)" ]
report $? "zurück auf 0.2.0 läuft die sicherung wieder" "$out"

# Abschalten: Der Dienst verschwindet, sein Volume bleibt.
sed -i 's/^BACKUP_REPOSITORY=.*/BACKUP_REPOSITORY=/' "$WORK/deploy/.env"; echo 0.2.0 > "$WORK/state/previous-version"
out="$(run rollback)"; rc=$?; [ $rc -eq 0 ] && [ -z "$(running backup)" ] && docker volume inspect "${COMPOSE_PROJECT_NAME}_backup-data" > /dev/null 2>&1
report $? "ohne ziel verschwindet der dienst, sein volume bleibt" "$out"

[ "$FAILURES" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; }
