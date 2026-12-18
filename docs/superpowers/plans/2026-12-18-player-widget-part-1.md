# Player-Widget, Teil 1 – Umsetzungsplan

> **Für ausführende Agenten:** PFLICHT-SKILL: superpowers:executing-plans (Ausführung in dieser Sitzung). Schritte als Kästchen (`- [ ]`).

**Ziel:** Sender bauen sich in der Oberfläche Player zusammen und betten sie mit einer Zeile `<script>` ein: schwebend,
als Karte oder als Knopf mit Popup, mit Titel, Cover, Verlauf und echter Pegelanzeige.

**Architektur:** control führt die Player (`player_widgets`) und liefert öffentlich unter der Hörer-Adresse
`<kürzel>.OUT_DOMAIN` Einstellungen, Titel mit Cover, Pegel, Popup und die Player-Datei. Traefik leitet diese Pfade
auf dem Out-Host an control, alles andere weiter an den Verteiler. Der Player ist eine Web Component in
reinem TypeScript (ohne Vue), gebaut als eigene IIFE-Datei.

**Technik:** PHP 8.5 / Symfony 7.4 / Doctrine / PostgreSQL 17, TypeScript + Vite (Library-Build), Vitest/jsdom,
Rust (Verteiler), Traefik 3.6.

**Entwurf:** `docs/superpowers/specs/2026-12-18-player-widget-design.md`

## Globale Vorgaben

- Bezeichner, Routen, Spalten, Einstellungsschlüssel englisch; Texte deutsch mit echten Umlauten.
- Jeder Wert mit Wirkung ist eine Einstellung in `control/src/Settings/Application/Definitions.php` mit Grenzen,
  deutscher Prüfmeldung und Beschreibung; Tests prüfen auch andere Werte als die Vorgabe.
- API-Fehler `{"error":{"code":"...","message":"..."}}`, Ursache und nächster Schritt.
- Tests gegen echtes PostgreSQL 17.
- Die öffentlichen Endpunkte dürfen das Hören nie bremsen: Cover-Suche mit Zeitgrenze, Ergebnisse zwischengespeichert,
  Fehler der Bilddatenbank ergeben „kein Cover“.
- Player-Datei: ohne Abhängigkeiten, Ziel unter 30 KB gzip (Test bricht darüber ab).
- Player setzt keine Cookies und speichert nichts außer der Lautstärke in `localStorage` (Schlüssel als Option).
- Kontrast AA in jedem Stil, sichtbarer Fokus, `prefers-reduced-motion`, Bedienung per Tastatur.

## Prüfschwerpunkte

1. Sender ohne Titeldaten (nur Jingles, Titel leer oder „Sendername - Live“): Player zeigt Sendername und Logo, kein
   leeres Cover, kein „undefined“. Test in Aufgabe 2 und 6.
2. Stream fällt aus oder Browser kann AAC nicht: Player wechselt auf den Ersatz (MP3) und zeigt nach der eingestellten
   Zahl Fehlversuche einen verständlichen Hinweis statt endlos zu drehen. Test in Aufgabe 6.
3. Browser liefert keine Tondaten (AnalyserNode liest nur Nullen bei laufendem Ton): Umschalten auf Pegel vom Server
   nach der eingestellten Wartezeit. Test in Aufgabe 6.
4. Gelöschter oder abgeschalteter Player, falsche ID, fremder Out-Host: `/player/<id>.json` antwortet 404 mit
   deutscher Meldung; das Script zeigt dann einen Link „Radio hören“ auf die Hörer-Adresse. Test in Aufgabe 3 und 6.
5. Eigene Farben mit zu wenig Kontrast: Baukasten warnt mit Wert und Mindestwert, speichern bleibt möglich,
   der Player setzt die Schrift automatisch auf Hell oder Dunkel. Test in Aufgabe 6 und 7.

---

### Aufgabe 1: Player im Datenmodell und in der Verwaltungs-API

