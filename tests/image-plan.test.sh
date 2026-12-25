#!/usr/bin/env bash
# Prüft bin/image-plan mit einer Attrappe für docker: welche Abbilder und Plattformen images.yml baut und wann ein
# vorhandenes Icecast-Abbild weiterverwendet wird.
set -uo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
failures=0
report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; failures=$((failures + 1)); fi; }
mkdir "$work/bin"
cat > "$work/bin/docker" <<'FAKE'
#!/bin/sh
echo "$*" >> "$DOCKER_CALLS"
[ "${IMAGE_EXISTS:-0}" = 1 ]
FAKE
chmod +x "$work/bin/docker"
plan() { PATH="$work/bin:$PATH" DOCKER_CALLS="$work/calls" IMAGE_EXISTS="${EXISTS:-0}" bash "$root/bin/image-plan" "$@" 2>"$work/err"; }
value() { sed -n "s/^$1=//p" <<< "$out" | jq -r "$2"; }
same() { [ "$2" = "$3" ]; report $? "$1" "erwartet „$2“, bekommen „$3“"; }

out="$(plan ghcr.io/konto linux/amd64,linux/arm64)"; report $? "der bauplan entsteht" "$(cat "$work/err")"
same "sechs abbilder" "control icecast balancer backup nss eas" "$(value images '[.[].name] | join(" ")')"
same "jedes für beide plattformen" 12 "$(value builds length)"
same "arm64 baut auf einem arm-rechner, amd64 auf einem amd-rechner" "amd64 ubuntu-latest,arm64 ubuntu-24.04-arm" "$(value builds '[.[] | "\(.arch) \(.runner)"] | unique | join(",")')"
same "die adresse trägt die registry" ghcr.io/konto/radio-platform-control "$(value images '.[0].image')"
content="$(value images '.[] | select(.name == "icecast") | .content')"
[[ "$content" =~ ^[0-9a-f]{20}$ ]]; report $? "icecast trägt die kennung seines inhalts" "$content"
grep -q "imagetools inspect ghcr.io/konto/radio-platform-icecast:c-$content" "$work/calls"; report $? "danach fragt der bauplan in der registry" "$(cat "$work/calls")"
same "nur icecast wird am inhalt erkannt" 1 "$(value images '[.[] | select(.content != "")] | length')"

out="$(EXISTS=1 plan ghcr.io/konto linux/amd64,linux/arm64)"
same "ein vorhandenes icecast-abbild wird weiterverwendet" "icecast" "$(value images '[.[] | select(.reuse) | .name] | join(" ")')"
same "und nicht gebaut" 0 "$(value builds '[.[] | select(.name == "icecast")] | length')"

out="$(plan ghcr.io/konto linux/arm64)"
same "eine einzelne plattform" "arm64 1" "$(value builds '[.[].arch] | unique | join(" ")') $(value images '.[0].platforms')"
out="$(plan ghcr.io/konto linux/s390x)"; rc=$?
[ $rc -ne 0 ] && grep -q 'IMAGE_PLATFORMS' "$work/err"; report $? "eine unbekannte plattform bricht mit hinweis ab" "$rc $(cat "$work/err")"
out="$(plan ghcr.io/konto)"; [ $? -eq 64 ]; report $? "ohne plattform erklärt das skript die nutzung"

while read -r file; do [ -f "$root/$file" ]; report $? "das dockerfile $file gibt es"; done < <(sed -n 's/^plan [a-z]* \([^ ]*\).*/\1/p' "$root/bin/image-plan")
if [ "$failures" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; fi
