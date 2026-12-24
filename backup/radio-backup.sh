#!/usr/bin/env bash
# Sicherung der Plattform auf einem anderen Server: Datenbank, Ersatzdateien und die Einstellungen des Servers.
# restic verschlüsselt alles hier, bevor es das Haus verlässt, und überträgt nur, was sich geändert hat.
#   radio-backup serve           täglich zur eingestellten Uhrzeit sichern (Dienst „backup“ in compose.yaml)
#   radio-backup run             jetzt sichern
#   radio-backup list            Sicherungen auf dem anderen Server zeigen
#   radio-backup status          Stand der letzten Sicherung in Sätzen
#   radio-backup dump <id>       Datenbank einer Sicherung auf die Standardausgabe (Format pg_dump -Fc)
#   radio-backup fallback <id>   Ersatzdateien einer Sicherung als tar auf die Standardausgabe
#   radio-backup config <id>     Einstellungen des Servers (.env, traefik.env) als tar auf die Standardausgabe
# <id> ist die Kennung aus „list“ oder „latest“. Alle Werte kommen aus der Umgebung (deploy/origin/.env.example,
# Abschnitt „Tägliche Sicherung“). Der Dienst läuft auch bei einem Fehler weiter: Er schreibt den Grund in die
# Zustandsdatei, versucht es später erneut und hält den Sendebetrieb nie auf.
set -uo pipefail
export LC_ALL=C.UTF-8

REPOSITORY="${BACKUP_REPOSITORY:-}"
STATE_DIR="${BACKUP_STATE_DIR:-/state}"
WORK_DIR="${BACKUP_WORK_DIR:-/work}"
FALLBACK_DIR="${BACKUP_FALLBACK_DIR:-/data/fallback}"
CONFIG_DIR="${BACKUP_CONFIG_DIR:-/data/config}"
STATUS_FILE="$STATE_DIR/status.json"
DUMP="$WORK_DIR/database/radio.dump"
ERRORS="$WORK_DIR/errors.txt"
NODE="${BACKUP_NODE:-origin}"
TAG="${BACKUP_TAG:-radio-platform}"
POLL_SECONDS="${BACKUP_POLL_SECONDS:-30}"

say() { printf '%s\n' "$*"; }
log() { printf '%s Sicherung: %s\n' "$(date '+%d.%m.%Y %H:%M:%S')" "$*"; }

# --- Einstellungen -------------------------------------------------------------------------------------------------

number() {
  local name="$1" default="$2" min="$3" max="$4" hint="$5" value
  value="${!name:-$default}"
  if ! [[ "$value" =~ ^(0|[1-9][0-9]{0,8})$ ]] || [ "$value" -lt "$min" ] || [ "$value" -gt "$max" ]; then
    PROBLEM="$name muss eine ganze Zahl von $min bis $max sein ($hint), ist aber „$value“. Korrigiere den Wert in .env und starte „deploy.sh render“."
    return 1
  fi
  printf -v "$name" '%s' "$value"
}