**Dateien:**
- Neu: `control/src/Player/Domain/PlayerWidget.php`, `control/src/Player/Application/PlayerOptions.php`,
  `control/src/Player/Presentation/PlayerAdminController.php`, `control/migrations/Version20261219000001.php`
- Ändern: `control/src/Settings/Application/Definitions.php`
- Test: `control/tests/Player/PlayerOptionsTest.php`, `control/tests/Player/PlayerAdminControllerTest.php`

**Schnittstellen:**
- Produziert: Entity `PlayerWidget(id: Uuid, station: Station, name: string, src: string, options: array, enabled: bool,
  createdAt, updatedAt)`, Tabelle `player_widgets`, eindeutig `(station_id, src)`.
- Produziert: `PlayerOptions::normalize(array $input): array` (wirft `PlayerOptionsException` mit Feld und deutscher
  Meldung), `PlayerOptions::defaults(): array`.
- Optionen (Schlüssel, Werte, Vorgabe): `style` glass|console|station = glass; `form` bar|capsule|card|button = capsule;
  `corner` bottom-right|bottom-left|bottom-center|top-right|top-left = bottom-right; `offset` 0–64 px = 16;
  `theme` light|dark|auto = auto; `accent` Hex = Senderfarbe oder `#ff375f`; `background` Hex|null; `logo` bool = true;
  `cover` bool = true; `meter` off|level|spectrum = level; `history` bool = true; `history_length` 1–`player.history_max`
  = 5; `listeners` bool = false; `volume` 0–100 = 80; `stream` Stream-Slug des Senders (Pflicht, muss existieren);
  `fallback_stream` Stream-Slug|null; `button_text` 1–40 Zeichen = „Live hören“.
- Routen: `GET|POST /api/stations/{slug}/players`, `GET|PATCH|DELETE /api/stations/{slug}/players/{id}`
  (Rechte wie Streams: ansehen `view`, ändern `edit`; Audit-Eintrag je Änderung).
- `src`: frei wählbar, `^[a-z0-9-]{2,40}$`, Vorgabe `player-<6 Zeichen der ID>`, je Sender eindeutig.
- Einstellungen: `player.max_per_station` (1–100, 20), `player.history_max` (1–50, 20).

- [ ] **Schritt 1: Failing Tests schreiben**
  - `testDefaultsAreComplete`: `normalize(['stream'=>'mp3'])` liefert alle Schlüssel mit den Vorgaben oben.
  - `testRejectsUnknownStyle`: `style=neon` → Exception, Feld `style`, Meldung enthält „glass, console oder station“.
  - `testHistoryLengthRespectsSetting`: mit `player.history_max=3` ist 4 ungültig, 3 gültig.
  - `testAccentMustBeHex`: `#12345` ungültig, `#1f9fd6` gültig.
  - `testCreateListPatchDelete` (Controller): POST legt an, `src` Vorgabe `player-xxxxxx`, zweites POST mit gleichem
    `src` → 422 `src_taken`; PATCH `cover=false` ändert nur das Feld; DELETE → 204; fremder Sender → 404.
  - `testStreamMustBelongToStation`: `stream=gibtsnicht` → 422 mit Meldung „Stream … gibt es bei diesem Sender nicht.“
  - `testLimitPerStation`: mit `player.max_per_station=1` ist das zweite POST 422 `player_limit`.
- [ ] **Schritt 2:** `bash scratchpad/hosts/php-tests.sh --filter Player` → FAIL (Klassen fehlen).
- [ ] **Schritt 3:** Entity, Migration (Spalte `options JSONB NOT NULL`), Optionen, Controller, Einstellungen umsetzen.
- [ ] **Schritt 4:** Tests grün; `bin/console doctrine:schema:validate` ohne Abweichung; phpstan ohne Fehler.
- [ ] **Schritt 5:** Commit „Player je Sender im Datenmodell und in der API“.

### Aufgabe 2: Titel, Cover, Verlauf und Pegel öffentlich

**Dateien:**
- Neu: `control/src/Player/Application/NowPlaying.php`, `control/src/Player/Application/CoverLookup.php`,
  `control/src/Player/Domain/CoverArt.php`, `control/migrations/Version20261219000002.php`
