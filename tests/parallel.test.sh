#!/usr/bin/env bash
# Prüft tests/ci/parallel.sh: gleichzeitiger Lauf, vollständige Ausgabe je Teil, Ergebnis bei Fehlern, Obergrenze, Eingaben.
set -uo pipefail
script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/ci/parallel.sh"
failures=0
report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; failures=$((failures + 1)); fi; }

begin=$SECONDS
out="$(bash "$script" eins 'sleep 2; echo A1; echo A2 >&2' zwei 'sleep 2; echo B1' drei 'sleep 2; echo C1')"; code=$?
[ "$code" -eq 0 ] && [ $((SECONDS - begin)) -lt 5 ]; report $? "drei Teile laufen gleichzeitig" "Code $code, $((SECONDS - begin)) s"
[[ "$out" == *"OK eins"*$'\n'A1$'\n'A2$'\n'* && "$out" == *B1* && "$out" == *C1* ]]; report $? "jede Ausgabe steht am Stück bei ihrem Teil" "$out"

out="$(bash "$script" gut 'echo fertig' schlecht 'echo Grund; exit 7' spaet 'sleep 1; echo lief zu Ende')"; code=$?
[ "$code" -eq 1 ] && [[ "$out" == *"FEHLER schlecht"*"Code 7"*Grund* && "$out" == *"lief zu Ende"* && "$out" == *"1 Teil(e) gescheitert: schlecht"* ]]
report $? "ein gescheiterter Teil wird genannt, die anderen laufen zu Ende" "Code $code: $out"

dir="$(mktemp -d)"; count="echo x >> $dir/on; [ \$(wc -l < $dir/on) -le \$((\$(cat $dir/off 2>/dev/null | wc -l) + 2)) ] || touch $dir/over; sleep 0.3; echo x >> $dir/off"
PARALLEL_LIMIT=2 bash "$script" a "$count" b "$count" c "$count" d "$count" e "$count" > /dev/null; code=$?
[ "$code" -eq 0 ] && [ ! -e "$dir/over" ] && [ "$(wc -l < "$dir/off")" -eq 5 ]; report $? "PARALLEL_LIMIT=2 lässt höchstens zwei gleichzeitig laufen"
rm -rf "$dir"

for limit in 0 65 viele; do
  out="$(PARALLEL_LIMIT="$limit" bash "$script" a true 2>&1)"; [ $? -eq 2 ] && [[ "$out" == *PARALLEL_LIMIT* ]]; report $? "PARALLEL_LIMIT=$limit wird mit Hinweis abgewiesen" "$out"
done
out="$(bash "$script" nur-name 2>&1)"; [ $? -eq 2 ] && [[ "$out" == *"gehört ein Befehl"* ]]; report $? "ein Name ohne Befehl wird abgewiesen" "$out"

[ "$failures" -eq 0 ] || { echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; }
echo "Alle Prüfungen bestanden."
