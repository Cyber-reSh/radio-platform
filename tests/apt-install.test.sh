#!/usr/bin/env bash
# Prüft tests/ci/apt-install.sh mit Attrappen für apt-get und sudo: Ein Versuch, der die Zeitgrenze reißt, wird
# abgebrochen und wiederholt; nach dem letzten Versuch nennt die Meldung Ursache und nächsten Schritt; Grenzen der
# Einstellungen und fehlende Pakete brechen mit einer Meldung ab.
set -uo pipefail

script="$(cd "$(dirname "$0")" && pwd)/ci/apt-install.sh"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
failures=0
report() { if [ "$1" -eq 0 ]; then echo "ok   $2"; else echo "FEHL $2${3:+: $3}"; failures=$((failures + 1)); fi; }

mkdir -p "$work/bin"
# sudo reicht den Befehl durch; apt-get schreibt jeden Aufruf mit und verhält sich nach der Datei „plan“:
# je Aufruf von „install“ eine Zeile mit „ok“, „fail“ oder „slow“.
printf '#!/usr/bin/env bash\nexec "$@"\n' > "$work/bin/sudo"
cat > "$work/bin/apt-get" <<'STUB'
#!/usr/bin/env bash
echo "$*" >> "$APT_STUB_DIR/calls"
case " $* " in *" install "*) ;; *) exit 0 ;; esac
step="$(head -n 1 "$APT_STUB_DIR/plan" 2>/dev/null)"; sed -i '1d' "$APT_STUB_DIR/plan" 2>/dev/null
case "$step" in
  slow) exec sleep 30 ;;
  fail) echo "E: Unable to fetch some archives" >&2; exit 100 ;;
esac
exit 0
STUB
chmod +x "$work/bin/sudo" "$work/bin/apt-get"
run() { (cd "$work" && : > calls && APT_STUB_DIR="$work" PATH="$work/bin:$PATH" bash "$script" "$@" 2>&1); }
plan() { printf '%s\n' "$@" > "$work/plan"; }

plan ok
out="$(run ffmpeg jq)"; rc=$?
[ "$rc" -eq 0 ] && grep -q '^update' "$work/calls" && grep -q 'install .*--no-install-recommends ffmpeg jq$' "$work/calls" && [ "$(grep -c install "$work/calls")" -eq 1 ]
report $? "der erste versuch gelingt: update, dann install mit allen paketen, ohne wiederholung" "$out"

plan slow ok
out="$(APT_INSTALL_TIMEOUT_SECONDS=2 run ffmpeg)"; rc=$?
[ "$rc" -eq 0 ] && [ "$(grep -c install "$work/calls")" -eq 2 ] && printf '%s' "$out" | grep -q 'Versuch 1 von 3' && printf '%s' "$out" | grep -q 'Zeitgrenze von 2 s'
report $? "ein versuch über der zeitgrenze wird abgebrochen und wiederholt" "$out"

plan fail fail
out="$(APT_INSTALL_ATTEMPTS=2 run ffmpeg)"; rc=$?
[ "$rc" -eq 1 ] && [ "$(grep -c install "$work/calls")" -eq 2 ] && printf '%s' "$out" | grep -q 'FEHLER' && printf '%s' "$out" | grep -q 'ffmpeg' \
  && printf '%s' "$out" | grep -q '2 Versuchen' && printf '%s' "$out" | grep -q 'Code 100' && printf '%s' "$out" | grep -q 'Paketspiegel' && printf '%s' "$out" | grep -q 'neu'
report $? "nach dem letzten versuch nennt die meldung pakete, versuche, ursache und nächsten schritt" "$out"

plan ok
out="$(APT_INSTALL_ATTEMPTS=0 run ffmpeg)"; rc=$?
[ "$rc" -eq 2 ] && printf '%s' "$out" | grep -q 'APT_INSTALL_ATTEMPTS' && [ ! -s "$work/calls" ]
report $? "eine zahl der versuche außerhalb der grenzen bricht vor dem ersten aufruf ab" "$out"

out="$(APT_INSTALL_TIMEOUT_SECONDS=abc run ffmpeg)"; rc=$?
[ "$rc" -eq 2 ] && printf '%s' "$out" | grep -q 'APT_INSTALL_TIMEOUT_SECONDS'
report $? "eine zeitgrenze, die keine zahl ist, bricht mit einer meldung ab" "$out"

out="$(run)"; rc=$?
[ "$rc" -eq 2 ] && printf '%s' "$out" | grep -q 'Paket'
report $? "ohne paket meldet das skript, was fehlt" "$out"

[ "$failures" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; }
