# Phase 1b: Statistik und Mediadaten – Plan

> **Für ausführende Agenten:** Pflicht-Skill: superpowers:subagent-driven-development (empfohlen) oder
> superpowers:executing-plans, Aufgabe für Aufgabe. Schritte stehen als Checkliste (`- [ ]`).

**Ziel:** Jede Hörsitzung wird erfasst, zu Kennzahlen verdichtet und als prüfbare Mediadaten für Sender und Werbekunden
ausgegeben, als Seite, CSV und PDF.

**Aufbau:** Icecast schreibt `access.log`, Vector schickt die Zeilen gepuffert an `control`, `control` legt sie roh ab
und verarbeitet sie in der Warteschlange zu Verbindungen und Sitzungen. Stündliche und tägliche Verdichtungen tragen
die Ansichten. Ein abgeschlossener Monat wird als Fassung eingefroren; Berichte und Freigaben zeigen nur Fassungen.

**Technik:** Symfony 7.4, PostgreSQL 17 (Sitzungen nach Monat partitioniert), Vector 0.4x, DB-IP Lite (CC BY 4.0) als
GeoIP-Quelle, Dompdf für das PDF, Diagramme als SVG aus PHP (Bericht) und als Vue-Bausteine (Ansicht).

**Entwurf:** `docs/superpowers/specs/2026-12-16-radio-platform-design.md`, Abschnitte „Statistik und Mediadaten“,
„Weboberfläche“, „Phasen“.

## Global Constraints

- Die Statistik bremst das Hören nie: Ingest antwortet sofort mit 202, alle Rechnung läuft im Worker.
- IP-Adressen werden nach Region, ASN und Hörer-Schlüssel verworfen und nie gespeichert, auch nicht in Logs von `control`.
- Hörer-Schlüssel: HMAC-SHA256 aus IP und User-Agent mit einem Schlüssel je Zeitraum (`stats.listener_key_period`,
  Vorgabe Kalendermonat). Der Schlüssel wird mit dem Abschluss des Zeitraums gelöscht.
- Einstellungen mit Vorgabe aus dem Entwurf: `stats.session_merge_gap` 30 s, `stats.min_session_duration` 60 s,
  `stats.period_close_delay` 7 Tage, `stats.session_retention` 25 Monate, `logs.retention` 7 Tage,
  `stats.bot_patterns`, `stats.excluded_asns`, `stats.excluded_networks`, `stats.platform_patterns`.
- Zählregeln ändert nur der Betreiber; jede Änderung steht im Audit.
- Jede Kennzahl im Bericht nennt ihre Definition (Mindestdauer, Filter, Regelstand der Fassung).
- Valkey nur, wenn die Messung in Aufgabe 4 zeigt, dass PostgreSQL die Last nicht trägt.
- Alle Regeln aus `CLAUDE.md` des Repositorys (englische Bezeichner, deutsche Oberfläche, nichts fest im Code,
  verständliche Fehlermeldungen, Spam-Hinweis bei Mails, Tests gegen echtes PostgreSQL, Werkbank-Design).

## Review Focus

1. Eine Sitzung über Mitternacht und über die Monatsgrenze zählt anteilig in beiden Zeiträumen, ihre Hördauer insgesamt
   genau einmal. Test in Aufgabe 5 und 7.
2. Vector liefert nach einem Ausfall von `control` Zeilen doppelt: Dieselbe Zeile zählt einmal. Test in Aufgabe 3.
3. Ein Hörer wechselt mitten in der Sitzung den Stream (AAC → MP3) oder verbindet nach einer Lücke unter der Schwelle
   neu: eine Sitzung. Nach der Schwelle: zwei. Test in Aufgabe 5.
4. Nach dem Abschluss treffen Daten für den geschlossenen Monat ein: Die Fassung bleibt gleich, die Ansicht zeigt den
   Hinweis auf eine mögliche neue Fassung. Test in Aufgabe 7.
