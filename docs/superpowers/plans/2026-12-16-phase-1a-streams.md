# Phase 1a „Streams“ – Bauplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ein Sender verbindet sein Sendeprogramm mit der Plattform, die Plattform liefert je Sender HE-AAC, AAC-LC und MP3 über einen Verteiler aus, und Sender verwalten das in einer Weboberfläche im Werkbank-Design.

**Architecture:** `control` (Symfony 7.4 + Vue 3) hält alle Daten und erzeugt je Sender ein Liquidsoap-Skript. `encoder-agent` (Rust) holt die Skripte und führt je Sender einen Liquidsoap-Prozess, der an den Origin-Icecast sendet. `balancer` (Rust) beantwortet alle Hörer-Adressen mit einer Weiterleitung zum Origin und kennt eigene Domains, Altadressen und Statusadressen. Alles läuft per Docker Compose auf einem Host hinter Traefik.

**Tech Stack:** PHP 8.4, Symfony 7.4, Doctrine ORM 3, PostgreSQL 17 (auch Cache, Sitzungen und Warteschlange), Symfony Messenger und Scheduler, Vue 3 + TypeScript + Vite + Vitest, Rust (stabil, Edition 2024, tokio 1, axum, reqwest), Liquidsoap 2.x mit FDK-AAC (über opam gebaut), Icecast 2.4, Traefik 3, GitHub Actions, GHCR.

**Spec:** `docs/superpowers/specs/2026-12-16-radio-platform-design.md`

**Öffentliches Repository:** Das Encoder-Image (Liquidsoap mit FDK-AAC) wird nicht verteilt, weil sich die Lizenz von FDK-AAC nicht mit der GPL von Liquidsoap verträgt: `deploy.sh` baut es auf dem Server aus dem Quelltext der Version. Die Images `control`, `icecast` und `balancer` sind öffentlich. Interne Angaben (Adressen der Server, Zugänge, Hörerzahlen) stehen nie im Repository.

**Abweichung vom Entwurf, bewusst:** In Phase 1a holt der Verteiler seine Zuordnungen per API von `control` und hält eine Kopie auf der Platte. Consul kommt erst in Phase 2 mit den Edges dazu. Das Verhalten ist dasselbe: Fällt `control` aus, verteilt der Verteiler mit dem letzten Stand weiter.

## Abweichungen beim Bau

- 16.12.2026: Phase 1a läuft ohne Valkey. Cache (`doctrine_dbal`), Sitzungen (`PdoSessionHandler`) und Messenger
  (Doctrine-Transport) liegen in PostgreSQL. Valkey kommt mit Phase 1b, wenn die Statistik schnelle Zähler braucht.
- 16.12.2026: Das Repository ist öffentlich; die CI läuft auf GitHub-eigenen Rechnern (`vars.CI_RUNNER`).
- 16.12.2026: Das Encoder-Abbild mit FDK-AAC liegt in keiner Registry. Ein Paket, das ein öffentliches Repository mit
  dem `GITHUB_TOKEN` in GHCR hochlädt, ist selbst öffentlich; so lag das Abbild von 0.2.0 kurz öffentlich, bis die
  Prüfung nach dem Hochladen den Lauf abbrach. Seitdem baut `deploy.sh` den Encoder auf dem Server aus dem Tag
  `v<version>` in `ENCODER_SOURCE`, bevor es sichert und umschaltet. `images.yml` baut nur noch `control`, `icecast` und
  `balancer`. Zwei Wächter halten das fest: `tests/guards/encoder-not-published.sh` (kein Workflow lädt den Encoder
  hoch, läuft in der CI) und `encoder-guard.yml` (prüft ohne Anmeldung, dass GHCR kein Encoder-Abbild ausliefert).
- 16.12.2026: Die Domain der Plattform steht noch nicht fest. Alle Adressen hängen an `PLATFORM_DOMAIN`, das
  Zertifikat ist ein Wildcard über DNS-01.
- 16.12.2026: `control` läuft auf FrankenPHP (ein Abbild für Web, Worker und Migration) statt nginx + PHP-FPM.
  Die Zeitzone kommt aus `PHP_TIMEZONE` (Vorgabe Europe/Berlin), weil Tagesspitzen nach Ortszeit zählen.
- 16.12.2026: Durchleitung ohne Neukodierung gibt es nur für MP3. Liquidsoap 2.4 verlangt dafür eigene Bausteine:
  `on_metadata(synchronous=true, …)`, `send_icy_metadata=true`, der Inline-Encoder ohne `format=` und eine eigene
  Instanz der Ersatzquelle für den durchgeleiteten Zweig, weil der Encoder einen eigenen Takt führt.
- 16.12.2026: Ein kaputtes Paket der Quelle beendete den ganzen Encoder (`Avutil.Error`). Der Takt jeder Quelle hat
  jetzt einen Fehlerhandler (`clock.assign_new(on_error=…)`). Liquidsoap 2.4 hängt dabei den Decoder vom Takt ab
  (`wrap_errors` in `clock.ml`); danach leert er den 12-Sekunden-Puffer der Quelle jedes Mal sofort, und die Sendung
  fällt im Zwölf-Sekunden-Takt auf die Ersatzquelle zurück, bis der Prozess neu startet. Ein neues Verbinden der
  Quelle hilft nicht. Der Handler meldet den Fehler deshalb und beendet den Prozess mit Code 75; der encoder-agent
  startet ihn neu. Der Lauf `encoder/tests/integration.sh` prüft Fehler, Neustart, Durchleitung und Aussetzer mit
  einer absichtlich gestörten Shoutcast-Quelle, die sich wie ein Sendeprogramm neu verbindet.
- 16.12.2026: Shoutcast-v1-Quellen melden sich ohne Mountpoint an; der Harbor lauscht für sie auf `/`.
- 16.12.2026: Jede Weitergabe an fremde Server läuft über einen Puffer mit eigenem Takt. Ein Ziel, das nicht
  antwortet, hält so die Streams des Senders nicht mehr an.
- 16.12.2026: Der balancer leitet bei `delivery_mode=proxy` an `BALANCER_PROXY_ORIGIN_URL` (intern), Weiterleitungen
  zeigen auf `ORIGIN_PUBLIC_URL`. Statusseiten (7.html, currentsong, status-json.xsl, played.html) beantwortet
  `control` unter `/status/{slug}/{format}`, der balancer reicht sie durch.
- 16.12.2026: Live-Daten stehen im Reiter „Live“ der Senderseite statt in einer eigenen Seite. Der Scheduler tickt im
  kleinsten erlaubten Abstand; die Handler prüfen den eingestellten Abstand selbst, damit Änderungen ohne Neustart
  wirken.
- 16.12.2026: Domains und Umzugsliste sind Reiter der Senderseite („Domains“, „Umzug“). Altadressen hängen nur an
  eigenen Domains des Senders oder an freigegebenen Ports. Domains unter `PLATFORM_DOMAIN` brauchen keinen Eintrag.
  Traefik bekommt nur Domains mit bestandener DNS-Prüfung; die Prüfung läuft alle
  `delivery.dns_recheck_interval_seconds` erneut. Name und Einstiegspunkte für Traefik stehen in `TRAEFIK_*`.

## Global Constraints

- Bezeichner, Routen, Pfade, Abfrageparameter, Tabellen, Spalten, Einstellungsschlüssel, Umgebungsvariablen: englisch. Oberfläche, Meldungen, Mails, Logs für Betreiber, Doku: deutsch mit echten Umlauten. Kommentare und Commit-Messages: deutsch.
- Jede Schwelle, Frist, Grenze, Liste und Adresse ist eine Einstellung mit Vorgabe. Vorgaben stehen in `control/src/Settings/Definitions.php` (Laufzeit-Einstellungen) oder `.env.example` (Einstellungen für das Ausrollen). Jede hat Grenzen, Prüfung mit deutscher Fehlermeldung und Beschreibung. Tests prüfen auch einen anderen Wert als die Vorgabe.
- Fehlermeldungen nennen Ursache und nächsten Schritt. API-Fehler: `{"error": {"code": "<english_code>", "message": "<deutscher Text>"}}`. Das Frontend übersetzt HTML-Fehlerseiten, Statuscodes, Zeitüberschreitung und Netzfehler in deutsche Meldungen.
- Jede Meldung, die eine Mail ankündigt, enthält den Spam-Hinweis aus `App\Shared\Mail\SpamFolderNotice::TEXT`. Ein Wächter-Test erzwingt das.
- Ersteinrichtung: Ohne Administrator führt jeder Aufruf auf `/setup` mit Einrichtungscode, danach 404. `/healthz`, `/api/`, `/status/`, statische Pfade bleiben erreichbar.
- Versionen vergibt die CI: Pull Requests ändern `VERSION` und Tags nie, Stufe als Label `major`/`minor`/`patch`, Platzhalter `0.1.0` in Texten.
- Tests gegen echtes PostgreSQL 17, nie gegen eine gemockte Datenbank.
- Oberfläche: Werkbank-Design (Skill `bright-color-design`, Ausprägung Werkbank, hell und dunkel; Farbwelt `werkbank` des Invoicers, Abschnitt `:root[data-skin='werkbank']` in dessen `frontend/src/style.css`). Zustände als Icons, Tabellen auf dem Handy zweizeilig (Titel oben, Rest klein darunter).
- Geheimnisse, die beim Bauen oder Ausrollen entstehen, sofort in den Tresor (Sammlung „Agent“), nie in Chat, Commit oder Protokoll.
- Nebenfunde werden Issues in `brightcolor/radio-platform`.
- Bekannte Fallen: Eine Firewall mit `lazy: true` fängt fremde Bearer-Tokens ab (interne Firewall zustandslos und ohne `lazy`); UUID-Parameter in Doctrine mit Typ binden; nach einem SQL-Fehler ist die PostgreSQL-Transaktion abgebrochen; im Test `DATABASE_URL` auf die Testdatenbank umschalten und den Kernel vor `createClient()` booten; unter Windows fehlt das Ausführbar-Bit (`git update-index --chmod=+x`); `pg_dump` endet mit `\unrestrict`, also die ganze Datei prüfen; Tags einzeln pushen; `gh run watch` meldet Erfolg zu früh, Ergebnis mit `gh run view` prüfen.

