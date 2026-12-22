#!/usr/bin/env bash
# Installiert Pakete auf einem CI-Rechner: je Versuch eine Zeitgrenze, danach eine Wiederholung. apt-get setzt einen
# abgebrochenen Abruf beim nächsten Versuch fort. Liefert der Paketspiegel dauerhaft langsam, endet der Schritt mit
# einer Meldung, und die Zeitgrenze des Jobs bleibt den Tests.
#   apt-install.sh <paket> [<paket> …]
# Einstellungen (Umgebung):
#   APT_INSTALL_ATTEMPTS          Zahl der Versuche, 1 bis 10 (Vorgabe 3)
#   APT_INSTALL_TIMEOUT_SECONDS   Zeitgrenze je Aufruf von apt-get in Sekunden, 1 bis 1800 (Vorgabe 180)
#   APT_INSTALL_SUDO              Vorsatz für die nötigen Rechte (Vorgabe „sudo“; leer, wenn der Lauf schon root ist)
set -uo pipefail

fail_config() { echo "FEHLER: $1" >&2; exit 2; }
number() {
  case "$2" in ''|*[!0-9]*) fail_config "$1 muss eine ganze Zahl von $3 bis $4 sein, angegeben ist „$2“." ;; esac
  [ "$2" -ge "$3" ] && [ "$2" -le "$4" ] || fail_config "$1 muss zwischen $3 und $4 liegen, angegeben ist $2."
}
attempts="${APT_INSTALL_ATTEMPTS-3}"
limit="${APT_INSTALL_TIMEOUT_SECONDS-180}"
number APT_INSTALL_ATTEMPTS "$attempts" 1 10
number APT_INSTALL_TIMEOUT_SECONDS "$limit" 1 1800
[ "$#" -gt 0 ] || fail_config "Kein Paket angegeben. Aufruf: apt-install.sh <paket> [<paket> …]"
read -r -a elevate <<< "${APT_INSTALL_SUDO-sudo}"

# timeout läuft hinter dem Vorsatz, damit es apt-get mit denselben Rechten beenden kann.
bounded() { "${elevate[@]}" timeout -k 5 "$limit" "$@"; }

reason=""
for attempt in $(seq 1 "$attempts"); do
  bounded apt-get update -q && bounded apt-get install -y -q --no-install-recommends "$@"
  code=$?
  if [ "$code" -eq 0 ]; then
    [ "$attempt" -gt 1 ] && echo "Im Versuch $attempt installiert: $*"
    exit 0
  fi
  if [ "$code" -eq 124 ] || [ "$code" -eq 137 ]; then reason="die Zeitgrenze von $limit s war erreicht"; else reason="apt-get endete mit Code $code"; fi
  echo "Versuch $attempt von $attempts ist gescheitert: $reason."
done

echo "FEHLER: Die Pakete „$*“ ließen sich in $attempts Versuchen nicht installieren (zuletzt: $reason). Meist liefert der Paketspiegel des CI-Rechners langsam oder gestört. Starte den Job neu; hält das an, hilft eine höhere Zeitgrenze in APT_INSTALL_TIMEOUT_SECONDS." >&2
exit 1
