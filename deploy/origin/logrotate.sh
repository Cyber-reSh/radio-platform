#!/bin/sh
# Dreht das Zugriffsprotokoll von Traefik: benennt die Datei mit Zeitstempel um, schickt Traefik USR1 (Traefik öffnet die
# Datei neu) und entfernt gedrehte Dateien, die älter als LOG_RETENTION_DAYS sind. Vector liest umbenannte Dateien zu
# Ende, weil es Dateien am Inhalt erkennt und nicht am Namen.
# LOG_ROTATE_ONCE=1 dreht genau einmal und endet (für Tests).
set -eu

fail() { echo "logrotate: $1" >&2; exit 64; }

number() {
  eval "value=\${$1:-$2}"
  case "$value" in ''|*[!0-9]*) fail "$1 muss eine ganze Zahl sein, ist aber „$value“. Korrigiere den Wert in .env." ;; esac
  [ "$value" -ge "$3" ] && [ "$value" -le "$4" ] || fail "$1 muss zwischen $3 und $4 liegen, ist aber $value. Korrigiere den Wert in .env."
  eval "$1=\$value"
}
number LOG_ROTATE_INTERVAL 3600 60 86400
number LOG_RETENTION_DAYS 7 1 90
LOG_DIR="${LOG_DIR:-/logs}"
LOG_FILE="${LOG_FILE:-access.log}"
LOG_ROTATE_PROCESS="${LOG_ROTATE_PROCESS:-traefik}"
[ -d "$LOG_DIR" ] || fail "Das Verzeichnis $LOG_DIR fehlt. Prüfe das Volume traefik-logs in compose.yaml."

rotate() {
  file="$LOG_DIR/$LOG_FILE"
  if [ -s "$file" ]; then
    stamp="$(date -u +%Y%m%dT%H%M%SZ)"
    mv "$file" "$file.$stamp"
    if pkill -USR1 -x "$LOG_ROTATE_PROCESS"; then
      echo "logrotate: $LOG_FILE gedreht nach $LOG_FILE.$stamp."
    else
      echo "logrotate: $LOG_FILE gedreht, aber kein Prozess „$LOG_ROTATE_PROCESS“ erreicht. Traefik schreibt weiter in die umbenannte Datei, bis es neu startet. Prüfe „pid: service:traefik“ in compose.yaml." >&2
    fi
  fi
  # Aufbewahrung: -mtime +N trifft Dateien, deren letzte Zeile älter als N volle Tage ist.
  find "$LOG_DIR" -maxdepth 1 -type f -name "$LOG_FILE.*" -mtime +"$((LOG_RETENTION_DAYS - 1))" -print | while read -r old; do
    rm -f -- "$old" && echo "logrotate: $(basename "$old") nach $LOG_RETENTION_DAYS Tagen entfernt."
  done
}

if [ "${LOG_ROTATE_ONCE:-0}" = 1 ]; then rotate; exit 0; fi
trap 'exit 0' TERM INT
while :; do
  sleep "$LOG_ROTATE_INTERVAL" &
  wait $! || true
  rotate
done