## Review Focus

1. **Titel mit Umlauten aus Shoutcast-Quellen:** RadioBOSS schickt ICY-Metadaten oft in ISO-8859-1. `/currentsong`, `played.html` und die Live-Ansicht müssen „Mötley Crüe“ korrekt zeigen. Test in Task 7 (Skript setzt Zeichensatz) und Task 12 (Ausgabe in UTF-8).
2. **`control` fällt aus:** Hörer hören weiter, der Verteiler verteilt mit dem letzten Stand, `encoder-agent` lässt laufende Prozesse laufen. Tests in Task 9 und Task 11.
3. **Wackelnde Quelle:** Ein Sendeprogramm, das sich alle 20 Sekunden neu verbindet, löst höchstens eine Alarm-Mail je `alerts.repeat_interval` aus, eine Trennung unter `alerts.source_down_after` keine. Test in Task 13.
4. **Alte Shoutcast-Pfade:** Hörer rufen `/;`, `/;stream.mp3`, `/visador.mp3/` oder Hostnamen in Großbuchstaben auf. Alle landen auf dem zugeordneten Stream. Test in Task 11.
5. **Quelle sendet ein anderes Format als eingetragen:** Die Durchleitung wird abgeschaltet und der Stream neu kodiert, die Live-Ansicht nennt den Unterschied. Test in Task 7.

## Pull Requests

| PR | Tasks | Label |
|---|---|---|
| A „Grundgerüst der Steuerung“ | 2–5 | minor |
| B „Annahme und Kodierung“ | 6–10 | minor |
| C „Verteiler, Status, Alarme, Domains“ | 11–14 | minor |
| D „Ausrollen“ | 15 | minor |

Task 1 geht als erster Commit direkt nach `main`. Jeder PR bekommt sofort Auto-fix. Ist die CI grün, wird gemergt. Ausgerollt wird erst mit Task 16.

---

### Task 1: Repository, Versionsablauf, CI-Gerüst

**Files:**
- Create: `VERSION` (Inhalt `0.0.0`), `README.md`, `CLAUDE.md`, `.gitignore`, `.gitattributes` (`* text=auto eol=lf`)
- Create: `bin/next-version` (Kopie aus `lobecaOS/bin/next-version`), `tests/next-version.sh`
- Create: `.github/workflows/release.yml` (nach `lobecaOS/.github/workflows/release.yml`), `.github/workflows/ci.yml` (Gerüst mit Job `version-script`)

**Interfaces:**
- Produces: `bin/next-version <VERSION> [<labels>]` → nächste Version auf stdout; README-Abschnitt „Version und Tag“ mit `0.1.0`; CI-Jobs laufen auf `${{ vars.CI_RUNNER || 'ubuntu-latest' }}`.

- [ ] **Step 1:** `git init` im Projektordner, Zweig `main`. Spec und dieser Plan liegen schon unter `docs/`.
- [ ] **Step 2: Test für die Versionsrechnung schreiben** (`tests/next-version.sh`, Bash, bricht beim ersten Fehler ab):

```bash
check "0.0.0" ""            "0.0.1"
check "0.4.2" "minor"       "0.5.0"
check "0.4.2" "patch,major" "1.0.0"
check "1.2.3" "Minor, docs" "1.3.0"
fails "1.2"   ""            # Fehlermeldung nennt "MAJOR.MINOR.PATCH"
```

- [ ] **Step 3:** `bash tests/next-version.sh`. Erwartet: FAIL, `bin/next-version` fehlt.
- [ ] **Step 4:** `bin/next-version` aus lobecaOS übernehmen, Hinweis auf README-Abschnitt anpassen. Ausführbar-Bit im Index setzen: `git update-index --chmod=+x bin/next-version`.
- [ ] **Step 5:** `bash tests/next-version.sh`. Erwartet: alle 5 Fälle ok.
- [ ] **Step 6:** `release.yml` übernehmen. Anpassungen: Git-Name `radio-platform-release`; ersetzt `0.1.0` in `README.md` und `control/docs/*.md`, falls vorhanden; Tag-Nachricht `Version $NEW: $TITLE`. `ci.yml`: Auslöser `pull_request` nach `main`, Job `version-script` führt `tests/next-version.sh` aus.
- [ ] **Step 7:** `README.md` (Zweck, Aufbau in fünf Zeilen, Abschnitt „Version und Tag“ wie in lobecaOS, Abschnitt „Ersteinrichtung“ als Platzhalter für Task 15) und `CLAUDE.md` (Projektregeln aus den Global Constraints, Verweis auf Spec und Plan).
- [ ] **Step 8:** Öffentliches Repository anlegen und pushen: `gh repo create brightcolor/radio-platform --public --source . --push`. Labels anlegen: `gh label create major|minor|patch` (Farben frei).
- [ ] **Step 9:** CI-Rechner: Das Repository ist öffentlich, die Jobs laufen auf GitHub-eigenen Rechnern (`${{ vars.CI_RUNNER || 'ubuntu-latest' }}`), für öffentliche Repos kostenlos. Eigene Runner bekommt ein öffentliches Repository nicht, weil Pull Requests aus Forks darauf Code ausführen könnten. In den Einstellungen des Repos: Freigabe der Abläufe für alle externen Beitragenden verlangen.
- [ ] **Step 10: Commit**

```bash
git add -A
git commit -m "Grundgerüst: Versionsablauf, CI, Entwurf und Plan Phase 1a"
git push -u origin main
```

Danach Zweig `feat/control-foundation` für PR A.

---

### Task 2: `control` – Symfony-Grundgerüst, Entwicklungsumgebung, Einstellungen

**Files:**
- Create: `control/` (Symfony 7.4 Skeleton mit `doctrine/orm`, `doctrine-migrations-bundle`, `security-bundle`, `messenger` (Doctrine-Transport), `scheduler`, `mailer`, `validator`, `serializer`, `uid`, `rate-limiter`, `monolog-bundle`, `twig-bundle`, `http-client`, `process`; dev: `phpunit`, `phpstan`)
- Create: `control/src/Settings/Definitions.php`, `SettingDefinition.php`, `SettingsRegistry.php`, `Setting.php` (Entity, Tabelle `settings`), `SettingValidationError.php`
- Create: `control/src/Shared/Presentation/HealthController.php`, `control/src/Shared/Presentation/ApiErrorSubscriber.php`
- Create: `deploy/dev/compose.yaml` (php 8.4-fpm mit pdo_pgsql, intl, ffmpeg; nginx; postgres:17; mailpit), `control/docker/Dockerfile` (mehrstufig wie `invoicer/docker/Dockerfile`: Node-Stufe auf `node:22-bookworm-slim`, PHP-Stufe)
- Test: `control/tests/Settings/SettingsRegistryTest.php`, `control/tests/Shared/HealthTest.php`
- Modify: `.github/workflows/ci.yml` (Job `control`: PHP 8.4, Dienst `postgres:17`, `composer install`, `bin/phpunit`, `vendor/bin/phpstan analyse` Stufe 8)

**Interfaces:**
- Produces: `SettingsRegistry::get(string $key): int|string|bool|array`, `SettingsRegistry::set(string $key, mixed $value, User $actor): void` (wirft `SettingValidationError` mit deutscher `getMessage()`), `SettingsRegistry::all(): list<array{key:string, value:mixed, default:mixed, description:string, min?:int, max?:int}>`.
- Produces: `SettingDefinition(string $key, string $type /* int|string|bool|list */, mixed $default, string $description, ?int $min = null, ?int $max = null, ?\Closure $validate = null)`.
- Produces: `GET /healthz` → 200 `{"status":"ok"}`, mit Datenbankprüfung; 503 mit deutscher Meldung, wenn PostgreSQL nicht antwortet.
- Produces: `ApiErrorSubscriber` formt jede Ausnahme unter `/api/` in `{"error":{"code","message"}}`; unbekannte Ausnahmen → `internal_error`, „Etwas ist auf dem Server schiefgelaufen. Versuch es noch einmal; bleibt der Fehler, melde dich mit der Fehlerkennung <id>.“ plus Log mit Kennung.

Vorgaben in `Definitions.php` (alle Laufzeit-Einstellungen dieser Phase, spätere Tasks lesen nur `get()`):

