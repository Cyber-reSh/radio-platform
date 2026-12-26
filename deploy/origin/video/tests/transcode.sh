#!/usr/bin/env bash
# Prüflauf der Videokodierung mit echtem Bild: Die Annahme läuft mit der Konfiguration aus diesem Ordner (mediamtx.yml,
# ingest.sh) wie in compose.video.yaml, control ist nachgestellt (stub_control.py) und liefert die Kodierpläne aus
# plans/. Dass control genau diese Pläne erzeugt, prüft control/tests/Video/TranscodeTest.php.
#   1. Testbild 1280x720 per RTMP: jede Qualität hat ihre Bildhöhe und ihre Bitrate, die Segmente sind gleich lang.
#   2. Die Quelle bricht ab und kommt wieder: Die Liste läuft mit #EXT-X-DISCONTINUITY und fortlaufenden Nummern weiter.
#   3. Leiter mit einer Qualität: Liste und Segmente der weggefallenen Qualität verschwinden.
#   4. Ein falscher Schlüssel wird abgelehnt; bleibt das Bild weg, gibt der Kanal seinen Speicher frei.
# Braucht Docker. Umgebung: VIDEO_INGEST_IMAGE (Vorgabe wie compose.video.yaml), TOOLS_IMAGE (ffmpeg und Python),
# KEEP=1 (nicht aufräumen), VIDEO_TEST_WAIT_SECONDS (längste Wartezeit auf die Segmente einer Messung, Vorgabe 90,
# 40 bis 600), VIDEO_TEST_TOLERANCE_PERCENT (erlaubte Abweichung der Bitrate, Vorgabe 10, 1 bis 50),
# VIDEO_TEST_BREAK_SECONDS (Länge der Unterbrechung, Vorgabe 10, 3 bis 60).
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
VIDEO_DIR="$(cd "$HERE/.." && pwd)"
INGEST_IMAGE="${VIDEO_INGEST_IMAGE:-$(sed -n 's/^    image: \${VIDEO_INGEST_IMAGE:-\(.*\)}$/\1/p' "$VIDEO_DIR/../compose.video.yaml")}"
TOOLS_IMAGE="${TOOLS_IMAGE:-radio-platform-encoder-tools:test}"
WAIT="${VIDEO_TEST_WAIT_SECONDS:-90}"
TOLERANCE="${VIDEO_TEST_TOLERANCE_PERCENT:-10}"
BREAK="${VIDEO_TEST_BREAK_SECONDS:-10}"
PROJECT="radio-video-test-$$-$RANDOM"
TOKEN=video-test-token-0123456789
KEY=pruefschluessel0123456789abcdefghijklmno
# Länger als die Unterbrechung, damit die Liste sie übersteht, und kurz genug für den letzten Schritt.
KEEP_SECONDS=$((BREAK + 10))
FAILURES=0

report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }
die() { echo "FEHLER $1"; exit 1; }
for value in "$WAIT:VIDEO_TEST_WAIT_SECONDS:40:600" "$TOLERANCE:VIDEO_TEST_TOLERANCE_PERCENT:1:50" "$BREAK:VIDEO_TEST_BREAK_SECONDS:3:60"; do
  IFS=: read -r number name min max <<< "$value"
  [[ "$number" =~ ^[0-9]+$ ]] && [ "$number" -ge "$min" ] && [ "$number" -le "$max" ] \
    || die "$name muss eine ganze Zahl von $min bis $max sein, ist aber „$number“."
done
[ -n "$INGEST_IMAGE" ] || die "Das Abbild der Annahme steht weder in VIDEO_INGEST_IMAGE noch in compose.video.yaml."
command -v docker > /dev/null 2>&1 || die "docker fehlt. Der Prüflauf startet Annahme, nachgestelltes control und Testbild als Container."

