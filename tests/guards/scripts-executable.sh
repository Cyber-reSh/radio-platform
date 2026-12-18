#!/usr/bin/env bash
# Wächter: Jede Datei im Repository, die mit „#!“ beginnt, steht mit Ausführrecht (Modus 100755) in Git. Sonst endet
# etwa „./deploy.sh“ nach dem Kopieren auf den Server mit „Permission denied“. Unter Windows setzt Git das Recht nicht
# von selbst; nachholen mit „git update-index --chmod=+x <datei>“.
#   scripts-executable.sh   prüft alle Dateien, die Git verfolgt
set -uo pipefail
found=0
while IFS=$'\t' read -r meta path; do
  mode="${meta%% *}"
  [ "$mode" = 100644 ] || continue
  if [ "$(head -c 2 -- "$path" 2>/dev/null | tr -d '\0')" = '#!' ]; then
    echo "FEHLER: $path beginnt mit #!, steht aber ohne Ausführrecht in Git. Hol es nach mit: git update-index --chmod=+x $path"
    found=1
  fi
done < <(git ls-files -s)
[ "$found" -eq 0 ] && echo "Alle Skripte mit #! sind ausführbar."
exit "$found"
