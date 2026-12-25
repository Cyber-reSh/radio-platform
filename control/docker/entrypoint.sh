#!/bin/sh
# Rollen des Abbilds: web (Oberfläche und API), worker (Warteschlange), recorder (Mitschnitt), migrate (Datenbank), setup-code, sonst ein Befehl.
set -eu

# Prüft eine ganze Zahl aus der Umgebung gegen ihre Grenzen und bricht mit einer lesbaren Meldung ab.
check_number() {
  name="$1"; value="$2"; max="$3"; hint="$4"
  case "$value" in
    ''|*[!0-9]*) ;;
    *) [ "${#value}" -le 7 ] && [ "$value" -le "$max" ] && return 0 ;;
  esac
  echo "$name muss eine ganze Zahl von 0 bis $max sein, ist aber „$value“. $hint" >&2
  exit 64
}

case "${1:-web}" in
  web)
    # Worker-Betrieb: PHP hält die Anwendung zwischen den Anfragen geladen, eine Anfrage kostet dann einen Bruchteil.
    workers="${CONTROL_WORKERS:-4}"
    max_requests="${CONTROL_WORKER_MAX_REQUESTS:-500}"
    check_number CONTROL_WORKERS "$workers" 64 "So viele Worker beantworten Anfragen gleichzeitig; 0 startet den klassischen Betrieb ohne Worker."
    check_number CONTROL_WORKER_MAX_REQUESTS "$max_requests" 1000000 "Nach so vielen Anfragen startet ein Worker frisch; 0 lässt ihn durchlaufen."
    if [ "$workers" -gt 0 ]; then
      export FRANKENPHP_CONFIG="worker /app/public/index.php $workers"
    else
      export FRANKENPHP_CONFIG=""
    fi
    export FRANKENPHP_LOOP_MAX="$max_requests"
    exec frankenphp run --config /etc/frankenphp/Caddyfile
    ;;
  worker)
    # Verarbeitet die Warteschlange und die wiederkehrenden Aufgaben (Live-Daten, Alarme).
    # Endet nach WORKER_TIME_LIMIT Sekunden von selbst; der Container startet dann neu und lädt frischen Code.
    exec php bin/console messenger:consume async scheduler_default \
      --time-limit="${WORKER_TIME_LIMIT:-3600}" --memory-limit="${WORKER_MEMORY_LIMIT:-256M}" --no-interaction
    ;;
  recorder)
    # Schneidet das Programm der Sender mit. Läuft ohne Zeitgrenze: Jeder Neustart verbindet sich neu mit Icecast.
    exec php bin/console app:recorder --no-interaction
    ;;
  migrate)
    php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
    php bin/console app:stats:partitions
    # Ohne GeoIP läuft alles weiter, nur Region und Netzbetreiber bleiben leer; der Worker versucht es täglich erneut.
    php bin/console app:geoip:update || echo "GeoIP-Datenbanken nicht geladen. Region und Netzbetreiber bleiben vorerst leer; der Worker versucht es täglich erneut." >&2
    ;;
  setup-code)
    exec php bin/console app:setup-code
    ;;
  *)
    exec "$@"
    ;;
esac
