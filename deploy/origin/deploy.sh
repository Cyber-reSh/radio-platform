#!/usr/bin/env bash
# Betrieb des Origin-Servers.
#   deploy.sh status               Versionen, Dienste, letzte Sicherungen
#   deploy.sh backup               Datenbank sichern und die Sicherung prüfen
#   deploy.sh deploy <version>     Encoder bauen, sichern, Abbilder holen, migrieren, starten, Gesundheit prüfen
#   deploy.sh rollback             Vorige Version starten (Datenbank bleibt, wie sie ist)
#   deploy.sh restore <datei> --yes  Datenbank aus einer Sicherung zurückholen (vorher wird der jetzige Stand gesichert)
#   deploy.sh render               Einstellungen prüfen, compose.ports.yaml aus LEGACY_LISTENER_PORTS erzeugen
#   deploy.sh setup-code           Einrichtungscode für das erste Admin-Konto anzeigen
# Einstellungen stehen in .env (Vorlage .env.example), Abschnitt „deploy.sh“.
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="${DEPLOY_ENV_FILE:-$DIR/.env}"
PORTS_FILE="${DEPLOY_PORTS_FILE:-$DIR/compose.ports.yaml}"
TRAEFIK_ENV_FILE="${DEPLOY_TRAEFIK_ENV_FILE:-$DIR/traefik.env}"
REQUIRED_SERVICES=(traefik postgres control worker icecast encoder balancer logrotate vector)
# Dienste aus fremden Abbildern und Dienste, deren Abbild die Plattform veröffentlicht (den Encoder baut der Server selbst).
BASE_SERVICES=(traefik postgres logrotate vector)
PUBLISHED_SERVICES=(migrate control worker icecast balancer)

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

# Abbild von Icecast je Version als Digest (leer: Compose nimmt das Tag der Version). Gefüllt von pin_icecast.
declare -A ICECAST_PINS=()
# Label, in dem images.yml die Kennung des Inhalts ablegt, aus dem ein Abbild entstand (bin/content-id).
CONTENT_LABEL=radio-platform.content-id

compose() {
  local version="$1"; shift
  local -a pin=()
  [ -z "${ICECAST_PINS[$version]:-}" ] || pin=(RADIO_ICECAST_IMAGE="${ICECAST_PINS[$version]}")
  env RADIO_VERSION="$version" "${pin[@]}" docker compose --project-directory "$DIR" --env-file "$ENV_FILE" \
    -f "$DIR/compose.yaml" -f "$PORTS_FILE" "$@"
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

# Startet die Dienste einer Version; Icecast bekommt vorher sein Abbild mit Digest.
up() {
  local version="$1"; shift
  pin_icecast "$version"
  compose "$version" up -d "$@"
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
  persistent="$(setting SESSION_DB_PERSISTENT 1)"
  [[ "$persistent" =~ ^[01]$ ]] \
    || fail "SESSION_DB_PERSISTENT muss 1 (Verbindung der Sitzungen bleibt bestehen) oder 0 (neue Verbindung je Anfrage) sein, ist aber „$persistent“."
}

# Einstellungen der Statistik: Zugriffsprotokoll, Rotation und Lieferung an control.
check_stats_settings() {
  local token
  number_setting LOG_ROTATE_INTERVAL 3600 60 86400 "Sekunden zwischen zwei Drehungen des Zugriffsprotokolls"
  number_setting LOG_RETENTION_DAYS 7 1 90 "Tage, die gedrehte Zugriffsprotokolle auf dem Server bleiben"
  number_setting VECTOR_BUFFER_MAX_BYTES 2147483648 268435488 1099511627776 "Byte, die Vector puffert, solange control nicht antwortet"
  number_setting VECTOR_BATCH_MAX_EVENTS 1000 1 5000 "Zeilen je Lieferung an control, höchstens stats.ingest_max_lines"
  token="$(setting INGEST_TOKEN "")"
  [ "${#token}" -ge 32 ] \
    || fail "INGEST_TOKEN fehlt oder ist kürzer als 32 Zeichen. Erzeuge es mit „openssl rand -hex 32“, trage es in .env ein und als „origin=<token>“ in INGEST_TOKENS."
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

render() {
  local raw ports=() listen="0.0.0.0:8080" range start end port front service ingest_legacy public ocaml traefik_ports=()
  check_stats_settings
  check_control_settings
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
# REQUIRED_SERVICES enthält worker schon; migrate läuft nur beim Ausrollen.
MEMORY_LIMIT_SERVICES="${REQUIRED_SERVICES[*]} migrate"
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
  local version="$1" waited=0 lines missing
  while :; do
    lines="$(compose "$version" ps --format '{{.Service}} {{.State}} {{.Health}}' 2>/dev/null || true)"
    missing=""
    for service in "${REQUIRED_SERVICES[@]}"; do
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
  # Ohne Aufräumen: Die Sicherung, die gleich zurückkommt, darf dabei nicht wegfallen.
  backup "$version" keep
  compose "$version" stop control worker encoder balancer
  compose "$version" exec -T postgres pg_restore -U "$DB_USER" -d "$DB_NAME" --clean --if-exists --no-owner < "$file" \
    || fail "Die Wiederherstellung ist fehlgeschlagen. Der Stand vor dem Versuch liegt in $LAST_BACKUP."
  up "$version"
  wait_healthy "$version" || fail "Nach der Wiederherstellung ist nicht alles gesund. Prüfe „deploy.sh status“."
  say "Datenbank aus $file wiederhergestellt. Der Stand davor liegt in $LAST_BACKUP."
}

status() {
  local version
  version="$(current_version)"
  say "Aktuelle Version: ${version:-keine}"
  say "Vorige Version:   $(previous_version || true)"
  if [ -n "$version" ]; then compose "$version" ps; fi
  say "Letzte Sicherungen:"
  ls -1t "$BACKUP_DIR"/radio-*.dump 2>/dev/null | head -n 5 || say "  keine"
}

case "${1:-}" in
  status) status ;;
  backup) v="$(current_version)"; [ -n "$v" ] || fail "Es läuft noch keine Version, es gibt nichts zu sichern."; render; backup "$v" ;;
  deploy) deploy "${2:-}" ;;
  rollback) rollback ;;
  restore) restore "${2:-}" "${3:-}" ;;
  render) render; say "Geschrieben: $PORTS_FILE" ;;
  setup-code)
    v="$(current_version)"; [ -n "$v" ] || fail "Es läuft noch keine Version; zuerst „deploy.sh deploy <version>“."
    compose "$v" exec -T control php bin/console app:setup-code ;;
  *) sed -n '2,9p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