- Ändern: `Definitions.php`
- Test: `control/tests/Player/NowPlayingTest.php`, `control/tests/Player/CoverLookupTest.php`

**Schnittstellen:**
- Konsumiert: `TrackPlay` (laufender Titel: `endedAt = null`, neuester `startedAt`), `StatusController::currentTitle`-Logik
  (in `NowPlaying` übernehmen, `StatusController` nutzt danach `NowPlaying`), `SoundAgent::meters(Station)`.
- Produziert: `NowPlaying::for(Station $station, int $historyLength, bool $withListeners): array` mit
  `{station:{name, logo_url, color}, live: bool, track:{artist, title, cover_url, started_at}|null,
  history:[{artist,title,cover_url,started_at}], listeners: int|null}`.
- Produziert: `NowPlaying::levels(Station): array{peak_l: float, peak_r: float, rms_l: float, rms_r: float, at: string}`
  aus den Encoder-Werten (dBFS), zwischengespeichert `player.levels_cache_ms`.
- Produziert: `CoverLookup::find(?string $artist, ?string $title): ?string` (URL oder null), Tabelle `cover_art`
  (`lookup_key` sha1 aus kleingeschriebenem „artist|title“, `url` null erlaubt, `looked_up_at`).
- Einstellungen: `player.cover_source` off|itunes|musicbrainz = itunes; `player.cover_itunes_url` =
  `https://itunes.apple.com/search`; `player.cover_musicbrainz_url` = `https://musicbrainz.org/ws/2/recording`;
  `player.cover_archive_url` = `https://coverartarchive.org/release`; `player.cover_size` 100–1200 = 600;
  `player.cover_timeout` 1–10 s = 3; `player.cover_miss_ttl` 1–30 d = 7; `player.title_ignore_patterns`
  (Liste, Vorgabe leer) – Titel, auf die ein Muster passt, gelten als „kein Titel“; `player.levels_cache_ms` 200–5000 = 500.
- iTunes: `?term=<artist title>&entity=song&limit=1`, `artworkUrl100` mit `100x100` → `<size>x<size>`.

- [ ] **Schritt 1: Failing Tests**
  - `testCurrentTrackAndHistory`: drei TrackPlays, `history_length=2` → `track` ist der laufende, `history` die zwei davor,
    neueste zuerst.
  - `testNoTitleGivesStationOnly`: laufender Titel passt auf `player.title_ignore_patterns=['/ - live$/i']` → `track: null`.
  - `testListenersOnlyWhenAsked`: `withListeners=false` → `listeners: null`.
  - `testCoverCachedAndMissRespected` (gefakter HttpClient `MockHttpClient`): erster Aufruf fragt einmal an, zweiter
    nicht; Fehlschlag speichert `url=null`, erneute Anfrage erst nach `player.cover_miss_ttl`.
  - `testCoverTimeoutGivesNull`: Antwort langsamer als `player.cover_timeout=1` → null, kein Fehler nach außen.
  - `testCoverSourceOff`: `player.cover_source=off` → nie eine Anfrage.
  - `testItunesSizeRewritten`: `cover_size=300` → URL endet auf `300x300bb.jpg`.
- [ ] **Schritt 2:** Tests laufen rot.
- [ ] **Schritt 3:** Umsetzen; `StatusController` auf `NowPlaying` umstellen (bestehende Status-Tests bleiben grün).
- [ ] **Schritt 4:** Gesamte PHP-Tests grün, phpstan sauber.
- [ ] **Schritt 5:** Commit „Titel, Cover und Pegel für den Player“.

### Aufgabe 3: Öffentliche Pfade auf der Hörer-Adresse

**Dateien:**
- Neu: `control/src/Player/Presentation/PublicPlayerController.php`, `control/src/Player/Application/PlayerScript.php`
- Ändern: `control/src/Shared/Application/PlatformConfig.php` (`stationSlugFromOutHost(string $host): ?string`),
  `control/config/packages/security.yaml`, `control/src/Stats/Application/Classifier.php`,
  `deploy/origin/traefik/dynamic.yml`, `deploy/test/traefik.yml`, `Definitions.php`
