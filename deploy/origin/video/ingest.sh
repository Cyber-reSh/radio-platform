#!/bin/sh
# Abläufe der Annahme von Video (Dienst video-ingest, MediaMTX mit ffmpeg). compose.video.yaml und mediamtx.yml rufen
# dieses Skript auf:
#   ingest.sh start    Start des Dienstes: meldet control den Neustart, räumt liegengebliebene Kanäle weg, startet MediaMTX.
#   ingest.sh online   Ein Sender schickt Bild (runOnOnline): Kodierplan bei control holen und ffmpeg starten. ffmpeg
#                      liest das Bild über RTSP aus der Annahme und schreibt HLS nach VIDEO_ROOT/<kürzel>/: die
#                      Hauptliste master.m3u8 und je Qualität einen Ordner mit index.m3u8 und den Segmenten.
#   ingest.sh offline  Das Bild ist weg (runOnOffline): control melden, den Ordner nach VIDEO_OFFLINE_KEEP_SECONDS leeren.
# Einstellungen kommen aus der Umgebung des Dienstes (compose.video.yaml), ihre Vorgaben stehen dort und in .env.example.
set -eu

CONTROL="${CONTROL_URL:-http://control:8080}"
ROOT="${VIDEO_ROOT:-/video}"
KEEP="${VIDEO_OFFLINE_KEEP_SECONDS:-300}"
TIMEOUT="${VIDEO_CONTROL_TIMEOUT_SECONDS:-5}"
FFMPEG_LOG_LEVEL="${VIDEO_FFMPEG_LOG_LEVEL:-warning}"

log() { echo "video-ingest: $*" >&2; }
die() { log "$*"; exit 1; }

: "${INTERNAL_TOKEN_VIDEO:?video-ingest: INTERNAL_TOKEN_VIDEO fehlt in der Umgebung. deploy.sh trägt das Token in .env ein, sobald VIDEO_ENABLED=1 gilt.}"
for pair in "VIDEO_OFFLINE_KEEP_SECONDS:$KEEP" "VIDEO_CONTROL_TIMEOUT_SECONDS:$TIMEOUT"; do
  case "${pair#*:}" in
    ''|*[!0-9]*) die "${pair%%:*} muss eine ganze Zahl in Sekunden sein, ist aber „${pair#*:}“. Ändere den Wert in .env." ;;
  esac
done

# Ruft control mit dem Token der Annahme auf. $1 Pfad, $2 Ziel der Antwort, $3 (optional) JSON für eine Meldung.
control() {
  if [ $# -ge 3 ]; then
    wget -q -T "$TIMEOUT" -O "$2" --header "Authorization: Bearer $INTERNAL_TOKEN_VIDEO" --header 'Content-Type: application/json' --post-data "$3" "$CONTROL$1"
  else
    wget -q -T "$TIMEOUT" -O "$2" --header "Authorization: Bearer $INTERNAL_TOKEN_VIDEO" "$CONTROL$1"
  fi
}

report() {
  control /api/internal/video/events /dev/null "$1" \
    || log "Die Meldung $1 kam bei control ($CONTROL) nicht an. Die Oberfläche zeigt den Zustand der Zuspielung dann erst nach der nächsten Meldung richtig."
}

# Kürzel des Senders aus dem Pfad live/<kürzel>. MediaMTX lässt nur solche Pfade zu; die Prüfung hält Zeichen fern,
# die in Adressen, JSON oder Dateinamen etwas bedeuten.
slug_from_path() {
  SLUG="${MTX_PATH#*/}"
  case "$SLUG" in
    ''|-*|*[!a-z0-9-]*) die "Der Pfad „${MTX_PATH:-}“ nennt kein Kürzel eines Senders (live/<kürzel>). Nichts wurde gestartet." ;;
  esac
}