# Prüft die Einstellungen und gibt restic seine Umgebung. Bei einem Fehler steht der Satz dazu in PROBLEM.
settings() {
  PROBLEM=""
  number BACKUP_RETRY_MINUTES 60 1 1440 "Minuten bis zum nächsten Versuch nach einem Fehlschlag" || return 1
  number BACKUP_TIMEOUT_MINUTES 240 1 1440 "Minuten, nach denen ein Lauf abbricht" || return 1
  number BACKUP_KEEP_WITHIN_DAYS 3 0 365 "Tage, aus denen jede Sicherung bleibt" || return 1
  number BACKUP_KEEP_DAILY 14 1 3650 "tägliche Sicherungen, die bleiben" || return 1
  number BACKUP_KEEP_WEEKLY 8 0 520 "wöchentliche Sicherungen, die bleiben" || return 1
  number BACKUP_KEEP_MONTHLY 12 0 240 "monatliche Sicherungen, die bleiben" || return 1
  number BACKUP_CHECK_INTERVAL_DAYS 7 0 365 "Tage zwischen zwei Prüfungen des anderen Servers; 0 schaltet sie ab" || return 1
  number BACKUP_CHECK_READ_PERCENT 10 1 100 "Prozent der Daten, die eine Prüfung ganz zurückliest" || return 1
  number BACKUP_UPLOAD_LIMIT_KIB 10240 0 10485760 "KiB je Sekunde beim Hochladen; 0 heißt ohne Grenze" || return 1
  number BACKUP_INCLUDE_CONFIG 1 0 1 "1 sichert auch .env und traefik.env" || return 1
  BACKUP_TIME="${BACKUP_TIME:-03:15}"
  if ! [[ "$BACKUP_TIME" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]]; then
    PROBLEM="BACKUP_TIME muss eine Uhrzeit wie 03:15 sein, ist aber „$BACKUP_TIME“. Korrigiere den Wert in .env und starte „deploy.sh render“."
    return 1
  fi
  if [ "${#BACKUP_PASSWORD}" -lt 20 ]; then
    PROBLEM="BACKUP_PASSWORD fehlt oder ist kürzer als 20 Zeichen. Mit diesem Kennwort verschlüsselt restic die Sicherung; erzeuge es mit „openssl rand -hex 32“."
    return 1
  fi
  RESTIC=(restic --option "s3.region=${BACKUP_S3_REGION:-us-east-1}" --cache-dir "$WORK_DIR/cache")
  [ "$BACKUP_UPLOAD_LIMIT_KIB" = 0 ] || RESTIC+=(--limit-upload "$BACKUP_UPLOAD_LIMIT_KIB")
  case "$REPOSITORY" in
    s3:http://?*/?*|s3:https://?*/?*)
      if [ -z "${BACKUP_S3_ACCESS_KEY:-}" ] || [ -z "${BACKUP_S3_SECRET_KEY:-}" ]; then
        PROBLEM="Für ein Ziel mit s3: fehlen BACKUP_S3_ACCESS_KEY oder BACKUP_S3_SECRET_KEY. Trag den Zugang des anderen Servers in .env ein."
        return 1
      fi
      export AWS_ACCESS_KEY_ID="$BACKUP_S3_ACCESS_KEY" AWS_SECRET_ACCESS_KEY="$BACKUP_S3_SECRET_KEY" ;;
    sftp:?*)
      local key="$CONFIG_DIR/${BACKUP_SSH_KEY_FILE:-backup-ssh/id_ed25519}" hosts="$CONFIG_DIR/${BACKUP_SSH_KNOWN_HOSTS_FILE:-backup-ssh/known_hosts}" file
      for file in "$key" "$hosts"; do
        [ -s "$file" ] && continue
        PROBLEM="Für ein Ziel mit sftp: fehlt die Datei ${file#"$CONFIG_DIR"/} neben compose.yaml (privater Schlüssel oder bekannte Server). Die Anleitung steht in README.md, Abschnitt „Tägliche Sicherung“."
        return 1
      done
      # ssh schreibt seine Meldungen selbst in eine Datei (-E): restic beendet sich bei einer abgewiesenen Verbindung
      # manchmal, bevor es sie weitergereicht hat, und der Grund wäre weg.
      RESTIC+=(--option "sftp.args=-E $ERRORS.ssh -i $key -o UserKnownHostsFile=$hosts -o StrictHostKeyChecking=yes -o BatchMode=yes -o ConnectTimeout=30") ;;
    *)
      PROBLEM="BACKUP_REPOSITORY muss mit s3:https:// oder sftp: beginnen und einen Ordner nennen, etwa s3:https://s3.example.org/radio-backup/origin, ist aber „$REPOSITORY“."
      return 1 ;;
  esac
  export RESTIC_REPOSITORY="$REPOSITORY" RESTIC_PASSWORD="$BACKUP_PASSWORD"
}

# --- Zustandsdatei -------------------------------------------------------------------------------------------------

# control liest diese Datei für Leitstand und Alarm. Jede Änderung ersetzt sie in einem Schritt.
state_update() {
  local current="{}"
  [ -s "$STATUS_FILE" ] && jq -e 'type == "object"' "$STATUS_FILE" > /dev/null 2>&1 && current="$(cat "$STATUS_FILE")"
  if jq "$@" <<< "$current" > "$STATUS_FILE.tmp"; then
    chmod 0644 "$STATUS_FILE.tmp" && mv "$STATUS_FILE.tmp" "$STATUS_FILE"
  else
    log "Die Zustandsdatei $STATUS_FILE ließ sich nicht schreiben. Prüfe den freien Platz auf dem Server."
  fi
}
state_get() { [ -s "$STATUS_FILE" ] && jq -r --arg k "$1" '.[$k] // empty' "$STATUS_FILE" 2>/dev/null || true; }
now() { date -u +%Y-%m-%dT%H:%M:%SZ; }

# --- Fehler in Sätzen ----------------------------------------------------------------------------------------------