- Test: `control/tests/Player/PublicPlayerControllerTest.php`, `control/tests/Shared/PlatformConfigTest.php`,
  `control/tests/Stats/ClassifierTest.php`, `deploy/origin/tests/traefik.test.sh`

**Schnittstellen:**
- Pfade (nur auf `<kürzel>.OUT_DOMAIN`, Sender aus dem Host):
  `GET /player.js`, `GET /player-<version>.js`, `GET /player/<id>.json`, `GET /player/<id>` (Popup-HTML),
  `GET /now-playing.json?player=<id>`, `GET /now-playing/events?player=<id>` (Server-Sent Events, sendet bei Wechsel
  und alle `player.events_keepalive` s einen Kommentar, endet nach `player.events_max_seconds`),
  `GET /now-playing/levels.json`.
- Alle Antworten mit `Access-Control-Allow-Origin: *`; JSON `Cache-Control: public, max-age=<player.json_cache_seconds>`.
- `/player.js`: `Cache-Control: max-age=<player.script_cache_seconds>`; `/player-<version>.js` nur für die laufende
  Version, `immutable`, sonst 404. `PlayerScript::integrity(): string` liefert `sha384-…` für den Baukasten.
- Popup-HTML lädt `/player-<version>.js` und setzt `<radio-player data-player="<id>" data-form="popup">`;
  `<title>` = „<Sendername> · Radio hören“.
- Traefik: Router `out-player` und `out-player-http` mit Regel
  ``HostRegexp(<wie out>) && (Path(`/player.js`) || PathRegexp(`^/player-[0-9.]+\.js$`) || PathPrefix(`/player/`) || PathPrefix(`/now-playing`))``,
  `priority: 100`, Dienst `control`, auf `websecure` mit `hsts`.
- Classifier: `src` gilt als Verbreitungsweg, wenn er in `distribution.channels` steht oder ein Player des Senders
  ihn trägt (`PlayerSources::forStation(stationId): list<string>`, zwischengespeichert).
- Einstellungen: `player.json_cache_seconds` 0–300 = 5; `player.script_cache_seconds` 0–86400 = 300;
  `player.events_keepalive` 5–60 = 15; `player.events_max_seconds` 60–3600 = 600; `player.events_poll_seconds` 1–30 = 3.

- [ ] **Schritt 1: Failing Tests**
  - `testOutHostResolvesStation`: `wismar.out.radio.localhost` → `wismar`; `a.b.out.radio.localhost` → null.
  - `testPlayerJsonAndCors`: `GET /player/<id>.json` mit Host des Senders → 200, Optionen, `Access-Control-Allow-Origin: *`.
  - `testUnknownOrDisabledPlayer404`: falsche ID, `enabled=false`, Player eines anderen Senders → 404,
    `error.code=player_not_found`, Meldung „Diesen Player gibt es nicht mehr. Bitte den Einbettungscode im Baukasten neu kopieren.“
  - `testPinnedScriptOnlyForCurrentVersion`: `/player-<VERSION>.js` 200 `immutable`, `/player-0.0.1.js` 404.
  - `testPopupHtml`: enthält `data-form="popup"`, Sendername im Titel, Script mit fester Version.
  - `testEventsSendsChange` (Laufzeit über `player.events_max_seconds=60` und Uhr-Attrappe): erstes Ereignis `track`.
  - `testClassifierAcceptsPlayerSrc`: `src=player-abc123` eines Players zählt als Verbreitungsweg, fremdes `src` → Vorgabe.
  - `traefik.test.sh`: `https://e2e.out.<domain>/player.js` landet bei control (Echo-Backend meldet control),
    `/mp3` weiter beim Verteiler.