# Sekunden seit der letzten Änderung an einer Liste des Kanals; ohne Liste gilt der Ordner selbst.
idle_seconds() {
  newest=0
  for file in "$1"/*/*.m3u8 "$1"/*.m3u8 "$1"; do
    [ -e "$file" ] || continue
    changed="$(stat -c %Y "$file")"
    [ "$changed" -gt "$newest" ] && newest="$changed"
  done
  echo $(( $(date +%s) - newest ))
}

# Solange diese Datei im Ordner eines Kanals liegt, kodiert ffmpeg dorthin. „online“ legt sie an, „offline“ und
# der Start des Dienstes nehmen sie weg.
MARKER=.online

# Wartet, bis in den Ordner eines Kanals seit VIDEO_OFFLINE_KEEP_SECONDS nichts mehr geschrieben wurde, und entfernt
# ihn dann. Sendet der Kanal inzwischen wieder, bleibt der Ordner.
sweep() {
  while [ -d "$1" ] && [ ! -e "$1/$MARKER" ]; do
    idle="$(idle_seconds "$1")"
    if [ "$idle" -ge "$KEEP" ]; then
      rm -rf -- "$1"
      log "Der Ordner $1 ist geleert: Seit $KEEP Sekunden kam für diesen Sender kein Bild."
      return 0
    fi
    sleep $((KEEP - idle))
  done
}

case "${1:-}" in
  start)
    mkdir -p "$ROOT" || die "Der Ordner $ROOT für die Segmente lässt sich nicht anlegen. Prüfe das Volume „video“ in compose.video.yaml."
    [ -w "$ROOT" ] || die "In den Ordner $ROOT für die Segmente lässt sich nicht schreiben. Prüfe das Volume „video“ und VIDEO_INGEST_USER."
    report '{"type":"ingest_started"}'
    # Nach dem Start sendet niemand. Kanäle, die gleich wieder senden, setzen ihre Liste fort; die übrigen geben
    # ihren Speicher im Hintergrund frei.
    for dir in "$ROOT"/*/; do
      [ -d "$dir" ] || continue
      rm -f -- "$dir$MARKER"
      sweep "${dir%/}" &
    done
    exec /mediamtx /mediamtx.yml
    ;;

  online)
    slug_from_path
    source="rtsp://127.0.0.1:${RTSP_PORT:-8554}/$MTX_PATH"
    # Bildhöhe und Ton der Zuspielung bestimmen, welche Qualitäten control in den Plan schreibt.
    streams="$(ffprobe -v error -rtsp_transport tcp -show_entries stream=codec_type,height -of csv=p=0 "$source")" \
      || die "$SLUG: Das ankommende Bild ließ sich nicht lesen (ffprobe an $source). MediaMTX versucht es gleich erneut."
    height="$(printf '%s\n' "$streams" | sed -n 's/^video,\([0-9][0-9]*\).*/\1/p' | head -n 1)"
    [ -n "$height" ] || die "$SLUG: Die Zuspielung enthält kein Bild. Stelle im Sendeprogramm Video mit H.264 ein."
    audio=0
    printf '%s\n' "$streams" | grep -q '^audio' && audio=1
    plan="$(control "/api/internal/video/transcode/$SLUG?height=$height&audio=$audio" -)" \
      || die "$SLUG: control ($CONTROL) hat keinen Kodierplan geliefert. Prüfe, ob Video für den Sender eingeschaltet ist und control läuft; MediaMTX versucht es gleich erneut."
    [ -n "$plan" ] || die "$SLUG: Der Kodierplan von control ist leer. Prüfe die Einstellung „Qualitäten für Video“."

    mkdir -p "$ROOT/$SLUG"
    cd "$ROOT/$SLUG"
    : > "$MARKER"
    # Ordner von Qualitäten, die der Plan nicht mehr nennt, belegen sonst weiter Speicher.
    names=" $(printf '%s\n' "$plan" | sed -n '/^-var_stream_map$/{n;p;}' | sed 's/[^ ]*name://g') "
    for dir in */; do
      name="${dir%/}"
      [ -d "$name" ] || continue
      case "$names" in *" $name "*) ;; *) rm -rf -- "./$name" ;; esac
    done

    case "${MTX_SOURCE_TYPE:-}" in rtmp*) protocol=rtmp ;; srt*) protocol=srt ;; *) protocol= ;; esac
    report "{\"station\":\"$SLUG\",\"type\":\"video_connected\",\"data\":{\"protocol\":\"$protocol\",\"height\":\"$height\",\"audio\":\"$audio\"}}"
    log "$SLUG: Kodierung startet (Bildhöhe $height, Qualitäten:$names)."

    # Der Plan nennt ein Argument je Zeile; nur der Zeilenumbruch trennt, Leerzeichen und Muster bleiben, wie sie sind.
    IFS='
'
    set -f
    # shellcheck disable=SC2086
    exec ffmpeg -nostdin -hide_banner -loglevel "$FFMPEG_LOG_LEVEL" -rtsp_transport tcp -i "$source" $plan
    ;;

  offline)
    slug_from_path
    rm -f -- "$ROOT/$SLUG/$MARKER"
    report "{\"station\":\"$SLUG\",\"type\":\"video_disconnected\"}"
    # Eine kurze Unterbrechung setzt die Liste fort. Bleibt das Bild weg, gibt der Kanal seinen Speicher frei.
    sweep "$ROOT/$SLUG"
    ;;

  *)
    die "Aufruf: ingest.sh start | online | offline. „${1:-}“ kennt das Skript nicht."
    ;;
esac