5. Ein Werbekunde mit Freigabe für Sender A ruft per geratener ID Daten von Sender B ab: 404. Test in Aufgabe 9.

---

### Aufgabe 1: Zugriffsprotokoll von Traefik und Vector auf dem Origin

Rohquelle ist das Zugriffsprotokoll von Traefik (Entwurf, „Rohquelle der Statistik“).

**Dateien:**
- Ändern: `deploy/origin/compose.yaml` (Traefik: `--accesslog` als JSON in `/logs/access.log`, Kopfzeilen außer
  `User-Agent` und `Referer` verworfen, Volume `traefik-logs`; Dienst `vector`, Volume `traefik-logs` lesend, Volume
  `vector-buffer`; Dienst `logrotate` im Prozessraum von Traefik, rotiert stündlich und schickt `USR1`, löscht nach
  `LOG_RETENTION_DAYS`)
- Neu: `deploy/vector/vector.yaml` (Quelle `file` auf `access.log*`, Filter auf Router der Hörer-Adressen und Status
  200, Sink `http` nach `${CONTROL_INGEST_URL}` mit `Authorization: Bearer ${INGEST_TOKEN}`, Puffer `disk` mit
  `VECTOR_BUFFER_MAX_BYTES`, Wiederholung unbegrenzt), `deploy/vector/tests/vector.test.sh`
- Ändern: Altports laufen über Traefik: der Start von Traefik macht aus `LEGACY_LISTENER_PORTS` Eingänge,
  `deploy.sh render` gibt die Ports bei Traefik frei, `traefik/dynamic.yml` leitet jeden an denselben Port des
  Verteilers (der dort weiter lauscht und Aliase nach Port zuordnet)
- Ändern: `deploy/origin/.env.example` (`INGEST_TOKEN`, `CONTROL_INGEST_URL`, `VECTOR_BUFFER_MAX_BYTES` Vorgabe 2 GiB,
  `LOG_RETENTION_DAYS` Vorgabe 7, `LOG_ROTATE_INTERVAL` Vorgabe 3600 s)

**Schnittstellen:**
- Erzeugt: je Anfrage ein JSON-Array `[{"node": "<NODE_NAME>", "line": "<Zeile von Traefik>"}, …]`. Doppelte
  Lieferungen erkennt Aufgabe 3 an `node` und SHA-256 der Zeile: Nach dem Drehen beginnt `access.log` wieder bei
  Offset 0, Datei und Offset taugen deshalb nicht als Schlüssel; Traefik schreibt Beginn auf die Nanosekunde, Adresse
  und Port des Hörers in jede Zeile.

- [x] Schritt 1: `vector validate` im Container mit der Konfiguration (`deploy/origin/vector/tests/vector.test.sh`).
- [x] Schritt 2: Attrappe als Ziel: zehn Zeilen, Ziel antwortet zwei Mal 503, dann 202; alle kommen genau einmal an.
- [x] Schritt 3: Drehen: umbenannte Datei wird zu Ende gelesen, neue Datei gelesen, `logrotate.sh` schickt USR1 und
  entfernt nach `LOG_RETENTION_DAYS` (Vorgabe und 2 Tage).
- [x] Schritt 4: Traefik (`deploy/origin/tests/traefik.test.sh`): Altports landen beim selben Port des Verteilers, das
  Protokoll hat Pfad samt Parametern, die Oberfläche fehlt darin (Gegenprobe ohne Abschaltung rot), USR1 öffnet neu.
- [x] Schritt 5: Commit „Statistik: Zugriffsprotokoll von Traefik und Vector“.

### Aufgabe 2: Datenmodell Statistik

**Dateien:**
- Neu: `control/src/Stats/Domain/IngestBatch.php` (`ingest_batches`: `node`, `received_at`, `lines` JSONB, `processed_at`)
- Neu: `control/src/Stats/Domain/Connection.php` (`stats_connections`: `node` und `line_hash` eindeutig, `station_id`,
  `stream_id`, `started_at`, `ended_at`, `listener_key`, `country`, `region`, `city`, `asn`, `user_agent`, `referer`,
  `channel`, `player`, `device`, `excluded_reason` NULL)