- [ ] **Schritt 2:** rot.
- [ ] **Schritt 3:** Umsetzen; `security.yaml`: `^/(player|now-playing)` `PUBLIC_ACCESS` nur `GET`.
- [ ] **Schritt 4:** PHP-Tests, phpstan, `traefik.test.sh` grün.
- [ ] **Schritt 5:** Commit „Öffentliche Player-Pfade auf der Hörer-Adresse“.

### Aufgabe 4: Eigene Domains mit TLS nach Wahl

Heute: Ein Sender trägt eigene Hosts ein (`CustomHost`), `DnsCheck` prüft CNAME auf `PLATFORM_HOST` oder die Adressen,
`TraefikConfig` legt für geprüfte Hosts Router an, TLS über den Resolver `custom-domains` (HTTP-01). Neu: TLS-Weg
je Host wählbar, Prüfung der DNS-Einträge für den gewählten Weg, Player-Pfade auch auf eigenen Hosts.

**Dateien:**
- Ändern: `control/src/Delivery/Domain/CustomHost.php`, `control/src/Delivery/Application/DnsCheck.php`,
  `control/src/Delivery/Application/TraefikConfig.php`, `control/src/Delivery/Presentation/HostController.php`,
  `control/src/Delivery/Infrastructure/RecheckDnsHandler.php`, `control/src/Shared/Application/PlatformConfig.php`,
  `deploy/origin/compose.yaml`, `deploy/origin/.env.example`, `deploy/origin/README.md`, Oberfläche der eigenen Domains
  (`control/frontend/src/views/station/*Hosts*.vue`)
- Neu: `control/migrations/Version20261219000003.php`
- Test: `control/tests/Delivery/DnsCheckTest.php`, `control/tests/Delivery/TraefikConfigTest.php`,
  `control/tests/Delivery/HostControllerTest.php`, `deploy/origin/tests/deploy.test.sh`

**Schnittstellen:**
- `CustomHost` bekommt `tlsMethod` http|dns-alias (Vorgabe http) und `tlsCheckOk ?bool`, `tlsCheckMessage ?string`.
- Einstellungen fürs Ausrollen: `ACME_ALIAS_DOMAIN` (Zone der Plattform für Alias-Einträge, etwa `acme.<PLATFORM_DOMAIN>`;
  leer = Weg „dns-alias“ aus, mit Hinweis in der Oberfläche); der Resolver `custom-domains-dns` nutzt
  `ACME_DNS_PROVIDER`. Lego folgt dem CNAME von `_acme-challenge` von selbst und legt den TXT-Eintrag in der Zone der
  Plattform an; der Sender braucht dafür keinen Zugang zu seinem DNS bei uns.
- `PlatformConfig::acmeAliasTargetFor(string $host): string` = `<host mit Punkten als Bindestrichen>.<ACME_ALIAS_DOMAIN>`.
- `DnsCheck::checkTls(CustomHost): DnsCheckResult`:
  - http: Host zeigt auf die Plattform (bestehende Prüfung). Meldung bei Erfolg „Zertifikat kommt über HTTP. Port 80
    muss dafür von außen erreichbar sein.“
  - dns-alias: `_acme-challenge.<host>` ist CNAME auf `acmeAliasTargetFor(host)`. Fehlt er: „Für das Zertifikat fehlt
    der Eintrag _acme-challenge.<host> als CNAME auf <ziel>. Lege ihn beim Anbieter der Domain an und prüfe dann erneut.“
    Zeigt er woanders hin: Ist- und Sollwert in der Meldung.
- `TraefikConfig::build()`: Router nur für Hosts mit `dnsOk` und `tlsCheckOk`; `tls.certResolver` = `custom-domains`
  (http) oder `custom-domains-dns` (dns-alias); je Host zusätzlich die Player-Router (Pfade aus Aufgabe 3) mit
  `priority: 100` auf control. Ohne Router liefert der Aufbau `{}` (behebt Issue 41 im berührten Code).
- API: `PATCH /api/stations/{slug}/hosts/{id}` nimmt `tls_method`; Antwort und `POST …/recheck` liefern beide
  Prüfungen mit Meldung; die Oberfläche zeigt die nötigen DNS-Einträge zum Kopieren (Host, Typ, Ziel).
