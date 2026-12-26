#!/usr/bin/env bash
# Betrieb des Origin-Servers.
#   deploy.sh status               Versionen, Dienste, letzte Sicherungen
#   deploy.sh backup               Datenbank sichern und die Sicherung prüfen
#   deploy.sh deploy <version>     Encoder bauen, sichern, Abbilder holen, migrieren, starten, Gesundheit prüfen
#   deploy.sh rollback             Vorige Version starten (Datenbank bleibt, wie sie ist)
#   deploy.sh restore <datei> --yes  Datenbank aus einer Sicherung zurückholen (vorher wird der jetzige Stand gesichert)
#   deploy.sh remote-backup        Jetzt auf dem anderen Server sichern (BACKUP_REPOSITORY); startet den Dienst, falls er fehlt
#   deploy.sh remote-list          Sicherungen auf dem anderen Server zeigen
#   deploy.sh remote-restore <kennung|latest> --yes  Datenbank und Ersatzdateien vom anderen Server zurückholen
#   deploy.sh render               Einstellungen prüfen, compose.ports.yaml aus LEGACY_LISTENER_PORTS erzeugen
#   deploy.sh setup-code           Einrichtungscode für das erste Admin-Konto anzeigen
#   deploy.sh login-link <e-mail> [minuten] [--unlock]  Einmaligen Link erzeugen, der dieses Konto ohne Passwort anmeldet; --unlock hebt dabei eine Sperre auf
# Einstellungen stehen in .env (Vorlage .env.example), Abschnitt „deploy.sh“.
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="${DEPLOY_ENV_FILE:-$DIR/.env}"
PORTS_FILE="${DEPLOY_PORTS_FILE:-$DIR/compose.ports.yaml}"
TRAEFIK_ENV_FILE="${DEPLOY_TRAEFIK_ENV_FILE:-$DIR/traefik.env}"
REQUIRED_SERVICES=(traefik postgres control worker icecast encoder balancer logrotate vector)
# Dienste aus fremden Abbildern und Dienste, deren Abbild die Plattform veröffentlicht (den Encoder baut der Server selbst).
BASE_SERVICES=(traefik postgres logrotate vector)
PUBLISHED_SERVICES=(migrate control worker recorder icecast balancer)
BACKUP_FILE="$DIR/compose.backup.yaml"

say() { printf '%s\n' "$*"; }
fail() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }

[ -f "$ENV_FILE" ] || fail "Die Datei $ENV_FILE fehlt. Lege sie als Kopie von .env.example an und trage die Werte ein."

# Liest einen Wert aus .env, ohne die Datei auszuführen.
env_get() {
  local line
  line="$(grep -E "^$1=" "$ENV_FILE" | tail -n 1 || true)"
  printf '%s' "${line#*=}"
}
setting() { local value="${!1:-$(env_get "$1")}"; printf '%s' "${value:-$2}"; }

STATE_DIR="$(setting DEPLOY_STATE_DIR /srv/radio-platform)"
BACKUP_DIR="$STATE_DIR/backup"
HEALTH_TIMEOUT="$(setting DEPLOY_HEALTH_TIMEOUT 180)"
AUTO_ROLLBACK="$(setting DEPLOY_AUTO_ROLLBACK 1)"
KEEP_ICECAST="$(setting DEPLOY_KEEP_ICECAST 1)"
UPDATE_BASE_IMAGES="$(setting DEPLOY_UPDATE_BASE_IMAGES 1)"
BACKUP_KEEP="$(setting BACKUP_KEEP 0)"
IMAGE_KEEP="$(setting DEPLOY_IMAGE_KEEP 2)"
BUILD_CACHE_MAX="$(setting DEPLOY_BUILD_CACHE_MAX 10gb)"
DB_USER="$(setting POSTGRES_USER radio)"
DB_NAME="$(setting POSTGRES_DB radio)"
HEALTH_POLL="$(setting DEPLOY_HEALTH_POLL_SECONDS 3)"
ENCODER_SOURCE="$(setting ENCODER_SOURCE https://github.com/Cyber-reSh/radio-platform.git)"

[[ "$HEALTH_TIMEOUT" =~ ^[0-9]+$ ]] && [ "$HEALTH_TIMEOUT" -ge 10 ] && [ "$HEALTH_TIMEOUT" -le 3600 ] \
  || fail "DEPLOY_HEALTH_TIMEOUT muss eine Zahl von 10 bis 3600 sein (Sekunden), ist aber „$HEALTH_TIMEOUT“."
[[ "$AUTO_ROLLBACK" =~ ^[01]$ ]] || fail "DEPLOY_AUTO_ROLLBACK muss 0 oder 1 sein, ist aber „$AUTO_ROLLBACK“."
[[ "$KEEP_ICECAST" =~ ^[01]$ ]] \
  || fail "DEPLOY_KEEP_ICECAST muss 0 (Icecast startet bei jedem Ausrollen neu) oder 1 (Icecast läuft weiter, solange sein Abbild gleich bleibt) sein, ist aber „$KEEP_ICECAST“."
[[ "$UPDATE_BASE_IMAGES" =~ ^[01]$ ]] \
  || fail "DEPLOY_UPDATE_BASE_IMAGES muss 0 (fremde Abbilder bleiben beim Ausrollen, wie sie sind) oder 1 (sie werden mit aktualisiert) sein, ist aber „$UPDATE_BASE_IMAGES“."
[[ "$BACKUP_KEEP" =~ ^[0-9]+$ ]] || fail "BACKUP_KEEP muss eine Zahl sein (0 behält alle Sicherungen), ist aber „$BACKUP_KEEP“."
{ [ "$IMAGE_KEEP" = 0 ] || { [[ "$IMAGE_KEEP" =~ ^[0-9]+$ ]] && [ "$IMAGE_KEEP" -ge 2 ] && [ "$IMAGE_KEEP" -le 50 ]; }; } \
  || fail "DEPLOY_IMAGE_KEEP muss 0 (alle Abbilder behalten) oder eine Zahl von 2 bis 50 sein, ist aber „$IMAGE_KEEP“. Unter 2 fehlte dem Rückweg das Abbild der vorigen Version."
{ [ "$BUILD_CACHE_MAX" = 0 ] || [[ "${BUILD_CACHE_MAX,,}" =~ ^[1-9][0-9]*(b|kb|mb|gb)$ ]]; } \
  || fail "DEPLOY_BUILD_CACHE_MAX muss 0 (Build-Cache nicht anfassen) oder eine Größe wie 10gb oder 500mb sein, ist aber „$BUILD_CACHE_MAX“."
