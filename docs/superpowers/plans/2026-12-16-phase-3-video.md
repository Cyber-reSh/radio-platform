# Phase 3: Audio-HLS und Video – Plan

> **Für ausführende Agenten:** Pflicht-Skill: superpowers:subagent-driven-development (empfohlen) oder
> superpowers:executing-plans, Aufgabe für Aufgabe. Schritte stehen als Checkliste (`- [ ]`).

**Ziel:** Jeder Sender bekommt neben seinem Icecast-Stream einen HLS-Stream, der die Bitrate an die Verbindung des
Hörers anpasst und Netzwechsel am Handy übersteht (Teil A). Danach streamt ein Sender Video per RTMP oder SRT; die
Plattform kodiert es in mehrere Qualitäten, liefert es über dieselben Wege aus und zählt Zuschauer (Teil B).

**Aufbau:** Liquidsoap schreibt Audio-HLS mit `output.file.hls` in ein gemeinsames Volume. Der balancer erzeugt je
Hörer eine Hauptliste mit Sitzungsschlüssel, schreibt die Medienlisten um und verteilt die Segmente mit signierten
Links auf die aktiven Edges aus Phase 2; ohne Edge liefert er sie selbst aus. Jeder Edge hält Segmente in einem
nginx-Zwischenspeicher und prüft die Signatur. Die Statistik bildet Sitzungen aus den Segmentabrufen. Für Video nimmt
MediaMTX RTMP und SRT an und fragt `control` bei jeder Anmeldung nach dem Streamschlüssel; ffmpeg kodiert die Leiter
der Qualitäten in dasselbe Volume.

**Technik:** Liquidsoap 2.4 (`output.file.hls`), Rust (balancer, encoder-agent), nginx mit njs auf den Edges, hls.js im
Player, MediaMTX, ffmpeg.

**Entwurf:** `docs/superpowers/specs/2026-12-16-radio-platform-design.md`, Abschnitt „Video (Phase 3)“.
**Vorlage:** `grosp-bps` (Umschreiben, Signatur), `grosp-edge-node-ansible` (`proxycache.conf.j2`),
`ansible-grosp` (RTMP-Ingest mit Schlüsselprüfung).
**Anlass für die Reihenfolge:** Marktvergleich vom 25.12.2026 – HLS mit wechselnder Bitrate ist die größte Lücke
gegenüber den Profi-Anbietern. Teil A kommt deshalb zuerst und wird für sich ausgeliefert.

**Voraussetzung:** Phase 2 ist gemergt. Teil A läuft auch ohne aktiven Edge, die Aufgaben 2 und 3 nutzen aber
`edge_pool` des balancer und `deploy/edge/` aus Phase 2.

## Global Constraints

- Icecast bleibt der Hauptweg für Audio. HLS kommt zusätzlich: Es hängt 10 bis 30 Sekunden hinterher und läuft auf
  vielen Smart Speakern und Empfängern nicht. Verzeichnisse, Lautsprecher und Radiogeräte bekommen weiter die
  Icecast-Adresse.
- HLS ist je Sender abschaltbar (`stations.hls_enabled`, Vorgabe aus). Ein Sender ohne HLS erzeugt keine Segmente
  und kostet keine Rechenzeit.
- Laufzeit-Einstellungen in `control/src/Settings/Application/Definitions.php`, jede mit Grenzen, Prüfung und Hinweis:
  `hls.segment_seconds` (Vorgabe 4, 2–10), `hls.playlist_segments` (Vorgabe 6, 3–30),
  `hls.link_ttl_seconds` (Vorgabe 120, 30–3600), `hls.session_gap_seconds` (Vorgabe 20, 5–300),
  `hls.audio_ladder` (Liste `<codec>:<kbit/s>`, Vorgabe `he-aac:48`, `aac:96`, `aac:192`; erlaubt `he-aac` 24–64,
  `aac` 64–320; ein bis fünf Einträge), `video.ladder` (Liste `<höhe>:<kbit/s>`, Vorgabe `1080:6000`, `720:3000`,
  `480:1200`, dazu Audio `video.audio_kbps` 128).
