#!/usr/bin/env bash
# Prüft den Startbefehl des Icecast-Abbilds mit Attrappen für icecast2 und standby-feeder: Konfiguration aus der Vorlage,
# Speiser der Überbrückung neben Icecast, Neustart nach einem Absturz, kein Neustart bei unbrauchbaren Einstellungen,
# Rückweg ohne Speiser, verständliche Meldungen bei ungültigen Werten.
# Braucht envsubst (Paket gettext-base) und setsid (util-linux).
set -u
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENTRYPOINT="$HERE/../entrypoint.sh"
TEMPLATE="$HERE/../icecast.xml.template"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
failed=0

report() {
  if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2"; [ -n "${3:-}" ] && echo "   $3"; failed=1; fi
}
for tool in envsubst setsid; do
  command -v "$tool" >/dev/null 2>&1 || { echo "FEHLER $tool fehlt auf diesem Rechner; der Test braucht es (envsubst: Paket gettext-base, setsid: util-linux)."; exit 1; }
done

# Die Attrappen schreiben auf, womit sie gestartet wurden. Icecast „läuft“ die angegebene Zeit, der Speiser läuft
# weiter (Code 0) oder endet sofort mit dem Code aus FAKE_FEEDER_CODE.
mkdir -p "$WORK/bin"
cat > "$WORK/bin/icecast2" <<'FAKE'
#!/bin/sh
echo "args=$*" >> "$WORK/icecast.log"
sleep "${FAKE_ICECAST_SECONDS:-0}"
FAKE
cat > "$WORK/bin/standby-feeder" <<'FAKE'
#!/bin/sh
echo "base=$STANDBY_CONFIG_BASE config=$STANDBY_CONFIG source=${ICECAST_SOURCE_PASSWORD:+gesetzt} admin=${ICECAST_ADMIN_PASSWORD:+gesetzt}" >> "$WORK/feeder.log"
[ "${FAKE_FEEDER_CODE:-0}" -eq 0 ] || exit "$FAKE_FEEDER_CODE"
exec sleep 60
FAKE
chmod +x "$WORK/bin/icecast2" "$WORK/bin/standby-feeder"

# start SEKUNDEN [NAME=wert …]: startet den Einstieg in einer eigenen Prozessgruppe und räumt sie danach ab, denn der
# Speiser überlebt die Icecast-Attrappe (im Container beendet ihn das Ende des Hauptprozesses).
start() {
  local seconds="$1" pid; shift
  rm -rf "$WORK/etc" "$WORK/icecast.log" "$WORK/feeder.log"; mkdir -p "$WORK/etc"
  setsid env -i PATH="$WORK/bin:$PATH" WORK="$WORK" FAKE_ICECAST_SECONDS="$seconds" ICECAST_TEMPLATE="$TEMPLATE" \
    STANDBY_CONFIG_BASE="$WORK/etc/icecast.base.xml" STANDBY_CONFIG="$WORK/etc/icecast.xml" \
    ICECAST_SOURCE_PASSWORD='quelle&<1>' ICECAST_ADMIN_PASSWORD='verwaltung"2' "$@" sh "$ENTRYPOINT" > "$WORK/out.log" 2>&1 &
  pid=$!
  wait "$pid"; rc=$?
  kill -KILL -- "-$pid" 2>/dev/null
  out="$(cat "$WORK/out.log")"
  feeder_starts=0; [ -f "$WORK/feeder.log" ] && feeder_starts="$(wc -l < "$WORK/feeder.log" | tr -d ' ')"
}

start 1
[ "$rc" -eq 0 ] && grep -qx "args=-c $WORK/etc/icecast.xml" "$WORK/icecast.log"
report $? "icecast startet mit der erzeugten konfiguration" "rc=$rc $out"
cmp -s "$WORK/etc/icecast.base.xml" "$WORK/etc/icecast.xml" && [ "$(grep -c -- '<!--STANDBY_MOUNTS-->' "$WORK/etc/icecast.xml")" -eq 1 ]
report $? "grundfassung und konfiguration sind gleich und tragen die marke für die ausweich-mounts genau einmal"
grep -q '<source-password>quelle&amp;&lt;1&gt;</source-password>' "$WORK/etc/icecast.xml" && grep -q '<admin-password>verwaltung&quot;2</admin-password>' "$WORK/etc/icecast.xml" \
  && ! grep -q '\${' "$WORK/etc/icecast.xml"
