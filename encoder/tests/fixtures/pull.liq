# Liquidsoap-Skript für den Sender pull.
# Die Steuerung (control) erzeugt es; Änderungen von Hand gehen beim nächsten Abgleich verloren.
# Geheimnisse der Plattform kommen aus der Umgebung des Encoders.

settings.log.stdout := true
settings.log.file := false
settings.log.level := 3
settings.harbor.bind_addrs := ["0.0.0.0"]

station_slug = "pull"
events_url = environment.get("CONTROL_EVENTS_URL")
events_token = environment.get("CONTROL_TOKEN")
icecast_host = environment.get(default="icecast", "ICECAST_HOST")
icecast_port = int_of_string(default=8000, environment.get(default="8000", "ICECAST_PORT"))
icecast_password = environment.get("ICECAST_SOURCE_PASSWORD")
fallback_dir = environment.get(default="/fallback", "ENCODER_FALLBACK_DIR")

# Meldungen an die Steuerung laufen in einem eigenen Thread. Der Stream wartet nie auf die Antwort.
def send_event(kind, data) =
  if events_url != "" then
    body = json.stringify(compact=true, {station=station_slug, type=kind, at=time(), data=data})
    def post() =
      try
        response = http.post(
          events_url,
          headers=[("Authorization", "Bearer " ^ events_token), ("Content-Type", "application/json")],
          timeout=5.,
          data=body
        )
        if response.status_code != 204 then
          log.important(label="steuerung", "Die Steuerung hat die Meldung #{kind} mit Status #{response.status_code} abgelehnt.")
        end
      catch err do
        log.important(label="steuerung", "Die Steuerung ist nicht erreichbar, Meldung #{kind} verworfen: #{err.message}")
      end
    end
    thread.run(fast=false, post)
  end
end

# Quelle: Die Plattform holt den Stream von der eingetragenen Adresse.
live = input.http(id="quelle", "http://icecast:8000/test/mp3")

# Ein kaputtes Paket der Quelle (etwa ein ID3-Kopf mitten im MP3) wirft im Decoder einen Fehler. Ohne eigenen Takt
# endet Liquidsoap dann mit einem Absturz. Mit dem Takt fängt Liquidsoap den Fehler zwar ab, hängt den Decoder aber
# vom Takt ab: Danach leert er den Puffer der Quelle jedes Mal sofort, und die Sendung kommt nie sauber zurück.
# Deshalb meldet der Handler den Fehler und beendet den Prozess mit EX_TEMPFAIL (75). Der encoder-agent startet ihn
# neu, das Sendeprogramm verbindet sich wieder, und bis dahin läuft die Ersatzquelle.
def stream_error(err) =
  log.severe(label="takt", "Fehler im Datenstrom der Quelle (" ^ error.kind(err) ^ ": " ^ error.message(err) ^ "). Der Encoder startet neu, damit die Sendung sauber weiterläuft.")
  shutdown(code=75)
end
clock.assign_new(id="pull-takt", on_error=stream_error, [live])

live.on_metadata(synchronous=true, fun (m) -> send_event("metadata", m))

# Mindestens ein Stream reicht die Quelle unverändert durch. Die übrigen Streams kodieren aus der dekodierten Quelle.
decoded = ffmpeg.decode.audio(live)

# Sendet die Quelle nur Stille, gilt sie nach 30 Sekunden als ausgefallen.
program = blank.strip(id="programm", max_blank=30., decoded)

# Ersatz: die hochgeladene Datei aus ENCODER_FALLBACK_DIR/pull, sonst Stille. Neue Dateien zählen ohne Neustart.
def make_fallback(suffix) =
  fallback_file = playlist(id="ersatzdatei" ^ suffix, mode="normal", reload_mode="seconds", reload=30, fallback_dir ^ "/" ^ station_slug)
  fallback(id="ersatz" ^ suffix, track_sensitive=false, [fallback_file, blank(id="stille" ^ suffix)])
end
main = fallback(id="sendung", track_sensitive=false, [program, make_fallback("")])

# Für den durchgereichten Zweig wird der Ersatz in Format und Bitrate der Quelle kodiert. Er bekommt eine eigene
# Instanz, weil der Encoder einen eigenen Takt führt und eine Quelle nur zu einem Takt gehören kann.
fallback_encoded = ffmpeg.encode.audio(
  %ffmpeg(%audio(codec="libmp3lame", b="112k", ar=44100, ac=2)),
  make_fallback("-durchleitung")
)
passthrough = switch(id="durchleitung", track_sensitive=false, [({program.is_ready()}, live), ({true}, fallback_encoded)])

# Stream /pull/aac-low: HE-AAC v2 48 kbps.
output.icecast(
  %fdkaac(channels=2, samplerate=44100, bitrate=48, aot="mpeg4_he_aac_v2", afterburner=true, transmux="adts"),
  id="pull_aac_low",
  host=icecast_host,
  port=icecast_port,
  password=icecast_password,
  mount="/pull/aac-low",
  name="Holsender",
  description="HE-AAC v2 48 kbps",
  format="audio/aac",
  send_icy_metadata=true,
  main
)

# Stream /pull/aac-high: AAC-LC 128 kbps.
output.icecast(
  %fdkaac(channels=2, samplerate=44100, bitrate=128, aot="mpeg4_aac_lc", afterburner=true, transmux="adts"),
  id="pull_aac_high",
  host=icecast_host,
  port=icecast_port,
  password=icecast_password,
  mount="/pull/aac-high",
  name="Holsender",
  description="AAC-LC 128 kbps",
  format="audio/aac",
  send_icy_metadata=true,
  main
)

# Stream /pull/mp3: MP3 112 kbps, unverändert durchgereicht.
output.icecast(
  %ffmpeg(format="mp3", %audio.copy),
  id="pull_mp3",
  host=icecast_host,
  port=icecast_port,
  password=icecast_password,
  mount="/pull/mp3",
  name="Holsender",
  description="MP3 112 kbps",
  format="audio/mpeg",
  send_icy_metadata=true,
  passthrough
)

