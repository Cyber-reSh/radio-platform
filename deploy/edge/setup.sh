#!/bin/sh
# Richtet einen Edge-Server ein und hält ihn aktuell. Die Startdaten des Servers (cloud-init) legen .env neben dieses
# Skript; alles Weitere holt es mit dem Token des Servers bei control ab.
#
#   setup.sh start      Einstellungen und Zertifikat holen, Passwörter des Servers erzeugen, Dienste starten
#   setup.sh refresh    Zertifikat neu holen und, wenn es sich geändert hat, von Traefik neu laden lassen
#   setup.sh firewall   Firewall des Servers setzen: offen sind die Ports der Hörer und, wenn gesetzt, EDGE_SSH_PORT
#   setup.sh firewall --print   die Regeln nur ausgeben
#   setup.sh status     Stand der Dienste zeigen
#
# Umgebung: EDGE_DIR (Ordner mit .env, Vorgabe: Ordner dieses Skripts), EDGE_DOCKER (Aufruf von Docker, Vorgabe docker),
# EDGE_FETCH_TIMEOUT_SECONDS (Vorgabe 30, 5 bis 600), EDGE_FETCH_ATTEMPTS (Vorgabe 30, 1 bis 200),
# EDGE_FETCH_RETRY_SECONDS (Vorgabe 10, 1 bis 300), EDGE_START_TIMEOUT_SECONDS (Vorgabe 300, 30 bis 3600).
set -eu

fail() { echo "Edge-Server: $1" >&2; exit "${2:-1}"; }

DIR="${EDGE_DIR:-$(cd "$(dirname "$0")" && pwd)}"
DOCKER="${EDGE_DOCKER:-docker}"
ENV_FILE="$DIR/.env"
CONTROL_ENV="$DIR/.env.control"
LOCAL_ENV="$DIR/.env.local"
CERT_FILE="$DIR/certs/edge.pem"

number() { # number NAME VORGABE MIN MAX → geprüfter Wert in der Variablen NAME
  eval "value=\${$1:-$2}"
  case "$value" in ''|*[!0-9]*) fail "$1 muss eine ganze Zahl sein, ist aber „$value“." 64 ;; esac
  [ "$value" -ge "$3" ] && [ "$value" -le "$4" ] || fail "$1 muss zwischen $3 und $4 liegen, ist aber $value." 64
  eval "$1=\$value"
}
number EDGE_FETCH_TIMEOUT_SECONDS 30 5 600
number EDGE_FETCH_ATTEMPTS 30 1 200
number EDGE_FETCH_RETRY_SECONDS 10 1 300
number EDGE_START_TIMEOUT_SECONDS 300 30 3600

# Liest NAME aus einer Datei mit Zeilen NAME=wert; leer, wenn die Zeile fehlt.
value_of() { [ -f "$2" ] && sed -n "s/^$1=//p" "$2" | tail -n 1 || true; }

need_env() {
  [ -f "$ENV_FILE" ] || fail "Die Datei $ENV_FILE fehlt. Die Startdaten des Servers (cloud-init) legen sie an; ohne sie kennt der Server weder control noch sein Token." 66
  for name in CONTROL_URL EDGE_TOKEN RELAY_PASSWORD EDGE_HOSTNAME EDGE_FQDN NSS_TOKEN; do
    [ -n "$(value_of "$name" "$ENV_FILE")" ] || fail "$name fehlt in $ENV_FILE. eas trägt den Wert beim Anlegen des Servers ein; ohne ihn startet der Server nicht." 66
  done
  CONTROL_URL="$(value_of CONTROL_URL "$ENV_FILE")"
  EDGE_TOKEN="$(value_of EDGE_TOKEN "$ENV_FILE")"
  case "$CONTROL_URL" in http://*|https://*) ;; *) fail "CONTROL_URL in $ENV_FILE muss mit http:// oder https:// beginnen, ist aber „$CONTROL_URL“." 66 ;; esac
}

