#!/usr/bin/env bash
# Prüft das Encoder-Abbild im Lauf: Icecast, ein Stub für control, Encoder mit den Golden Files aus
# control/tests/Encoder/ScriptRendererTest und Quellen per Icecast und Shoutcast v1.
# Ausgabe: eine Zeile „OK …“ oder „FEHLER …“ je Prüfung. Exit 0 nur, wenn alle bestehen.
#
# Umgebung: ENCODER_IMAGE, ICECAST_IMAGE, TOOLS_IMAGE (Abbilder), BUILD=0 (nicht bauen), KEEP=1 (nicht aufräumen),
# IT_LOG_DIR (Ordner für die vollständigen Protokolle der Encoder, falls eine Prüfung scheitert).
# Alles, was der Lauf anlegt (Container, Netz, Volumes), trägt das Label rp-it=<Lauf> und wird am Ende entfernt.
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

# Unter Git Bash (Windows) braucht docker den Pfad in Windows-Form, weil MSYS_NO_PATHCONV die Umwandlung abschaltet.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && { pwd -W 2>/dev/null || pwd; })"
ENCODER_IMAGE="${ENCODER_IMAGE:-radio-platform-encoder:liquidsoap}"
ICECAST_IMAGE="${ICECAST_IMAGE:-radio-platform-icecast:test}"
TOOLS_IMAGE="${TOOLS_IMAGE:-radio-platform-encoder-tools:test}"
RUN="rp-it-$(date +%s)-$$-$RANDOM"
SOURCE_PASSWORD=fixture-source-password   # Quellpasswort der Testsender (Golden Files)
RESERVE_PASSWORD=fixture-reserve-password # Passwort der Reservequelle
ICECAST_PASSWORD=fixture-relay-password   # Quellpasswort des Prüf-Icecast, zugleich Ziel der Weitergabe
TOKEN=integration-token
FAILURES=0
ENCODERS=()

RESULTS="$(mktemp -d)"
cleanup() {
  rm -rf "$RESULTS"
  if [ "$FAILURES" -gt 0 ]; then
    for name in "${ENCODERS[@]}"; do
      echo "--- Protokoll $name (Ende)"
      docker logs --tail 40 "$RUN-$name" 2>&1 | sed 's/^/    /'
      echo "--- Wechsel und Fehler $name"
      docker logs "$RUN-$name" 2>&1 | grep -E '\[(takt|quelle|sendung|durchleitung)[^]]*\]|Fatal' | grep -v 'Content type' | tail -n 30 | sed 's/^/    /'
      if [ -n "${IT_LOG_DIR:-}" ]; then mkdir -p "$IT_LOG_DIR" && docker logs "$RUN-$name" > "$IT_LOG_DIR/$name.log" 2>&1; fi
    done
    [ -n "${IT_LOG_DIR:-}" ] && echo "Vollständige Protokolle: $IT_LOG_DIR"
  fi
  if [ "${KEEP:-0}" = 1 ]; then echo "Behalten: Netz und Container mit Label rp-it=$RUN"; return; fi
  docker ps -aq --filter "label=rp-it=$RUN" | xargs -r docker rm -f >/dev/null 2>&1
  docker network rm "$RUN" >/dev/null 2>&1
  docker volume ls -q --filter "label=rp-it=$RUN" | xargs -r docker volume rm >/dev/null 2>&1
}
trap cleanup EXIT

die() { echo "FEHLER $1"; FAILURES=$((FAILURES + 1)); exit 1; }

