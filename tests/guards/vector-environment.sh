#!/usr/bin/env bash
# Wächter: Jeder Wert, den die Vector-Konfiguration als ${NAME} liest, steht in jeder Compose-Datei beim Dienst vector.
# Fehlt einer, startet Vector dort nicht („Missing environment variable in config“), und die Statistik bleibt leer. Der
# Gesamtlauf merkt das erst nach dem Bau aller Abbilder.
#   vector-environment.sh [compose-datei …]   ohne Angabe: die Dateien für den Betrieb (Origin und Edge-Server) und für den Gesamtlauf
# Einstellung VECTOR_CONFIG_FILE: geprüfte Vector-Konfiguration, Vorgabe deploy/origin/vector/vector.yaml.
set -uo pipefail

config="${VECTOR_CONFIG_FILE:-deploy/origin/vector/vector.yaml}"
[ -r "$config" ] || { echo "FEHLER: $config ist nicht lesbar. Starte den Wächter im Wurzelordner des Repositorys oder setz VECTOR_CONFIG_FILE."; exit 1; }
if [ "$#" -gt 0 ]; then files=("$@"); else files=(deploy/origin/compose.yaml deploy/test/compose.yaml deploy/edge/compose.yaml); fi

mapfile -t names < <(sed 's/\r$//' "$config" | grep -vE '^[[:space:]]*#' | grep -oE '\$\{[A-Z0-9_]+' | cut -c3- | sort -u)
[ "${#names[@]}" -gt 0 ] || { echo "FEHLER: $config liest keinen Wert aus der Umgebung, der Wächter hätte nichts geprüft. Prüf VECTOR_CONFIG_FILE."; exit 1; }

found=0
for file in "${files[@]}"; do
  [ -r "$file" ] || { echo "FEHLER: $file ist nicht lesbar. Prüf den Pfad der Compose-Datei."; found=1; continue; }
  # Namen unter „environment:“ des Dienstes vector: zwei Leerzeichen für den Dienst, vier für den Schlüssel, sechs für die Werte.
  present="$(awk '
    { sub(/\r$/, "") }
    /^  [^ #]/ { service = ($0 ~ /^  vector:/); block = 0 }
    /^[^ #]/ { service = 0; block = 0 }
    service && /^    [^ #]/ { block = ($0 ~ /^    environment:/); next }
    service && block && /^      [A-Z0-9_]+:/ { name = $1; sub(/:.*/, "", name); print name }
  ' "$file")"
  for name in "${names[@]}"; do
    grep -qxF -- "$name" <<< "$present" && continue
    echo "FEHLER: $file: Dem Dienst vector fehlt „$name“. $config liest diesen Wert, ohne ihn startet Vector nicht. Trag ihn dort unter „environment“ ein."
    found=1
  done
done

[ "$found" -eq 0 ] && echo "Der Dienst vector bekommt in ${#files[@]} Compose-Dateien alle ${#names[@]} Werte, die $config liest."
exit "$found"