- Neu: `control/src/Stats/Domain/ListeningSession.php` (`stats_sessions`, partitioniert nach `started_at` je Monat:
  `station_id`, `listener_key`, `started_at`, `ended_at`, `duration_seconds`, Merkmale der ersten Verbindung,
  `streams` als Liste, `counted` bool)
- Neu: `control/src/Stats/Domain/ListenerKeyPeriod.php` (`stats_listener_keys`: `period` eindeutig, `secret` verschlüsselt
  mit `Crypto`, `deleted_at`)
- Neu: `control/src/Stats/Domain/HourlyAggregate.php` (`stats_hourly`: Schlüssel `station_id`, `stream_id`, `hour`,
  `channel`, `country`, `region`; Werte `sessions`, `listening_seconds`, `peak_concurrent`, `avg_concurrent`)
- Neu: `control/src/Stats/Domain/DailyUniques.php` (`stats_uniques`: `station_id`, `period_kind` day|week|month,
  `period_start`, `listeners`)
- Neu: Migration mit Partitionen für 26 Monate rückwärts und 2 vorwärts, Befehl `app:stats:partitions` legt künftige an.

**Schnittstellen:**
- Erzeugt: Entities mit den oben genannten Spalten; `ListeningSession::overlapSeconds(\DateTimeImmutable $from, \DateTimeImmutable $to): int`.

**Umgesetzt (Entscheidung von Claude):** Die Tabellen mit vielen Zeilen (`ingest_batches`, `stats_connections`,
`stats_sessions`, `stats_hourly`, `stats_quarter_hours`, `stats_uniques`) laufen über DBAL, ohne Entity; `doctrine.yaml`
nimmt sie aus dem Abgleich. Entity bleibt `ListenerKeyPeriod`; `ListeningSession` ist ein Wertobjekt. Gleichzeitige
Hörer stehen in `stats_quarter_hours` (Spitze und Durchschnitt je Viertelstunde, `scope` für Sender, Stream oder Weg),
weil sich Spitzen nicht über Stunden und Merkmale addieren lassen. Der Worker legt täglich Partitionen an
(`stats.partitions_ahead_months`, Vorgabe 2), `migrate` ruft `app:stats:partitions` nach den Migrationen.

- [x] Schritt 1: Test `testSessionPartitionForNextMonthExists` (Befehl legt an, zweiter Lauf ändert nichts), dazu
  `testOtherLeadTimeFromSettingsAndSchedule` (4 Monate) und `testRowLandsInItsMonthPartition`.
- [x] Schritt 2: Test `testOverlapSecondsSplitsAtBoundary` (23:50–00:20 → 600 und 1200 Sekunden).
- [x] Schritt 3: Umsetzen, `doctrine:schema:validate` grün.
- [x] Schritt 4: Commit.

### Aufgabe 3: Ingest-Endpunkt

**Dateien:**
- Neu: `control/src/Stats/Presentation/IngestController.php` (`POST /api/ingest/access-log`, Bearer je Knoten,
  Token in `INGEST_TOKENS` als Liste `node=token`)
- Neu: `control/src/Stats/Infrastructure/ProcessIngestBatchMessage.php` und Handler
- Test: `control/tests/Stats/IngestTest.php`

**Schnittstellen:**
- Erzeugt: `202 {"accepted": <n>}`; 401 ohne Token, 413 über `stats.ingest_max_lines` (Vorgabe 5000) mit Meldung
  „Zu viele Zeilen in einer Anfrage. Setze batch.max_events in Vector auf höchstens 5000.“

- [x] Schritt 1: Tests `testBatchIsStoredAndQueued`, `testDuplicateLinesCountOnce`, `testUnknownNodeIsRejected`,
  `testOversizedBatchIsExplained`.
