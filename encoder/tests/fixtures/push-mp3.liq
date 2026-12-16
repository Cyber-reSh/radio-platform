# Liquidsoap-Skript für den Sender test.
# Die Steuerung (control) erzeugt es; Änderungen von Hand gehen beim nächsten Abgleich verloren.
# Geheimnisse der Plattform kommen aus der Umgebung des Encoders.

settings.log.stdout := true
settings.log.file := false
settings.log.level := 3
settings.harbor.bind_addrs := ["0.0.0.0"]

station_slug = "test"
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

# Quelle: Das Sendeprogramm verbindet sich auf Port 8100, Mount /live.
def source_auth(login) =
  accepted = login.password == "fixture-source-password" and login.user == "source"
  if not accepted then
    send_event("source_rejected", [("user", login.user), ("address", login.address)])
  end
  accepted
end

def source_connected(headers) =
  log.important(label="quelle", "Das Sendeprogramm ist verbunden.")
  send_event("source_connected", headers)
end

def source_disconnected() =
  log.important(label="quelle", "Das Sendeprogramm hat die Verbindung beendet.")
  send_event("source_disconnected", [])
end

# Shoutcast-Quellen melden sich ohne Mountpoint an; Liquidsoap führt sie unter "/".
live = input.harbor(
  "live",
  id="quelle",
  port=8100,
  auth=source_auth,
  icy=false,
  icy_metadata_charset="ISO-8859-1",
  metadata_charset="UTF-8",
  timeout=10.,
  on_connect=source_connected,
  on_disconnect=source_disconnected
)

# Ein kaputtes Paket der Quelle (etwa ein ID3-Kopf mitten im MP3) wirft im Decoder einen Fehler. Ohne eigenen Takt
# endet Liquidsoap dann mit einem Absturz. Mit dem Takt fängt Liquidsoap den Fehler zwar ab, hängt den Decoder aber
# vom Takt ab: Danach leert er den Puffer der Quelle jedes Mal sofort, und die Sendung kommt nie sauber zurück.
# Deshalb meldet der Handler den Fehler und beendet den Prozess mit EX_TEMPFAIL (75). Der encoder-agent startet ihn
# neu, das Sendeprogramm verbindet sich wieder, und bis dahin läuft die Ersatzquelle.
def stream_error(err) =
  log.severe(label="takt", "Fehler im Datenstrom der Quelle (" ^ error.kind(err) ^ ": " ^ error.message(err) ^ "). Der Encoder startet neu, damit die Sendung sauber weiterläuft.")
  shutdown(code=75)
end
clock.assign_new(id="test-takt", on_error=stream_error, [live])

live.on_metadata(synchronous=true, fun (m) -> send_event("metadata", m))

# Mindestens ein Stream reicht die Quelle unverändert durch. Die übrigen Streams kodieren aus der dekodierten Quelle.
decoded = ffmpeg.decode.audio(live)

# Sendet die Quelle nur Stille, gilt sie nach 30 Sekunden als ausgefallen.
program = blank.strip(id="programm", max_blank=30., decoded)

# Ersatz: die hochgeladene Datei aus ENCODER_FALLBACK_DIR/test, sonst Stille. Neue Dateien zählen ohne Neustart.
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

# Stream /test/aac-low: HE-AAC v2 48 kbps.
output.icecast(
  %fdkaac(channels=2, samplerate=44100, bitrate=48, aot="mpeg4_he_aac_v2", afterburner=true, transmux="adts"),
  id="test_aac_low",
  host=icecast_host,
  port=icecast_port,
  password=icecast_password,
  mount="/test/aac-low",
  name="Testsender",
  description="HE-AAC v2 48 kbps",
  format="audio/aac",
  send_icy_metadata=true,
  main
)

# Stream /test/aac-high: AAC-LC 128 kbps.
output.icecast(
  %fdkaac(channels=2, samplerate=44100, bitrate=128, aot="mpeg4_aac_lc", afterburner=true, transmux="adts"),
  id="test_aac_high",
  host=icecast_host,
  port=icecast_port,
  password=icecast_password,
  mount="/test/aac-high",
  name="Testsender",
  description="AAC-LC 128 kbps",
  format="audio/aac",
  send_icy_metadata=true,
  main
)

# Stream /test/mp3: MP3 112 kbps, unverändert durchgereicht.
output.icecast(
  %ffmpeg(format="mp3", %audio.copy),
  id="test_mp3",
  host=icecast_host,
  port=icecast_port,
  password=icecast_password,
  mount="/test/mp3",
  name="Testsender",
  description="MP3 112 kbps",
  format="audio/mpeg",
  send_icy_metadata=true,
  passthrough
)

# Weitergabe an Icecast icecast:8000. Der Puffer gibt ihr
# einen eigenen Takt: Ein Ziel, das nicht antwortet, hält so die Streams des Senders nicht an.
relay_source_1 = buffer(id="test_relay_1-puffer", main)
output.icecast(
  %fdkaac(channels=2, samplerate=44100, bitrate=128, aot="mpeg4_aac_lc", afterburner=true, transmux="adts"),
  id="test_relay_1",
  host="icecast",
  port=8000,
  user="source",
  password="fixture-relay-password",
  mount="/relay/aac-high",
  name="Testsender",
  format="audio/aac",
  send_icy_metadata=true,
  fallible=true,
  relay_source_1
)

# Weitergabe an Shoutcast shoutcast-missing:8010. Der Puffer gibt ihr
# einen eigenen Takt: Ein Ziel, das nicht antwortet, hält so die Streams des Senders nicht an.
relay_source_2 = buffer(id="test_relay_2-puffer", passthrough)
output.shoutcast(
  %ffmpeg(format="mp3", %audio.copy),
  id="test_relay_2",
  host="shoutcast-missing",
  port=8010,
  password="fixture-relay-password",
  name="Testsender",
  format="audio/mpeg",
  fallible=true,
  relay_source_2
)

