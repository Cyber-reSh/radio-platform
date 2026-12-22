#!/usr/bin/env bash
# Prüft Netztrennung und Härtung in compose.yaml (Issue 67) an der Fassung, die docker compose daraus auflöst:
# Die Datenbank liegt nur im Netz „db“, der Encoder nur im Netz „encoding“, jeder Dienst gibt alle Fähigkeiten ab
# und darf keine neuen Rechte erlangen, und nur Traefik veröffentlicht Ports.
# Braucht Docker mit dem Compose-Plugin und jq.
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
COMPOSE_FILE_PATH="${COMPOSE_TEST_FILE:-$HERE/../compose.yaml}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
FAILURES=0
report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }

# Pflichtwerte aus .env mit Platzhaltern füllen; für die Auflösung zählt nur, dass sie gesetzt sind.
{
  grep -oE '\$\{[A-Z0-9_]+:\?' "$COMPOSE_FILE_PATH" | sort -u | sed -E 's/\$\{([A-Z0-9_]+):\?/\1=platzhalter0123456789abcdef0123456789abcdef/'
  echo 'PLATFORM_DOMAIN=radio.test'
} > "$WORK/.env"
# Mit dem Profil „migrate“, damit auch dieser Dienst in der Auflösung steht.
if ! config="$(docker compose --env-file "$WORK/.env" -f "$COMPOSE_FILE_PATH" --profile migrate config --format json 2>&1)"; then
  echo "FEHLER compose.yaml lässt sich nicht auflösen: ${config##*$'\n'}"
  exit 1
fi
q() { printf '%s' "$config" | jq -r "$1"; }

out="$(q '.services.postgres.networks | keys | join(",")')"
[ "$out" = db ]
report $? "die datenbank liegt nur im netz db" "$out"
out="$(q '[.services | to_entries[] | select(.value.networks != null and (.value.networks | has("db"))) | .key] | sort | join(",")')"
[ "$out" = "control,migrate,postgres,worker" ]
report $? "im netz db liegen nur datenbank, control, worker und migrate" "$out"
out="$(q '.networks.db.internal')"
[ "$out" = true ]
report $? "das netz db hat keinen weg nach außen" "$out"
out="$(q '.services.migrate.networks | keys | sort | join(",")')"
[ "$out" = "db,default" ]
report $? "die migration erreicht datenbank und netz nach außen (geoip-daten)" "$out"
out="$(q '.services.encoder.networks | keys | join(",")')"
[ "$out" = encoding ]
report $? "der encoder liegt nur im netz encoding" "$out"
out="$(q '[.services | to_entries[] | select(.value.networks != null and (.value.networks | has("encoding"))) | .key] | sort | join(",")')"
[ "$out" = "balancer,control,encoder,icecast,worker" ]
report $? "im netz encoding liegen encoder, control, worker, icecast und verteiler" "$out"
out="$(q '.services.logrotate.network_mode')"
[ "$out" = none ]
report $? "logrotate hat kein netz" "$out"

out="$(q '[.services | to_entries[] | select((.value.cap_drop // []) | index("ALL") | not) | .key] | join(",")')"
[ -z "$out" ]
report $? "jeder dienst gibt alle fähigkeiten ab (cap_drop ALL)" "ohne: $out"
out="$(q '[.services | to_entries[] | select((.value.security_opt // []) | index("no-new-privileges:true") | not) | .key] | join(",")')"
[ -z "$out" ]
report $? "kein dienst darf neue rechte erlangen (no-new-privileges)" "ohne: $out"
out="$(q '[.services | to_entries[] | select(.value.cap_add != null) | "\(.key)=\(.value.cap_add | sort | join("+"))"] | sort | join(" ")')"
[ "$out" = "control=NET_BIND_SERVICE migrate=NET_BIND_SERVICE postgres=CHOWN+DAC_OVERRIDE+FOWNER+SETGID+SETUID traefik=NET_BIND_SERVICE worker=NET_BIND_SERVICE" ]
report $? "zusätzliche fähigkeiten nur dort, wo sie nötig sind" "$out"
out="$(q '[.services | to_entries[] | select(.value.privileged == true) | .key] | join(",")')"
[ -z "$out" ]
report $? "kein dienst läuft privilegiert" "$out"
out="$(q '[.services | to_entries[] | select((.value.ports // []) | length > 0) | .key] | join(",")')"
[ "$out" = traefik ]
report $? "nur traefik veröffentlicht ports" "$out"

[ "$FAILURES" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; }
