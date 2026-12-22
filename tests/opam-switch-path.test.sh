#!/usr/bin/env bash
# Prüft tests/guards/opam-switch-path.sh an eigenen Dockerfiles: Ein Pfad aus „opam var prefix“ läuft durch, ein fest
# eingetragener opam-Switch blockiert mit Datei, Zeile und dem Weg zur Behebung. Die FROM-Zeile und Kommentare zählen
# nicht, und das Muster für den Switch kommt aus der Einstellung.
set -uo pipefail

script="$(cd "$(dirname "$0")" && pwd)/guards/opam-switch-path.sh"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
failures=0
report() { if [ "$1" -eq 0 ]; then echo "ok   $2"; else echo "FEHL $2${3:+: $3}"; failures=$((failures + 1)); fi; }
run() { (cd "$work" && bash "$script" "$@" 2>&1); }

mkdir -p "$work/app"
cat > "$work/app/Dockerfile" <<'DOCKER'
FROM ocaml/opam:debian-13-ocaml-5.3 AS build
# Früher stand hier /home/opam/.opam/5.3/share/app.
RUN prefix="$(opam var prefix)"; mkdir -p "/tmp/stage/root$prefix/share"; cp -a "$prefix/share/app" "/tmp/stage/root$prefix/share/"
FROM debian:trixie-slim
COPY --from=build /tmp/stage/root/ /
DOCKER
out="$(run app/Dockerfile)"; rc=$?
[ "$rc" -eq 0 ] && printf '%s' "$out" | grep -q '1 Dockerfile'
report $? "ein pfad aus opam var prefix läuft durch, FROM-zeile und kommentar zählen nicht" "$out"

cat > "$work/app/Dockerfile" <<'DOCKER'
FROM ocaml/opam:debian-13-ocaml-5.3 AS build
FROM debian:trixie-slim
COPY --from=build /home/opam/.opam/5.3/share/app /home/opam/.opam/5.3/share/app
RUN chmod -R a+rX /home/opam/.opam/5.3/share/app
DOCKER
out="$(run app/Dockerfile)"; rc=$?
[ "$rc" -eq 1 ] && printf '%s' "$out" | grep -q 'app/Dockerfile:3' && printf '%s' "$out" | grep -q 'app/Dockerfile:4' \
  && printf '%s' "$out" | grep -q '„5.3“' && printf '%s' "$out" | grep -q 'opam var prefix'
report $? "ein fester switch blockiert und nennt datei, zeile, switch und den weg zur behebung" "$out"

printf 'FROM debian:trixie-slim\nCOPY --from=build /home/opam/.opam/default/share/app /srv/app\n' > "$work/app/Dockerfile"
out="$(run app/Dockerfile)"; rc=$?
[ "$rc" -eq 0 ]
report $? "mit der vorgabe zählt nur ein switch, der mit einer ziffer beginnt" "$out"
out="$(OPAM_SWITCH_PATH_PATTERN='/\.opam/[a-z0-9][a-z0-9.+~_-]*' run app/Dockerfile)"; rc=$?
[ "$rc" -eq 1 ] && printf '%s' "$out" | grep -q 'app/Dockerfile:2' && printf '%s' "$out" | grep -q '„default“'
report $? "ein anderes muster aus der einstellung findet auch einen benannten switch" "$out"

out="$(OPAM_SWITCH_PATH_PATTERN='' run app/Dockerfile)"; rc=$?
[ "$rc" -eq 2 ] && printf '%s' "$out" | grep -q 'OPAM_SWITCH_PATH_PATTERN'
report $? "ein leeres muster bricht mit einer meldung ab" "$out"

out="$(cd "$work" && git init -q . && bash "$script" 2>&1)"; rc=$?
[ "$rc" -eq 1 ] && printf '%s' "$out" | grep -q 'Kein Dockerfile gefunden'
report $? "ohne dockerfile meldet der wächter, dass er nichts geprüft hätte" "$out"

[ "$failures" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; }
