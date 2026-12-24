#!/usr/bin/env bash
# Räumt vor und nach jedem Job den Arbeitsordner und den Ordner für temporäre Dateien dieses Runners. Dateien, die ein
# Container als root hinterlassen hat, entfernt ein Container; der Benutzer des Runners darf sie nicht löschen.
set -uo pipefail
for dir in "${GITHUB_WORKSPACE:-}" "${TMPDIR:-}"; do
  [ -n "$dir" ] && [ -d "$dir" ] || continue
  case "$dir" in "$RUNNER_HOME"/*) ;; *) echo "Übersprungen: $dir liegt außerhalb von $RUNNER_HOME."; continue ;; esac
  find "$dir" -mindepth 1 -maxdepth 1 -exec rm -rf {} + 2>/dev/null
  [ -z "$(ls -A "$dir" 2>/dev/null)" ] && continue
  docker run --rm --user 0 --entrypoint find -v "$dir:$dir" "${RUNNER_IMAGE:?}" "$dir" -mindepth 1 -maxdepth 1 -exec rm -rf {} + \
    || { echo "::error::Der Ordner $dir ließ sich nicht leeren. Prüfe auf dem Server mit runner.sh status, ob Docker läuft."; exit 1; }
done
exit 0
