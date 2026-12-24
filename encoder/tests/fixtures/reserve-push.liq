# Liquidsoap-Skript für den Sender reserve.
# Die Steuerung (control) erzeugt es; Änderungen von Hand gehen beim nächsten Abgleich verloren.
# Geheimnisse der Plattform kommen aus der Umgebung des Encoders.

settings.log.stdout := true
settings.log.file := false
settings.log.level := 3
settings.harbor.bind_addrs := ["0.0.0.0"]
# Blockgröße: So viel Ton verarbeitet Liquidsoap je Schritt. Größere Blöcke sparen Rechenzeit, weil jeder Baustein
# seltener an die Reihe kommt (gemessen an der Klangkette: 25 % eines Kerns bei 20 ms, 19 % bei 40 ms, 17 % bei 80 ms),
# und verzögern den Ton um die Blocklänge.
settings.frame.duration := 0.04

station_slug = "reserve"
events_url = environment.get("CONTROL_EVENTS_URL")
events_token = environment.get("CONTROL_TOKEN")
icecast_host = environment.get(default="icecast", "ICECAST_HOST")
icecast_port = int_of_string(default=8000, environment.get(default="8000", "ICECAST_PORT"))
icecast_password = environment.get("ICECAST_SOURCE_PASSWORD")
fallback_dir = environment.get(default="/fallback", "ENCODER_FALLBACK_DIR")

# Meldung an die Steuerung. Der Aufruf wartet auf die Antwort, höchstens 5 Sekunden. „state“ sagt, was daraus wurde:
# „accepted“, „rejected“ (die Steuerung nimmt die Meldung nie an), „failed“ (Störung in der Steuerung) oder „unreachable“.
def encode_event(kind, occurred, data) =
  json.stringify(compact=true, {station=station_slug, type=kind, at=occurred, data=data})
end

def post_body(body) =
  try
    response = http.post(
      events_url,
      headers=[("Authorization", "Bearer " ^ events_token), ("Content-Type", "application/json")],
      timeout=5.,
      data=body
    )
    code = response.status_code
    # Ab 520 meldet Liquidsoap selbst, dass es keine Verbindung gab, etwa 523 ohne erreichbaren Server.
    state =
      if code == 204 then "accepted"
      elsif code >= 520 then "unreachable"
      elsif code >= 500 or code == 408 or code == 429 then "failed"
      else "rejected"
      end
    {state=state, reason="Status #{code}, #{response.status_message}"}
  catch err do
    {state="unreachable", reason=err.message}
  end
end

# Titel, abgelehnte Anmeldungen und Fehler im Datenstrom gehen einmal raus.
def post_event(kind, data) =
  if events_url != "" then
    result = post_body(encode_event(kind, time(), data))
    if result.state != "accepted" then
      log.important(label="steuerung", "Die Steuerung hat die Meldung #{kind} nicht angenommen (#{result.reason}). Sie wird verworfen.")
    end
  end
end

# Im laufenden Betrieb gehen Meldungen in einem eigenen Thread raus. Der Stream wartet nie auf die Antwort.
def send_event(kind, data) =
  thread.run(fast=false, {post_event(kind, data)})
end

# Verbinden, Trennen und Stille bestimmen Alarm und Leitstand. Antwortet die Steuerung nicht, warten sie hier und gehen
# alle 10 Sekunden erneut raus, mit ihrem ursprünglichen Zeitpunkt, höchstens 24 Stunden lang.
waiting_events = ref(([] : [{kind : string, at : float, body : string}]))
delivering = ref(false)
control_answers = ref(true)

def forget_event(body) =
  waiting_events := list.filter(fun (waiting) -> waiting.body != (body : string), waiting_events())
end

def rec deliver_events() =
  if not delivering() then
    delivering := true
    batch = waiting_events()
    delivered = ref(0)
    reached = ref(true)
    def deliver(event) =
      if time() - event.at > 86400. then
        log.important(label="steuerung", "Die Meldung #{event.kind} wartet seit über 24 Stunden auf die Steuerung und wird verworfen.")
        forget_event(event.body)
      elsif reached() then
        result = post_body(event.body)
        if result.state == "unreachable" then
          reached := false
        else
          if result.state != "failed" then
            forget_event(event.body)
          end
          if result.state == "accepted" then
            ref.incr(delivered)
          else
            log.important(label="steuerung", "Die Steuerung hat die Meldung #{event.kind} nicht angenommen (#{result.reason}).")
          end
        end
        if reached() != control_answers() then
          control_answers := reached()
          if reached() then
            log.important(label="steuerung", "Die Steuerung antwortet wieder. Die wartenden Meldungen gehen jetzt raus.")
          else
            log.important(label="steuerung", "Die Steuerung ist nicht erreichbar (#{result.reason}). Verbinden, Trennen und Stille warten, neuer Versuch alle 10 Sekunden.")
          end
        end
      end
    end
    list.iter(deliver, batch)
    delivering := false
    # Was während der Zustellung dazukam, geht gleich hinterher.
    if delivered() > 0 and waiting_events() != [] then
      deliver_events()
    end
  end
end

def keep_event(kind, data) =
  if events_url != "" then
    occurred = time()
    if list.length(waiting_events()) >= 500 then
      log.important(label="steuerung", "Es warten schon 500 Meldungen auf die Steuerung. Die älteste wird verworfen.")
      waiting_events := list.tl(waiting_events())
    end
    waiting_events := list.append(waiting_events(), [{kind=kind, at=occurred, body=encode_event(kind, occurred, data)}])
    thread.run(fast=false, deliver_events)
  end
end
thread.run(fast=false, delay=10., every=10., deliver_events)

# Der Sender hat eine Reservequelle. Was auf Sendung ist („main“, „reserve“ oder „fallback“), sieht check_on_air weiter
# unten nach. Die Steuerung bekommt nur die Titel der Quelle, die gerade läuft; den Titel der anderen merkt sich das
# Skript bis zum Wechsel.
on_air_now = ref("unknown")
live_title = ref(([] : [(string * string)]))
reserve_title = ref(([] : [(string * string)]))
def title_changed(name, title, fields) =
  title := fields
  if on_air_now() == name then
    send_event("metadata", fields)
  end
end

# Beobachtung der Stille, siehe check_silence weiter unten. Nach dem Start und nach jedem Verbinden oder Trennen ist der
# Zustand „unknown“, damit die Steuerung ihn neu erfährt.
silence_state = ref("unknown")
silence_ready_at = ref(-1.)
def reset_silence() =
  silence_state := "unknown"
  silence_ready_at := -1.
end

# Quelle: Das Sendeprogramm verbindet sich auf Port 8130, Mount /live.
def source_auth(login) =
  accepted = login.password == "fixture-source-password" and login.user == "source"
  if not accepted then
    send_event("source_rejected", [("user", login.user), ("address", login.address)])
  end
  accepted
end

def source_connected(headers) =
  log.important(label="quelle", "Das Sendeprogramm ist verbunden.")
  reset_silence()
  keep_event("source_connected", headers)
end

def source_disconnected() =
  log.important(label="quelle", "Das Sendeprogramm hat die Verbindung beendet.")
  reset_silence()
  live_title := []
  keep_event("source_disconnected", [])
end

