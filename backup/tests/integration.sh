#!/usr/bin/env bash
# Prüft die tägliche Sicherung im Lauf: PostgreSQL 17, ein S3-Speicher (versitygw) und ein SFTP-Server, dazu das Abbild
# „backup“ mit denselben Rechten wie in deploy/origin/compose.backup.yaml. Jede Sicherung wird auch zurückgeholt.
# Ausgabe: eine Zeile „OK …“ oder „FEHLER …“ je Prüfung. Exit 0 nur, wenn alle bestehen.
#
# Umgebung: BACKUP_IMAGE (Abbild), BUILD=0 (nicht bauen), KEEP=1 (nicht aufräumen), S3_IMAGE und POSTGRES_IMAGE.
# Alles, was der Lauf anlegt, trägt das Label rp-bt=<Lauf> und wird am Ende entfernt.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BACKUP_IMAGE="${BACKUP_IMAGE:-radio-platform-backup:test}"
S3_IMAGE="${S3_IMAGE:-versity/versitygw:v1.12.0@sha256:6c597c8e9f7aa4ea25ebc1c414349949d1b385a08eac84705e1ec2a876bb8158}"
POSTGRES_IMAGE="${POSTGRES_IMAGE:-postgres:17-alpine}"
RUN="rp-bt-$(date +%s)-$$-$RANDOM"
PASSWORD=integration-password-0123456789
FAILURES=0

cleanup() {
  if [ "${KEEP:-0}" = 1 ]; then echo "Behalten: Netz und Container mit Label rp-bt=$RUN"; return; fi
  docker ps -aq --filter "label=rp-bt=$RUN" | xargs -r docker rm -fv >/dev/null 2>&1
  docker volume ls -q --filter "label=rp-bt=$RUN" | xargs -r docker volume rm >/dev/null 2>&1
  docker network rm "$RUN" >/dev/null 2>&1
}
trap cleanup EXIT

die() { echo "FEHLER $1"; FAILURES=$((FAILURES + 1)); exit 1; }
ok() { echo "OK $1"; }
bad() { echo "FEHLER $1${2:+: $2}"; FAILURES=$((FAILURES + 1)); }
same() { if [ "$2" = "$3" ]; then ok "$1"; else bad "$1" "erwartet „$2“, bekommen „$3“"; fi; }
contains() { if [[ "$3" == *"$2"* ]]; then ok "$1"; else bad "$1" "„$2“ fehlt in „$3“"; fi; }
wait_for() { local limit="$1"; shift; for _ in $(seq 1 "$limit"); do "$@" >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }

volume() { docker volume create --label "rp-bt=$RUN" "$RUN-$1" >/dev/null || die "Volume $1 ließ sich nicht anlegen"; }
sql() { docker exec -i "$RUN-postgres" psql -XAtq -v ON_ERROR_STOP=1 -U radio "${2:-radio}" -c "$1"; }

# Rechte wie im Betrieb: root ohne Fähigkeiten außer dem Lesen fremder Dateien.
RIGHTS=(--cap-drop ALL --cap-add DAC_READ_SEARCH --security-opt no-new-privileges:true)
MOUNTS=()
mounts() { MOUNTS=(-v "$RUN-state-$1:/state" -v "$RUN-work-$1:/work" -v "$RUN-fallback:/data/fallback:ro" -v "$RUN-config:/data/config:ro"); }
S3=(-e "BACKUP_REPOSITORY=s3:http://s3:7070/radio/origin" -e BACKUP_S3_ACCESS_KEY=integration -e BACKUP_S3_SECRET_KEY=integration-secret)
SFTP=(-e "BACKUP_REPOSITORY=sftp://radio@sftp:2222/upload/origin")
COMMON=(-e PGHOST=postgres -e PGUSER=radio -e PGPASSWORD=radio-test -e PGDATABASE=radio -e TZ=Europe/Berlin
  -e "BACKUP_PASSWORD=$PASSWORD" -e BACKUP_POLL_SECONDS=1)
