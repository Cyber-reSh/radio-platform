#!/bin/sh
# Schreibt die Konfiguration aus den Umgebungsvariablen und startet Icecast. Daneben läuft der Speiser der Überbrückung
# (standby-feeder): Er ergänzt die Konfiguration um die Ausweich-Mounts und lässt Icecast sie neu lesen.
set -eu

fail() { echo "icecast: $1" >&2; exit 64; }

[ -n "${ICECAST_SOURCE_PASSWORD:-}" ] || fail "ICECAST_SOURCE_PASSWORD fehlt. Setze es in der .env des Origin-Servers; encoder nutzt dasselbe Passwort."
[ -n "${ICECAST_ADMIN_PASSWORD:-}" ] || fail "ICECAST_ADMIN_PASSWORD fehlt. Setze es in der .env des Origin-Servers; control liest damit die Hörerzahlen."

number() {
  eval "value=\${$1:-$2}"
  case "$value" in ''|*[!0-9]*) fail "$1 muss eine ganze Zahl sein, ist aber „$value“." ;; esac
  [ "$value" -ge "$3" ] && [ "$value" -le "$4" ] || fail "$1 muss zwischen $3 und $4 liegen, ist aber $value."
  export "$1=$value"
}
number ICECAST_MAX_CLIENTS 5000 1 100000
# Mit der Überbrückung belegt jeder Stream zwei Quellen: den Sender und seinen Ausweich.
number ICECAST_MAX_SOURCES 400 1 4000
number ICECAST_QUEUE_SIZE 524288 65536 16777216
number ICECAST_BURST_SIZE 131072 0 1048576
number ICECAST_CLIENT_TIMEOUT 30 5 600
number ICECAST_SOURCE_TIMEOUT 10 2 600
# Zugriffsprotokoll: Ab dieser Größe in KB dreht Icecast die Datei. Mit ICECAST_LOG_ARCHIVE=0 bleibt genau eine ältere
# Datei liegen (access.log.old), das Protokoll belegt also höchstens die doppelte Größe. Mit 1 bekommt jede gedrehte
# Datei einen Zeitstempel und bleibt, bis sie jemand entfernt.
number ICECAST_LOG_SIZE_KB 102400 1024 104857600
number ICECAST_LOG_ARCHIVE 0 0 1
# Überbrückung bei einem Neustart des Encoders: 1 startet den Speiser, 0 lässt ihn aus (Rückweg).
number ICECAST_STANDBY 1 0 1
# Pause in Sekunden, bevor ein beendeter Speiser neu startet.
number ICECAST_STANDBY_RESTART_DELAY 5 1 300

# Vorlage und Ziel der Konfiguration. Der Speiser liest dieselben beiden Pfade (STANDBY_CONFIG_BASE, STANDBY_CONFIG);
# die PID-Datei steht in der Vorlage und ist seine Vorgabe für STANDBY_ICECAST_PIDFILE.
template="${ICECAST_TEMPLATE:-/etc/icecast2/icecast.xml.template}"
export STANDBY_CONFIG_BASE="${STANDBY_CONFIG_BASE:-/etc/icecast2/icecast.base.xml}"
export STANDBY_CONFIG="${STANDBY_CONFIG:-/etc/icecast2/icecast.xml}"
[ -r "$template" ] || fail "Die Vorlage $template ist nicht lesbar (ICECAST_TEMPLATE). Im Abbild liegt sie unter /etc/icecast2/icecast.xml.template."

# Werte für XML maskieren, damit Zeichen wie & oder < die Konfiguration nicht zerstören.
xml() { printf '%s' "$1" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g' -e 's/"/\&quot;/g'; }
export ICECAST_HOSTNAME_XML="$(xml "${ICECAST_HOSTNAME:-localhost}")"
export ICECAST_LOCATION_XML="$(xml "${ICECAST_LOCATION:-Origin}")"
export ICECAST_ADMIN_EMAIL_XML="$(xml "${ICECAST_ADMIN_EMAIL:-betrieb@localhost}")"
export ICECAST_SOURCE_PASSWORD_XML="$(xml "$ICECAST_SOURCE_PASSWORD")"
export ICECAST_ADMIN_PASSWORD_XML="$(xml "$ICECAST_ADMIN_PASSWORD")"

# Die Grundfassung enthält noch keine Mounts; Icecast startet mit ihr, der Speiser schreibt die Fassung mit Mounts.
# Beide Dateien enthalten die Passwörter und sind nur für den Dienst lesbar.
(
  umask 077
  envsubst '${ICECAST_HOSTNAME_XML} ${ICECAST_LOCATION_XML} ${ICECAST_ADMIN_EMAIL_XML} ${ICECAST_SOURCE_PASSWORD_XML} ${ICECAST_ADMIN_PASSWORD_XML} ${ICECAST_MAX_CLIENTS} ${ICECAST_MAX_SOURCES} ${ICECAST_QUEUE_SIZE} ${ICECAST_BURST_SIZE} ${ICECAST_CLIENT_TIMEOUT} ${ICECAST_SOURCE_TIMEOUT} ${ICECAST_LOG_SIZE_KB} ${ICECAST_LOG_ARCHIVE}' \
    < "$template" > "$STANDBY_CONFIG_BASE"
  cp "$STANDBY_CONFIG_BASE" "$STANDBY_CONFIG"
  chmod 600 "$STANDBY_CONFIG_BASE" "$STANDBY_CONFIG"
)

# Der Speiser läuft neben Icecast und startet nach einem Absturz neu. Mit Code 64 meldet er unbrauchbare Einstellungen;
# ein neuer Versuch brächte dieselbe Meldung, deshalb bleibt er dann aus. Icecast ist der Hauptprozess: Endet er,
# endet der Container und mit ihm der Speiser.
if [ "$ICECAST_STANDBY" = 1 ]; then
  (
    while :; do
      code=0
      standby-feeder || code=$?
      if [ "$code" -eq 64 ]; then
        echo "icecast: Der Speiser der Überbrückung startet mit diesen Einstellungen nicht (Meldung darüber). Icecast läuft ohne Überbrückung weiter; korrigiere die Einstellung und starte den Container neu." >&2
        exit 0
      fi
      echo "icecast: Der Speiser der Überbrückung endete mit Code $code und startet in $ICECAST_STANDBY_RESTART_DELAY s neu." >&2
      sleep "$ICECAST_STANDBY_RESTART_DELAY"
    done
  ) &
fi

exec icecast2 -c "$STANDBY_CONFIG"