[[ "$ENCODER_SOURCE" =~ ^(https://|ssh://|git@)[^#[:space:]]+$ ]] \
  || fail "ENCODER_SOURCE muss die Adresse eines Git-Repositorys sein (https://, ssh:// oder git@, ohne # und Leerzeichen), ist aber „$ENCODER_SOURCE“. Das Tag der Version hängt deploy.sh selbst an."

mkdir -p "$BACKUP_DIR"
current_version() { cat "$STATE_DIR/current-version" 2>/dev/null || true; }
previous_version() { cat "$STATE_DIR/previous-version" 2>/dev/null || true; }

# Tägliche Sicherung auf einem anderen Server: Der Dienst „backup“ gehört dazu, sobald ein Ziel eingerichtet ist.
# BACKUP_SKIPPED nennt Versionen, für die es sein Abbild nicht gibt (Rückweg auf eine Version vor der Sicherung).
declare -A BACKUP_SKIPPED=()
REMOTE_BACKUP="$(setting BACKUP_REPOSITORY "")"
backup_active() { [ -n "$REMOTE_BACKUP" ] && [ -z "${BACKUP_SKIPPED[$1]:-}" ]; }
[ -z "$REMOTE_BACKUP" ] || PUBLISHED_SERVICES+=(backup)

# Edge-Server: Consul, eas und der Zertifikatsdienst (compose.edges.yaml) gehören dazu, sobald EDGE_DOMAIN gesetzt ist.
# EDGES_SKIPPED nennt Versionen, für die es das Abbild von eas nicht gibt (Rückweg auf eine Version vor den Edge-Servern).
EDGES_FILE="$DIR/compose.edges.yaml"
declare -A EDGES_SKIPPED=()
EDGE_DOMAIN_VALUE="$(setting EDGE_DOMAIN "")"
edges_active() { [ -n "$EDGE_DOMAIN_VALUE" ] && [ -z "${EDGES_SKIPPED[$1]:-}" ]; }
if [ -n "$EDGE_DOMAIN_VALUE" ]; then BASE_SERVICES+=(consul); PUBLISHED_SERVICES+=(eas edge-certificate); fi

# Video: Die Annahme per RTMP und SRT (compose.video.yaml) gehört dazu, sobald VIDEO_ENABLED=1 gesetzt ist.
VIDEO_FILE="$DIR/compose.video.yaml"
VIDEO_ENABLED_VALUE="$(setting VIDEO_ENABLED 0)"
[[ "$VIDEO_ENABLED_VALUE" =~ ^[01]$ ]] \
  || fail "VIDEO_ENABLED muss 0 (keine Annahme von Video) oder 1 sein, ist aber „$VIDEO_ENABLED_VALUE“."
# Vorgaben der Ports wie in compose.video.yaml und kürzeste Länge des Tokens wie in control.
VIDEO_RTMP_PORT_DEFAULT=1935
VIDEO_SRT_PORT_DEFAULT=8890
INTERNAL_TOKEN_VIDEO_MIN=16
# Vorgaben für Speicher, Rechenanteil und Aufräumen der Kodierung wie in compose.video.yaml.
VIDEO_VOLUME_MB_DEFAULT=512
VIDEO_CPU_SHARES_DEFAULT=256
VIDEO_OFFLINE_KEEP_SECONDS_DEFAULT=300
VIDEO_CONTROL_TIMEOUT_SECONDS_DEFAULT=5
VIDEO_FFMPEG_LOG_LEVEL_DEFAULT=warning
video_active() { [ "$VIDEO_ENABLED_VALUE" = 1 ]; }
! video_active || BASE_SERVICES+=(video-ingest)

# Abbild von Icecast je Version als Digest (leer: Compose nimmt das Tag der Version). Gefüllt von pin_icecast.
declare -A ICECAST_PINS=()
# Label, in dem images.yml die Kennung des Inhalts ablegt, aus dem ein Abbild entstand (bin/content-id).
CONTENT_LABEL=radio-platform.content-id

compose() {
  local version="$1"; shift
  local -a pin=() files=(-f "$DIR/compose.yaml" -f "$PORTS_FILE")
  ! backup_active "$version" || files+=(-f "$BACKUP_FILE")
  ! edges_active "$version" || files+=(-f "$EDGES_FILE")
  ! video_active || files+=(-f "$VIDEO_FILE")
  [ -z "${ICECAST_PINS[$version]:-}" ] || pin=(RADIO_ICECAST_IMAGE="${ICECAST_PINS[$version]}")
  env RADIO_VERSION="$version" "${pin[@]}" docker compose --project-directory "$DIR" --env-file "$ENV_FILE" \
    "${files[@]}" "$@"
}

# Icecast über ein Ausrollen weiterlaufen lassen: Compose legt einen Container neu an, sobald sich die Angabe seines
# Abbilds ändert, und das Tag mit der Version ändert sich bei jedem Ausrollen. Liegt das Abbild der Version auf dem
# Server, bekommt Compose es deshalb mit seinem Digest genannt. images.yml baut Icecast nur bei geändertem Inhalt neu;
# sonst trägt dasselbe Abbild das neue Tag, der Digest bleibt gleich und der Container bleibt stehen. Ohne Digest (ein
# selbst gebautes Abbild) oder mit DEPLOY_KEEP_ICECAST=0 gilt das Tag der Version.
# Folgen zwei Versionen so dicht aufeinander, dass der Bau der ersten noch läuft, entstehen aus demselben Inhalt zwei
# Abbilder mit verschiedenem Digest. Sie tragen dieselbe Kennung im Label: Läuft Icecast schon aus diesem Inhalt,
# bleibt deshalb sein Abbild das genannte.
pin_icecast() {
  local version="$1" ref digest content container running
  ICECAST_PINS[$version]=""
  [ "$KEEP_ICECAST" = 1 ] || return 0
  ref="$(compose "$version" config --images icecast 2>/dev/null | head -n 1 || true)"
  [ -n "$ref" ] || return 0
  digest="$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$ref" 2>/dev/null \
    | grep -F -- "${ref%:*}@sha256:" | head -n 1 || true)"
  [ -n "$digest" ] || return 0
  content="$(docker image inspect --format "{{index .Config.Labels \"$CONTENT_LABEL\"}}" "$ref" 2>/dev/null || true)"
  container="$(compose "$version" ps -q icecast 2>/dev/null | head -n 1 || true)"
  if [ -n "$content" ] && [ -n "$container" ] \
    && [ "$(docker inspect --format "{{index .Config.Labels \"$CONTENT_LABEL\"}}" "$container" 2>/dev/null || true)" = "$content" ]; then
    running="$(docker inspect --format '{{.Config.Image}}' "$container" 2>/dev/null || true)"
    # Nur ein Abbild mit Digest bleibt die Angabe: Ein Tag zeigte nach dem Aufräumen ins Leere.
    [[ "$running" != "${ref%:*}@sha256:"* ]] || digest="$running"
  fi
  ICECAST_PINS[$version]="$digest"
}

# Sagt vor dem Start, ob Icecast weiterläuft.
# Sagt an, welche fremden Dienste neu starten. Compose legt einen Container neu an, sobald sein Tag auf ein anderes
# Abbild zeigt oder sich seine Einstellungen ändern; der Probelauf nennt das vorher und ändert nichts. Die Datenbank wäre
# schon vor der Migration an der Reihe, deshalb kommt die Ansage direkt nach dem Holen der Abbilder.
declare -A BASE_RESTARTS=()
announce_base() {
  local version="$1" plan service
  BASE_RESTARTS=()
  if ! plan="$(compose "$version" --dry-run up -d 2>&1)"; then
    say "Hinweis: Der Probelauf „docker compose --dry-run up -d“ ist gescheitert. Ob Traefik oder die Datenbank neu starten, zeigt sich erst beim Start. Das Ausrollen geht weiter."
    return 0
  fi
  for service in "${BASE_SERVICES[@]}"; do
    [[ "$plan" =~ -$service-[0-9]+[[:space:]]+Recreate([[:space:]]|$) ]] || continue
    BASE_RESTARTS[$service]=1
    case "$service" in
      traefik) say "Traefik startet mit neuem Abbild oder neuen Einstellungen neu: Alle Hörer und Zuspielungen werden dabei einmal getrennt und verbinden danach neu." ;;
      postgres) say "Die Datenbank startet mit neuem Abbild oder neuen Einstellungen neu: Oberfläche und Statistik warten solange, die Streams laufen weiter." ;;
      *) say "$service startet mit neuem Abbild oder neuen Einstellungen neu, die Streams laufen weiter." ;;
    esac
  done
}

announce_icecast() {
  local version="$1" pin="${ICECAST_PINS[$1]:-}" container running
  [ -n "$pin" ] || return 0
  container="$(compose "$version" ps -q icecast 2>/dev/null | head -n 1 || true)"
  [ -n "$container" ] || return 0
  running="$(docker inspect --format '{{.Config.Image}}' "$container" 2>/dev/null || true)"
  if [ "$running" = "$pin" ] && [ -n "${BASE_RESTARTS[traefik]:-}" ]; then
    say "Das Abbild von Icecast ist in Version $version unverändert: Icecast läuft weiter. Die Verbindungen der Hörer trennt in diesem Lauf der Neustart von Traefik."
  elif [ "$running" = "$pin" ]; then
    say "Das Abbild von Icecast ist in Version $version unverändert: Icecast läuft weiter und die Hörer bleiben verbunden, solange auch seine Einstellungen gleich sind."
  else
    say "Das Abbild von Icecast hat sich mit Version $version geändert: Icecast startet neu, die Hörer verbinden danach neu."
  fi
}

# Fehlt das Abbild der Sicherung für eine Version, startet sie ohne diesen Dienst: Der Rückweg auf eine ältere Version
# darf daran nicht scheitern.
check_backup_image() {
  local version="$1" ref
  backup_active "$version" || return 0
  # Compose nennt auch das Abbild der Datenbank, weil die Sicherung von ihr abhängt.
  ref="$(compose "$version" config --images backup 2>/dev/null | grep '/radio-platform-backup:' || true)"
  [ -n "$ref" ] || return 0
  docker image inspect --format '{{.Id}}' "$ref" > /dev/null 2>&1 && return 0
  compose "$version" pull --quiet backup > /dev/null 2>&1 && return 0
  BACKUP_SKIPPED[$version]=1
  say "Hinweis: Das Abbild $ref gibt es nicht oder es ließ sich nicht holen. Version $version startet ohne die tägliche Sicherung auf dem anderen Server; sie setzt aus, bis eine Version mit ihr läuft."
}

# Dasselbe für die Edge-Server: Fehlt das Abbild von eas für eine Version, startet sie ohne Consul, eas und den
# Zertifikatsdienst. Laufende Edge-Server senden weiter; neue kommen erst mit einer Version dazu, die eas mitbringt.
check_edges_image() {
  local version="$1" ref
  edges_active "$version" || return 0
  ref="$(compose "$version" config --images eas 2>/dev/null | grep '/radio-platform-eas:' || true)"
  [ -n "$ref" ] || return 0
  docker image inspect --format '{{.Id}}' "$ref" > /dev/null 2>&1 && return 0
  compose "$version" pull --quiet eas > /dev/null 2>&1 && return 0
  EDGES_SKIPPED[$version]=1
  say "Hinweis: Das Abbild $ref gibt es nicht oder es ließ sich nicht holen. Version $version startet ohne die Dienste der Edge-Server; laufende Edge-Server senden weiter, neue kommen erst wieder mit einer Version dazu, die eas mitbringt."
}

# Kennt das Abbild von control den Mitschnitt? Er kam zusammen mit RECORDINGS_DIR. Beim Rückweg auf eine ältere Version
# bleibt der Dienst aus, sonst startete er dort endlos neu. Liegt das Abbild noch nicht hier, zählt es als neu.
recorder_supported() {
  local version="$1" ref variables
  ref="$(compose "$version" config --images recorder 2>/dev/null | grep '/radio-platform-control:' || true)"
  [ -n "$ref" ] || return 0
  variables="$(docker image inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$ref" 2>/dev/null)" || return 0
  [[ $'\n'"$variables" == *$'\n'RECORDINGS_DIR=* ]]
}

# Startet die Dienste einer Version; Icecast bekommt vorher sein Abbild mit Digest.
up() {
  local version="$1"; shift
  local -a scale=()
  check_backup_image "$version"
  check_edges_image "$version"
  pin_icecast "$version"
  if ! recorder_supported "$version"; then
    scale=(--scale recorder=0)
    say "Hinweis: Version $version kennt den Mitschnitt noch nicht. Er setzt aus, bis wieder eine Version mit ihm läuft; vorhandene Dateien bleiben liegen."
  fi
  compose "$version" up -d "${scale[@]}" "$@"
}

# Auch die Annahme von Video gehört nicht zu den Diensten, ohne die nichts sendet.
check_video() {
  local version="$1" lines
  video_active || return 0
  lines="$(compose "$version" ps --format '{{.Service}} {{.State}} {{.Health}}' 2>/dev/null || true)"
  grep -Eq '^video-ingest running' <<< "$lines" \
    || say "Hinweis: Die Annahme von Video (Dienst „video-ingest“) läuft nicht. Die Streams sind davon nicht betroffen; den Grund zeigt „docker logs radio-platform-video-ingest-1“."
}

# Der Mitschnitt gehört nicht zu den Diensten, ohne die nichts sendet: Fehlt er, bleibt die neue Version trotzdem aktiv.
check_recorder() {
  local version="$1" lines
  recorder_supported "$version" || return 0
  lines="$(compose "$version" ps --format '{{.Service}} {{.State}} {{.Health}}' 2>/dev/null || true)"
  grep -Eq '^recorder running' <<< "$lines" \
    || say "Hinweis: Der Mitschnitt (Dienst „recorder“) läuft nicht. Die Streams sind davon nicht betroffen; den Grund zeigt „docker compose logs recorder“."
}

# Abbilder einer Version mit ihren Tags, auch das von Icecast.
tagged_images() {
  local version="$1"
  ICECAST_PINS[$version]=""
  compose "$version" config --images 2>/dev/null | sort -u
}

# Ganze Zahl aus .env mit Vorgabe und Grenzen; der Hinweis sagt, wofür sie steht.
number_setting() {
  local name="$1" default="$2" min="$3" max="$4" hint="$5" value
  value="$(setting "$name" "$default")"
  [[ "$value" =~ ^[0-9]+$ ]] && [ "$value" -ge "$min" ] && [ "$value" -le "$max" ] \
    || fail "$name muss eine ganze Zahl von $min bis $max sein ($hint), ist aber „$value“."
}

# Worker-Betrieb von control und Prüfung der Datenbankverbindung; dieselben Grenzen prüft das Abbild beim Start.
check_control_settings() {
  local persistent
  number_setting CONTROL_WORKERS 4 0 64 "Worker, die Anfragen an control gleichzeitig beantworten; 0 startet den klassischen Betrieb"
  number_setting CONTROL_WORKER_MAX_REQUESTS 500 0 1000000 "Anfragen, nach denen ein Worker frisch startet; 0 lässt ihn durchlaufen"
  number_setting DATABASE_IDLE_CHECK_SECONDS 2 0 3600 "Sekunden Ruhe, nach denen control die Verbindung zur Datenbank vorab prüft; 0 schaltet die Prüfung ab"
  number_setting DATABASE_JIT 0 0 1 "1 lässt PostgreSQL größere Abfragen erst in Maschinencode übersetzen"
  number_setting AGENT_ROLLBACK_ATTEMPTS 3 0 20 "Abbrüche eines geänderten Encoder-Skripts, nach denen die vorherige Fassung läuft; 0 schaltet das ab"
  number_setting HLS_VOLUME_MB 256 16 8192 "MB Arbeitsspeicher für Listen und Segmente von HLS"
  persistent="$(setting SESSION_DB_PERSISTENT 1)"
  [[ "$persistent" =~ ^[01]$ ]] \
    || fail "SESSION_DB_PERSISTENT muss 1 (Verbindung der Sitzungen bleibt bestehen) oder 0 (neue Verbindung je Anfrage) sein, ist aber „$persistent“."
}

# Schlüssel, mit dem der Verteiler die Links auf HLS-Segmente signiert. Fehlt er, entsteht er hier einmal und steht
# danach in .env: So bekommt eine bestehende Installation HLS beim Ausrollen, und jeder Neustart nutzt denselben
# Schlüssel. Die Meldung nennt nur die Datei, nie den Wert.
HLS_SIGNING_KEY_MIN=32
ensure_hls_key() {
  # Zeichenklassen zählen hier nach Bytes: Umlaute gelten in keiner Sprachumgebung als Buchstaben des Schlüssels.
  local key LC_ALL=C
  key="$(setting HLS_SIGNING_KEY "")"
  if [ -n "$key" ]; then
    [ "${#key}" -ge "$HLS_SIGNING_KEY_MIN" ] && [[ "$key" =~ ^[A-Za-z0-9._-]+$ ]] \
      || fail "HLS_SIGNING_KEY muss mindestens $HLS_SIGNING_KEY_MIN Zeichen aus Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich haben. Erzeuge ihn mit „openssl rand -hex 32“ und trage ihn in $ENV_FILE ein, oder lösche die Zeile: Dann erzeugt deploy.sh ihn."
    return 0
  fi
  [ -w "$ENV_FILE" ] \
    || fail "HLS_SIGNING_KEY fehlt, und $ENV_FILE lässt sich nicht beschreiben. Erzeuge den Schlüssel mit „openssl rand -hex 32“ und trage ihn dort ein."
  key="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
  [[ "$key" =~ ^[0-9a-f]{64}$ ]] \
    || fail "Für HLS_SIGNING_KEY ließ sich kein Zufall lesen (/dev/urandom). Erzeuge den Schlüssel mit „openssl rand -hex 32“ und trage ihn in $ENV_FILE ein."
  # Eine leere Zeile „HLS_SIGNING_KEY=“ aus der Vorlage weicht dem Wert; die Datei endet danach mit einem Zeilenumbruch.
  sed -i '/^HLS_SIGNING_KEY=[[:space:]]*$/d' "$ENV_FILE"
  [ -z "$(tail -c 1 "$ENV_FILE")" ] || printf '\n' >> "$ENV_FILE"
  printf 'HLS_SIGNING_KEY=%s\n' "$key" >> "$ENV_FILE"
  say "HLS_SIGNING_KEY fehlte. deploy.sh hat einen Schlüssel erzeugt und in $ENV_FILE eingetragen."
}

# Annahme von Video: Ports, unter denen Sender sie erreichen, und das Token, mit dem sie sich bei control ausweist.
# Das Token steht in der Adresse, die MediaMTX aufruft; deshalb sind nur Zeichen erlaubt, die dort nichts bedeuten.
check_video_settings() {
  local name port range start end token LC_ALL=C
  video_active || return 0
  for name in VIDEO_RTMP_PORT VIDEO_SRT_PORT; do
    port="$(setting "$name" "$([ "$name" = VIDEO_RTMP_PORT ] && echo "$VIDEO_RTMP_PORT_DEFAULT" || echo "$VIDEO_SRT_PORT_DEFAULT")")"
    [[ "$port" =~ ^[0-9]{1,5}$ ]] && [ "$port" -ge 1 ] && [ "$port" -le 65535 ] \
      || fail "$name muss ein Port von 1 bis 65535 sein, ist aber „$port“."
  done
  local entry min max meaning value
  while IFS='|' read -r name min max meaning; do
    entry="${name}_DEFAULT"; value="$(setting "$name" "${!entry}")"
    [[ "$value" =~ ^[0-9]{1,6}$ ]] && [ "$value" -ge "$min" ] && [ "$value" -le "$max" ] \
      || fail "$name muss eine ganze Zahl von $min bis $max sein ($meaning), ist aber „$value“."
  done <<'EOF'
VIDEO_VOLUME_MB|64|65536|MB für Listen und Segmente im Arbeitsspeicher
VIDEO_CPU_SHARES|2|4096|Gewicht der Rechenzeit, andere Dienste zählen 1024
VIDEO_OFFLINE_KEEP_SECONDS|30|86400|Sekunden, nach denen ein Sender ohne Bild seinen Speicher freigibt
VIDEO_CONTROL_TIMEOUT_SECONDS|1|60|Sekunden, die die Annahme auf control wartet
EOF
  value="$(setting VIDEO_FFMPEG_LOG_LEVEL "$VIDEO_FFMPEG_LOG_LEVEL_DEFAULT")"
  case "$value" in error|warning|info) ;; *) fail "VIDEO_FFMPEG_LOG_LEVEL muss error, warning oder info sein, ist aber „$value“." ;; esac
  # RTMP läuft über TCP wie Traefik, Verteiler und die Sendeprogramme; SRT nutzt UDP und stößt mit ihnen nicht zusammen.
  port="$(setting VIDEO_RTMP_PORT "$VIDEO_RTMP_PORT_DEFAULT")"
  case "$port" in 80|443|8080) fail "Port $port aus VIDEO_RTMP_PORT ist schon belegt (Traefik oder Verteiler). Wähle einen anderen, etwa $VIDEO_RTMP_PORT_DEFAULT." ;; esac
  range="$(setting ENCODER_PORT_RANGE 8100-8299)"; start="${range%-*}"; end="${range#*-}"
  if [[ "$start" =~ ^[0-9]+$ ]] && [[ "$end" =~ ^[0-9]+$ ]] && [ "$port" -ge "$start" ] && [ "$port" -le "$end" ]; then
    fail "Port $port aus VIDEO_RTMP_PORT liegt im Bereich der Sendeprogramme ($range). Ändere einen der beiden Werte."
  fi
  token="$(setting INTERNAL_TOKEN_VIDEO "")"
  if [ -n "$token" ]; then
    [ "${#token}" -ge "$INTERNAL_TOKEN_VIDEO_MIN" ] && [[ "$token" =~ ^[A-Za-z0-9._-]+$ ]] \
      || fail "INTERNAL_TOKEN_VIDEO muss mindestens $INTERNAL_TOKEN_VIDEO_MIN Zeichen aus Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich haben. Erzeuge es mit „openssl rand -hex 24“ und trage es in $ENV_FILE ein oder lass die Zeile leer, dann erzeugt deploy.sh es."
    return 0
  fi
  [ -w "$ENV_FILE" ] \
    || fail "INTERNAL_TOKEN_VIDEO fehlt, und $ENV_FILE lässt sich nicht beschreiben. Erzeuge das Token mit „openssl rand -hex 24“ und trage es dort ein."
  token="$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')"
  [[ "$token" =~ ^[0-9a-f]{48}$ ]] \
    || fail "Für INTERNAL_TOKEN_VIDEO ließ sich kein Zufall lesen (/dev/urandom). Erzeuge das Token mit „openssl rand -hex 24“ und trage es in $ENV_FILE ein."
  sed -i '/^INTERNAL_TOKEN_VIDEO=[[:space:]]*$/d' "$ENV_FILE"
  [ -z "$(tail -c 1 "$ENV_FILE")" ] || printf '\n' >> "$ENV_FILE"
  printf 'INTERNAL_TOKEN_VIDEO=%s\n' "$token" >> "$ENV_FILE"
  say "INTERNAL_TOKEN_VIDEO fehlte. deploy.sh hat ein Token erzeugt und in $ENV_FILE eingetragen."
}