# Die erste Zeile, die einen Fehler nennt, sonst die letzte mit Inhalt.
last_error() {
  [ -r "$ERRORS" ] || return 0
  awk 'NF { last = $0 } first == "" && /^(Fatal|pg_dump: error|pg_restore: error|psql: error)/ { first = $0 } END { print (first != "" ? first : last) }' "$ERRORS"
}

explain() {
  local step="$1" code="$2" detail
  # Bei SFTP nennt restic nur die abgerissene Verbindung, den Grund nennt ssh in seiner eigenen Datei.
  if grep -E 'host key is known for|Host key verification failed|HOST IDENTIFICATION HAS CHANGED' "$ERRORS.ssh" > /dev/null 2>&1; then
    say "$step: Der Schlüssel des anderen Servers steht nicht in backup-ssh/known_hosts oder hat sich geändert. Vergleiche ihn mit dem Betreiber des Servers und trag ihn mit ssh-keyscan ein."
    return
  fi
  if grep -F 'Permission denied (' "$ERRORS.ssh" > /dev/null 2>&1; then
    say "$step: Der andere Server lehnt den Schlüssel aus backup-ssh ab. Hinterlege dort den öffentlichen Teil (Endung .pub) beim Konto aus BACKUP_REPOSITORY."
    return
  fi
  if grep -F 'unable to start the sftp session' "$ERRORS" > /dev/null 2>&1; then
    detail="$(awk 'NF { last = $0 } END { print last }' "$ERRORS.ssh" 2>/dev/null)"
    say "$step: Die SSH-Verbindung kam nicht zustande. Prüfe Adresse und Port in BACKUP_REPOSITORY, den Schlüssel und known_hosts in backup-ssh. (${detail:-$(last_error | cut -c 1-300)})"
    return
  fi
  detail="$(last_error | cut -c 1-300)"
  case "$code" in
    3) say "$step: Einige Dateien ließen sich nicht lesen, die Sicherung ist unvollständig. Prüfe die Rechte der Dateien. (${detail})" ;;
    11) say "$step: Auf dem anderen Server läuft schon eine Sicherung, oder eine Sperre blieb zurück. Der nächste Versuch entfernt alte Sperren selbst. (${detail})" ;;
    12) say "$step: BACKUP_PASSWORD passt nicht zu den Sicherungen auf dem anderen Server. Trag das Kennwort ein, mit dem sie angelegt wurden, oder nimm in BACKUP_REPOSITORY einen neuen Ordner." ;;
    124|137) say "$step: Der Lauf war nach BACKUP_TIMEOUT_MINUTES ($BACKUP_TIMEOUT_MINUTES Minuten) nicht fertig und wurde beendet. Prüfe, ob der andere Server antwortet, oder erhöhe den Wert." ;;
    *) say "$step. Grund: ${detail:-unbekannt (Kennung $code)}" ;;
  esac
}

# Führt einen Befehl innerhalb der Zeitgrenze des Laufs aus; seine Fehlerausgabe steht danach in $ERRORS.
bounded() {
  local left=$((DEADLINE - $(date +%s)))
  [ "$left" -gt 0 ] || return 124
  : > "$ERRORS.ssh"
  # --foreground: Der Befehl bleibt in der Prozessgruppe des Dienstes und bekommt beim Anhalten dasselbe Signal.
  timeout --foreground -k 15 "$left" "$@" 2> "$ERRORS"
}
restic_run() { bounded "${RESTIC[@]}" "$@"; }

# --- Sicherung -----------------------------------------------------------------------------------------------------

# Eine frische Plattform ohne Admin-Konto hat nichts zu sichern. Ihre leere Datenbank stünde sonst als neueste Sicherung
# vor den echten, gerade wenn ein Server nach einem Ausfall neu entsteht.
instance_ready() {
  local out
  out="$(bounded psql -XAtq -v ON_ERROR_STOP=1 -c "SELECT CASE WHEN to_regclass('users') IS NULL THEN 'no' ELSE 'table' END")" || return 2
  [ "$out" = table ] || return 1
  out="$(bounded psql -XAtq -v ON_ERROR_STOP=1 -c 'SELECT count(*) FROM users WHERE is_operator')" || return 2
  [ "$out" != 0 ]
}

dump_database() {
  mkdir -p "$(dirname "$DUMP")"
  rm -f "$DUMP.part"
  # Unverdichtet: restic verdichtet selbst und erkennt so, welche Teile seit gestern gleich geblieben sind.
  bounded pg_dump -Fc -Z0 -f "$DUMP.part" || return $?
  bounded pg_restore --list "$DUMP.part" > /dev/null || return $?
  mv "$DUMP.part" "$DUMP"
}

