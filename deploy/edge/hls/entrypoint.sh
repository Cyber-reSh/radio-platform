#!/bin/sh
# Start des Zwischenspeichers für HLS: prüft die Einstellungen, setzt sie in die Konfiguration von nginx ein und
# startet nginx. Die Werte kommen aus compose.yaml; der Betreiber ändert sie für alle Edge-Server über EDGE_ENV am Origin.
set -eu

fail() { echo "hls-cache: $1" >&2; exit 64; }

number() { # number NAME MIN MAX WOFÜR
  eval "value=\${$1:-}"
  case "$value" in ''|*[!0-9]*) fail "$1 muss eine ganze Zahl von $2 bis $3 sein ($4), ist aber „$value“. Ändere den Wert in EDGE_ENV am Origin." ;; esac
  [ "${#value}" -le 9 ] && [ "$value" -ge "$2" ] && [ "$value" -le "$3" ] \
    || fail "$1 muss eine ganze Zahl von $2 bis $3 sein ($4), ist aber $value. Ändere den Wert in EDGE_ENV am Origin."
}
number HLS_CACHE_MAX_MB 16 1048576 "MB Platz für Segmente"
number HLS_CACHE_KEYS_MB 1 1024 "MB Arbeitsspeicher für das Verzeichnis der Segmente"
number HLS_CACHE_INACTIVE_SECONDS 10 86400 "Sekunden, nach denen ein nicht mehr abgerufenes Segment weicht"
number HLS_CACHE_FALLBACK_SECONDS 1 3600 "Sekunden Haltedauer, wenn der Origin keine nennt"
number HLS_CACHE_LOCK_SECONDS 1 60 "Sekunden, die gleichzeitige Abrufe auf den ersten warten"
number HLS_CACHE_UPSTREAM_TIMEOUT_SECONDS 1 120 "Sekunden Wartezeit auf den Origin"
number HLS_CACHE_CONNECTIONS 64 65536 "gleichzeitige Verbindungen je Arbeitsprozess"
number HLS_CACHE_RESOLVE_SECONDS 1 300 "Sekunden, nach denen die Adresse des Wegs zum Origin neu gesucht wird"
# Namensdienst für den Weg zum Origin: ohne Angabe der des Containers (Docker trägt ihn in /etc/resolv.conf ein).
HLS_CACHE_RESOLVER="${HLS_CACHE_RESOLVER:-$(awk '$1 == "nameserver" { print $2; exit }' /etc/resolv.conf 2>/dev/null || true)}"
case "$HLS_CACHE_RESOLVER" in
  ''|*[!0-9A-Fa-f.:]*) fail "HLS_CACHE_RESOLVER muss die Adresse eines Namensdienstes sein, etwa 127.0.0.11, ist aber „$HLS_CACHE_RESOLVER“. Ändere den Wert in EDGE_ENV am Origin; leer gilt der Namensdienst des Containers." ;;
  *:*) HLS_CACHE_RESOLVER="[$HLS_CACHE_RESOLVER]" ;;
esac
export HLS_CACHE_RESOLVER
export HLS_CACHE_OPEN_FILES="$((HLS_CACHE_CONNECTIONS * 2 + 64))"
case "${HLS_CACHE_LOG_LEVEL:-}" in
  debug|info|notice|warn|error|crit) ;;
  *) fail "HLS_CACHE_LOG_LEVEL muss debug, info, notice, warn, error oder crit sein, ist aber „${HLS_CACHE_LOG_LEVEL:-}“. Ändere den Wert in EDGE_ENV am Origin." ;;
esac
case "${HLS_CACHE_UPSTREAM:-}" in
  http://*[!A-Za-z0-9.:/_-]*|http://) fail "HLS_CACHE_UPSTREAM muss eine Adresse mit http:// sein, etwa http://traefik:8001, ist aber „${HLS_CACHE_UPSTREAM:-}“." ;;
  http://*) ;;
  *) fail "HLS_CACHE_UPSTREAM muss eine Adresse mit http:// sein, etwa http://traefik:8001, ist aber „${HLS_CACHE_UPSTREAM:-}“." ;;
esac
[ -n "${HLS_SIGNING_KEY:-}" ] \
  || echo "hls-cache: HLS_SIGNING_KEY ist leer, HLS bleibt auf diesem Server aus. Der Schlüssel kommt mit den Einstellungen von control, sobald er am Origin in .env steht." >&2

# Nur die eigenen Einstellungen einsetzen; Variablen von nginx wie $uri bleiben stehen.
envsubst '${HLS_CACHE_MAX_MB} ${HLS_CACHE_KEYS_MB} ${HLS_CACHE_INACTIVE_SECONDS} ${HLS_CACHE_FALLBACK_SECONDS} ${HLS_CACHE_LOCK_SECONDS} ${HLS_CACHE_UPSTREAM_TIMEOUT_SECONDS} ${HLS_CACHE_CONNECTIONS} ${HLS_CACHE_LOG_LEVEL} ${HLS_CACHE_UPSTREAM} ${HLS_CACHE_RESOLVER} ${HLS_CACHE_RESOLVE_SECONDS} ${HLS_CACHE_OPEN_FILES}' \
  < /edge/nginx.conf.template > /tmp/nginx.conf
exec nginx -c /tmp/nginx.conf -g 'daemon off;'