# Einstellungen der Statistik: Zugriffsprotokoll, Rotation und Lieferung an control.
check_stats_settings() {
  local token
  number_setting LOG_ROTATE_INTERVAL 3600 60 86400 "Sekunden zwischen zwei Drehungen des Zugriffsprotokolls"
  number_setting LOG_RETENTION_DAYS 7 1 90 "Tage, die gedrehte Zugriffsprotokolle auf dem Server bleiben"
  number_setting VECTOR_BUFFER_MAX_BYTES 2147483648 268435488 1099511627776 "Byte, die Vector puffert, solange control nicht antwortet"
  number_setting VECTOR_BATCH_MAX_EVENTS 1000 1 5000 "Zeilen je Lieferung an control, höchstens stats.ingest_max_lines"
  number_setting VECTOR_MAX_FIELD_LENGTH 1000 200 4000 "Zeichen, auf die Vector User-Agent, Referer und Pfad kürzt"
  token="$(setting INGEST_TOKEN "")"
  [ "${#token}" -ge 32 ] \
    || fail "INGEST_TOKEN fehlt oder ist kürzer als 32 Zeichen. Erzeuge es mit „openssl rand -hex 32“, trage es in .env ein und als „origin=<token>“ in INGEST_TOKENS."
}

# Tägliche Sicherung auf einem anderen Server. Dieselben Grenzen prüft backup/radio-backup.sh im Betrieb.
check_backup_settings() {
  local key hosts file value
  [ -n "$REMOTE_BACKUP" ] || return 0
  [ "$(setting BACKUP_PASSWORD "" | wc -c)" -ge 20 ] \
    || fail "BACKUP_PASSWORD fehlt oder ist kürzer als 20 Zeichen. Mit diesem Kennwort verschlüsselt restic die Sicherung. Erzeuge es mit „openssl rand -hex 32“ und leg es auch im Tresor ab: Ohne das Kennwort lässt sich die Sicherung nicht öffnen."
  case "$REMOTE_BACKUP" in
    s3:http://?*/?*|s3:https://?*/?*)
      [ -n "$(setting BACKUP_S3_ACCESS_KEY "")" ] && [ -n "$(setting BACKUP_S3_SECRET_KEY "")" ] \
        || fail "Für das Ziel $REMOTE_BACKUP fehlen BACKUP_S3_ACCESS_KEY oder BACKUP_S3_SECRET_KEY. Trag den Zugang des anderen Servers in .env ein." ;;
    sftp:?*)
      key="$(setting BACKUP_SSH_KEY_FILE backup-ssh/id_ed25519)"; hosts="$(setting BACKUP_SSH_KNOWN_HOSTS_FILE backup-ssh/known_hosts)"
      for file in "$key" "$hosts"; do
        [ -s "$DIR/$file" ] \
          || fail "Für das Ziel $REMOTE_BACKUP fehlt $DIR/$file. Leg den privaten Schlüssel und die bekannten Server an (README, Abschnitt „Tägliche Sicherung auf einem anderen Server“)."
      done ;;
    *) fail "BACKUP_REPOSITORY muss mit s3:https:// oder sftp: beginnen und einen Ordner nennen, etwa s3:https://s3.example.org/radio-backup/origin, ist aber „$REMOTE_BACKUP“. Leer lassen schaltet die Sicherung auf einem anderen Server ab." ;;
  esac
  value="$(setting BACKUP_TIME 03:15)"
  [[ "$value" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]] || fail "BACKUP_TIME muss eine Uhrzeit wie 03:15 sein, ist aber „$value“."
  value="$(setting BACKUP_MEMORY_LIMIT 0)"
  [[ "$value" =~ ^(0|[1-9][0-9]*[kmg])$ ]] || fail "BACKUP_MEMORY_LIMIT muss 0 (keine Grenze) oder eine Zahl mit k, m oder g sein, etwa 512m, ist aber „$value“."
  number_setting BACKUP_RETRY_MINUTES 60 1 1440 "Minuten bis zum nächsten Versuch nach einem Fehlschlag"
  number_setting BACKUP_TIMEOUT_MINUTES 240 1 1440 "Minuten, nach denen ein Lauf abbricht"
  number_setting BACKUP_KEEP_WITHIN_DAYS 3 0 365 "Tage, aus denen jede Sicherung bleibt"
  number_setting BACKUP_KEEP_DAILY 14 1 3650 "tägliche Sicherungen, die bleiben"
  number_setting BACKUP_KEEP_WEEKLY 8 0 520 "wöchentliche Sicherungen, die bleiben"
  number_setting BACKUP_KEEP_MONTHLY 12 0 240 "monatliche Sicherungen, die bleiben"
  number_setting BACKUP_CHECK_INTERVAL_DAYS 7 0 365 "Tage zwischen zwei Prüfungen des anderen Servers; 0 schaltet sie ab"
  number_setting BACKUP_CHECK_READ_PERCENT 10 1 100 "Prozent der Daten, die eine Prüfung ganz zurückliest"
  number_setting BACKUP_UPLOAD_LIMIT_KIB 10240 0 10485760 "KiB je Sekunde beim Hochladen; 0 heißt ohne Grenze"
  number_setting BACKUP_INCLUDE_CONFIG 1 0 1 "1 sichert auch .env und traefik.env"
  number_setting BACKUP_CPU_WEIGHT 128 "$CPU_WEIGHT_MIN" "$CPU_WEIGHT_MAX" "CPU-Gewicht der Sicherung; ein Dienst ohne Angabe hat 1024"
}

