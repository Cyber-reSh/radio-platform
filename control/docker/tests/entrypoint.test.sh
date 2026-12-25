#!/usr/bin/env bash
# Prüft den Startbefehl des control-Abbilds mit einer Attrappe für frankenphp: Worker-Betrieb als Vorgabe,
# klassischer Betrieb als Rückweg, andere Werte, verständliche Meldungen bei ungültigen Werten.
set -u
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENTRYPOINT="$HERE/../entrypoint.sh"
CADDYFILE="$HERE/../Caddyfile"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
failed=0

report() {
  if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2"; [ -n "${3:-}" ] && echo "   $3"; failed=1; fi
}

# Die Attrappe zeigt, womit frankenphp gestartet würde.
mkdir -p "$WORK/bin"
cat > "$WORK/bin/frankenphp" <<'FAKE'
#!/bin/sh
echo "args=$*"
echo "config=${FRANKENPHP_CONFIG-unset}"
echo "loop=${FRANKENPHP_LOOP_MAX-unset}"
FAKE
chmod +x "$WORK/bin/frankenphp"

start() { env -i PATH="$WORK/bin:$PATH" "$@" sh "$ENTRYPOINT" web 2>&1; }

out="$(start)"; rc=$?
[ "$rc" -eq 0 ] && printf '%s\n' "$out" | grep -qx 'config=worker /app/public/index.php 4' && printf '%s\n' "$out" | grep -qx 'loop=500'
report $? "ohne angabe: worker-betrieb mit 4 workern, neustart nach 500 anfragen" "$out"
printf '%s\n' "$out" | grep -qx 'args=run --config /etc/frankenphp/Caddyfile'
report $? "frankenphp startet mit dem caddyfile des abbilds" "$out"

out="$(start CONTROL_WORKERS=12 CONTROL_WORKER_MAX_REQUESTS=2000)"; rc=$?
[ "$rc" -eq 0 ] && printf '%s\n' "$out" | grep -qx 'config=worker /app/public/index.php 12' && printf '%s\n' "$out" | grep -qx 'loop=2000'
report $? "andere werte für worker und neustart gelten" "$out"

out="$(start CONTROL_WORKERS=0)"; rc=$?
[ "$rc" -eq 0 ] && printf '%s\n' "$out" | grep -qx 'config='
report $? "CONTROL_WORKERS=0 startet den klassischen betrieb (rückweg)" "$out"

out="$(start CONTROL_WORKER_MAX_REQUESTS=0)"; rc=$?
[ "$rc" -eq 0 ] && printf '%s\n' "$out" | grep -qx 'loop=0'
report $? "CONTROL_WORKER_MAX_REQUESTS=0 lässt die worker ohne neustart laufen" "$out"

for value in viel -1 65 4.5; do
  out="$(start CONTROL_WORKERS="$value")"; rc=$?
  [ "$rc" -ne 0 ] && printf '%s' "$out" | grep -q 'CONTROL_WORKERS muss eine ganze Zahl von 0 bis 64 sein' && printf '%s' "$out" | grep -qF "„$value“" && ! printf '%s' "$out" | grep -q '^args='
  report $? "CONTROL_WORKERS=„$value“ wird erklärt, frankenphp startet nicht" "$out"
done
for value in oft -5 1000001; do
  out="$(start CONTROL_WORKER_MAX_REQUESTS="$value")"; rc=$?
  [ "$rc" -ne 0 ] && printf '%s' "$out" | grep -q 'CONTROL_WORKER_MAX_REQUESTS muss eine ganze Zahl von 0 bis 1000000 sein' && printf '%s' "$out" | grep -qF "„$value“" && ! printf '%s' "$out" | grep -q '^args='
  report $? "CONTROL_WORKER_MAX_REQUESTS=„$value“ wird erklärt, frankenphp startet nicht" "$out"
done

# Der Mitschnitt läuft als eigener Befehl; PHP ersetzt die Shell, damit das Signal zum Beenden bei ihm ankommt.
printf '#!/bin/sh\necho "php $*"\n' > "$WORK/bin/php"; chmod +x "$WORK/bin/php"
out="$(env -i PATH="$WORK/bin:$PATH" sh "$ENTRYPOINT" recorder 2>&1)"
[ "$out" = 'php bin/console app:recorder --no-interaction' ]
report $? "die rolle recorder startet den mitschnitt" "$out"

# Das Caddyfile nimmt die Einstellung an der Stelle auf, an der FrankenPHP sie erwartet.
tr -d '\n\t ' < "$CADDYFILE" | grep -qF 'frankenphp{{$FRANKENPHP_CONFIG}}'
report $? "das caddyfile setzt FRANKENPHP_CONFIG in den frankenphp-block"

if [ "$failed" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "Mindestens eine Prüfung ist fehlgeschlagen."; exit 1; fi
