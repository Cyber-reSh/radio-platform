#!/usr/bin/env bash
# Prüft bin/content-id: die Kennung, an der images.yml erkennt, ob ein Abbild aus unverändertem Inhalt entsteht.
set -uo pipefail

script="$(cd "$(dirname "$0")/.." && pwd)/bin/content-id"
failures=0
report() { if [ "$1" -eq 0 ]; then echo "ok   $2"; else echo "FEHL $2${3:+: $3}"; failures=$((failures + 1)); fi; }

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
repo="$work/repo"
mkdir -p "$repo/icecast" "$repo/services/feeder" "$repo/control"
cd "$repo" || exit 1
git init -q .
commit() { git add -A && git -c user.name=test -c user.email=test@example.invalid commit -q -m "$1"; }
echo 'FROM debian' > icecast/Dockerfile
echo 'fn main() {}' > services/feeder/main.rs
echo '<?php' > control/index.php
echo '**/target' > .dockerignore
commit Start
id() { bash "$script" "$@" 2>&1; }

first="$(id linux/amd64 icecast services .dockerignore)"
[[ "$first" =~ ^[0-9a-f]{20}$ ]]
report $? "die kennung hat 20 hex-zeichen" "$first"
[ "$(id linux/amd64 icecast services .dockerignore)" = "$first" ]
report $? "gleicher stand, gleiche kennung"
[ "$(id linux/amd64 .dockerignore services/ icecast)" = "$first" ]
report $? "reihenfolge der pfade und ein schrägstrich am ende ändern nichts"
[ "$(id linux/amd64 icecast services icecast .dockerignore)" = "$first" ]
report $? "ein doppelt genannter pfad ändert nichts"

echo '// Kommentar' >> control/index.php; commit "Nur control"
[ "$(id linux/amd64 icecast services .dockerignore)" = "$first" ]
report $? "eine änderung außerhalb der pfade lässt die kennung stehen"

echo 'ungespeichert' >> services/feeder/main.rs
[ "$(id linux/amd64 icecast services .dockerignore)" = "$first" ]
report $? "änderungen außerhalb des commits zählen nicht"
git checkout -q -- services/feeder/main.rs

echo '// neu' >> services/feeder/main.rs; commit "Dienst geändert"
second="$(id linux/amd64 icecast services .dockerignore)"
[[ "$second" =~ ^[0-9a-f]{20}$ ]] && [ "$second" != "$first" ]
report $? "eine änderung in einem pfad ändert die kennung" "$first $second"

# Beides: Unter Linux zählt das Recht der Datei, unter Windows führt Git es nur im Index.
chmod +x icecast/Dockerfile; git add icecast/Dockerfile; git update-index --chmod=+x icecast/Dockerfile
git -c user.name=test -c user.email=test@example.invalid commit -q -m "Dateirecht geändert"
third="$(id linux/amd64 icecast services .dockerignore)"
[ "$third" != "$second" ]
report $? "ein geändertes dateirecht ändert die kennung" "$second $third"

echo 'node_modules' >> .dockerignore; commit "Ausschlussliste geändert"
fourth="$(id linux/amd64 icecast services .dockerignore)"
[ "$fourth" != "$third" ]
report $? "eine geänderte einzelne datei ändert die kennung" "$third $fourth"

[ "$(id linux/amd64,linux/arm64 icecast services .dockerignore)" != "$fourth" ]
report $? "ein anderer zusatz (plattformen) ändert die kennung"
[ "$(id linux/amd64 icecast services)" != "$fourth" ]
report $? "eine andere liste von pfaden ändert die kennung"

out="$(id linux/amd64 icecast gibtesnicht)"; rc=$?
[ $rc -ne 0 ] && [[ "$out" == *"Der Pfad „gibtesnicht“ steht nicht im Commit HEAD"* ]]
report $? "ein unbekannter pfad bricht mit meldung ab" "$out"
out="$(id linux/amd64)"; rc=$?
[ $rc -eq 64 ] && [[ "$out" == *"Nutzung: bin/content-id"* ]]
report $? "ohne pfad erklärt das skript die nutzung" "$rc $out"
out="$(cd "$work" && GIT_CEILING_DIRECTORIES="$work" bash "$script" linux/amd64 icecast 2>&1)"; rc=$?
[ $rc -ne 0 ] && [[ "$out" == *"braucht ein Git-Repository"* ]]
report $? "außerhalb eines repositorys bricht das skript mit meldung ab" "$out"

# Die Pfade aus images.yml stehen im Repository: Ein Tippfehler dort bräche sonst erst den Bau der nächsten Version ab.
root="$(cd "$(dirname "$script")/.." && pwd)"
lists=0
while read -r paths; do
  lists=$((lists + 1))
  # shellcheck disable=SC2086 # Die Liste ist durch Leerzeichen getrennt, wie images.yml sie liest.
  out="$(cd "$root" && bash "$script" probe $paths 2>&1)"; rc=$?
  [ $rc -eq 0 ] && [[ "$out" =~ ^[0-9a-f]{20}$ ]]
  report $? "die pfade aus images.yml stehen im repository: $paths" "$out"
done < <(sed -n 's/^ *content: *//p' "$root/.github/workflows/images.yml")
[ "$lists" -ge 1 ]
report $? "images.yml nennt mindestens eine liste von pfaden" "$lists"

if [ "$failures" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; fi
