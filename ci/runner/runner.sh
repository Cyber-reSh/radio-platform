#!/usr/bin/env bash
# Baut das Abbild der Runner und verwaltet die Runner. Vorher richtet setup.sh den Platz dafür ein. Aufruf als root:
#   runner.sh build                 Abbild bauen
#   runner.sh register              fehlende Runner bei GitHub anmelden; das Anmelde-Token kommt über die Standardeingabe
#   runner.sh start                 nach einem Neustart des Servers: Abbild bauen, falls es fehlt, und Runner starten
#   runner.sh up | down | status    starten, anhalten (laufende Jobs enden), Stand zeigen
#   runner.sh update                Abbild neu bauen und jeden Runner ersetzen, sobald er frei ist
#   runner.sh unregister            alle Runner abmelden; das Token zum Entfernen kommt über die Standardeingabe
# Token, von einem Rechner mit angemeldetem gh:
#   gh api -X POST repos/<konto>/<repo>/actions/runners/registration-token --jq .token | ssh <server> bash runner.sh register
# Einstellungen: settings.sh (Vorgaben), /etc/ci-runner.conf (eigene Werte).
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=settings.sh
. "$HERE/settings.sh"
if [ -f /etc/ci-runner.conf ]; then . /etc/ci-runner.conf; fi

die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
[ "$(id -u)" -eq 0 ] || die "Der Aufruf braucht root. Aufruf: sudo bash $0 ${1:-}"
[ -x "$RUNNER_LIB/docker/docker" ] || die "Docker der Runner fehlt. Richte zuerst den Platz ein: bash $HERE/setup.sh"
case "$RUNNER_COUNT" in ''|*[!0-9]*) die "RUNNER_COUNT muss eine ganze Zahl von 1 bis 64 sein, eingetragen ist „$RUNNER_COUNT“." ;; esac
[ "$RUNNER_COUNT" -ge 1 ] && [ "$RUNNER_COUNT" -le 64 ] || die "RUNNER_COUNT muss zwischen 1 und 64 liegen, eingetragen ist $RUNNER_COUNT."
case "$RUNNER_DOCKER_WAIT_SECONDS" in ''|*[!0-9]*) die "RUNNER_DOCKER_WAIT_SECONDS muss eine ganze Zahl in Sekunden sein, eingetragen ist „$RUNNER_DOCKER_WAIT_SECONDS“." ;; esac

SOCKET="/run/user/$RUNNER_UID/docker.sock"
docker() { runuser -u "$RUNNER_USER" -- env -C / "HOME=$RUNNER_ROOT/home" "DOCKER_HOST=unix://$SOCKET" "$RUNNER_LIB/docker/docker" "$@"; }
name() { printf '%s-%s' "$RUNNER_NAME_PREFIX" "$1"; }
home() { printf '%s/runners/%s' "$RUNNER_ROOT" "$1"; }
# Der Runner teilt sich das Netz mit dem Docker ohne root: So erreicht ein Job die Container, die er startet, über ihre
# Adresse und über 127.0.0.1. Vom Netz des Servers bleibt er getrennt.
mounts() { printf '%s\n' --network host -v "$SOCKET:/var/run/docker.sock" -v "$(home "$1"):$(home "$1")" -v ci-cache:/cache -e "RUNNER_HOME=$(home "$1")" -e "RUNNER_IMAGE=$RUNNER_IMAGE"; }

build() {
  tar -C "$HERE" -c Dockerfile start.sh clean-job.sh \
    | docker run --rm -i -v "$SOCKET:/var/run/docker.sock" "$RUNNER_CLI_IMAGE" docker buildx build --progress plain --build-arg "CONTAINER_UID=$RUNNER_CONTAINER_UID" -t "$RUNNER_IMAGE" -
}

register() {
  local token i args
  [ -n "$RUNNER_REPOSITORY" ] || die "RUNNER_REPOSITORY fehlt. Trag in /etc/ci-runner.conf das Repository ein, zum Beispiel RUNNER_REPOSITORY=konto/repo."
  read -r token || true
  [ -n "$token" ] || die "Das Anmelde-Token fehlt. Es kommt über die Standardeingabe, den Aufruf zeigt der Kopf dieses Skripts."
  for i in $(seq "$RUNNER_COUNT"); do
    [ ! -f "$RUNNER_STATE_DIR/runners/$i/.runner" ] || { echo "$(name "$i") ist schon angemeldet"; continue; }
    docker run --rm --user 0 --entrypoint install -v "$RUNNER_ROOT/runners:$RUNNER_ROOT/runners" "$RUNNER_IMAGE" -d -o "$RUNNER_CONTAINER_UID" -g "$RUNNER_CONTAINER_UID" "$(home "$i")"
    mapfile -t args < <(mounts "$i")
    printf '%s\n' "$token" | docker run --rm -i "${args[@]}" "$RUNNER_IMAGE" register --url "https://github.com/$RUNNER_REPOSITORY" --name "$(name "$i")" --labels "$RUNNER_LABEL" --work _work >/dev/null \
      || die "$(name "$i") ließ sich nicht anmelden. Das Token gilt eine Stunde; hol ein neues und starte den Aufruf noch einmal."
    save "$i"
    echo "$(name "$i") angemeldet"
  done
}