# Shoutcast-Quellen melden sich ohne Mountpoint an; Liquidsoap führt sie unter "/".
live = input.harbor(
  "live",
  id="quelle",
  port=8130,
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
# neu, das Sendeprogramm verbindet sich wieder, und bis dahin läuft die Ersatzquelle. Die Steuerung erfährt vorher von
# der Störung; der Aufruf wartet auf sie, weil der Prozess danach endet.
def stream_error(err) =
  log.severe(label="takt", "Fehler im Datenstrom der Quelle (" ^ error.kind(err) ^ ": " ^ error.message(err) ^ "). Der Encoder startet neu, damit die Sendung sauber weiterläuft.")
  post_event("stream_error", [("kind", error.kind(err)), ("message", error.message(err))])
  shutdown(code=75)
end
clock.assign_new(id="reserve-takt", on_error=stream_error, [live])

live.on_metadata(synchronous=true, fun (m) -> title_changed("main", live_title, m))

# Mindestens ein Stream reicht die Quelle unverändert durch. Die übrigen Streams kodieren aus der dekodierten Quelle.
decoded = ffmpeg.decode.audio(live)

# Sendet die Quelle nur Stille, gilt sie nach 5 Sekunden als ausgefallen (blank.strip liest sie dabei weiter).
# Nach einem Neustart und nach jedem Verbinden kommt sie erst mit dem ersten Ton auf Sendung; bis dahin läuft das
# Ersatzprogramm. Sonst liefe bei einer stummen Quelle nach jedem Verbinden wieder 5 Sekunden Stille.
# blank.strip fragt die Schwelle je Frame ab, direkt nachdem es den Pegel dieses Frames gemessen hat. So endet das Warten
# genau mit dem ersten Frame, der lauter ist. Von vorn beginnt es, sobald die Quelle keine Daten mehr hat: Nach einer
# Trennung läuft erst ihr Puffer leer, und bei einem schnellen neuen Verbinden geht die Sendung ohne Unterbrechung weiter.
awaiting_sound = ref(true)
silence_threshold = -40.
frame_levels = ref(fun () -> (null : [float]?))
def current_threshold() =
  if awaiting_sound() then
    levels = frame_levels()
    levels = levels() ?? []
    if list.exists(fun (level) -> level > silence_threshold, levels) then
      awaiting_sound := false
    end
  end
  silence_threshold
end
audible = blank.strip(id="programm", max_blank=5., threshold=current_threshold, track_sensitive=false, decoded)
frame_levels := audible.dB_levels
def on_air() =
  if not live.is_ready() then
    awaiting_sound := true
  end
  audible.is_ready() and not awaiting_sound()
end
# override: on_air fragt die Verfügbarkeit selbst ab. Ohne die Angabe liefe es nur, solange die Quelle Daten hat.
program = source.available(id="programm_ab_ton", override=true, audible, on_air)

# Stille und ihr Ende gehen an die Steuerung; daran hängen Alarm und Leitstand. Direkt nach dem Verbinden gilt die Quelle
# noch als stumm, bis der erste Ton da ist. Deshalb zählt Stille erst, wenn die Quelle 5 Sekunden lang Daten liefert.
def check_silence() =
  if live.is_ready() then
    if silence_ready_at() < 0. then
      silence_ready_at := time()
    end
    if awaiting_sound() or audible.is_blank() then
      if silence_state() != "silent" and time() - silence_ready_at() >= 5. then
        silence_state := "silent"
        log.important(label="quelle", "Von der Quelle kommt seit 5 Sekunden nur Stille. Bis wieder Ton kommt, läuft die Reservequelle oder das Ersatzprogramm.")
        keep_event("silence_started", [("seconds", "5")])
      end
    elsif silence_state() != "sound" then
      silence_state := "sound"
      log.important(label="quelle", "Von der Quelle kommt Ton.")
      keep_event("silence_ended", [])
    end
  end
end
thread.run(every=1., check_silence)

# Beobachtung der Stille der Reservequelle, siehe reserve_check_silence weiter unten; Zustände wie bei der Zuspielung.
reserve_silence_state = ref("unknown")
reserve_silence_ready_at = ref(-1.)
def reserve_reset_silence() =
  reserve_silence_state := "unknown"
  reserve_silence_ready_at := -1.
end

# Reservequelle: Ein zweites Sendeprogramm verbindet sich auf Port 8130, Mount /reserve, mit eigenem Passwort. Sie spricht immer
# Icecast, weil Shoutcast v1 keinen Mount nennt und beide Zugänge sich nur darin unterscheiden.
def reserve_auth(login) =
  accepted = login.password == "fixture-reserve-password" and login.user == "source"
  if not accepted then
    send_event("source_rejected", [("user", login.user), ("address", login.address), ("access", "reserve")])
  end
  accepted
end

def reserve_connected(headers) =
  log.important(label="reserve", "Das Sendeprogramm der Reservequelle ist verbunden.")
  reserve_reset_silence()
  keep_event("reserve_connected", headers)
end

def reserve_disconnected() =
  log.important(label="reserve", "Das Sendeprogramm der Reservequelle hat die Verbindung beendet.")
  reserve_reset_silence()
  reserve_title := []
  keep_event("reserve_disconnected", [])
end

reserve = input.harbor(
  "reserve",
  id="reservequelle",
  port=8130,
  auth=reserve_auth,
  icy=false,
  icy_metadata_charset="ISO-8859-1",
  metadata_charset="UTF-8",
  timeout=10.,
  on_connect=reserve_connected,
  on_disconnect=reserve_disconnected
)

reserve.on_metadata(synchronous=true, fun (m) -> title_changed("reserve", reserve_title, m))

# Dieselbe Prüfung für die Reservequelle: Nur mit Ton steht sie bereit. blank.strip liest sie auch, während die Zuspielung
# läuft; so ist ihr Zustand vor einem Ausfall bekannt, und sie übernimmt mit dem, was sie gerade sendet.
reserve_awaiting_sound = ref(true)
reserve_frame_levels = ref(fun () -> (null : [float]?))
def reserve_current_threshold() =
  if reserve_awaiting_sound() then
    levels = reserve_frame_levels()
    levels = levels() ?? []
    if list.exists(fun (level) -> level > silence_threshold, levels) then
      reserve_awaiting_sound := false
    end
  end
  silence_threshold
end
reserve_audible = blank.strip(id="reserve", max_blank=5., threshold=reserve_current_threshold, track_sensitive=false, reserve)
reserve_frame_levels := reserve_audible.dB_levels
def reserve_on_air() =
  if not reserve.is_ready() then
    reserve_awaiting_sound := true
  end
  reserve_audible.is_ready() and not reserve_awaiting_sound()
end
reserve_program = source.available(id="reserve_ab_ton", override=true, reserve_audible, reserve_on_air)

def reserve_check_silence() =
  if reserve.is_ready() then
    if reserve_silence_ready_at() < 0. then
      reserve_silence_ready_at := time()
    end
    if reserve_awaiting_sound() or reserve_audible.is_blank() then
      if reserve_silence_state() != "silent" and time() - reserve_silence_ready_at() >= 5. then
        reserve_silence_state := "silent"
        log.important(label="reserve", "Von der Reservequelle kommt seit 5 Sekunden nur Stille. Bis wieder Ton kommt, übernimmt sie nicht.")
        keep_event("reserve_silence_started", [("seconds", "5")])
      end
    elsif reserve_silence_state() != "sound" then
      reserve_silence_state := "sound"
      log.important(label="reserve", "Von der Reservequelle kommt Ton.")
      keep_event("reserve_silence_ended", [])
    end
  end
end
thread.run(every=1., reserve_check_silence)

# Ersatz: die hochgeladene Datei aus ENCODER_FALLBACK_DIR/reserve, sonst Stille. Neue Dateien zählen ohne Neustart.
# Das Skript sieht selbst nach und lädt nur bei einer Änderung neu. playlist() gäbe nach zehn erfolglosen Versuchen für
# immer auf, und ohne Ersatzprogramm gibt es den Ordner noch nicht (Issue 238).
fallback_path = fallback_dir ^ "/" ^ station_slug
def fallback_state() =
  try
    paths = if file.is_directory(fallback_path) then file.ls(absolute=true, recursive=true, sorted=true, fallback_path) else [] end
    paths = list.filter(fun (entry) -> not file.is_directory(entry), paths)
    list.map(fun (entry) -> (entry, (file.size(entry), file.mtime(entry))), paths)
  catch err do
    # Die Datei wurde während des Lesens ersetzt oder entfernt; der nächste Abgleich sieht den neuen Stand.
    log.info(label="ersatz", "Der Ordner des Ersatzprogramms ließ sich gerade nicht lesen (" ^ error.message(err) ^ "). Der nächste Abgleich folgt.")
    null
  end
end
def make_fallback(suffix) =
  known = ref(fallback_state() ?? [])
  fallback_file = playlist.list(id="ersatzdatei" ^ suffix, mode="normal", list.map(fst, known()))
  def reload_on_change() =
    current = fallback_state() ?? known()
    if current != known() then
      known := current
      log.important(label="ersatz" ^ suffix, if current == [] then "Das Ersatzprogramm ist entfernt. Fällt die Quelle aus, läuft Stille." else "Neues Ersatzprogramm übernommen." end)
      fallback_file.reload(list.map(fst, current))
    end
  end
  thread.run(delay=30., every=30., reload_on_change)
  fallback(id="ersatz" ^ suffix, track_sensitive=false, [fallback_file, blank(id="stille" ^ suffix)])
end
main = fallback(id="sendung", track_sensitive=false, [program, reserve_program, make_fallback("")])

# Jeder Wechsel geht mit dem Titel der neuen Quelle an die Steuerung; Leitstand, Alarme und Titelanzeige hängen daran.
def check_on_air() =
  selected = main.selected()
  if null.defined(selected) then
    playing = source.id(null.get(selected))
    let (current, title, name) =
      if playing == source.id(program) then
        ("main", live_title(), "die Zuspielung")
      elsif playing == source.id(reserve_program) then
        ("reserve", reserve_title(), "die Reservequelle")
      else
        ("fallback", [], "das Ersatzprogramm oder Stille")
      end
    if current != on_air_now() then
      on_air_now := current
      log.important(label="sendung", "Auf Sendung ist jetzt #{name}.")
      keep_event("on_air", list.append(title, [("source", current)]))
    end
  end
end
thread.run(every=1., check_on_air)

# Klangbearbeitung. Die Werte kommen zur Laufzeit über den Steuer-Socket (ENCODER_CONTROL_SOCKET) und beim Start aus
# ENCODER_SOUND_FILE. Sie stehen nicht im Skript, damit eine Änderung den Sender nicht neu startet. Jeder Wert hat ein
# Ziel und einen aktuellen Wert; eine Rampe führt den aktuellen Wert in gleichen Schritten zum Ziel, damit nichts
# springt. Was niemand braucht, ruht hinter einem switch und kostet keine Rechenzeit: die Kette auf Sendung, solange
# Klang aus ist, die Kette mit dem Entwurf, solange niemand vorhört, und die Pegelmessung, solange niemand hinsieht.
sound_socket = environment.get(default="", "ENCODER_CONTROL_SOCKET")
if sound_socket != "" then
  settings.server.socket := true
  settings.server.socket.path := sound_socket
end
sound_file = environment.get(default="", "ENCODER_SOUND_FILE")

# Liquidsoap 2.4.7 rechnet jede Hülle aus amplify, clip, stereo.width oder normalize doppelt, gestapelt also 2, 4, 8 …
# mal. Die Kette nutzt deshalb compress, Filter und add direkt und bündelt die Spuroperatoren am Ende in einer Hülle.
sound_frame = settings.frame.duration()
sound_agc_gain_min = lin_of_dB(-12.)
sound_agc_gain_max = lin_of_dB(12.)

# Grenzen je Wert für die zweite Prüfung nach der Steuerung.
sound_bounds = [("input_gain", (-12., 12.)), ("highpass_enabled", (0., 1.)), ("highpass_frequency", (5., 200.)), ("agc_enabled", (0., 1.)), ("agc_target", (-24., -8.)), ("agc_up", (1., 60.)), ("agc_down", (0.1, 10.)), ("agc_threshold", (-70., -20.)), ("eq_enabled", (0., 1.)), ("eq_bass_gain", (-12., 12.)), ("eq_bass_frequency", (40., 250.)), ("eq_bass_q", (0.3, 4.)), ("eq_presence_gain", (-12., 12.)), ("eq_presence_frequency", (1000., 6000.)), ("eq_presence_q", (0.3, 4.)), ("eq_treble_gain", (-12., 12.)), ("eq_treble_frequency", (6000., 16000.)), ("eq_treble_q", (0.3, 4.)), ("multiband_enabled", (0., 1.)), ("multiband_split_1", (60., 400.)), ("multiband_split_2", (400., 2500.)), ("multiband_split_3", (2500., 8000.)), ("multiband_b1_threshold", (-40., 0.)), ("multiband_b1_ratio", (1., 10.)), ("multiband_b1_gain", (-12., 12.)), ("multiband_b1_attack", (0.5, 200.)), ("multiband_b1_release", (10., 2000.)), ("multiband_b2_threshold", (-40., 0.)), ("multiband_b2_ratio", (1., 10.)), ("multiband_b2_gain", (-12., 12.)), ("multiband_b2_attack", (0.5, 200.)), ("multiband_b2_release", (10., 2000.)), ("multiband_b3_threshold", (-40., 0.)), ("multiband_b3_ratio", (1., 10.)), ("multiband_b3_gain", (-12., 12.)), ("multiband_b3_attack", (0.5, 200.)), ("multiband_b3_release", (10., 2000.)), ("multiband_b4_threshold", (-40., 0.)), ("multiband_b4_ratio", (1., 10.)), ("multiband_b4_gain", (-12., 12.)), ("multiband_b4_attack", (0.5, 200.)), ("multiband_b4_release", (10., 2000.)), ("stereo_enabled", (0., 1.)), ("stereo_width", (-1., 1.)), ("limiter_enabled", (0., 1.)), ("limiter_ceiling", (-6., 0.)), ("limiter_release", (10., 1000.)), ("limiter_attack", (0.1, 20.)), ("limiter_ratio", (4., 50.))]

sound_air_input_gain = ref(0.)
sound_air_input_gain_goal = ref(0.)
sound_draft_input_gain = ref(0.)
sound_draft_input_gain_goal = ref(0.)
sound_air_highpass_enabled = ref(1.)
sound_air_highpass_enabled_goal = ref(1.)
sound_draft_highpass_enabled = ref(1.)
sound_draft_highpass_enabled_goal = ref(1.)
sound_air_highpass_frequency = ref(40.)
sound_air_highpass_frequency_goal = ref(40.)
sound_draft_highpass_frequency = ref(40.)
sound_draft_highpass_frequency_goal = ref(40.)
sound_air_agc_enabled = ref(1.)
sound_air_agc_enabled_goal = ref(1.)
sound_draft_agc_enabled = ref(1.)
sound_draft_agc_enabled_goal = ref(1.)
sound_air_agc_target = ref(-16.)
sound_air_agc_target_goal = ref(-16.)
sound_draft_agc_target = ref(-16.)
sound_draft_agc_target_goal = ref(-16.)
sound_air_agc_up = ref(10.)
sound_air_agc_up_goal = ref(10.)
sound_draft_agc_up = ref(10.)
sound_draft_agc_up_goal = ref(10.)
sound_air_agc_down = ref(1.)
sound_air_agc_down_goal = ref(1.)
sound_draft_agc_down = ref(1.)
sound_draft_agc_down_goal = ref(1.)
sound_air_agc_threshold = ref(-40.)
sound_air_agc_threshold_goal = ref(-40.)
sound_draft_agc_threshold = ref(-40.)
sound_draft_agc_threshold_goal = ref(-40.)
sound_air_eq_enabled = ref(0.)
sound_air_eq_enabled_goal = ref(0.)
sound_draft_eq_enabled = ref(0.)
sound_draft_eq_enabled_goal = ref(0.)
sound_air_eq_bass_gain = ref(0.)
sound_air_eq_bass_gain_goal = ref(0.)
sound_draft_eq_bass_gain = ref(0.)
sound_draft_eq_bass_gain_goal = ref(0.)
sound_air_eq_bass_frequency = ref(80.)
sound_air_eq_bass_frequency_goal = ref(80.)
sound_draft_eq_bass_frequency = ref(80.)
sound_draft_eq_bass_frequency_goal = ref(80.)
sound_air_eq_bass_q = ref(0.7)
sound_air_eq_bass_q_goal = ref(0.7)
sound_draft_eq_bass_q = ref(0.7)
sound_draft_eq_bass_q_goal = ref(0.7)
sound_air_eq_presence_gain = ref(0.)
sound_air_eq_presence_gain_goal = ref(0.)
sound_draft_eq_presence_gain = ref(0.)
sound_draft_eq_presence_gain_goal = ref(0.)
sound_air_eq_presence_frequency = ref(3000.)
sound_air_eq_presence_frequency_goal = ref(3000.)
sound_draft_eq_presence_frequency = ref(3000.)
sound_draft_eq_presence_frequency_goal = ref(3000.)
sound_air_eq_presence_q = ref(1.)
sound_air_eq_presence_q_goal = ref(1.)
sound_draft_eq_presence_q = ref(1.)
sound_draft_eq_presence_q_goal = ref(1.)
sound_air_eq_treble_gain = ref(0.)
sound_air_eq_treble_gain_goal = ref(0.)
sound_draft_eq_treble_gain = ref(0.)
sound_draft_eq_treble_gain_goal = ref(0.)
sound_air_eq_treble_frequency = ref(10000.)
sound_air_eq_treble_frequency_goal = ref(10000.)
sound_draft_eq_treble_frequency = ref(10000.)
sound_draft_eq_treble_frequency_goal = ref(10000.)
sound_air_eq_treble_q = ref(0.7)
sound_air_eq_treble_q_goal = ref(0.7)
sound_draft_eq_treble_q = ref(0.7)
sound_draft_eq_treble_q_goal = ref(0.7)
sound_air_multiband_enabled = ref(1.)
sound_air_multiband_enabled_goal = ref(1.)
sound_draft_multiband_enabled = ref(1.)
sound_draft_multiband_enabled_goal = ref(1.)
sound_air_multiband_split_1 = ref(150.)
sound_air_multiband_split_1_goal = ref(150.)
sound_draft_multiband_split_1 = ref(150.)
sound_draft_multiband_split_1_goal = ref(150.)
sound_air_multiband_split_2 = ref(800.)
sound_air_multiband_split_2_goal = ref(800.)
sound_draft_multiband_split_2 = ref(800.)
sound_draft_multiband_split_2_goal = ref(800.)
sound_air_multiband_split_3 = ref(4000.)
sound_air_multiband_split_3_goal = ref(4000.)
sound_draft_multiband_split_3 = ref(4000.)
sound_draft_multiband_split_3_goal = ref(4000.)
sound_air_multiband_b1_threshold = ref(-20.)
sound_air_multiband_b1_threshold_goal = ref(-20.)
sound_draft_multiband_b1_threshold = ref(-20.)
sound_draft_multiband_b1_threshold_goal = ref(-20.)
sound_air_multiband_b1_ratio = ref(2.5)
sound_air_multiband_b1_ratio_goal = ref(2.5)
sound_draft_multiband_b1_ratio = ref(2.5)
sound_draft_multiband_b1_ratio_goal = ref(2.5)
sound_air_multiband_b1_gain = ref(0.)
sound_air_multiband_b1_gain_goal = ref(0.)
sound_draft_multiband_b1_gain = ref(0.)
sound_draft_multiband_b1_gain_goal = ref(0.)
sound_air_multiband_b1_attack = ref(30.)
sound_air_multiband_b1_attack_goal = ref(30.)
sound_draft_multiband_b1_attack = ref(30.)
sound_draft_multiband_b1_attack_goal = ref(30.)
sound_air_multiband_b1_release = ref(300.)
sound_air_multiband_b1_release_goal = ref(300.)
sound_draft_multiband_b1_release = ref(300.)
sound_draft_multiband_b1_release_goal = ref(300.)
sound_air_multiband_b2_threshold = ref(-20.)
sound_air_multiband_b2_threshold_goal = ref(-20.)
sound_draft_multiband_b2_threshold = ref(-20.)
sound_draft_multiband_b2_threshold_goal = ref(-20.)
sound_air_multiband_b2_ratio = ref(2.)
sound_air_multiband_b2_ratio_goal = ref(2.)
sound_draft_multiband_b2_ratio = ref(2.)
sound_draft_multiband_b2_ratio_goal = ref(2.)
sound_air_multiband_b2_gain = ref(0.)
sound_air_multiband_b2_gain_goal = ref(0.)
sound_draft_multiband_b2_gain = ref(0.)
sound_draft_multiband_b2_gain_goal = ref(0.)
sound_air_multiband_b2_attack = ref(20.)
sound_air_multiband_b2_attack_goal = ref(20.)
sound_draft_multiband_b2_attack = ref(20.)
sound_draft_multiband_b2_attack_goal = ref(20.)
sound_air_multiband_b2_release = ref(200.)
sound_air_multiband_b2_release_goal = ref(200.)
sound_draft_multiband_b2_release = ref(200.)
sound_draft_multiband_b2_release_goal = ref(200.)
sound_air_multiband_b3_threshold = ref(-20.)
sound_air_multiband_b3_threshold_goal = ref(-20.)
sound_draft_multiband_b3_threshold = ref(-20.)
sound_draft_multiband_b3_threshold_goal = ref(-20.)
sound_air_multiband_b3_ratio = ref(2.)
sound_air_multiband_b3_ratio_goal = ref(2.)
sound_draft_multiband_b3_ratio = ref(2.)
sound_draft_multiband_b3_ratio_goal = ref(2.)
sound_air_multiband_b3_gain = ref(0.)
sound_air_multiband_b3_gain_goal = ref(0.)
sound_draft_multiband_b3_gain = ref(0.)
sound_draft_multiband_b3_gain_goal = ref(0.)
sound_air_multiband_b3_attack = ref(10.)
sound_air_multiband_b3_attack_goal = ref(10.)
sound_draft_multiband_b3_attack = ref(10.)
sound_draft_multiband_b3_attack_goal = ref(10.)
sound_air_multiband_b3_release = ref(150.)
sound_air_multiband_b3_release_goal = ref(150.)
sound_draft_multiband_b3_release = ref(150.)
sound_draft_multiband_b3_release_goal = ref(150.)
sound_air_multiband_b4_threshold = ref(-22.)
sound_air_multiband_b4_threshold_goal = ref(-22.)
sound_draft_multiband_b4_threshold = ref(-22.)
sound_draft_multiband_b4_threshold_goal = ref(-22.)
sound_air_multiband_b4_ratio = ref(2.5)
sound_air_multiband_b4_ratio_goal = ref(2.5)
sound_draft_multiband_b4_ratio = ref(2.5)
sound_draft_multiband_b4_ratio_goal = ref(2.5)
sound_air_multiband_b4_gain = ref(0.)
sound_air_multiband_b4_gain_goal = ref(0.)
sound_draft_multiband_b4_gain = ref(0.)
sound_draft_multiband_b4_gain_goal = ref(0.)
sound_air_multiband_b4_attack = ref(5.)
sound_air_multiband_b4_attack_goal = ref(5.)
sound_draft_multiband_b4_attack = ref(5.)
sound_draft_multiband_b4_attack_goal = ref(5.)
sound_air_multiband_b4_release = ref(100.)
sound_air_multiband_b4_release_goal = ref(100.)
sound_draft_multiband_b4_release = ref(100.)
sound_draft_multiband_b4_release_goal = ref(100.)
sound_air_stereo_enabled = ref(0.)
sound_air_stereo_enabled_goal = ref(0.)
sound_draft_stereo_enabled = ref(0.)
sound_draft_stereo_enabled_goal = ref(0.)
sound_air_stereo_width = ref(0.)
sound_air_stereo_width_goal = ref(0.)
sound_draft_stereo_width = ref(0.)
sound_draft_stereo_width_goal = ref(0.)
sound_air_limiter_enabled = ref(1.)
sound_air_limiter_enabled_goal = ref(1.)
sound_draft_limiter_enabled = ref(1.)
sound_draft_limiter_enabled_goal = ref(1.)
sound_air_limiter_ceiling = ref(-1.5)
sound_air_limiter_ceiling_goal = ref(-1.5)
sound_draft_limiter_ceiling = ref(-1.5)
sound_draft_limiter_ceiling_goal = ref(-1.5)
sound_air_limiter_release = ref(50.)
sound_air_limiter_release_goal = ref(50.)
sound_draft_limiter_release = ref(50.)
sound_draft_limiter_release_goal = ref(50.)
sound_air_limiter_attack = ref(1.)
sound_air_limiter_attack_goal = ref(1.)
sound_draft_limiter_attack = ref(1.)
sound_draft_limiter_attack_goal = ref(1.)
sound_air_limiter_ratio = ref(20.)
sound_air_limiter_ratio_goal = ref(20.)
sound_draft_limiter_ratio = ref(20.)
sound_draft_limiter_ratio_goal = ref(20.)

# Anteil der Bearbeitung: 1 bearbeitet, 0 unbearbeitet. Auf Sendung beginnt der Sender unbearbeitet, bis Werte ankommen.
sound_air_mix = ref(0.)
sound_air_mix_goal = ref(0.)
sound_preview_mix = ref(1.)
sound_preview_mix_goal = ref(1.)
# Verbleibende Rampenschritte je Seite.
sound_air_steps = ref(0)
sound_draft_steps = ref(0)
sound_preview_mix_steps = ref(0)
# Platzhalter bis zu den ersten Werten; die echten Zeiten kommen mit den Klangwerten und brauchen keinen Neustart.
sound_ramp_ms = ref(0.)
sound_draft_ramp_ms = ref(0.)
sound_meter_window = ref(1.)
sound_meter_hold = ref(10.)
sound_preview_idle = ref(60.)

sound_preview_running = ref(false)
sound_preview_clients = ref(0)
sound_preview_seen = ref(0.)
sound_meters_seen = ref(0.)
sound_meters_since = ref(0.)

def sound_meters_on() =
  time() - sound_meters_seen() < sound_meter_hold()
end

def sound_pick(values, key, default) =
  if list.assoc.mem(key, values) then list.assoc(key, values) else default end
end

def sound_steps(ms) =
  max(1, int_of_float(ms / 50.))
end

# Zweite Prüfung nach der Steuerung: Schlüssel, die es nicht gibt, und Werte außerhalb der Grenzen.
def sound_invalid(values) =
  list.fold(fun (bad, p) -> begin
    let (key, value) = p
    if not list.assoc.mem(key, sound_bounds) then
      bad ^ " " ^ key
    else
      let (low, high) = list.assoc(key, sound_bounds)
      if value < low or value > high then bad ^ " " ^ key else bad end
    end
  end, "", values)
end

def sound_ramp_air() =
  n = float_of_int(sound_air_steps())
  sound_air_input_gain := sound_air_input_gain() + (sound_air_input_gain_goal() - sound_air_input_gain()) / n
  sound_air_highpass_enabled := sound_air_highpass_enabled() + (sound_air_highpass_enabled_goal() - sound_air_highpass_enabled()) / n
  sound_air_highpass_frequency := sound_air_highpass_frequency() + (sound_air_highpass_frequency_goal() - sound_air_highpass_frequency()) / n
  sound_air_agc_enabled := sound_air_agc_enabled() + (sound_air_agc_enabled_goal() - sound_air_agc_enabled()) / n
  sound_air_agc_target := sound_air_agc_target() + (sound_air_agc_target_goal() - sound_air_agc_target()) / n
  sound_air_agc_up := sound_air_agc_up() + (sound_air_agc_up_goal() - sound_air_agc_up()) / n
  sound_air_agc_down := sound_air_agc_down() + (sound_air_agc_down_goal() - sound_air_agc_down()) / n
  sound_air_agc_threshold := sound_air_agc_threshold() + (sound_air_agc_threshold_goal() - sound_air_agc_threshold()) / n
  sound_air_eq_enabled := sound_air_eq_enabled() + (sound_air_eq_enabled_goal() - sound_air_eq_enabled()) / n
  sound_air_eq_bass_gain := sound_air_eq_bass_gain() + (sound_air_eq_bass_gain_goal() - sound_air_eq_bass_gain()) / n
  sound_air_eq_bass_frequency := sound_air_eq_bass_frequency() + (sound_air_eq_bass_frequency_goal() - sound_air_eq_bass_frequency()) / n
  sound_air_eq_bass_q := sound_air_eq_bass_q() + (sound_air_eq_bass_q_goal() - sound_air_eq_bass_q()) / n
  sound_air_eq_presence_gain := sound_air_eq_presence_gain() + (sound_air_eq_presence_gain_goal() - sound_air_eq_presence_gain()) / n
  sound_air_eq_presence_frequency := sound_air_eq_presence_frequency() + (sound_air_eq_presence_frequency_goal() - sound_air_eq_presence_frequency()) / n
  sound_air_eq_presence_q := sound_air_eq_presence_q() + (sound_air_eq_presence_q_goal() - sound_air_eq_presence_q()) / n
  sound_air_eq_treble_gain := sound_air_eq_treble_gain() + (sound_air_eq_treble_gain_goal() - sound_air_eq_treble_gain()) / n
  sound_air_eq_treble_frequency := sound_air_eq_treble_frequency() + (sound_air_eq_treble_frequency_goal() - sound_air_eq_treble_frequency()) / n
  sound_air_eq_treble_q := sound_air_eq_treble_q() + (sound_air_eq_treble_q_goal() - sound_air_eq_treble_q()) / n
  sound_air_multiband_enabled := sound_air_multiband_enabled() + (sound_air_multiband_enabled_goal() - sound_air_multiband_enabled()) / n
  sound_air_multiband_split_1 := sound_air_multiband_split_1() + (sound_air_multiband_split_1_goal() - sound_air_multiband_split_1()) / n
  sound_air_multiband_split_2 := sound_air_multiband_split_2() + (sound_air_multiband_split_2_goal() - sound_air_multiband_split_2()) / n
  sound_air_multiband_split_3 := sound_air_multiband_split_3() + (sound_air_multiband_split_3_goal() - sound_air_multiband_split_3()) / n
  sound_air_multiband_b1_threshold := sound_air_multiband_b1_threshold() + (sound_air_multiband_b1_threshold_goal() - sound_air_multiband_b1_threshold()) / n
  sound_air_multiband_b1_ratio := sound_air_multiband_b1_ratio() + (sound_air_multiband_b1_ratio_goal() - sound_air_multiband_b1_ratio()) / n
  sound_air_multiband_b1_gain := sound_air_multiband_b1_gain() + (sound_air_multiband_b1_gain_goal() - sound_air_multiband_b1_gain()) / n
  sound_air_multiband_b1_attack := sound_air_multiband_b1_attack() + (sound_air_multiband_b1_attack_goal() - sound_air_multiband_b1_attack()) / n
  sound_air_multiband_b1_release := sound_air_multiband_b1_release() + (sound_air_multiband_b1_release_goal() - sound_air_multiband_b1_release()) / n
  sound_air_multiband_b2_threshold := sound_air_multiband_b2_threshold() + (sound_air_multiband_b2_threshold_goal() - sound_air_multiband_b2_threshold()) / n
  sound_air_multiband_b2_ratio := sound_air_multiband_b2_ratio() + (sound_air_multiband_b2_ratio_goal() - sound_air_multiband_b2_ratio()) / n
  sound_air_multiband_b2_gain := sound_air_multiband_b2_gain() + (sound_air_multiband_b2_gain_goal() - sound_air_multiband_b2_gain()) / n
  sound_air_multiband_b2_attack := sound_air_multiband_b2_attack() + (sound_air_multiband_b2_attack_goal() - sound_air_multiband_b2_attack()) / n
  sound_air_multiband_b2_release := sound_air_multiband_b2_release() + (sound_air_multiband_b2_release_goal() - sound_air_multiband_b2_release()) / n
  sound_air_multiband_b3_threshold := sound_air_multiband_b3_threshold() + (sound_air_multiband_b3_threshold_goal() - sound_air_multiband_b3_threshold()) / n
  sound_air_multiband_b3_ratio := sound_air_multiband_b3_ratio() + (sound_air_multiband_b3_ratio_goal() - sound_air_multiband_b3_ratio()) / n
  sound_air_multiband_b3_gain := sound_air_multiband_b3_gain() + (sound_air_multiband_b3_gain_goal() - sound_air_multiband_b3_gain()) / n
  sound_air_multiband_b3_attack := sound_air_multiband_b3_attack() + (sound_air_multiband_b3_attack_goal() - sound_air_multiband_b3_attack()) / n
  sound_air_multiband_b3_release := sound_air_multiband_b3_release() + (sound_air_multiband_b3_release_goal() - sound_air_multiband_b3_release()) / n
  sound_air_multiband_b4_threshold := sound_air_multiband_b4_threshold() + (sound_air_multiband_b4_threshold_goal() - sound_air_multiband_b4_threshold()) / n
  sound_air_multiband_b4_ratio := sound_air_multiband_b4_ratio() + (sound_air_multiband_b4_ratio_goal() - sound_air_multiband_b4_ratio()) / n
  sound_air_multiband_b4_gain := sound_air_multiband_b4_gain() + (sound_air_multiband_b4_gain_goal() - sound_air_multiband_b4_gain()) / n
  sound_air_multiband_b4_attack := sound_air_multiband_b4_attack() + (sound_air_multiband_b4_attack_goal() - sound_air_multiband_b4_attack()) / n
  sound_air_multiband_b4_release := sound_air_multiband_b4_release() + (sound_air_multiband_b4_release_goal() - sound_air_multiband_b4_release()) / n
  sound_air_stereo_enabled := sound_air_stereo_enabled() + (sound_air_stereo_enabled_goal() - sound_air_stereo_enabled()) / n
  sound_air_stereo_width := sound_air_stereo_width() + (sound_air_stereo_width_goal() - sound_air_stereo_width()) / n
  sound_air_limiter_enabled := sound_air_limiter_enabled() + (sound_air_limiter_enabled_goal() - sound_air_limiter_enabled()) / n
  sound_air_limiter_ceiling := sound_air_limiter_ceiling() + (sound_air_limiter_ceiling_goal() - sound_air_limiter_ceiling()) / n
  sound_air_limiter_release := sound_air_limiter_release() + (sound_air_limiter_release_goal() - sound_air_limiter_release()) / n
  sound_air_limiter_attack := sound_air_limiter_attack() + (sound_air_limiter_attack_goal() - sound_air_limiter_attack()) / n
  sound_air_limiter_ratio := sound_air_limiter_ratio() + (sound_air_limiter_ratio_goal() - sound_air_limiter_ratio()) / n
  sound_air_mix := sound_air_mix() + (sound_air_mix_goal() - sound_air_mix()) / n
  sound_air_steps := sound_air_steps() - 1
end

def sound_ramp_draft() =
  n = float_of_int(sound_draft_steps())
  sound_draft_input_gain := sound_draft_input_gain() + (sound_draft_input_gain_goal() - sound_draft_input_gain()) / n
  sound_draft_highpass_enabled := sound_draft_highpass_enabled() + (sound_draft_highpass_enabled_goal() - sound_draft_highpass_enabled()) / n
  sound_draft_highpass_frequency := sound_draft_highpass_frequency() + (sound_draft_highpass_frequency_goal() - sound_draft_highpass_frequency()) / n
  sound_draft_agc_enabled := sound_draft_agc_enabled() + (sound_draft_agc_enabled_goal() - sound_draft_agc_enabled()) / n
  sound_draft_agc_target := sound_draft_agc_target() + (sound_draft_agc_target_goal() - sound_draft_agc_target()) / n
  sound_draft_agc_up := sound_draft_agc_up() + (sound_draft_agc_up_goal() - sound_draft_agc_up()) / n
  sound_draft_agc_down := sound_draft_agc_down() + (sound_draft_agc_down_goal() - sound_draft_agc_down()) / n
  sound_draft_agc_threshold := sound_draft_agc_threshold() + (sound_draft_agc_threshold_goal() - sound_draft_agc_threshold()) / n
  sound_draft_eq_enabled := sound_draft_eq_enabled() + (sound_draft_eq_enabled_goal() - sound_draft_eq_enabled()) / n
  sound_draft_eq_bass_gain := sound_draft_eq_bass_gain() + (sound_draft_eq_bass_gain_goal() - sound_draft_eq_bass_gain()) / n
  sound_draft_eq_bass_frequency := sound_draft_eq_bass_frequency() + (sound_draft_eq_bass_frequency_goal() - sound_draft_eq_bass_frequency()) / n
  sound_draft_eq_bass_q := sound_draft_eq_bass_q() + (sound_draft_eq_bass_q_goal() - sound_draft_eq_bass_q()) / n
  sound_draft_eq_presence_gain := sound_draft_eq_presence_gain() + (sound_draft_eq_presence_gain_goal() - sound_draft_eq_presence_gain()) / n
  sound_draft_eq_presence_frequency := sound_draft_eq_presence_frequency() + (sound_draft_eq_presence_frequency_goal() - sound_draft_eq_presence_frequency()) / n
  sound_draft_eq_presence_q := sound_draft_eq_presence_q() + (sound_draft_eq_presence_q_goal() - sound_draft_eq_presence_q()) / n
  sound_draft_eq_treble_gain := sound_draft_eq_treble_gain() + (sound_draft_eq_treble_gain_goal() - sound_draft_eq_treble_gain()) / n
  sound_draft_eq_treble_frequency := sound_draft_eq_treble_frequency() + (sound_draft_eq_treble_frequency_goal() - sound_draft_eq_treble_frequency()) / n
  sound_draft_eq_treble_q := sound_draft_eq_treble_q() + (sound_draft_eq_treble_q_goal() - sound_draft_eq_treble_q()) / n
  sound_draft_multiband_enabled := sound_draft_multiband_enabled() + (sound_draft_multiband_enabled_goal() - sound_draft_multiband_enabled()) / n
  sound_draft_multiband_split_1 := sound_draft_multiband_split_1() + (sound_draft_multiband_split_1_goal() - sound_draft_multiband_split_1()) / n
  sound_draft_multiband_split_2 := sound_draft_multiband_split_2() + (sound_draft_multiband_split_2_goal() - sound_draft_multiband_split_2()) / n
  sound_draft_multiband_split_3 := sound_draft_multiband_split_3() + (sound_draft_multiband_split_3_goal() - sound_draft_multiband_split_3()) / n
  sound_draft_multiband_b1_threshold := sound_draft_multiband_b1_threshold() + (sound_draft_multiband_b1_threshold_goal() - sound_draft_multiband_b1_threshold()) / n
  sound_draft_multiband_b1_ratio := sound_draft_multiband_b1_ratio() + (sound_draft_multiband_b1_ratio_goal() - sound_draft_multiband_b1_ratio()) / n
  sound_draft_multiband_b1_gain := sound_draft_multiband_b1_gain() + (sound_draft_multiband_b1_gain_goal() - sound_draft_multiband_b1_gain()) / n
  sound_draft_multiband_b1_attack := sound_draft_multiband_b1_attack() + (sound_draft_multiband_b1_attack_goal() - sound_draft_multiband_b1_attack()) / n
  sound_draft_multiband_b1_release := sound_draft_multiband_b1_release() + (sound_draft_multiband_b1_release_goal() - sound_draft_multiband_b1_release()) / n
  sound_draft_multiband_b2_threshold := sound_draft_multiband_b2_threshold() + (sound_draft_multiband_b2_threshold_goal() - sound_draft_multiband_b2_threshold()) / n
  sound_draft_multiband_b2_ratio := sound_draft_multiband_b2_ratio() + (sound_draft_multiband_b2_ratio_goal() - sound_draft_multiband_b2_ratio()) / n
  sound_draft_multiband_b2_gain := sound_draft_multiband_b2_gain() + (sound_draft_multiband_b2_gain_goal() - sound_draft_multiband_b2_gain()) / n
  sound_draft_multiband_b2_attack := sound_draft_multiband_b2_attack() + (sound_draft_multiband_b2_attack_goal() - sound_draft_multiband_b2_attack()) / n
  sound_draft_multiband_b2_release := sound_draft_multiband_b2_release() + (sound_draft_multiband_b2_release_goal() - sound_draft_multiband_b2_release()) / n
  sound_draft_multiband_b3_threshold := sound_draft_multiband_b3_threshold() + (sound_draft_multiband_b3_threshold_goal() - sound_draft_multiband_b3_threshold()) / n
  sound_draft_multiband_b3_ratio := sound_draft_multiband_b3_ratio() + (sound_draft_multiband_b3_ratio_goal() - sound_draft_multiband_b3_ratio()) / n
  sound_draft_multiband_b3_gain := sound_draft_multiband_b3_gain() + (sound_draft_multiband_b3_gain_goal() - sound_draft_multiband_b3_gain()) / n
  sound_draft_multiband_b3_attack := sound_draft_multiband_b3_attack() + (sound_draft_multiband_b3_attack_goal() - sound_draft_multiband_b3_attack()) / n
  sound_draft_multiband_b3_release := sound_draft_multiband_b3_release() + (sound_draft_multiband_b3_release_goal() - sound_draft_multiband_b3_release()) / n
  sound_draft_multiband_b4_threshold := sound_draft_multiband_b4_threshold() + (sound_draft_multiband_b4_threshold_goal() - sound_draft_multiband_b4_threshold()) / n
  sound_draft_multiband_b4_ratio := sound_draft_multiband_b4_ratio() + (sound_draft_multiband_b4_ratio_goal() - sound_draft_multiband_b4_ratio()) / n
  sound_draft_multiband_b4_gain := sound_draft_multiband_b4_gain() + (sound_draft_multiband_b4_gain_goal() - sound_draft_multiband_b4_gain()) / n
  sound_draft_multiband_b4_attack := sound_draft_multiband_b4_attack() + (sound_draft_multiband_b4_attack_goal() - sound_draft_multiband_b4_attack()) / n
  sound_draft_multiband_b4_release := sound_draft_multiband_b4_release() + (sound_draft_multiband_b4_release_goal() - sound_draft_multiband_b4_release()) / n
  sound_draft_stereo_enabled := sound_draft_stereo_enabled() + (sound_draft_stereo_enabled_goal() - sound_draft_stereo_enabled()) / n
  sound_draft_stereo_width := sound_draft_stereo_width() + (sound_draft_stereo_width_goal() - sound_draft_stereo_width()) / n
  sound_draft_limiter_enabled := sound_draft_limiter_enabled() + (sound_draft_limiter_enabled_goal() - sound_draft_limiter_enabled()) / n
  sound_draft_limiter_ceiling := sound_draft_limiter_ceiling() + (sound_draft_limiter_ceiling_goal() - sound_draft_limiter_ceiling()) / n
  sound_draft_limiter_release := sound_draft_limiter_release() + (sound_draft_limiter_release_goal() - sound_draft_limiter_release()) / n
  sound_draft_limiter_attack := sound_draft_limiter_attack() + (sound_draft_limiter_attack_goal() - sound_draft_limiter_attack()) / n
  sound_draft_limiter_ratio := sound_draft_limiter_ratio() + (sound_draft_limiter_ratio_goal() - sound_draft_limiter_ratio()) / n
  sound_draft_steps := sound_draft_steps() - 1
end

def sound_apply(text, immediate) =
  try
    let json.parse (payload : {
      on_air: [(string * float)] as json.object,
      draft: [(string * float)] as json.object,
      active: bool,
      ramp_ms: float,
      draft_ramp_ms: float,
      meter_window_ms: float,
      meter_hold_seconds: float,
      preview_idle_seconds: float
    }) = text
    bad = sound_invalid(payload.on_air) ^ sound_invalid(payload.draft)
    if bad != "" then
      "error Unbekannte Werte oder Werte außerhalb der Grenzen:" ^ bad
    else
      sound_air_input_gain_goal := sound_pick(payload.on_air, "input_gain", 0.)
      sound_draft_input_gain_goal := sound_pick(payload.draft, "input_gain", 0.)
      sound_air_highpass_enabled_goal := sound_pick(payload.on_air, "highpass_enabled", 1.)
      sound_draft_highpass_enabled_goal := sound_pick(payload.draft, "highpass_enabled", 1.)
      sound_air_highpass_frequency_goal := sound_pick(payload.on_air, "highpass_frequency", 40.)
      sound_draft_highpass_frequency_goal := sound_pick(payload.draft, "highpass_frequency", 40.)
      sound_air_agc_enabled_goal := sound_pick(payload.on_air, "agc_enabled", 1.)
      sound_draft_agc_enabled_goal := sound_pick(payload.draft, "agc_enabled", 1.)
      sound_air_agc_target_goal := sound_pick(payload.on_air, "agc_target", -16.)
      sound_draft_agc_target_goal := sound_pick(payload.draft, "agc_target", -16.)
      sound_air_agc_up_goal := sound_pick(payload.on_air, "agc_up", 10.)
      sound_draft_agc_up_goal := sound_pick(payload.draft, "agc_up", 10.)
      sound_air_agc_down_goal := sound_pick(payload.on_air, "agc_down", 1.)
      sound_draft_agc_down_goal := sound_pick(payload.draft, "agc_down", 1.)
      sound_air_agc_threshold_goal := sound_pick(payload.on_air, "agc_threshold", -40.)
      sound_draft_agc_threshold_goal := sound_pick(payload.draft, "agc_threshold", -40.)
      sound_air_eq_enabled_goal := sound_pick(payload.on_air, "eq_enabled", 0.)
      sound_draft_eq_enabled_goal := sound_pick(payload.draft, "eq_enabled", 0.)
      sound_air_eq_bass_gain_goal := sound_pick(payload.on_air, "eq_bass_gain", 0.)
      sound_draft_eq_bass_gain_goal := sound_pick(payload.draft, "eq_bass_gain", 0.)
      sound_air_eq_bass_frequency_goal := sound_pick(payload.on_air, "eq_bass_frequency", 80.)
      sound_draft_eq_bass_frequency_goal := sound_pick(payload.draft, "eq_bass_frequency", 80.)
      sound_air_eq_bass_q_goal := sound_pick(payload.on_air, "eq_bass_q", 0.7)
      sound_draft_eq_bass_q_goal := sound_pick(payload.draft, "eq_bass_q", 0.7)
      sound_air_eq_presence_gain_goal := sound_pick(payload.on_air, "eq_presence_gain", 0.)
      sound_draft_eq_presence_gain_goal := sound_pick(payload.draft, "eq_presence_gain", 0.)
      sound_air_eq_presence_frequency_goal := sound_pick(payload.on_air, "eq_presence_frequency", 3000.)
      sound_draft_eq_presence_frequency_goal := sound_pick(payload.draft, "eq_presence_frequency", 3000.)
      sound_air_eq_presence_q_goal := sound_pick(payload.on_air, "eq_presence_q", 1.)
      sound_draft_eq_presence_q_goal := sound_pick(payload.draft, "eq_presence_q", 1.)
      sound_air_eq_treble_gain_goal := sound_pick(payload.on_air, "eq_treble_gain", 0.)
      sound_draft_eq_treble_gain_goal := sound_pick(payload.draft, "eq_treble_gain", 0.)
      sound_air_eq_treble_frequency_goal := sound_pick(payload.on_air, "eq_treble_frequency", 10000.)
      sound_draft_eq_treble_frequency_goal := sound_pick(payload.draft, "eq_treble_frequency", 10000.)
      sound_air_eq_treble_q_goal := sound_pick(payload.on_air, "eq_treble_q", 0.7)
      sound_draft_eq_treble_q_goal := sound_pick(payload.draft, "eq_treble_q", 0.7)
      sound_air_multiband_enabled_goal := sound_pick(payload.on_air, "multiband_enabled", 1.)
      sound_draft_multiband_enabled_goal := sound_pick(payload.draft, "multiband_enabled", 1.)
      sound_air_multiband_split_1_goal := sound_pick(payload.on_air, "multiband_split_1", 150.)
      sound_draft_multiband_split_1_goal := sound_pick(payload.draft, "multiband_split_1", 150.)
      sound_air_multiband_split_2_goal := sound_pick(payload.on_air, "multiband_split_2", 800.)
      sound_draft_multiband_split_2_goal := sound_pick(payload.draft, "multiband_split_2", 800.)
      sound_air_multiband_split_3_goal := sound_pick(payload.on_air, "multiband_split_3", 4000.)
      sound_draft_multiband_split_3_goal := sound_pick(payload.draft, "multiband_split_3", 4000.)
      sound_air_multiband_b1_threshold_goal := sound_pick(payload.on_air, "multiband_b1_threshold", -20.)
      sound_draft_multiband_b1_threshold_goal := sound_pick(payload.draft, "multiband_b1_threshold", -20.)
      sound_air_multiband_b1_ratio_goal := sound_pick(payload.on_air, "multiband_b1_ratio", 2.5)
      sound_draft_multiband_b1_ratio_goal := sound_pick(payload.draft, "multiband_b1_ratio", 2.5)
      sound_air_multiband_b1_gain_goal := sound_pick(payload.on_air, "multiband_b1_gain", 0.)
      sound_draft_multiband_b1_gain_goal := sound_pick(payload.draft, "multiband_b1_gain", 0.)
      sound_air_multiband_b1_attack_goal := sound_pick(payload.on_air, "multiband_b1_attack", 30.)
      sound_draft_multiband_b1_attack_goal := sound_pick(payload.draft, "multiband_b1_attack", 30.)
      sound_air_multiband_b1_release_goal := sound_pick(payload.on_air, "multiband_b1_release", 300.)
      sound_draft_multiband_b1_release_goal := sound_pick(payload.draft, "multiband_b1_release", 300.)
      sound_air_multiband_b2_threshold_goal := sound_pick(payload.on_air, "multiband_b2_threshold", -20.)
      sound_draft_multiband_b2_threshold_goal := sound_pick(payload.draft, "multiband_b2_threshold", -20.)
      sound_air_multiband_b2_ratio_goal := sound_pick(payload.on_air, "multiband_b2_ratio", 2.)
      sound_draft_multiband_b2_ratio_goal := sound_pick(payload.draft, "multiband_b2_ratio", 2.)
      sound_air_multiband_b2_gain_goal := sound_pick(payload.on_air, "multiband_b2_gain", 0.)
      sound_draft_multiband_b2_gain_goal := sound_pick(payload.draft, "multiband_b2_gain", 0.)
      sound_air_multiband_b2_attack_goal := sound_pick(payload.on_air, "multiband_b2_attack", 20.)
      sound_draft_multiband_b2_attack_goal := sound_pick(payload.draft, "multiband_b2_attack", 20.)
      sound_air_multiband_b2_release_goal := sound_pick(payload.on_air, "multiband_b2_release", 200.)
      sound_draft_multiband_b2_release_goal := sound_pick(payload.draft, "multiband_b2_release", 200.)
      sound_air_multiband_b3_threshold_goal := sound_pick(payload.on_air, "multiband_b3_threshold", -20.)
      sound_draft_multiband_b3_threshold_goal := sound_pick(payload.draft, "multiband_b3_threshold", -20.)
      sound_air_multiband_b3_ratio_goal := sound_pick(payload.on_air, "multiband_b3_ratio", 2.)
      sound_draft_multiband_b3_ratio_goal := sound_pick(payload.draft, "multiband_b3_ratio", 2.)
      sound_air_multiband_b3_gain_goal := sound_pick(payload.on_air, "multiband_b3_gain", 0.)
      sound_draft_multiband_b3_gain_goal := sound_pick(payload.draft, "multiband_b3_gain", 0.)
      sound_air_multiband_b3_attack_goal := sound_pick(payload.on_air, "multiband_b3_attack", 10.)
      sound_draft_multiband_b3_attack_goal := sound_pick(payload.draft, "multiband_b3_attack", 10.)
      sound_air_multiband_b3_release_goal := sound_pick(payload.on_air, "multiband_b3_release", 150.)
      sound_draft_multiband_b3_release_goal := sound_pick(payload.draft, "multiband_b3_release", 150.)
      sound_air_multiband_b4_threshold_goal := sound_pick(payload.on_air, "multiband_b4_threshold", -22.)
      sound_draft_multiband_b4_threshold_goal := sound_pick(payload.draft, "multiband_b4_threshold", -22.)
      sound_air_multiband_b4_ratio_goal := sound_pick(payload.on_air, "multiband_b4_ratio", 2.5)
      sound_draft_multiband_b4_ratio_goal := sound_pick(payload.draft, "multiband_b4_ratio", 2.5)
      sound_air_multiband_b4_gain_goal := sound_pick(payload.on_air, "multiband_b4_gain", 0.)
      sound_draft_multiband_b4_gain_goal := sound_pick(payload.draft, "multiband_b4_gain", 0.)
      sound_air_multiband_b4_attack_goal := sound_pick(payload.on_air, "multiband_b4_attack", 5.)
      sound_draft_multiband_b4_attack_goal := sound_pick(payload.draft, "multiband_b4_attack", 5.)
      sound_air_multiband_b4_release_goal := sound_pick(payload.on_air, "multiband_b4_release", 100.)
      sound_draft_multiband_b4_release_goal := sound_pick(payload.draft, "multiband_b4_release", 100.)
      sound_air_stereo_enabled_goal := sound_pick(payload.on_air, "stereo_enabled", 0.)
      sound_draft_stereo_enabled_goal := sound_pick(payload.draft, "stereo_enabled", 0.)
      sound_air_stereo_width_goal := sound_pick(payload.on_air, "stereo_width", 0.)
      sound_draft_stereo_width_goal := sound_pick(payload.draft, "stereo_width", 0.)
      sound_air_limiter_enabled_goal := sound_pick(payload.on_air, "limiter_enabled", 1.)
      sound_draft_limiter_enabled_goal := sound_pick(payload.draft, "limiter_enabled", 1.)
      sound_air_limiter_ceiling_goal := sound_pick(payload.on_air, "limiter_ceiling", -1.5)
      sound_draft_limiter_ceiling_goal := sound_pick(payload.draft, "limiter_ceiling", -1.5)
      sound_air_limiter_release_goal := sound_pick(payload.on_air, "limiter_release", 50.)
      sound_draft_limiter_release_goal := sound_pick(payload.draft, "limiter_release", 50.)
      sound_air_limiter_attack_goal := sound_pick(payload.on_air, "limiter_attack", 1.)
      sound_draft_limiter_attack_goal := sound_pick(payload.draft, "limiter_attack", 1.)
      sound_air_limiter_ratio_goal := sound_pick(payload.on_air, "limiter_ratio", 20.)
      sound_draft_limiter_ratio_goal := sound_pick(payload.draft, "limiter_ratio", 20.)
      sound_air_mix_goal := if payload.active then 1. else 0. end
      sound_ramp_ms := max(0., payload.ramp_ms)
      sound_draft_ramp_ms := max(0., payload.draft_ramp_ms)
      sound_meter_window := max(0.1, payload.meter_window_ms / 1000.)
      sound_meter_hold := max(1., payload.meter_hold_seconds)
      sound_preview_idle := max(1., payload.preview_idle_seconds)
      sound_air_steps := if immediate then 1 else sound_steps(sound_ramp_ms()) end
      sound_draft_steps := if immediate then 1 else sound_steps(sound_draft_ramp_ms()) end
      if immediate then
        sound_ramp_air()
        sound_ramp_draft()
      end
      "ok"
    end
  catch err do
    "error " ^ error.message(err)
  end
end

if sound_file != "" and file.exists(sound_file) then
  sound_loaded = sound_apply(file.contents(sound_file), true)
  if sound_loaded != "ok" then
    log.important(label="klang", "Die Klangwerte aus #{sound_file} gelten nicht (#{sound_loaded}). Bis die Steuerung neue schickt, gelten die Vorgaben.")
  end
end

# Auf Sendung: Die Kette rechnet nur, solange ihr Anteil über 0 liegt. Bei 0 geht die Quelle unverändert durch.
sound_air_input = compress(id="sendung_eingang", threshold={0.}, ratio={1.}, pre_gain={sound_air_input_gain()}, main)
# Jeder Schalter einer Stufe ist ein Wert zwischen 0 und 1, den die Rampe weich führt. Aus heißt: Die Stufe lässt das
# Signal unverändert durch. Eine Quelle, die zwei Zweige speisen, rechnet Liquidsoap 2.4.7 zweimal; die Schalter
# wirken deshalb über die Werte der Stufe selbst. Der Trittschallfilter rückt ausgeschaltet auf 1 Hz und lässt alles
# Hörbare unverändert.
sound_air_highpass = filter.iir.eq.high(id="sendung_trittschall", frequency={1. + sound_air_highpass_enabled() * (sound_air_highpass_frequency() - 1.)}, q={0.7071}, sound_air_input)
# Regelverstärker nach dem Muster von normalize aus der Bibliothek: Er führt die Verstärkung langsam so, dass die
# Lautheit hinter Equalizer und Mehrband-Kompressor das Ziel erreicht. Was diese Stufen an Pegel nehmen oder geben,
# gleicht er damit mit aus. Unter der Schwelle (gemessen am Eingang, etwa bei Stille) hält er die Verstärkung. Die
# Verstärkung setzt compress mit Verhältnis 1, damit keine weitere Hülle entsteht.
sound_air_agc_meter = lufs(id="sendung_regelmessung", sound_air_highpass)
sound_air_agc_gain = ref(1.)
sound_air_agc_output = ref(0.)
def sound_air_agc_update() =
  if sound_air_agc_enabled() < 0.5 then
    sound_air_agc_gain := 1.
  else
    level = lin_of_dB(sound_air_agc_meter.lufs())
    measured = sound_air_agc_output()
    target = lin_of_dB(sound_air_agc_target())
    if level >= lin_of_dB(sound_air_agc_threshold()) and measured > 0. then
      speed = if measured <= target then sound_air_agc_up() else sound_air_agc_down() end
      step = 1. - exp(0. - sound_frame / speed)
      gain = sound_air_agc_gain() + step * (sound_air_agc_gain() * target / measured - sound_air_agc_gain())
      sound_air_agc_gain := max(sound_agc_gain_min, min(sound_agc_gain_max, gain))
    end
  end
end
sound_air_agc_meter.on_frame(synchronous=true, sound_air_agc_update)
sound_air_agc = compress(id="sendung_regelverstaerker", threshold={0.}, ratio={1.}, pre_gain={dB_of_lin(sound_air_agc_gain())}, sound_air_agc_meter)
sound_air_bass = filter.iir.eq.peak(id="sendung_bass", frequency={sound_air_eq_bass_frequency()}, gain={sound_air_eq_enabled() * sound_air_eq_bass_gain()}, q={sound_air_eq_bass_q()}, sound_air_agc)
sound_air_presence = filter.iir.eq.peak(id="sendung_praesenz", frequency={sound_air_eq_presence_frequency()}, gain={sound_air_eq_enabled() * sound_air_eq_presence_gain()}, q={sound_air_eq_presence_q()}, sound_air_bass)
sound_air_treble = filter.iir.eq.peak(id="sendung_hoehen", frequency={sound_air_eq_treble_frequency()}, gain={sound_air_eq_enabled() * sound_air_eq_treble_gain()}, q={sound_air_eq_treble_q()}, sound_air_presence)
# Mehrband-Kompressor nach dem Muster von compress.multiband: Frequenzweiche, ein compress je Band, Summe.
sound_air_bands = add(id="sendung_baender", normalize=false, [
  compress(id="sendung_band1", attack={sound_air_multiband_b1_attack()}, release={sound_air_multiband_b1_release()}, ratio={sound_air_multiband_b1_ratio()}, threshold={sound_air_multiband_b1_threshold()}, gain={sound_air_multiband_b1_gain()}, filter.iir.eq.low_high(low=0., high={sound_air_multiband_split_1()}, sound_air_treble)),
  compress(id="sendung_band2", attack={sound_air_multiband_b2_attack()}, release={sound_air_multiband_b2_release()}, ratio={sound_air_multiband_b2_ratio()}, threshold={sound_air_multiband_b2_threshold()}, gain={sound_air_multiband_b2_gain()}, filter.iir.eq.low_high(low={sound_air_multiband_split_1()}, high={sound_air_multiband_split_2()}, sound_air_treble)),
  compress(id="sendung_band3", attack={sound_air_multiband_b3_attack()}, release={sound_air_multiband_b3_release()}, ratio={sound_air_multiband_b3_ratio()}, threshold={sound_air_multiband_b3_threshold()}, gain={sound_air_multiband_b3_gain()}, filter.iir.eq.low_high(low={sound_air_multiband_split_2()}, high={sound_air_multiband_split_3()}, sound_air_treble)),
  compress(id="sendung_band4", attack={sound_air_multiband_b4_attack()}, release={sound_air_multiband_b4_release()}, ratio={sound_air_multiband_b4_ratio()}, threshold={sound_air_multiband_b4_threshold()}, gain={sound_air_multiband_b4_gain()}, filter.iir.eq.low_high(low={sound_air_multiband_split_3()}, high=infinity, sound_air_treble))
])
# add mit Gewichten rechnet in Liquidsoap 2.4.7 auf dem Puffer seiner Quellen. Eine Quelle, die noch weitere Abnehmer
# hat, bekommt deshalb eine eigene Kopie (add ohne Gewichte), sonst hören die anderen sie gedämpft oder stumm.
sound_air_multiband = add(id="sendung_mehrband", normalize=false, weights=[{1. - sound_air_multiband_enabled()}, {sound_air_multiband_enabled()}], [add(id="sendung_hoehen_kopie", normalize=false, [sound_air_treble]), sound_air_bands])
# Lautheit vor dem Begrenzer für den Regelverstärker. NaN oder Stille ergeben 0 und halten die Verstärkung.
sound_air_level = lufs(id="sendung_ausgangsmessung", sound_air_multiband)
def sound_air_level_update() =
  value = lin_of_dB(sound_air_level.lufs())
  sound_air_agc_output := if value > 0. then value else 0. end
end
sound_air_level.on_frame(synchronous=true, sound_air_level_update)
sound_air_limiter = compress(
  id="sendung_begrenzer",
  threshold={sound_air_limiter_ceiling()},
  ratio={sound_air_limiter_ratio()},
  attack={sound_air_limiter_attack()},
  release={sound_air_limiter_release()},
  wet={sound_air_limiter_enabled()},
  sound_air_level
)
# Stereobreite als Mitte/Seite-Rechnung: links' = (1 + b/2)·links − b/2·rechts, rechts entsprechend, mit b = Breite.
# Bei 0 bleibt das Signal unverändert, Mono bleibt Mono. stereo.width aus Liquidsoap 2.4.7 senkt dagegen schon bei
# Breite 0 den Pegel (Mono um 10,7 dB) und löscht Mono bei größerer Breite fast aus. Die Rechnung kostet so viel wie
# die halbe Kette und läuft deshalb nur, solange die Breite wirkt; beim Umschalten ist sie neutral, es knackt nicht.
sound_air_width_gain = {sound_air_stereo_enabled() * sound_air_stereo_width() / 2.}
sound_air_width = switch(id="sendung_breite_an", track_sensitive=false, [
  ({sound_air_width_gain() != 0.}, add(id="sendung_breite", normalize=false, weights=[{1. + sound_air_width_gain()}, {0. - sound_air_width_gain()}], [add(id="sendung_begrenzer_kopie", normalize=false, [sound_air_limiter]), swap(null, sound_air_limiter)])),
  ({true}, sound_air_limiter)
])
# Der Clipper arbeitet auf der Audiospur, die erst am Ende wieder zur Quelle wird. Er fängt an der Obergrenze ab, was
# der Begrenzer ohne Vorausschau durchlässt, und macht NaN zu Stille.
sound_air_tracks = source.tracks(sound_air_width)
sound_air_audio = track.audio.amplify({1. / lin_of_dB(sound_air_limiter_ceiling())}, sound_air_tracks.audio)
sound_air_audio = track.audio.clip(sound_air_audio)
sound_air_audio = track.audio.amplify({lin_of_dB(sound_air_limiter_ceiling())}, sound_air_audio)
sound_air_chain = source(id="sendung_kette", sound_air_tracks.{audio=sound_air_audio})

# add(weights=…) liefert in Liquidsoap 2.4.7 Stille, sobald ein Zweig eine delay_line enthält. Die Kette hat keine.
# Gewichte rechnen auf dem Puffer der Quelle: main bekommt je Mischung eine eigene Kopie, sonst verstummt main für
# alle weiteren Abnehmer (gemessen: Mit laufendem Vorhören war die Sendung stumm).
air = add(
  id="klang_sendung",
  normalize=false,
  weights=[{sound_air_mix()}, {1. - sound_air_mix()}],
  [switch(id="klang_sendung_an", track_sensitive=false, [({sound_air_mix() > 0.}, sound_air_chain)]), add(id="klang_sendung_quelle", normalize=false, [main])]
)

# Vorhören mit dem Entwurf. „original“ und „processed“ blenden zwischen Quelle und Entwurf um.
sound_draft_input = compress(id="vorhoeren_eingang", threshold={0.}, ratio={1.}, pre_gain={sound_draft_input_gain()}, main)
# Jeder Schalter einer Stufe ist ein Wert zwischen 0 und 1, den die Rampe weich führt. Aus heißt: Die Stufe lässt das
# Signal unverändert durch. Eine Quelle, die zwei Zweige speisen, rechnet Liquidsoap 2.4.7 zweimal; die Schalter
# wirken deshalb über die Werte der Stufe selbst. Der Trittschallfilter rückt ausgeschaltet auf 1 Hz und lässt alles
# Hörbare unverändert.
sound_draft_highpass = filter.iir.eq.high(id="vorhoeren_trittschall", frequency={1. + sound_draft_highpass_enabled() * (sound_draft_highpass_frequency() - 1.)}, q={0.7071}, sound_draft_input)
# Regelverstärker nach dem Muster von normalize aus der Bibliothek: Er führt die Verstärkung langsam so, dass die
# Lautheit hinter Equalizer und Mehrband-Kompressor das Ziel erreicht. Was diese Stufen an Pegel nehmen oder geben,
# gleicht er damit mit aus. Unter der Schwelle (gemessen am Eingang, etwa bei Stille) hält er die Verstärkung. Die
# Verstärkung setzt compress mit Verhältnis 1, damit keine weitere Hülle entsteht.
sound_draft_agc_meter = lufs(id="vorhoeren_regelmessung", sound_draft_highpass)
sound_draft_agc_gain = ref(1.)
sound_draft_agc_output = ref(0.)
def sound_draft_agc_update() =
  if sound_draft_agc_enabled() < 0.5 then
    sound_draft_agc_gain := 1.
  else
    level = lin_of_dB(sound_draft_agc_meter.lufs())
    measured = sound_draft_agc_output()
    target = lin_of_dB(sound_draft_agc_target())
    if level >= lin_of_dB(sound_draft_agc_threshold()) and measured > 0. then
      speed = if measured <= target then sound_draft_agc_up() else sound_draft_agc_down() end
      step = 1. - exp(0. - sound_frame / speed)
      gain = sound_draft_agc_gain() + step * (sound_draft_agc_gain() * target / measured - sound_draft_agc_gain())
      sound_draft_agc_gain := max(sound_agc_gain_min, min(sound_agc_gain_max, gain))
    end
  end
end
sound_draft_agc_meter.on_frame(synchronous=true, sound_draft_agc_update)
sound_draft_agc = compress(id="vorhoeren_regelverstaerker", threshold={0.}, ratio={1.}, pre_gain={dB_of_lin(sound_draft_agc_gain())}, sound_draft_agc_meter)
sound_draft_bass = filter.iir.eq.peak(id="vorhoeren_bass", frequency={sound_draft_eq_bass_frequency()}, gain={sound_draft_eq_enabled() * sound_draft_eq_bass_gain()}, q={sound_draft_eq_bass_q()}, sound_draft_agc)
sound_draft_presence = filter.iir.eq.peak(id="vorhoeren_praesenz", frequency={sound_draft_eq_presence_frequency()}, gain={sound_draft_eq_enabled() * sound_draft_eq_presence_gain()}, q={sound_draft_eq_presence_q()}, sound_draft_bass)
sound_draft_treble = filter.iir.eq.peak(id="vorhoeren_hoehen", frequency={sound_draft_eq_treble_frequency()}, gain={sound_draft_eq_enabled() * sound_draft_eq_treble_gain()}, q={sound_draft_eq_treble_q()}, sound_draft_presence)
# Mehrband-Kompressor nach dem Muster von compress.multiband: Frequenzweiche, ein compress je Band, Summe.
sound_draft_bands = add(id="vorhoeren_baender", normalize=false, [
  compress(id="vorhoeren_band1", attack={sound_draft_multiband_b1_attack()}, release={sound_draft_multiband_b1_release()}, ratio={sound_draft_multiband_b1_ratio()}, threshold={sound_draft_multiband_b1_threshold()}, gain={sound_draft_multiband_b1_gain()}, filter.iir.eq.low_high(low=0., high={sound_draft_multiband_split_1()}, sound_draft_treble)),
  compress(id="vorhoeren_band2", attack={sound_draft_multiband_b2_attack()}, release={sound_draft_multiband_b2_release()}, ratio={sound_draft_multiband_b2_ratio()}, threshold={sound_draft_multiband_b2_threshold()}, gain={sound_draft_multiband_b2_gain()}, filter.iir.eq.low_high(low={sound_draft_multiband_split_1()}, high={sound_draft_multiband_split_2()}, sound_draft_treble)),
  compress(id="vorhoeren_band3", attack={sound_draft_multiband_b3_attack()}, release={sound_draft_multiband_b3_release()}, ratio={sound_draft_multiband_b3_ratio()}, threshold={sound_draft_multiband_b3_threshold()}, gain={sound_draft_multiband_b3_gain()}, filter.iir.eq.low_high(low={sound_draft_multiband_split_2()}, high={sound_draft_multiband_split_3()}, sound_draft_treble)),
  compress(id="vorhoeren_band4", attack={sound_draft_multiband_b4_attack()}, release={sound_draft_multiband_b4_release()}, ratio={sound_draft_multiband_b4_ratio()}, threshold={sound_draft_multiband_b4_threshold()}, gain={sound_draft_multiband_b4_gain()}, filter.iir.eq.low_high(low={sound_draft_multiband_split_3()}, high=infinity, sound_draft_treble))
])
# add mit Gewichten rechnet in Liquidsoap 2.4.7 auf dem Puffer seiner Quellen. Eine Quelle, die noch weitere Abnehmer
# hat, bekommt deshalb eine eigene Kopie (add ohne Gewichte), sonst hören die anderen sie gedämpft oder stumm.
sound_draft_multiband = add(id="vorhoeren_mehrband", normalize=false, weights=[{1. - sound_draft_multiband_enabled()}, {sound_draft_multiband_enabled()}], [add(id="vorhoeren_hoehen_kopie", normalize=false, [sound_draft_treble]), sound_draft_bands])
# Lautheit vor dem Begrenzer für den Regelverstärker. NaN oder Stille ergeben 0 und halten die Verstärkung.
sound_draft_level = lufs(id="vorhoeren_ausgangsmessung", sound_draft_multiband)
def sound_draft_level_update() =
  value = lin_of_dB(sound_draft_level.lufs())
  sound_draft_agc_output := if value > 0. then value else 0. end
end
sound_draft_level.on_frame(synchronous=true, sound_draft_level_update)
sound_draft_limiter = compress(
  id="vorhoeren_begrenzer",
  threshold={sound_draft_limiter_ceiling()},
  ratio={sound_draft_limiter_ratio()},
  attack={sound_draft_limiter_attack()},
  release={sound_draft_limiter_release()},
  wet={sound_draft_limiter_enabled()},
  sound_draft_level
)
# Stereobreite als Mitte/Seite-Rechnung: links' = (1 + b/2)·links − b/2·rechts, rechts entsprechend, mit b = Breite.
# Bei 0 bleibt das Signal unverändert, Mono bleibt Mono. stereo.width aus Liquidsoap 2.4.7 senkt dagegen schon bei
# Breite 0 den Pegel (Mono um 10,7 dB) und löscht Mono bei größerer Breite fast aus. Die Rechnung kostet so viel wie
# die halbe Kette und läuft deshalb nur, solange die Breite wirkt; beim Umschalten ist sie neutral, es knackt nicht.
sound_draft_width_gain = {sound_draft_stereo_enabled() * sound_draft_stereo_width() / 2.}
sound_draft_width = switch(id="vorhoeren_breite_an", track_sensitive=false, [
  ({sound_draft_width_gain() != 0.}, add(id="vorhoeren_breite", normalize=false, weights=[{1. + sound_draft_width_gain()}, {0. - sound_draft_width_gain()}], [add(id="vorhoeren_begrenzer_kopie", normalize=false, [sound_draft_limiter]), swap(null, sound_draft_limiter)])),
  ({true}, sound_draft_limiter)
])
# Der Clipper arbeitet auf der Audiospur, die erst am Ende wieder zur Quelle wird. Er fängt an der Obergrenze ab, was
# der Begrenzer ohne Vorausschau durchlässt, und macht NaN zu Stille.
sound_draft_tracks = source.tracks(sound_draft_width)
sound_draft_audio = track.audio.amplify({1. / lin_of_dB(sound_draft_limiter_ceiling())}, sound_draft_tracks.audio)
sound_draft_audio = track.audio.clip(sound_draft_audio)
sound_draft_audio = track.audio.amplify({lin_of_dB(sound_draft_limiter_ceiling())}, sound_draft_audio)
sound_draft_chain = source(id="vorhoeren_kette", sound_draft_tracks.{audio=sound_draft_audio})

sound_preview = add(
  id="klang_vorhoeren",
  normalize=false,
  weights=[{sound_preview_mix()}, {1. - sound_preview_mix()}],
  [sound_draft_chain, add(id="klang_vorhoeren_quelle", normalize=false, [main])]
)

# Vorhör-Stream: nur im internen Netz, Anmeldung mit dem Token aus CONTROL_TOKEN. Er öffnet seinen Port erst mit
# „sound.preview start“ und schließt ihn wieder, wenn eine Weile niemand zuhört.
sound_preview_token = environment.get(default="", "CONTROL_TOKEN")
def sound_preview_auth(~address, _, password) =
  ignore(address)
  sound_preview_token != "" and password == sound_preview_token
end
sound_preview_output = output.harbor(
  %mp3(bitrate=192),
  id="vorhoeren",
  mount="preview",
  port=28130,
  auth=sound_preview_auth,
  start=false,
  fallible=true,
  on_connect=fun (_) -> begin
    sound_preview_clients := sound_preview_clients() + 1
    sound_preview_seen := time()
  end,
  on_disconnect=fun (_) -> begin
    sound_preview_clients := max(0, sound_preview_clients() - 1)
    sound_preview_seen := time()
  end,
  switch(id="vorhoeren_an", track_sensitive=false, [({sound_preview_running()}, sound_preview)])
)

# Pegelmessung auf eigenen Zweigen. Sie läuft nach jeder Abfrage für sound_meter_hold Sekunden und ruht danach.
sound_meter_input_lufs = lufs(id="klang_eingang", main)
sound_meter_input = peak(id="klang_eingang_spitze", duration={sound_meter_window()}, sound_meter_input_lufs)
output.dummy(id="klang_messung_eingang", fallible=true, switch(track_sensitive=false, [({sound_meters_on()}, sound_meter_input)]))
sound_meter_air_lufs = lufs(id="klang_sendung_lautheit", air)
sound_meter_air = peak(id="klang_sendung_spitze", duration={sound_meter_window()}, sound_meter_air_lufs)
output.dummy(id="klang_messung_sendung", fallible=true, switch(track_sensitive=false, [({sound_meters_on()}, sound_meter_air)]))
sound_meter_preview_lufs = lufs(id="klang_vorhoeren_lautheit", sound_preview)
sound_meter_preview = peak(id="klang_vorhoeren_spitze", duration={sound_meter_window()}, sound_meter_preview_lufs)
output.dummy(id="klang_messung_vorhoeren", fallible=true, switch(track_sensitive=false, [({sound_meters_on() and sound_preview_running()}, sound_meter_preview)]))

def sound_preview_stop() =
  sound_preview_running := false
  sound_preview_output.stop()
end

thread.run(every=0.05, fun () -> begin
  if sound_air_steps() > 0 then sound_ramp_air() end
  if sound_draft_steps() > 0 then sound_ramp_draft() end
  if sound_preview_mix_steps() > 0 then
    sound_preview_mix := sound_preview_mix() + (sound_preview_mix_goal() - sound_preview_mix()) / float_of_int(sound_preview_mix_steps())
    sound_preview_mix_steps := sound_preview_mix_steps() - 1
  end
  if sound_preview_running() and sound_preview_clients() == 0 and time() - sound_preview_seen() > sound_preview_idle() then
    log.important(label="klang", "Vorhören beendet: Seit #{sound_preview_idle()} Sekunden hört niemand zu.")
    sound_preview_stop()
  end
end)

def sound_db(x) =
  if x > -200. and x < 200. then (x:float?) else null end
end

def sound_gain_db(x) =
  if x > 0. then sound_db(dB_of_lin(x)) else null end
end

server.register(namespace="sound", description="Setzt Klangwerte als JSON.", usage="apply <json>", "apply", fun (text) -> sound_apply(text, false))

server.register(namespace="sound", description="Messwerte als JSON. Jede Abfrage hält die Messung wach.", "meters", fun (_) -> begin
  if not sound_meters_on() then sound_meters_since := time() end
  sound_meters_seen := time()
  air_on = sound_air_mix() > 0.
  preview_on = sound_preview_running()
  json.stringify(compact=true, {
    measuring_seconds=time() - sound_meters_since(),
    input={momentary=sound_db(sound_meter_input_lufs.lufs_momentary()), short=sound_db(sound_meter_input_lufs.lufs()), peak=sound_gain_db(sound_meter_input.peak())},
    air={processed=sound_air_mix(), momentary=sound_db(sound_meter_air_lufs.lufs_momentary()), short=sound_db(sound_meter_air_lufs.lufs()), peak=sound_gain_db(sound_meter_air.peak()), agc_gain=if air_on then sound_gain_db(sound_air_agc_gain()) else null end, limiter_gain=if air_on then sound_db(sound_air_limiter.gain()) else null end},
    preview={active=preview_on, clients=sound_preview_clients(), processed=sound_preview_mix_goal() > 0.5, momentary=if preview_on then sound_db(sound_meter_preview_lufs.lufs_momentary()) else null end, short=if preview_on then sound_db(sound_meter_preview_lufs.lufs()) else null end, peak=if preview_on then sound_gain_db(sound_meter_preview.peak()) else null end, agc_gain=if preview_on then sound_gain_db(sound_draft_agc_gain()) else null end, limiter_gain=if preview_on then sound_db(sound_draft_limiter.gain()) else null end}
  })
end)

server.register(namespace="sound", description="Vorhör-Stream steuern.", usage="preview start|stop|status|original|processed", "preview", fun (action) -> begin
  if action == "start" then
    sound_preview_seen := time()
    sound_preview_running := true
    if not sound_preview_output.is_started() then sound_preview_output.start() end
  elsif action == "stop" then
    sound_preview_stop()
  elsif action == "original" or action == "processed" then
    sound_preview_mix_goal := if action == "processed" then 1. else 0. end
    sound_preview_mix_steps := sound_steps(sound_draft_ramp_ms())
  end
  if action == "start" or action == "stop" or action == "status" or action == "original" or action == "processed" then
    json.stringify(compact=true, {active=sound_preview_running(), clients=sound_preview_clients(), processed=sound_preview_mix_goal() > 0.5})
  else
    "error Unbekannte Aktion #{action}. Erlaubt sind start, stop, status, original und processed."
  end
end)

# Für den durchgereichten Zweig wird der Ersatz in Format und Bitrate der Quelle kodiert. Er bekommt eine eigene
# Instanz, weil der Encoder einen eigenen Takt führt und eine Quelle nur zu einem Takt gehören kann.
fallback_encoded = ffmpeg.encode.audio(
  %ffmpeg(%audio(codec="libmp3lame", b="112k", ar=44100, ac=2)),
  # Der Puffer verbindet die beiden Takte: Die Reservequelle gehört zum Takt der Sendung und gibt es nur einmal.
  fallback(id="ersatz_mit_reserve", track_sensitive=false, [buffer(id="reserve_puffer", reserve_program), make_fallback("-durchleitung")])
)
passthrough = switch(id="durchleitung", track_sensitive=false, [({program.is_ready()}, live), ({true}, fallback_encoded)])
# Der Encoder des Ersatzes läuft bei jedem Takt des Senders mit (Takt „audio.producer“, passiv), auch während die
# Durchleitung die Quelle spielt. Holt dann niemand seine Daten ab, sammelt Liquidsoap 2.4.7 sie im Speicher: gemessen
# etwa 2 MB und 0,75 Prozentpunkte eines Kerns je Minute, nach zwei Stunden 570 MB und 92 % eines Kerns, danach bricht
# die Quelle ab. Dieser Abnehmer holt den Ersatz in genau dieser Zeit ab und verwirft ihn. Fällt die Quelle aus,
# übernimmt die Durchleitung den Ersatz, und der Abnehmer ruht.
output.dummy(id="ersatz_ablauf", fallible=true, switch(id="ersatz_ablauf_an", track_sensitive=false, [({program.is_ready()}, fallback_encoded)]))

# Stream /reserve/aac-low: HE-AAC v2 48 kbps.
output.icecast(
  %fdkaac(channels=2, samplerate=44100, bitrate=48, aot="mpeg4_he_aac_v2", afterburner=true, transmux="adts"),
  id="reserve_aac_low",
  host=icecast_host,
  port=icecast_port,
  password=icecast_password,
  mount="/reserve/aac-low",
  name="Reservesender",
  description="HE-AAC v2 48 kbps",
  format="audio/aac",
  send_icy_metadata=true,
  air
)

# Stream /reserve/aac-high: AAC-LC 128 kbps.
output.icecast(
  %fdkaac(channels=2, samplerate=44100, bitrate=128, aot="mpeg4_aac_lc", afterburner=true, transmux="adts"),
  id="reserve_aac_high",
  host=icecast_host,
  port=icecast_port,
  password=icecast_password,
  mount="/reserve/aac-high",
  name="Reservesender",
  description="AAC-LC 128 kbps",
  format="audio/aac",
  send_icy_metadata=true,
  air
)

# Stream /reserve/mp3: MP3 112 kbps, unverändert durchgereicht.
output.icecast(
  %ffmpeg(format="mp3", %audio.copy),
  id="reserve_mp3",
  host=icecast_host,
  port=icecast_port,
  password=icecast_password,
  mount="/reserve/mp3",
  name="Reservesender",
  description="MP3 112 kbps",
  format="audio/mpeg",
  send_icy_metadata=true,
  passthrough
)