ensure_repository() {
  local code
  restic_run cat config > /dev/null; code=$?
  [ "$code" = 10 ] || return "$code"
  log "Auf dem anderen Server gibt es noch keine Sicherung. Der Ordner wird angelegt."
  restic_run init > /dev/null
}

check_due() {
  local last
  [ "$BACKUP_CHECK_INTERVAL_DAYS" != 0 ] || return 1
  last="$(state_get checked_at)"
  [ -z "$last" ] || [ $(($(date +%s) - $(date -d "$last" +%s))) -ge $((BACKUP_CHECK_INTERVAL_DAYS * 86400)) ]
}

# Prüfung vom anderen Server her: Verzeichnis und ein Teil der Daten, dazu die ganze Datenbank einmal zurückgelesen und
# mit der hier verglichen.
verify() {
  local id="$1" here there code
  restic_run check --read-data-subset="$BACKUP_CHECK_READ_PERCENT%" > /dev/null; code=$?
  [ "$code" = 0 ] || { FAILURE="$(explain "Die Prüfung der Sicherungen auf dem anderen Server hat Fehler gefunden" "$code")"; return 1; }
  here="$(sha256sum < "$DUMP")"
  there="$(restic_run dump "$id" "$DUMP" | sha256sum)"; code=$?
  [ "$code" = 0 ] || { FAILURE="$(explain "Die Datenbank ließ sich vom anderen Server nicht zurücklesen" "$code")"; return 1; }
  [ "$here" = "$there" ] || { FAILURE="Die Datenbank kam vom anderen Server verändert zurück. Prüfe dessen Speicher und lege in BACKUP_REPOSITORY einen neuen Ordner an."; return 1; }
}

# Ein Lauf von der Datenbank bis zum Aufräumen. FAILURE enthält bei einem Fehlschlag den Grund, SKIPPED den Grund für
# einen ausgelassenen Lauf.
backup_once() {
  local code out id paths=("$DUMP" "$FALLBACK_DIR") within=()
  FAILURE=""; SKIPPED=""
  settings || { FAILURE="$PROBLEM"; return 1; }
  DEADLINE=$(($(date +%s) + BACKUP_TIMEOUT_MINUTES * 60))
  instance_ready; code=$?
  [ "$code" != 1 ] || { SKIPPED="Die Sicherung beginnt, sobald das erste Admin-Konto angelegt ist."; return 0; }
  [ "$code" = 0 ] || { FAILURE="$(explain "Die Datenbank antwortet nicht" "$code")"; return 1; }
  dump_database || { FAILURE="$(explain "Die Datenbank ließ sich nicht sichern" "$?")"; return 1; }
  ensure_repository || { FAILURE="$(explain "Der andere Server nimmt die Sicherung nicht an" "$?")"; return 1; }
  # Entfernt nur Sperren, die ein abgebrochener Lauf hinterlassen hat.
  restic_run unlock > /dev/null || true
  [ "$BACKUP_INCLUDE_CONFIG" = 0 ] || paths+=("$CONFIG_DIR")
  out="$(restic_run backup --json --host "$NODE" --tag "$TAG" --exclude '*.dump.part' "${paths[@]}")"; code=$?
  [ "$code" = 0 ] || { FAILURE="$(explain "Die Übertragung auf den anderen Server ist gescheitert" "$code")"; return 1; }
  out="$(jq -c 'select(.message_type == "summary")' <<< "$out" | tail -n 1)"
  id="$(jq -r '.snapshot_id[0:8]' <<< "$out")"
  [[ "$id" =~ ^[0-9a-f]{8}$ ]] || { FAILURE="restic hat keine Kennung für die Sicherung genannt. Sieh dir die Sicherungen mit „deploy.sh remote-list“ an."; return 1; }
  if check_due; then
    log "Die Sicherungen auf dem anderen Server werden geprüft."
    verify "$id" || return 1
    state_update --arg at "$(now)" '. + {checked_at: $at}'
  fi
  # Erst nach der Prüfung aufräumen: Findet sie einen Fehler, bleiben die älteren Sicherungen alle stehen. Aus den
  # letzten Tagen bleibt jede: Eine Sicherung von Hand nach einem Datenverlust verdrängt so nicht die gute vom Morgen.
  [ "$BACKUP_KEEP_WITHIN_DAYS" = 0 ] || within=(--keep-within "${BACKUP_KEEP_WITHIN_DAYS}d")
  restic_run forget --host "$NODE" --tag "$TAG" --group-by host --prune \
    "${within[@]}" --keep-daily "$BACKUP_KEEP_DAILY" --keep-weekly "$BACKUP_KEEP_WEEKLY" --keep-monthly "$BACKUP_KEEP_MONTHLY" > /dev/null \
    || { FAILURE="$(explain "Die neue Sicherung liegt auf dem anderen Server, aber alte Sicherungen ließen sich nicht aufräumen" "$?")"; return 1; }
  state_update --arg at "$(now)" --arg id "$id" --argjson summary "$out" \
    '. + {last_success_at: $at, snapshot: $id, size_bytes: $summary.total_bytes_processed, added_bytes: ($summary.data_added_packed // $summary.data_added)}'
}