- Einbettungscode (Aufgabe 7): Hat der Sender einen geprüften eigenen Host, ist er im Baukasten als Adresse wählbar.
- `deploy.sh render`: `ACME_ALIAS_DOMAIN` muss, wenn gesetzt, ein gültiger Name und Teil einer Zone sein, die
  `ACME_DNS_PROVIDER` verwaltet (Prüfung: Endung auf `PLATFORM_DOMAIN` oder ausdrücklich `ACME_ALIAS_DOMAIN_EXTERNAL=1`).

- [ ] **Schritt 1: Failing Tests**
  - `testDnsAliasNeedsChallengeCname`: ohne CNAME → nicht ok mit Ziel `radio-kunde-de.acme.radio.localhost` in der
    Meldung; falscher CNAME → Ist und Soll in der Meldung; richtiger → ok.
  - `testDnsAliasOffWithoutSetting`: `ACME_ALIAS_DOMAIN` leer → PATCH `tls_method=dns-alias` 422 `tls_method_off`.
  - `testRouterUsesResolverOfMethod`: http-Host → `custom-domains`, dns-alias-Host → `custom-domains-dns`, Host mit
    `tlsCheckOk=false` → kein Router.
  - `testPlayerRoutersOnCustomHost`: geprüfter Host bekommt Router auf control für `/player.js` usw.
  - `testEmptyConfigIsEmptyObject`: ohne Hosts liefert `build()` `{}`.
  - `deploy.test.sh`: `ACME_ALIAS_DOMAIN=acme.radio.test` ok, `ACME_ALIAS_DOMAIN=foo` abgelehnt mit Meldung.
- [ ] **Schritt 2:** rot.
- [ ] **Schritt 3:** Umsetzen; `compose.yaml` bekommt den zweiten Resolver `custom-domains-dns`.
- [ ] **Schritt 4:** PHP-Tests, phpstan, Frontend-Tests, `deploy.test.sh`, `traefik.test.sh` grün.
- [ ] **Schritt 5:** Commit „Eigene Domains: TLS über HTTP oder DNS-Alias, mit Prüfung“.

### Aufgabe 5: Verteiler sendet CORS-Kopfzeilen

**Dateien:** Ändern `services/balancer/src/http.rs`; Test `services/balancer/tests/http.rs`

- Weiterleitungen zum Stream, Playlists und Status bekommen `Access-Control-Allow-Origin: *` und
  `Access-Control-Expose-Headers: icy-name, icy-genre, icy-br` (Liste als Einstellung `CORS_EXPOSE_HEADERS` in
  `config.rs`, Vorgabe wie genannt). Icecast sendet `Access-Control-Allow-Origin: *` bereits
  (`icecast/icecast.xml.template`); der Gesamtlauf prüft es.

- [ ] **Schritt 1:** Test `redirect_carries_cors_headers`: 302 auf dem Out-Host trägt beide Kopfzeilen; mit
  `CORS_EXPOSE_HEADERS=icy-name` nur diese.
- [ ] **Schritt 2:** rot (docker `rust:1-slim-trixie`, Volumes `radio-cargo-registry`, `radio-cargo-target`).
- [ ] **Schritt 3:** Umsetzen.
- [ ] **Schritt 4:** `cargo test`, `cargo fmt --check`, `cargo clippy -D warnings` grün.
- [ ] **Schritt 5:** Commit „Verteiler: CORS für den Player“.

### Aufgabe 6: Der Player (Web Component)

**Dateien:**
- Neu: `control/frontend/src/player/element.ts` (Custom Element `radio-player`, Shadow DOM),
  `src/player/audio.ts` (Wiedergabe, Ersatz, Neuverbinden, Media Session), `src/player/meter.ts` (Pegel/Spektrum,
  Messung im Browser mit Rückfall), `src/player/feed.ts` (now-playing per EventSource, Rückfall auf Abfrage),
  `src/player/styles.ts` (CSS je Stil und Form), `src/player/contrast.ts`, `src/player/loader.ts` (liest
  `data-player` vom `<script>`, holt `/player/<id>.json`, setzt das Element ein), `src/player/strings.ts` (alle Texte),
  `control/frontend/vite.player.config.ts` (Library-Build IIFE nach `../public/player/player.js`)