cleanup() {
  if [ "$FAILURES" -gt 0 ]; then
    echo "--- Annahme, Protokoll (Ende)"; docker logs --tail 40 "$PROJECT-ingest" 2>&1 | sed 's/^/    /'
    echo "--- Testbild, letzte Ausgabe"; docker logs --tail 10 "$PROJECT-sender" 2>&1 | sed 's/^/    /'
    echo "--- Anfragen an control (Ende)"; docker exec "$PROJECT-control" tail -n 20 /work/requests.jsonl 2>&1 | sed 's/^/    /'
  fi
  [ "${KEEP:-0}" = 1 ] && { echo "Behalten: Container $PROJECT-*, Netz und Volume $PROJECT"; return; }
  docker rm -f "$PROJECT-sender" "$PROJECT-ingest" "$PROJECT-control" > /dev/null 2>&1
  docker volume rm "$PROJECT" > /dev/null 2>&1
  docker network rm "$PROJECT" > /dev/null 2>&1
}
trap cleanup EXIT

# Befehl im Container der Annahme: dort liegen ffprobe und das Volume mit den Segmenten.
in_ingest() { docker exec "$PROJECT-ingest" sh -c "$1"; }
requests() { docker exec "$PROJECT-control" cat /work/requests.jsonl 2> /dev/null; }
use_plan() { docker exec "$PROJECT-control" cp "/stub/plans/$1.txt" /work/plan.txt; }

# Schickt das Testbild mit dem Schlüssel $1, bis stop_sender es beendet; läuft im Hintergrund als Container.
send() {
  docker rm -f "$PROJECT-sender" > /dev/null 2>&1
  docker run -d --name "$PROJECT-sender" --network "$PROJECT" -v "$PROJECT:/video:ro" --entrypoint ffmpeg "$TOOLS_IMAGE" \
    -hide_banner -loglevel error -re -stream_loop -1 -i /video/.source.flv -c copy -f flv "rtmp://ingest:1935/live/demo?token=$1" > /dev/null
}
stop_sender() { docker stop -t 3 "$PROJECT-sender" > /dev/null 2>&1; }
# Das Testbild muss kurz nach dem Start noch laufen; sonst nennt die Prüfung den Grund aus der Ausgabe von ffmpeg.
sending() {
  sleep 3
  [ "$(docker inspect "$PROJECT-sender" --format '{{.State.Running}}' 2> /dev/null)" = true ]
  report $? "$1: das testbild wird angenommen" "$(docker logs --tail 3 "$PROJECT-sender" 2>&1 | tr '\n' ' ')"
}
count_events() { requests | grep -c "\"type\": \"$1\"" || true; }
# Wartet, bis control die Meldung $1 zum $2. Mal bekommen hat.
wait_event() {
  for _ in $(seq 30); do [ "$(count_events "$1")" -ge "$2" ] && return 0; sleep 1; done
  return 1
}

# Nummer des letzten Segments in der Liste der Qualität $1; -1 ohne Liste.
last_number() { in_ingest "grep -v '^#' /video/demo/$1/index.m3u8 2>/dev/null | tail -n 1 | sed 's/\.ts\$//'" | grep -E '^[0-9]+$' || echo -1; }
# Segmente der Qualität $1 mit einer Nummer über MARK (dem Stand vor der laufenden Verbindung), ohne das erste: Dort
# regelt sich die Kodierung noch ein. Was in der Liste steht, ist fertig geschrieben.
MARK=-1
RECENT='/^[^#]/{n=$0; sub(/\.ts$/, "", n); if (n+0 > after) f[c++]=$0} END{for(i=1;i<c;i++) print f[i]}'
recent_segments() { in_ingest "awk -v after=$MARK '$RECENT' /video/demo/$1/index.m3u8 2>/dev/null | wc -l" || echo 0; }
# Wartet, bis davon mindestens $2 da sind.
wait_segments() {
  local deadline=$((SECONDS + WAIT)) count=0
  while [ "$SECONDS" -lt "$deadline" ]; do
    count="$(recent_segments "$1")"
    [ "${count:-0}" -ge "$2" ] && return 0
    sleep 1
  done
  echo "nur ${count:-0} von $2 Segmenten nach $WAIT s"
  return 1
}

