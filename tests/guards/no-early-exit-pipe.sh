#!/usr/bin/env bash
# Wächter: Kein Skript mit „pipefail“ prüft einen Text über „printf … | grep -q“. printf schreibt Zeile für Zeile, grep -q
# endet beim ersten Treffer; schreibt printf danach weiter, bricht es mit Code 141 ab, und die Prüfung gilt trotz Treffer
# als gescheitert. Die sichere Form liest aus einem fertigen Text: grep -q 'muster' <<< "$text".
#   no-early-exit-pipe.sh [datei …]   ohne Angabe: alle Shell-Skripte, die Git verfolgt
# Einstellung EARLY_EXIT_PIPE_COMMANDS: Befehle, die zeilenweise schreiben, durch Leerzeichen getrennt.
#   Vorgabe: printf echo (die eingebauten der Shell; eigene Programme schreiben kurze Ausgaben in einem Stück)
set -uo pipefail

commands="${EARLY_EXIT_PIPE_COMMANDS-printf echo}"
if ! [[ "$commands" =~ ^[A-Za-z0-9_.-]+(\ +[A-Za-z0-9_.-]+)*$ ]]; then
  echo "FEHLER: EARLY_EXIT_PIPE_COMMANDS muss Befehlsnamen nennen, durch Leerzeichen getrennt, ist aber „$commands“. Ohne die Einstellung gilt „printf echo“."
  exit 2
fi
if [ "$#" -gt 0 ]; then files=("$@"); else mapfile -t files < <(git ls-files '*.sh'); fi
[ "${#files[@]}" -gt 0 ] || { echo "FEHLER: Kein Shell-Skript gefunden, der Wächter hätte nichts geprüft. Starte ihn im Wurzelordner des Repositorys."; exit 1; }

found=0; checked=0
for file in "${files[@]}"; do
  [ -r "$file" ] || { echo "FEHLER: $file lässt sich nicht lesen. Prüf den Pfad."; found=1; continue; }
  grep -qE '^[[:space:]]*set -[A-Za-z]*o pipefail' "$file" || continue
  checked=$((checked + 1))
  COMMANDS="${commands// /|}" awk -v file="$file" '
    BEGIN { pattern = "(^|[^A-Za-z0-9_.-])(" ENVIRON["COMMANDS"] ")[ \t]([^|]|[|][|])*[|][ \t]*grep[ \t]+(-[A-Za-z]+[ \t]+)*-[A-Za-z]*q" }
    { sub(/\r$/, "") }
    /^[ \t]*#/ { next }
    $0 ~ pattern {
      printf "FEHLER: %s:%d: Die Prüfung läuft über eine Pipe in „grep -q“ und kann unter pipefail trotz Treffer scheitern. Schreib sie als: grep -q \047muster\047 <<< \"$text\"\n", file, NR
      bad = 1
    }
    END { exit bad }
  ' "$file" || found=1
done
[ "$found" -eq 0 ] && echo "In $checked Skripten mit pipefail prüft keines einen Text über eine Pipe in „grep -q“."
exit "$found"