run() {
  local result=0
  exec 9> "$STATE_DIR/lock"
  if ! flock -n 9; then
    # Von Hand gestartet, während der Dienst schon sichert, etwa direkt nach dem Einrichten: Dessen Ergebnis zählt.
    say "Eine Sicherung läuft gerade. Ich warte auf ihr Ergebnis."
    flock 9
    exec 9>&-
    status
    [ "$(state_get state)" = ok ]
    return
  fi
  state_update --arg at "$(now)" '. + {state: "running", started_at: $at}'
  backup_once || result=1
  if [ "$result" != 0 ]; then
    state_update --arg at "$(now)" --arg error "$FAILURE" '. + {state: "failed", finished_at: $at, error: $error}'
    log "FEHLER: $FAILURE"
  elif [ -n "$SKIPPED" ]; then
    state_update --arg at "$(now)" --arg note "$SKIPPED" '. + {state: "waiting", finished_at: $at, error: null, note: $note}'
    log "$SKIPPED"
  else
    state_update --arg at "$(now)" '. + {state: "ok", finished_at: $at, error: null, note: null}'
    log "Fertig. $(status_line)"
  fi
  exec 9>&-
  return "$result"
}

# --- Zeitplan ------------------------------------------------------------------------------------------------------

epoch() { [ -n "$1" ] && date -d "$1" +%s 2>/dev/null || echo 0; }

# Letzter Zeitpunkt, zu dem eine Sicherung fällig war. Gibt es die Uhrzeit an einem Tag nicht (Umstellung auf
# Sommerzeit), gilt an diesem Tag der Mittag.
last_slot() {
  local day slot
  for day in today yesterday; do
    slot="$(date -d "$(date -d "$day" +%F) $BACKUP_TIME" +%s 2>/dev/null || date -d "$(date -d "$day" +%F) 12:00" +%s)"
    [ "$slot" -gt "$(date +%s)" ] || break
  done
  echo "$slot"
}

due() {
  local success="" finished="" state=""
  # Ein Aufruf für alle drei Werte: Ein Lauf von Hand kann die Datei jederzeit ersetzen, und ein Gemisch aus altem und
  # neuem Stand ließe eine Sicherung zu früh beginnen.
  [ ! -s "$STATUS_FILE" ] || IFS='|' read -r state success finished \
    < <(jq -r '[.state, .last_success_at, .finished_at] | map(. // "") | join("|")' "$STATUS_FILE" 2>/dev/null)
  success="$(epoch "$success")"
  finished="$(epoch "$finished")"
  [ "$success" -lt "$(last_slot)" ] || return 1
  # Nach einem Fehlschlag gilt die Pause; ein abgebrochener Lauf („running“ ohne Ende) beginnt gleich neu.
  case "$state" in
    failed|waiting) [ $(($(date +%s) - finished)) -ge $((BACKUP_RETRY_MINUTES * 60)) ] ;;
    *) true ;;
  esac
}

serve() {
  local waiter
  trap 'log "Angehalten."; exit 0' TERM INT
  mkdir -p "$STATE_DIR" "$WORK_DIR"
  # Ab wann die Sicherung eingerichtet ist: Bleibt schon die erste aus, zählt der Alarm von hier an.
  state_update --arg at "$(now)" --arg target "$REPOSITORY" 'if .target == $target then . else {target: $target, enabled_at: $at, state: "waiting"} end'
  if settings; then
    log "Täglich um $BACKUP_TIME Uhr auf $REPOSITORY."
    # Ein Neustart nach geänderten Einstellungen wartet nicht auf die Pause nach dem letzten Fehlschlag.
    state_update 'if .state == "failed" or .state == "waiting" then del(.finished_at) else . end'
  else
    state_update --arg at "$(now)" --arg error "$PROBLEM" '. + {state: "failed", finished_at: $at, error: $error}'
    log "FEHLER: $PROBLEM"
  fi
  while :; do
    if [ -z "$PROBLEM" ] && due; then run || true; fi
    sleep "$POLL_SECONDS" & waiter=$!
    wait "$waiter"
  done
}

