# Klangbearbeitung je Sender – Entwurf

Stand: 16.12.2026 · Auftrag des Betreibers: „Dann nehmen wir erstmal die eingebauten Tools und machen die im UI
verfügbar, möglichst in Echtzeit“, Variante B (Vorhören, dann übernehmen), Umschalten planbar nach Zeit, nach der
ruhigsten Zeit und für den Moment, in dem niemand zuhört.

## Kurz erklärt

Jeder Sender kann seinen Klang in der Weboberfläche einstellen: Pegel, Trittschallfilter, Regelverstärker,
Equalizer, Mehrband-Kompressor, Stereobreite und Begrenzer. Die Werkzeuge stammen aus Liquidsoap, das ohnehin jeden
Sender kodiert. Wer einstellt, hört über einen eigenen Vorhör-Stream mit, vergleicht Original und Bearbeitung und
übernimmt den Klang dann auf Sendung. Alle Regler wirken sofort, ohne Neustart. Nur bei Sendern, die MP3 unverändert
durchreichen, startet das Ein- und Ausschalten den Sender einmal neu; diesen Moment kann der Sender planen.

## Anlass und Zweck

- Die Messung vom 16.12.2026 zeigt bei Radio Lübeck ein UKW-bearbeitetes Signal mit Spitzen bis −0,1 dBTP und bei
  wismar.fm 5 dB ungenutzte Reserve. Sender brauchen ein Werkzeug, um Lautheit und Spitzen für den Stream sauber
  einzustellen.
- Die Plattform soll SaaS-tauglich werden; Kunden richten ihren Sender selbst ein. Klangbearbeitung zum Selbsteinstellen
  ist dabei ein Merkmal, das die Plattform von einem reinen Icecast-Hoster abhebt.
- Stereo Tool bleibt eine spätere Erweiterung (Lizenz je Sender, Baustein fehlt im Encoder-Bau).

## Ziele

1. Sender-Admins stellen den Klang ihres Senders selbst ein, im Rahmen fester Grenzen je Regler.
2. Jede Änderung eines Reglers ist im Vorhör-Stream sofort hörbar, ohne Neustart und ohne Einfluss auf die Sendung.
3. „Auf Sendung übernehmen“ setzt die Werte live auf alle Streams und Weitergaben; die Hörer bleiben verbunden.
   Gain-Sprünge gleiten über eine einstellbare Rampe.
4. Lautheit (LUFS), Spitzenpegel, Arbeit des Regelverstärkers und des Begrenzers sind live zu sehen, für Eingang,
   Sendung und Vorhören.
5. Muss ein Sender für das Umschalten neu starten, plant der Sender den Moment: sofort, zu einer Uhrzeit, zur
   voraussichtlich ruhigsten Zeit in einem Zeitfenster oder sobald niemand zuhört, mit Frist und Verhalten bei
   Fristende.

## Nicht-Ziele (vorerst)

- Stereo Tool, master_me und andere Plugins (LV2/LADSPA). Der Aufbau lässt Platz dafür.
- Declipper und Reparatur bereits verzerrter Quellen.
- Klang je Stream: Alle Streams und Weitergaben eines Senders bekommen denselben bearbeiteten Klang.
- Eigene Voreinstellungen der Sender speichern. Es gibt feste Voreinstellungen der Plattform und „Eigene Werte“.
- Lautheitsangleichung beim A/B-Vergleich. Die Anzeigen zeigen die Lautheit beider Seiten.

## Anti-Ziele

- Die Bearbeitung hält den Takt eines Senders an oder lässt Hörer abbrechen. Ein hängender Vorhör-Hörer, ein
  abgestürzter Agent oder ein Fehler im Befehl lassen die Sendung unberührt.
- Der Vorhör-Stream ist öffentlich erreichbar.
- Ein ausgefallener Messwert erscheint als „0 Hörer“ oder „−120 LUFS“ und löst eine geplante Umstellung aus.
- Ein Regler lässt sich über die Schnittstelle außerhalb seiner Grenzen setzen.