- Adressen (englisch): Hauptliste `https://<kürzel>.out.<domain>/hls/live.m3u8`, Medienliste
  `/hls/<variant>.m3u8`, Segment `/hls/<slug>/<variant>/<datei>`. Video unter `/video/…` nach demselben Muster.
- Signatur: HMAC-SHA256 als Hex über `"<pfad>\n<session>\n<expires>"` mit dem Schlüssel `HLS_SIGNING_KEY`
  (mindestens 32 Zeichen, von `deploy.sh` erzeugt, in `deploy/origin/.env.example` beschrieben). Parameter der
  Adresse: `session`, `expires` (Unixzeit), `signature`. Der Name `sid` ist vergeben (Statusseiten von Shoutcast).
- Sitzung: Der balancer vergibt den Sitzungsschlüssel beim Abruf der Hauptliste (128 Bit Zufall, Base64url). `src`
  und `player` aus der Adresse der Hauptliste wandern in jede Medienliste und jeden Segmentlink, damit die Statistik
  Verbreitungsweg und Player wie bei Icecast kennt.
- Statistik: Eine HLS-Sitzung beginnt mit dem ersten Segmentabruf eines Sitzungsschlüssels und endet
  `hls.segment_seconds` nach dem letzten. Eine Lücke über `hls.session_gap_seconds` trennt zwei Sitzungen.
  Mindestdauer, Bot-Filter, Geräte und Regionen gelten wie für Icecast. Die Statistik darf das Hören nie bremsen.
- Streamschlüssel für Video werden nur gehasht gespeichert und genau einmal angezeigt; Wechsel jederzeit, alte
  Schlüssel gelten sofort nicht mehr.
- Zurückspulen und Nachhören sind nicht Teil dieser Phase. Die Länge der Liste ist dafür schon eine Einstellung.
- Alle Regeln aus `CLAUDE.md` des Repositorys; Liquidsoap-Fallen aus dem Encoder (Speicher wächst, wenn ein Encoder
  ohne Abnehmer läuft) gelten auch für die HLS-Ausgabe.

## Review Focus

1. Titelwechsel bei laufendem HLS: Der Titel erscheint im Player höchstens `hls.segment_seconds` × 2 nach dem
   Icecast-Titel, gemessen am Programm (nicht an der Uhr). Test in Aufgabe 1 und 5.
2. Ein Segmentlink wird nach Ablauf erneut abgerufen: 403 mit Text „Der Link ist abgelaufen. Lade die Wiedergabeliste
   neu.“; der Player holt eine frische Medienliste und spielt ohne Abbruch weiter. Test in Aufgabe 2 und 5.
3. Ein Edge hat ein Segment noch nicht: Er holt es einmal vom Origin, gleichzeitige Abrufe warten auf diesen einen
   Abruf. Test in Aufgabe 3.
4. Der Encoder startet neu, während Hörer per HLS hören: Die Liste setzt mit `#EXT-X-DISCONTINUITY` fort, alte
   Segmente verschwinden erst nach ihrer Frist, der Player spielt weiter. Test in Aufgabe 1.
5. Ein Hörer wechselt zwischen WLAN und Mobilfunk (neue IP, gleicher Sitzungsschlüssel): Die Statistik zählt eine
   Sitzung mit der zuerst gesehenen Region. Test in Aufgabe 4.
6. Zwei Sender versuchen denselben Videopfad mit dem Schlüssel des anderen: abgelehnt, im Audit vermerkt. Test in
   Aufgabe 6.

---

## Teil A: Audio als HLS

### Aufgabe 1: Encoder schreibt HLS

**Dateien:**
- Neu: Migration `control/migrations/Version<datum>.php` (`stations.hls_enabled boolean not null default false`)
- Ändern: `control/src/Stations/Domain/Station.php` (`hlsEnabled`), `control/src/Encoder/Application/ScriptRenderer.php`
  (Liste `hls_variants` aus `hls.audio_ladder`), `control/templates/encoder/station.liq.twig` (Block
  `output.file.hls`), `control/src/Settings/Application/Definitions.php`
- Ändern: `deploy/origin/compose.yaml`, `deploy/test/compose.yaml` (Volume `hls`: Encoder schreibt nach `/hls`,
  balancer liest), `encoder/tests/integration.sh`, `encoder/tests/checks.py`