# --- Anzeigen und Zurückholen --------------------------------------------------------------------------------------

size() { numfmt --to=iec --format='%.1f' "${1:-0}" 2>/dev/null | sed -E 's/\./,/; s/,0$/ B/; s/([KMGT])$/ \1B/'; }
local_time() { date -d "$1" '+%d.%m.%Y %H:%M'; }

status_line() {
  local success
  success="$(state_get last_success_at)"
  if [ -n "$success" ]; then
    say "Letzte Sicherung $(state_get snapshot) vom $(local_time "$success") Uhr, $(size "$(state_get size_bytes)"), davon neu übertragen $(size "$(state_get added_bytes)")."
  else
    say "Auf dem anderen Server liegt noch keine Sicherung."
  fi
}

status() {
  local checked state
  status_line
  state="$(state_get state)"
  checked="$(state_get checked_at)"
  [ -z "$checked" ] || say "Zuletzt vom anderen Server zurückgelesen und geprüft am $(local_time "$checked") Uhr."
  case "$state" in
    running) say "Gerade läuft eine Sicherung." ;;
    waiting) say "$(state_get note)" ;;
    failed) say "Der letzte Versuch ist gescheitert ($(local_time "$(state_get finished_at)") Uhr): $(state_get error)" ;;
  esac
}

# Bereitet die Befehle vor, die vom anderen Server lesen.
reading() {
  # Eigene Dateien: Der Dienst sichert womöglich gerade und schreibt in seine.
  ERRORS="$(mktemp)"
  trap 'rm -f "$ERRORS" "$ERRORS.ssh"' EXIT
  settings || { say "FEHLER: $PROBLEM" >&2; exit 1; }
  mkdir -p "$WORK_DIR"
  DEADLINE=$(($(date +%s) + BACKUP_TIMEOUT_MINUTES * 60))
}
need_id() {
  [[ "${1:-}" =~ ^(latest|[0-9a-f]{8,64})$ ]] || { say "FEHLER: „${1:-}“ ist keine Kennung einer Sicherung. Die Kennungen zeigt „deploy.sh remote-list“; „latest“ nimmt die neueste." >&2; exit 64; }
}
fetch() {
  local id="$1" what="$2" code; shift 2
  reading
  restic_run dump --host "$NODE" --tag "$TAG" "$@"; code=$?
  [ "$code" = 0 ] || { say "FEHLER: $(explain "$what aus der Sicherung $id ließen sich nicht holen" "$code")" >&2; exit 1; }
}

list() {
  local out code
  reading
  out="$(restic_run snapshots --json --host "$NODE" --tag "$TAG")"; code=$?
  if [ "$code" = 10 ]; then say "Auf dem anderen Server liegt noch keine Sicherung."; return 0; fi
  [ "$code" = 0 ] || { say "FEHLER: $(explain "Die Sicherungen auf dem anderen Server ließen sich nicht lesen" "$code")" >&2; exit 1; }
  [ "$(jq length <<< "$out")" != 0 ] || { say "Auf dem anderen Server liegt noch keine Sicherung."; return 0; }
  jq -r 'sort_by(.time) | reverse | .[] | "\(.short_id) \(.time) \(.summary.total_bytes_processed // 0)"' <<< "$out" \
    | while read -r id time bytes; do printf '%s  %s Uhr  %s\n' "$id" "$(local_time "$time")" "$(size "$bytes")"; done
}

case "${1:-serve}" in
  serve) serve ;;
  run) mkdir -p "$STATE_DIR" "$WORK_DIR"; run ;;
  list) list ;;
  status) status ;;
  dump) need_id "${2:-}"; fetch "$2" "Die Daten der Datenbank" "$2" "$DUMP" ;;
  fallback) need_id "${2:-}"; fetch "$2" "Die Ersatzdateien" --archive tar "$2:$FALLBACK_DIR" / ;;
  config) need_id "${2:-}"; fetch "$2" "Die Einstellungen" --archive tar "$2:$CONFIG_DIR" / ;;
  *) sed -n '4,10p' "$0" | sed 's/^# \{0,1\}//'; exit 64 ;;
esac