- [x] Schritt 2: Umsetzen: Endpunkt schreibt nur `ingest_batches` und stellt die Nachricht ein.
- [x] Schritt 3: Commit (zusammen mit Aufgabe 4).

  Umgesetzt: eigene Firewall `ingest` mit `IngestTokenAuthenticator` (Token ab 32 Zeichen), Knoten der Zeilen muss
  zum Token passen (403), Grenzen `stats.ingest_max_lines` und `stats.ingest_max_line_bytes`, Tests in
  `IngestTest.php`. Doppelte Zeilen über Lieferungen hinweg prüft `AccessLogProcessorTest::testDuplicateLinesCountOnce`.

### Aufgabe 4: Verarbeitung der Zeilen zu Verbindungen

**Dateien:**
- Neu: `control/src/Stats/Application/AccessLogParser.php` (JSON-Zeile von Traefik: `ClientHost`, `StartUTC`,
  `Duration` in ns, `RequestPath` samt Parametern, `RequestHost`, `DownstreamStatus`, `DownstreamContentSize`,
  `RouterName`, `request_User-Agent`, `request_Referer`), `GeoLookup.php` (Schnittstelle) mit `Infrastructure/DbIpGeoLookup.php` (mmdb über
  `geoip2/geoip2`), `ListenerKey.php`, `Classifier.php` (Verbreitungsweg aus `src`, Referer, User-Agent nach
  `stats.platform_patterns`; Player und Gerät aus User-Agent; Filter nach `stats.bot_patterns`, `stats.excluded_asns`,
  `stats.excluded_networks`)
- Neu: Befehl `app:geoip:update` (lädt DB-IP Lite City und ASN des aktuellen Monats nach `GEOIP_DIR`, prüft die Datei,
  tauscht atomar), Eintrag im Scheduler monatlich
- Test: `control/tests/Stats/AccessLogParserTest.php`, `ClassifierTest.php`, `ProcessIngestTest.php`

**Schnittstellen:**
- Erzeugt: `AccessLogParser::parse(string $line): ?ParsedAccess` (null bei Zeilen, die kein Hörer-Abruf sind, etwa
  `/status-json.xsl` oder Status ≥ 400); `Classifier::classify(ParsedAccess, GeoResult): Classification`.

- [x] Schritt 1: Tests mit echten Zeilenformaten aus Traefik 3.6 (Fixture-Datei, Daten erfunden): Mount auf Sender und
  Stream, Dauer, IPv6, fehlender Referer, `?src=radiode`, Bot „curl“, ASN eines Rechenzentrums ausgeschlossen.
- [x] Schritt 2: Test `testIpIsNeverStored`: nach der Verarbeitung steht die IP in keiner Spalte und in keinem Log.
- [x] Schritt 3: Umsetzen.
- [x] Schritt 4: Messung: 1 Mio. Zeilen gegen PostgreSQL im Test-Compose, Durchsatz je Worker festhalten. Reichen zwei
  Worker nicht für das Zehnfache der erwarteten Spitze (Annahme: 5000 gleichzeitige Hörer, eine Zeile je Abbruch),
  Plan anhalten und Valkey als Puffer vorschlagen.
  Gemessen am 17.12.2026 mit `STATS_THROUGHPUT_LINES` (`AccessLogProcessorTest::testThroughput`, Lieferungen zu
  1000 Zeilen, PostgreSQL 17 im Container auf dem Entwicklungsrechner): 1825 Zeilen je Sekunde ohne Sitzungen,
  501 bis 538 Zeilen je Sekunde mit Sitzungen (Aufgabe 5). Die zehnfache Spitze (50.000 Hörer, Sitzungen um 30 Minuten)
  ergibt rund 30 Zeilen je Sekunde; ein Sammelabbruch von 50.000 Zeilen puffert Vector, bis ein Worker ihn abgearbeitet
  hat. Valkey ist nicht nötig.
