#!/usr/bin/env bash
# Wertet `cargo audit --json` aus (im Ordner mit Cargo.lock aufrufen): Sicherheitshinweise blockieren, ein nicht
# erreichbares Hinweisverzeichnis warnt nur. Der Rückgabewert von cargo audit allein unterscheidet beides nicht.
set -uo pipefail

errors="$(mktemp)"
trap 'rm -f "$errors"' EXIT
out="$(cargo audit --json 2>"$errors")"

if printf '%s' "$out" | jq -e '.vulnerabilities | has("count")' >/dev/null 2>&1; then
  count="$(printf '%s' "$out" | jq '.vulnerabilities.count')"
  packages="$(printf '%s' "$out" | jq '.lockfile["dependency-count"] // 0')"
  if [ "$count" -gt 0 ]; then
    printf '%s' "$out" | jq -r '.vulnerabilities.list[] | "  \(.package.name) \(.package.version): \(.advisory.id) \(.advisory.title)"'
    echo "::error::cargo audit meldet $count Sicherheitshinweis(e) in den Rust-Paketen. Hebe die genannten Pakete an (cargo update -p <paket>) und lass die CI neu laufen."
    exit 1
  fi
  echo "cargo audit: keine Sicherheitshinweise in $packages Paketen."
  exit 0
fi

if grep -qiE "couldn't fetch|failed to fetch|error sending request|timed out|network|could not resolve|connection" "$errors"; then
  echo "::warning::cargo audit konnte das Hinweisverzeichnis nicht laden; die Prüfung fiel für diesen Lauf aus: $(tail -n 1 "$errors")"
  exit 0
fi
echo "::error::cargo audit lieferte keine auswertbare Ausgabe: $(tail -n 3 "$errors" | tr '\n' ' ')Prüfe, ob Cargo.lock im Ordner liegt und cargo-audit installiert ist."
exit 1
