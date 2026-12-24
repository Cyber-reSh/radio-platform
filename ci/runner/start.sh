#!/usr/bin/env bash
# Startet einen Runner in seinem Ordner (RUNNER_HOME). Der Ordner liegt auf dem Server unter demselben Pfad: Bindet ein Job
# Dateien in einen Container ein, sucht Docker sie dort.
set -euo pipefail
: "${RUNNER_HOME:?Der Ordner des Runners fehlt. Starte die Runner mit runner.sh up.}"
export TMPDIR="$RUNNER_HOME/tmp"
mkdir -p "$TMPDIR"
cd "$RUNNER_HOME"
# Jeder Runner braucht eigene Programme, weil er seinen Ordner daraus ableitet. Die mitgelieferten Node-Fassungen
# (externals) teilen sich alle. Ein neues Abbild bringt seine Fassung mit.
if ! cmp -s /opt/actions-runner/.image-version .image-version; then
  rm -rf bin externals
  tar -C /opt/actions-runner --exclude=./externals -c . | tar -x
  ln -s /opt/actions-runner/externals externals
fi
case "${1:-run}" in
  run) [ -f .runner ] || { echo "Dieser Runner ist noch nicht bei GitHub angemeldet. Führe runner.sh register aus." >&2; exit 1; }
       RUNNER_MANUALLY_TRAP_SIG=1 exec ./run.sh ;;
  register) shift; read -r ACTIONS_RUNNER_INPUT_TOKEN; export ACTIONS_RUNNER_INPUT_TOKEN
       exec ./config.sh --unattended --replace --no-default-labels "$@" ;;
  unregister) read -r ACTIONS_RUNNER_INPUT_TOKEN; export ACTIONS_RUNNER_INPUT_TOKEN; exec ./config.sh remove ;;
  *) echo "Unbekannter Aufruf „$1“. Möglich sind: run, register, unregister" >&2; exit 2 ;;
esac