- [x] Schritt 5: Commit.

  Abweichungen: `maxmind-db/reader` statt `geoip2/geoip2` (liest dasselbe Format ohne Zusatzpakete);
  `ListenerKeys.php` statt `ListenerKey.php`; Zuordnung zu Sender und Stream in `StreamResolver.php` in der
  Reihenfolge des Verteilers; Scheduler prüft täglich auf neue GeoIP-Daten, `migrate` lädt sie beim Ausrollen;
  Tests in `AccessLogProcessorTest.php` und `GeoIpUpdaterTest.php`, Testdatenbanken aus
  `tests/Fixtures/geoip/build.py`. Neue Einstellungen: `stats.ignored_paths`, `stats.platform_patterns`,
  `stats.default_channel`, `stats.player_patterns`, `stats.device_patterns`, `stats.bot_patterns`,
  `stats.exclude_missing_user_agent`, `stats.excluded_asns`, `stats.excluded_networks`.


### Aufgabe 5: Sitzungen

**Dateien:**
- Neu: `control/src/Stats/Application/SessionBuilder.php`
- Test: `control/tests/Stats/SessionBuilderTest.php`

**Schnittstellen:**
- Erzeugt: `SessionBuilder::merge(Connection $connection): ListeningSession` (fügt an eine Sitzung desselben Hörers und
  Senders an, deren Ende höchstens `stats.session_merge_gap` zurückliegt, sonst neue Sitzung; setzt `counted` nach
  `stats.min_session_duration`).

- [x] Schritt 1: Tests `testGapBelowThresholdMerges`, `testGapAboveThresholdSplits`, `testStreamChangeStaysOneSession`,
  `testShortSessionIsNotCounted`, `testOutOfOrderConnectionsMergeTheSame` (Zeilen in vertauschter Reihenfolge), jeweils
  auch mit `stats.session_merge_gap` = 120.
- [x] Schritt 2: Umsetzen mit Sperre je Hörer-Schlüssel (`SELECT … FOR UPDATE`), damit zwei Worker nicht zwei
  Sitzungen anlegen. Test mit zwei Verbindungen in parallelen Transaktionen gegen PostgreSQL.
- [x] Schritt 3: Commit.

  Umgesetzt: `SessionBuilder::mergeAll(list<int>)` läuft in der Transaktion der Verarbeitung; je Hörer und Sender eine
  Sperre `pg_advisory_xact_lock` (statt `FOR UPDATE`, weil eine neue Sitzung noch keine Zeile zum Sperren hat), eine
  Abfrage der berührten Sitzungen und das Zusammenfügen im Speicher. Neue Einstellungen `stats.session_merge_gap`
  (30 s, 0 bis 3600) und `stats.min_session_duration` (60 s, 0 bis 3600).

### Aufgabe 6: Verdichtung und Kennzahlen

**Dateien:**
- Neu: `control/src/Stats/Application/Aggregator.php` (Stunden neu rechnen, die von neuen Sitzungen berührt sind;
  gleichzeitige Hörer je Viertelstunde per Sweep über Beginn und Ende), `Uniques.php`, `KpiQuery.php`
- Neu: `control/src/Stats/Presentation/StatsController.php` (`GET /api/stations/{slug}/stats?from=&to=&stream=&channel=&group=hour|day|weekday|region|channel|player|stream|show`,
  `GET …/stats.csv` mit gleichen Parametern)
- Test: `control/tests/Stats/AggregatorTest.php`, `KpiQueryTest.php`, `StatsControllerTest.php`

**Schnittstellen:**
- Erzeugt: Kennzahlen aus dem Entwurf: Sitzungen, Hörstunden, durchschnittliche Hördauer, einzelne Hörer (Tag, Woche,
  Monat), Spitze und Durchschnitt gleichzeitiger Hörer je Viertelstunde, Verteilung nach Stunde und Wochentag,
  Vergleich mit Vorzeitraum und Vorjahr.