## Rahmenbedingungen

- Ein Liquidsoap-Prozess je Sender, gesteuert vom encoder-agent (Bestand). Der Agent holt die Skripte alle
  `AGENT_SYNC_INTERVAL` und startet einen Sender neu, wenn sich der Hash seines Skripts ändert.
- Liquidsoap 2.4.7 im Encoder-Bau mit `compress`, `filter.iir.eq.*`, `lufs`, `peak`, `add`, `switch` und den
  Spuroperatoren `track.audio.amplify`, `track.audio.clip` sowie `swap`. Alle Reglerwerte dieser
  Operatoren sind Getter und lassen sich zur Laufzeit ändern (geprüft am 16.12.2026 im Abbild).
- `compress` mit Vorausschau (`lookahead`) liefert in 2.4.7 bei rund drei von vier Instanzen von Anfang an NaN, und
  der Zweig bleibt danach stumm (gemessen am 16.12.2026: 44 von 60 Instanzen, ohne Vorausschau 0 von 60). Die Kette
  nutzt deshalb nirgends `lookahead`. Der Begrenzer ist ein schneller `compress` im Spitzenmodus, dahinter ein
  Clipper an der Obergrenze, wie in Sendeketten üblich.
- Liquidsoap 2.4.7 rechnet jede Hülle aus `amplify`, `clip`, `stereo.width`, `normalize` oder `compress.multiband`
  doppelt; gestapelt verdoppeln sich die Kosten mit jeder Stufe (gemessen am 16.12.2026: 10 gestapelte `amplify`
  5 % eines Kerns, 14 Stufen 79 %). Die Kette nutzt deshalb `compress`, `filter.iir.eq.*`, `lufs` und `add` direkt,
  setzt Verstärkungen über `compress` mit Verhältnis 1 und bündelt den Clipper als Spuroperator
  (`track.audio.*`) in einer einzigen Hülle am Ende.
- `stereo.width` und `track.audio.stereo.width` senken in 2.4.7 schon bei Breite 0 den Pegel (Mono-Inhalt um 10,7 dB,
  unkorreliertes Rauschen um 5,3 dB) und löschen Mono bei Breite 0,5 fast aus (−26 dB, gemessen am 16.12.2026). Die
  Breite ist deshalb eine Mitte/Seite-Rechnung über `add` mit Gewichten aus Signal und `swap`: links' =
  (1 + b/2)·links − b/2·rechts. Bei 0 bleibt das Signal unverändert, Mono bleibt Mono.
- Eine Quelle, die zwei Zweige speisen (etwa `add([s, swap(null, s)])` oder `add([filter(s), s])`), kostet in 2.4.7
  spürbar mehr: Die Breite über `swap` hob die Kette von 9 % auf 20 % eines Kerns, ein Umgehungszweig am
  Trittschallfilter um weitere 9 Punkte (gemessen am 16.12.2026). In der CI fiel der Sender dadurch mit Vorhören
  hinter den Takt („Latency is too high“), die Mounts hungerten aus. Die Schalter wirken deshalb über die Werte der
  Stufe selbst: Trittschallfilter auf 1 Hz, Equalizer über die Verstärkung der Filter, Mehrband über Gewichte,
  Begrenzer über `wet`, Regelverstärker über die Verstärkung 1. Die Breite rechnet hinter einem `switch` nur, solange
  sie wirkt. Gemessen danach: Klang an 9 %, mit Breite 13 %, mit Vorhören 19 % eines Kerns. Ein Test prüft, dass
  jeder Schalter in beiden Ketten vorkommt; der Integrationslauf prüft, dass der Sender mit Klang und Vorhören nicht
  hinter den Takt fällt.