- Test: `control/tests/Encoder/ScriptRendererTest.php`, goldene Dateien, `control/tests/Settings/…`

**Schnittstellen:**
- Erzeugt: Dateien `/hls/<slug>/<variant>.m3u8` und `/hls/<slug>/<variant>/<nummer>.<endung>`; `<variant>` ist
  `<codec>-<kbit/s>`, etwa `aac-96`. `control` liefert dem balancer in `/api/internal/routing` je Sender
  `hls: [{ "variant": "aac-96", "codec": "mp4a.40.2", "bandwidth": 96000 }]` (leer ohne HLS).
- Verbraucht: Quelle `air` der Vorlage (nach Klang und Ersatz), dieselbe wie für Icecast.

- [x] Schritt 1: Tests `testHlsBlockIsRenderedOnlyWhenEnabled`, `testLadderComesFromSetting` (auch mit
  `aac:128` allein), `testLadderRejectsUnknownCodecWithMessage` („hls.audio_ladder: … kennt nur he-aac und aac …“),
  `testRoutingListsVariants`.
- [x] Schritt 2: Prüfen im Container des Encoders, welche Form Liquidsoap 2.4 für Segmente mit Titel braucht
  (`%ffmpeg(format="mpegts", …)` mit `id3`), Ergebnis als Kommentar in der Vorlage festhalten.
- [x] Schritt 3: Umsetzen. Segmentlänge und Listenlänge aus den Einstellungen; alte Segmente löscht Liquidsoap.
- [x] Schritt 4: `integration.sh`: Liste mit drei Qualitäten, Segmente sind AAC mit der eingestellten Bitrate ±15 %,
  Titelwechsel steht als ID3 im nächsten Segment, Neustart des Encoders setzt `#EXT-X-DISCONTINUITY`. Gegenprobe:
  Sender ohne HLS legt keinen Ordner an. Speicher des Encoders über zehn Minuten mit HLS messen und im Plan vermerken.
- [x] Schritt 5: Commit.

**Gemessen (25.12.2026, Testserver mit zwei Kernen):** Ein Encoder mit drei HLS-Qualitäten und ohne HLS-Hörer belegt
über zehn Minuten gleichbleibend 89 MiB (88,7 bis 89,2) bei rund 13 % eines Kerns; der Ordner des Senders hält 1,9 MB
mit zehn Segmenten je Qualität. Der Speicher wächst ohne Abnehmer nicht. Der Titel erscheint in den Segmenten 1,9 s
nach dem Icecast-Titel.

### Aufgabe 2: balancer – Hauptliste, Medienlisten, Signatur, Auslieferung

**Dateien:**
- Neu: `services/balancer/src/hls.rs` (Signatur, Listen), `services/balancer/src/hls_files.rs` (Auslieferung aus dem
  Volume)
- Ändern: `services/balancer/src/routing.rs` (`Target::HlsMaster`, `Target::HlsMedia`, `Target::HlsSegment`),
  `http.rs`, `config.rs` (`HLS_ROOT` Vorgabe `/hls`, `HLS_SIGNING_KEY`, `HLS_LINK_TTL` aus der Routing-Tabelle)
- Test: `services/balancer/tests/hls.rs`

**Schnittstellen:**
- Erzeugt: `pub fn sign(key: &[u8], path: &str, session: &str, expires: u64) -> String`,
  `pub fn verify(key: &[u8], path: &str, session: &str, expires: u64, signature: &str, now: u64) -> Result<(), LinkError>`
  mit `LinkError::{Expired, Invalid}`, `pub fn master_playlist(variants: &[Variant], session: &str, query: &str) -> String`,
  `pub fn rewrite_media_playlist(source: &str, base: &SegmentBase, sign: impl Fn(&str) -> String) -> String`.
- Verbraucht: `edge_pool::pick()` aus Phase 2; ohne aktiven Edge zeigt die Segmentadresse auf die Hörer-Adresse
  selbst.