**Umgesetzt (Entscheidung von Claude):** Die Sitzungsbildung trägt berührte Stunden in `stats_dirty_hours` ein
(sortiert in einer Anweisung, damit zwei Worker nicht übers Kreuz warten). Die Verdichtung nimmt sie mit
`FOR UPDATE SKIP LOCKED` und rechnet jede Stunde vollständig neu; sie läuft nach jeder Lieferung
(`AggregateStatsMessage`) und im Abstand `stats.aggregate_interval_seconds`, höchstens `stats.aggregate_batch_hours`
Stunden je Lauf. Sekundengenau: Beginn auf die Sekunde abgerundet, Ende = Beginn + Dauer, damit die Summe über alle
Stunden genau die Hördauer ergibt. Eine Sitzung zählt als Sitzung in der Stunde ihres Beginns und beim Stream, mit dem
sie begann. Durchschnitt gleichzeitiger Hörer = Hörsekunden geteilt durch verstrichene Zeit. Player, Gerät und Stadt
kommen aus den Sitzungen; einzelne Hörer mit Filter ebenfalls (live), ohne Filter aus `stats_uniques`. Längster
Zeitraum `stats.max_query_days` (400 Tage). `group=show` folgt mit Aufgabe 7.

- [x] Schritt 1: Tests mit erfundenen Sitzungen und von Hand gerechneten Werten (Tabelle in `StatsFixtures`), auch über
  Mitternacht und Monatsgrenze.
- [x] Schritt 2: Test `testTeamSeesOwnStationOnly`, `testCsvUsesSemicolonAndGermanDecimal`.
- [x] Schritt 3: Umsetzen.
- [x] Schritt 4: Commit.

### Aufgabe 7: Sendeplan und Titel

**Dateien:**
- Neu: `control/src/Programme/Domain/Show.php` (`shows`: `station_id`, `name`, `description`),
  `ShowSlot.php` (`show_slots`: Wochentag, Beginn, Ende, gültig von/bis), `ShowException.php` (einzelne Termine,
  Ausfall oder Verschiebung)
- Neu: `control/src/Programme/Presentation/ShowController.php`, Kennzahlen je Sendung in `KpiQuery` (`group=show`),
  Hörer je Titel aus `track_plays` (`GET …/stats/tracks`)
- Test: `control/tests/Programme/ShowScheduleTest.php`

**Umgesetzt (Entscheidung von Claude):** Eine Ausnahme nennt den ausfallenden Tag, einen Termin oder beides
(verschoben). Sendungen und Titel werden direkt an den Sitzungen gemessen (`OverlapQuery`), weil ihre Grenzen nicht auf
Viertelstunden fallen; die Suche begrenzt den Beginn mit der längsten Sitzung im Zeitraum, damit sie den Index nutzt.
Hörer je Titel: neueste zuerst, höchstens `stats.track_rows_max` (500). Grenzen des Sendeplans: `programme.max_shows`
(200), `programme.max_slots_per_show` (50). Ansicht der Termine: `GET …/programme?from=&to=`. Prüfpunkt 4 aus „Review
Focus“ (Daten nach dem Abschluss) gehört zu Aufgabe 8.

- [x] Schritt 1: Tests `testSlotAcrossMidnight`, `testExceptionReplacesSlot`, `testListenersPerTrackUseOverlap`, dazu
  Kennzahlen je Sendung, Rechte (Team sieht, Admin ändert, fremder Sender 404) und Prüfung der Sendezeiten.
- [x] Schritt 2: Umsetzen.
- [x] Schritt 3: Commit.

### Aufgabe 8: Abschluss von Zeiträumen und Fassungen

**Dateien:**
- Neu: `control/src/Stats/Domain/ReportVersion.php` (`stats_report_versions`: `station_id`, `period`, `version`,
  `rules` JSONB mit Regelstand, `figures` JSONB, `created_at`, `created_by`, `superseded_by`)