# Edge-Server. Dieselben Grenzen prüfen eas, control und der Zertifikatsdienst beim Start.
check_edge_settings() {
  local value entry name
  [ -n "$EDGE_DOMAIN_VALUE" ] || return 0
  [[ "$EDGE_DOMAIN_VALUE" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$ ]] \
    || fail "EDGE_DOMAIN muss eine Domain sein, etwa edge.radio.example, ist aber „$EDGE_DOMAIN_VALUE“. Unter ihr bekommt jeder Edge-Server seinen Namen; leer lassen schaltet die Edge-Server ab."
  value="$(setting INTERNAL_TOKEN_EAS "")"
  [ "${#value}" -ge 16 ] \
    || fail "INTERNAL_TOKEN_EAS fehlt oder ist kürzer als 16 Zeichen. Mit ihm meldet sich eas bei control an. Erzeuge es mit „openssl rand -hex 24“ und trage es in .env ein."
  value="$(setting EAS_NSS_TOKEN "")"
  [[ "$value" =~ ^[A-Za-z0-9._-]{16,}$ ]] \
    || fail "EAS_NSS_TOKEN fehlt, ist kürzer als 16 Zeichen oder enthält andere Zeichen als Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich. Mit ihm fragt eas die Messwerte der Edge-Server ab. Erzeuge es mit „openssl rand -hex 24“ und trage es in .env ein."
  value="$(setting EAS_CLOUD_PROVIDER hetzner)"
  case "$value" in
    hetzner) [ -n "$(setting HCLOUD_TOKEN "")" ] \
      || fail "HCLOUD_TOKEN fehlt. Mit diesem Zugang legt eas die Edge-Server bei Hetzner an und entfernt sie. Lege im Projekt der Hetzner Cloud ein Token mit Lese- und Schreibrecht an und trage es in .env ein." ;;
    mock) ;;
    *) fail "EAS_CLOUD_PROVIDER kennt hetzner und mock (Attrappe für den lokalen Lauf), ist aber „$value“." ;;
  esac
  value="$(setting EAS_DNS_PROVIDER cloudflare)"
  case "$value" in
    cloudflare) [ -n "$(setting CLOUDFLARE_API_TOKEN "")" ] && [ -n "$(setting CLOUDFLARE_ZONE_ID "")" ] \
      || fail "CLOUDFLARE_API_TOKEN oder CLOUDFLARE_ZONE_ID fehlt. Mit diesem Zugang trägt eas die Namen der Edge-Server unter $EDGE_DOMAIN_VALUE ein. Lege bei Cloudflare ein Token mit dem Recht „DNS bearbeiten“ für die Zone an und trage Token und Kennung der Zone in .env ein." ;;
    mock) ;;
    *) fail "EAS_DNS_PROVIDER kennt cloudflare und mock (Attrappe für den lokalen Lauf), ist aber „$value“." ;;
  esac
  # Weitere Einstellungen für alle Edge-Server; control prüft sie beim Start genauso.
  value="$(setting EDGE_ENV "")"
  while IFS= read -r entry; do
    entry="${entry#"${entry%%[![:space:]]*}"}"; entry="${entry%"${entry##*[![:space:]]}"}"
    [ -n "$entry" ] || continue
    # Die Länge steht als eigene Prüfung da: Manche Systeme lassen in Mustern nur Wiederholungen bis 255 zu.
    [[ "$entry" =~ ^[A-Z][A-Z0-9_]{0,63}=[^[:space:],]*$ ]] && [ "${#entry}" -le 565 ] \
      || fail "EDGE_ENV enthält den Eintrag „$entry“, der sich nicht lesen lässt. Erwartet werden Einträge der Form NAME=wert, durch Komma getrennt, etwa ICECAST_MAX_CLIENTS=8000,RELAY_UPDATE_SECONDS=30."
    name="${entry%%=*}"
    case " CONTROL_URL EDGE_TOKEN RELAY_PASSWORD RELAY_AUTH EDGE_HOSTNAME EDGE_FQDN NODE_GROUP NSS_TOKEN ORIGIN_URL ICECAST_IMAGE NSS_IMAGE " in
      *" $name "*) fail "EDGE_ENV darf $name nicht setzen: Diesen Wert vergibt die Plattform je Edge-Server selbst. Entferne den Eintrag." ;;
    esac
  done <<< "${value//,/$'\n'}"
  number_setting EDGE_CERTIFICATE_INTERVAL_SECONDS 3600 60 86400 "Sekunden zwischen zwei Prüfungen, ob Traefik das Zertifikat der Edge-Server erneuert hat"
  number_setting EAS_DNS_TTL_SECONDS 60 60 86400 "Sekunden, die ein Name eines Edge-Servers im Zwischenspeicher bleiben darf"
  number_setting EAS_EDGE_PORT 443 1 65535 "Port, auf dem ein Edge-Server Messwerte und Prüfadresse anbietet"
  number_setting EAS_TICK_SECONDS 5 1 300 "Sekunden zwischen zwei Abgleichen von eas"
  number_setting EAS_RETRY_BACKOFF_SECONDS 60 1 3600 "Sekunden bis zum nächsten Versuch nach einem Fehler beim Anbieter"
  number_setting EAS_HTTP_TIMEOUT_SECONDS 15 1 120 "Sekunden, die eas auf eine Antwort von Anbieter, Consul oder control wartet"
  number_setting EAS_NSS_RECONNECT_SECONDS 5 1 300 "Sekunden bis zur neuen Verbindung zum Messdienst eines Edge-Servers"
  number_setting EAS_SCALE_COOLDOWN_SECONDS 120 5 3600 "Sekunden Ruhe je Gruppe nach einer Änderung der Serverzahl"
  number_setting EAS_REPORT_SECONDS 15 5 300 "Sekunden zwischen zwei Berichten an control"
  number_setting EAS_CLOUD_SYNC_SECONDS 60 10 3600 "Sekunden zwischen zwei Abgleichen mit der Serverliste des Anbieters"
  number_setting EAS_RETIRE_FLUSH_SECONDS 20 0 600 "Sekunden, die ein Edge-Server nach dem Trennen seiner Hörer noch steht, bevor eas ihn löscht"
  number_setting EAS_EDGE_CHECK_INTERVAL_SECONDS 10 1 300 "Sekunden zwischen zwei Prüfungen eines Edge-Servers durch Consul"
  number_setting EAS_EDGE_CHECK_TIMEOUT_SECONDS 3 1 60 "Sekunden, die eine solche Prüfung dauern darf"
  number_setting EAS_PROVISION_TIMEOUT_SECONDS 900 60 7200 "Sekunden, die ein neuer Edge-Server bis zur Bereitschaft brauchen darf"
  number_setting EAS_NODE_LOST_SECONDS 600 30 86400 "Sekunden ohne Lebenszeichen, nach denen ein Edge-Server als verloren gilt"
  number_setting EAS_STATS_MAX_AGE_SECONDS 30 2 600 "Sekunden, die ein Messwert eines Edge-Servers alt sein darf"
  number_setting BALANCER_EDGE_REFRESH_SECONDS 5 1 300 "Sekunden zwischen zwei Abfragen des Verteilers nach den Edge-Servern"
  number_setting BALANCER_EDGE_POOL_MAX_AGE_SECONDS 60 5 3600 "Sekunden, die der letzte Stand der Edge-Server weiter gilt, wenn Consul nicht antwortet"
  number_setting BALANCER_EDGE_TIMEOUT_SECONDS 3 1 60 "Sekunden, die der Verteiler auf eine Antwort von Consul wartet"
  number_setting BALANCER_EDGE_MIN_FREE_PERCENT 5 0 90 "Anteil freier Bandbreite in Prozent, ab dem ein Edge-Server neue Hörer bekommt"
  [ -f "$TRAEFIK_ENV_FILE" ] && grep -Eq '^[A-Za-z_][A-Za-z0-9_]*=.+' "$TRAEFIK_ENV_FILE" \
    || say "Hinweis: Ohne Zugangsdaten des DNS-Anbieters in $TRAEFIK_ENV_FILE holt Traefik kein Zertifikat für *.$EDGE_DOMAIN_VALUE. Neue Edge-Server werden dann nicht bereit; die Seite „Edge-Server“ meldet das fehlende Zertifikat."
}

