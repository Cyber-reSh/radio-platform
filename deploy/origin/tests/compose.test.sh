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
[ "$out" = "control,migrate,postgres,recorder,worker" ]
report $? "im netz db liegen nur datenbank, control, worker, mitschnitt und migrate" "$out"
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
[ "$out" = "balancer,control,encoder,icecast,recorder,worker" ]
report $? "im netz encoding liegen encoder, control, worker, mitschnitt, icecast und verteiler" "$out"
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
[ "$out" = "control=NET_BIND_SERVICE migrate=NET_BIND_SERVICE postgres=CHOWN+DAC_OVERRIDE+FOWNER+SETGID+SETUID recorder=NET_BIND_SERVICE traefik=NET_BIND_SERVICE worker=NET_BIND_SERVICE" ]
report $? "zusätzliche fähigkeiten nur dort, wo sie nötig sind" "$out"
out="$(q '[.services | to_entries[] | select(.value.privileged == true) | .key] | join(",")')"
[ -z "$out" ]
report $? "kein dienst läuft privilegiert" "$out"
out="$(q '[.services | to_entries[] | select((.value.ports // []) | length > 0) | .key] | join(",")')"
[ "$out" = traefik ]
report $? "nur traefik veröffentlicht ports" "$out"

# Überbrückung bei einem Neustart des Encoders (Issue 96): Der Encoder schreibt die Stille, Icecast liest sie nur.
mounts() { q "[.services | to_entries[] | . as \$s | (.value.volumes // [])[] | select(.source == \"standby\") | \"\(\$s.key):\(.target):\(if .read_only then \"ro\" else \"rw\" end)\"] | sort | join(\" \")"; }
out="$(mounts)"
[ "$out" = "encoder:/standby:rw icecast:/standby:ro" ]
report $? "das volume standby: encoder schreibt, icecast liest, sonst niemand" "$out"
# HLS: Der Encoder schreibt Listen und Segmente, der Verteiler liest sie. Das Volume liegt im Arbeitsspeicher, damit
# weder eine volle noch eine träge Platte den Encoder anhält; seine Größe kommt aus HLS_VOLUME_MB.
out="$(q '[.services | to_entries[] | . as $s | (.value.volumes // [])[] | select(.source == "hls") | "\($s.key):\(.target):\(if .read_only then "ro" else "rw" end)"] | sort | join(" ")')"
[ "$out" = "balancer:/hls:ro encoder:/hls:rw" ]
report $? "das volume hls: encoder schreibt, verteiler liest, sonst niemand" "$out"
out="$(q '[.volumes.hls.driver, .volumes.hls.driver_opts.type, .volumes.hls.driver_opts.device, .volumes.hls.driver_opts.o] | join(" ")')"
[ "$out" = "local tmpfs tmpfs size=256m,mode=1777" ]
report $? "das volume hls liegt im arbeitsspeicher, 256 MB als vorgabe" "$out"
out="$(HLS_VOLUME_MB=64 docker compose --env-file "$WORK/.env" -f "$COMPOSE_FILE_PATH" config --format json 2>&1 | jq -r '.volumes.hls.driver_opts.o')"
[ "$out" = "size=64m,mode=1777" ]
report $? "HLS_VOLUME_MB bestimmt die größe des volumes hls" "$out"
out="$(q '[.services.encoder.environment.ENCODER_HLS_DIR, .services.balancer.environment.HLS_ROOT] | join(" ")')"
[ "$out" = "/hls /hls" ]
report $? "encoder und verteiler kennen den ordner für hls" "$out"
out="$(HLS_SIGNING_KEY=compose-test-key-0123456789abcdef docker compose --env-file "$WORK/.env" -f "$COMPOSE_FILE_PATH" --profile migrate config --format json 2>&1 | jq -r '[.services | to_entries[] | select((.value.environment // {}) | to_entries | any(.value == "compose-test-key-0123456789abcdef")) | .key] | join(" ")')"
expected="$(q '[.services | to_entries[] | select(.key == "balancer" or (.value.environment // {} | has("EDGE_ENV"))) | .key] | join(" ")')"
[ -n "$out" ] && [ "$out" = "$expected" ] && [[ " $out " == *" balancer "* ]] && [[ " $out " == *" control "* ]]
report $? "den schlüssel für hls-links bekommen der verteiler und control, sonst niemand" "$out"
out="$(q '.services.balancer.environment.HLS_SIGNING_KEY')"
[ "$out" = "" ]
report $? "ohne HLS_SIGNING_KEY bleibt der schlüssel leer, hls ist dann aus" "$out"
out="$(q '[.services.icecast.environment.ICECAST_STANDBY, .services.icecast.environment.ICECAST_MAX_SOURCES, .services.icecast.environment.ICECAST_STANDBY_RESTART_DELAY, .services.encoder.environment.AGENT_STANDBY_TIMEOUT, .services.encoder.environment.AGENT_STANDBY_RETRY] | join(",")')"
[ "$out" = "1,400,5,120s,60s" ]
report $? "vorgaben der überbrückung: an, 400 quellen, 5 s pause, 120 s zeitgrenze, 60 s bis zum neuen versuch" "$out"
out="$(q '[.services.encoder.environment.AGENT_ROLLBACK_ATTEMPTS, .services.encoder.environment.AGENT_PROVEN_AFTER] | join(",")')"
[ "$out" = "3,60s" ]
report $? "vorgaben für die rückkehr zur vorherigen fassung: 3 versuche, bewährt nach 60 s" "$out"
out="$(q '.services.icecast.environment | [has("STANDBY_TICK"), (.STANDBY_TICK // "leer")] | join(",")')"
case "$out" in false,leer|true,leer) true ;; *) false ;; esac
report $? "feinwerte des speisers ohne angabe: die vorgabe des speisers gilt" "$out"
# Protokoll, Fristen und Kontakt von Icecast (Issue 161) und der Takt der Hörer-Abfrage (Issue 160): Ohne Angabe gilt
# die Vorgabe im Abbild, mit Angabe kommt der Wert aus der .env im Container an.
out="$(q '.services.icecast.environment | [(.ICECAST_LOG_SIZE_KB // "leer"), (.ICECAST_LOG_ARCHIVE // "leer"), (.ICECAST_CLIENT_TIMEOUT // "leer"), (.ICECAST_SOURCE_TIMEOUT // "leer"), (.ICECAST_ADMIN_EMAIL // "leer"), (.STANDBY_HOLD_CHECK_INTERVAL // "leer")] | join(",")')"
[ "$out" = "leer,leer,leer,leer,leer,leer" ]
report $? "protokoll, fristen und kontakt von icecast ohne angabe: die vorgabe des abbilds gilt" "$out"
{ cat "$WORK/.env"; printf '%s\n' ICECAST_LOG_SIZE_KB=2048 ICECAST_LOG_ARCHIVE=1 ICECAST_CLIENT_TIMEOUT=45 ICECAST_SOURCE_TIMEOUT=20 ICECAST_ADMIN_EMAIL=technik@example.org STANDBY_HOLD_CHECK_INTERVAL=30s; } > "$WORK/.env.icecast"
if other="$(docker compose --env-file "$WORK/.env.icecast" -f "$COMPOSE_FILE_PATH" --profile migrate config --format json 2>&1)"; then
  out="$(printf '%s' "$other" | jq -r '.services.icecast.environment | [.ICECAST_LOG_SIZE_KB, .ICECAST_LOG_ARCHIVE, .ICECAST_CLIENT_TIMEOUT, .ICECAST_SOURCE_TIMEOUT, .ICECAST_ADMIN_EMAIL, .STANDBY_HOLD_CHECK_INTERVAL] | join(",")')"
  [ "$out" = "2048,1,45,20,technik@example.org,30s" ]
  report $? "protokoll, fristen und kontakt von icecast und der takt der hörer-abfrage kommen aus der .env an" "$out"