# Die Anmeldung liegt zusätzlich in RUNNER_STATE_DIR, weil der Platz der Runner einen Neustart des Servers nicht überdauert.
save() { tar -C "$(home "$1")" -c .runner .credentials .credentials_rsaparams | tar -x --no-same-owner -C "$(install -d -m 0700 "$RUNNER_STATE_DIR/runners/$1"; echo "$RUNNER_STATE_DIR/runners/$1")"; }
restore() {
  [ ! -f "$(home "$1")/.runner" ] || return 0
  [ -f "$RUNNER_STATE_DIR/runners/$1/.runner" ] || die "$(name "$1") ist noch nicht bei GitHub angemeldet. Führe zuerst runner.sh register aus."
  tar -C "$RUNNER_STATE_DIR/runners/$1" -c . | docker run --rm -i --user 0 --entrypoint sh -v "$RUNNER_ROOT/runners:$RUNNER_ROOT/runners" "$RUNNER_IMAGE" -ec \
    'mkdir -p "$1" && tar -x -C "$1" && chown -R "$2:$2" "$1" && chmod 0755 "$1"' sh "$(home "$1")" "$RUNNER_CONTAINER_UID"
}

start_one() {
  restore "$1"
  local args; mapfile -t args < <(mounts "$1")
  docker rm -f "$(name "$1")" >/dev/null 2>&1 || true
  docker run -d --name "$(name "$1")" --restart unless-stopped --label ci-runner=1 "${args[@]}" "$RUNNER_IMAGE" >/dev/null
  echo "$(name "$1") gestartet"
}
up() { local i; for i in $(seq "$RUNNER_COUNT"); do start_one "$i"; done; }
# Der Benutzerdienst gilt als gestartet, bevor sein Docker antwortet.
wait_for_docker() {
  local until=$((SECONDS + RUNNER_DOCKER_WAIT_SECONDS))
  until docker version >/dev/null 2>&1; do
    [ "$SECONDS" -lt "$until" ] || die "Docker der Runner antwortet nach $RUNNER_DOCKER_WAIT_SECONDS Sekunden nicht. Ursache steht im Journal: journalctl _UID=$RUNNER_UID -n 50"
    sleep 1
  done
}
start() { wait_for_docker; docker image inspect "$RUNNER_IMAGE" >/dev/null 2>&1 || build; up; }
running() { docker ps -aq --filter label=ci-runner=1; }
down() { local ids; mapfile -t ids < <(running); [ "${#ids[@]}" -eq 0 ] || docker stop -t 20 "${ids[@]}" >/dev/null; echo "${#ids[@]} Runner angehalten"; }
# Ein Runner arbeitet, solange in seinem Container der Prozess Runner.Worker läuft.
busy() { docker exec "$(name "$1")" pgrep -f Runner.Worker >/dev/null 2>&1; }
update() {
  local i; build
  for i in $(seq "$RUNNER_COUNT"); do while busy "$i"; do sleep 5; done; start_one "$i"; done
}
status() {
  local i
  for i in $(seq "$RUNNER_COUNT"); do printf '%-10s %s%s\n' "$(name "$i")" "$(docker inspect -f '{{.State.Status}}, gestartet {{.State.StartedAt}}' "$(name "$i")" 2>/dev/null || echo fehlt)" "$(busy "$i" && echo ', arbeitet' || true)"; done
  docker system df
  df -h "$RUNNER_ROOT" | tail -1
}
unregister() {
  local token i args; read -r token || true
  [ -n "$token" ] || die "Das Token zum Entfernen fehlt (gh api -X POST repos/<konto>/<repo>/actions/runners/remove-token --jq .token)."
  down
  for i in $(seq "$RUNNER_COUNT"); do
    [ -f "$RUNNER_STATE_DIR/runners/$i/.runner" ] || continue
    restore "$i"
    mapfile -t args < <(mounts "$i")
    printf '%s\n' "$token" | docker run --rm -i "${args[@]}" "$RUNNER_IMAGE" unregister || die "$(name "$i") ließ sich nicht abmelden. Das Token gilt eine Stunde; hol ein neues und starte den Aufruf noch einmal."
    docker rm -f "$(name "$i")" >/dev/null 2>&1 || true
    rm -rf "${RUNNER_STATE_DIR:?}/runners/$i"
  done
}

case "${1:-}" in
  build|register|start|up|down|update|status|unregister) "$1" ;;
  *) die "Unbekannter Aufruf „${1:-}“. Möglich sind: build, register, start, up, down, status, update, unregister" ;;
esac