- Der Regelverstärker misst die Lautheit hinter Equalizer und Mehrband-Kompressor und führt die Verstärkung so, dass
  dort das Ziel erreicht wird. Was diese Stufen an Pegel nehmen, gleicht er mit aus (gemessen: Eingang −6 LUFS,
  Ziel −14 LUFS, Ausgang −14,0 LUFS). Reicht der Regelbereich `sound.agc_range_db` nicht, bleibt der Ausgang darunter. Gemessen mit Rauschen als Quelle: Klang aus 1 %, Klang an 8 %,
  mit Pegelmessung 10 %, mit laufendem Vorhören 40 % eines Kerns.
- `add(weights=…)` rechnet in 2.4.7 auf dem Puffer seiner Quellen: Gewicht 0 macht die Quelle für alle weiteren
  Abnehmer stumm (gemessen am 16.12.2026: Mit laufendem Vorhören war die Sendung stumm, −91 dB, die Eingangsmessung
  leer). `compress`, `filter.iir.eq.*` und `add` ohne Gewichte lassen ihre Quelle unverändert. Jede Quelle, die eine
  Mischung mit Gewichten speist und noch andere Abnehmer hat, bekommt deshalb eine eigene Kopie über
  `add(normalize=false, [quelle])`. Der Integrationslauf prüft Messung und Ton der Sendung bei laufendem Vorhören.
- `add(weights=…)` liefert in 2.4.7 Stille, sobald ein Zweig eine `delay_line` enthält (so `normalize`). Die Kette
  enthält keine; der Regelverstärker folgt dem Muster von `normalize`, setzt die Verstärkung aber mit `compress`.
- `compress` auf digitaler Stille liefert NaN, und Rechnen mit NaN kostet viel Rechenzeit. Der Clipper am Ende macht
  daraus Stille.
- Was hinter einem `switch` mit falscher Bedingung liegt, rechnet nicht (geprüft: 1 % statt 24 %). Ein gestoppter
  Ausgang zieht seinen Zweig dagegen zum Teil weiter (7 %), ein `buffer` voll. Kette auf Sendung, Vorhören und
  Pegelmessung stehen deshalb je hinter einem `switch`: Die Kette rechnet nur bei Klang an, das Vorhören nur bei
  laufendem Vorhör-Stream, die Messung nur nach einer Abfrage (`sound.meter_hold_seconds`).
- Icecast ist über den Origin-Host öffentlich und listet alle Mounts in `status-json.xsl`. Der Vorhör-Stream läuft
  deshalb über `output.harbor` im Encoder-Container auf einem unveröffentlichten Port.
- Nichts fest im Code: Regler, Grenzen und Voreinstellungen stehen an einer Stelle (`SoundParameters`), Zeiten und
  Abstände sind Einstellungen der Plattform.

## Ansätze

| Ansatz | Was er bedeutet | Ergebnis |
|---|---|---|
| A: direkt auf Sendung | Jeder Regler wirkt sofort für alle Hörer | schnell gebaut, ein Fehlgriff ist für alle hörbar |
| **B: vorhören, dann übernehmen** | eigener Vorhör-Zweig mit Entwurfswerten, „Auf Sendung übernehmen“ setzt sie live | **gewählt vom Betreiber**: Sender stellen selbst ein, ein Fehlgriff bleibt im eigenen Kopfhörer |

Für den Weg der Werte in den laufenden Prozess (Entscheidung von Claude):

| Weg | Ergebnis |
|---|---|
| Werte im Skript | jede Änderung ändert den Hash und startet den Sender neu: verworfen |
| Liquidsoap fragt control regelmäßig | eine Anfrage je Sender und Sekunde an PHP, träge: verworfen |
| **control → Agent (HTTP) → Liquidsoap (Unix-Socket, `server.register`)** | **gewählt**: sofort, kein offener Port, der Agent kennt die Prozesse |

## Aufbau

### Signalweg im Skript eines Senders