report $? "passwörter stehen für xml maskiert in der konfiguration, kein platzhalter bleibt übrig" "$(grep -n 'password\|\${' "$WORK/etc/icecast.xml")"
grep -q '<sources>400</sources>' "$WORK/etc/icecast.xml" && grep -q '<clients>5000</clients>' "$WORK/etc/icecast.xml"
report $? "ohne angabe: 400 quellen (je stream sender und ausweich) und 5000 hörer" "$(grep -n '<sources>\|<clients>' "$WORK/etc/icecast.xml")"
# Zugriffsprotokoll (Issue 161): Icecast dreht die Datei ab 100 MB und behält genau eine ältere; der Platz ist begrenzt.
grep -q '<logsize>102400</logsize>' "$WORK/etc/icecast.xml" && grep -q '<logarchive>0</logarchive>' "$WORK/etc/icecast.xml"
report $? "ohne angabe: das zugriffsprotokoll dreht ab 100 mb, genau eine ältere datei bleibt" "$(grep -n '<logsize>\|<logarchive>' "$WORK/etc/icecast.xml")"
# Das Fehlerprotokoll geht direkt nach stderr (docker logs). Als Datei im Protokollordner würde Icecast es ab der
# Drehgrenze umbenennen und danach in eine Datei im Volume schreiben; im Container-Protokoll stünde nichts mehr.
grep -q '<errorlog>-</errorlog>' "$WORK/etc/icecast.xml" && ! grep -q 'error\.log' "$HERE/../Dockerfile" "$TEMPLATE"
report $? "das fehlerprotokoll geht direkt nach stderr, keine datei im protokollordner" "$(grep -n 'errorlog\|error\.log' "$WORK/etc/icecast.xml" "$HERE/../Dockerfile")"
grep -q '<client-timeout>30</client-timeout>' "$WORK/etc/icecast.xml" && grep -q '<source-timeout>10</source-timeout>' "$WORK/etc/icecast.xml" \
  && grep -q '<admin>betrieb@localhost</admin>' "$WORK/etc/icecast.xml"
report $? "ohne angabe: 30 s frist für hörer, 10 s für quellen, kontakt betrieb@localhost" "$(grep -n 'timeout>\|<admin>' "$WORK/etc/icecast.xml")"
[ "$(stat -c %a "$WORK/etc/icecast.xml")" = 600 ] && [ "$(stat -c %a "$WORK/etc/icecast.base.xml")" = 600 ]
report $? "beide dateien sind nur für den dienst lesbar" "$(stat -c '%a %n' "$WORK"/etc/*)"
[ "$feeder_starts" -eq 1 ] && grep -qx "base=$WORK/etc/icecast.base.xml config=$WORK/etc/icecast.xml source=gesetzt admin=gesetzt" "$WORK/feeder.log"
report $? "der speiser startet einmal und bekommt beide pfade und beide passwörter" "starts=$feeder_starts $(cat "$WORK/feeder.log" 2>/dev/null)"

start 1 ICECAST_MAX_SOURCES=120 ICECAST_MAX_CLIENTS=250
grep -q '<sources>120</sources>' "$WORK/etc/icecast.xml" && grep -q '<clients>250</clients>' "$WORK/etc/icecast.xml"
report $? "andere werte für quellen und hörer gelten" "$(grep -n '<sources>\|<clients>' "$WORK/etc/icecast.xml")"

start 1 ICECAST_STANDBY=0
[ "$rc" -eq 0 ] && [ "$feeder_starts" -eq 0 ] && grep -q '^args=-c ' "$WORK/icecast.log"
report $? "ICECAST_STANDBY=0 startet icecast ohne speiser (rückweg)" "rc=$rc starts=$feeder_starts $out"

start 4 FAKE_FEEDER_CODE=1 ICECAST_STANDBY_RESTART_DELAY=1
[ "$feeder_starts" -ge 3 ] && printf '%s\n' "$out" | grep -qx 'icecast: Der Speiser der Überbrückung endete mit Code 1 und startet in 1 s neu.'
report $? "ein abgestürzter speiser startet nach der pause neu" "starts=$feeder_starts $out"

