# Phase 3: Video und Audio als HLS – Plan

> **Für ausführende Agenten:** Pflicht-Skill: superpowers:subagent-driven-development (empfohlen) oder
> superpowers:executing-plans, Aufgabe für Aufgabe. Schritte stehen als Checkliste (`- [ ]`).

**Ziel:** Ein Sender streamt Video per RTMP oder SRT; die Plattform kodiert es in mehrere Qualitäten, liefert es als
HLS über die Edges aus und zählt Zuschauer. Audio gibt es zusätzlich als HLS.

**Aufbau:** MediaMTX nimmt RTMP und SRT an und fragt `control` bei jeder Anmeldung, ob der Streamschlüssel gilt.
ffmpeg kodiert eine Leiter von Qualitäten und schreibt HLS (fMP4-Segmente) auf den Origin. Liquidsoap schreibt Audio-HLS
mit `output.file.hls`. Die Edges halten Segmente in einem nginx-Zwischenspeicher, der balancer schreibt Wiedergabelisten
um und verteilt Segmente mit signierten Links auf die Edges, wie `grosp-bps`.

**Technik:** MediaMTX, ffmpeg, Liquidsoap 2.4 (`output.file.hls`), nginx als Zwischenspeicher, Rust (balancer),
hls.js im Player.

**Entwurf:** `docs/superpowers/specs/2026-12-16-radio-platform-design.md`, Abschnitt „Video (Phase 3)“.
**Vorlage:** `grosp-bps` (Umschreiben, Signatur), `grosp-edge-node-ansible` (`proxycache.conf.j2`),
`ansible-grosp` (RTMP-Ingest mit Schlüsselprüfung).

## Global Constraints

- Icecast bleibt der Hauptweg für Audio. HLS kommt zusätzlich: Es hängt 10 bis 30 Sekunden hinterher und läuft auf
  vielen Smart Speakern und Empfängern nicht.
- Streamschlüssel werden nur gehasht gespeichert und genau einmal angezeigt; Wechsel jederzeit, alte Schlüssel gelten
  sofort nicht mehr.
- Signierte Segmentlinks: HMAC über Pfad und Ablauf, Gültigkeit `video.segment_link_ttl_seconds` (Vorgabe 120).
- Segmentlänge `hls.segment_seconds` (Vorgabe 4), Länge der Liste `hls.playlist_segments` (Vorgabe 6), Leiter der
  Qualitäten als Einstellung je Sender mit Vorgaben 1080p/6000k, 720p/3000k, 480p/1200k, Audio 128k.
- Zuschauer zählen aus Segmentabrufen der Edges über Vector wie in Phase 1b; ein Zuschauer ist ein Sitzungsschlüssel
  aus der signierten Liste, die Merkmale folgen den Regeln der Audio-Statistik.
- Alle Regeln aus `CLAUDE.md` des Repositorys.

## Review Focus

1. Der Sender bricht RTMP kurz ab und verbindet neu: Die Liste läuft weiter (Diskontinuität markiert), Zuschauer
   bleiben dran. Test in Aufgabe 2.
2. Ein Segmentlink wird nach Ablauf erneut abgerufen: 403 mit Text, der Player holt eine frische Liste. Test in
   Aufgabe 4.
3. Ein Edge hat ein Segment noch nicht: Er holt es einmal vom Origin, gleichzeitige Abrufe warten auf diesen einen
   Abruf. Test in Aufgabe 5.
4. Zwei Sender versuchen denselben Pfad (`/live/<slug>`) mit dem Schlüssel des anderen: Abgelehnt, im Audit
   vermerkt. Test in Aufgabe 1.
5. Audio-HLS und Icecast laufen gleichzeitig aus derselben Quelle: Titelwechsel erscheinen in beiden (ID3 in HLS).
   Test in Aufgabe 3.

---

### Aufgabe 1: Annahme per RTMP und SRT

**Dateien:**
- Neu: `video/mediamtx.yml.template`, Dienst `video-ingest` in `deploy/origin/compose.yaml`
- Neu: `control/src/Video/Domain/VideoChannel.php` (`video_channels`: Sender, Schlüssel-Hash, Leiter, aktiv),
  `control/src/Video/Presentation/IngestAuthController.php` (`POST /api/internal/video/auth`, Aufruf von MediaMTX)