| Schlüssel | Typ | Vorgabe | Grenzen |
|---|---|---|---|
| `auth.password_min_length` | int | 12 | 8–128 |
| `auth.login_attempts` | int | 10 | 3–100 (je 15 min und Adresse) |
| `auth.invitation_ttl_hours` | int | 168 | 1–720 |
| `auth.password_reset_ttl_minutes` | int | 60 | 10–1440 |
| `setup.exempt_paths` | list | `/healthz`, `/api/`, `/status/`, `/app/`, `/favicon` | 1–50 Einträge |
| `encoder.source_timeout_seconds` | int | 10 | 2–120 |
| `encoder.silence_after_seconds` | int | 30 | 5–600 |
| `encoder.icy_metadata_charset` | string | `ISO-8859-1` | `ISO-8859-1`, `UTF-8`, `Windows-1252` |
| `encoder.metadata_charset` | string | `UTF-8` | dieselben |
| `encoder.fallback_max_upload_mb` | int | 50 | 1–500 |
| `live.poll_interval_seconds` | int | 10 | 2–300 |
| `status.played_history_size` | int | 10 | 1–50 |
| `alerts.source_down_after_seconds` | int | 60 | 10–3600 |
| `alerts.repeat_interval_seconds` | int | 900 | 60–86400 |
| `distribution.channels` | list | `web=Web-Player`, `app=App`, `radiode=radio.de`, `tunein=TuneIn`, `alexa=Alexa`, `other=Sonstige` | Schlüssel `[a-z0-9]{2,20}` |

- [ ] **Step 1:** Skeleton anlegen (`composer create-project symfony/skeleton:"7.4.*" control`), Pakete installieren, Dev-Compose starten: `docker compose -f deploy/dev/compose.yaml up -d`.
- [ ] **Step 2: Failing tests schreiben**

```php
public function testDefaultIsReturnedWithoutStoredValue(): void
{ self::assertSame(60, $this->registry->get('alerts.source_down_after_seconds')); }

public function testStoredValueOverridesDefault(): void
{ $this->registry->set('alerts.source_down_after_seconds', 120, $this->operator);
  self::assertSame(120, $this->registry->get('alerts.source_down_after_seconds')); }

public function testValueOutsideBoundsIsRejectedWithGermanMessage(): void
{ $this->expectExceptionMessage('Der Wert für „Alarm nach Ausfall“ muss zwischen 10 und 3600 Sekunden liegen.');
  $this->registry->set('alerts.source_down_after_seconds', 5, $this->operator); }

public function testUnknownKeyIsRejected(): void   // Meldung nennt den Schlüssel
public function testChangeIsAudited(): void        // erst nach Task 3 aktiv: markTestSkipped bis AuditRecorder existiert
public function testHealthReturnsOk(): void        // GET /healthz → 200, {"status":"ok"}
```

- [ ] **Step 3:** `docker compose -f deploy/dev/compose.yaml exec php bin/phpunit`. Erwartet: FAIL (Klassen fehlen).
- [ ] **Step 4:** Registry, Definitionen, Entity, Migration, Health und Fehler-Subscriber umsetzen. Jede Definition bekommt einen deutschen Anzeigenamen (`label`) für die Meldungen.
- [ ] **Step 5:** Tests laufen grün, `vendor/bin/phpstan analyse` ohne Fehler.
- [ ] **Step 6: Commit** `git commit -m "control: Symfony-Grundgerüst, Einstellungen mit Vorgaben, Health"`

---

### Task 3: Konten, Anmeldung, Ersteinrichtung, Audit

**Files:**
- Create: `control/src/Accounts/Domain/User.php` (Tabelle `users`: `id` UUID, `email` eindeutig, `name`, `password_hash`, `is_operator`, `created_at`), `Membership.php` (Tabelle `memberships`: `user_id`, `station_id`, `role` = `station_admin`|`station_team`; Fremdschlüssel auf `stations` kommt in Task 6, bis dahin ohne)
- Create: `control/src/Accounts/Application/SetupCode.php`, `control/src/Accounts/Presentation/SetupCodeCommand.php` (`app:setup-code`), `SetupController.php`, `AuthController.php`, `control/src/Accounts/Infrastructure/SetupGateSubscriber.php`
- Create: `control/src/Shared/Application/AuditRecorder.php`, `control/src/Shared/Domain/AuditEvent.php` (Tabelle `audit_events`: `id`, `actor_id` NULL, `action`, `subject_type`, `subject_id`, `data` JSONB, `created_at`)
- Modify: `control/config/packages/security.yaml` (Firewall `main` mit JSON-Login und Sitzung; Firewall `internal` für `^/api/internal` zustandslos mit Token, siehe Task 7)
- Test: `control/tests/Accounts/SetupTest.php`, `AuthTest.php`, `control/tests/Shared/AuditRecorderTest.php`

**Interfaces:**
- Produces: `SetupCode::current(): string` (erzeugt beim ersten Aufruf 24 Zeichen aus `[A-HJ-NP-Z2-9]`, gespeichert in `%kernel.project_dir%/var/setup-code` mit Rechten 600, schreibt beim Erzeugen eine Zeile ins Log: „Einrichtungscode für die Ersteinrichtung: …“), `SetupCode::consume(): void`.
- Produces: `POST /api/setup` `{code, name, email, password}` → 201 und angemeldet; 403 `setup_code_invalid` „Der Einrichtungscode stimmt nicht. Hol ihn mit `bin/console app:setup-code` auf dem Server.“; 404, sobald ein Betreiber existiert. `GET /setup` liefert die SPA, danach 404.
- Produces: `POST /api/login` `{email, password}`, `POST /api/logout`, `GET /api/me` → `{id, name, email, is_operator, memberships: [{station, role}]}`.
- Produces: `AuditRecorder::record(?User $actor, string $action, string $subjectType, ?string $subjectId, array $data = []): void`.
- Produces: `PasswordPolicy::check(string $password): ?string` (deutsche Meldung oder null; liest `auth.password_min_length`).

- [ ] **Step 1: Failing tests**

```php
testWithoutOperatorEveryPageRedirectsToSetup()       // GET /stations → 302 /setup
testExemptPathsStayReachableDuringSetup()            // /healthz 200, /api/me 401 (nicht 302)
testExemptPathsFollowSetting()                       // setup.exempt_paths ohne /status/ → /status/x leitet auf /setup
testSetupWithWrongCodeIsRejected()                   // 403, code setup_code_invalid
testSetupCreatesLoggedInOperatorAndAudits()          // 201, /api/me is_operator=true, audit action "setup.completed"
testSetupIsGoneOnceOperatorExists()                  // GET /setup 404, POST /api/setup 404
testSetupEnforcesPasswordPolicy()                    // 11 Zeichen → 422 mit Meldung aus PasswordPolicy
testLoginIsRateLimited()                             // 11. Fehlversuch → 429 mit Meldung „Zu viele Versuche …“
testSetupCodeCommandPrintsSameCodeTwice()
```

- [ ] **Step 2:** Tests laufen rot.
- [ ] **Step 3:** Umsetzen. Rate-Limiter für `/api/login` und `/api/setup` liest `auth.login_attempts`. Der Gate-Subscriber prüft „gibt es einen Betreiber“ einmal je Anfrage über eine schlanke Abfrage.
- [ ] **Step 4:** Tests grün. Den in Task 2 übersprungenen Audit-Test aktivieren, er läuft grün.
- [ ] **Step 5: Commit** `git commit -m "control: Konten, Anmeldung, Ersteinrichtung mit Einrichtungscode, Audit"`

---

### Task 4: Oberfläche – Vue-Gerüst im Werkbank-Design, Ersteinrichtung und Anmeldung

**Files:**
- Create: `control/frontend/` (Vite, Vue 3, TypeScript, vue-router, Vitest; Build nach `control/public/app`, wie in `invoicer/frontend/vite.config.ts`)
- Create: `control/frontend/src/assets/` mit `bc-tokens.css`, `bc-workbench.css`, `bc-fonts.css` und Schriften aus dem Skill `bright-color-design` (`assets/css`, `assets/fonts`, mit Lizenztexten)
- Create: `control/frontend/src/style.css` (Werkbank-Farbwelt hell und dunkel nach dem Invoicer: Onyx-Menü in beiden Modi, Band in vier Farben oben, rosa Quadrat vor `h1`, gelber Hauptknopf, Anton-Versalien für Titel und Produktname)
- Create: `control/frontend/src/App.vue`, `src/layout/Shell.vue` (Seitenleiste, Kopf, Umschalter hell/dunkel mit Speicherung in `localStorage`), `src/api.ts`, `src/router.ts`, `src/views/SetupView.vue`, `src/views/LoginView.vue`, `src/views/HomeView.vue`
- Create: `control/src/Shared/Presentation/SpaController.php` (liefert `public/app/index.html` für alle Nicht-API-Pfade)
- Test: `control/frontend/src/api.test.ts`, `control/frontend/src/layout/Shell.test.ts`
- Modify: `.github/workflows/ci.yml` (Job `frontend`: `npm ci`, `npx vue-tsc -b`, `npx vitest run`, `npm run build`)

**Interfaces:**
- Consumes: Endpunkte aus Task 3.
- Produces: `api<T>(method: string, path: string, body?: unknown): Promise<T>`; wirft `ApiError { status: number; code: string; message: string }` mit deutscher Meldung.
- Produces: Seitenvorlage `<PageTitle>` (h1 mit rosa Quadrat), `<PrimaryButton>`, `<StatusIcon state="ok|warn|error|off">` mit Textalternative.

- [ ] **Step 1:** Vor dem Bauen den Skill `bright-color-design` laden und die Ausprägung Werkbank lesen.
- [ ] **Step 2: Failing tests**

```ts
it('übersetzt eine HTML-Fehlerseite in eine deutsche Meldung', ...)   // 502 text/html → message enthält „Server“ und „später“
it('übersetzt eine Zeitüberschreitung', ...)                          // AbortError → „antwortet nicht“
it('übernimmt die Meldung aus {"error":{…}}', ...)
it('Shell zeigt den Produktnamen in Versalien und das Band', ...)
it('Umschalter setzt data-theme und merkt ihn sich', ...)
```