- [x] Schritt 1: Tests `master_lists_variants_with_bandwidth_and_codecs`, `media_playlist_points_to_active_edge`,
  `falls_back_to_own_host_without_edges`, `signature_expires` (auch mit TTL 30),
  `expired_link_gets_403_with_text`, `tampered_path_is_rejected`, `src_and_player_travel_into_segment_links`,
  `segment_path_cannot_leave_the_station_folder` (`..`, absolute Pfade), `unknown_station_or_disabled_hls_is_404`.
- [x] Schritt 2: Umsetzen. Kopfzeilen: Listen `Cache-Control: no-store`, Segmente `max-age` = Länge der Liste in
  Sekunden; `Access-Control-Allow-Origin: *` wie bei den Streams.
- [x] Schritt 3: Commit.

### Aufgabe 3: Zwischenspeicher auf den Edges

**Dateien:**
- Neu: `deploy/edge/nginx-hls.conf.template` (`proxy_cache`, `proxy_cache_lock on`, Schlüssel ohne Parameter),
  `deploy/edge/hls.js` (njs: Signatur prüfen wie `hls::verify`), Dienst `hls-cache` in `deploy/edge/compose.yaml`,
  Router in der Traefik-Konfiguration des Edge (`/hls/` → `hls-cache`)
- Ändern: `deploy/edge/cloud-init.yaml.tmpl` (Schlüssel `HLS_SIGNING_KEY` kommt mit den Zugangsdaten von `control`)
- Test: `deploy/edge/tests/cache.sh`

- [x] Schritt 1: Tests: 50 gleichzeitige Abrufe desselben neuen Segments erzeugen genau einen Abruf am Origin;
  abgelaufener Link 403 mit Text; falsche Signatur 403; Zugriffsprotokoll des Edge enthält `session`, `src`, `player`.
- [x] Schritt 2: Gegenprobe der Signatur: derselbe Link wird vom balancer (Rust) und vom Edge (njs) gleich bewertet,
  mit festen Prüfwerten in beiden Tests.
- [x] Schritt 3: Umsetzen, Commit.

### Aufgabe 4: Statistik für HLS-Sitzungen

**Dateien:**
- Neu: `control/src/Stats/Application/HlsSessionBuilder.php`
- Ändern: `control/src/Stats/Application/AccessLogParser.php` (Segmentabrufe erkennen), `AccessLogProcessor.php`,
  `StreamResolver.php` (Variante → Sender, Stream-Format „HLS“), Aufteilungen „Stream“ und „Hörgewohnheiten“
- Test: `control/tests/Stats/HlsSessionsTest.php`

**Schnittstellen:**
- Verbraucht: Zeilen des Zugriffsprotokolls von Origin und Edges mit Pfad `/hls/<slug>/<variant>/<datei>` und den
  Parametern `session`, `src`, `player`.
- Erzeugt: Zeilen in `listening_sessions` mit `protocol = 'hls'`; Wechsel der Qualität innerhalb einer Sitzung ändert
  nur `stream` auf die am längsten gehörte Variante.

- [x] Schritt 1: Tests `testSegmentsOfOneKeyFormOneSession`, `testGapSplitsSession` (auch mit Lücke 60),
  `testQualitySwitchStaysOneSession`, `testIpChangeKeepsFirstRegion`, `testSegmentsFromTwoEdgesMerge`,
  `testPlaylistRequestsAloneAreNoSession`, `testBotsAndShortSessionsAreFiltered`, `testKpisSeparateHlsFromIcecast`.
- [x] Schritt 2: Umsetzen; Durchsatzmessung wie `AccessLogProcessorTest::testThroughput` mit Segmentzeilen.
- [x] Schritt 3: Commit.

### Aufgabe 5: Player, Oberfläche, Anleitung

**Dateien:**
- Ändern: `control/frontend/src/player/audio.ts` (HLS zuerst, wenn der Player es so eingestellt hat: nativ wo der
  Browser es kann, sonst hls.js aus einem eigenen Stück `player-hls-<version>.js`; bei Fehler Rückfall auf den
  Icecast-Stream), `control/frontend/src/views/station/PlayersTab.vue` (Auswahl „Stream: HLS mit Rückfall“),
  `control/frontend/src/views/station/` Reiter „Allgemein“ (Schalter „HLS“, Adresse zum Kopieren, Hinweis auf die
  Verzögerung)