- Ändern: `control/frontend/package.json` (`build` baut beides; `size:player` prüft gzip ≤ 30 KB)
- Test: `control/frontend/tests/player/*.spec.ts`

**Schnittstellen:**
- Element-Attribute: `data-player`, `data-form` (überschreibt die Form, `popup` für die Popup-Seite); Eigenschaft
  `config` (Optionen aus Aufgabe 1 plus `base_url`, `streams:{<slug>: url}`) – der Baukasten setzt sie direkt.
- Ereignisse: `radio-player:state` mit `detail.state` idle|loading|playing|retrying|failed.
- Schrift: Figtree (OFL) als WOFF2-Subset Latin im Bundle (`@font-face` im Shadow DOM, Fallback `system-ui`).
- Stile wie Muster `directions.html`: Glas (Cover weichgezeichnet als Hintergrund, ohne Cover Senderfarbe),
  Konsole (matt, Signalfarbe = `accent`, Pegel im Vordergrund), Senderfarbe (Fläche in `accent`, große Titelschrift).
- Neuverbinden: Abstände `player.retry_delays` (in den Optionen mitgeliefert, Vorgabe 1, 2, 5, 10, 30 s), nach dem
  letzten Versuch Zustand `failed` mit Text „Der Stream ist gerade nicht erreichbar. Wir versuchen es gleich noch einmal.“
  und Knopf „Erneut versuchen“; AAC nicht abspielbar (`canPlayType`) → sofort `fallback_stream`.
- Pegel: `AudioContext` + `AnalyserNode` am `<audio crossOrigin="anonymous">`; liefert der Analyser
  `player.meter_probe_ms` (Vorgabe 1500) lang nur Nullen bei laufendem Ton, wechselt er auf `/now-playing/levels.json`
  (Abfrage alle `levels_poll_ms`, Vorgabe 500). Bei Stille/Pause steht die Anzeige still; `prefers-reduced-motion` →
  ruhige Balkenanzeige ohne Spitzenhaltung, 4 Bilder je Sekunde.
- Tastatur: Leertaste/Enter Wiedergabe, Pfeil hoch/runter Lautstärke ±5, `M` stumm; Knöpfe mit `aria-label`,
  laufender Titel in `aria-live="polite"`.

- [ ] **Schritt 1: Failing Tests** (jsdom, `HTMLMediaElement` und `AudioContext` als Attrappen)
  - `renders all styles and forms`: je Stil und Form ein Snapshot des Shadow-DOM-Aufbaus; `cover=false` → kein
    `img.cover`, stattdessen Logo.
  - `shows station when no track`: `track:null` → Sendername, kein „undefined“, kein leeres Bild.
  - `falls back to mp3 when aac unsupported`: `canPlayType('audio/aac')=''` → `src` ist der Ersatz-Stream.
  - `retries with configured delays then fails`: Fehlerereignisse mit Fake-Timern, Abstände `[1,2]` → zwei Versuche,
    dann `failed` mit dem Text oben.
  - `switches meter to server levels`: Analyser liefert Nullen, Ton läuft → nach 1500 ms Abfrage `/now-playing/levels.json`.
  - `missing player shows link`: `/player/<id>.json` 404 → `<a>` „Radio hören“ auf `base_url`.
  - `keyboard controls`: Leertaste startet, Pfeil runter senkt `volume` um 0,05, `M` schaltet stumm.
  - `picks readable text color`: `accent=#fed329` → Schrift dunkel; `#1b1c1e` → hell (`contrast.ts`, WCAG-Formel).
  - `media session`: `navigator.mediaSession.metadata` trägt Titel, Künstler, Cover.
