#!/usr/bin/env bash
# Prüft bin/next-version: die Rechnung, mit der die CI beim Merge die nächste Version vergibt.
set -uo pipefail

script="$(cd "$(dirname "$0")/.." && pwd)/bin/next-version"
failures=0

check() {
  local version="$1" labels="$2" expected="$3" actual
  actual="$(bash "$script" "$version" "$labels" 2>&1)"
  if [[ "$actual" == "$expected" ]]; then
    echo "ok   $version + [$labels] -> $actual"
  else
    echo "FEHL $version + [$labels]: erwartet $expected, bekommen $actual"
    failures=$((failures + 1))
  fi
}

fails() {
  local version="$1" labels="$2" output
  if output="$(bash "$script" "$version" "$labels" 2>&1)"; then
    echo "FEHL $version: erwartet Abbruch, bekommen $output"
    failures=$((failures + 1))
  elif [[ "$output" != *"MAJOR.MINOR.PATCH"* ]]; then
    echo "FEHL $version: Meldung nennt die Form nicht: $output"
    failures=$((failures + 1))
  else
    echo "ok   $version wird abgelehnt"
  fi
}

check "0.0.0" ""              "0.0.1"
check "0.4.2" "minor"         "0.5.0"
check "0.4.2" "patch,major"   "1.0.0"
check "1.2.3" "Minor, docs"   "1.3.0"
check "0.99.99" "patch"       "0.99.100"
fails "1.2"   ""

if (( failures > 0 )); then
  echo "$failures Prüfung(en) fehlgeschlagen."
  exit 1
fi
echo "Alle Prüfungen bestanden."