```
Quelle ─► dekodieren ─► Ersatz-Umschaltung (main) ─┬─► Kette „Sendung“ ──► Umschalter an/aus ─► Streams, Weitergaben
                                                    │                         ▲ (Rampe)
                                                    │                         └─ main (unbearbeitet)
                                                    └─► Kette „Vorhören“ ─► A/B ─► output.harbor (nur bei Bedarf)
                                                                              ▲
                                                                              └─ main (Original)
```

- Die Kette ist ein Twig-Makro (`templates/encoder/_sound.liq.twig`) und entsteht zweimal: „sendung“ mit den Werten
  auf Sendung, „vorhoeren“ mit dem Entwurf. Jeder Wert hat je Seite ein Ref für den aktuellen Wert und eines für das
  Ziel; die Operatoren lesen ihre Werte in jedem Frame aus dem Ref.
- Stufen der Kette, jede mit eigenem Schalter, der live wirkt:
  1. Eingangspegel (`compress` mit Verhältnis 1 und `pre_gain`)
  2. Trittschallfilter (`filter.iir.eq.high`)
  3. Regelverstärker nach dem Muster von `normalize`: `lufs` misst, ein `on_frame` führt die Verstärkung mit den
     Zeiten `agc_up`/`agc_down` zum Ziel, `compress` mit Verhältnis 1 setzt sie
  4. Equalizer: Bass, Präsenz, Höhen (`filter.iir.eq.peak`)
  5. Mehrband-Kompressor mit vier Bändern nach dem Muster von `compress.multiband`: `filter.iir.eq.low_high`, ein
     `compress` je Band, `add`, Anteil über `add(weights=…)`
  6. Begrenzer (`compress` mit Ratio 20, Attack 1 ms, Spitzenmodus)
  7. Stereobreite und Clipper an der Obergrenze als Spuroperatoren in einer Hülle
- Messpunkte auf eigenen Zweigen hinter einem `switch`: `lufs` und `peak` am Eingang (main), auf Sendung und im
  Vorhören; Verstärkung des Regelverstärkers aus seinem Ref, Arbeit des Begrenzers aus `gain()`. Der Befehl liefert
  Werte in dB, Nicht-Zahlen und −∞ als `null`, dazu `measuring_seconds` seit Beginn der Messung (unter 3 s ist der
  Kurzzeitwert noch nicht voll).
- Der Umschalter an/aus ist ein `add` mit zwei Gewichten, die über die Rampe gleiten: bearbeitet und unbearbeitet.
  Bei Gewicht 0 kommt `main` unverändert durch, und die Kette ruht hinter ihrem `switch`.
- Schalter einer Stufe setzt control in neutrale Werte um (Pegel 0 dB, `wet` 0, Breite 0, Trittschall 5 Hz).
  Liquidsoap bekommt eine flache Liste von Zahlen. Jede Änderung startet eine Rampe mit fester Schrittzahl
  (`ramp_ms` ÷ `sound.ramp_step_ms`); jeder Schritt legt ein gleiches Stück des Restwegs zurück, nach der letzten
  Stufe steht der Wert genau auf dem Ziel. Der Entwurf gleitet mit `draft_ramp_ms`.
- **Durchleitung:** Ist die Bearbeitung an, reicht kein Stream die Quelle mehr unverändert durch. Bei Sendern mit
  durchgereichten Streams oder Weitergaben ändert das Umschalten das Skript und startet den Sender einmal neu. Bei
  allen anderen Sendern bleibt das Skript gleich, und das Umschalten wirkt live.
- **Vorhören:** `output.harbor` mit MP3 (`sound.preview_bitrate`), Mount `preview`, Port = Harbor-Port des Senders
  + `ENCODER_PREVIEW_PORT_OFFSET` (Vorgabe 10000, im Container, nicht veröffentlicht). Anmeldung mit dem Token aus
  `CONTROL_TOKEN`. Start mit `sound.preview start <sekunden>`; ohne Lebenszeichen innerhalb dieser Sekunden stoppt
  Liquidsoap den Ausgang selbst. Umschalter Original/Bearbeitet mit kurzer Überblendung.