# Bildhöhe, Bitrate des Bildes in kbit/s und gemessene Sekunden über diese Segmente der Qualität $1.
measure() {
  in_ingest "cd /video/demo/$1 && bytes=0 && seconds=0 && height='' \
    && for f in \$(awk -v after=$MARK '$RECENT' index.m3u8); do \
         b=\$(ffprobe -v error -select_streams v:0 -show_entries packet=size -of csv=p=0 \$f | awk '{s+=\$1} END{print s+0}'); \
         d=\$(ffprobe -v error -select_streams v:0 -show_entries packet=duration_time -of csv=p=0 \$f | awk '{s+=\$1} END{printf \"%.3f\", s}'); \
         height=\$(ffprobe -v error -select_streams v:0 -show_entries stream=height -of csv=p=0 \$f | head -n 1); \
         bytes=\$((bytes + b)); seconds=\$(awk -v a=\$seconds -v b=\$d 'BEGIN{printf \"%.3f\", a+b}'); \
       done \
    && awk -v h=\$height -v b=\$bytes -v s=\$seconds 'BEGIN{printf \"%s %d %.0f\n\", h, (s > 0 ? b*8/s/1000 : 0), s}'"
}

# Prüft Qualität $1 gegen Bildhöhe $2 und Bitrate $3 kbit/s.
check_variant() {
  local out height kbps seconds low high
  out="$(measure "$1" 2>&1)"
  read -r height kbps seconds <<< "$out"
  low=$(( $3 * (100 - TOLERANCE) / 100 )); high=$(( $3 * (100 + TOLERANCE) / 100 ))
  [ "$height" = "$2" ] && [[ "${kbps:-}" =~ ^[0-9]+$ ]] && [ "$kbps" -ge "$low" ] && [ "$kbps" -le "$high" ] && [[ "${seconds:-}" =~ ^[0-9]+$ ]] && [ "$seconds" -ge 12 ]
  report $? "$4: qualität $1 hat $2 zeilen und $3 kbit/s (±$TOLERANCE %, gemessen ${kbps:-?} kbit/s über ${seconds:-0} s)" "$out"
}

docker network create "$PROJECT" > /dev/null || die "Das Netz für den Prüflauf ließ sich nicht anlegen."
docker volume create "$PROJECT" > /dev/null || die "Das Volume für den Prüflauf ließ sich nicht anlegen."
docker run -d --name "$PROJECT-control" --network "$PROJECT" --network-alias control --tmpfs /work \
  -v "$HERE:/stub:ro" -e INTERNAL_TOKEN_VIDEO="$TOKEN" -e STREAM_KEY="$KEY" -e WORK_DIR=/work \
  --entrypoint python3 "$TOOLS_IMAGE" /stub/stub_control.py > /dev/null || die "Das nachgestellte control ließ sich nicht starten (Abbild $TOOLS_IMAGE)."
# Das Volume gehört wie im Betrieb allen (mode=1777), und das Testbild entsteht einmal vorab: So kostet das Senden
# kaum Rechenzeit, und die Messung gilt der Kodierung.
docker run --rm -v "$PROJECT:/video" --entrypoint sh "$TOOLS_IMAGE" -c "chmod 1777 /video && ffmpeg -hide_banner -loglevel error \
  -f lavfi -i testsrc2=size=1280x720:rate=25 -f lavfi -i sine=frequency=440:sample_rate=48000 -t 20 \
  -c:v libx264 -preset ultrafast -g 50 -b:v 5000k -pix_fmt yuv420p -c:a aac -b:a 128k -f flv /video/.source.flv" \
  || die "Das Testbild ließ sich nicht erzeugen (ffmpeg im Abbild $TOOLS_IMAGE)."
# Start wie in compose.video.yaml: ohne Root-Rechte, schreibgeschützt, ohne Fähigkeiten.
docker run -d --name "$PROJECT-ingest" --network "$PROJECT" --network-alias ingest --init --user 65534:65534 --read-only --cap-drop ALL \
  --security-opt no-new-privileges:true -v "$VIDEO_DIR/mediamtx.yml:/mediamtx.yml:ro" -v "$VIDEO_DIR/ingest.sh:/opt/video/ingest.sh:ro" \
  -v "$PROJECT:/video" -e MTX_AUTHHTTPADDRESS="http://video:$TOKEN@control:8080/api/internal/video/auth" -e CONTROL_URL=http://control:8080 \
  -e INTERNAL_TOKEN_VIDEO="$TOKEN" -e VIDEO_ROOT=/video -e VIDEO_OFFLINE_KEEP_SECONDS="$KEEP_SECONDS" \
  --entrypoint sh "$INGEST_IMAGE" /opt/video/ingest.sh start > /dev/null || die "Die Annahme ließ sich nicht starten (Abbild $INGEST_IMAGE)."