# Altports aus LEGACY_LISTENER_PORTS: Traefik nimmt sie an (Docker gibt sie frei) und reicht sie an denselben Port des
# Verteilers weiter, der dafür zusätzlich auf ihnen lauscht.
# Zugangsdaten des DNS-Anbieters für die Zertifikate (traefik.env). Fehlen sie, läuft render weiter und sagt, was
# das bedeutet: Traefik meldet dann bei jedem Versuch „cannot get ACME client“ und holt keine Zertifikate.
check_acme_credentials() {
  local front ingest
  if [ -f "$TRAEFIK_ENV_FILE" ] && grep -Eq '^[A-Za-z_][A-Za-z0-9_]*=.+' "$TRAEFIK_ENV_FILE"; then
    return 0
  fi
  front="$(setting FRONT_PROXY_NETWORK "")"
  ingest="$(setting INGEST_DOMAIN "in.$(setting PLATFORM_DOMAIN "")")"
  say "Hinweis: $TRAEFIK_ENV_FILE fehlt oder enthält keinen Wert. Traefik holt damit keine Zertifikate und meldet das im Protokoll („cannot get ACME client“)."
  if [ -n "$front" ]; then
    say "  Solange der vorgelagerte Proxy (FRONT_PROXY_NETWORK=$front) TLS für Oberfläche und Streams beendet, laufen beide weiter."
    say "  Die Zuspielung mit TLS über <kürzel>.$ingest bekommt aber nur ein selbst erzeugtes Zertifikat von Traefik; Sendeprogramme, die das Zertifikat prüfen, lehnen es ab."
  else
    say "  Oberfläche, Streams und Zuspielung sind dann nur mit einem selbst erzeugten Zertifikat erreichbar; Browser und Player warnen davor."
  fi
  say "  Abhilfe: traefik.env mit den Zugangsdaten des DNS-Anbieters anlegen (README, Schritt 4), danach „deploy.sh render“ und die Dienste neu starten."
}

# Zone für Zertifikate eigener Domains über DNS-Alias: ein gültiger Name in der Zone von PLATFORM_DOMAIN, die der
# DNS-Anbieter verwaltet, oder ausdrücklich eine fremde Zone (ACME_ALIAS_DOMAIN_EXTERNAL=1).
check_acme_alias() {
  local alias domain external
  alias="$(setting ACME_ALIAS_DOMAIN "")"
  [ -z "$alias" ] && return 0
  alias="${alias%.}"; alias="${alias,,}"
  [[ "$alias" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] \
    || fail "ACME_ALIAS_DOMAIN „$alias“ ist kein gültiger Domainname. Erwartet wird etwa acme.<domain>; leer lassen schaltet DNS-Alias ab."
  domain="$(setting PLATFORM_DOMAIN "")"
  external="$(setting ACME_ALIAS_DOMAIN_EXTERNAL 0)"
  [[ "$external" =~ ^[01]$ ]] || fail "ACME_ALIAS_DOMAIN_EXTERNAL muss 0 oder 1 sein, ist aber „$external“."
  if [ "$external" = 0 ] && [ "$alias" != "$domain" ] && [[ "$alias" != *".$domain" ]]; then
    fail "ACME_ALIAS_DOMAIN $alias liegt nicht unter PLATFORM_DOMAIN ($domain). Traefik kann TXT-Einträge nur in Zonen von ACME_DNS_PROVIDER schreiben. Nimm etwa acme.$domain oder setze ACME_ALIAS_DOMAIN_EXTERNAL=1, wenn der Anbieter auch diese Zone verwaltet."
  fi
}

# Ablage des Mitschnitts: leer nimmt ein Docker-Volume, sonst ein Ordner auf dem Server, etwa auf einer eigenen Platte.
check_recording_settings() {
  local path
  path="$(setting RECORDINGS_PATH "")"
  [ -n "$path" ] || return 0
  [[ "$path" =~ ^/[A-Za-z0-9._/-]+$ ]] && [[ "$path" != *..* ]] \
    || fail "RECORDINGS_PATH muss leer oder ein ganzer Pfad auf dem Server sein (Buchstaben, Ziffern, . _ - /), etwa /mnt/aufnahmen, ist aber „$path“."
  [ -d "$path" ] \
    || fail "Den Ordner $path aus RECORDINGS_PATH gibt es nicht. Ist die Platte eingehängt? Lege ihn sonst an: mkdir -p $path && chown 10002 $path"
}

render() {
  local raw ports=() listen="0.0.0.0:8080" range start end port front service ingest_legacy public ocaml traefik_ports=()
  check_stats_settings
  check_control_settings
  ensure_hls_key
  check_video_settings
  check_backup_settings
  check_edge_settings
  check_recording_settings
  raw="$(setting LEGACY_LISTENER_PORTS "")"
  range="$(setting ENCODER_PORT_RANGE 8100-8299)"
  start="${range%-*}"; end="${range#*-}"
  IFS=',' read -r -a items <<< "${raw// /}"
  for port in "${items[@]}"; do
    [ -z "$port" ] && continue
    [[ "$port" =~ ^[0-9]+$ ]] && [ "$port" -ge 1 ] && [ "$port" -le 65535 ] \
      || fail "LEGACY_LISTENER_PORTS enthält „$port“. Erlaubt sind Portnummern von 1 bis 65535, durch Komma getrennt."
    case "$port" in 80|443|8080) fail "Port $port in LEGACY_LISTENER_PORTS ist schon belegt (Traefik oder Verteiler). Nimm ihn aus der Liste." ;; esac
    if [ "$port" -ge "$start" ] && [ "$port" -le "$end" ]; then
      fail "Port $port aus LEGACY_LISTENER_PORTS liegt im Bereich der Sendeprogramme ($range). Ändere einen der beiden Werte."
    fi
    ports+=("$port"); listen="$listen,0.0.0.0:$port"
  done
  # Zuspielung ohne TLS (INGEST_LEGACY_PORT, 0 schaltet sie ab) und direkte Ports der Sendeprogramme.
  ingest_legacy="$(setting INGEST_LEGACY_PORT 8000)"
  [ "$ingest_legacy" = 0 ] && ingest_legacy=""
  if [ -n "$ingest_legacy" ]; then
    [[ "$ingest_legacy" =~ ^[0-9]+$ ]] && [ "$ingest_legacy" -ge 1 ] && [ "$ingest_legacy" -le 65535 ] \
      || fail "INGEST_LEGACY_PORT muss ein Port von 1 bis 65535 sein, etwa 8000, ist aber „$ingest_legacy“. 0 schaltet die Zuspielung ohne TLS ab."
    case "$ingest_legacy" in 80|443|8080) fail "INGEST_LEGACY_PORT $ingest_legacy ist schon belegt (Traefik oder Verteiler). Nimm etwa 8000." ;; esac
    if [ "$ingest_legacy" -ge "$start" ] && [ "$ingest_legacy" -le $((end + 1)) ]; then
      fail "INGEST_LEGACY_PORT $ingest_legacy liegt im Bereich der Sendeprogramme ($range). Ändere einen der beiden Werte."
    fi
    for port in "${ports[@]}"; do
      [ "$port" = "$ingest_legacy" ] && fail "Port $port steht in LEGACY_LISTENER_PORTS und in INGEST_LEGACY_PORT. Ein Port kann nur eines von beiden sein."
    done
  fi
  check_acme_alias
  check_acme_credentials
  ocaml="$(setting ENCODER_OCAMLRUNPARAM "o=60")"
  [[ "$ocaml" =~ ^o=([0-9]{2,3})$ ]] && [ "${BASH_REMATCH[1]}" -ge 10 ] && [ "${BASH_REMATCH[1]}" -le 200 ] \
    || fail "ENCODER_OCAMLRUNPARAM muss die Form o=<Zahl von 10 bis 200> haben, etwa o=60, ist aber „$ocaml“. Der Wert steuert, wie viel Speicher die Sender-Prozesse über das Nötige hinaus belegen."
  public="$(setting ENCODER_PORTS_PUBLIC 0)"
  [[ "$public" =~ ^[01]$ ]] \
    || fail "ENCODER_PORTS_PUBLIC muss 0 (Sendeprogramme nur über die Adresse der Zuspielung) oder 1 (Ports aus ENCODER_PORT_RANGE direkt offen) sein, ist aber „$public“."
  traefik_ports=("${ports[@]}")
  [ -n "$ingest_legacy" ] && traefik_ports+=("$ingest_legacy")
  front="$(setting FRONT_PROXY_NETWORK "")"
  if [ -n "$front" ]; then
    [[ "$front" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]*$ ]] \
      || fail "FRONT_PROXY_NETWORK muss der Name eines Docker-Netzes sein (Buchstaben, Ziffern, _ . -), ist aber „$front“."
    [ -n "$(setting FRONT_PROXY_TRUSTED_IPS "")" ] \
      || fail "FRONT_PROXY_NETWORK ist gesetzt, FRONT_PROXY_TRUSTED_IPS fehlt. Trag die Adresse des vorgelagerten Proxys ein (etwa 172.30.0.10/32), sonst stehen in der Statistik nur dessen Adressen."
  fi
  read_memory_limits
  read_cpu_weights
  {
    say "# Erzeugt von deploy.sh aus LEGACY_LISTENER_PORTS, INGEST_LEGACY_PORT, ENCODER_PORTS_PUBLIC, FRONT_PROXY_NETWORK,"
    say "# SERVICE_MEMORY_LIMITS und SERVICE_CPU_WEIGHTS. Änderungen gehören in .env."
    if [ "${#traefik_ports[@]}" -eq 0 ] && [ -z "$front" ] && [ "$public" = 0 ] && [ "${#MEMORY_LIMITS[@]}" -eq 0 ] && [ "${#CPU_WEIGHTS[@]}" -eq 0 ]; then
      say "services: {}"
    else
      say "services:"
      if [ "${#traefik_ports[@]}" -gt 0 ] || [ -n "$front" ] || has_resources traefik; then
        say "  traefik:"
        resource_lines traefik
        if [ -n "$front" ]; then
          # Ein anderer Proxy hält 80 und 443 und reicht die Namen der Plattform an Traefik im gemeinsamen Netz weiter,
          # die Zuspielung mit TLS (<kürzel>.INGEST_DOMAIN) als TCP mit Servername. Altports und INGEST_LEGACY_PORT
          # gibt Traefik weiter selbst frei.
          say "    networks: [default, front]"
          say "    ports: !override"
          if [ "${#traefik_ports[@]}" -eq 0 ]; then say "      []"; fi
        elif [ "${#traefik_ports[@]}" -gt 0 ]; then
          say "    ports:"
        fi
        for port in "${traefik_ports[@]}"; do say "      - \"$port:$port\""; done
      fi
      if [ "$public" = 1 ] || has_resources encoder; then
        say "  encoder:"
        resource_lines encoder
        if [ "$public" = 1 ]; then
          say "    ports:"
          say "      - \"$range:$range\""
        fi
      fi
      if [ "${#ports[@]}" -gt 0 ] || has_resources balancer; then
        say "  balancer:"
        resource_lines balancer
        if [ "${#ports[@]}" -gt 0 ]; then
          say "    environment:"
          say "      BALANCER_LISTEN: \"$listen\""
        fi
      fi
      for service in $MEMORY_LIMIT_SERVICES; do
        case "$service" in traefik|balancer|encoder) continue ;; esac
        has_resources "$service" || continue
        say "  $service:"
        resource_lines "$service"
      done
      if [ -n "$front" ]; then
        say "networks:"
        say "  front:"
        say "    external: true"
        say "    name: $front"
      fi
    fi
  } > "$PORTS_FILE.tmp"
  mv "$PORTS_FILE.tmp" "$PORTS_FILE"
  check_compose
}