### Steuerbefehle im Liquidsoap-Prozess

Unix-Socket unter dem Pfad aus der Umgebungsvariablen `ENCODER_CONTROL_SOCKET` (setzt der Agent je Prozess).

| Befehl | Wirkung | Antwort |
|---|---|---|
| `sound.apply <json>` | setzt `on_air`, `draft`, `active`, `ramp_ms`, `draft_ramp_ms`, `meter_window_ms`, `meter_hold_seconds`, `preview_idle_seconds`; unbekannte oder ungültige Werte lehnt Liquidsoap mit `error …` ab | `ok` |
| `sound.meters` | Messwerte als JSON; jede Abfrage hält die Messung für `meter_hold_seconds` wach | JSON |
| `sound.preview start` / `stop` / `status` / `original` / `processed` | Vorhör-Ausgang; ohne Hörer endet er nach `preview_idle_seconds` | JSON mit `active`, `clients`, `processed` |

Beim Start liest das Skript die Werte aus `ENCODER_SOUND_FILE` (JSON, schreibt der Agent vor dem Start). Fehlt die
Datei oder ein Wert, gelten die Vorgaben aus `SoundParameters`, die beim Erzeugen des Skripts eingesetzt werden.

### encoder-agent

- Die Skriptliste von control trägt je Sender zusätzlich `sound` (`active`, `on_air`, `draft`). Das Feld zählt nicht
  zum Hash.
- Vor jedem Start schreibt der Agent `<AGENT_SCRIPT_DIR>/<sender>.sound.json`. Ändert sich `sound` beim Abgleich,
  schreibt er die Datei neu und schickt `sound.apply` an den laufenden Prozess. So holt der Abgleich jede verpasste
  Änderung nach.
- Neue Schnittstelle, Anmeldung `Authorization: Bearer <CONTROL_TOKEN>`:
  - `PUT /stations/{slug}/sound` – Werte sofort setzen (Datei und Prozess)
  - `GET /stations/{slug}/sound/meters` – Messwerte
  - `POST /stations/{slug}/sound/preview` – `{action}` mit `start`, `stop`, `status`, `original` oder `processed`
- Fehler als `{"error": {"code", "message"}}` mit deutschem Satz: Token fehlt oder falsch (401), Sender unbekannt
  (404), Prozess läuft gerade nicht (409), Befehl abgelehnt oder Anfrage ungültig (422), Socket antwortet nicht (502).
- Socket und Datei liegen neben dem Skript (`<sender>.sock`, `<sender>.sound.json`). `AGENT_SOCKET_TIMEOUT`
  (Vorgabe 2 s, 1–30 s) begrenzt das Warten auf eine Antwort.

### control

**Daten**

- `stations.sound_enabled`: Bearbeitung auf Sendung an. Die Spalte sitzt am Sender, weil sie Durchleitung und
  Skript bestimmt.
- `station_sounds` (eine Zeile je Sender, angelegt beim ersten Speichern): `on_air` (JSON), `draft` (JSON),
  `preset` (Name der Voreinstellung des Entwurfs oder `custom`), `updated_at`, `updated_by`.
- `sound_switch_plans`: `station`, `target_enabled`, `mode` (`now`, `at`, `quietest`, `no_listeners`), `run_at`,
  `window_start`, `window_end`, `on_deadline` (`run`, `cancel`), `early_when_empty`, `status` (`pending`, `done`,
  `cancelled`, `expired`), `zero_since`, `created_by`, `created_at`, `executed_at`, `listeners_at_execution`,
  `outcome`. Höchstens ein offener Plan je Sender; ein neuer Plan ersetzt den alten mit Eintrag im Audit.