- [ ] **Step 3:** `npx vitest run`. Erwartet: FAIL.
- [ ] **Step 4:** Umsetzen. Ersteinrichtung: Felder Einrichtungscode, Name, E-Mail, Passwort; Hinweis auf `bin/console app:setup-code`. Anmeldung mit verständlichen Fehlermeldungen.
- [ ] **Step 5:** Tests grün, `vue-tsc -b` ohne Fehler, `npm run build` erzeugt `control/public/app/index.html`.
- [ ] **Step 6: Sichtprüfung:** Dev-Umgebung starten, `/setup` und nach der Einrichtung `/` im Browser-Pane hell und dunkel aufnehmen und neben die Werkbank-Bilder des Invoicers legen (`invoicer/docs/handbuch/bilder/01-05-skin-werkbank.webp`, `…-dunkel.webp`). Abweichungen mit Grund in die PR-Beschreibung.
- [ ] **Step 7: Commit** `git commit -m "control: Oberfläche im Werkbank-Design, Ersteinrichtung und Anmeldung"`

---

### Task 5: Einladungen, Passwort vergessen, Spam-Hinweis mit Wächter, Einstellungen und Audit in der Oberfläche

**Files:**
- Create: `control/src/Shared/Mail/SpamFolderNotice.php` (`const TEXT = 'Falls die Mail nicht ankommt, sieh bitte auch im Spam- oder Werbeordner nach.'`)
- Create: `control/src/Accounts/Domain/Invitation.php` (Tabelle `invitations`: `token_hash`, `email`, `station_id` NULL, `role`, `invited_by`, `expires_at`, `accepted_at`), `PasswordReset.php` (Tabelle `password_resets`)
- Create: `control/src/Accounts/Presentation/InvitationController.php`, `PasswordResetController.php`, `control/templates/mail/invitation.txt.twig`, `password_reset.txt.twig`
- Create: `control/src/Shared/Presentation/MetaController.php` (`GET /api/meta` → `{spam_folder_notice, version}`)
- Create: `control/frontend/src/views/InviteAcceptView.vue`, `PasswordForgotView.vue`, `PasswordResetView.vue`, `src/components/MailSentNotice.vue` (zeigt Meldung plus Text aus `/api/meta`)
- Create: `control/src/Settings/Presentation/SettingsController.php` (`GET /api/settings`, `PATCH /api/settings/{key}`, nur Betreiber), `control/src/Shared/Presentation/AuditController.php` (`GET /api/audit?page=`, nur Betreiber), `control/frontend/src/views/operator/SettingsView.vue` (je Einstellung Beschreibung, Vorgabe, Grenzen, Fehlermeldung am Feld), `AuditView.vue`
- Test: `control/tests/Accounts/InvitationTest.php`, `PasswordResetTest.php`, `control/tests/Guards/SpamFolderNoticeGuardTest.php`, `control/tests/Settings/SettingsApiTest.php`

**Interfaces:**
- Produces: `POST /api/invitations` `{email, station?, role}` (Betreiber für alles, `station_admin` für den eigenen Sender) → 201 `{message}`, Meldung endet mit `SpamFolderNotice::TEXT`. `GET /api/invitations/{token}`, `POST /api/invitations/{token}/accept` `{name, password}`.
- Produces: `POST /api/password/forgot` `{email}` → immer 202 mit derselben Meldung plus Spam-Hinweis (verrät nicht, ob es das Konto gibt). `POST /api/password/reset` `{token, password}`.
- Produces: `<MailSentNotice :message="…" />` für jede spätere Mail-Ankündigung in der Oberfläche.

- [ ] **Step 1: Failing tests**

```php
testInvitationMailIsSentAndResponseContainsSpamNotice()
testStationAdminCannotInviteForOtherStation()        // 403 mit Meldung
testExpiredInvitationIsRejected()                    // nach auth.invitation_ttl_hours; Test setzt 1 h und verschiebt die Uhr
testForgotPasswordAnswersSameForUnknownEmail()
testResetTokenWorksOnceAndExpires()                  // nach auth.password_reset_ttl_minutes
// Wächter: findet in control/src, control/templates, control/frontend/src jede Datei, deren Text eine Mail
// ankündigt (Muster: /(Mail|E-Mail)[^.]{0,60}(geschickt|verschickt|zugeschickt|kommt|senden wir|erhältst)/iu),
// und verlangt dort SpamFolderNotice, spam_folder_notice oder <MailSentNotice. Gegenprobe im Test:
// eine Beispieldatei ohne Hinweis lässt den Wächter rot werden.
testEveryMailAnnouncementCarriesSpamFolderNotice()
testGuardDetectsMissingNotice()
testOperatorChangesSettingAndSeesValidationMessage()   // PATCH mit 5 für alerts.source_down_after_seconds → 422, Meldung aus Task 2
testNonOperatorCannotReadSettingsOrAudit()             // 403
```

- [ ] **Step 2:** Tests rot.
- [ ] **Step 3:** Umsetzen. Tokens nur als SHA-256 speichern. Mails als Text, deutsch, mit Ablaufzeit in Worten.
- [ ] **Step 4:** Tests grün, Mail kommt in Mailpit an.
- [ ] **Step 5: Commit**, dann PR A öffnen: `gh pr create --label minor --title "Grundgerüst der Steuerung" …`, Auto-fix einschalten, bei grüner CI mergen.

---

### Task 6: Sender, Stream-Vorlagen, Streams, Rechte

Zweig `feat/encoding` für PR B.

**Files:**
- Create: `control/src/Stations/Domain/Station.php` (Tabelle `stations`), `StreamTemplate.php` (`stream_templates`), `StationStream.php` (`station_streams`), `control/src/Stations/Application/PortAllocator.php`, `control/src/Stations/Infrastructure/StationVoter.php`
- Create: `control/src/Stations/Presentation/StationController.php`, `StreamTemplateController.php`
- Create: Migration mit drei Vorlagen als Startdaten (siehe unten)
- Create: `control/frontend/src/views/stations/StationListView.vue`, `StationCreateView.vue`, `StationStreamsView.vue`, `TeamView.vue`, `src/views/operator/StreamTemplatesView.vue`
- Create: `control/src/Stations/Presentation/MemberController.php` (`GET /api/stations/{slug}/members`, `PATCH …/members/{userId}` Rolle, `DELETE …/members/{userId}`; Einladen über Task 5)
- Test: `control/tests/Stations/StationTest.php`, `PortAllocatorTest.php`, `StationVoterTest.php`, `control/frontend/src/views/stations/StationStreamsView.test.ts`

**Interfaces:**
- Produces: `Station` mit `id` UUID, `slug` (`[a-z0-9-]{2,40}`, eindeutig), `name`, `source_mode` (`push`|`pull`), `source_protocol` (`icecast`|`shoutcast`), `pull_url` NULL, `source_password` (verschlüsselt, Symfony-Secret `APP_ENCRYPTION_KEY`), `source_codec` (`mp3`|`aac`|`other`), `source_bitrate` int NULL, `harbor_port` int eindeutig, `alert_emails` JSONB, `source_format_mismatch` bool, `created_at`.
- Produces: `StreamTemplate` mit `slug`, `name`, `codec` (`aac`|`mp3`), `aac_profile` (`lc`|`he`|`he_v2`|NULL), `bitrate`, `samplerate`, `channels`, `passthrough_when_source_matches` bool, `sort`.
- Startdaten: `aac-low` HE-AAC v2 48 kbps 44100 Hz stereo, ohne Durchleitung; `aac-high` AAC-LC 128 kbps 44100 Hz stereo, ohne Durchleitung; `mp3` MP3 128 kbps 44100 Hz stereo, mit Durchleitung.
- Produces: `StationStream` (`station_id`, `template_id`, `enabled`), Mount `/{station.slug}/{template.slug}`.
- Produces: `StationStream::isPassthrough(): bool` = Vorlage erlaubt Durchleitung UND `source_codec` = Vorlagen-Codec UND nicht `source_format_mismatch`. Bei Durchleitung gilt die Bitrate der Quelle.
- Produces: `PortAllocator::allocate(): int` → kleinster freier gerader Port im Bereich aus der Umgebungsvariable `ENCODER_PORT_RANGE` (Vorgabe `8100-8299`; Shoutcast-v1-Quellen nutzen Port+1). Voll → `PortRangeExhausted` mit Meldung „Alle Ports für Sendeprogramme sind vergeben. Erweitere ENCODER_PORT_RANGE.“
- Produces: Voter-Attribute `STATION_VIEW`, `STATION_MANAGE` (Betreiber immer; `station_admin` beide; `station_team` nur `VIEW`).
- Produces: `GET /api/stations`, `POST /api/stations` (Betreiber), `GET|PATCH /api/stations/{slug}`, `GET /api/stations/{slug}/streams` → je Stream `{template, mount, bitrate, codec, passthrough, urls: [{channel, label, url}]}`; `url` = `https://{PLATFORM_HOST}/{slug}/{template}?src={channel}`, Kanäle aus `distribution.channels`. `POST /api/stations/{slug}/source-password` erzeugt ein neues Passwort (32 Zeichen) und liefert es einmal zurück.

- [ ] **Step 1: Failing tests**

