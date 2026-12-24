#!/usr/bin/env bash
# Führt mehrere Befehle gleichzeitig aus und meldet jeden, sobald er fertig ist: Name, Dauer, Ergebnis und seine Ausgabe
# am Stück. Scheitert einer, laufen die übrigen zu Ende, und das Skript endet mit 1.
#   parallel.sh <name> <befehl> [<name> <befehl> …]
# Einstellungen (Umgebung):
#   PARALLEL_LIMIT   so viele Befehle laufen höchstens gleichzeitig, 1 bis 64 (Vorgabe: alle)
set -uo pipefail
fail() { echo "FEHLER: $1" >&2; exit 2; }
[ "$#" -ge 2 ] && [ $(($# % 2)) -eq 0 ] || fail "Zu jedem Namen gehört ein Befehl. Aufruf: parallel.sh <name> <befehl> [<name> <befehl> …]"
limit="${PARALLEL_LIMIT:-$(($# / 2 > 64 ? 64 : $# / 2))}"
case "$limit" in ''|*[!0-9]*) fail "PARALLEL_LIMIT muss eine ganze Zahl von 1 bis 64 sein, angegeben ist „$limit“." ;; esac
[ "$limit" -ge 1 ] && [ "$limit" -le 64 ] || fail "PARALLEL_LIMIT muss zwischen 1 und 64 liegen, angegeben ist $limit."

logs="$(mktemp -d)"
declare -A names=() started=()
failed=()
stop() { trap - EXIT; for pid in "${!names[@]}"; do kill "$pid" 2>/dev/null; done; rm -rf "$logs"; }
trap stop EXIT
trap 'exit 143' INT TERM

finish_one() { # wartet auf den nächsten fertigen Befehl und gibt seine Ausgabe aus
  local pid code seconds
  wait -n -p pid "${!names[@]}"; code=$?
  seconds=$((SECONDS - started[$pid]))
  if [ "$code" -eq 0 ]; then
    echo "::group::OK ${names[$pid]} ($seconds s)"; cat "$logs/$pid"; echo "::endgroup::"
  else
    echo "FEHLER ${names[$pid]} ($seconds s, Code $code)"; cat "$logs/$pid"
    echo "::error::${names[$pid]} ist gescheitert (Code $code). Die Ausgabe steht im Protokoll unter „FEHLER ${names[$pid]}“."
    failed+=("${names[$pid]}")
  fi
  unset "names[$pid]" "started[$pid]"
}

while [ "$#" -gt 0 ]; do
  [ "${#names[@]}" -lt "$limit" ] || finish_one
  # Die Ausgabe landet unter der Kennung des Prozesses; BASHPID nennt sie im Kindprozess selbst.
  ( exec > "$logs/$BASHPID" 2>&1 < /dev/null; exec bash -c "$2" ) &
  names[$!]="$1"; started[$!]=$SECONDS
  shift 2
done
while [ "${#names[@]}" -gt 0 ]; do finish_one; done
[ "${#failed[@]}" -eq 0 ] || { echo "${#failed[@]} Teil(e) gescheitert: $(printf '%s; ' "${failed[@]}")"; exit 1; }
