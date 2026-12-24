#!/usr/bin/env bash
# Wächter: Kein Workflow darf das Encoder-Abbild hochladen. Es enthält FDK-AAC, und ein Paket, das ein öffentliches
# Repository mit dem GITHUB_TOKEN hochlädt, ist für alle abrufbar. Der Encoder entsteht auf dem Server (deploy.sh).
#   encoder-not-published.sh [ordner]   prüft alle *.yml im Ordner (Vorgabe: .github/workflows)
# Ein Workflow fällt auf, wenn er den Encoder baut oder nennt (encoder/Dockerfile, context: encoder, ein Name mit
# /radio-platform-encoder, die Abbilder aus tests/ci/images.hcl) und zugleich etwas hochlädt (push: true, push=true, --push,
# type=registry oder docker push). Kommentarzeilen zählen nicht.
set -uo pipefail
dir="${1:-.github/workflows}"
found=0
shopt -s nullglob
files=("$dir"/*.yml "$dir"/*.yaml)
[ "${#files[@]}" -gt 0 ] || { echo "FEHLER: In $dir liegen keine Workflows. Gib den Ordner mit den Workflows an."; exit 2; }
for file in "${files[@]}"; do
  code="$(grep -vE '^[[:space:]]*#' "$file")"
  if grep -Eq 'encoder/Dockerfile|/radio-platform-encoder|tests/ci/images\.hcl|context:[[:space:]]*(\./)?encoder/?[[:space:]]*$' <<< "$code" \
    && grep -Eq 'push:[[:space:]]*true|push=true|--push|type=registry|docker[[:space:]]+(image[[:space:]]+)?push' <<< "$code"; then
    echo "FEHLER: $file baut den Encoder und lädt Abbilder hoch. Das Encoder-Abbild enthält FDK-AAC und darf nicht in eine Registry. Baue ihn dort nur mit load: true, ausgeliefert wird er über deploy.sh auf dem Server."
    found=1
  fi
done
[ "$found" -eq 0 ] && echo "OK kein Workflow lädt das Encoder-Abbild hoch (${#files[@]} Dateien geprüft)"
exit "$found"