```php
testOperatorCreatesStationWithAllTemplateStreamsAndPort()   // 3 Streams, harbor_port 8100
testSecondStationGetsNextEvenPort()                         // 8102
testPortRangeFromEnvironmentIsRespected()                   // ENCODER_PORT_RANGE=9000-9003 → 9000, 9002, dann Fehler
testSlugMustBeUniqueAndValid()                              // 422, deutsche Meldung
testMp3StreamIsPassthroughForMp3Source()                    // source_codec mp3 → mp3 passthrough, Bitrate der Quelle
testAacStreamsAreNeverPassthrough()
testMismatchDisablesPassthrough()
testStreamUrlsFollowDistributionChannelsSetting()           // Einstellung auf web und alexa → 2 URLs je Stream
testTeamMemberCannotChangeStation()                         // PATCH → 403
testStationAdminRemovesMemberButNotLastAdmin()              // letzter station_admin → 409 mit Meldung
testStationChangesAreAudited()
```

- [ ] **Step 2:** Tests rot.
- [ ] **Step 3:** Umsetzen. Fremdschlüssel `memberships.station_id` ergänzen. Oberfläche: Senderliste (Betreiber alle, sonst eigene), Anlegen, Streams mit Kopierknopf je Adresse, Vorlagenpflege für Betreiber.
- [ ] **Step 4:** Tests grün.
- [ ] **Step 5: Commit** `git commit -m "control: Sender, Stream-Vorlagen und Streams mit Rechten"`

---

### Task 7: Liquidsoap-Skript, interne Encoder-API, Ereignisse, Ersatzdatei, Weitergabe

**Files:**
- Create: `control/templates/encoder/station.liq.twig`
- Create: `control/src/Encoder/Application/ScriptRenderer.php`, `EventHandler.php`, `FallbackFileProcessor.php`
- Create: `control/src/Encoder/Domain/SourceEvent.php` (Tabelle `source_events`: `station_id`, `type`, `occurred_at`, `data` JSONB), `TrackPlay.php` (Tabelle `track_plays`: `station_id`, `started_at`, `ended_at` NULL, `raw_title`, `artist` NULL, `title` NULL, `extra` JSONB), `RelayOutput.php` (Tabelle `relay_outputs`: `station_id`, `protocol` `icecast`|`shoutcast`, `host`, `port`, `mount` NULL, `username` NULL, `password` verschlüsselt, `template_id`, `enabled`)
- Create: `control/src/Encoder/Presentation/InternalEncoderController.php`, `FallbackController.php`, `RelayOutputController.php`, `control/src/Shared/Infrastructure/InternalTokenAuthenticator.php`
- Create: `control/frontend/src/views/stations/ConnectSourceView.vue` (Zugangsdaten, Anleitungen LibreTime und RadioBOSS), `StationSettingsView.vue` (Quellformat, Ersatzdatei, Alarm-Kontakte), `RelayOutputsView.vue`
- Test: `control/tests/Encoder/ScriptRendererTest.php`, `EventHandlerTest.php`, `FallbackFileProcessorTest.php`, `InternalApiTest.php`

**Interfaces:**
- Consumes: `Station`, `StationStream::isPassthrough()`, `SettingsRegistry`.
- Produces: `ScriptRenderer::render(Station $station): string`. Das Skript liest Geheimnisse der Plattform aus der Umgebung (`environment.get("ICECAST_SOURCE_PASSWORD")`, `CONTROL_EVENTS_URL`, `CONTROL_TOKEN`) und enthält nur die Daten des Senders.
- Produces: `GET /api/internal/encoder/scripts` (Bearer `INTERNAL_TOKEN_ENCODER`) → `{"scripts":[{"station":"visador","hash":"<sha256 des Skripts>","script":"…"}]}`.
- Produces: `POST /api/internal/encoder/events` `{"station","type":"source_connected|source_disconnected|source_rejected|metadata","at":"<ISO-8601>","data":{…}}` → 204. `source_connected.data.headers` enthält die Kopfzeilen der Quelle.
- Produces: `EventHandler::handle(string $station, string $type, \DateTimeImmutable $at, array $data): void`. Bei `metadata` schließt er den laufenden `TrackPlay` und öffnet einen neuen; `artist` und `title` stammen aus `artist`/`title` oder aus `raw_title`, geteilt an „ - “. Bei `source_connected` erkennt er das Format aus `content-type`, `ice-bitrate`, `ice-audio-info` oder `icy-br`. Weicht es vom eingetragenen Format ab: `source_format_mismatch = true` (das Skript ändert sich, der Agent startet neu) und Audit. Passt es wieder: `false`.
- Produces: `FallbackFileProcessor::process(Station $station, UploadedFile $file): void` → `{FALLBACK_DIR}/{slug}/fallback.wav` (für die Kodierung) und, wenn ein Stream durchgeleitet wird, `{FALLBACK_DIR}/{slug}/passthrough.mp3` in Bitrate und Abtastrate der Quelle (ffmpeg über Symfony Process; ffmpeg gehört ins Produktions-Image von `control`). `FALLBACK_DIR` ist eine Umgebungsvariable (Vorgabe `%kernel.project_dir%/var/fallback`), im Skript steht der Pfad aus `environment.get("ENCODER_FALLBACK_DIR")` (Vorgabe `/fallback`); beide zeigen auf das Volume `fallback`. Ohne Datei rendert das Skript `blank()`.
- Produces: Golden Files `encoder/tests/fixtures/{push-mp3,shoutcast-latin1,pull}.liq`, erzeugt von `ScriptRendererTest` mit festen Testsendern; Task 8 startet Liquidsoap mit genau diesen Dateien.

Pflichtinhalt des Skripts (Template-Tests prüfen jeden Punkt):
- `push`: `input.harbor("live", port={harbor_port}, password=…, icy={source_protocol == shoutcast}, icy_metadata_charset="{encoder.icy_metadata_charset}", metadata_charset="{encoder.metadata_charset}", timeout={encoder.source_timeout_seconds}.)` mit `on_connect`/`on_disconnect`, die `http.post` an `CONTROL_EVENTS_URL` senden. `pull`: `input.http("{pull_url}")`.
- Stille: `blank.strip(max_blank={encoder.silence_after_seconds}.)` vor dem Ersatz.
- Ersatz: `fallback(track_sensitive=false, [quelle, ersatz])`, Ersatz = `single(ENCODER_FALLBACK_DIR ^ "/{slug}/fallback.wav")` oder `blank()`.
- Je Stream ohne Durchleitung `output.icecast(%fdkaac(aot="mpeg4_he_aac_v2"|"mpeg4_he_aac"|"mpeg4_aac_lc", bitrate=…, samplerate=…, channels=…), host="icecast", port=8000, mount="/{slug}/{template}", …)` bzw. `%mp3(bitrate=…, samplerate=…, stereo=true)`.
- Je Stream mit Durchleitung: Ausgabe mit `%ffmpeg(format="mp3", %audio.copy)` aus dem unveränderten Zweig, Ersatz dort `passthrough.mp3`; der kodierte Zweig nutzt `ffmpeg.decode.audio` auf die Quelle. Ob das in Liquidsoap so trägt, beweist Task 8; bis dahin gilt der Template-Test.
- Je aktive Weitergabe ein `output.icecast` oder `output.shoutcast` auf dem passenden Zweig.
- `on_metadata` sendet `metadata` mit allen Feldern.

- [ ] **Step 1: Failing tests**

```php
testPushScriptUsesHarborPortAndCharsetsFromSettings()       // Einstellung icy_metadata_charset=Windows-1252 erscheint im Skript
testShoutcastProtocolEnablesIcy()
testPullScriptUsesInputHttp()
testHeV2TemplateRendersFdkaacWithAot()
testMp3PassthroughUsesAudioCopyAndPassthroughFallback()
testMismatchRendersMp3AsEncodedStream()
testRelayOutputIsRendered()                                  // Shoutcast-Weitergabe erscheint als output.shoutcast
testScriptHashChangesWhenStationChanges()
testInternalApiRejectsMissingOrWrongToken()                  // 401, JSON-Fehler; Sitzungs-Cookie eines Betreibers reicht nicht
testMetadataEventClosesAndOpensTrackPlay()
testLatin1TitleIsStoredAsUtf8()                              // "M\xF6tley Cr\xFCe - Dr. Feelgood" aus Shoutcast → „Mötley Crüe“
testConnectWithAacWhileMp3DeclaredSetsMismatch()             // Review Focus 5
testFallbackUploadCreatesWavAndPassthroughMp3()              // ffprobe: mp3, 128 kbps bei Quelle 128
testFallbackUploadRejectsTooLargeFile()                      // encoder.fallback_max_upload_mb auf 1 gesetzt
testGoldenFixturesAreUpToDate()                              // rendert die Testsender und vergleicht mit encoder/tests/fixtures/*.liq
```

- [ ] **Step 2:** Tests rot.
- [ ] **Step 3:** Umsetzen. Firewall `internal`: zustandslos, eigener Authenticator, Tokens aus `INTERNAL_TOKEN_ENCODER`, `INTERNAL_TOKEN_BALANCER` und `INTERNAL_TOKEN_TRAEFIK` (Rollen `ROLE_ENCODER`, `ROLE_BALANCER`, `ROLE_TRAEFIK`). Oberfläche: „Sendeprogramm verbinden“ zeigt Server (`INGEST_HOST`), Port, Mount `/live`, Benutzer `source`, Passwort mit „Neu erzeugen“; je Protokoll eine Anleitung für LibreTime und RadioBOSS.
- [ ] **Step 4:** Tests grün.
- [ ] **Step 5: Commit** `git commit -m "control: Liquidsoap-Skript je Sender, Ereignisse, Ersatzdatei, Weitergabe"`

---

### Task 8: Encoder-Image mit FDK-AAC und Nachweis im Lauf