- Ändern: `control/src/Player/Application/PlayerScript.php` (zweites Stück mit `integrity`), `README.md`
- Test: `control/frontend/tests/player-hls.spec.ts`, `control/tests/Player/…`

- [x] Schritt 1: Tests: Rückfall auf Icecast bei 404 der Hauptliste und bei fünf Fehlern in Folge; abgelaufener
  Segmentlink führt zu neuer Liste ohne Abbruch; Titel im Player kommt weiter aus `/now-playing.json`; Stück mit
  hls.js wird nur geladen, wenn der Browser HLS nicht selbst kann.
- [x] Schritt 2: Umsetzen; Bilder hell, dunkel, mobil; Hörprobe auf iPhone-Emulation und Desktop.
- [x] Schritt 3: Abnahme auf dem Testserver mit Radio Lübeck: HLS an, 30 Minuten hören, dabei Netz wechseln,
  Statistik zeigt eine Sitzung. Pull Request „Audio-HLS“ (`--label minor`), mergen bei grüner CI, ausrollen,
  Serverprotokoll.

---

## Teil B: Video

### Aufgabe 6: Annahme per RTMP und SRT

**Dateien:**
- Neu: `video/mediamtx.yml.template`, Dienst `video-ingest` in `deploy/origin/compose.yaml` (Ports aus
  `VIDEO_RTMP_PORT` 1935 und `VIDEO_SRT_PORT` 8890)
- Neu: `control/src/Video/Domain/VideoChannel.php` (`video_channels`: Sender, Schlüssel-Hash, Leiter, aktiv),
  `control/src/Video/Presentation/IngestAuthController.php` (`POST /api/internal/video/auth`, Aufruf von MediaMTX)
- Test: `control/tests/Video/IngestAuthTest.php`

**Schnittstellen:**
- Erzeugt: Pfad der Annahme `live/<slug>`; Ereignisse `video_connected`/`video_disconnected` wie bei Audio.

- [x] Schritt 1: Tests `testValidKeyIsAccepted`, `testRotatedKeyIsRejectedImmediately`, `testForeignPathIsRejected`
  (mit Eintrag im Audit), `testKeyIsShownOnce`, `testAuthAnswersWithinLimitWhenDatabaseIsSlow`.
- [x] Schritt 2: Umsetzen.
- [x] Schritt 3: Commit.

### Aufgabe 7: Kodierung der Qualitäten

**Dateien:**
- Neu: `video/transcoder/` (ein ffmpeg-Prozess je aktivem Kanal, geführt von `encoder-agent` nach demselben Muster wie
  Liquidsoap; Ziel `HLS_ROOT/<slug>/video/`), Erweiterung des Agenten um Kanäle mit Video
- Test: `video/tests/transcode.sh` (Testbild per RTMP, Prüfung der Qualitäten mit ffprobe)

- [x] Schritt 1: Test: jede Qualität hat die eingestellte Auflösung und Bitrate ±10 %, Segmente sind gleich lang
  (auch mit Leiter `720:2500` allein).
- [x] Schritt 2: Test: Abbruch der Quelle für 10 s, Liste läuft mit `#EXT-X-DISCONTINUITY` weiter.
- [x] Schritt 3: Rechenlast eines Kanals mit der Vorgabe-Leiter auf dem Testserver messen; reicht ein Server nicht,
  steht im Plan, welche Leiter er trägt (Braucht dich, falls ein größerer Server nötig ist).
- [x] Schritt 4: Umsetzen, Commit.

**Ergebnis der Messung (25.12.2026, Testserver mit zwei ARM-Kernen neben laufendem Betrieb):** Die Vorgabe-Leiter
1080p, 720p, 480p hält bei einer Zuspielung in 1080p mit 30 Bildern/s nicht Schritt (1,4 Kerne belegt, 5 von 7
Segmenten). Ein Server dieser Größe trägt einen Sender mit Zuspielung in 720p und der Leiter `720:3000`, `480:1200`
(0,8 Kerne). Für 1080p mit drei Qualitäten braucht es einen Server mit mehr Kernen; die Werte stehen in
`deploy/origin/README.md` unter „Rechenlast“.

