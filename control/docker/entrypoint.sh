#!/bin/sh
# Rollen des Abbilds: web (Oberfläche und API), worker (Warteschlange), migrate (Datenbank), setup-code, sonst ein Befehl.
set -eu

case "${1:-web}" in
  web)
    exec frankenphp run --config /etc/frankenphp/Caddyfile
    ;;
  worker)
    # Verarbeitet die Warteschlange und die wiederkehrenden Aufgaben (Live-Daten, Alarme).
    # Endet nach WORKER_TIME_LIMIT Sekunden von selbst; der Container startet dann neu und lädt frischen Code.
    exec php bin/console messenger:consume async scheduler_default \
      --time-limit="${WORKER_TIME_LIMIT:-3600}" --memory-limit="${WORKER_MEMORY_LIMIT:-256M}" --no-interaction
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