- `listener_samples`: `station`, `sampled_at`, `listeners` (Summe aller Streams). Der LivePoller legt alle
  `planning.sample_interval_minutes` einen Wert ab, ältere als `planning.history_days` löscht er.

**Regler und Voreinstellungen** stehen in `App\Sound\Application\SoundParameters`: Schlüssel, Stufe, Bezeichnung,
Einheit, Grenzen, Schrittweite, Vorgabe, Hinweis. Daraus entstehen die Prüfung der Schnittstelle, die Vorgaben im
Skript und die Regler der Oberfläche. Fehlt ein Wert in gespeicherten Daten, gilt die Vorgabe.

| Stufe | Regler (Vorgabe) |
|---|---|
| Eingang | Pegel dB (0) |
| Trittschallfilter | an (ja), Frequenz Hz (40) |
| Regelverstärker | an (ja), Ziel LUFS (−16), Tempo hoch s (10), Tempo runter s (1), Schwelle dB (−40) |
| Equalizer | an (nein), Bass dB (0) bei Hz (80), Präsenz dB (0) bei Hz (3000), Höhen dB (0) bei Hz (10000) |
| Mehrband | an (ja), Übergänge Hz (150, 800, 4000), je Band Schwelle dB, Ratio, Gain dB, Attack ms, Release ms |
| Stereobreite | an (nein), Breite (0) |
| Begrenzer | an (ja), Obergrenze dB (−1,5), Release ms (50) |

Voreinstellungen: „Nur Begrenzer“ (für fertig bearbeitete Signale wie UKW-Zuspiel), „Sanft“, „Radio“, „Kräftig“.

**Schnittstelle** (Rechte: Team liest, Sender-Admin und Betreiber ändern)

| Methode und Pfad | Zweck |
|---|---|
| `GET /api/stations/{slug}/sound` | Regler, Voreinstellungen, Zustand, Entwurf, Plan, ob das Umschalten neu startet |
| `PUT /api/stations/{slug}/sound/draft` | Entwurf setzen (Werte oder Voreinstellung), geht sofort an den Vorhör-Zweig |
| `POST /api/stations/{slug}/sound/apply` | Entwurf auf Sendung, live |
| `POST /api/stations/{slug}/sound/discard` | Entwurf auf den Stand der Sendung zurück |
| `POST /api/stations/{slug}/sound/switch` | Bearbeitung ein- oder ausschalten, sofort oder geplant |
| `DELETE /api/stations/{slug}/sound/plan` | geplantes Umschalten abbrechen |
| `GET /api/stations/{slug}/sound/plan/suggestion` | ruhigste Zeit in einem Fenster mit erwarteter Hörerzahl |
| `GET /api/stations/{slug}/sound/meters` | Messwerte |
| `POST /api/stations/{slug}/sound/preview` | Vorhören starten, Lebenszeichen, stoppen, Original/Bearbeitet |
| `GET /api/stations/{slug}/sound/preview/stream` | Vorhör-Audio, von control aus dem Encoder durchgereicht, höchstens `sound.preview_max_seconds` |

Gespeichert wird immer zuerst in der Datenbank, danach geht der Wert an den Agent. Ist der Agent nicht erreichbar,
bleibt der Wert gespeichert, und die Antwort sagt, dass er mit dem nächsten Abgleich gilt.

**Planen**

- `now`: sofort.
- `at`: zu einem Zeitpunkt innerhalb `planning.max_window_hours`.
- `quietest`: im Fenster `[window_start, window_end]` der Zeitpunkt mit der kleinsten erwarteten Hörerzahl. Erwartet
  wird der Mittelwert der Proben zur selben Uhrzeit (± halber Probenabstand), an Wochentagen gleichen Namens, sobald
  mindestens `planning.min_history_days` solcher Tage vorliegen, sonst über alle Tage. Ohne Verlauf gibt es keinen
  Vorschlag, und die Oberfläche bietet „sobald niemand zuhört“ an. Mit `early_when_empty` (Vorgabe ja) läuft die
  Umstellung früher, sobald niemand zuhört.
