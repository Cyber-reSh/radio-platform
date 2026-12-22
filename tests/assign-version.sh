#!/usr/bin/env bash
# Prüft bin/assign-version mit einem Wegwerf-Repository: einfache Vergabe, zwei Läufe gleichzeitig (jeder Merge bekommt
# seine eigene Nummer), die feste Stufe für Pull Requests einer Automatik und ein Tag, zu dem VERSION nicht passt.
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
failures=0
report() { if [ "$1" -eq 0 ]; then echo "ok   $2"; else echo "FEHL $2${3:+: $3}"; failures=$((failures + 1)); fi; }
export GIT_AUTHOR_NAME=test GIT_AUTHOR_EMAIL=test@example.org GIT_COMMITTER_NAME=test GIT_COMMITTER_EMAIL=test@example.org
export ASSIGN_VERSION_PAUSE=0

git init --quiet --bare --initial-branch=main "$WORK/origin.git"
git clone --quiet "$WORK/origin.git" "$WORK/seed" 2> /dev/null
(
  cd "$WORK/seed"
  git checkout --quiet -b main 2> /dev/null || true
  mkdir -p bin docs
  cp "$ROOT/bin/next-version" "$ROOT/bin/write-version" "$ROOT/bin/assign-version" bin/
  echo 1.2.3 > VERSION
  printf 'Aktuelle Version: <!--version-->1.2.3<!--/version-->\n' > README.md
  printf 'Seit 1.2.3.\n' > docs/hinweis.md
  git add -A && git commit --quiet -m "Start" && git push --quiet origin main
)
git clone --quiet "$WORK/origin.git" "$WORK/a"
git clone --quiet "$WORK/origin.git" "$WORK/b"
origin_version() { git --git-dir="$WORK/origin.git" show main:VERSION | tr -d '[:space:]'; }
has_tag() { git --git-dir="$WORK/origin.git" rev-parse -q --verify "refs/tags/$1" > /dev/null; }

out="$(cd "$WORK/a" && bash bin/assign-version "patch" 7 "Erster Merge" 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && [ "$(printf '%s\n' "$out" | tail -n 1)" = "version=1.2.4" ] && [ "$(origin_version)" = 1.2.4 ] && has_tag v1.2.4
report $? "ein lauf vergibt die nächste nummer und setzt das tag" "$out"
git --git-dir="$WORK/origin.git" log -1 --format=%B main | grep -q 'Version 1.2.4 (Pull Request #7)' \
  && git --git-dir="$WORK/origin.git" log -1 --format=%B main | grep -q '\[skip ci\]' \
  && git --git-dir="$WORK/origin.git" show main:README.md | grep -q 'version-->1.2.4<'
report $? "der commit nennt pull request und [skip ci], die README trägt die neue nummer"

# Zwei Läufe gleichzeitig: Während Lauf B seinen Commit vorbereitet hat, vergibt Lauf A seine Nummer.
out="$(cd "$WORK/b" && ASSIGN_VERSION_BEFORE_PUSH="cd '$WORK/a' && bash bin/assign-version minor 8 'Zweiter Merge' > /dev/null 2>&1" bash bin/assign-version "patch" 9 "Dritter Merge" 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && [ "$(printf '%s\n' "$out" | tail -n 1)" = "version=1.3.1" ] && has_tag v1.3.0 && has_tag v1.3.1 && [ "$(origin_version)" = 1.3.1 ]
report $? "zwei gleichzeitige läufe bekommen je eine eigene nummer" "$out"
printf '%s' "$out" | grep -q 'hat sich bewegt, die Version wird neu berechnet'
report $? "der verdrängte lauf sagt, dass er neu rechnet" "$out"
[ "$(git --git-dir="$WORK/origin.git" log --format=%s main | grep -c '^Version ')" = 3 ]
report $? "jeder merge hat seinen eigenen versions-commit" "$(git --git-dir="$WORK/origin.git" log --format=%s main | tr '\n' '|')"

