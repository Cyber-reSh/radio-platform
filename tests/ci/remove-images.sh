#!/usr/bin/env bash
# Entfernt die Abbilder eines Laufs (TAG aus tests/ci/images.hcl). Die Schichten bleiben im Zwischenspeicher des Baus.
set -uo pipefail
: "${TAG:?Die Kennung des Laufs fehlt. Aufruf: TAG=<kennung> remove-images.sh}"
docker image ls --format '{{.Repository}}:{{.Tag}}' | awk -v tag=":$TAG" 'substr($0, length($0) - length(tag) + 1) == tag' | xargs -r docker image rm --force > /dev/null
