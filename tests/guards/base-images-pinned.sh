#!/usr/bin/env bash
# Wächter: Jedes Basisabbild in einem Dockerfile steht mit Tag und Digest fest (name:tag@sha256:…). So nimmt ein Bau
# immer dasselbe Abbild, und ein neuer Stand kommt als Pull Request von Dependabot. Erlaubt sind außerdem Stufen
# derselben Datei, „scratch“ und ein Build-Argument, dessen Vorgabe eine Stufe mit festem Stand nennt. Jeder Ordner mit
# einem Dockerfile steht in .github/dependabot.yml bei „docker“, damit der feste Stand gepflegt wird.
#   base-images-pinned.sh [datei …]   ohne Angabe: alle Dockerfiles, die Git verfolgt
set -uo pipefail
if [ "$#" -gt 0 ]; then files=("$@"); else mapfile -t files < <(git ls-files | grep -iE '(^|/)([^/]*\.)?dockerfile$'); fi
[ "${#files[@]}" -gt 0 ] || { echo "FEHLER: Kein Dockerfile gefunden, der Wächter hätte nichts geprüft. Starte ihn im Wurzelordner des Repositorys."; exit 1; }

found=0
for file in "${files[@]}"; do
  awk -v file="$file" '
    function pinned(ref,   at, left, hex, last) {
      at = index(ref, "@"); if (!at) return 0
      left = substr(ref, 1, at - 1); hex = substr(ref, at + 1)
      if (substr(hex, 1, 7) != "sha256:") return 0
      hex = substr(hex, 8); if (length(hex) != 64 || hex !~ /^[0-9a-f]+$/) return 0
      last = left; sub(/^.*\//, "", last)
      return index(last, ":") > 1
    }
    { sub(/\r$/, "") }
    toupper($1) == "ARG" {
      eq = index($2, "=")
      if (eq) { value = substr($2, eq + 1); gsub(/^["\047]|["\047]$/, "", value); defaults[substr($2, 1, eq - 1)] = value }
      next
    }
    toupper($1) == "FROM" {
      i = 2; while ($i ~ /^--/) i++
      ref = $i; argument = ""
      if (ref ~ /^\$\{?[A-Za-z_][A-Za-z0-9_]*\}?$/) {
        argument = ref; gsub(/[${}]/, "", argument)
        if (!(argument in defaults)) {
          printf "FEHLER: %s:%d: Das Basisabbild kommt aus dem Build-Argument %s ohne Vorgabe. Gib ihm als Vorgabe den Namen einer Stufe mit festem Stand (FROM name:tag@sha256:… AS stufe).\n", file, NR, argument
          bad = 1; ref = ""
        } else ref = defaults[argument]
      }
      if (ref != "" && ref != "scratch" && !(tolower(ref) in stages) && !pinned(ref)) {
        if (argument != "")
          printf "FEHLER: %s:%d: Das Build-Argument %s hat als Vorgabe das Abbild „%s“ ohne festen Stand. Leg eine Stufe „FROM name:tag@sha256:… AS stufe“ an und setz die Vorgabe auf deren Namen. Den Digest zeigt: docker buildx imagetools inspect %s\n", file, NR, argument, ref, ref
        else
          printf "FEHLER: %s:%d: Das Basisabbild „%s“ steht ohne festen Stand da. Schreib es als name:tag@sha256:… Den Digest zeigt: docker buildx imagetools inspect %s\n", file, NR, ref, ref
        bad = 1
      }
      for (j = i + 1; j < NF; j++) if (toupper($j) == "AS") stages[tolower($(j + 1))] = 1
    }
    END { exit bad }
  ' "$file" || found=1
done

# Ordner, die Dependabot bei „docker“ pflegt (directory oder directories im Abschnitt des Ökosystems).
config=.github/dependabot.yml
watched="$(awk '
  /package-ecosystem:/ { docker = ($0 ~ /package-ecosystem:[[:space:]]*"?docker"?[[:space:]]*$/) }
  docker && /director(y|ies):/ { line = $0; sub(/^[^:]*:/, "", line); gsub(/[][",\047]/, " ", line); print line }
' "$config" 2>/dev/null | tr -s ' ' '\n' | sed '/^$/d')"
for file in "${files[@]}"; do
  dir="/$(dirname "$file")"; [ "$dir" = "/." ] && dir="/"
  if ! printf '%s\n' "$watched" | grep -qxF "$dir"; then
    echo "FEHLER: Der Ordner $dir enthält ein Dockerfile ($file), steht aber in $config nicht bei „docker“. Trag ihn dort unter directories ein, sonst veraltet der feste Stand unbemerkt."
    found=1
  fi
done

[ "$found" -eq 0 ] && echo "Alle Basisabbilder in ${#files[@]} Dockerfiles stehen mit Tag und Digest fest, und Dependabot pflegt ihre Ordner."
exit "$found"