- Neu: `control/src/Stats/Application/PeriodCloser.php` (Scheduler täglich: schließt Monate, deren Ende
  `stats.period_close_delay` zurückliegt; löscht danach den Hörer-Schlüssel des Monats)
- Neu: `POST /api/operator/stats/{slug}/{period}/versions` (neue Fassung, nur Betrieb, Audit)
- Test: `control/tests/Stats/PeriodCloserTest.php`

**Umgesetzt (Entscheidung von Claude):** Der Abschluss prüft stündlich. Eine Fassung enthält Gesamtwerte, Vormonat,
Vorjahr und die Gruppierungen Tag, Wochenraster, Region, Stadt, Weg, Stream, Player, Gerät und Sendung. Der Regelstand
nennt eigene Prüfnetze nur als Anzahl, weil Berichte an Werbekunden gehen. Eine neue Fassung kann nach den aktuellen
Regeln neu zählen (`recount`): Mindestdauer, Bot-Muster, fehlender User-Agent und Netzbetreiber; Ausschlüsse über
Prüfnetze bleiben (keine Adressen gespeichert), eine geänderte Lücke gilt für neue Daten. Lesen:
`GET …/stats/versions` (mit `late_data`) und `GET …/stats/versions/{period}?version=`.

- [x] Schritt 1: Tests `testMonthClosesAfterDelay` (auch mit Frist 3 Tage), `testLateDataDoesNotChangeVersion`,
  `testNewVersionIsMarkedAndOldStaysReadable`, `testListenerKeyIsDeletedOnClose`, dazu Rechte und offener Monat (409).
- [x] Schritt 2: Umsetzen.
- [x] Schritt 3: Commit.

### Aufgabe 9: Mediadaten, PDF und Freigaben

**Dateien:**
- Neu: `control/src/Reports/Application/MediaReport.php` (baut den Bericht aus einer Fassung), `SvgChart.php`
  (Linie, Balken, Wochenraster), `templates/reports/media.html.twig`, PDF über Dompdf
- Neu: `control/src/Reports/Domain/ReportShare.php` (`report_shares`: Sender, Token-Hash, Ablauf, angelegt von,
  zurückgezogen am) und Rolle `advertiser` mit Zugriff je Sender (`advertiser_access`)
- Neu: `GET /api/stations/{slug}/reports/{period}`, `…/report.pdf`, `POST …/shares`, `GET /shared/{token}` (öffentlich,
  nur Fassungen, 404 nach Ablauf mit Text „Diese Freigabe ist abgelaufen. Frag beim Sender nach einem neuen Link.“)
- Ändern: `Station` um `logo` (Datei, geprüft auf PNG/SVG bis `reports.logo_max_bytes`) und `brand_color`
- Test: `control/tests/Reports/MediaReportTest.php`, `ReportShareTest.php`

**Umgesetzt (Entscheidung von Claude):** Werbekunden sind Mitglieder eines Senders mit der Rolle `advertiser`; eine
eigene Tabelle `advertiser_access` entfällt, weil die Mitgliedschaft je Sender schon besteht. Sie sehen nur
Mediadaten (`STATION_REPORTS`), keine Live-Statistik, keine Senderdaten und keine Freigaben; fremde Sender antworten
mit 404. Logo und Farbe liegen in `station_brandings`, damit das Logo nicht mit jedem Sender geladen wird. Ein SVG-Logo
darf keine Skripte, Ereignis-Attribute, Entitäten oder Verweise nach außen enthalten und wird mit
`Content-Security-Policy: sandbox` ausgeliefert. Freigabelinks zeigen immer die aktuelle Fassung des Monats, gelten
`reports.share_default_days` Tage (höchstens `reports.share_max_days`), lassen sich zurückziehen und stehen nur in der
Antwort beim Anlegen; gespeichert ist der Hash. Öffentlich unter `GET /api/shared/{token}`, `…/report.pdf`, `…/logo`.
Neue Einstellungen: `reports.default_brand_color`, `reports.top_rows`, `reports.logo_max_bytes`,
`reports.share_default_days`, `reports.share_max_days`. Die Schrift auf der Senderfarbe wählt der Bericht nach dem
höheren Kontrast (Tinte oder Weiß).