- [ ] **Schritt 2:** `npm test -- player` rot.
- [ ] **Schritt 3:** Umsetzen.
- [ ] **Schritt 4:** `npm test`, `vue-tsc -b`, `npm run build`, `npm run size:player` (≤ 30 KB gzip) grün.
- [ ] **Schritt 5:** Commit „Player als Web Component“.

### Aufgabe 7: Baukasten in der Oberfläche

**Dateien:**
- Neu: `control/frontend/src/views/station/PlayersTab.vue`, `control/frontend/src/components/PlayerEmbedCode.vue`
- Ändern: Reiterliste der Senderseite (`StationView.vue`), `types.ts` (`PlayerWidget`, `PlayerOptions`), `api.ts`
- Test: `control/frontend/tests/players.spec.ts`

**Schnittstellen:**
- Konsumiert: API aus Aufgabe 1; `<radio-player>` aus Aufgabe 6 (Import von `@/player/element`, Eigenschaft `config`).
- Reiter „Player“: Liste der Player (Name, `src`, Form, Zustand als Icon), „Player anlegen“, Formular in Gruppen
  Aussehen (Stil, Form, Ecke, Abstand, Hell/Dunkel, Farben, Logo, Cover, Pegelanzeige) – Inhalt (Stream, Ersatz,
  Verlauf und Länge, Hörerzahl, Knopftext, Startlautstärke) – Statistik (`src`).
- Live-Vorschau rechts auf einer angedeuteten Gastseite, hell und dunkel umschaltbar.
- Einbettungscode mit Kopierknopf in drei Fassungen: „Immer aktuell“ (`/player.js`), „Feste Version“
  (`/player-<version>.js` mit `integrity` und `crossorigin="anonymous"`), „Popup-Link“.
- Kontrastwarnung: „Die Schrift auf dieser Farbe hat nur 2,1:1 Kontrast, nötig sind 4,5:1. Der Player wählt dann
  selbst helle oder dunkle Schrift.“
- Design: Werkbank (Skill `bright-color-design`), Tabellen auf dem Handy zweizeilig, Zustände als Icons.

- [ ] **Schritt 1: Failing Tests**: Anlegen schickt POST mit Vorgaben; Ändern von „Cover anzeigen“ aktualisiert die
  Vorschau ohne Speichern; Speichern schickt PATCH nur mit geänderten Feldern; Einbettungscode enthält `data-player`
  und bei fester Version `integrity="sha384-`; Kontrastwarnung erscheint bei `#fed329` auf Weiß; 422 zeigt die
  Meldung der API am Feld.
- [ ] **Schritt 2:** rot. **Schritt 3:** Umsetzen. **Schritt 4:** `npm test`, `vue-tsc -b` grün.
- [ ] **Schritt 5:** Commit „Baukasten für Player“.

### Aufgabe 8: Gesamtlauf, Bilder, Doku

**Dateien:** `tests/e2e/streams.sh`, `deploy/test/compose.yaml`, `README.md`, `deploy/origin/README.md`

- [ ] **Schritt 1:** Gesamtlauf ergänzen: Player per API anlegen; `https://e2e.out.radio.test/player.js` 200 mit
  `Access-Control-Allow-Origin: *`; `/player/<id>.json` 200; `/now-playing.json?player=<id>` enthält `station.name`;
  Popup 200; 302 des Streams trägt CORS; abgeschalteter Player → 404.
- [ ] **Schritt 2:** `bash tests/e2e/streams.sh` grün.
- [ ] **Schritt 3:** Bilder mit `shoot.mjs` von einer Testseite mit allen drei Stilen in allen Formen, hell und
  dunkel, Handy und Desktop, plus Baukasten; neben die Muster `directions.html` legen und Abweichungen notieren.
- [ ] **Schritt 4:** README: Abschnitt „Player einbetten“ (Baukasten, drei Fassungen des Codes, `src`, Datenschutz:
  keine Cookies, Cover-Quelle); Glossar „Player“, „Einbettungscode“; Betreiber-README: Traefik-Router, Einstellungen.
- [ ] **Schritt 5:** Commit „Player: Gesamtlauf und Anleitung“; Pull Request mit Label `minor`.