run() { docker run --label "rp-it=$RUN" --network "$RUN" "$@"; }
tools() { run --rm -v "$RUN-work:/work" -v "$RUN-fallback:/fallback" -v "$RUN-scripts:/scripts" -v "$RUN-sock:/sock" -v "$RUN-hls:/hls" "$TOOLS_IMAGE" "$@"; }
check() {
  local out rc
  out="$(tools python3 /opt/it/checks.py "$@" 2>&1)"; rc=$?
  if [ $rc -eq 0 ]; then printf '%s\n' "$out" | tail -n 1; else printf '%s\n' "$out"; FAILURES=$((FAILURES + 1)); fi
}
report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }
# Messungen, die einander nicht stören, laufen gleichzeitig: je Zeile der Eingabe die Angaben für checks.py. Gemeldet
# werden sie in der Reihenfolge der Zeilen.
checks() {
  local -a args pids=()
  local dir i rc
  dir="$(mktemp -d "$RESULTS/checks.XXXXXX")"
  while read -r -a args; do
    [ "${#args[@]}" -gt 0 ] || continue
    i="${#pids[@]}"
    tools python3 /opt/it/checks.py "${args[@]}" > "$dir/$i" 2>&1 < /dev/null &
    pids+=("$!")
  done
  for i in "${!pids[@]}"; do
    wait "${pids[$i]}"; rc=$?
    if [ $rc -eq 0 ]; then tail -n 1 "$dir/$i"; else cat "$dir/$i"; FAILURES=$((FAILURES + 1)); fi
  done
}
# Abschnitte, die nebeneinander laufen, je eine Funktion <name>_part. Ihre Ausgabe erscheint am Ende der Reihe nach. Ein
# Abschnitt ohne Ergebnis ist abgebrochen und zählt als gescheitert.
parts() {
  local part count
  for part in "$@"; do ( FAILURES=0; declare -F "${part}_part" > /dev/null || exit 1; "${part}_part"; echo "$FAILURES" > "$RESULTS/$part.count" ) > "$RESULTS/$part.out" 2>&1 < /dev/null & done
  wait
  for part in "$@"; do
    echo "--- $part"; cat "$RESULTS/$part.out"
    count="$(cat "$RESULTS/$part.count" 2>/dev/null)" || { echo "FEHLER Der Abschnitt $part ist abgebrochen."; count=1; }
    FAILURES=$((FAILURES + count))
  done
}
# Wartet bis zu $1 Sekunden, bis der Befehl dahinter gelingt.
wait_for() { local limit="$1"; shift; for _ in $(seq 1 "$limit"); do "$@" && return 0; sleep 1; done; return 1; }
# grep liest das ganze Protokoll: Mit „grep -q“ endet grep beim ersten Treffer, docker logs stirbt an SIGPIPE, und
# pipefail meldet den Treffer als Fehlschlag.
logs_contain() { docker logs ${3:+--since "$3"} "$RUN-$1" 2>&1 | grep -- "$2" >/dev/null; }
restarts() { docker inspect -f '{{.RestartCount}}' "$RUN-$1" 2>/dev/null; }
restarted_at_least() { [ "$(restarts "$1")" -ge "$2" ]; }
# Icecast führt den Mount (nach einem Neustart meldet sich der Encoder dort erst etwas nach „Switch to programm“ an).
mount_listed() { tools curl -sf --max-time 5 http://icecast:8000/status-json.xsl 2>/dev/null | grep "\"listenurl\":\"[^\"]*$1\"" >/dev/null; }
# Aussetzer: Die Sendung fiel auf die Ersatzquelle zurück, obwohl die Quelle verbunden blieb.
# Wie oft die Durchleitung schon auf die Quelle geschaltet hat. Docker behält das Protokoll über Neustarts hinweg.
source_switches() { docker logs "$RUN-$1" 2>&1 | grep -c 'durchleitung:3\] Switch to quelle'; }
switched_again() { [ "$(source_switches "$1")" -gt "$2" ]; }
dropouts() { docker logs ${2:+--since "$2"} "$RUN-$1" 2>&1 | grep -c 'sendung:3\] Switch to ersatz with transition'; }

# Wie oft ein Sender eine Meldung geschickt hat, optional mit Text in den Daten.
event_count() {
  tools python3 -c 'import json, sys
events = [json.loads(line).get("event") or {} for line in open("/work/events.jsonl", encoding="utf-8") if line.strip()]
text = sys.argv[3]
print(sum(1 for e in events if e.get("station") == sys.argv[1] and e.get("type") == sys.argv[2] and text in json.dumps(e.get("data"), ensure_ascii=False)))' "$1" "$2" "${3:-}"
}
# Was ein Sender mit Reservequelle der Reihe nach auf Sendung gemeldet hat, etwa „fallback main reserve“.
on_air_order() {
  tools python3 -c 'import json, sys
events = [json.loads(line).get("event") or {} for line in open("/work/events.jsonl", encoding="utf-8") if line.strip()]
hits = sorted((e["at"], dict(e["data"])["source"]) for e in events if e.get("station") == sys.argv[1] and e.get("type") == "on_air")
print(" ".join(source for _, source in hits))' "$1"
}
on_air_is() { [ "$(on_air_order "$1")" = "$2" ]; }
on_air_ends() { [[ " $(on_air_order "$1")" == *" $2" ]]; }
reported_more_than() { [ "$(event_count "$1" "$2")" -gt "$3" ]; }

# encoder KÜRZEL FIXTURE [weitere Angaben für docker run]
encoder() {
  local slug="$1" fixture="$2"
  ENCODERS+=("$slug")
  # --restart steht für den encoder-agent, der Liquidsoap nach jedem Ende neu startet.
  run -d --restart on-failure --name "$RUN-$slug" --network-alias "encoder-$slug" \
    -e CONTROL_EVENTS_URL=http://control:8080/api/internal/encoder/events -e CONTROL_TOKEN="$TOKEN" \
    -e ICECAST_HOST=icecast -e ICECAST_PORT=8000 -e ICECAST_SOURCE_PASSWORD="$ICECAST_PASSWORD" -e ENCODER_FALLBACK_DIR=/fallback \
    -e ENCODER_CONTROL_SOCKET="/sock/$slug.sock" -v "$RUN-sock:/sock" -e ENCODER_HLS_DIR=/hls -v "$RUN-hls:/hls" "${@:3}" \
    -v "$RUN-scripts:/scripts:ro" -v "$RUN-fallback:/fallback:ro" "$ENCODER_IMAGE" liquidsoap "/scripts/$fixture.liq" >/dev/null
}

if [ "${BUILD:-1}" = 1 ]; then
  docker build -q -f "$ROOT/icecast/Dockerfile" -t "$ICECAST_IMAGE" "$ROOT" >/dev/null || die "Icecast-Abbild ließ sich nicht bauen"
  docker build -q -f "$ROOT/encoder/tests/tools.Dockerfile" -t "$TOOLS_IMAGE" "$ROOT" >/dev/null || die "Hilfsabbild ließ sich nicht bauen"
  docker image inspect "$ENCODER_IMAGE" >/dev/null 2>&1 \
    || docker build -q -f "$ROOT/encoder/Dockerfile" --target liquidsoap-runtime -t "$ENCODER_IMAGE" "$ROOT" >/dev/null \
    || die "Encoder-Abbild ließ sich nicht bauen"
fi

docker network create --label "rp-it=$RUN" "$RUN" >/dev/null || die "Netz ließ sich nicht anlegen"
for volume in work fallback scripts sock hls; do docker volume create --label "rp-it=$RUN" "$RUN-$volume" >/dev/null; done

# Quelle: 60 s Rauschen mit Ton als MP3 112 kbps, damit Durchleitung und Neukodierung unterscheidbar sind.
# Ersatz: 20 s Ton 1 kHz je Sender.
tools sh -c '
  set -e
  cp /opt/it/fixtures/*.liq /scripts/
  # Derselbe Sender unter anderem Namen, ohne Ersatzprogramm und mit einem Abgleich je Sekunde.
  sed -e "s/station_slug = \"test\"/station_slug = \"late\"/" -e "s#mount=\"/test/#mount=\"/late/#" -e "s#mount=\"/relay/#mount=\"/late-relay/#" \
    -e "s/delay=30\\., every=30\\., reload_on_change/delay=1., every=1., reload_on_change/" /opt/it/fixtures/push-mp3.liq > /scripts/late.liq
  # Der Sender mit HLS unter anderem Namen; sein Encoder bekommt einen Ordner ohne Schreibrecht.
  sed -e "s/station_slug = \"adaptive\"/station_slug = \"blocked\"/" -e "s#mount=\"/adaptive/#mount=\"/blocked/#" /opt/it/fixtures/hls.liq > /scripts/blocked.liq
  ffmpeg -nostdin -loglevel error -f lavfi -i "anoisesrc=d=60:c=pink:a=0.2:seed=42" -f lavfi -i "sine=frequency=330:duration=60" \
    -filter_complex "[0][1]amix=inputs=2,aformat=channel_layouts=stereo" -ar 44100 -c:a libmp3lame -b:a 112k \
    -write_xing 0 -id3v2_version 0 /work/source-112k.mp3
  # Stumme Quelle, die später Ton liefert: 24 s Stille, danach das Rauschen, in derselben Verbindung.
  ffmpeg -nostdin -loglevel error -f lavfi -i "anullsrc=r=44100:cl=stereo:d=24" -i /work/source-112k.mp3 \
    -filter_complex "[0][1]concat=n=2:v=0:a=1" -ar 44100 -c:a libmp3lame -b:a 112k -write_xing 0 -id3v2_version 0 /work/silent-start.mp3
  # Störung: Anfang einer MP3 mit ID3- und Xing-Kopf, mitten in den Strom geschickt, wie ihn manche Sendeprogramme liefern.
  ffmpeg -nostdin -loglevel error -f lavfi -i "sine=frequency=550:duration=2" -ac 2 -ar 44100 -c:a libmp3lame -b:a 112k /work/glitch.mp3
  # Reservequelle: ein Ton, der sonst nirgends vorkommt, und eine, die nur Stille sendet.
  ffmpeg -nostdin -loglevel error -f lavfi -i "sine=frequency=770:duration=30" -ac 2 -ar 44100 -c:a libmp3lame -b:a 112k -write_xing 0 -id3v2_version 0 /work/reserve.mp3
  ffmpeg -nostdin -loglevel error -f lavfi -i "anullsrc=r=44100:cl=stereo:d=30" -c:a libmp3lame -b:a 112k -write_xing 0 -id3v2_version 0 /work/silence.mp3
  for slug in test shout pull reserve adaptive blocked; do
    mkdir -p /fallback/$slug
    ffmpeg -nostdin -loglevel error -f lavfi -i "sine=frequency=1000:duration=20" -af volume=0.3 -ac 2 -ar 44100 /fallback/$slug/fallback.wav
  done
  touch /work/events.jsonl
  chmod -R a+rwX /work /fallback /scripts /sock /hls
' || die "Testdateien ließen sich nicht erzeugen"

docker run --rm "$ENCODER_IMAGE" liquidsoap --build-config 2>&1 | grep -Eq 'FDK-AAC +: yes'
report $? "liquidsoap mit fdkaac gebaut"
for fixture in push-mp3 shoutcast-latin1 pull reserve-push reserve-pull hls; do
  out="$(run --rm -e CONTROL_EVENTS_URL=http://control:8080 -e CONTROL_TOKEN=x -e ICECAST_SOURCE_PASSWORD=x \
    -v "$RUN-scripts:/scripts:ro" "$ENCODER_IMAGE" liquidsoap --check "/scripts/$fixture.liq" 2>&1)"
  report $? "skript $fixture.liq" "$(printf '%s' "$out" | tail -n 4 | tr '\n' ' ')"
done

run -d --name "$RUN-icecast" --network-alias icecast -e ICECAST_SOURCE_PASSWORD="$ICECAST_PASSWORD" \
  -e ICECAST_ADMIN_PASSWORD=integration-admin -e ICECAST_HOSTNAME=icecast "$ICECAST_IMAGE" >/dev/null
run -d --name "$RUN-control" --network-alias control -e CONTROL_TOKEN="$TOKEN" -v "$RUN-work:/work" \
  "$TOOLS_IMAGE" python3 /opt/it/stub_control.py >/dev/null
tools sh -c 'for i in $(seq 1 30); do curl -sf http://icecast:8000/status-json.xsl >/dev/null && exit 0; sleep 1; done; exit 1'
report $? "icecast startet"

encoder test push-mp3
encoder shout shoutcast-latin1
sleep 8

# Ohne Quelle läuft die Ersatzdatei.
check audible http://icecast:8000/test/aac-high 4

run -d --name "$RUN-source-test" -v "$RUN-work:/work" "$TOOLS_IMAGE" ffmpeg -nostdin -loglevel warning -re -stream_loop -1 \
  -i /work/source-112k.mp3 -c copy -content_type audio/mpeg -legacy_icecast 1 -ice_name Testquelle \
  -f mp3 "icecast://source:$SOURCE_PASSWORD@encoder-test:8100/live" >/dev/null
run -d --name "$RUN-source-shout" -v "$RUN-work:/work" "$TOOLS_IMAGE" python3 /opt/it/shout_source.py \
  encoder-shout 8111 "$SOURCE_PASSWORD" /work/source-112k.mp3 --bitrate 112 --seconds 900 \
  --glitch-file /work/glitch.mp3 --glitch-trigger /work/glitch-shout >/dev/null
sleep 6

check event test source_connected
check event shout source_connected
tools curl -sf -o /dev/null "http://source:$SOURCE_PASSWORD@encoder-test:8100/admin/metadata?mode=updinfo&mount=/live&song=Pr%C3%BCfband%20-%20Erster%20Titel&isrc=DEA122600001"
report $? "titel per icecast gesetzt"
tools curl -sf -o /dev/null "http://encoder-shout:8110/admin.cgi?pass=$SOURCE_PASSWORD&mode=updinfo&song=M%F6tley%20Cr%FCe%20-%20Dr.%20Feelgood"
report $? "titel per shoutcast gesetzt (Latin-1)"
check event test metadata "Prüfband"
# Die Sendemeldung für GEMA und GVL braucht die Zusatzfelder, die ein Sendeprogramm mit dem Titel schickt.
check event test metadata "DEA122600001"
check event shout metadata "Mötley Crüe"

# Mit dem ersten Ton meldet der Encoder, dass keine Stille herrscht; nach dem Verbinden gibt es keinen falschen Alarm.
for name in test shout; do
  wait_for 30 reported_more_than "$name" silence_ended 0
  report $? "erster ton von $name ist gemeldet"
  count="$(event_count "$name" silence_started)"
  [ "$count" -eq 0 ]
  report $? "keine falsche stille bei $name" "$count Mal gemeldet"
done

checks <<'LIST'
mount http://icecast:8000/test/aac-low aac HE-AACv2 48
mount http://icecast:8000/test/aac-high aac LC 128
mount http://icecast:8000/test/mp3 mp3 - 112
passthrough http://icecast:8000/test/mp3 /work/source-112k.mp3
mount http://icecast:8000/shout/aac-high aac LC 128
passthrough http://icecast:8000/shout/mp3 /work/source-112k.mp3
mount http://icecast:8000/relay/aac-high aac LC 128
LIST
for name in test shout; do
  count="$(dropouts "$name")"
  [ "$count" -eq 0 ]
  report $? "sendung $name ohne aussetzer" "$count Mal auf die Ersatzquelle gefallen"
done

# Weitere Encoder: „pull“ holt seine Quelle bei test ab, „late“ hat kein Ersatzprogramm, „reserve“ hat eine Reservequelle
# mit eigenem Zugang, „spare“ holt seine Reservequelle bei test ab. Danach laufen die Abschnitte nebeneinander, jeder an
# seinem eigenen Encoder.
encoder pull pull
encoder late late
encoder reserve reserve-push
encoder spare reserve-pull
# „adaptive“ schreibt HLS, „blocked“ ist derselbe Sender mit einem Ordner, den der Encoder nicht beschreiben darf.
encoder adaptive hls
encoder blocked blocked -e ENCODER_HLS_DIR=/hls-locked --tmpfs /hls-locked:mode=0555

# Klang: Werte über den Steuer-Socket, Pegel, Vorhören mit Token. Die Sendung läuft dabei ohne Aussetzer weiter,
# auch wenn ein Hörer des Vorhörens hängt oder Werte außerhalb der Grenzen kommen.
sound_part() {
  local sound_since count
  sound_since="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  check sound_meters /sock/test.sock aus
  check sound_apply /sock/test.sock an
  sleep 2
  check sound_meters /sock/test.sock an
  check audible http://icecast:8000/test/aac-high 4
  check sound_apply /sock/test.sock grenzen
  check sound_meters /sock/test.sock an
  check preview /sock/test.sock http://encoder-test:28100/preview "$TOKEN"
  # Das Vorhören läuft noch: Eingang und Sendung dürfen dabei weder verstummen noch falsch gemessen werden. add mit
  # Gewichten rechnet in Liquidsoap 2.4.7 auf dem Puffer seiner Quellen; ohne eigene Kopie verstummte so die Sendung.
  check sound_meters /sock/test.sock an
  check audible http://icecast:8000/test/aac-high 4
  check mount http://icecast:8000/test/aac-high aac LC 128
  check sound_apply /sock/test.sock aus
  sleep 2
  check sound_meters /sock/test.sock aus
  check passthrough http://icecast:8000/test/mp3 /work/source-112k.mp3
  count="$(dropouts test "$sound_since")"
  [ "$count" -eq 0 ]
  report $? "sendung test beim umstellen des klangs ohne aussetzer" "$count Mal auf die Ersatzquelle gefallen"
  # Kette, Vorhören und Messung dürfen den Takt des Senders nicht überlasten. Rechnet die Kette zu teuer, meldet
  # Liquidsoap „Latency is too high“; die Sendung läuft dann langsamer als Echtzeit, und die Mounts hungern aus.
  # Weitergaben haben hinter ihrem Puffer einen eigenen Takt; der zur absichtlich fehlenden Weitergabe hinkt immer.
  count="$(docker logs --since "$sound_since" "$RUN-test" 2>&1 | grep 'Latency is too high' | grep -vc '\[clock\.[a-z0-9_]*_relay_[0-9]*:')"
  [ "$count" -eq 0 ]
  report $? "takt test mit klang und vorhören ohne verzug" "$count Mal hinter dem Takt"
}

pull_part() {
  wait_for 60 switched_again pull 0
  report $? "durchleitung pull steht auf der quelle"
  # Auch die abgeholte Quelle meldet das Verbinden; daran hängen Zustand und Warnungen des Senders (Issue 144).
  check event pull source_connected
  sleep 4
  check mount http://icecast:8000/pull/aac-low aac HE-AACv2 48
  check passthrough http://icecast:8000/pull/mp3 /work/source-112k.mp3
}

# Die Steuerung erfährt von der Störung, bevor der Prozess endet (Issue 3).
stream_error_reported() {
  tools python3 -c 'import json, sys
events = [json.loads(line).get("event") or {} for line in open("/work/events.jsonl", encoding="utf-8") if line.strip()]
hits = [e for e in events if e.get("type") == "stream_error" and e.get("station") == sys.argv[1]]
data = (hits[-1].get("data") or {}) if hits else {}
data = data if isinstance(data, dict) else dict(data)
sys.exit(0 if hits and data.get("kind") and data.get("message") else 1)' "$1"
}
# Kaputte Daten der Quelle: Der Encoder meldet den Fehler und startet neu, die Quelle verbindet sich wieder, und die
# Sendung läuft danach ohne Aussetzer weiter. Die Störung erreicht den Decoder erst nach dem Puffer der Quelle.
broken_part() {
  local switches_before recovered count
  switches_before="$(source_switches shout)"
  tools touch /work/glitch-shout
  wait_for 45 logs_contain shout "Fehler im Datenstrom der Quelle"
  report $? "kaputtes paket der quelle erkannt"
  wait_for 30 restarted_at_least shout 1
  report $? "encoder shout startet nach dem fehler neu"
  wait_for 10 stream_error_reported shout
  report $? "störung im datenstrom kommt als meldung stream_error bei der steuerung an"
  # Auf eine neue Umschaltung warten: Die Startzeit des Containers ist direkt nach dem Neustart noch die alte, und eine
  # Suche ab dieser Zeit findet dann die Meldung des vorigen Laufs.
  wait_for 60 switched_again shout "$switches_before"
  report $? "sendung shout läuft nach dem neustart wieder"
  recovered="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  wait_for 30 mount_listed /shout/mp3
  report $? "mount /shout/mp3 nach dem neustart wieder bei icecast"
  check passthrough http://icecast:8000/shout/mp3 /work/source-112k.mp3
  sleep 10
  count="$(dropouts shout "$recovered")"
  [ "$count" -eq 0 ]
  report $? "sendung shout nach dem neustart ohne aussetzer" "$count Mal auf die Ersatzquelle gefallen"
}

# Ein Sender ohne Ersatzprogramm: Der Encoder schweigt dazu, übernimmt eine viel später hochgeladene Datei ohne Neustart
# und geht nach dem Entfernen auf Stille zurück (Issue 238). Der Abgleich läuft hier jede Sekunde, damit mehr als zehn
# Versuche vor dem Hochladen liegen; nach so vielen gab die alte Fassung auf.
late_part() {
  wait_for 30 mount_listed /late/aac-high
  report $? "sender ohne ersatzprogramm läuft"
  sleep 12
  [ "$(docker logs "$RUN-late" 2>&1 | grep -ciE 'ersatz.*(reload|read playlist)|ill-formed URI')" -eq 0 ]
  report $? "ohne ersatzprogramm bleibt das protokoll still"
  tools sh -c 'mkdir -p /fallback/late && cp /fallback/test/fallback.wav /fallback/late/.new && mv /fallback/late/.new /fallback/late/fallback.wav && chmod -R a+rX /fallback/late'
  wait_for 15 logs_contain late "Neues Ersatzprogramm übernommen"
  report $? "spät hochgeladenes ersatzprogramm ist übernommen"
  check audible http://icecast:8000/late/aac-high 4
  tools rm /fallback/late/fallback.wav
  wait_for 15 logs_contain late "Das Ersatzprogramm ist entfernt"
  report $? "entferntes ersatzprogramm ist bemerkt"
}

# Reservequelle (Issue 176): Fällt die Zuspielung aus, läuft die Reserve auf allen Streams, und nach dem Verbinden wieder
# die Zuspielung. Eine Reserve, die nur Stille sendet, übernimmt nicht. Kaputte Daten der Reserve stören die Sendung nicht.
main_source() {
  run -d --name "$RUN-source-reserve-$1" -v "$RUN-work:/work" "$TOOLS_IMAGE" ffmpeg -nostdin -loglevel warning -re -stream_loop -1 \
    -i /work/source-112k.mp3 -c copy -content_type audio/mpeg -legacy_icecast 1 -ice_name Testquelle \
    -f mp3 "icecast://source:$SOURCE_PASSWORD@encoder-reserve:8130/live" >/dev/null
}
reserve_part() {
  local since count
  wait_for 30 on_air_is reserve fallback
  report $? "ohne quellen meldet der encoder das ersatzprogramm" "$(on_air_order reserve)"
  main_source 1
  run -d --name "$RUN-source-reserve" -v "$RUN-work:/work" "$TOOLS_IMAGE" python3 /opt/it/shout_source.py \
    encoder-reserve 8130 "$RESERVE_PASSWORD" /work/reserve.mp3 --mount /reserve --bitrate 112 --seconds 900 \
    --glitch-file /work/glitch.mp3 --glitch-trigger /work/glitch-reserve >/dev/null
  # Die Reserve ist geprüft und bereit, während die Zuspielung läuft.
  wait_for 40 reported_more_than reserve reserve_silence_ended 0
  report $? "reservequelle ist verbunden und liefert ton"
  wait_for 30 on_air_is reserve "fallback main"
  report $? "mit beiden quellen läuft die zuspielung" "$(on_air_order reserve)"
  ! tools python3 /opt/it/shout_source.py encoder-reserve 8130 "$SOURCE_PASSWORD" /work/reserve.mp3 --mount /reserve --seconds 2 >/dev/null 2>&1
  report $? "das passwort der zuspielung öffnet den zugang der reserve nicht"
  check event reserve source_rejected '["access", "reserve"]'
  tools curl -sf -o /dev/null "http://source:$RESERVE_PASSWORD@encoder-reserve:8130/admin/metadata?mode=updinfo&mount=/reserve&song=Reserve%20-%20Zweiter%20Titel"
  report $? "titel der reserve gesetzt"

  since="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  tools touch /work/glitch-reserve
  sleep 8
  count="$(dropouts reserve "$since")"
  [ "$count" -eq 0 ] && [ "$(restarts reserve)" -eq 0 ]
  report $? "kaputte daten der reserve stören die sendung nicht" "$count Aussetzer, $(restarts reserve) Neustart(s)"
  check passthrough http://icecast:8000/reserve/mp3 /work/source-112k.mp3
  [ "$(event_count reserve metadata "Zweiter Titel")" -eq 0 ]
  report $? "der titel der reserve bleibt aus, solange die zuspielung läuft"

  docker rm -f "$RUN-source-reserve-1" >/dev/null
  wait_for 30 on_air_is reserve "fallback main reserve"
  report $? "nach dem ausfall läuft die reservequelle" "$(on_air_order reserve)"
  check event reserve on_air "Zweiter Titel"
  checks <<'LIST'
tone http://icecast:8000/reserve/aac-high 770
tone http://icecast:8000/reserve/mp3 770
mount http://icecast:8000/reserve/mp3 mp3 - 112
LIST

  main_source 2
  wait_for 40 on_air_is reserve "fallback main reserve main"
  report $? "nach dem verbinden läuft wieder die zuspielung" "$(on_air_order reserve)"
  sleep 3
  check passthrough http://icecast:8000/reserve/mp3 /work/source-112k.mp3

  docker rm -f "$RUN-source-reserve" >/dev/null
  wait_for 20 reported_more_than reserve reserve_disconnected 0
  report $? "getrennte reservequelle ist gemeldet"
  run -d --name "$RUN-source-reserve-silent" -v "$RUN-work:/work" "$TOOLS_IMAGE" python3 /opt/it/shout_source.py \
    encoder-reserve 8130 "$RESERVE_PASSWORD" /work/silence.mp3 --mount /reserve --bitrate 112 --seconds 900 >/dev/null
  wait_for 40 reported_more_than reserve reserve_silence_started 0
  report $? "stille der reservequelle ist gemeldet"
  docker rm -f "$RUN-source-reserve-2" >/dev/null
  wait_for 30 on_air_is reserve "fallback main reserve main fallback"
  report $? "eine stumme reserve übernimmt nicht, es läuft das ersatzprogramm" "$(on_air_order reserve)"
  checks <<'LIST'
tone http://icecast:8000/reserve/aac-high 1000
tone http://icecast:8000/reserve/mp3 1000
LIST
}

# Die Reservequelle kommt von einer Adresse, und die Zuspielung hat sich noch nie verbunden.
spare_part() {
  wait_for 60 reported_more_than spare reserve_connected 0
  report $? "abgeholte reservequelle ist verbunden"
  wait_for 40 on_air_ends spare reserve
  report $? "abgeholte reservequelle ist auf sendung" "$(on_air_order spare)"
  checks <<'LIST'
audible http://icecast:8000/spare/aac-high 4
mount http://icecast:8000/spare/mp3 mp3 - 112
LIST
}

# HLS: Der Sender „adaptive“ schreibt Listen und Segmente in drei Qualitäten. Ein neuer Titel steht im nächsten Segment,
# ein Neustart markiert die Sprungstelle in jeder Qualität und zählt weiter. Ohne Schreibrecht im Ordner läuft der
# Sender ohne HLS: Liquidsoap startet sonst das ganze Skript nicht.
hls_last() { tools sh -c "grep -v '^#' /hls/adaptive/$1.m3u8 2>/dev/null | tail -n 1 | cut -d. -f1"; }
hls_part() {
  local last
  # Die Quelle verbindet sich einmal: Der Encoder muss die Zuspielung schon annehmen.
  wait_for 40 logs_contain adaptive "Adding mountpoint '/live' on port 8150"
  report $? "encoder adaptive nimmt die zuspielung an"
  run -d --name "$RUN-source-adaptive" -v "$RUN-work:/work" "$TOOLS_IMAGE" ffmpeg -nostdin -loglevel warning -re -stream_loop -1 \
    -i /work/source-112k.mp3 -c copy -content_type audio/mpeg -legacy_icecast 1 -ice_name Testquelle \
    -f mp3 "icecast://source:$SOURCE_PASSWORD@encoder-adaptive:8150/live" >/dev/null
  wait_for 60 switched_again adaptive 0
  report $? "durchleitung adaptive steht auf der quelle"
  # Sechs Segmente zu vier Sekunden, damit die Liste nur noch Ton der Quelle nennt.
  sleep 26
  checks <<HLS
hls_variant /hls/adaptive he-aac-48 HE-AAC 48 4 6
hls_variant /hls/adaptive aac-96 LC 96 4 6
hls_variant /hls/adaptive aac-192 LC 192 4 6
HLS
  tools curl -sf -o /dev/null "http://source:$SOURCE_PASSWORD@encoder-adaptive:8150/admin/metadata?mode=updinfo&mount=/live&song=Leiter%20-%20Stufe%20f%C3%BCr%20Stufe"
  report $? "titel für hls gesetzt"
  check hls_title /hls/adaptive aac-96 "Stufe für Stufe" http://icecast:8000/status-json.xsl /adaptive/aac-high 8
  last="$(hls_last aac-96)"
  [[ "$last" =~ ^[0-9]+$ ]]
  report $? "die liste nennt ein letztes segment" "$last"
  docker restart "$RUN-adaptive" >/dev/null
  check hls_resumed /hls/adaptive "${last:-0}" he-aac-48 aac-96 aac-192
  check audible http://icecast:8000/adaptive/aac-high 3
  wait_for 30 logs_contain blocked "HLS ist aus: Der Ordner /hls-locked/blocked lässt sich nicht beschreiben"
  report $? "ohne schreibrecht meldet der encoder, dass hls aus ist"
  check audible http://icecast:8000/blocked/aac-high 3
}

parts sound pull broken late reserve spare hls
# Gegenprobe: Nur der Sender mit HLS hat einen Ordner im Volume, obwohl alle Encoder es sehen.
out="$(tools sh -c 'ls /hls | tr "\n" " "')"
[ "$out" = "adaptive " ]
report $? "nur der sender mit hls legt einen ordner an" "$out"

# Quelle fällt aus, während die Steuerung neu startet: Ersatzdatei auf allen Streams, auch auf dem durchgereichten. Die
# Meldung wartet im Encoder und kommt mit ihrem ursprünglichen Zeitpunkt an, sobald die Steuerung antwortet (Issue 182).
docker stop "$RUN-control" >/dev/null
docker rm -f "$RUN-source-test" >/dev/null
wait_for 20 logs_contain test "Verbinden, Trennen und Stille warten"
report $? "ohne steuerung wartet die meldung im encoder"
count="$(event_count test source_disconnected)"
[ "$count" -eq 0 ]
report $? "die meldung ist noch nicht angekommen" "$count Mal angekommen"
# Mit Bruchteilen: Trennung und Neustart liegen oft in derselben Sekunde.
control_back="$(date +%s.%N)"
docker start "$RUN-control" >/dev/null
wait_for 30 reported_more_than test source_disconnected 0
report $? "getrennte quelle ist nachgemeldet"
reported_before() {
  tools python3 -c 'import json, sys
events = [json.loads(line).get("event") or {} for line in open("/work/events.jsonl", encoding="utf-8") if line.strip()]
hits = [e for e in events if e.get("type") == sys.argv[2] and e.get("station") == sys.argv[1]]
sys.exit(0 if len(hits) == 1 and hits[0]["at"] < float(sys.argv[3]) else 1)' "$1" "$2" "$3"
}
reported_before test source_disconnected "$control_back"
report $? "die nachgemeldete trennung kommt einmal und trägt ihren eigenen zeitpunkt"
checks <<'LIST'
audible http://icecast:8000/test/aac-high 5
audible http://icecast:8000/test/mp3 5
mount http://icecast:8000/test/mp3 mp3 - 112
LIST

# Eine verbundene Quelle sendet nur Stille: Der Encoder meldet es, und die Hörer hören das Ersatzprogramm. Kommt in
# derselben Verbindung Ton, meldet er das Ende und schaltet zurück.
sound_reports="$(event_count test silence_ended)"
switches_before="$(source_switches test)"
run -d --name "$RUN-source-silent" -v "$RUN-work:/work" "$TOOLS_IMAGE" ffmpeg -nostdin -loglevel warning -re -stream_loop -1 \
  -i /work/silent-start.mp3 -c copy -content_type audio/mpeg -legacy_icecast 1 -ice_name Testquelle \
  -f mp3 "icecast://source:$SOURCE_PASSWORD@encoder-test:8100/live" >/dev/null
wait_for 40 reported_more_than test silence_started 0
report $? "stille der verbundenen quelle ist gemeldet"
check event test silence_started '["seconds", "5"]'
[ "$(source_switches test)" -eq "$switches_before" ]
report $? "während der stille bleibt der ersatz auf sendung"
check audible http://icecast:8000/test/aac-high 3
wait_for 45 reported_more_than test silence_ended "$sound_reports"
report $? "ende der stille ist gemeldet"
wait_for 10 switched_again test "$switches_before"
report $? "mit dem ersten ton steht die sendung wieder auf der quelle"

# Neu starten durfte nur der Encoder mit der gestörten Quelle, und nur einmal.
for name in "${ENCODERS[@]}"; do
  expected=0; [ "$name" = shout ] && expected=1
  [ "$(docker inspect -f '{{.State.Running}}' "$RUN-$name" 2>/dev/null)" = true ] && [ "$(restarts "$name")" -eq "$expected" ]
  report $? "encoder $name läuft, Neustarts: $expected" "$(restarts "$name") Neustart(s)"
done

# Die abgeholte Quelle fällt aus: Der Encoder test endet, sein Mount verschwindet bei Icecast, und der Sender pull
# meldet das Trennen (Issue 144). Der Schritt steht am Ende, weil er den Encoder test beendet.
docker stop "$RUN-test" >/dev/null
check event pull source_disconnected

if [ "$FAILURES" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; fi