else
  report 1 "protokoll, fristen und kontakt von icecast und der takt der hörer-abfrage kommen aus der .env an" "${other##*$'\n'}"
fi
# Andere Werte aus der .env erreichen beide Dienste.
{ cat "$WORK/.env"; printf '%s\n' ICECAST_STANDBY=0 ICECAST_MAX_SOURCES=900 ICECAST_STANDBY_RESTART_DELAY=30 STANDBY_TICK=80ms STANDBY_MAX_MOUNTS=40 AGENT_STANDBY_TIMEOUT=45s AGENT_STANDBY_RETRY=10m AGENT_ROLLBACK_ATTEMPTS=0 AGENT_PROVEN_AFTER=5m; } > "$WORK/.env.other"
if other="$(docker compose --env-file "$WORK/.env.other" -f "$COMPOSE_FILE_PATH" --profile migrate config --format json 2>&1)"; then
  out="$(printf '%s' "$other" | jq -r '[.services.icecast.environment.ICECAST_STANDBY, .services.icecast.environment.ICECAST_MAX_SOURCES, .services.icecast.environment.ICECAST_STANDBY_RESTART_DELAY, .services.icecast.environment.STANDBY_TICK, .services.icecast.environment.STANDBY_MAX_MOUNTS, .services.encoder.environment.AGENT_STANDBY_TIMEOUT, .services.encoder.environment.AGENT_STANDBY_RETRY] | join(",")')"
  [ "$out" = "0,900,30,80ms,40,45s,10m" ]
  report $? "andere werte der überbrückung aus der .env gelten" "$out"
  out="$(printf '%s' "$other" | jq -r '[.services.encoder.environment.AGENT_ROLLBACK_ATTEMPTS, .services.encoder.environment.AGENT_PROVEN_AFTER] | join(",")')"
  [ "$out" = "0,5m" ]
  report $? "andere werte für die rückkehr zur vorherigen fassung aus der .env gelten" "$out"