for _ in $(seq 30); do in_ingest 'nc -z 127.0.0.1 1935' 2> /dev/null && break; sleep 1; done
in_ingest 'nc -z 127.0.0.1 1935' 2> /dev/null
report $? "die annahme hört auf rtmp" "$(docker logs --tail 5 "$PROJECT-ingest" 2>&1 | tail -n 1)"
out="$(requests | grep -c '"type": "ingest_started"')"
[ "$out" = 1 ]
report $? "die annahme meldet control ihren start" "$out"

echo "== 1. Testbild 1280x720, Leiter der Plattform"
use_plan default-720
send "$KEY"
sending "erste verbindung"
wait_segments 720p 4; report $? "vier segmente nach dem ersten stehen in der liste" "$(in_ingest 'ls /video/demo 2>&1' | tr '\n' ' ')"
out="$(requests | grep '"kind": "transcode"' | tail -n 1)"
[[ "$out" == *'"station": "demo"'* ]] && [[ "$out" == *'"query": "height=720&audio=1"'* ]]
report $? "die annahme fragt den plan mit bildhöhe und ton der zuspielung ab" "$out"
out="$(requests | grep '"type": "video_connected"' | tail -n 1)"
[[ "$out" == *'"protocol": "rtmp"'* ]] && [[ "$out" == *'"height": "720"'* ]] && [[ "$out" == *'"station": "demo"'* ]]
report $? "control erfährt, dass der sender über rtmp sendet" "$out"
out="$(in_ingest 'cat /video/demo/master.m3u8' 2>&1 | grep -oE 'RESOLUTION=[0-9x]+|^[0-9a-z]+/index\.m3u8' | tr '\n' ' ')"
[ "$out" = "RESOLUTION=1280x720 720p/index.m3u8 RESOLUTION=854x480 480p/index.m3u8 " ]
report $? "die hauptliste nennt beide qualitäten mit ihrer auflösung" "$out"
check_variant 720p 720 3000 "leiter der plattform"
check_variant 480p 480 1200 "leiter der plattform"
out="$(in_ingest "grep '^#EXTINF' /video/demo/720p/index.m3u8 | sort -u | tr '\n' ' '; grep -c '^#EXTINF' /video/demo/720p/index.m3u8")"
[[ "$out" =~ ^#EXTINF:4\.0+,\ [0-9]+$ ]]
report $? "jedes segment ist 4 sekunden lang" "$out"
# Beide Listen entstehen nacheinander; verglichen wird, was in beiden steht.
out="$(in_ingest "for v in 720p 480p; do awk '/^#EXTINF/{d=\$0} /^[^#]/{sub(/.*\\//, \"\"); print \$0, d}' /video/demo/\$v/index.m3u8; done" 2>&1 | sort | uniq -c | awk '$1 == 2 {same++} $1 != 2 {other++} END{printf "%d gleich, %d einzeln", same, other}')"
[[ "$out" =~ ^([4-9]|[1-9][0-9])\ gleich,\ [0-2]\ einzeln$ ]]
report $? "beide qualitäten schneiden an denselben stellen" "$out"
out="$(in_ingest "grep -c 'EXT-X-ENDLIST' /video/demo/720p/index.m3u8; ls /video/demo/720p | grep -vc -e '^[0-9]*\.ts\(\.tmp\)\?$' -e '^index\.m3u8\(\.tmp\)\?$'" | tr '\n' ' ')"
[ "$out" = "0 0 " ]
report $? "die liste bleibt offen, und im ordner liegen nur segmente" "$out"

echo "== 2. Die Quelle bricht ab und kommt nach $BREAK s wieder"
stop_sender
wait_event video_disconnected 1; report $? "control erfährt, dass das bild weg ist" "$(count_events video_disconnected)"
MARK="$(last_number 720p)"
sleep "$BREAK"
out="$(last_number 720p)"
[ "$MARK" -ge 4 ] && [ "$out" = "$MARK" ]
report $? "während der unterbrechung bleibt die liste stehen" "$MARK / $out"
send "$KEY"
sending "zweite verbindung"
wait_segments 720p 1; report $? "nach der unterbrechung kommen wieder segmente" "$(recent_segments 720p)"
# Die Marke steht genau vor dem ersten Segment der neuen Verbindung.
out="$(in_ingest "grep -B2 -x '$((MARK + 1)).ts' /video/demo/720p/index.m3u8 | head -n 1; grep -A2 -x '$MARK.ts' /video/demo/720p/index.m3u8 | sed -n 2p" | tr '\n' ' ')"
after="$(last_number 720p)"
[ "$out" = "#EXT-X-DISCONTINUITY #EXT-X-DISCONTINUITY " ] && [ "$after" -gt "$MARK" ]
report $? "die liste läuft mit #EXT-X-DISCONTINUITY und fortlaufenden nummern weiter (vorher $MARK, jetzt $after)" "$out"
stop_sender
wait_event video_disconnected 2
MARK="$(last_number 720p)"
out="$(requests | grep -oE '"type": "video_(dis)?connected"' | tr '\n' ' ')"
[ "$out" = '"type": "video_connected" "type": "video_disconnected" "type": "video_connected" "type": "video_disconnected" ' ]
report $? "jede verbindung und jedes ende steht einmal bei control" "$out"

echo "== 3. Leiter mit einer Qualität (720:2500)"
use_plan single-720
send "$KEY"
sending "dritte verbindung"
wait_segments 720p 4; report $? "vier segmente der neuen leiter stehen in der liste" "$(recent_segments 720p)"
out="$(in_ingest 'ls /video/demo' 2>&1 | tr '\n' ' ')"
[ "$out" = "720p master.m3u8 " ]
report $? "der ordner der weggefallenen qualität ist entfernt" "$out"
out="$(in_ingest 'cat /video/demo/master.m3u8' 2>&1 | grep -oE 'RESOLUTION=[0-9x]+|^[0-9a-z]+/index\.m3u8' | tr '\n' ' ')"
[ "$out" = "RESOLUTION=1280x720 720p/index.m3u8 " ]
report $? "die hauptliste nennt nur noch 720p" "$out"
check_variant 720p 720 2500 "eigene leiter"
stop_sender
wait_event video_disconnected 3

echo "== 4. Falscher Schlüssel und Freigabe des Speichers"
send "falscher-schluessel"
out="$(docker wait "$PROJECT-sender" 2> /dev/null)"
[ "$out" != 0 ] && [ "$(requests | grep '"action": "publish"' | tail -n 1 | grep -c '"status": 401')" = 1 ]
report $? "ein falscher schlüssel wird abgelehnt" "ffmpeg endet mit $out"
out="$(count_events video_connected)"
[ "$out" = 3 ]
report $? "die abgelehnte anmeldung startet keine kodierung" "$out"
out="$(requests | grep '"action": "read"' | grep -vc '"protocol": "rtsp", "path": "live/demo", "ip": "127.0.0.1", "status": 200' || true)"
[ "$out" = 0 ] && [ "$(requests | grep -c '"action": "read"')" -ge 3 ]
report $? "gelesen hat das bild nur die kodierung in der annahme selbst" "$out fremde Lesezugriffe"
for _ in $(seq $((KEEP_SECONDS + 15))); do in_ingest '[ ! -e /video/demo ]' && break; sleep 1; done
in_ingest '[ ! -e /video/demo ]'
report $? "nach $KEEP_SECONDS s ohne bild ist der ordner des senders geleert" "$(in_ingest 'ls /video/demo 2>&1' | tr '\n' ' ')"
out="$(docker logs "$PROJECT-ingest" 2>&1 | grep -c -e "$TOKEN" -e "$KEY" || true)"
[ "$out" = 0 ]
report $? "weder token noch streamschlüssel stehen im protokoll der annahme" "$out Zeilen"
out="$(docker inspect "$PROJECT-ingest" --format '{{.State.Status}} {{.RestartCount}}')"
[ "$out" = "running 0" ]
report $? "die annahme lief durch" "$out"

[ "$FAILURES" -eq 0 ] && echo "Alle Prüfungen bestanden." || { echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; }