# Lässt compose die Dateien zusammenführen, bevor etwas gebaut oder gestartet wird. So fällt ein Fehler in .env oder
# compose.ports.yaml hier auf, mit der Meldung von compose.
check_compose() {
  local out version
  version="$(current_version)"
  # Vor der ersten Installation gibt es keine Version; für die Prüfung reicht ein Platzhalter.
  if ! out="$(compose "${version:-0.0.0}" config --quiet 2>&1)"; then
    fail "compose kann die Einstellungen nicht lesen: ${out##*$'\n'} Prüfe .env und starte „deploy.sh render“ erneut. Es wurde nichts geändert."
  fi
}

# Speichergrenzen aus SERVICE_MEMORY_LIMITS („dienst=grenze“, durch Komma getrennt, etwa encoder=2g,postgres=512m).
# Gedacht für Server, die die Plattform mit anderen Diensten teilen. Läuft in der aufrufenden Shell, damit ein Fehler
# render abbricht.
# REQUIRED_SERVICES enthält worker schon; recorder ist fürs Senden entbehrlich, migrate läuft nur beim Ausrollen.
MEMORY_LIMIT_SERVICES="${REQUIRED_SERVICES[*]} recorder migrate"
declare -A MEMORY_LIMITS=()
read_memory_limits() {
  local raw item name value items=()
  raw="$(setting SERVICE_MEMORY_LIMITS "")"
  IFS=',' read -r -a items <<< "${raw// /}"
  for item in "${items[@]}"; do
    [ -z "$item" ] && continue
    name="${item%%=*}"; value="${item#*=}"
    [[ "$item" == *=* ]] && [[ " $MEMORY_LIMIT_SERVICES " == *" $name "* ]] \
      || fail "SERVICE_MEMORY_LIMITS enthält „$item“. Erlaubt ist „dienst=grenze“ für diese Dienste: $MEMORY_LIMIT_SERVICES."
    [[ "$value" =~ ^[1-9][0-9]*[kmg]$ ]] \
      || fail "Die Grenze für $name in SERVICE_MEMORY_LIMITS ist „$value“. Schreib eine Zahl mit k, m oder g, etwa 512m oder 2g."
    [ -z "${MEMORY_LIMITS[$name]:-}" ] \
      || fail "SERVICE_MEMORY_LIMITS nennt $name zweimal. Lass einen der beiden Einträge weg."
    MEMORY_LIMITS[$name]="$value"
  done
}
memory_limit_line() { [ -z "${MEMORY_LIMITS[$1]:-}" ] || say "    mem_limit: ${MEMORY_LIMITS[$1]}"; }

# CPU-Gewichte aus SERVICE_CPU_WEIGHTS („dienst=gewicht“, durch Komma getrennt). Wird die Rechenzeit knapp, teilt Docker
# sie im Verhältnis der Gewichte auf; ein Dienst ohne Angabe hat 1024. Solange Kerne frei sind, wirken die Gewichte
# nicht. Die Vorgabe gibt den Diensten den Vorrang, bei denen eine Verzögerung hörbar wird. „off“ schaltet sie ab.
CPU_WEIGHT_DEFAULT="encoder=4096,icecast=4096,traefik=2048,balancer=2048"
CPU_WEIGHT_MIN=2
CPU_WEIGHT_MAX=262144
declare -A CPU_WEIGHTS=()
read_cpu_weights() {
  local raw item name value items=()
  raw="$(setting SERVICE_CPU_WEIGHTS "$CPU_WEIGHT_DEFAULT")"
  [ "${raw// /}" = off ] && return 0
  IFS=',' read -r -a items <<< "${raw// /}"
  for item in "${items[@]}"; do
    [ -z "$item" ] && continue
    name="${item%%=*}"; value="${item#*=}"
    [[ "$item" == *=* ]] && [[ " $MEMORY_LIMIT_SERVICES " == *" $name "* ]] \
      || fail "SERVICE_CPU_WEIGHTS enthält „$item“. Erlaubt ist „dienst=gewicht“ für diese Dienste: $MEMORY_LIMIT_SERVICES. „off“ schaltet die Gewichte ab."
    [[ "$value" =~ ^[1-9][0-9]{0,6}$ ]] && [ "$value" -ge "$CPU_WEIGHT_MIN" ] && [ "$value" -le "$CPU_WEIGHT_MAX" ] \
      || fail "Das Gewicht für $name in SERVICE_CPU_WEIGHTS ist „$value“. Schreib eine ganze Zahl von $CPU_WEIGHT_MIN bis $CPU_WEIGHT_MAX; ohne Angabe hat ein Dienst 1024."
    [ -z "${CPU_WEIGHTS[$name]:-}" ] \
      || fail "SERVICE_CPU_WEIGHTS nennt $name zweimal. Lass einen der beiden Einträge weg."
    CPU_WEIGHTS[$name]="$value"
  done
}
cpu_weight_line() { [ -z "${CPU_WEIGHTS[$1]:-}" ] || say "    cpu_shares: ${CPU_WEIGHTS[$1]}"; }
has_resources() { [ -n "${MEMORY_LIMITS[$1]:-}" ] || [ -n "${CPU_WEIGHTS[$1]:-}" ]; }
resource_lines() { memory_limit_line "$1"; cpu_weight_line "$1"; }

# Gewicht der Bauschritte des Encoders. Ohne Angabe laufen sie mit dem Standardgewicht 1024, also gleichauf mit control
# und der Datenbank. Ein neues Basisabbild übersetzt Liquidsoap samt Abhängigkeiten neu und lastet einen kleinen Server
# dabei lange aus; mit niedrigem Gewicht nimmt der Bau, was die Dienste übrig lassen. „off“ baut ohne Gewicht.
BUILD_CPU_WEIGHT="$(setting DEPLOY_BUILD_CPU_WEIGHT 128)"
[ "$BUILD_CPU_WEIGHT" = off ] \
  || { [[ "$BUILD_CPU_WEIGHT" =~ ^[1-9][0-9]{0,6}$ ]] && [ "$BUILD_CPU_WEIGHT" -ge "$CPU_WEIGHT_MIN" ] && [ "$BUILD_CPU_WEIGHT" -le "$CPU_WEIGHT_MAX" ]; } \
  || fail "DEPLOY_BUILD_CPU_WEIGHT muss eine ganze Zahl von $CPU_WEIGHT_MIN bis $CPU_WEIGHT_MAX sein (ein Dienst ohne Angabe hat 1024) oder off (ohne Gewicht bauen), ist aber „$BUILD_CPU_WEIGHT“."