**Files:**
- Create: `encoder/Dockerfile` (mehrstufig: opam-Stufe baut `liquidsoap` mit `fdkaac`, `ffmpeg`, `lame`, `ssl`; Endstufe `debian:trixie-slim` mit Laufzeitbibliotheken, Liquidsoap, dem Binary `encoder-agent` aus Task 9)
- Create: `icecast/Dockerfile` (`debian:trixie-slim` + Paket `icecast2`), `icecast/icecast.xml.template`, `icecast/entrypoint.sh` (setzt `ICECAST_SOURCE_PASSWORD`, `ICECAST_ADMIN_PASSWORD`, `ICECAST_HOSTNAME`, `ICECAST_MAX_CLIENTS` Vorgabe 5000, `ICECAST_MAX_SOURCES` Vorgabe 200 per `envsubst`; Zugriffsprotokoll nach `/var/log/icecast2/access.log`)
- Uses: `encoder/tests/fixtures/*.liq` aus Task 7 (Testsender mit MP3-Quelle 112 kbps); `source-112k.mp3` (60 s) erzeugt das Prüfskript mit ffmpeg, eingecheckt wird sie nicht
- Create: `encoder/tests/integration.sh`, `encoder/tests/stub_control.py` (nimmt Ereignisse an, schreibt sie als JSON-Zeilen in eine Datei)
- Modify: `.github/workflows/ci.yml` (Job `encoder`: Images bauen mit Registry-Cache, `encoder/tests/integration.sh`)

**Interfaces:**
- Consumes: Skriptform aus Task 7.
- Produces: Images `radio-platform-encoder` und `radio-platform-icecast`; Prüfskript mit Ausgabe `OK <prüfung>` je Zeile, Exit 0 nur bei allen grün.

- [ ] **Step 1: Prüfskript schreiben**, das Icecast, den Stub und Liquidsoap mit dem Fixture-Skript startet (Quelle sendet MP3 112 kbps, damit Durchleitung von Neukodierung unterscheidbar ist), dann per ffmpeg als Icecast-Quelle 60 s aus `source-112k.mp3` an den Harbor-Port sendet und prüft:

```bash
check_build_config_has fdkaac                       # liquidsoap --build-config
check_mount /test/aac-low  codec=aac profile="HE-AACv2" bitrate~48k
check_mount /test/aac-high codec=aac profile=LC         bitrate~128k
check_mount /test/mp3      codec=mp3 bitrate=112k       # Durchleitung übernimmt 112k
check_passthrough_bytes /test/mp3 source-112k.mp3       # 8 KB aus der Mitte der Quelle kommen unverändert im Mount vor
check_fallback_after_disconnect /test/aac-high          # Quelle stoppen: Mount liefert weiter Daten
check_event source_connected && check_event source_disconnected && check_event metadata
check_shoutcast_v1_source                               # zweiter Sender mit icy=true, Quelle per Shoutcast-v1 auf Port+1
check_latin1_metadata "Mötley Crüe"                     # Shoutcast-Quelle sendet Latin-1, Ereignis enthält UTF-8
```

- [ ] **Step 2:** `bash encoder/tests/integration.sh`. Erwartet: FAIL, Images fehlen.
- [ ] **Step 3:** Dockerfiles bauen. Liquidsoap auf die aktuelle stabile 2.x-Reihe festlegen (Versionsnummer im Dockerfile).
- [ ] **Step 4:** Prüfskript läuft grün. **Tor:** Scheitern `check_passthrough_bytes` oder `check_fallback_after_disconnect` am Durchleitungszweig und lässt sich das in Liquidsoap nicht lösen, anhalten und dem Betreiber den Stand vorlegen. Die Alternative wäre eine Neukodierung in Quellbitrate, und die kostet hörbar Qualität.
- [ ] **Step 5: Commit** `git commit -m "encoder: Liquidsoap mit FDK-AAC, Icecast-Image, Prüfung im Lauf"`

---

### Task 9: `encoder-agent` (Rust)

**Files:**
- Create: `services/Cargo.toml` (Workspace), `services/control-client/` (Bibliothek), `services/encoder-agent/` (Binary)
- Test: `services/control-client/src/lib.rs` (Unit-Tests), `services/encoder-agent/tests/agent.rs`
- Modify: `.github/workflows/ci.yml` (Job `rust`: `cargo fmt --check`, `cargo clippy --all-targets -- -D warnings`, `cargo test`)

**Interfaces:**
- Produces (`control-client`): `ControlClient::new(base_url: Url, token: String, timeout: Duration)`, `async fn get_json<T: DeserializeOwned>(&self, path: &str) -> Result<T, ControlError>`, `CachedFile<T>::load(path) -> Option<T>`, `CachedFile<T>::store(path, &T) -> io::Result<()>` (atomar über Temp-Datei und Umbenennen).
- Produces (`encoder-agent`): Trait `ProcessRunner { fn spawn(&self, station: &str, script: &Path) -> io::Result<Box<dyn RunningProcess>>; }`, `RunningProcess { fn try_wait(&mut self) -> io::Result<Option<ExitStatus>>; fn stop(&mut self) -> io::Result<()>; }`; `Agent::reconcile(&mut self, scripts: Vec<StationScript>)`; HTTP `GET /healthz`, `GET /status` → `[{"station","hash","state":"running|restarting|stopped","restarts":u32,"last_exit":Option<String>}]` auf `AGENT_LISTEN` (Vorgabe `0.0.0.0:9100`).
- Umgebung mit Vorgaben: `CONTROL_URL`, `CONTROL_TOKEN`, `AGENT_SYNC_INTERVAL` (5s), `AGENT_SCRIPT_DIR` (`/run/encoder`), `AGENT_CACHE_PATH` (`/data/scripts.json`), `AGENT_RESTART_BACKOFF_MAX` (60s), `LIQUIDSOAP_BIN` (`liquidsoap`). Fehlende oder ungültige Werte: Start bricht mit deutscher Meldung ab, die Variable und erlaubte Form nennt.

- [ ] **Step 1: Failing tests** (mit `FakeRunner`)

```rust
#[test] fn starts_one_process_per_station()
#[test] fn restarts_only_station_whose_hash_changed()
#[test] fn stops_process_of_removed_station()
#[test] fn restarts_crashed_process_with_growing_backoff_up_to_max()   // 1s, 2s, 4s … gedeckelt auf AGENT_RESTART_BACKOFF_MAX=8s
#[tokio::test] async fn keeps_processes_running_when_control_is_down()   // Review Focus 2
#[tokio::test] async fn starts_from_cache_when_control_is_down_at_boot()
#[test] fn rejects_invalid_sync_interval_with_german_message()
```

- [ ] **Step 2:** `cargo test -p encoder-agent`. Erwartet: FAIL.
- [ ] **Step 3:** Umsetzen. Skripte nach `AGENT_SCRIPT_DIR/{station}.liq`, Rechte 600.
- [ ] **Step 4:** Tests grün, clippy ohne Warnung.
- [ ] **Step 5: Commit** `git commit -m "encoder-agent: Liquidsoap-Prozesse je Sender aus control"`

---

### Task 10: Zusammenspiel im Lauf: control → Agent → Liquidsoap → Icecast

**Files:**
- Create: `deploy/test/compose.yaml` (control mit PostgreSQL, Worker; encoder mit Agent; icecast; gemeinsames Volume `fallback`)
- Create: `tests/e2e/streams.sh`
- Modify: `.github/workflows/ci.yml` (Job `e2e`, braucht `encoder` und `control`)

**Interfaces:**
- Consumes: alles aus Task 6–9.

- [ ] **Step 1: Prüfskript schreiben:** Stack starten, per `bin/console` einen Betreiber und einen Sender `e2e` (Push, Icecast-Protokoll, MP3 128) anlegen, Quellpasswort setzen, warten bis `GET encoder:9100/status` den Sender `running` meldet, mit ffmpeg 30 s an `encoder:{port}` senden, dann prüfen:

```bash
check_mount /e2e/aac-low  codec=aac profile="HE-AACv2"
check_mount /e2e/aac-high codec=aac profile=LC
check_mount /e2e/mp3      codec=mp3 bitrate=128k
check_db "select count(*) from source_events where type='source_connected'" -ge 1
check_db "select count(*) from track_plays" -ge 1
change_station_bitrate_and_expect_restart        # PATCH source_bitrate → Agent meldet restarts=1
```

- [ ] **Step 2:** Rot, dann Lücken schließen, bis grün.
- [ ] **Step 3: Commit**, PR B öffnen (`--label minor`, „Annahme und Kodierung“), Auto-fix, mergen bei grüner CI.

---

### Task 11: `balancer` (Rust)

Zweig `feat/delivery` für PR C.

**Files:**
- Create: `services/balancer/` (Binary, axum, reqwest mit Streaming)
- Create: `control/src/Delivery/Presentation/InternalRoutingController.php`, `control/src/Delivery/Application/RoutingTable.php`
- Test: `services/balancer/tests/routing.rs`, `services/balancer/tests/http.rs`, `control/tests/Delivery/RoutingTableTest.php`

**Interfaces:**
- Consumes: `ControlClient`, `CachedFile` aus Task 9; `HostAlias` aus Task 14 (bis dahin liefert `RoutingTable` leere Listen für `hosts` und `aliases`).
- Produces: `GET /api/internal/routing` (Bearer `INTERNAL_TOKEN_BALANCER`) →

```json
{"version":"<sha256>","origin_url":"https://origin.<domain>",
 "streams":[{"station":"visador","stream":"mp3","mount":"/visador/mp3","mode":"redirect"}],
 "hosts":[{"host":"listen.visador-radio.de","station":"visador"}],
 "aliases":[{"host":"listen.visador-radio.de","port":8040,"path":"/visador.mp3",
             "target":{"kind":"stream","station":"visador","stream":"mp3"}}]}
```