# backup <ablage> <weitere docker-Angaben…> -- <befehl…>
backup() {
  local store="$1"; shift
  local -a options=()
  while [ "$1" != -- ]; do options+=("$1"); shift; done; shift
  mounts "$store"
  docker run --rm -i --label "rp-bt=$RUN" --network "$RUN" "${RIGHTS[@]}" "${MOUNTS[@]}" "${COMMON[@]}" "${options[@]}" "$BACKUP_IMAGE" "$@"
}
state() { docker run --rm --label "rp-bt=$RUN" --entrypoint jq -v "$RUN-state-$1:/state:ro" "$BACKUP_IMAGE" -r "$2" /state/status.json; }
set_state() { docker run --rm --label "rp-bt=$RUN" --entrypoint sh -v "$RUN-state-$1:/state" "$BACKUP_IMAGE" -c "printf '%s' '$2' > /state/status.json"; }

if [ "${BUILD:-1}" = 1 ]; then
  docker build -q -f "$ROOT/backup/Dockerfile" -t "$BACKUP_IMAGE" "$ROOT" >/dev/null || die "Das Abbild ließ sich nicht bauen"
fi

docker network create --label "rp-bt=$RUN" "$RUN" >/dev/null || die "Das Netz ließ sich nicht anlegen"
volume fallback; volume config; volume s3
for name in s3 errors sftp serve down; do volume "state-$name"; volume "work-$name"; done
docker run -d --name "$RUN-postgres" --label "rp-bt=$RUN" --network "$RUN" --network-alias postgres -e POSTGRES_USER=radio -e POSTGRES_PASSWORD=radio-test \
  "$POSTGRES_IMAGE" >/dev/null || die "PostgreSQL startet nicht"
docker run -d --name "$RUN-s3" --label "rp-bt=$RUN" --network "$RUN" --network-alias s3 -v "$RUN-s3:/data" -e ROOT_ACCESS_KEY=integration -e ROOT_SECRET_KEY=integration-secret \
  "$S3_IMAGE" posix /data >/dev/null || die "Der S3-Speicher startet nicht"
