#!/usr/bin/env bash
# Wächter: Prüft ohne Anmeldung, ob GHCR ein Encoder-Abbild ausliefert. Es enthält FDK-AAC und darf nicht verteilt werden.
#   encoder-not-public.sh <besitzer/paket>   zum Beispiel brightcolor/radio-platform-encoder
# Exit 0: nicht abrufbar. Exit 1: öffentlich abrufbar. Exit 2: GHCR hat nicht verwertbar geantwortet.
set -uo pipefail
package="${1:?Gib das Paket an, zum Beispiel brightcolor/radio-platform-encoder.}"
registry="${GHCR_URL:-https://ghcr.io}"
body="$(mktemp)"; trap 'rm -f "$body"' EXIT

not_public() { echo "OK in GHCR ist kein Encoder-Abbild ohne Anmeldung abrufbar ($1)"; exit 0; }

# GHCR verweigert für private und fehlende Pakete schon das anonyme Token (401, 403 oder 404).
code="$(curl -sS -o "$body" -w '%{http_code}' "$registry/token?scope=repository:$package:pull")" || code=000
case "$code" in
  200) ;;
  401|403|404) not_public "Token: $code" ;;
  *) echo "FEHLER: GHCR hat beim anonymen Token mit $code geantwortet. Ob das Encoder-Abbild öffentlich ist, ließ sich nicht prüfen. Starte den Lauf später erneut."; exit 2 ;;
esac
token="$(sed -n 's/.*"token"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$body")"
[ -n "$token" ] || { echo "FEHLER: GHCR hat ein Token ohne Inhalt geliefert. Starte den Lauf später erneut."; exit 2; }

code="$(curl -sS -o /dev/null -w '%{http_code}' -H "Authorization: Bearer $token" "$registry/v2/$package/tags/list")" || code=000
case "$code" in
  200) echo "FEHLER: In GHCR liegt ein öffentliches Encoder-Abbild ($package). Es enthält FDK-AAC und darf nicht verteilt werden. Lösche das Paket in GitHub unter Packages, Package settings, „Delete this package“."; exit 1 ;;
  401|403|404) not_public "Liste: $code" ;;
  *) echo "FEHLER: GHCR hat bei der Liste der Abbilder mit $code geantwortet. Starte den Lauf später erneut."; exit 2 ;;
esac
