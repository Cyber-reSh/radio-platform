#!/usr/bin/env bash
# Prüft bin/write-version: Marke und Platzhalter werden gesetzt, die Beschreibung des Platzhalters bleibt über beliebig viele Läufe erhalten.
set -uo pipefail

script="$(cd "$(dirname "$0")/.." && pwd)/bin/write-version"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
failures=0

ok() { echo "ok   $1"; }
fail() { echo "FEHL $1"; failures=$((failures + 1)); }

mkdir -p "$work/docs"
cat > "$work/README.md" <<'README'
Aktuelle Version: <!--version-->0.1.0<!--/version-->

Der Pull Request schreibt den Platzhalter @@VERSION@@ in den Text. <!--keep-->
Im Text steht seit @@VERSION@@ eine neue Funktion.
README
printf 'Seit @@VERSION@@ gilt das.\n' > "$work/docs/anleitung.md"
echo 0.1.0 > "$work/VERSION"

bash "$script" 0.12.3 "$work" || fail "erster Lauf bricht ab"
[[ "$(cat "$work/VERSION")" == "0.12.3" ]] && ok "VERSION gesetzt" || fail "VERSION"
grep -q 'Aktuelle Version: <!--version-->0.12.3<!--/version-->' "$work/README.md" && ok "Marke gesetzt" || fail "Marke"
grep -q 'Im Text steht seit 0.12.3 eine' "$work/README.md" && ok "Platzhalter in README ersetzt" || fail "Platzhalter README"
grep -q 'Seit 0.12.3 gilt' "$work/docs/anleitung.md" && ok "Platzhalter in docs ersetzt" || fail "Platzhalter docs"
grep -q 'Platzhalter @@VERSION@@ in den Text' "$work/README.md" && ok "Zeile mit Marke bleibt unberührt" || fail "Beschreibung ersetzt"

bash "$script" 1.0.0 "$work" || fail "zweiter Lauf bricht ab"
grep -q 'Aktuelle Version: <!--version-->1.0.0<!--/version-->' "$work/README.md" && ok "Marke beim zweiten Lauf neu gesetzt" || fail "Marke zweiter Lauf"
grep -q 'Platzhalter @@VERSION@@ in den Text' "$work/README.md" && ok "Beschreibung nach zwei Läufen erhalten" || fail "Beschreibung zweiter Lauf"

if bash "$script" "zwölf" "$work" 2>/dev/null; then fail "ungültige Version wird akzeptiert"; else ok "ungültige Version abgelehnt"; fi

[[ $failures -eq 0 ]] && echo "Alle Prüfungen bestanden." || { echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; }
