#!/bin/sh
# Schreibt icecast.xml aus den Umgebungsvariablen und startet Icecast.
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
number ICECAST_MAX_SOURCES 200 1 2000
number ICECAST_QUEUE_SIZE 524288 65536 16777216
number ICECAST_BURST_SIZE 131072 0 1048576
number ICECAST_CLIENT_TIMEOUT 30 5 600
number ICECAST_SOURCE_TIMEOUT 10 2 600
number ICECAST_LOG_SIZE_KB 1048576 1024 104857600

# Werte für XML maskieren, damit Zeichen wie & oder < die Konfiguration nicht zerstören.
xml() { printf '%s' "$1" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g' -e 's/"/\&quot;/g'; }
export ICECAST_HOSTNAME_XML="$(xml "${ICECAST_HOSTNAME:-localhost}")"
export ICECAST_LOCATION_XML="$(xml "${ICECAST_LOCATION:-Origin}")"
export ICECAST_ADMIN_EMAIL_XML="$(xml "${ICECAST_ADMIN_EMAIL:-betrieb@localhost}")"
export ICECAST_SOURCE_PASSWORD_XML="$(xml "$ICECAST_SOURCE_PASSWORD")"
export ICECAST_ADMIN_PASSWORD_XML="$(xml "$ICECAST_ADMIN_PASSWORD")"

envsubst '${ICECAST_HOSTNAME_XML} ${ICECAST_LOCATION_XML} ${ICECAST_ADMIN_EMAIL_XML} ${ICECAST_SOURCE_PASSWORD_XML} ${ICECAST_ADMIN_PASSWORD_XML} ${ICECAST_MAX_CLIENTS} ${ICECAST_MAX_SOURCES} ${ICECAST_QUEUE_SIZE} ${ICECAST_BURST_SIZE} ${ICECAST_CLIENT_TIMEOUT} ${ICECAST_SOURCE_TIMEOUT} ${ICECAST_LOG_SIZE_KB}' \
  < /etc/icecast2/icecast.xml.template > /etc/icecast2/icecast.xml
chmod 600 /etc/icecast2/icecast.xml

exec icecast2 -c /etc/icecast2/icecast.xml