# Pull Requests einer Automatik: Dependabot hängt neben dem eingestellten Label von sich aus die Stufe des Pakets an
# (Issue 153). Für diese Autoren zählt die feste Stufe; alle anderen behalten die höchste Stufe ihrer Labels.
out="$(cd "$WORK/a" && ASSIGN_VERSION_AUTHOR='dependabot[bot]' bash bin/assign-version "minor,patch" 20 "Pakete der Oberfläche" 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && [ "$(printf '%s\n' "$out" | tail -n 1)" = "version=1.3.2" ] && [ "$(origin_version)" = 1.3.2 ] \
  && printf '%s' "$out" | grep -q 'dependabot\[bot\]' && printf '%s' "$out" | grep -q 'feste Stufe patch'
report $? "ein pull request von dependabot mit minor und patch hebt um patch und sagt warum" "$out"
out="$(cd "$WORK/a" && ASSIGN_VERSION_AUTHOR='jemand' bash bin/assign-version "minor,patch" 21 "Neue Funktion" 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && [ "$(printf '%s\n' "$out" | tail -n 1)" = "version=1.4.0" ] && ! printf '%s' "$out" | grep -q 'feste Stufe'
report $? "bei anderen autoren gilt weiter die höchste stufe der labels" "$out"
out="$(cd "$WORK/a" && ASSIGN_VERSION_FIXED_LEVEL_AUTHORS='dependabot[bot], renovate[bot]' ASSIGN_VERSION_FIXED_LEVEL=minor ASSIGN_VERSION_AUTHOR='renovate[bot]' bash bin/assign-version "major" 22 "Pakete" 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && [ "$(printf '%s\n' "$out" | tail -n 1)" = "version=1.5.0" ] && printf '%s' "$out" | grep -q 'feste Stufe minor'
report $? "autoren und feste stufe kommen aus den einstellungen" "$out"
out="$(cd "$WORK/a" && ASSIGN_VERSION_FIXED_LEVEL_AUTHORS='' ASSIGN_VERSION_AUTHOR='dependabot[bot]' bash bin/assign-version "minor,patch" 23 "Pakete" 2>&1)"; rc=$?
[ "$rc" -eq 0 ] && [ "$(printf '%s\n' "$out" | tail -n 1)" = "version=1.6.0" ]
report $? "eine leere liste der autoren schaltet die feste stufe ab" "$out"
out="$(cd "$WORK/a" && ASSIGN_VERSION_FIXED_LEVEL=riesig ASSIGN_VERSION_AUTHOR='dependabot[bot]' bash bin/assign-version "patch" 24 "Pakete" 2>&1)"; rc=$?
[ "$rc" -ne 0 ] && printf '%s' "$out" | grep -q 'ASSIGN_VERSION_FIXED_LEVEL muss major, minor oder patch sein' && [ "$(origin_version)" = 1.6.0 ]
report $? "eine unbekannte feste stufe wird erklärt und ändert nichts" "$out"

# Ein Tag, zu dem VERSION nicht passt (etwa nach einem abgebrochenen Lauf), wird erklärt statt überschrieben.
git --git-dir="$WORK/origin.git" tag v1.6.1 main
out="$(cd "$WORK/a" && ASSIGN_VERSION_ATTEMPTS=2 bash bin/assign-version "patch" 10 "Vierter Merge" 2>&1)"; rc=$?
[ "$rc" -ne 0 ] && printf '%s' "$out" | grep -q 'Das Tag v1.6.1 gibt es schon' && printf '%s' "$out" | grep -q 'ließ sich in 2 Versuchen nicht vergeben' && [ "$(origin_version)" = 1.6.0 ]
report $? "ein verwaistes tag bricht mit erklärung ab und ändert nichts" "$out"

out="$(cd "$WORK/a" && bash bin/assign-version "patch" "" 2>&1)"; rc=$?
[ "$rc" -ne 0 ] && printf '%s' "$out" | grep -q 'Nummer des Pull Requests fehlt'
report $? "fehlende nummer wird erklärt" "$out"
out="$(cd "$WORK/a" && ASSIGN_VERSION_ATTEMPTS=0 bash bin/assign-version "patch" 11 2>&1)"; rc=$?
[ "$rc" -ne 0 ] && printf '%s' "$out" | grep -q 'ASSIGN_VERSION_ATTEMPTS muss eine Zahl von 1 bis 20 sein'
report $? "ungültige zahl der versuche wird erklärt" "$out"

[ "$failures" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; }