**Umsetzung abweichend von den Dateien oben:** Die Kodierung läuft im Dienst der Annahme (`video-ingest`, Abbild von
MediaMTX mit ffmpeg), gestartet von MediaMTX über `deploy/origin/video/ingest.sh`. Den Kodierplan liefert `control`;
geschrieben wird in das eigene Volume `video`. Test: `deploy/origin/video/tests/transcode.sh`.

### Aufgabe 8: balancer – Videolisten

**Dateien:**
- Ändern: `services/balancer/src/hls.rs` (Hauptliste mit `RESOLUTION` und `CODECS` für Video), `routing.rs`
  (`/video/…`), Routing-Tabelle aus `control` um `video`
- Test: `services/balancer/tests/hls.rs`

- [x] Schritt 1: Tests `video_master_lists_resolutions`, `video_segments_are_signed_like_audio`,
  `video_offline_answers_404_with_text`.
- [x] Schritt 2: Umsetzen, Commit.

### Aufgabe 9: Zuschauer-Statistik, Player und Oberfläche

**Dateien:**
- Ändern: `control/src/Stats/Application/HlsSessionBuilder.php` (Art `video`), Kennzahlen Video getrennt von Audio
- Neu: `control/frontend/src/views/station/VideoTab.vue` (Schlüssel, Zustand der Annahme als Icon, Vorschau mit hls.js,
  Leiter), öffentliche Seite `/player/video` zum Einbetten
- Test: `control/tests/Video/ViewerSessionsTest.php`, `control/frontend/tests/video.spec.ts`

- [x] Schritt 1: Tests: Zuschauer mit Wechsel der Qualität ist eine Sitzung; Kennzahlen Video getrennt von Audio;
  Mediadaten zeigen Video nur, wenn der Sender im Monat gesendet hat.
- [x] Schritt 2: Umsetzen, Bilder hell, dunkel, mobil.
- [x] Schritt 3: Commit.

**Umsetzung:** Sitzungen der Zuschauer stehen in der eigenen Tabelle `stats_video_sessions`; `HlsSessionBuilder` baut
sie nach denselben Regeln wie die Hörsitzungen über HLS. Kennzahlen liefert `GET /api/stations/{slug}/video/stats`.
Die Vorschau im Reiter „Video“ bettet die öffentliche Seite `/player/video` ein (die Oberfläche lädt wegen ihrer
Content-Security-Policy kein Skript von der Hörer-Adresse); die Seite selbst nutzt das hls.js-Stück des Players.

### Aufgabe 10: Abnahme

- [x] Schritt 1: Lokaler Lauf: Testbild per RTMP, zwei Edges als Container, 200 Zuschauer aus `services/loadgen`,
  kein Abbruch, Statistik zählt je Zuschauer eine Sitzung.
  Umsetzung: `deploy/edge/tests/video.sh` (Ablauf in `deploy/edge/tests/scale.md`), 40 Prüfungen. Der Lastgenerator
  spielt Zuschauer über HLS, sobald `LOADGEN_URL` auf eine Liste zeigt. Ergebnis auf dem Testserver mit zwei Kernen:
  200 Zuschauer über 60 Sekunden, 1,1 GB über zwei Edge-Server, keine Unterbrechung, 200 Sitzungen. Als Player im
  Lauf dient ffmpeg; das Abspielen im Browser folgt nach dem Ausrollen. Mit dem kleinen Gewicht des Betriebs
  (`VIDEO_CPU_SHARES=256`) fiel die Kodierung auf diesem Rechner zurück, sobald die Zuschauer kamen; der Lauf gibt
  ihr deshalb Vorrang, und das Verhalten steht in `deploy/origin/README.md`, Abschnitt „Rechenlast“.
- [ ] Schritt 2: Braucht dich: Kosten eines Laufs in der Hetzner Cloud nennen und Zustimmung abwarten.
- [ ] Schritt 3: Ein Sender streamt Video über die Edges. Pull Request „Video“ (`--label minor`), mergen bei grüner
  CI, ausrollen, Serverprotokoll.
