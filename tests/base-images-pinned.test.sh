#!/usr/bin/env bash
# Prüft tests/guards/base-images-pinned.sh an eigenen Dockerfiles: fester Stand läuft durch, ein Tag ohne Digest, ein
# Build-Argument auf ein loses Abbild und ein Ordner, den Dependabot nicht pflegt, blockieren.
set -uo pipefail

script="$(cd "$(dirname "$0")" && pwd)/guards/base-images-pinned.sh"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
failures=0
report() { if [ "$1" -eq 0 ]; then echo "ok   $2"; else echo "FEHL $2${3:+: $3}"; failures=$((failures + 1)); fi; }
digest='sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979'

mkdir -p "$work/app" "$work/tools" "$work/.github"
dependabot() { printf 'version: 2\nupdates:\n  - package-ecosystem: docker\n    directories: [%s]\n    schedule: { interval: weekly }\n' "$1" > "$work/.github/dependabot.yml"; }
run() { (cd "$work" && bash "$script" "$@" 2>&1); }

dependabot '/app, /tools'
cat > "$work/app/Dockerfile" <<DOCKER
# syntax=docker/dockerfile:1
ARG BASE_IMAGE=base-pinned
FROM debian:trixie-slim@$digest AS base-pinned

FROM \${BASE_IMAGE} AS build
RUN true
FROM --platform=\$BUILDPLATFORM build AS tools
FROM scratch AS export
COPY --from=build /etc/os-release /
DOCKER
printf 'FROM debian:trixie-slim@%s\n' "$digest" > "$work/tools/tools.Dockerfile"
out="$(run app/Dockerfile tools/tools.Dockerfile)"; rc=$?
[ "$rc" -eq 0 ] && printf '%s' "$out" | grep -q '2 Dockerfiles'
report $? "feste stände, stufen, scratch und ein build-argument auf eine feste stufe laufen durch" "$out"

printf 'FROM debian:trixie-slim\n' > "$work/tools/tools.Dockerfile"
out="$(run app/Dockerfile tools/tools.Dockerfile)"; rc=$?
[ "$rc" -eq 1 ] && printf '%s' "$out" | grep -q 'tools/tools.Dockerfile:1' && printf '%s' "$out" | grep -q 'debian:trixie-slim' && printf '%s' "$out" | grep -q 'imagetools inspect'
report $? "ein tag ohne digest blockiert und nennt datei, zeile und den weg zum digest" "$out"

printf 'FROM debian@%s\n' "$digest" > "$work/tools/tools.Dockerfile"
out="$(run app/Dockerfile tools/tools.Dockerfile)"; rc=$?
[ "$rc" -eq 1 ] && printf '%s' "$out" | grep -q 'tools/tools.Dockerfile:1'
report $? "ein digest ohne tag blockiert (dependabot braucht den tag)" "$out"
printf 'FROM debian:trixie-slim@%s\n' "$digest" > "$work/tools/tools.Dockerfile"

printf 'ARG BASE_IMAGE=debian:trixie-slim\nFROM ${BASE_IMAGE} AS build\n' > "$work/app/Dockerfile"
out="$(run app/Dockerfile tools/tools.Dockerfile)"; rc=$?
[ "$rc" -eq 1 ] && printf '%s' "$out" | grep -q 'app/Dockerfile:2' && printf '%s' "$out" | grep -q 'BASE_IMAGE'
report $? "ein build-argument mit losem abbild als vorgabe blockiert" "$out"

printf 'ARG BASE_IMAGE\nFROM ${BASE_IMAGE} AS build\n' > "$work/app/Dockerfile"
out="$(run app/Dockerfile tools/tools.Dockerfile)"; rc=$?
[ "$rc" -eq 1 ] && printf '%s' "$out" | grep -q 'ohne Vorgabe'
report $? "ein build-argument ohne vorgabe blockiert" "$out"

printf 'FROM debian:trixie-slim@%s AS build\n' "$digest" > "$work/app/Dockerfile"
dependabot '/app'
out="$(run app/Dockerfile tools/tools.Dockerfile)"; rc=$?
[ "$rc" -eq 1 ] && printf '%s' "$out" | grep -q '/tools' && printf '%s' "$out" | grep -q 'dependabot.yml'
report $? "ein ordner mit dockerfile, den dependabot nicht pflegt, blockiert" "$out"

[ "$failures" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; }