- `no_listeners`: sobald die Summe der Hörer mindestens `planning.idle_seconds` lang 0 ist. Am Fristende je nach
  `on_deadline`: trotzdem umschalten oder verwerfen.
- „Niemand hört zu“ gilt nur bei frischen Live-Daten (jünger als zwei Abfrageabstände). Fehlen die Daten, wartet der
  Plan.
- Ein Taktgeber im Worker prüft offene Pläne alle `planning.check_interval_seconds`. Ausführen heißt: `enabled`
  setzen, Werte an den Agent schicken, Plan abschließen mit Hörerzahl, Audit-Eintrag. Ist der Zielzustand schon
  erreicht, schließt der Plan mit diesem Hinweis.

**Einstellungen**

| Schlüssel | Vorgabe | Grenzen | Wirkung |
|---|---|---|---|
| `sound.meter_interval_ms` | 1000 | 250–5000 | Abstand, in dem die Oberfläche Messwerte holt |
| `sound.draft_debounce_ms` | 150 | 0–2000 | Wartezeit nach einer Reglerbewegung, bevor der Entwurf gesendet wird |
| `sound.apply_ramp_ms` | 500 | 0–5000 | Dauer, über die neue Werte auf Sendung gleiten |
| `sound.draft_ramp_ms` | 100 | 0–2000 | Dauer, über die der Vorhör-Stream neuen Entwurfswerten folgt |
| `sound.ramp_step_ms` | 50 | 10–200 | Schrittweite der Rampe im Encoder (Neustart aller Encoder) |
| `sound.meter_hold_seconds` | 10 | 2–120 | so lange misst der Encoder nach der letzten Abfrage weiter |
| `sound.preview_idle_seconds` | 60 | 15–600 | Vorhören endet ohne Lebenszeichen nach dieser Zeit |
| `sound.preview_max_seconds` | 1800 | 60–7200 | längste Dauer eines Vorhör-Abrufs über control |
| `sound.preview_bitrate` | 192 | 64–320 | Bitrate des Vorhör-Streams (kbps) |
| `sound.agc_range_db` | 12 | 3–24 | größte Anhebung und Absenkung des Regelverstärkers |
| `sound.agent_timeout_ms` | 2000 | 200–10000 | Wartezeit auf den encoder-agent |
| `planning.sample_interval_minutes` | 5 | 1–60 | Abstand der Hörerproben für die Planung |
| `planning.history_days` | 28 | 7–365 | wie lange Hörerproben bleiben |
| `planning.min_history_days` | 3 | 1–52 | so viele gleiche Wochentage braucht die Vorhersage je Wochentag |
| `planning.idle_seconds` | 60 | 0–3600 | so lange muss niemand zuhören, bevor „sobald niemand zuhört“ greift |
| `planning.max_window_hours` | 168 | 1–720 | längstes Zeitfenster eines Plans |
| `planning.check_interval_seconds` | 15 | 5–300 | Abstand der Prüfung offener Pläne |

Für das Ausrollen kommt `ENCODER_PREVIEW_PORT_OFFSET` dazu (Vorgabe 10000, Ergebnis höchstens 65535).

### Oberfläche

Neuer Reiter „Klang“ nach „Streams“.