- Produces (balancer): `fn normalize(host: &str, path: &str) -> (String, String)` (Host klein, ohne Port; Pfad ohne `;…`-Endung und ohne `/` am Ende, `/;` → `/`); `fn resolve(table: &RoutingTable, host: &str, port: u16, path: &str) -> Option<Target>`; Vorrang: Alias mit Host und Port, Alias mit Host, Alias mit Port, `/{station}/{stream}` auf `PLATFORM_HOST`, `/{station}/{stream}.m3u|.pls`, Statuspfade `/7.html`, `/currentsong`, `/status-json.xsl`, `/played.html` auf Hosts oder Ports eines Senders.
- Produces: Antworten: Stream mit `redirect` → 302 auf `{origin_url}{mount}{?query}`, `Cache-Control: no-store`; mit `proxy` → Durchleitung mit `Icy-MetaData` und `icy-*`-Kopfzeilen; Status → Durchleitung an `{CONTROL_URL}/status/{station}/{format}`; unbekannt → 404 `text/plain; charset=utf-8` „Diesen Stream gibt es nicht. Prüfe die Adresse oder frag beim Sender nach.“; Origin nicht erreichbar bei `proxy` → 503 „Der Stream ist gerade nicht erreichbar. Versuch es in einer Minute noch einmal.“
- Umgebung mit Vorgaben: `BALANCER_LISTEN` (`0.0.0.0:8080`, Liste mit Komma, auch Altports wie `0.0.0.0:8040`), `PLATFORM_HOST` (Vorgabe `stream.${PLATFORM_DOMAIN}`), `CONTROL_URL`, `CONTROL_TOKEN`, `ROUTING_REFRESH_INTERVAL` (5s), `ROUTING_CACHE_PATH` (`/data/routing.json`). Der lokale Port der Verbindung zählt für die Auflösung.

- [ ] **Step 1: Failing tests**

```rust
#[test] fn canonical_path_resolves_to_stream()
#[test] fn alias_with_host_and_port_wins_over_alias_with_host()
#[test] fn shoutcast_legacy_paths_resolve()          // "/;", "/;stream.mp3", "/visador.mp3/", Host "LISTEN.Visador-Radio.de" — Review Focus 4
#[test] fn status_paths_resolve_on_station_host_only()
#[test] fn unknown_path_is_none()
#[tokio::test] async fn redirect_keeps_query_string()        // ?src=radiode bleibt erhalten
#[tokio::test] async fn proxy_mode_streams_body_and_icy_headers()
#[tokio::test] async fn serves_last_table_when_control_is_down()    // Review Focus 2
#[tokio::test] async fn starts_from_cache_file()
#[tokio::test] async fn not_found_is_german_plain_text()
```

```php
testRoutingTableListsEnabledStreams()
testRoutingRequiresBalancerToken()
testVersionChangesWhenStreamIsDisabled()
```

- [ ] **Step 2:** Tests rot.
- [ ] **Step 3:** Umsetzen. Stream-Modus `mode` als Feld `delivery_mode` (`redirect`|`proxy`, Vorgabe `redirect`) an `StationStream` ergänzen, mit Auswahl in `StationStreamsView`. Auswahl des Ziels hinter dem Trait `TargetSelector` (Phase 1a: nur Origin), damit Phase 2 Edges ergänzt.
- [ ] **Step 4:** Tests grün.
- [ ] **Step 5: Commit** `git commit -m "balancer: Verteiler mit Weiterleitung, Altpfaden und Zwischenspeicher"`

---

### Task 12: Live-Daten und Statusadressen

**Files:**
- Create: `control/src/Live/Application/LivePoller.php`, `LiveSnapshot.php`, `control/src/Live/Infrastructure/PollLiveMessage.php`, `PollLiveHandler.php`, Scheduler-Eintrag
- Create: `control/src/Live/Presentation/StatusController.php`, `LiveController.php`
- Create: `control/frontend/src/views/stations/LiveView.vue`
- Test: `control/tests/Live/LivePollerTest.php`, `StatusControllerTest.php`, `control/frontend/src/views/stations/LiveView.test.ts`

**Interfaces:**
- Consumes: `track_plays` (Task 7), Agent-`/status` (Task 9), Icecast `status-json.xsl` unter `ICECAST_INTERNAL_URL` (Vorgabe `http://icecast:8000`).
- Produces: `LivePoller::poll(): void` → je Sender `LiveSnapshot { listeners: array<string,int> /* je Stream */, listeners_total: int, peak_today: int, source_connected: bool, current_title: ?string, detected_format: ?string, encoder_state: string, updated_at }` im Cache `cache.app` (Doctrine-DBAL) unter `live.{slug}`. Takt aus `live.poll_interval_seconds`; eine Änderung wirkt ohne Codeänderung spätestens nach dem nächsten Takt.
- Produces: `GET /api/stations/{slug}/live` → `LiveSnapshot` als JSON.
- Produces: `GET /status/{slug}/{format}`, `format` ∈ `shoutcast-7` (`<html><body>{aktuell},{1|0},{spitze},{max},{aktuell},{bitrate},{titel}</body></html>`), `currentsong` (Text, UTF-8), `icecast-json` (Aufbau wie Icecast `status-json.xsl`, `icestats.source` als Liste je Stream), `played-html` (Tabelle der letzten `status.played_history_size` Titel mit Uhrzeit). Alle Antworten UTF-8 mit Zeichensatz im Content-Type.
- Live-Ansicht: Quelle (Icon), Format der Quelle mit Hinweis bei `source_format_mismatch` („Die Quelle sendet AAC, eingetragen ist MP3. Der MP3-Stream wird deshalb neu kodiert. Passe das Format der Quelle in den Einstellungen an.“), aktueller Titel, Hörer je Stream, Zustand des Encoders.

- [ ] **Step 1: Failing tests**

```php
testPollerStoresListenersPerStreamAndTotal()        // Icecast-Antwort aus Fixture
testPeakTodayKeepsMaximum()
testShoutcast7FormatHasSevenFields()
testCurrentSongIsUtf8()                             // „Mötley Crüe - Dr. Feelgood“ — Review Focus 1
testPlayedHtmlFollowsHistorySetting()               // Einstellung 3 → 3 Zeilen
testIcecastJsonListsAllStreams()
testStatusOfUnknownStationIs404WithGermanText()
```

```ts
it('zeigt den Hinweis bei abweichendem Quellformat', ...)
it('zeigt Icons mit Textalternative für Quelle und Encoder', ...)
```

- [ ] **Step 2:** Tests rot.
- [ ] **Step 3:** Umsetzen. Fehlt Icecast oder Agent, bleibt der letzte Stand mit `updated_at` stehen, die Ansicht nennt das Alter.
- [ ] **Step 4:** Tests grün.
- [ ] **Step 5: Commit** `git commit -m "control: Live-Daten und Statusadressen im alten Format"`

---

### Task 13: Alarme bei Ausfall der Quelle

**Files:**
- Create: `control/src/Alerts/Application/SourceDownCheck.php`, `control/src/Alerts/Infrastructure/CheckSourceDownMessage.php`, `CheckSourceDownHandler.php`, `control/src/Alerts/Domain/AlertSent.php` (Tabelle `alerts_sent`: `station_id`, `kind` `source_down`|`source_back`, `sent_at`)
- Create: `control/templates/mail/source_down.txt.twig`, `source_back.txt.twig`
- Modify: `control/src/Encoder/Application/EventHandler.php` (verschickt bei `source_disconnected` die Nachricht mit `DelayStamp` aus `alerts.source_down_after_seconds`)
- Modify: `control/frontend/src/views/stations/StationSettingsView.vue` (Alarm-Kontakte; Speichern-Meldung nutzt `<MailSentNotice>`, wenn eine Testmail verschickt wird)
- Test: `control/tests/Alerts/SourceDownCheckTest.php`

**Interfaces:**
- Produces: `SourceDownCheck::check(Station $station, \DateTimeImmutable $disconnectedAt): void`: Mail an `alert_emails`, sonst an alle `station_admin`, nur wenn die Quelle seit `$disconnectedAt` getrennt blieb und der letzte `source_down` älter als `alerts.repeat_interval_seconds` ist. Nach einem gesendeten Alarm löst `source_connected` eine Entwarnung aus.
- Produces: `POST /api/stations/{slug}/alerts/test` → 202 mit Meldung plus Spam-Hinweis.

- [ ] **Step 1: Failing tests**

```php
testShortDisconnectSendsNoMail()                    // Wiederverbindung nach 30 s bei Vorgabe 60 s
testLongDisconnectSendsOneMail()
testFlappingSourceSendsAtMostOneMailPerRepeatInterval()   // 10 Trennungen in 15 min → 1 Mail — Review Focus 3
testRecoveryMailOnlyAfterAlarm()
testFallsBackToStationAdminsWithoutAlertEmails()
testDelayFollowsSetting()                           // Einstellung 120 s → DelayStamp 120000
```

- [ ] **Step 2:** Tests rot.
- [ ] **Step 3:** Umsetzen. Mailtexte nennen Sender, Zeitpunkt, was die Hörer gerade hören (Ersatzdatei oder Stille) und was zu prüfen ist (Sendeprogramm, Internetverbindung, Zugangsdaten).
- [ ] **Step 4:** Tests grün, Wächter aus Task 5 grün.
- [ ] **Step 5: Commit** `git commit -m "control: Alarm und Entwarnung bei Ausfall der Quelle"`

