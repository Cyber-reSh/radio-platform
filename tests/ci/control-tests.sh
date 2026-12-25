#!/usr/bin/env bash
# Prüft control gegen das PostgreSQL aus DATABASE_URL: Sicherheitshinweise, Container, Startbefehl, Schema, statische
# Analyse und alle Tests, einmal mit und einmal ohne Debug. Alles läuft gleichzeitig; jeder Teil hat eine eigene Datenbank,
# einen eigenen Zwischenspeicher und eigene Ablagen.
# Einstellungen (Umgebung):
#   PHPUNIT_PARTS   Teile je Durchgang, 1 bis 16 (Vorgabe: ein Teil je vier Prozessoren, höchstens 4)
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../control"
cores="$(nproc)"
parts="${PHPUNIT_PARTS:-$((cores / 4 < 1 ? 1 : cores / 4 > 4 ? 4 : cores / 4))}"
case "$parts" in ''|*[!0-9]*) echo "FEHLER: PHPUNIT_PARTS muss eine ganze Zahl von 1 bis 16 sein, angegeben ist „$parts“." >&2; exit 2 ;; esac
[ "$parts" -ge 1 ] && [ "$parts" -le 16 ] || { echo "FEHLER: PHPUNIT_PARTS muss zwischen 1 und 16 liegen, angegeben ist $parts." >&2; exit 2; }

mapfile -t files < <(find tests -name '*Test.php' | LC_ALL=C sort)
[ "${#files[@]}" -ge "$parts" ] || { echo "FEHLER: Gefunden sind ${#files[@]} Testdateien, nötig ist mindestens eine je Teil ($parts)." >&2; exit 2; }
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT

jobs=(
  # Bekannte Sicherheitslücken in den Paketen aus composer.lock lassen den Lauf scheitern (Issue 19).
  'Pakete auf Sicherheitshinweise prüfen' 'composer audit --locked --no-interaction'
  'Container prüfen' "APP_SECRET=ci-only-secret APP_CACHE_DIR=$(printf %q "$work/lint") php bin/console lint:container --env=prod"
  'Startbefehl des Abbilds (Worker-Betrieb)' 'bash docker/tests/entrypoint.test.sh'
  'Schema gegen Migrationen' "export APP_CACHE_DIR=$(printf %q "$work/schema"); php bin/console doctrine:database:create --if-not-exists && php bin/console doctrine:migrations:migrate --no-interaction && php bin/console doctrine:schema:validate"
  'Statische Analyse' 'php bin/console cache:warmup --env=dev && vendor/bin/phpstan analyse --no-progress --memory-limit=1G'
)
for part in $(seq "$parts"); do
  selected=()
  for i in "${!files[@]}"; do [ $((i % parts + 1)) -ne "$part" ] || selected+=("${files[$i]}"); done
  # Mit Debug werden zwischen zwei Anfragen mehr Dienste aufgeräumt als im Betrieb. Fehler durch Reste der vorigen
  # Anfrage zeigen sich deshalb erst ohne Debug (Issue 215).
  for debug in 1 0; do
    [ "$debug" = 1 ] && label='mit Debug' || label='wie im Betrieb (ohne Debug)'
    own="$work/$part-$debug"
    jobs+=("Tests $label, Teil $part von $parts" "$(printf 'APP_DEBUG=%s TEST_TOKEN=%s APP_CACHE_DIR=%q FALLBACK_DIR=%q SETUP_CODE_PATH=%q BACKUP_STATUS_FILE=%q EDGE_CERTIFICATE_FILE=%q EDGE_BUNDLE_FILE=%q php bin/phpunit --do-not-cache-result' \
      "$debug" "_${part}_$debug" "$own/cache" "$own/fallback" "$own/setup-code" "$own/backup/status.json" "$own/edge/edge.pem" "$own/edge/bundle.tar.gz"; printf ' %q' "${selected[@]}")")
  done
done
bash ../tests/ci/parallel.sh "${jobs[@]}"