# Baut den Encoder einer Version. Compose kennt keine Grenzen für Bauschritte, deshalb läuft der Bau mit Gewicht direkt
# über „docker build“. Quelle, Dockerfile und Name sind dieselben wie im Abschnitt „build“ von compose.yaml.
build_encoder() {
  local version="$1" help
  if [ "$BUILD_CPU_WEIGHT" != off ]; then
    help="$(docker build --help 2>/dev/null || true)"
    if [[ "$help" == *"--resource "* ]]; then
      docker build --resource "cpu-shares=$BUILD_CPU_WEIGHT" -f encoder/Dockerfile \
        -t "$(setting ENCODER_IMAGE radio-platform-encoder):$version" "$ENCODER_SOURCE#v$version"
      return
    fi
    say "Hinweis: Dieses Docker kennt „docker build --resource“ nicht. Der Encoder entsteht ohne CPU-Gewicht und teilt sich die Rechenzeit mit den Diensten. Aktualisiere Docker (Paket docker-buildx-plugin), oder setz DEPLOY_BUILD_CPU_WEIGHT=off, dann entfällt dieser Hinweis."
  fi
  compose "$version" build encoder
}

backup() {
  local version="$1" prune="${2:-prune}" stamp file
  stamp="$(date +%Y%m%d-%H%M%S)"
  file="$BACKUP_DIR/radio-$stamp-${version:-neu}.dump"
  if ! compose "$version" exec -T postgres pg_dump -U "$DB_USER" -Fc "$DB_NAME" > "$file.part"; then
    rm -f "$file.part"
    fail "Die Sicherung der Datenbank ist fehlgeschlagen. Prüfe mit „deploy.sh status“, ob postgres läuft."
  fi
  if [ ! -s "$file.part" ]; then
    rm -f "$file.part"
    fail "Die Sicherung der Datenbank ist leer. Prüfe mit „deploy.sh status“, ob postgres läuft."
  fi
  if ! compose "$version" exec -T postgres pg_restore --list < "$file.part" > /dev/null; then
    mv "$file.part" "$file.broken"
    fail "Die Sicherung ließ sich nicht lesen und liegt zur Ansicht unter $file.broken. Nichts wurde geändert."
  fi
  mv "$file.part" "$file"
  chmod 600 "$file"
  if [ "$BACKUP_KEEP" -gt 0 ] && [ "$prune" = prune ]; then
    # Nur Sicherungen dieses Skripts, die ältesten zuerst.
    ls -1 "$BACKUP_DIR"/radio-*.dump 2>/dev/null | sort | head -n "-$BACKUP_KEEP" | xargs -r rm -f --
  fi
  LAST_BACKUP="$file"
  say "Sicherung: $file"
}

wait_healthy() {
  local version="$1" waited=0 lines missing service
  local -a required=("${REQUIRED_SERVICES[@]}")
  ! backup_active "$version" || required+=(backup)
  ! edges_active "$version" || required+=(consul eas edge-certificate)
  while :; do
    lines="$(compose "$version" ps --format '{{.Service}} {{.State}} {{.Health}}' 2>/dev/null || true)"
    missing=""
    for service in "${required[@]}"; do
      if ! grep -Eq "^$service running( healthy)? *$" <<< "$lines"; then missing="$missing $service"; fi
    done
    [ -z "$missing" ] && return 0
    if [ "$waited" -ge "$HEALTH_TIMEOUT" ]; then
      say "Nach $HEALTH_TIMEOUT Sekunden noch nicht gesund:$missing"
      return 1
    fi
    sleep "$HEALTH_POLL"; waited=$((waited + HEALTH_POLL))
  done
}

remember() { printf '%s\n' "$2" > "$STATE_DIR/$1.tmp"; mv "$STATE_DIR/$1.tmp" "$STATE_DIR/$1"; }

