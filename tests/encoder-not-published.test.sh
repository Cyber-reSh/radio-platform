#!/usr/bin/env bash
# Prüft den Wächter tests/guards/encoder-not-published.sh an kleinen Workflows: Jeder Weg, den Encoder hochzuladen, fällt auf.
set -uo pipefail
guard="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/guards/encoder-not-published.sh"
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
failures=0
expect() { # expect <Code> <Name> <Inhalt des Workflows>
  printf '%s\n' "$3" > "$work/w.yml"
  out="$(bash "$guard" "$work")"; local rc=$?
  if [ $rc -eq "$1" ]; then echo "OK $2"; else echo "FEHLER $2: Code $rc, $out"; failures=$((failures + 1)); fi
}
expect 0 "bauen ohne hochladen ist erlaubt" $'file: encoder/Dockerfile\nload: true'
expect 0 "hochladen anderer abbilder ist erlaubt" $'file: backup/Dockerfile\npush: true'
expect 1 "push: true mit dem encoder fällt auf" $'file: encoder/Dockerfile\npush: true'
expect 1 "hochladen nach digest fällt auf" $'file: encoder/Dockerfile\noutputs: type=image,push-by-digest=true,push=true'
expect 1 "bake mit --push fällt auf" 'run: docker buildx bake --file tests/ci/images.hcl --push encoder'
expect 1 "bake in eine registry fällt auf" 'run: docker buildx bake --file tests/ci/images.hcl --set *.output=type=registry encoder'
expect 1 "docker push fällt auf" 'run: docker push ghcr.io/konto/radio-platform-encoder:1'
expect 0 "kommentare zählen nicht" $'# push: true\nfile: encoder/Dockerfile'
rm "$work/w.yml"; bash "$guard" "$work" > /dev/null; [ $? -eq 2 ] && echo "OK ein ordner ohne workflows fällt auf" || { echo "FEHLER ein ordner ohne workflows fällt auf"; failures=$((failures + 1)); }
if [ "$failures" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$failures Prüfung(en) fehlgeschlagen."; exit 1; fi
