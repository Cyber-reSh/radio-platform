#!/usr/bin/env bash
# Prüft tests/guards/no-early-exit-pipe.sh an eigenen Skripten: printf und echo vor „grep -q“ blockieren mit Datei und
# Zeile; Here-Strings, Kommentare, grep ohne -q und Skripte ohne pipefail laufen durch; die Befehle sind einstellbar.
set -uo pipefail

script="$(cd "$(dirname "$0")" && pwd)/guards/no-early-exit-pipe.sh"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
failures=0
report() { if [ "$1" -eq 0 ]; then echo "ok   $2"; else echo "FEHL $2${3:+: $3}"; failures=$((failures + 1)); fi; }
run() { (cd "$work" && bash "$script" "$@" 2>&1); }

cat > "$work/good.sh" <<'SH'
set -euo pipefail
# Früher: printf '%s' "$out" | grep -q treffer
grep -q treffer <<< "$out"
printf '%s' "$out" | grep treffer
printf '%s' "$out" || grep -q treffer datei
sed -n 1p datei | grep -q treffer
SH
out="$(run good.sh)"; rc=$?
[ "$rc" -eq 0 ] && grep -q '1 Skripten' <<< "$out"
report $? "here-string, kommentar, grep ohne -q und ein oder laufen durch" "$out"

# Das @ steht für die Pipe, sonst fände der Wächter diese Beispiele beim Lauf über das ganze Repository.
sed 's/ @ / | /' > "$work/bad.sh" <<'SH'
set -uo pipefail
printf '%s' "$out" @ grep -q treffer
[ "$rc" -eq 0 ] && ! echo "$out" @ grep -E -qx 'treffer'
printf '%s\n' "$(ls || true)" @ grep -Fq treffer
SH
out="$(run bad.sh)"; rc=$?
[ "$rc" -eq 1 ] && grep -q 'bad.sh:2:' <<< "$out" && grep -q 'bad.sh:3:' <<< "$out" && grep -q 'bad.sh:4:' <<< "$out" && grep -qF '<<< "$text"' <<< "$out"
report $? "printf und echo vor grep -q blockieren mit datei, zeile und der sicheren form" "$out"

sed 's/^set .*/set -u/' "$work/bad.sh" > "$work/plain.sh"
out="$(run plain.sh)"; rc=$?
[ "$rc" -eq 0 ]
report $? "ohne pipefail zählt der code von grep, das skript läuft durch" "$out"

out="$(EARLY_EXIT_PIPE_COMMANDS='sed' run good.sh)"; rc=$?
[ "$rc" -eq 1 ] && grep -q 'good.sh:6:' <<< "$out"
report $? "ein anderer befehl aus der einstellung blockiert ebenfalls" "$out"

out="$(EARLY_EXIT_PIPE_COMMANDS='printf|x' run good.sh)"; rc=$?
[ "$rc" -eq 2 ] && grep -q 'EARLY_EXIT_PIPE_COMMANDS' <<< "$out"
report $? "eine ungültige einstellung bricht mit einer meldung ab" "$out"

out="$(cd "$work" && git init -q . && bash "$script" 2>&1)"; rc=$?
[ "$rc" -eq 1 ] && grep -q 'Kein Shell-Skript gefunden' <<< "$out"
report $? "ohne skript meldet der wächter, dass er nichts geprüft hätte" "$out"

[ "$failures" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; }