start 4 FAKE_FEEDER_CODE=1 ICECAST_STANDBY_RESTART_DELAY=3
[ "$feeder_starts" -eq 2 ] && printf '%s\n' "$out" | grep -qx 'icecast: Der Speiser der Überbrückung endete mit Code 1 und startet in 3 s neu.'
report $? "eine andere pause gilt (3 s: zwei starts in vier sekunden)" "starts=$feeder_starts $out"

start 3 FAKE_FEEDER_CODE=64 ICECAST_STANDBY_RESTART_DELAY=1
[ "$rc" -eq 0 ] && [ "$feeder_starts" -eq 1 ] && printf '%s\n' "$out" | grep -q 'startet mit diesen Einstellungen nicht' && printf '%s\n' "$out" | grep -q 'Icecast läuft ohne Überbrückung weiter'
report $? "code 64 (unbrauchbare einstellungen): kein neuer versuch, icecast läuft weiter" "rc=$rc starts=$feeder_starts $out"

start 1 ICECAST_LOG_SIZE_KB=2048 ICECAST_LOG_ARCHIVE=1 ICECAST_CLIENT_TIMEOUT=45 ICECAST_SOURCE_TIMEOUT=20 ICECAST_ADMIN_EMAIL='technik@example.org'
[ "$rc" -eq 0 ] && grep -q '<logsize>2048</logsize>' "$WORK/etc/icecast.xml" && grep -q '<logarchive>1</logarchive>' "$WORK/etc/icecast.xml" \
  && grep -q '<client-timeout>45</client-timeout>' "$WORK/etc/icecast.xml" && grep -q '<source-timeout>20</source-timeout>' "$WORK/etc/icecast.xml" \
  && grep -q '<admin>technik@example.org</admin>' "$WORK/etc/icecast.xml"
report $? "andere werte für protokoll, fristen und kontakt gelten" "rc=$rc $out $(grep -n '<logsize>\|<logarchive>\|timeout>\|<admin>' "$WORK/etc/icecast.xml" 2>/dev/null)"

for case in 'ICECAST_LOG_ARCHIVE=2|ICECAST_LOG_ARCHIVE muss zwischen 0 und 1 liegen, ist aber 2.' \
            'ICECAST_LOG_SIZE_KB=100|ICECAST_LOG_SIZE_KB muss zwischen 1024 und 104857600 liegen, ist aber 100.' \
            'ICECAST_STANDBY=2|ICECAST_STANDBY muss zwischen 0 und 1 liegen, ist aber 2.' \
            'ICECAST_STANDBY=an|ICECAST_STANDBY muss eine ganze Zahl sein, ist aber „an“.' \
            'ICECAST_STANDBY_RESTART_DELAY=0|ICECAST_STANDBY_RESTART_DELAY muss zwischen 1 und 300 liegen, ist aber 0.' \
            'ICECAST_STANDBY_RESTART_DELAY=301|ICECAST_STANDBY_RESTART_DELAY muss zwischen 1 und 300 liegen, ist aber 301.' \
            'ICECAST_MAX_SOURCES=4001|ICECAST_MAX_SOURCES muss zwischen 1 und 4000 liegen, ist aber 4001.' \
            'ICECAST_TEMPLATE=/gibt/es/nicht|Die Vorlage /gibt/es/nicht ist nicht lesbar (ICECAST_TEMPLATE). Im Abbild liegt sie unter /etc/icecast2/icecast.xml.template.' \
            'ICECAST_ADMIN_PASSWORD=|ICECAST_ADMIN_PASSWORD fehlt. Setze es in der .env des Origin-Servers; control liest damit die Hörerzahlen.'; do
  start 1 "${case%%|*}"
  [ "$rc" -eq 64 ] && [ "$out" = "icecast: ${case#*|}" ] && [ ! -e "$WORK/icecast.log" ] && [ "$feeder_starts" -eq 0 ]
  report $? "ungültig: ${case%%|*} endet mit code 64 und erklärung, nichts startet" "rc=$rc $out"
done

[ "$failed" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "Prüfungen fehlgeschlagen."; exit 1; }
