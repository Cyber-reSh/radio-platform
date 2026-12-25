#!/bin/sh
# Start von Icecast auf einem Edge-Server: schreibt die Konfiguration aus den Umgebungsvariablen und startet Icecast als
# Relay des Origin. Das Abbild ist dasselbe wie am Origin; dessen Speiser der Überbrückung läuft hier nicht, weil die
# Streams fertig vom Origin kommen.
set -eu

fail() { echo "icecast (Edge): $1" >&2; exit 64; }

for name in ICECAST_SOURCE_PASSWORD ICECAST_ADMIN_PASSWORD RELAY_MASTER_HOST; do
  eval "value=\${$name:-}"
  [ -n "$value" ] || fail "$name fehlt. setup.sh schreibt den Wert nach .env.local; starte den Server mit „sh setup.sh start“."
done
case "$RELAY_MASTER_HOST" in *[!A-Za-z0-9.-]*) fail "RELAY_MASTER_HOST darf nur Buchstaben, Ziffern, Punkte und Bindestriche enthalten, ist aber „$RELAY_MASTER_HOST“." ;; esac

number() {
  eval "value=\${$1:-$2}"
  case "$value" in ''|*[!0-9]*) fail "$1 muss eine ganze Zahl sein, ist aber „$value“. Der Betreiber setzt den Wert über EDGE_ENV am Origin." ;; esac
  [ "$value" -ge "$3" ] && [ "$value" -le "$4" ] || fail "$1 muss zwischen $3 und $4 liegen, ist aber $value. Der Betreiber setzt den Wert über EDGE_ENV am Origin."
  export "$1=$value"
}
number ICECAST_MAX_CLIENTS 20000 1 200000
number ICECAST_MAX_SOURCES 400 1 4000
number ICECAST_QUEUE_SIZE 524288 65536 16777216
number ICECAST_BURST_SIZE 131072 0 1048576
number ICECAST_CLIENT_TIMEOUT 30 5 600
number ICECAST_SOURCE_TIMEOUT 10 2 600
number ICECAST_LOG_SIZE_KB 102400 1024 104857600
number ICECAST_LOG_ARCHIVE 0 0 1
number RELAY_MASTER_PORT 8001 1 65535
number RELAY_UPDATE_SECONDS 15 2 3600
number RELAY_ON_DEMAND 0 0 1

template="${ICECAST_TEMPLATE:-/edge/icecast.xml.template}"
config="${ICECAST_CONFIG:-/etc/icecast2/icecast.xml}"
[ -r "$template" ] || fail "Die Vorlage $template ist nicht lesbar (ICECAST_TEMPLATE). Sie gehört zum Paket des Edge-Servers; hole es mit „sh setup.sh start“ neu."

# Werte für XML maskieren, damit Zeichen wie & oder < die Konfiguration nicht zerstören.
xml() { printf '%s' "$1" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g' -e 's/"/\&quot;/g'; }
export ICECAST_HOSTNAME_XML="$(xml "${ICECAST_HOSTNAME:-localhost}")"
export ICECAST_LOCATION_XML="$(xml "${ICECAST_LOCATION:-Edge}")"
export ICECAST_ADMIN_EMAIL_XML="$(xml "${ICECAST_ADMIN_EMAIL:-betrieb@localhost}")"
export ICECAST_SOURCE_PASSWORD_XML="$(xml "$ICECAST_SOURCE_PASSWORD")"
export ICECAST_ADMIN_PASSWORD_XML="$(xml "$ICECAST_ADMIN_PASSWORD")"

# Die Datei enthält die Passwörter und ist nur für den Dienst lesbar.
(
  umask 077
  envsubst '${ICECAST_HOSTNAME_XML} ${ICECAST_LOCATION_XML} ${ICECAST_ADMIN_EMAIL_XML} ${ICECAST_SOURCE_PASSWORD_XML} ${ICECAST_ADMIN_PASSWORD_XML} ${ICECAST_MAX_CLIENTS} ${ICECAST_MAX_SOURCES} ${ICECAST_QUEUE_SIZE} ${ICECAST_BURST_SIZE} ${ICECAST_CLIENT_TIMEOUT} ${ICECAST_SOURCE_TIMEOUT} ${ICECAST_LOG_SIZE_KB} ${ICECAST_LOG_ARCHIVE} ${RELAY_MASTER_HOST} ${RELAY_MASTER_PORT} ${RELAY_UPDATE_SECONDS} ${RELAY_ON_DEMAND}' \
    < "$template" > "$config"
)

exec icecast2 -c "$config"