---

### Task 14: Eigene Domains, Altadressen, Umzugsliste

**Files:**
- Create: `control/src/Delivery/Domain/HostAlias.php` (Tabelle `host_aliases`: `station_id`, `host` NULL, `port` NULL, `path`, `target_kind` `stream`|`status`, `stream_id` NULL, eindeutig über `host`, `port`, `path`), `CustomHost.php` (Tabelle `custom_hosts`: `station_id`, `host` eindeutig)
- Create: `control/src/Migration/Domain/MigrationItem.php` (Tabelle `migration_items`: `station_id`, `label`, `url`, `kind` `website`|`app`|`directory`|`status`|`other`, `switched` bool, `note`)
- Create: `control/src/Delivery/Application/DnsCheck.php`, `control/src/Delivery/Presentation/HostController.php`, `control/src/Migration/Presentation/MigrationController.php`
- Create: `control/src/Delivery/Presentation/InternalTraefikController.php` (`GET /api/internal/traefik`: Traefik-Router je eigener Domain mit Zertifikat über HTTP-01, Bearer `INTERNAL_TOKEN_TRAEFIK`)
- Modify: `control/src/Delivery/Application/RoutingTable.php` (liefert `hosts` und `aliases`)
- Create: `control/frontend/src/views/stations/HostsView.vue`, `MigrationView.vue`
- Test: `control/tests/Delivery/HostAliasTest.php`, `DnsCheckTest.php`, `InternalTraefikTest.php`, `control/tests/Migration/MigrationItemTest.php`

**Interfaces:**
- Produces: `DnsCheck::pointsToPlatform(string $host): bool` (CNAME auf `PLATFORM_HOST` oder A/AAAA in `PLATFORM_PUBLIC_IPS`, Umgebungsvariable, Liste mit Komma).
- Produces: `GET|POST|DELETE /api/stations/{slug}/hosts`, `…/aliases`, `…/migration-items`.
- Ein Altport muss in `LEGACY_LISTENER_PORTS` (Umgebungsvariable, Liste) stehen; sonst lehnt `control` den Alias ab: „Port 8040 ist auf dem Server nicht freigegeben. Trag ihn in LEGACY_LISTENER_PORTS ein und rolle neu aus.“

- [ ] **Step 1: Failing tests**

```php
testAliasMustBeUniqueAcrossStations()               // 409 mit Meldung, die den anderen Sender nennt
testAliasPortMustBeListedInLegacyPorts()
testCustomHostAppearsInRoutingAndTraefikConfig()
testDnsCheckAcceptsCnameToPlatform()
testDnsCheckRejectsForeignAddress()
testMigrationItemCanBeMarkedSwitched()
testTeamMemberSeesButCannotChangeHosts()
```

- [ ] **Step 2:** Tests rot.
- [ ] **Step 3:** Umsetzen. Umzugsliste zeigt je Eintrag ein Icon (offen, umgestellt) und bei eigenen Domains das Ergebnis der DNS-Prüfung.
- [ ] **Step 4:** Tests grün; Balancer-Tests aus Task 11 laufen mit echten Aliasen aus `RoutingTable`.
- [ ] **Step 5: Commit**, PR C öffnen (`--label minor`, „Verteiler, Status, Alarme, Domains“), Auto-fix, mergen bei grüner CI.

---

### Task 15: Ausrollen vorbereiten

Zweig `feat/deploy` für PR D.

**Files:**
- Create: `deploy/origin/compose.yaml`: `traefik` (v3, Ports 80/443, Wildcard-Zertifikat für `${PLATFORM_DOMAIN}` und `*.${PLATFORM_DOMAIN}` über DNS-01 (Anbieter `ACME_DNS_PROVIDER`, Vorgabe `cloudflare`, Zugangsdaten als Umgebungsvariablen des Anbieters), HTTP-01 für eigene Domains über den HTTP-Provider `/api/internal/traefik`), `control-web` (nginx), `control-php`, `control-worker` (`messenger:consume`), `control-scheduler`, `postgres` (17), `icecast`, `encoder` (Ports aus `ENCODER_PORT_RANGE` und Port+1), `balancer` (Ports aus `LEGACY_LISTENER_PORTS`); Volumes `pgdata`, `fallback` (control schreibt, encoder liest), `encoder-cache`, `balancer-cache`, `icecast-logs`
- Create: `deploy/origin/.env.example` (alle Umgebungsvariablen dieses Plans mit Vorgabe und Kommentar), `deploy/origin/deploy.sh` (`status`, `backup`, `deploy <version>`, `rollback`), `deploy/origin/README.md`
- Create: `.github/workflows/images.yml` (bei Tag `v*`: Images `ghcr.io/brightcolor/radio-platform-{control,encoder,icecast,balancer}` mit `{version}` und `latest`)
- Modify: `README.md` (Ersteinrichtung mit `docker compose exec control-php bin/console app:setup-code`, Betrieb, Rückweg)
- Test: `deploy/origin/tests/deploy.sh.test` (Bash: `deploy.sh` mit Attrappen für `docker`, prüft Reihenfolge Sicherung → Pull → Migration → Start → Health und Rückweg)

**Interfaces:**
- Hostnamen aus `PLATFORM_DOMAIN` (die Domain legt der Betreiber später fest): `stream.<domain>` (Verteiler), `app.<domain>` (Oberfläche), `origin.<domain>` (Icecast), `ingest.<domain>` (Sendeprogramme, nur DNS). Jeder Name ist eine eigene Umgebungsvariable mit dieser Vorgabe. Alle Hörer-Adressen laufen über HTTPS mit dem Wildcard-Zertifikat.
- `deploy.sh backup` schreibt `pg_dump -Fc` nach `/srv/radio-platform/backup/` mit Zeitstempel und prüft die Datei mit `pg_restore --list`; `deploy` bricht bei fehlgeschlagener Sicherung ab; `rollback` setzt die vorige Version aus `/srv/radio-platform/previous-version`.

- [ ] **Step 1: Failing test** für `deploy.sh`: Reihenfolge und Abbruch bei fehlgeschlagener Sicherung.
- [ ] **Step 2:** Rot, dann umsetzen, grün.
- [ ] **Step 3:** `docker compose -f deploy/origin/compose.yaml config` mit `.env.example` läuft ohne Fehler; `images.yml` per `act` oder im PR-Lauf als Trockenlauf (`push: false`) geprüft.
- [ ] **Step 4: Commit**, PR D öffnen (`--label minor`, „Ausrollen“), Auto-fix, mergen bei grüner CI. Die Tag-CI baut die Images; auf sie warten mit genau einem Wächter.

---

### Task 16: Ausrollen und Umzug von Visador

Jeder Schritt mit „braucht den Betreiber“ wartet auf dessen Antwort.

- [ ] **Step 1, braucht den Betreiber:** Hetzner-Cloud-VM anlegen. Vorschlag: Typ, Standort und Preis nennen, dann auf das Ja des Betreibers warten, weil der Server Geld kostet.
- [ ] **Step 2:** Serverprotokoll des Betreibers (`<hostname -f>.md`) mit Steckbrief anlegen, jeder weitere Schritt bekommt dort seinen Eintrag mit Uhrzeit des Servers.
- [ ] **Step 3:** Docker installieren, `userland-proxy: false` in `/etc/docker/daemon.json` (viele veröffentlichte Ports), Firewall: 80, 443, `ENCODER_PORT_RANGE`, `LEGACY_LISTENER_PORTS`, SSH.
- [ ] **Step 4:** **braucht den Betreiber:** Domain festlegen. DNS: `<domain>` und `*.<domain>` → IP der VM. Token für DNS-01 mit Recht nur auf diese Zone; Token und alle erzeugten Geheimnisse (`APP_SECRET`, `APP_ENCRYPTION_KEY`, Datenbank, Icecast, `INTERNAL_TOKEN_*`) sofort in den Tresor.
- [ ] **Step 5:** `deploy.sh deploy <version>`; Prüfung: `/healthz` 200, `https://app.<domain>/setup` zeigt die Ersteinrichtung, Zertifikate gültig.
- [ ] **Step 6:** Einrichtungscode mit `app:setup-code` holen und dem Betreiber geben; er legt sein Konto an.
- [ ] **Step 7:** Sender `visador` anlegen: Push, Icecast-Protokoll, MP3 128; eigene Domain `listen.visador-radio.de`; Aliase `listen.visador-radio.de:8040/visador.mp3` und `listen.visador-radio.de/visador.mp3` → `mp3`, Statusadressen; Umzugsliste mit Website, radio.de, TuneIn und weiteren Fundstellen.
- [ ] **Step 8:** Test über eine Testadresse, solange der alte Server läuft: ffmpeg-Quelle an den Harbor-Port, alle drei Streams über `https://stream.<domain>/visador/…` hörbar, Statusadressen liefern Daten.
- [ ] **Step 9, braucht den Betreiber:** RadioBOSS bei Visador auf `ingest.<domain>`, Port und Passwort umstellen; DNS von `listen.visador-radio.de` auf die Plattform (wo die Zone liegt, vorher prüfen). Der alte Icecast auf dem Streaming-Server bleibt bis zur Abnahme stehen.
- [ ] **Step 10:** Prüfen: `http://listen.visador-radio.de:8040/visador.mp3` und `https://listen.visador-radio.de/visador.mp3` spielen über die Plattform, Live-Ansicht zeigt Quelle, Titel und Hörer, Alarm-Testmail kommt an. Eintrag im Serverprotokoll abschließen.