# Räumt nach einem erfolgreichen Ausrollen auf, damit die Platte nicht vollläuft: Von den Abbildern der Plattform
# bleiben die laufende und die vorige Version und weitere der neuesten bis DEPLOY_IMAGE_KEEP; der Build-Cache von Docker
# wird auf DEPLOY_BUILD_CACHE_MAX begrenzt (die zuletzt genutzten Einträge bleiben). Fehler hier halten nichts an.
prune() {
  local version="$1" previous ref repo tag kept
  previous="$(previous_version)"
  if [ "$IMAGE_KEEP" != 0 ]; then
    local -a repos=()
    while read -r ref; do
      [ "${ref##*:}" = "$version" ] && repos+=("${ref%:*}")
    done < <(tagged_images "$version")
    for repo in "${repos[@]}"; do
      local -a tags=() keep=("$version")
      mapfile -t tags < <(docker image ls --format '{{.Tag}}' "$repo" 2>/dev/null | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' | sort -V -r)
      [ -n "$previous" ] && keep+=("$previous")
      for tag in "${tags[@]}"; do
        [ "${#keep[@]}" -ge "$IMAGE_KEEP" ] && break
        grep -qx "$tag" <<< "$(printf '%s\n' "${keep[@]}")" || keep+=("$tag")
      done
      for tag in "${tags[@]}"; do
        grep -qx "$tag" <<< "$(printf '%s\n' "${keep[@]}")" && continue
        if docker image rm "$repo:$tag" >/dev/null 2>&1; then
          say "Altes Abbild $repo:$tag entfernt."
        else
          say "Hinweis: Das Abbild $repo:$tag ließ sich nicht entfernen, vermutlich nutzt es noch ein Container. Es bleibt liegen."
        fi
      done
    done
  fi
  if [ "$BUILD_CACHE_MAX" != 0 ]; then
    docker builder prune -f --max-used-space "$BUILD_CACHE_MAX" >/dev/null 2>&1 \
      || say "Hinweis: Der Build-Cache ließ sich nicht auf $BUILD_CACHE_MAX begrenzen. Prüfe „docker buildx du“; das Ausrollen selbst ist fertig."
  fi
}

deploy() {
  local version="${1:-}" previous
  local -a pull_services=()
  [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] \
    || fail "Gib die Version als MAJOR.MINOR.PATCH an, zum Beispiel „deploy.sh deploy 0.4.0“."
  previous="$(current_version)"
  render
  # Der Encoder enthält FDK-AAC und wird nicht verteilt, deshalb entsteht er hier aus dem Quelltext der Version. Das
  # Bauen kommt vor allem anderen: Bis es fertig ist, sendet die laufende Version unverändert weiter.
  say "Baue den Encoder für Version $version aus $ENCODER_SOURCE (Tag v$version)."
  build_encoder "$version" \
    || fail "Der Encoder für Version $version ließ sich nicht bauen. Prüfe, ob es das Tag v$version in $ENCODER_SOURCE gibt und ob der Server es erreicht. Es läuft weiter ${previous:-nichts}, nichts wurde geändert."
  LAST_BACKUP=""
  if [ -n "$previous" ]; then
    backup "$previous"
  else
    say "Erste Installation: Es gibt noch keine Datenbank zum Sichern."
  fi
  # Ohne fremde Abbilder holt Compose nur die der Plattform; ein fremdes, das auf dem Server fehlt, holt der Start.
  [ "$UPDATE_BASE_IMAGES" = 1 ] || pull_services=("${PUBLISHED_SERVICES[@]}")
  compose "$version" pull --ignore-buildable "${pull_services[@]}" \
    || fail "Die Abbilder für Version $version ließen sich nicht holen. Prüfe die Version und die Verbindung zu ghcr.io. Es läuft weiter ${previous:-nichts}."
  announce_base "$version"
  # Das Volume für GeoIP entstand bis 0.9.2 mit root als Besitzer; control (ohne root) konnte dort nichts schreiben (#49).
  # Die Dienste geben alle Fähigkeiten ab (cap_drop ALL); für diesen einen Schritt bekommt root CHOWN zurück.
  compose "$version" run --rm --no-deps --user root --cap-add CHOWN --entrypoint chown migrate -R control:control /geoip \
    || fail "Die Rechte im Volume für GeoIP ließen sich nicht setzen. Es läuft weiter ${previous:-nichts}. Prüfe „docker volume ls“ und die Protokolle."
  compose "$version" run --rm migrate \
    || fail "Die Migration auf Version $version ist fehlgeschlagen. Es läuft weiter ${previous:-nichts}. Sicherung: ${LAST_BACKUP:-keine}."
  pin_icecast "$version"
  announce_icecast "$version"
  up "$version" --remove-orphans \
    || fail "Die Dienste von Version $version ließen sich nicht starten. Zurück mit „deploy.sh rollback“, Sicherung: ${LAST_BACKUP:-keine}."
  if ! wait_healthy "$version"; then
    if [ "$AUTO_ROLLBACK" = 1 ] && [ -n "$previous" ]; then
      say "Version $version ist nicht gesund, zurück auf $previous."
      up "$previous" --remove-orphans || true
      wait_healthy "$previous" || true
      fail "Version $version lief nicht an, $previous ist wieder aktiv. Die Datenbank ist schon migriert; läuft $previous damit nicht, hole die Sicherung zurück: deploy.sh restore ${LAST_BACKUP} --yes"
    fi
    fail "Version $version ist nicht gesund. Prüfe „deploy.sh status“ und die Protokolle mit „docker compose logs“."
  fi
  [ -n "$previous" ] && remember previous-version "$previous"
  remember current-version "$version"
  prune "$version"
  check_recorder "$version"
  check_video "$version"
  say "Version $version läuft."
}

rollback() {
  local current previous
  current="$(current_version)"; previous="$(previous_version)"
  [ -n "$previous" ] || fail "Es ist keine vorige Version bekannt ($STATE_DIR/previous-version fehlt)."
  render
  up "$previous" --remove-orphans || fail "Version $previous ließ sich nicht starten."
  wait_healthy "$previous" || fail "Version $previous ist nicht gesund. Prüfe „deploy.sh status“."
  remember current-version "$previous"
  [ -n "$current" ] && remember previous-version "$current"
  say "Version $previous läuft wieder. Die Datenbank blieb unverändert."
}

restore() {
  local file="${1:-}" confirm="${2:-}" version
  [ -f "$file" ] || fail "Die Sicherung „$file“ gibt es nicht. Verfügbare Sicherungen zeigt „deploy.sh status“."
  if [ "$confirm" != "--yes" ]; then
    say "Das ersetzt die Datenbank durch den Stand aus $file. Vorher wird der jetzige Stand gesichert."
    say "Zum Ausführen: deploy.sh restore $file --yes"
    exit 2
  fi
  version="$(current_version)"
  [ -n "$version" ] || fail "Es läuft keine Version; zuerst „deploy.sh deploy <version>“."
  if [ ! -s "$file" ] || ! compose "$version" exec -T postgres pg_restore --list < "$file" > /dev/null; then
    fail "Die Sicherung „$file“ ist leer oder unlesbar. Nichts wurde geändert. Nimm eine andere Sicherung; die verfügbaren zeigt „deploy.sh status“. Läuft postgres nicht, steht das ebenfalls dort."
  fi
  # Ohne Aufräumen: Die Sicherung, die gleich zurückkommt, darf dabei nicht wegfallen.
  backup "$version" keep
  swap_database "$version" "$file"
  up "$version"
  wait_healthy "$version" || fail "Nach der Wiederherstellung ist nicht alles gesund. Prüfe „deploy.sh status“."
  say "Datenbank aus $file wiederhergestellt. Der Stand davor liegt in $LAST_BACKUP."
}

need_remote_backup() {
  [ -n "$REMOTE_BACKUP" ] \
    || fail "Es ist kein anderer Server für Sicherungen eingerichtet. Trag BACKUP_REPOSITORY und BACKUP_PASSWORD in .env ein (README, Abschnitt „Tägliche Sicherung auf einem anderen Server“)."
  RUNNING_VERSION="$(current_version)"
  [ -n "$RUNNING_VERSION" ] || fail "Es läuft keine Version; zuerst „deploy.sh deploy <version>“."
}

# Startet den Dienst, falls er noch fehlt oder sich seine Einstellungen geändert haben. control und worker erfahren
# dabei, dass es die Sicherung gibt; die Streams laufen weiter.
start_remote_backup() {
  local version="$1"
  check_backup_image "$version"
  backup_active "$version" || fail "Version $version hat keine Sicherung auf einem anderen Server. Rolle zuerst eine neuere Version aus."
  compose "$version" up -d --no-deps backup control worker \
    || fail "Der Dienst für die Sicherung ließ sich nicht starten. Den Grund zeigt „docker compose logs backup“; die Streams laufen weiter."
}

remote_backup() {
  need_remote_backup
  render
  start_remote_backup "$RUNNING_VERSION"
  compose "$RUNNING_VERSION" exec -T backup radio-backup run \
    || fail "Die Sicherung auf dem anderen Server ist gescheitert, der Grund steht darüber. Der Dienst versucht es nach BACKUP_RETRY_MINUTES erneut."
}

remote_list() {
  need_remote_backup
  compose "$RUNNING_VERSION" exec -T backup radio-backup list \
    || fail "Die Sicherungen ließen sich nicht lesen. Läuft der Dienst „backup“? Das zeigt „deploy.sh status“; „deploy.sh remote-backup“ startet ihn."
}

# Ersetzt den Inhalt der Datenbank in einer Transaktion: Scheitert etwas, bleibt der jetzige Stand unverändert. Das
# Schema entsteht neu, damit keine Tabellen einer neueren Version übrig bleiben, an denen die Migration scheitern würde.
replace_database() {
  local version="$1" file="$2"
  compose "$version" exec -T postgres bash -c '
    set -o pipefail
    { echo "DROP SCHEMA public CASCADE; CREATE SCHEMA public;"
      pg_restore --no-owner -f - || echo "DO \$\$ BEGIN RAISE EXCEPTION \$t\$Die Sicherung ist unvollständig.\$t\$; END \$\$;"
    } | psql -X -q -1 -v ON_ERROR_STOP=1 -U "$1" -d "$2" > /dev/null' replace "$DB_USER" "$DB_NAME" < "$file"
}

# Startet nach einem gescheiterten Schritt alle Dienste wieder. RESUMED sagt für die Meldung, ob das gelang; in einer
# eigenen Shell, damit ein Abbruch in „up“ diese Meldung nicht verschluckt.
RESUMED=""
resume_services() {
  if (up "$1"); then RESUMED="Die Dienste laufen wieder."
  else RESUMED="Die Dienste ließen sich danach nicht starten. Was steht, zeigt „deploy.sh status“."; fi
}

# Hält die Dienste an, ersetzt die Datenbank durch die Sicherung und bringt sie auf das Schema der laufenden Version.
# Danach startet der Aufrufer die Dienste. Scheitert ein Schritt, gilt wieder der Stand aus LAST_BACKUP und die Dienste
# starten hier, damit kein Sender stumm bleibt.
swap_database() {
  local version="$1" file="$2"
  if ! compose "$version" stop control worker encoder balancer; then
    resume_services "$version"
    fail "Die Dienste ließen sich nicht anhalten. Nichts wurde geändert. $RESUMED Den Grund nennt Docker darüber."
  fi
  if ! replace_database "$version" "$file"; then
    resume_services "$version"
    fail "Die Datenbank ließ sich nicht ersetzen und blieb unverändert. $RESUMED Den Grund nennt PostgreSQL darüber."
  fi
  # Eine Sicherung aus einer älteren Version bekommt das Schema der laufenden.
  if ! compose "$version" run --rm migrate; then
    replace_database "$version" "$LAST_BACKUP" \
      || fail "Die Sicherung passt nicht zu Version $version, und der Stand davor ließ sich nicht zurückholen. Er liegt in $LAST_BACKUP. Die Dienste stehen; versuch „deploy.sh restore $LAST_BACKUP --yes“."
    resume_services "$version"
    fail "Die Sicherung ließ sich nicht auf Version $version bringen. Der Stand davor gilt wieder. $RESUMED Den Grund nennt die Migration darüber."
  fi
}

remote_restore() {
  umask 077
  local id="${1:-}" confirm="${2:-}" stamp file files version
  need_remote_backup
  version="$RUNNING_VERSION"
  [[ "$id" =~ ^(latest|[0-9a-f]{8,64})$ ]] \
    || fail "Nenn die Sicherung, die zurückkommen soll: „deploy.sh remote-restore <kennung> --yes“. Die Kennungen zeigt „deploy.sh remote-list“, „latest“ nimmt die neueste."
  if [ "$confirm" != "--yes" ]; then
    say "Das ersetzt die Datenbank durch den Stand der Sicherung $id vom anderen Server und spielt die Ersatzdateien daraus zurück."
    say "Vorher wird der jetzige Stand der Datenbank auf diesem Server gesichert. Oberfläche und Zuspielung setzen dabei kurz aus."
    say "Zum Ausführen: deploy.sh remote-restore $id --yes"
    exit 2
  fi
  render
  stamp="$(date +%Y%m%d-%H%M%S)"
  file="$BACKUP_DIR/remote-$stamp-$id.dump"; files="$BACKUP_DIR/remote-$stamp-$id-fallback.tar"
  # Beides liegt vollständig hier, bevor sich etwas ändert.
  if ! compose "$version" exec -T backup radio-backup dump "$id" > "$file.part" \
    || ! compose "$version" exec -T backup radio-backup fallback "$id" > "$files"; then
    rm -f "$file.part" "$files"
    fail "Die Sicherung $id ließ sich nicht vom anderen Server holen. Nichts wurde geändert. Läuft der Dienst „backup“? „deploy.sh remote-backup“ startet ihn."
  fi
  if [ ! -s "$file.part" ] || ! compose "$version" exec -T postgres pg_restore --list < "$file.part" > /dev/null; then
    rm -f "$file.part" "$files"
    fail "Die Datenbank aus der Sicherung $id ist leer oder unlesbar. Nichts wurde geändert. Nimm eine andere Sicherung aus „deploy.sh remote-list“."
  fi
  mv "$file.part" "$file"; chmod 600 "$file" "$files"
  say "Vom anderen Server geholt: $file"
  backup "$version" keep
  swap_database "$version" "$file"
  up "$version"
  wait_healthy "$version" || fail "Nach der Wiederherstellung ist nicht alles gesund. Prüfe „deploy.sh status“."
  compose "$version" exec -T control tar -x -f - -C /fallback < "$files" \
    || fail "Die Datenbank ist zurück, die Ersatzdateien ließen sich nicht ablegen. Sie liegen in $files."
  rm -f "$files"
  say "Datenbank und Ersatzdateien aus der Sicherung $id wiederhergestellt. Der Stand davor liegt in $LAST_BACKUP."
}

remote_status() {
  local version="$1"
  if [ -z "$REMOTE_BACKUP" ]; then
    say "  Nicht eingerichtet. Fällt dieser Server aus, sind die Daten weg (README, Abschnitt „Tägliche Sicherung auf einem anderen Server“)."
  elif [ -n "$version" ]; then
    compose "$version" exec -T backup radio-backup status 2>/dev/null | sed 's/^/  /' \
      || say "  Der Dienst „backup“ läuft nicht. „deploy.sh remote-backup“ startet ihn."
  fi
}

status() {
  local version
  version="$(current_version)"
  say "Aktuelle Version: ${version:-keine}"
  say "Vorige Version:   $(previous_version || true)"
  if [ -n "$version" ]; then compose "$version" ps; fi
  say "Letzte Sicherungen:"
  ls -1t "$BACKUP_DIR"/radio-*.dump 2>/dev/null | head -n 5 || say "  keine"
  say "Sicherung auf einem anderen Server:"
  remote_status "$version"
}

case "${1:-}" in
  status) status ;;
  backup) v="$(current_version)"; [ -n "$v" ] || fail "Es läuft noch keine Version, es gibt nichts zu sichern."; render; backup "$v" ;;
  deploy) deploy "${2:-}" ;;
  rollback) rollback ;;
  restore) restore "${2:-}" "${3:-}" ;;
  remote-backup) remote_backup ;;
  remote-list) remote_list ;;
  remote-restore) remote_restore "${2:-}" "${3:-}" ;;
  render) render; say "Geschrieben: $PORTS_FILE" ;;
  setup-code)
    v="$(current_version)"; [ -n "$v" ] || fail "Es läuft noch keine Version; zuerst „deploy.sh deploy <version>“."
    compose "$v" exec -T control php bin/console app:setup-code ;;
  login-link)
    [ -n "${2:-}" ] || fail "Nenne die E-Mail-Adresse des Kontos: deploy.sh login-link <e-mail> [minuten] [--unlock]"
    v="$(current_version)"; [ -n "$v" ] || fail "Es läuft noch keine Version; zuerst „deploy.sh deploy <version>“."
    link_options=()
    for option in "${@:3}"; do
      case "$option" in
        --unlock) link_options+=(--unlock) ;;
        *[!0-9]*|'') fail "Die Angabe „$option“ kenne ich nicht. Nach der E-Mail-Adresse gehen eine Zahl (Gültigkeit in Minuten) und --unlock." ;;
        *) link_options+=("--minutes=$option") ;;
      esac
    done
    compose "$v" exec -T control php bin/console app:login-link ${link_options[@]+"${link_options[@]}"} -- "$2" ;;
  *) sed -n '2,13p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