# Ersatzdateien und Einstellungen: fremder Besitzer und Rechte 600 wie auf dem Server. Dazu Schlüssel für SFTP.
docker run --rm --label "rp-bt=$RUN" --entrypoint sh -v "$RUN-fallback:/fallback" -v "$RUN-config:/config" -v "$RUN-s3:/s3" "$BACKUP_IMAGE" -c '
  set -e
  mkdir -p /s3/radio "/fallback/visador" /config/backup-ssh
  head -c 300000 /dev/urandom > "/fallback/visador/Ersatz für die Nacht.mp3"
  printf "APP_ENCRYPTION_KEY=integration\n" > /config/.env
  ssh-keygen -q -t ed25519 -N "" -f /config/backup-ssh/id_ed25519
  chown -R 1000:1000 /fallback /config/.env; chmod 700 /fallback/visador; chmod 600 /config/.env /fallback/visador/*' || die "Die Testdateien ließen sich nicht anlegen"
# SFTP-Server aus demselben Abbild; der Schlüssel des Servers kommt in known_hosts.
docker run -d --name "$RUN-sftp" --label "rp-bt=$RUN" --network "$RUN" --network-alias sftp --entrypoint sh -v "$RUN-config:/config" "$BACKUP_IMAGE" -c '
  set -e
  apk add --no-cache openssh-server openssh-sftp-server >/dev/null
  ssh-keygen -q -t ed25519 -N "" -f /etc/ssh/ssh_host_ed25519_key
  adduser -D radio && passwd -u radio >/dev/null 2>&1 || true
  mkdir -p /upload /home/radio/.ssh && cp /config/backup-ssh/id_ed25519.pub /home/radio/.ssh/authorized_keys
  chown -R radio /upload /home/radio/.ssh; chmod 700 /home/radio/.ssh
  printf "[sftp]:2222 %s\n" "$(cut -d " " -f 1,2 /etc/ssh/ssh_host_ed25519_key.pub)" > /config/backup-ssh/known_hosts
  exec /usr/sbin/sshd -D -e -p 2222 -o PasswordAuthentication=no' >/dev/null || die "Der SFTP-Server startet nicht"
wait_for 60 sql 'SELECT 1' || die "PostgreSQL antwortet nicht"

# Die Abschnitte laufen nebeneinander, jeder mit eigener Ablage und eigenem Ordner auf dem Ziel. Ihre Ausgabe erscheint
# am Ende der Reihe nach, gescheiterte Prüfungen zählt der Lauf aus der Ausgabe.

s3_part() {
  local out first here there
  out="$(backup s3 "${S3[@]}" -- run)"; same "ohne tabellen wartet die sicherung und endet ohne fehler" 0 $?
  contains "der grund steht im protokoll" "sobald das erste Admin-Konto angelegt ist" "$out"
  same "zustand ist waiting" waiting "$(state s3 .state)"
  sql "$TABLES" >/dev/null
  backup s3 "${S3[@]}" -- run >/dev/null; same "auch ohne admin-konto wartet sie" waiting "$(state s3 .state)"
  sql "INSERT INTO users VALUES (2, true); INSERT INTO plays SELECT n, 'Titel mit Umlaut ä ' || n FROM generate_series(1, 20000) n" >/dev/null
  out="$(backup s3 "${S3[@]}" -- run)"; same "die erste sicherung gelingt" 0 $? ; echo "    ${out##*$'\n'}"
  same "zustand ist ok" ok "$(state s3 .state)"
  same "zeitpunkt, kennung, größe und prüfung stehen im zustand" true "$(state s3 '(.last_success_at | fromdateiso8601 > 0) and (.checked_at | fromdateiso8601 > 0) and (.snapshot | length == 8) and (.size_bytes > 100000) and .error == null')"
  first="$(state s3 .snapshot)"
  same "auf dem anderen server liegt nichts lesbares" "" "$(docker exec "$RUN-s3" sh -c 'grep -rl "Titel mit Umlaut\|APP_ENCRYPTION_KEY" /data' 2>/dev/null)"

  sql 'CREATE DATABASE restored' >/dev/null
  backup s3 "${S3[@]}" -- dump latest | docker exec -i "$RUN-postgres" pg_restore -U radio -d restored --clean --if-exists --no-owner
  same "die datenbank kommt vollständig zurück" "$(sql 'SELECT count(*), md5(string_agg(title, chr(10) ORDER BY id)) FROM plays')" "$(sql 'SELECT count(*), md5(string_agg(title, chr(10) ORDER BY id)) FROM plays' restored)"
  here="$(docker run --rm --entrypoint sh -v "$RUN-fallback:/f:ro" "$BACKUP_IMAGE" -c 'cd /f && find . -type f -exec sha256sum {} +')"
  there="$(backup s3 "${S3[@]}" -- fallback "$first" | docker run --rm -i --entrypoint sh "$BACKUP_IMAGE" -c 'mkdir /r && tar -x -C /r && cd /r && find . -type f -exec sha256sum {} +')"
  same "die ersatzdateien kommen gleich zurück" "$here" "$there"
  contains "die einstellungen kommen zurück" "APP_ENCRYPTION_KEY=integration" "$(backup s3 "${S3[@]}" -- config latest | docker run --rm -i --entrypoint tar "$BACKUP_IMAGE" -x -O .env)"

  sql "INSERT INTO plays VALUES (20001, 'neu')" >/dev/null
  backup s3 "${S3[@]}" -- run >/dev/null; same "die zweite sicherung gelingt" 0 $?
  same "sie überträgt nur einen teil" true "$(state s3 '.added_bytes < .size_bytes / 2')"
  same "sicherungen der letzten tage bleiben alle" 2 "$(backup s3 "${S3[@]}" -- list | grep -c ' Uhr ')"
  # Auf einem Ziel mit zu wenigen Sicherungen behält restic zusätzlich die älteste, deshalb nur die Regel für Tage.
  backup s3 "${S3[@]}" -e BACKUP_KEEP_WITHIN_DAYS=0 -e BACKUP_KEEP_DAILY=1 -e BACKUP_KEEP_WEEKLY=0 -e BACKUP_KEEP_MONTHLY=0 -- run >/dev/null
  same "mit anderen werten bleibt eine je tag" 1 "$(backup s3 "${S3[@]}" -- list | grep -c ' Uhr ')"
  contains "der stand steht in sätzen da" "Zuletzt vom anderen Server zurückgelesen und geprüft" "$(backup s3 -- status)"
}

error_part() {
  local out success repository=(-e "BACKUP_REPOSITORY=s3:http://s3:7070/radio/errors" "${S3[@]:2}")
  backup errors "${repository[@]}" -e BACKUP_CHECK_INTERVAL_DAYS=0 -- run >/dev/null
  same "mit abstand 0 bleibt die prüfung aus" "ok null" "$(state errors '"\(.state) \(.checked_at)"')"
  success="$(state errors .last_success_at)"
  out="$(backup errors "${repository[@]}" -e BACKUP_PASSWORD=another-password-0123456789 -- run)"; same "falsches kennwort endet mit fehler" 1 $?
  contains "falsches kennwort nennt BACKUP_PASSWORD" "BACKUP_PASSWORD passt nicht" "$(state errors .error)"
  same "der letzte erfolg bleibt stehen" "$success" "$(state errors .last_success_at)"
  backup errors "${repository[@]}" -e BACKUP_S3_SECRET_KEY=wrong -- run >/dev/null; contains "falscher s3-schlüssel nennt den grund" "nimmt die Sicherung nicht an. Grund: " "$(state errors .error)"; echo "    $(state errors .error)"
  backup errors "${repository[@]}" -e PGPASSWORD=wrong -- run >/dev/null; contains "falsches datenbank-kennwort nennt den grund" "Die Datenbank antwortet nicht. Grund: psql: error" "$(state errors .error)"
  backup errors -e BACKUP_REPOSITORY=/tmp/here -- run >/dev/null; contains "ein ziel ohne s3 oder sftp fällt auf" "muss mit s3:https:// oder sftp: beginnen" "$(state errors .error)"
  backup errors "${repository[@]}" -e BACKUP_KEEP_DAILY=0 -- run >/dev/null; contains "eine zahl außerhalb der grenzen fällt auf" "BACKUP_KEEP_DAILY muss eine ganze Zahl von 1 bis 3650 sein" "$(state errors .error)"
  backup errors "${repository[@]}" -e BACKUP_TIME=25:00 -- run >/dev/null; contains "eine falsche uhrzeit fällt auf" "BACKUP_TIME muss eine Uhrzeit wie 03:15 sein" "$(state errors .error)"
  backup errors "${repository[@]}" -e BACKUP_PASSWORD=short -- run >/dev/null; contains "ein kurzes kennwort fällt auf" "kürzer als 20 Zeichen" "$(state errors .error)"
  out="$(backup errors "${repository[@]}" -- dump '../x' 2>&1)"; same "eine falsche kennung endet mit 64" 64 $?
  contains "eine falsche kennung nennt remote-list" "remote-list" "$out"
  backup errors "${repository[@]}" -- run >/dev/null; same "danach läuft es wieder" "ok null" "$(state errors '"\(.state) \(.error)"')"
}

sftp_part() {
  local out
  wait_for 60 docker exec "$RUN-sftp" test -s /config/backup-ssh/known_hosts || { bad "der sftp-server startet"; return; }
  out="$(backup sftp "${SFTP[@]}" -- run)"; same "sicherung über sftp gelingt" 0 $? ; echo "    ${out##*$'\n'}"
  same "die datenbank kommt über sftp zurück" "PGDMP" "$(backup sftp "${SFTP[@]}" -- dump latest | { head -c 5; cat >/dev/null; })"
  backup sftp "${SFTP[@]}" -e BACKUP_SSH_KEY_FILE=backup-ssh/missing -- run >/dev/null; contains "ein fehlender schlüssel fällt auf" "backup-ssh/missing" "$(state sftp .error)"
  # Mehrmals: Den Grund einer abgewiesenen Verbindung verlor restic früher nur ab und zu.
  local attempt
  for attempt in 1 2 3; do
    backup sftp -e "BACKUP_REPOSITORY=sftp://radio@$RUN-sftp:2222/upload/origin" -- run >/dev/null; contains "ein unbekannter server wird abgelehnt (Versuch $attempt)" "steht nicht in backup-ssh/known_hosts" "$(state sftp .error)"
    backup sftp -e "BACKUP_REPOSITORY=sftp://nobody@sftp:2222/upload/origin" -- run >/dev/null; contains "ein abgelehnter schlüssel nennt den öffentlichen teil (Versuch $attempt)" "lehnt den Schlüssel aus backup-ssh ab" "$(state sftp .error)"
  done
}

serve() {
  mounts serve
  docker rm -f "$RUN-serve" >/dev/null 2>&1
  docker run -d --name "$RUN-serve" --label "rp-bt=$RUN" --network "$RUN" "${RIGHTS[@]}" "${MOUNTS[@]}" "${COMMON[@]}" -e "BACKUP_REPOSITORY=s3:http://s3:7070/radio/serve" "${S3[@]:2}" "$@" "$BACKUP_IMAGE" >/dev/null
}
is_state() { [ "$(state serve .state)" = "$1" ]; }
has_success() { [ "$(state serve '.last_success_at // ""')" != "${1:-}" ]; }
# Zwei Stände wechseln sich ab, keiner davon ist fällig: heute gesichert, und gestern gesichert mit einem Fehlschlag von
# eben. Fällig wäre nur ein Gemisch aus beiden (Issue 221). Ausgabe: wie oft „due“ trotzdem zustimmt.
DUE_RACE="$(cat <<'SCRIPT'
eval "$(sed -n '/^epoch() /p; /^last_slot() /,/^}/p; /^due() /,/^}/p' "$(command -v radio-backup)")"
STATUS_FILE=/tmp/status.json; BACKUP_RETRY_MINUTES=60
at() { date -u -d "$1" +%Y-%m-%dT%H:%M:%SZ; }
printf '{"state":"ok","last_success_at":"%s","finished_at":"%s"}' "$(at now)" "$(at now)" > /tmp/a
printf '{"state":"failed","last_success_at":"%s","finished_at":"%s"}' "$(at '26 hours ago')" "$(at now)" > /tmp/b
cp /tmp/a "$STATUS_FILE"
while :; do for f in a b; do cp "/tmp/$f" /tmp/n; mv /tmp/n "$STATUS_FILE"; done; done & writer=$!
hits=0
for _ in $(seq 1 200); do due && hits=$((hits + 1)); done
kill "$writer"; wait "$writer" 2>/dev/null
echo "$hits"
SCRIPT
)"
service_part() {
  local out success start yesterday now past target
  serve; wait_for 40 is_state ok; same "der dienst sichert nach dem einrichten sofort" ok "$(state serve .state)"
  same "der beginn der einrichtung steht im zustand" true "$(state serve '.enabled_at | fromdateiso8601 > 0')"
  success="$(state serve .last_success_at)"; sleep 4
  same "bis zur nächsten uhrzeit läuft keine zweite" "$success" "$(state serve .last_success_at)"
  out="$(docker exec "$RUN-serve" sh -c 'flock /state/lock sleep 3 & sleep 1; radio-backup run')"; same "eine zweite sicherung zur selben zeit wartet auf die erste" 0 $?
  contains "und zeigt deren ergebnis" "Letzte Sicherung $(state serve .snapshot)" "$out"
  start="$(date +%s)"; docker stop -t 9 "$RUN-serve" >/dev/null
  same "er hält sauber an" "0 true" "$(docker inspect -f '{{.State.ExitCode}}' "$RUN-serve") $([ $(($(date +%s) - start)) -lt 8 ] && echo true)"
  # Gestern gesichert: Die heutige ist fällig. Nach einem Fehlschlag gilt erst die Pause.
  yesterday="$(date -u -d '26 hours ago' +%Y-%m-%dT%H:%M:%SZ)"; now="$(date -u +%Y-%m-%dT%H:%M:%SZ)"; past="$(date -u -d '2 hours ago' +%Y-%m-%dT%H:%M:%SZ)"
  target='"target":"s3:http://s3:7070/radio/serve","enabled_at":"2026-01-01T00:00:00Z"'
  set_state serve "{$target,\"state\":\"ok\",\"last_success_at\":\"$yesterday\",\"finished_at\":\"$yesterday\"}"
  serve; wait_for 40 has_success "$yesterday"; same "eine verpasste sicherung wird nachgeholt" true "$(state serve ".last_success_at > \"$yesterday\"")"
  wait_for 20 is_state ok
  docker exec "$RUN-serve" sh -c "jq '. + {state:\"failed\",last_success_at:\"$yesterday\",finished_at:\"$now\"}' /state/status.json > /state/n && mv /state/n /state/status.json"; sleep 4
  same "nach einem fehlschlag gilt die pause" "$yesterday" "$(state serve .last_success_at)"
  docker exec "$RUN-serve" sh -c "jq '. + {finished_at:\"$past\"}' /state/status.json > /state/n && mv /state/n /state/status.json"
  wait_for 40 has_success "$yesterday"; wait_for 20 is_state ok; same "nach der pause folgt der nächste versuch" ok "$(state serve .state)"
  same "ein stand, der sich beim lesen ändert, gilt nie als fällig" 0 "$(docker run --rm -i --label "rp-bt=$RUN" --entrypoint bash -e BACKUP_TIME=00:00 "$BACKUP_IMAGE" -s <<< "$DUE_RACE")"
  serve -e BACKUP_TIME=99:99; wait_for 10 is_state failed; sleep 2
  same "mit falschen einstellungen läuft der dienst weiter" "true failed" "$(docker inspect -f '{{.State.Running}}' "$RUN-serve") $(state serve .state)"
}

# Läuft bis zur kleinsten Zeitgrenze von einer Minute.
unreachable_part() {
  backup down -e "BACKUP_REPOSITORY=s3:http://nowhere:7070/radio/origin" -e BACKUP_S3_ACCESS_KEY=a -e BACKUP_S3_SECRET_KEY=b -e BACKUP_TIMEOUT_MINUTES=1 -- run >/dev/null
  same "ein unerreichbares ziel endet nach der zeitgrenze" 1 $?
  contains "die zeitgrenze steht in der meldung" "BACKUP_TIMEOUT_MINUTES" "$(state down .error)"
}

# Der erste Abschnitt prüft die leere Datenbank „radio“; die anderen sichern eine zweite, die schon ein Admin-Konto hat.
TABLES='CREATE TABLE users (id int PRIMARY KEY, is_operator boolean NOT NULL); CREATE TABLE plays (id int PRIMARY KEY, title text); INSERT INTO users VALUES (1, false)'
sql 'CREATE DATABASE filled' >/dev/null && sql "$TABLES; INSERT INTO users VALUES (2, true)" filled >/dev/null || die "Die zweite Datenbank ließ sich nicht anlegen"
RESULTS="$(mktemp -d)"
start_part() { ( "$@" ) > "$RESULTS/$1" 2>&1 & }
start_part s3_part
COMMON+=(-e PGDATABASE=filled)
for part in error_part sftp_part service_part unreachable_part; do start_part "$part"; done
wait
for part in s3_part error_part sftp_part service_part unreachable_part; do echo "--- ${part%_part}"; cat "$RESULTS/$part"; done
FAILURES=$((FAILURES + $(cat "$RESULTS"/* | grep -c '^FEHLER')))
rm -rf "$RESULTS"

if [ "$FAILURES" -gt 0 ]; then echo "$FAILURES Prüfungen gescheitert."; exit 1; fi
echo "Alle Prüfungen bestanden."