- [x] Schritt 1: Tests `testEveryFigureNamesItsDefinition`, `testShareExpires`, `testAdvertiserSeesOnlyGrantedStations`,
  `testGuessedIdOfOtherStationIs404`, `testPdfHasLogoAndEveryPage` (PDF nach Bild, jede Seite angesehen), dazu
  Logo-Prüfung, Grenzen der Freigabe, Zurückziehen und Rechte des Teams.
- [x] Schritt 2: Umsetzen.
- [x] Schritt 3: Commit.

### Aufgabe 10: Oberfläche Statistik und Mediadaten

**Dateien:**
- Neu: `control/frontend/src/views/station/StatsTab.vue` (Zeitraum, Filter, Kennzahlen, Verlauf, Wochenraster, Regionen,
  Verbreitungswege, CSV), `ReportsTab.vue` (Fassungen, PDF, Freigaben), `views/ProgrammeView.vue` (Sendeplan),
  Bausteine `components/charts/*.vue` nach Skill `dataviz` im Werkbank-Design
- Neu: Seite für Werbekunden `views/AdvertiserView.vue` und öffentliche Seite `views/SharedReportView.vue`
- Test: `control/frontend/tests/stats.spec.ts`, `reports.spec.ts`

**Umgesetzt (Entscheidung von Claude):** Der Sendeplan ist ein Reiter des Senders (`views/station/ProgrammeTab.vue`)
und keine eigene Seite, weil er wie Statistik und Mediadaten zu genau einem Sender gehört. Dazu kam
`views/ReportView.vue` (`/reports/:slug/:period`), damit Team und Werbekunden eine Fassung im Browser lesen, bevor sie
das PDF laden; Bildschirm, Freigabeseite und PDF zeigen dieselben Diagramme aus `SvgChart`. Werbekunden landen nach
der Anmeldung auf `/reports` und sehen in der Leiste nur „Mediadaten“. Diagramme haben `role="img"`, Titel,
Beschreibung und die Werte als aufklappbare Tabelle.

- [x] Schritt 1: Tests für Filter, leere Zeiträume („Für diesen Zeitraum gibt es noch keine Hördaten.“), Hinweis auf
  neue Fassung.
- [x] Schritt 2: Umsetzen, hell und dunkel, Tabellen auf dem Handy zweizeilig, Diagramme mit Textalternative.
- [x] Schritt 3: Bilder hell, dunkel und mobil mit Vorführdaten, Kontrastlauf über sechs Seiten hell und dunkel ohne
  Befund, keine Seite breiter als das Handy.
- [x] Schritt 4: Commit, Pull Request „Statistik und Mediadaten“ (`--label minor`), Auto-fix, mergen bei grüner CI.

### Aufgabe 11: Gesamtlauf und Ausrollen

- [x] Schritt 1: `tests/e2e/streams.sh` um Hörer erweitern: drei Abrufe mit `?src=`, Abbruch, Vector liefert, Sitzungen
  und Kennzahlen stimmen mit den erwarteten Werten.
  Umgesetzt in PR #21: Traefik und Vector laufen im Gesamtlauf mit; die Mindestdauer einer Sitzung steht dort auf
  2 Sekunden, weil die Testhörer nur 3 bis 8 Sekunden hören.
- [ ] Schritt 2: Ausrollen nach `deploy/origin/README.md` mit Sicherung vorher, Prüfung danach, Eintrag im
  Serverprotokoll.
- [ ] Schritt 3: Ab dem Tag, an dem Visador und wismar.fm auf die Plattform zeigen, einen vollen Monat messen; Phase 1b
  ist fertig, wenn die erste Fassung beider Sender abgeschlossen ist.