```
KLANG
┌ Zustand ─────────────────────────────────────────────────────────────────────────┐
│ ● Bearbeitung an · Voreinstellung „Radio“ · zuletzt übernommen 14:02 von Erika    │
│ [Ausschalten …]        Geplant: Ausschalten, sobald niemand zuhört (bis Do 06:00) [Abbrechen] │
└──────────────────────────────────────────────────────────────────────────────────┘
┌ Pegel live ─────────────────────────┐ ┌ Vorhören ─────────────────────────────────┐
│           Eingang  Sendung  Vorhören │ │ [▶ Vorhören]   ( Original | Bearbeitet )   │
│ Lautheit  −17,2    −14,1    −14,3    │ │ Der Entwurf weicht von der Sendung ab.     │
│ Spitze    −3,0     −1,6     −1,5 dB  │ │ [Auf Sendung übernehmen]  [Verwerfen]      │
│ Regelverstärker +3,1 dB · Begrenzer −0,8 dB │ └────────────────────────────────────────────┘
└──────────────────────────────────────┘
Voreinstellung [Radio ▾]
▸ Eingang · ▸ Trittschallfilter · ▸ Regelverstärker · ▸ Equalizer · ▸ Mehrband · ▸ Stereobreite · ▸ Begrenzer
  (je Stufe Schalter und Regler mit Zahlenfeld, Einheit und Hinweis; Attack und Release unter „Feinheiten“)
```

- Regler senden den Entwurf nach `sound.draft_debounce_ms`; der Vorhör-Stream folgt sofort.
- „Auf Sendung übernehmen“ fragt nach mit der Hörerzahl („42 Hörer hören die Änderung sofort“).
- Umschalten öffnet einen Dialog: sofort, zu einer Uhrzeit, zur ruhigsten Zeit (mit Vorschlag und erwarteter
  Hörerzahl), sobald niemand zuhört (mit Frist und Verhalten bei Fristende). Er nennt, ob der Sender dabei neu
  startet.
- Das Team sieht Zustand, Werte und Anzeigen; Regler und Knöpfe sind für das Team gesperrt.
- Anzeigen holen Werte nur, solange der Reiter offen und sichtbar ist. Fällt der Encoder aus, zeigen sie „keine
  Messwerte“ mit Grund.

## Fehlerfälle

| Fall | Verhalten |
|---|---|
| Agent nicht erreichbar | Werte gespeichert, Hinweis „gilt mit dem nächsten Abgleich“; Anzeigen sagen, dass der Encoder nicht antwortet |
| Prozess startet gerade neu | Agent 409; die Werte kommen über die Datei beim Start an |
| Ungültiger Wert | control 422 mit Feld, Grenze und Einheit; Liquidsoap prüft ein zweites Mal und lehnt mit `error` ab |
| Vorhör-Hörer hängt | `output.harbor` trennt ihn; Sendung unberührt |
| Live-Daten veraltet | geplante Umstellung „sobald niemand zuhört“ wartet |
| Kein Hörerverlauf | kein Vorschlag für die ruhigste Zeit, Oberfläche bietet „sobald niemand zuhört“ an |

## Prüfungen

- PHP gegen PostgreSQL: Grenzen und Rückfall auf Vorgaben, Rechte je Rolle, Skript mit Kette und ohne Durchleitung,
  Hash unabhängig von den Werten, Skriptliste mit `sound`, Planer (Vorhersage mit anderen Einstellungswerten, ohne
  Verlauf, Gleichstand), Ausführung je Modus samt Frist und veralteten Live-Daten, Proben und Löschen.
- Rust: Anmeldung, Datei vor dem Start, Push bei Änderung, Socket-Protokoll gegen einen Test-Socket, Fehlercodes.
- Encoder im Lauf: Skript mit Kette läuft, `sound.apply` ändert Messwerte, Vorhören nur mit Token, Sendung ohne
  Aussetzer während Vorhören und Übernahme.
- Vitest: Reglerentwurf mit Verzögerung, Übernehmen mit Rückfrage, Planungsdialog je Modus, Team nur lesend,
  Anzeigen enden beim Verlassen.

## Dem Builder überlassen

- Werte der Voreinstellungen, Rampenform, Darstellung der Anzeigen.
- Ob die Rampe in Liquidsoap oder im Agent läuft.
- Namen der Liquidsoap-Bezeichner und Aufteilung der PHP-Klassen.