# fetch PFAD ZIEL: holt eine Datei bei control. Wiederholt bei Ausfällen und solange control noch nicht bereit ist
# (502, 503, 504); andere Antworten beenden den Versuch sofort mit der Meldung von control.
fetch() {
  attempt=1
  while :; do
    # Das Token steht in einer Datei mit engen Rechten, damit es in keiner Prozessliste erscheint.
    header="$(mktemp)"; chmod 600 "$header"
    printf 'header = "Authorization: Bearer %s"\n' "$EDGE_TOKEN" > "$header"
    code="$(curl -sS -K "$header" -o "$2.part" -w '%{http_code}' --max-time "$EDGE_FETCH_TIMEOUT_SECONDS" "$CONTROL_URL$1" 2> "$2.err")" || code=000
    rm -f "$header"
    case "$code" in
      200) mv "$2.part" "$2"; rm -f "$2.err"; return 0 ;;
      000|502|503|504) reason="$(head -c 300 "$2.err" 2>/dev/null; head -c 300 "$2.part" 2>/dev/null)" ;;
      *)
        reason="$(head -c 600 "$2.part" 2>/dev/null)"; rm -f "$2.part" "$2.err"
        fail "control lehnt den Abruf von $1 ab (Status $code): $reason"
        ;;
    esac
    rm -f "$2.part" "$2.err"
    [ "$attempt" -lt "$EDGE_FETCH_ATTEMPTS" ] || fail "control antwortet unter $CONTROL_URL$1 nicht (zuletzt Status $code: $reason). Prüfe, ob der Server control erreicht, und starte danach „sh $0 start“ erneut."
    echo "Edge-Server: $1 noch nicht abrufbar (Status $code), Versuch $attempt von $EDGE_FETCH_ATTEMPTS." >&2
    attempt=$((attempt + 1)); sleep "$EDGE_FETCH_RETRY_SECONDS"
  done
}