else
  report 1 "andere werte der überbrückung aus der .env gelten" "${other##*$'\n'}"
fi

# Tägliche Sicherung auf einem anderen Server: Sie liest Datenbank, Ersatzdateien und Einstellungen und schreibt nur in
# ihre eigenen Volumes. control und worker lesen ihren Stand.
{ cat "$WORK/.env"; printf '%s\n' BACKUP_REPOSITORY=s3:https://s3.example.org/radio/origin BACKUP_PASSWORD=x BACKUP_TIME=04:30 NODE_NAME=testnode; } > "$WORK/.env.backup"
if other="$(docker compose --env-file "$WORK/.env.backup" -f "$COMPOSE_FILE_PATH" -f "$HERE/../compose.backup.yaml" config --format json 2>&1)"; then
  b() { printf '%s' "$other" | jq -r "$1"; }
  out="$(b '.services.backup | [(.networks | keys | sort | join("+")), (.cap_drop | join("+")), (.cap_add | join("+")), (.security_opt | join("+")), .hostname, .cpu_shares, (.ports // [] | length)] | join(" ")')"
  [ "$out" = "db+default ALL DAC_READ_SEARCH no-new-privileges:true testnode 128 0" ]
  report $? "die sicherung ist gehärtet, erreicht datenbank und netz nach außen und gibt keinen port frei" "$out"
  out="$(b '[.services.backup.volumes[] | "\(.target)=\(if .read_only then "ro" else "rw" end)"] | sort | join(" ")')"
  [ "$out" = "/data/config=ro /data/fallback=ro /state=rw /work=rw" ]
  report $? "die sicherung schreibt nur in ihre eigenen volumes" "$out"
  out="$(b '[.services.backup.environment.BACKUP_TIME, .services.backup.environment.BACKUP_KEEP_DAILY, .services.control.environment.BACKUP_ENABLED, .services.worker.environment.BACKUP_ENABLED] | join(" ")')"
  [ "$out" = "04:30 14 1 1" ]
  report $? "werte aus der .env, vorgaben und der hinweis an control kommen an" "$out"
else
  report 1 "compose.backup.yaml lässt sich auflösen" "${other##*$'\n'}"
fi
out="$(q '[.services.control, .services.worker] | map([.environment.BACKUP_ENABLED, (.volumes[] | select(.target == "/backup-state") | .read_only)] | join("|")) | join(" ")')"
[ "$out" = "|true |true" ]
report $? "ohne ziel wissen control und worker, dass es keine sicherung gibt" "$out"

# Edge-Server: Consul ist nur im eigenen Netz erreichbar, eas zusätzlich nach außen, der Zertifikatsdienst hat kein
# Netz. control liest das Zertifikat, schreibt es aber nicht. Kein Dienst gibt einen Port frei.
out="$(q '[.services.control.environment.CONSUL_HTTP_ADDR, .services.worker.environment.CONSUL_HTTP_ADDR, .services.control.environment.INTERNAL_TOKEN_EAS, .services.traefik.environment.EDGE_DOMAIN, (.services | has("eas")), (.services.balancer.environment | has("CONSUL_HTTP_ADDR"))] | join("|")')"
[ "$out" = "||||false|false" ]
report $? "ohne EDGE_DOMAIN sind die edge-server aus" "$out"
{ cat "$WORK/.env"; printf '%s\n' EDGE_DOMAIN=edge.radio.example INTERNAL_TOKEN_EAS=0123456789abcdef0123 EAS_NSS_TOKEN=fedcba9876543210fedc HCLOUD_TOKEN=h CLOUDFLARE_API_TOKEN=c CLOUDFLARE_ZONE_ID=z EAS_TICK_SECONDS=9 BALANCER_EDGE_MIN_FREE_PERCENT=12 EDGE_ENV=ICECAST_MAX_CLIENTS=5000 IMAGE_REGISTRY=registry.example/funk RADIO_VERSION=0.0.0-test; } > "$WORK/.env.edges"
if other="$(docker compose --env-file "$WORK/.env.edges" -f "$COMPOSE_FILE_PATH" -f "$HERE/../compose.edges.yaml" config --format json 2>&1)"; then
  e() { printf '%s' "$other" | jq -r "$1"; }
  out="$(e '[.services.consul, .services.eas, .services["edge-certificate"]] | map([(.networks // {} | keys | sort | join("+")), (.network_mode // "-"), (.cap_drop | join("+")), ((.cap_add // []) | join("+")), (.security_opt | join("+")), (.ports // [] | length)] | join(" ")) | join(" | ")')"
  [ "$out" = "edge-checks+edges - ALL  no-new-privileges:true 0 | default+edges - ALL  no-new-privileges:true 0 |  none ALL CHOWN+DAC_READ_SEARCH no-new-privileges:true 0" ]
  report $? "die dienste der edge-server sind gehärtet und geben keinen port frei" "$out"
  # Das Startskript des Abbilds wechselt sonst selbst den Nutzer; ohne Sonderrechte scheitert das und Consul startet nie.
  out="$(e '.services.consul | "\(.user) \(.environment.CONSUL_DISABLE_PERM_MGMT)"')"
  [ "$out" = "100:1000 true" ]
  report $? "consul läuft als nutzer des abbilds und überspringt dessen nutzerwechsel" "$out"
  # Consul liegt in zwei Netzen; ohne feste Adresse für den Verbund bricht der Start ab.
  out="$(e '.services.consul.command | map(select(startswith("-bind=") or startswith("-client="))) | join(" ")')"
  [ "$out" = "-bind=127.0.0.1 -client=0.0.0.0" ]
  report $? "consul startet auch in zwei netzen" "$out"
  out="$(e '.networks.edges.internal')"
  [ "$out" = true ]
  report $? "das netz von consul hat keinen weg nach außen" "$out"
  # Consul prüft die Edge-Server über ein eigenes Netz mit Weg nach außen; darin liegt kein anderer Dienst, der
  # Consul so erreichen könnte.
  out="$(e '[(.networks["edge-checks"].internal // false | tostring), ([.services | to_entries[] | select(.value.networks != null and (.value.networks | has("edge-checks"))) | .key] | join("+"))] | join(" ")')"
  [ "$out" = "false consul" ]
  report $? "nur consul liegt im netz für die prüfung der edge-server" "$out"
  out="$(e '.services.balancer | [(.networks | keys | sort | join("+")), .environment.CONSUL_HTTP_ADDR, .environment.BALANCER_EDGE_REFRESH_SECONDS, .environment.BALANCER_EDGE_POOL_MAX_AGE_SECONDS, .environment.BALANCER_EDGE_TIMEOUT_SECONDS, .environment.BALANCER_EDGE_MIN_FREE_PERCENT] | join(" ")')"
  [ "$out" = "default+edges+encoding http://consul:8500 5 60 3 12" ]
  report $? "der verteiler erreicht consul und bekommt die einstellungen für edge-server" "$out"
  out="$(e '[.services.control, .services.worker] | map(.networks | keys | sort | join("+")) | join(" ")')"
  [ "$out" = "db+default+edges+encoding db+default+edges+encoding" ]
  report $? "control und worker erreichen consul zusätzlich zu ihren netzen" "$out"
  out="$(e '[(.services.control.volumes[] | select(.target == "/edge-cert") | .read_only), (.services["edge-certificate"].volumes | map("\(.target)=\(if .read_only then "ro" else "rw" end)") | sort | join(" "))] | join(" ")')"
  [ "$out" = "true /acme=ro /edge-cert=rw" ]
  report $? "control liest das zertifikat, der zertifikatsdienst liest die ablage von traefik und schreibt nur das zertifikat" "$out"
  out="$(e '[.services.control.environment.CONSUL_HTTP_ADDR, .services.control.environment.EDGE_CONTROL_URL, .services.control.environment.EDGE_IMAGE_REGISTRY, .services.control.environment.EDGE_ENV, .services.control.environment.EDGE_CERTIFICATE_FILE, .services.traefik.environment.EDGE_DOMAIN] | join(" ")')"
  [ "$out" = "http://consul:8500 https://app.radio.test registry.example/funk ICECAST_MAX_CLIENTS=5000 /edge-cert/edge.pem edge.radio.example" ]
  report $? "control und traefik bekommen die einstellungen der edge-server" "$out"
  out="$(e '.services.eas | [.image, .environment.EAS_EDGE_DOMAIN, .environment.EAS_DNS_REDIRECT_TARGET, .environment.EAS_TICK_SECONDS, .environment.EAS_SCALE_COOLDOWN_SECONDS, .environment.EAS_CONTROL_TOKEN, .environment.CONTROL_URL] | join(" ")')"
  [ "$out" = "registry.example/funk/radio-platform-eas:0.0.0-test edge.radio.example origin.radio.test 9 120 0123456789abcdef0123 http://control:8080" ]
  report $? "eas bekommt werte aus der .env und vorgaben" "$out"
  out="$(e '.services["edge-certificate"] | [.image, .user, (.entrypoint | join(" ")), .environment.EDGE_CERTIFICATE_OWNER, .environment.EDGE_CERTIFICATE_INTERVAL_SECONDS] | join(" ")')"
  [ "$out" = "registry.example/funk/radio-platform-control:0.0.0-test 0:0 php /app/bin/export-edge-certificate 10002 3600" ]
  report $? "der zertifikatsdienst läuft aus dem abbild von control" "$out"
else
  report 1 "compose.edges.yaml lässt sich auflösen" "${other##*$'\n'}"
fi

# Mitschnitt des Programms (Issue 178): Nur sein Dienst schreibt, control und worker lesen, die Sicherung lässt ihn aus.
recordings() { printf '%s' "$1" | jq -r '[.services | to_entries[] | .key as $s | (.value.volumes // [])[] | select(.target == "/recordings") | "\($s):\(.type):\(.source):\(if .read_only then "ro" else "rw" end)"] | sort | join(" ")'; }
out="$(recordings "$config")"
[ "$out" = "control:volume:recordings:ro recorder:volume:recordings:rw worker:volume:recordings:ro" ]
report $? "das volume des mitschnitts: recorder schreibt, control und worker lesen, sonst niemand" "$out"
{ cat "$WORK/.env"; echo RECORDINGS_PATH=/mnt/aufnahmen; } > "$WORK/.env.recordings"
if other="$(docker compose --env-file "$WORK/.env.recordings" -f "$COMPOSE_FILE_PATH" config --format json 2>&1)"; then
  out="$(recordings "$other")"
  [ "$out" = "control:bind:/mnt/aufnahmen:ro recorder:bind:/mnt/aufnahmen:rw worker:bind:/mnt/aufnahmen:ro" ]
  report $? "RECORDINGS_PATH legt den mitschnitt in einen eigenen ordner" "$out"
else
  report 1 "RECORDINGS_PATH legt den mitschnitt in einen eigenen ordner" "${other##*$'\n'}"
fi
out="$(q '.services.recorder | [.command[0], (.init | tostring), .healthcheck.disable] | join(",")')"
[ "$out" = "recorder,true,true" ]
report $? "der mitschnitt läuft als eigener dienst und endet sofort auf das signal von docker" "$out"

# Icecast läuft über ein Ausrollen weiter (Issue 158): deploy.sh nennt das Abbild mit seinem Digest; ohne Angabe gilt
# das Tag der Version. deploy.sh fragt genau diese Zeile ab, deshalb zählt auch, dass nur Icecast genannt wird.
icecast_image() { docker compose --env-file "${1:-$WORK/.env}" -f "$COMPOSE_FILE_PATH" config --images icecast 2>&1 | tr '\n' ' '; }
out="$(env -u RADIO_ICECAST_IMAGE bash -c "$(declare -f icecast_image); WORK='$WORK' COMPOSE_FILE_PATH='$COMPOSE_FILE_PATH' icecast_image")"
[ "$out" = "ghcr.io/cyber-resh/radio-platform-icecast:platzhalter0123456789abcdef0123456789abcdef " ]
report $? "ohne angabe von deploy.sh trägt icecast das tag der version, und die abfrage nennt nur icecast" "$out"
pinned="ghcr.io/cyber-resh/radio-platform-icecast@sha256:$(printf 'a%.0s' $(seq 64))"
out="$(RADIO_ICECAST_IMAGE="$pinned" icecast_image)"
[ "$out" = "$pinned " ]
report $? "mit angabe von deploy.sh trägt icecast das abbild mit digest" "$out"
{ cat "$WORK/.env"; echo 'IMAGE_REGISTRY=registry.test:5000/team'; } > "$WORK/.env.registry"
out="$(env -u RADIO_ICECAST_IMAGE bash -c "$(declare -f icecast_image); WORK='$WORK' COMPOSE_FILE_PATH='$COMPOSE_FILE_PATH' icecast_image '$WORK/.env.registry'")"
[ "$out" = "registry.test:5000/team/radio-platform-icecast:platzhalter0123456789abcdef0123456789abcdef " ]
report $? "eine andere ablage der abbilder gilt auch für icecast" "$out"

# Annahme von Video (compose.video.yaml): gehärtet wie die übrigen Dienste, nach außen nur die beiden Ports.
VIDEO_FILE_PATH="$HERE/../compose.video.yaml"
video_config() { docker compose --env-file "$1" -f "$COMPOSE_FILE_PATH" -f "$VIDEO_FILE_PATH" config --format json 2>&1; }
{ cat "$WORK/.env"; echo 'INTERNAL_TOKEN_VIDEO=video-token-0123456789abcdef'; } > "$WORK/.env.video"
video="$(video_config "$WORK/.env.video")"
out="$(jq -r '.services["video-ingest"] | [(.networks | keys | join("+")), (.cap_drop | join("+")), (.security_opt | join("+")), (.read_only | tostring), .user, .restart, (.init | tostring)] | join(" ")' <<< "$video" 2>&1)"
[ "$out" = "encoding ALL no-new-privileges:true true 65534:65534 unless-stopped true" ]
report $? "die annahme liegt im netz encoding, gibt alle fähigkeiten ab und läuft ohne root auf schreibgeschütztem dateisystem" "$out"
out="$(jq -r '.services["video-ingest"] | [.image, (.entrypoint | join(" ")), (.cpu_shares | tostring), (.healthcheck.test | join(" "))] | join(" | ")' <<< "$video" 2>&1)"
[ "$out" = "bluenviron/mediamtx:1.23.0-ffmpeg | sh /opt/video/ingest.sh start | 256 | CMD-SHELL nc -z 127.0.0.1 1935" ]
report $? "die annahme startet über ingest.sh, kodiert mit kleinem gewicht und meldet ihre gesundheit" "$out"
out="$(jq -r '[(.services["video-ingest"].volumes[] | select(.type == "volume") | "\(.source):\(.target):\(.read_only // false)"), (.services.balancer.volumes[] | select(.source == "video") | "\(.source):\(.target):\(.read_only // false)"), .services.balancer.environment.VIDEO_ROOT, .volumes.video.driver_opts.o] | join(" ")' <<< "$video" 2>&1)"
[ "$out" = "video:/video:false video:/video:true /video size=512m,mode=1777" ]
report $? "die annahme schreibt ins volume video, der verteiler liest es, und es liegt mit 512 mb im arbeitsspeicher" "$out"
out="$(jq -r '.services["video-ingest"].environment | [.CONTROL_URL, .INTERNAL_TOKEN_VIDEO, .VIDEO_ROOT, .VIDEO_OFFLINE_KEEP_SECONDS, .VIDEO_CONTROL_TIMEOUT_SECONDS, .VIDEO_FFMPEG_LOG_LEVEL] | join(" ")' <<< "$video" 2>&1)"
[ "$out" = "http://control:8080 video-token-0123456789abcdef /video 300 5 warning" ]
report $? "ingest.sh bekommt adresse und token von control und die vorgaben fürs aufräumen" "$out"
out="$(jq -r '[.services.balancer.volumes[] | select(.source == "hls") | .target] | join(" ")' <<< "$video" 2>&1)"
[ "$out" = "/hls" ]
report $? "das volume hls des verteilers bleibt neben dem volume video erhalten" "$out"
out="$(jq -r '[.services["video-ingest"].ports[] | "\(.published):\(.target)/\(.protocol)"] | join(" ")' <<< "$video" 2>&1)"
[ "$out" = "1935:1935/tcp 8890:8890/udp" ]
report $? "die annahme veröffentlicht rtmp über tcp und srt über udp" "$out"
out="$(jq -r '.services["video-ingest"].environment.MTX_AUTHHTTPADDRESS' <<< "$video" 2>&1)"
[ "$out" = "http://video:video-token-0123456789abcdef@control:8080/api/internal/video/auth" ]
report $? "die annahme fragt control mit ihrem namen und token" "$out"
out="$(jq -r '[.services.control.environment.INTERNAL_TOKEN_VIDEO, .services.control.environment.VIDEO_ENABLED, .services.control.environment.VIDEO_RTMP_PORT, .services.control.environment.VIDEO_SRT_PORT] | join(" ")' <<< "$video" 2>&1)"
[ "$out" = "video-token-0123456789abcdef 0 1935 8890" ]
report $? "control kennt token, schalter und ports der annahme" "$out"
{ cat "$WORK/.env.video"; printf '%s\n' VIDEO_RTMP_PORT=11935 VIDEO_SRT_PORT=18890 VIDEO_ENABLED=1 VIDEO_INGEST_USER=1234:1234 VIDEO_INGEST_LOG_LEVEL=debug VIDEO_VOLUME_MB=2048 VIDEO_CPU_SHARES=512 VIDEO_OFFLINE_KEEP_SECONDS=60 VIDEO_CONTROL_TIMEOUT_SECONDS=9 VIDEO_FFMPEG_LOG_LEVEL=info VIDEO_INGEST_IMAGE=registry.test/mediamtx:9.9.9-ffmpeg; } > "$WORK/.env.video2"
out="$(video_config "$WORK/.env.video2" | jq -r '[([.services["video-ingest"].ports[] | "\(.published):\(.target)/\(.protocol)"] | join(" ")), .services["video-ingest"].user, .services["video-ingest"].environment.MTX_LOGLEVEL, .services.control.environment.VIDEO_RTMP_PORT, .services.control.environment.VIDEO_SRT_PORT, .services.control.environment.VIDEO_ENABLED] | join(" ")' 2>&1)"
[ "$out" = "11935:1935/tcp 18890:8890/udp 1234:1234 debug 11935 18890 1" ]
report $? "andere ports, nutzer und protokollstufe der annahme gelten, und control nennt dieselben ports" "$out"
out="$(video_config "$WORK/.env.video2" | jq -r '[.volumes.video.driver_opts.o, (.services["video-ingest"].cpu_shares | tostring), .services["video-ingest"].image, (.services["video-ingest"].environment | .VIDEO_OFFLINE_KEEP_SECONDS, .VIDEO_CONTROL_TIMEOUT_SECONDS, .VIDEO_FFMPEG_LOG_LEVEL)] | join(" ")' 2>&1)"
[ "$out" = "size=2048m,mode=1777 512 registry.test/mediamtx:9.9.9-ffmpeg 60 9 info" ]
report $? "andere werte für speicher, gewicht, abbild, aufräumfrist und protokoll von ffmpeg gelten" "$out"
out="$(video_config "$WORK/.env")"; rc=$?
[ "$rc" -ne 0 ] && grep -q "INTERNAL_TOKEN_VIDEO fehlt in .env" <<< "$out"
report $? "ohne token startet die annahme nicht und nennt den grund" "${out##*$'\n'}"
out="$(q '[.services | keys[] | select(. == "video-ingest")] | length')"
[ "$out" = 0 ]
report $? "ohne compose.video.yaml gibt es den dienst video-ingest nicht" "$out"

[ "$FAILURES" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; }
