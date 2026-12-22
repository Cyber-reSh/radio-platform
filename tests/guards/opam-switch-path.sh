#!/usr/bin/env bash
# Wächter: Kein Dockerfile nennt einen opam-Switch als festen Pfad (…/.opam/5.3/…). Der Switch der Basisabbilder
# ocaml/opam trägt die OCaml-Version. Hebt Dependabot das Basisabbild, zeigt ein fester Pfad ins Leere, und der Bau
# bricht erst nach dem langen Übersetzen ab. Pfade kommen deshalb aus „opam var prefix“ (Muster: encoder/Dockerfile,
# Ordner /tmp/stage/root). Die FROM-Zeile und Kommentare zählen nicht mit.
#   opam-switch-path.sh [datei …]   ohne Angabe: alle Dockerfiles, die Git verfolgt
# Einstellung OPAM_SWITCH_PATH_PATTERN: erweiterter regulärer Ausdruck für einen festen Switch in einem Pfad.
#   Vorgabe: ein Switch, der mit einer Ziffer beginnt (eine OCaml-Version).
set -uo pipefail

pattern="${OPAM_SWITCH_PATH_PATTERN-/\\.opam/[0-9][A-Za-z0-9.+~_-]*}"
if [ -z "$pattern" ]; then
  echo "FEHLER: OPAM_SWITCH_PATH_PATTERN ist leer. Gib einen regulären Ausdruck für den festen Switch an oder lass die Einstellung weg, dann gilt die Vorgabe."
  exit 2
fi
printf '' | grep -E -- "$pattern" >/dev/null 2>&1
if [ "$?" -gt 1 ]; then
  echo "FEHLER: OPAM_SWITCH_PATH_PATTERN („$pattern“) ist kein gültiger erweiterter regulärer Ausdruck. Prüf Klammern und Zeichenklassen."
  exit 2
fi

if [ "$#" -gt 0 ]; then files=("$@"); else mapfile -t files < <(git ls-files | grep -iE '(^|/)([^/]*\.)?dockerfile$'); fi
[ "${#files[@]}" -gt 0 ] || { echo "FEHLER: Kein Dockerfile gefunden, der Wächter hätte nichts geprüft. Starte ihn im Wurzelordner des Repositorys."; exit 1; }

found=0
for file in "${files[@]}"; do
  PATTERN="$pattern" awk -v file="$file" '
    { sub(/\r$/, "") }
    $1 ~ /^#/ || toupper($1) == "FROM" { next }
    match($0, ENVIRON["PATTERN"]) {
      name = substr($0, RSTART, RLENGTH); sub(/^.*\.opam\//, "", name)
      printf "FEHLER: %s:%d: Der Pfad nennt den opam-Switch „%s“ fest. Der Switch folgt der OCaml-Version des Basisabbilds, ein neues Basisabbild lässt den Bau an dieser Zeile abbrechen. Nimm den Präfix aus „opam var prefix“ (Muster: encoder/Dockerfile, Ordner /tmp/stage/root).\n", file, NR, name
      bad = 1
    }
    END { exit bad }
  ' "$file" || found=1
done

word="Dockerfiles"; [ "${#files[@]}" -eq 1 ] && word="Dockerfile"
[ "$found" -eq 0 ] && echo "In ${#files[@]} $word steht kein opam-Switch fest in einem Pfad."
exit "$found"