- Test: `control/tests/Video/IngestAuthTest.php`

- [ ] Schritt 1: Tests `testValidKeyIsAccepted`, `testRotatedKeyIsRejectedImmediately`, `testForeignPathIsRejected`,
  `testKeyIsShownOnce`.
- [ ] Schritt 2: Umsetzen, Ereignisse `video_connected`/`video_disconnected` wie bei Audio.
- [ ] Schritt 3: Commit.

### Aufgabe 2: Kodierung der Qualitäten

**Dateien:**
- Neu: `video/transcoder/` (ein ffmpeg-Prozess je aktivem Kanal, geführt von `encoder-agent` nach demselben Muster wie
  Liquidsoap; Ziel `HLS_ROOT/<slug>/`), Erweiterung des Agenten um Kanäle mit Video
- Test: `video/tests/transcode.sh` (Testbild per RTMP, Prüfung der Qualitäten mit ffprobe)

- [ ] Schritt 1: Test: jede Qualität hat die eingestellte Auflösung und Bitrate ±10 %, Segmente sind gleich lang.
- [ ] Schritt 2: Test: Abbruch der Quelle für 10 s, Liste läuft mit `#EXT-X-DISCONTINUITY` weiter.
- [ ] Schritt 3: Umsetzen, Commit.

### Aufgabe 3: Audio als HLS

**Dateien:**
- Ändern: `control/templates/encoder/station.liq.twig` um `output.file.hls` mit den AAC-Streams des Senders, wenn
  `hls_enabled` am Sender gesetzt ist; ID3 für Titel
- Ändern: `encoder/tests/integration.sh` um die Prüfung der Liste und der Titel
- Test: Goldene Dateien neu, `liquidsoap --check`, Lauf

- [ ] Schritt 1: Test: Liste mit zwei Qualitäten, Segmente AAC, Titelwechsel als ID3 im nächsten Segment.
- [ ] Schritt 2: Umsetzen, Commit.

### Aufgabe 4: balancer – Listen umschreiben und Segmente signieren

**Dateien:**
- Ändern: `services/balancer/src/` um `hls` (Hauptliste und Medienlisten vom Origin lesen, Segmentpfade auf Edges
  verteilen, Links signieren; Vorlage `grosp-bps`)
- Test: `services/balancer/tests/hls.rs`

- [ ] Schritt 1: Tests `rewrites_segments_to_active_edges`, `signature_expires` (auch mit TTL 30),
  `expired_link_gets_403_with_text`, `falls_back_to_origin_without_edges`.
- [ ] Schritt 2: Umsetzen, Commit.

### Aufgabe 5: Zwischenspeicher auf den Edges

**Dateien:**
- Neu: `deploy/edge/nginx-cache.conf.template` (Vorlage `proxycache.conf.j2`, `proxy_cache_lock on`, Prüfung der
  Signatur über `secure_link`), Dienst in `deploy/edge/compose.yaml`
- Test: `deploy/edge/tests/cache.sh`

- [ ] Schritt 1: Test: 50 gleichzeitige Abrufe desselben neuen Segments erzeugen einen Abruf am Origin.
- [ ] Schritt 2: Umsetzen, Commit.

### Aufgabe 6: Zuschauer-Statistik, Player und Oberfläche

**Dateien:**
- Ändern: Verarbeitung aus Phase 1b um Segmentabrufe (Zuschauer-Sitzungen aus dem Sitzungsschlüssel der Liste)
- Neu: `control/frontend/src/views/station/VideoTab.vue` (Schlüssel, Zustand der Annahme als Icon, Vorschau mit hls.js,
  Leiter), öffentliche Player-Seite `/player/{slug}` zum Einbetten
- Test: `control/tests/Video/ViewerSessionsTest.php`, `control/frontend/tests/video.spec.ts`

- [ ] Schritt 1: Tests: Zuschauer mit Wechsel der Qualität ist eine Sitzung; Kennzahlen Video getrennt von Audio.
- [ ] Schritt 2: Umsetzen, Bilder hell, dunkel, mobil.
- [ ] Schritt 3: Abnahme: ein Sender streamt Video über die Edges; Pull Request „Video“ (`--label minor`), Auto-fix,
  mergen bei grüner CI, ausrollen.
