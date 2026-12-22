#!/usr/bin/env bash
# Prüft tests/guards/cargo-audit.sh mit einer Attrappe für cargo: Fund blockiert, Ausfall des Verzeichnisses warnt,
# unbrauchbare Ausgabe blockiert.
set -uo pipefail

script="$(cd "$(dirname "$0")" && pwd)/guards/cargo-audit.sh"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
failures=0
report() { if [ "$1" -eq 0 ]; then echo "ok   $2"; else echo "FEHL $2${3:+: $3}"; failures=$((failures + 1)); fi; }

fake() { # fake STDOUT STDERR EXIT
  printf '#!/usr/bin/env bash\nprintf "%%s" %q\nprintf "%%s\\n" %q >&2\nexit %d\n' "$1" "$2" "$3" > "$work/cargo"
  chmod +x "$work/cargo"
}
run() { PATH="$work:$PATH" bash "$script" 2>&1; }

fake '{"lockfile":{"dependency-count":154},"vulnerabilities":{"found":false,"count":0,"list":[]}}' '' 0
out="$(run)"; rc=$?
[ "$rc" -eq 0 ] && printf '%s' "$out" | grep -q 'keine Sicherheitshinweise in 154 Paketen'
report $? "ohne fund läuft die prüfung durch" "$out"

fake '{"lockfile":{"dependency-count":154},"vulnerabilities":{"found":true,"count":1,"list":[{"package":{"name":"h2","version":"0.4.1"},"advisory":{"id":"RUSTSEC-2099-0001","title":"Beispiel"}}]}}' '' 1
out="$(run)"; rc=$?
[ "$rc" -eq 1 ] && printf '%s' "$out" | grep -q 'h2 0.4.1: RUSTSEC-2099-0001 Beispiel' && printf '%s' "$out" | grep -q '::error::cargo audit meldet 1 Sicherheitshinweis'
report $? "ein fund blockiert und nennt paket und hinweis" "$out"

fake '' "error: couldn't fetch advisory database: error sending request" 1
out="$(run)"; rc=$?
[ "$rc" -eq 0 ] && printf '%s' "$out" | grep -q '::warning::cargo audit konnte das Hinweisverzeichnis nicht laden'
report $? "ein ausfall des verzeichnisses warnt und blockiert nicht" "$out"

fake '' 'error: not found: Couldn'"'"'t load Cargo.lock' 1
out="$(run)"; rc=$?
[ "$rc" -eq 1 ] && printf '%s' "$out" | grep -q 'keine auswertbare Ausgabe'
report $? "fehlende Cargo.lock blockiert" "$out"

[ "$failures" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; }