random_hex() { head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n'; }

compose() {
  # shellcheck disable=SC2086
  $DOCKER compose --project-directory "$DIR" --env-file "$ENV_FILE" --env-file "$CONTROL_ENV" --env-file "$LOCAL_ENV" "$@"
}

fetch_certificate() { # → 0, wenn sich das Zertifikat geändert hat
  mkdir -p "$DIR/certs"
  ( umask 077; fetch /api/edge/certificate "$CERT_FILE.new" )
  grep -q 'BEGIN CERTIFICATE' "$CERT_FILE.new" && grep -q 'PRIVATE KEY' "$CERT_FILE.new" \
    || { rm -f "$CERT_FILE.new"; fail "control hat unter /api/edge/certificate kein Zertifikat mit Schlüssel geliefert. Den Stand zeigt die Seite „Edge-Server“ der Oberfläche."; }
  if [ -f "$CERT_FILE" ] && cmp -s "$CERT_FILE" "$CERT_FILE.new"; then rm -f "$CERT_FILE.new"; return 1; fi
  # Traefik läuft im Container als root ohne Sonderrechte und liest die Datei über „andere“; der Ordner des Servers
  # selbst gehört root.
  chmod 644 "$CERT_FILE.new"; mv "$CERT_FILE.new" "$CERT_FILE"
}

# Traefik beobachtet den Ordner seiner Regeln. Die Regeldatei wird deshalb mit gleichem Inhalt neu abgelegt; Traefik
# liest dabei auch das Zertifikat neu.
reload_traefik() {
  cp "$DIR/traefik/dynamic.yml" "$DIR/traefik/dynamic.yml.new" && mv "$DIR/traefik/dynamic.yml.new" "$DIR/traefik/dynamic.yml"
}

start() {
  need_env
  command -v curl >/dev/null 2>&1 || fail "curl fehlt auf diesem Server. Installiere es (apt-get install curl) und starte erneut."
  ( umask 077; fetch /api/edge/config "$CONTROL_ENV.new" )
  grep -q '^ORIGIN_URL=' "$CONTROL_ENV.new" || { rm -f "$CONTROL_ENV.new"; fail "control hat unter /api/edge/config keine Einstellungen geliefert (ORIGIN_URL fehlt)."; }
  mv "$CONTROL_ENV.new" "$CONTROL_ENV"

  if [ ! -f "$LOCAL_ENV" ]; then
    (
      umask 077
      {
        echo "# Auf diesem Server erzeugt; die Passwörter gelten nur für den Icecast dieses Servers."
        # Anmeldung der Relays am Origin: Name des Servers und sein Relay-Passwort.
        printf 'RELAY_AUTH=%s\n' "$(printf '%s:%s' "$(value_of EDGE_HOSTNAME "$ENV_FILE")" "$(value_of RELAY_PASSWORD "$ENV_FILE")" | base64 | tr -d '\n')"
        printf 'ICECAST_ADMIN_PASSWORD=%s\n' "$(random_hex)"
        printf 'ICECAST_SOURCE_PASSWORD=%s\n' "$(random_hex)"
      } > "$LOCAL_ENV.new"
    )
    mv "$LOCAL_ENV.new" "$LOCAL_ENV"
  fi

  fetch_certificate || true
  compose pull --quiet 2>&1 || echo "Edge-Server: Die Abbilder ließen sich nicht neu laden; vorhandene werden genutzt." >&2
  compose up -d --wait --wait-timeout "$EDGE_START_TIMEOUT_SECONDS" \
    || fail "Die Dienste sind nach $EDGE_START_TIMEOUT_SECONDS Sekunden nicht bereit. Sieh in „sh $0 status“ und in die Protokolle („$DOCKER compose logs“ in $DIR)."
  echo "Edge-Server: $(value_of EDGE_FQDN "$ENV_FILE") läuft."
}

refresh() {
  need_env
  if fetch_certificate; then
    reload_traefik
    echo "Edge-Server: Zertifikat erneuert, Traefik liest es neu."
  else
    echo "Edge-Server: Zertifikat unverändert."
  fi
}

firewall() {
  port() { # port NAME VORGABE → geprüfter Port; leer bleibt leer
    value="$(value_of "$1" "$CONTROL_ENV")"; value="${value:-$2}"
    [ -n "$value" ] || return 0
    case "$value" in *[!0-9]*) fail "$1 muss ein Port zwischen 1 und 65535 sein, ist aber „$value“. Der Betreiber setzt den Wert über EDGE_ENV am Origin." 64 ;; esac
    [ "$value" -ge 1 ] && [ "$value" -le 65535 ] || fail "$1 muss ein Port zwischen 1 und 65535 sein, ist aber $value. Der Betreiber setzt den Wert über EDGE_ENV am Origin." 64
    printf '%s' "$value"
  }
  ports="$(port EDGE_HTTP_PUBLISH 80), $(port EDGE_HTTPS_PUBLISH 443)"
  ssh_port="$(port EDGE_SSH_PORT '')"
  [ -z "$ssh_port" ] || ports="$ports, $ssh_port"
  rules="$(cat <<RULES
# Von setup.sh erzeugt. Offen sind die Ports der Hörer${ssh_port:+ und SSH auf $ssh_port}; alles andere von außen bleibt zu.
# Die Ports der Container regelt Docker in seinen eigenen Tabellen.
table inet edge_filter
delete table inet edge_filter
table inet edge_filter {
  chain input {
    type filter hook input priority filter; policy drop;
    iifname "lo" accept
    ct state established,related accept
    meta l4proto { icmp, ipv6-icmp } accept
    tcp dport { $ports } accept
  }
}
RULES
)"
  if [ "${1:-}" = --print ]; then printf '%s\n' "$rules"; return 0; fi
  command -v nft >/dev/null 2>&1 || fail "nft fehlt auf diesem Server. Installiere nftables (apt-get install nftables) und starte „sh $0 firewall“ erneut."
  ( umask 077; printf '%s\n' "$rules" > "$DIR/firewall.nft" )
  nft -f "$DIR/firewall.nft" || fail "Die Firewall-Regeln aus $DIR/firewall.nft ließen sich nicht laden. Die Meldung von nft steht darüber."
  echo "Edge-Server: Firewall gesetzt, offen: $ports."
}

case "${1:-}" in
  start) start ;;
  refresh) refresh ;;
  firewall) shift; firewall "$@" ;;
  status) need_env; compose ps ;;
  # Messwerte dieses Servers, so wie eas sie liest: eine Zeile JSON.
  stats) need_env; compose exec -T nss /usr/local/bin/nss --query ;;
  # Trennt alle Hörer dieses Servers, wie eas es vor dem Entfernen tut; ihre Verbindungen stehen dann in der Statistik.
  retire) need_env; compose exec -T nss /usr/local/bin/nss --retire ;;
  *) fail "Unbekannter Aufruf „${1:-}“. Möglich sind: start, refresh, firewall [--print], status, stats, retire." 64 ;;
esac
