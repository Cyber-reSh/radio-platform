# radio-platform

Streaming-Plattform für lokale Radiosender. Die Sender schicken ihr Programm wie gewohnt per Icecast- oder Shoutcast-Protokoll,
die Plattform kodiert es in HE-AAC, AAC-LC und MP3, liefert es über HTTPS an die Hörer aus und erfasst jede Hörsitzung für
Statistik und Mediadaten. Grundlage ist GRoSP von peaceman.

Aktuelle Version: <!--version-->0.49.3<!--/version-->

## Aufbau

| Teil | Ordner | Aufgabe |
|---|---|---|
| Steuerung | `control/` | Symfony 7.4 und Vue 3: Weboberfläche, API, Konten, Sender, Streams, Statistik |
| Kodierung | `encoder/` | Liquidsoap mit FDK-AAC, ein Prozess je Sender, geführt von `encoder-agent` |
| Origin | `icecast/` | Icecast nimmt die Streams von Liquidsoap an und liefert sie aus; der `standby-feeder` hält die Hörer über einen Neustart des Encoders |
| Dienste | `services/` | Rust: `balancer` (Verteiler), `encoder-agent`, `standby-feeder` (Überbrückung), `eas` (startet und entfernt Edge-Server), `nss` (Messdienst der Edge-Server), `loadgen` (Lastgenerator für Tests) |
| Edge-Server | `deploy/edge/` | Server in der Hetzner Cloud, die Streams an Hörer weiterreichen; `eas` nimmt sie je nach Auslastung dazu. Einrichten: [deploy/edge/README.md](deploy/edge/README.md) |
| Sicherung | `backup/` | restic sichert Datenbank, Ersatzdateien und Einstellungen täglich verschlüsselt auf einen anderen Server (S3 oder SFTP) |
| Mitschnitt | `control/` (Dienst `recorder`) | Zeichnet das Programm der Sender auf und löscht es nach der eingestellten Frist |
| Betrieb | `deploy/` | Docker Compose für Entwicklung, Tests und den Server |

Entwurf: [docs/superpowers/specs/2026-12-16-radio-platform-design.md](docs/superpowers/specs/2026-12-16-radio-platform-design.md)

## Ersteinrichtung und Betrieb

Solange es kein Admin-Konto gibt, führt jede Adresse der Oberfläche auf die Ersteinrichtung. Sie verlangt einen
Einrichtungscode, den nur der Betreiber sieht: auf dem Server mit `./deploy.sh setup-code`, lokal mit
`php bin/console app:setup-code` im Ordner `control/`. Health-, API- und Statuspfade bleiben dabei erreichbar.

Anmelden geht mit Passwort oder mit einem Passkey (Fingerabdruck, Gesicht oder PIN eines Geräts). Passkeys richtet jede Person
unter „Mein Konto“ ein; dorthin führt der eigene Name oben rechts. Auf dem Server erzeugt `./deploy.sh login-link <E-Mail>`
einen Link, der ein Konto ein Mal direkt anmeldet, lokal `php bin/console app:login-link <E-Mail>`.

Unter „Mein Konto“ ändert jede Person ihren Namen und ihr Passwort, schaltet einen zweiten Faktor ein (Code aus einer
Authenticator-App, dazu Wiederherstellungscodes) und meldet andere Geräte ab. Betreiber sehen unter „Konten“ alle Personen mit
Zugang, sperren sie, geben sie wieder frei und setzen einen verlorenen zweiten Faktor zurück. Ob Betreiber einen zweiten Faktor
haben müssen, steht in den Einstellungen unter „Anmeldung und Konten“.

Einrichten des Servers, Ausrollen, Sicherung und Rückweg: [deploy/origin/README.md](deploy/origin/README.md).

## Begriffe der Oberfläche

| Begriff | Bedeutung |
|---|---|
| Zuspielung | Das Programm, das vom Sendeprogramm (LibreTime, RadioBOSS …) zur Plattform kommt oder das die Plattform von einem laufenden Stream abholt |
| Hörer-Stream | Was Hörer abspielen. Jeder Sender bekommt je Stream-Format einen Hörer-Stream, etwa AAC mit 128 kbps |
| Stream-Format | Format, Bitrate und Adresskürzel eines Hörer-Streams, gültig für alle Sender (Seite „Stream-Formate“ unter Betrieb) |
| Adresskürzel | Teil jeder Adresse des Senders, etwa `visador` in `visador.out.<domain>/mp3` und `visador.in.<domain>` |
| Adresse der Zuspielung | `<kürzel>.in.<domain>` auf Port 443 mit TLS; ohne TLS `<kürzel>.in-legacy.<domain>` auf Port 8000 |
| Hörer-Adresse | `<kürzel>.out.<domain>/<format>`, etwa `visador.out.<domain>/mp3`; die bisherige `stream.<domain>/visador/mp3` gilt weiter |
| Shoutcast-kompatibel | Schalter am Hörer-Stream: Shoutcast-Adresse `/;`, Playlist `listen.pls` und Statusseiten `stats`, `7.html` auf der Hörer-Adresse |
| Reservequelle | Zweites Programm, das bei einem Ausfall von selbst übernimmt: ein zweites Sendeprogramm mit eigenem Zugang (Mount `/reserve`) oder ein Stream, den die Plattform abholt. Sie muss Ton liefern; mit dem ersten Ton der Zuspielung läuft wieder das Hauptprogramm |
| Ersatzprogramm | Audiodatei, die läuft, solange Zuspielung und Reservequelle fehlen |
| Bisherige Stream-Adressen | Adressen vom alten Server, die die Plattform weiter beantwortet |
| An fremde Server senden | Die Plattform schickt einen Hörer-Stream zusätzlich an einen anderen Icecast- oder Shoutcast-Server |
| Player | Fertiger Radioplayer für die Website eines Senders, angelegt im Reiter „Player“, mit eigener Kennung für die Statistik |
| Sendeplan für Hörer | Die Sendungen der nächsten Tage als Seite zum Einbetten und als JSON; der Sender schaltet ihn im Reiter „Sendeplan“ frei |
| Mediadaten | Der Bericht eines abgeschlossenen Monats für Werbekunden: Hörer, Hörstunden, Zeiten und Regionen, als Seite und als PDF (Reiter „Mediadaten“) |
| Freigabelink | Zeigt die Mediadaten eines Monats ohne Anmeldung, bis er abläuft oder zurückgezogen wird |
| Sendemeldung | Alle gespielten Titel eines Zeitraums mit Uhrzeit, Spieldauer und Angaben zum Tonträger, für GEMA und GVL (Reiter „Sendemeldung“) |
| Mitschnitt | Aufzeichnung des gesendeten Programms zum Nachhören, mit eingestellter Frist (Reiter „Mitschnitt“) |
| Einbettungscode | Die Zeile HTML, die den Player auf einer Website einbindet; drei Fassungen, siehe „Player einbetten“ |

Nach dem Anlegen eines Senders führt eine Einrichtungsliste auf der Senderseite durch die Schritte bis zum ersten Hörer.

## Klang

Jeder Sender kann sein Programm auf der Plattform bearbeiten lassen: Regelverstärker, Equalizer, Mehrband-Kompressor,
Stereobreite und Begrenzer aus Liquidsoap, einstellbar im Reiter „Klang“ mit Pegeln, Vorhör-Stream und Entwurf. Das
Ein- und Ausschalten lässt sich planen: zu einer Uhrzeit, zur ruhigsten Zeit laut Hörerverlauf oder sobald niemand
zuhört. Anleitung: [docs/sound-processing.md](docs/sound-processing.md).

## Alarme

Fällt die Zuspielung aus oder kommt nur Stille an, bekommen die Kontakte des Senders eine Mail. Je Sender kommen Kanäle
fürs Handy dazu: ntfy, Telegram oder ein Webhook, mit Testalarm und sichtbarem Zustand je Kanal. Anleitung:
[docs/alert-channels.md](docs/alert-channels.md).

## Player einbetten

Im Reiter „Player“ einer Senderseite legt der Sender Player für seine Websites an. Jeder Player hat drei Stile
(Glas und Cover, Konsole, Senderfarbe), vier Formen (Kapsel in der Ecke, Leiste über die ganze Breite, Karte in der
Seite, Knopf) und eine Popup-Seite. Farben, Logo, Cover, Pegelanzeige, laufende Sendung, Verlauf, Hörerzahl, Stream
und Ersatz-Stream stellt der Sender ein; die Vorschau zeigt jede Änderung sofort.

Der Einbettungscode kommt in drei Fassungen:

- **Immer aktuell:** `<script src="https://<kürzel>.out.<domain>/player.js" data-player="<id>" async></script>`
  lädt die jeweils neueste Fassung des Players.
- **Feste Version:** `/player-<version>.js` mit `integrity="sha384-…"` und `crossorigin="anonymous"`, für Seiten mit
  strenger Sicherheitsrichtlinie. Neue Funktionen kommen erst mit neuem Code.
- **Popup-Link:** ein Link auf `/player/<id>`, der den Player im eigenen Fenster öffnet.

Jeder Stream des Players trägt `?src=<kennung>`. Die Statistik zeigt die Hörer je Kennung, so sieht der Sender, über
welche Seite gehört wird. Statt der Hörer-Adresse kann der Player eine eigene Domain des Senders nutzen, sobald DNS und
Zertifikat dort geprüft sind.

Der Player nennt die laufende Sendung aus dem Reiter „Sendeplan“ und wechselt sie von selbst. `/now-playing.json` liefert
dazu `show` und `next_show` mit Name, Beginn und Ende. Läuft nach Plan keine Sendung, steht dort nur der Sender; laufen
zwei gleichzeitig, gilt die später begonnene.

Den ganzen Plan gibt der Sender im Reiter „Sendeplan“ für Hörer frei. Er liegt dann auf der Hörer-Adresse unter
`/player/schedule` (Seite für ein `iframe`, `?theme=light`, `dark` oder `auto`) und `/player/schedule.json`, mit den
Sendungen ab heute für die eingestellte Zahl von Tagen (Einstellung `player.schedule_days`).

Die Aufteilung „Webseiten“ im Reiter „Statistik“ zählt Sitzungen und Hördauer je Webseite, auf der ein Player eingebaut
ist. Der Player nennt ihren Namen beim Start, auch aus seinem eigenen Fenster. Gespeichert wird nur der Name, etwa
`beispiel.de`; `www.` und `m.` fallen weg (Einstellung `stats.site_prefixes`). Apps, Radiogeräte, direkte Links
und das ohne Webseite geöffnete Fenster des Players stehen als „direkt oder unbekannt“.

Unter „Hörgewohnheiten“ steht im Reiter „Statistik“, zu welcher Uhrzeit, wie lange und worüber gehört wird: nach Gerät,
Player, Verbreitungsweg oder Stream, für alle Tage, Montag bis Freitag oder das Wochenende, auch als CSV.

Die Pegelanzeige misst den laufenden Ton im Browser. Wo der Browser keine Tondaten liefert, etwa auf dem iPhone, zeigt
sie die Messwerte des Encoders. Der Player setzt keine Cookies und speichert nur die Lautstärke im Browser. Cover
sucht control serverseitig bei jedem Titelwechsel, auch ohne offenen Player: über die iTunes-Suche (Land in
`player.cover_country`) oder MusicBrainz (Einstellung `player.cover_source`). Leitstand und Reiter „Live“ zeigen sie
ebenfalls. Der Browser spricht dabei nur mit der Plattform und dem Bildserver der Cover.

Mit der Option „HLS zuerst“ beginnt ein Player mit HLS und wechselt die Qualität je nach Verbindung. Safari und iOS
spielen HLS selbst; alle anderen Browser laden dafür ein zweites Stück des Players mit hls.js nach
(`/player/hls-<version>.js`, mit Prüfwert). Gelingt HLS nicht, spielt der Player den gewählten Stream weiter: sofort,
wenn die Hauptliste fehlt, sonst nach so vielen Fehlern in Folge, wie „Fehler bis zum Wechsel von HLS auf Icecast“
(`player.hls_max_errors`) nennt. Ein neuer Start versucht HLS erneut.

## HLS mit wechselnder Qualität

Seit Version 0.48.0 gibt es jeden Sender zusätzlich als HLS. Der Schalter „HLS“ steht im Reiter „Allgemein“ der
Senderseite; die Icecast-Streams laufen daneben weiter.

- **Adresse:** `https://<kürzel>.out.<domain>/hls/live.m3u8`. Sie nennt die Qualitäten aus der Einstellung „Qualitäten
  für HLS“ (Vorgabe HE-AAC 48, AAC 96 und AAC 192 kbit/s); der Player wählt je nach Verbindung.
- **Verzögerung:** Der Ton kommt über HLS rund 10 bis 20 Sekunden später an als über Icecast. Kürzere Segmente
  (`hls.segment_seconds`) verringern den Abstand und erhöhen die Zahl der Abrufe.
- **Titel:** Der laufende Titel steht in den Segmenten und kommt im Player wie gewohnt aus `/now-playing.json`.
- **Auslieferung:** Der Verteiler schreibt in jede Liste Links, die für einen Hörer und eine kurze Frist gelten
  (`hls.link_ttl_seconds`). Die Segmente liefern die Edge-Server aus, solange sie freie Bandbreite melden, sonst der
  Origin.
- **Statistik:** Eine Hörsitzung über HLS zählt wie eine über Icecast und steht in allen Auswertungen. Unter
  „Hörgewohnheiten“ und in der Aufteilung nach Stream erscheint die am längsten gehörte Qualität als „HLS aac-96“.
  Eine Pause bis „Lücke innerhalb einer HLS-Sitzung“ (`hls.session_gap_seconds`) bleibt in derselben Sitzung.

Die Einstellungen stehen unter Einstellungen → „HLS mit wechselnder Qualität“. Was der Betreiber dafür einrichtet,
steht in `deploy/origin/README.md`, Abschnitt „HLS“.

## Fremde Bausteine

Fremde Bausteine stehen mit festem Stand im Repository: Actions auf einem Commit, die Basisabbilder der Dockerfiles mit Tag und
Digest. Dependabot schlägt neue Stände als Sammel-Pull-Request je Bereich vor (`.github/dependabot.yml`), der Wächter
`tests/guards/base-images-pinned.sh` hält lose Tags draußen. Ein Build-Argument (`RUST_IMAGE`, `DEBIAN_IMAGE`, `NODE_IMAGE`,
`COMPOSER_IMAGE`, `PHP_IMAGE`, `OCAML_IMAGE`) ersetzt eine Vorgabe beim Bauen durch ein anderes Abbild. Der Wächter
`tests/guards/opam-switch-path.sh` meldet Pfade, die die OCaml-Version des Basisabbilds fest nennen; der Encoder nimmt
seinen Pfad aus `opam var prefix` und baut so mit jedem Stand von `ocaml/opam`.

Der Player bringt für HLS die Bibliothek hls.js mit (Apache-2.0, leichter Bau ohne Untertitel und Tonspurwahl). Sie
steht mit fester Version in `control/frontend/package-lock.json` und wird als eigenes Stück gebaut.

## Mediadaten per Mail

Ein Sender kann seine Mediadaten einmal im Monat an Werbekunden schicken. Im Reiter „Mediadaten“ trägt der Sender-Admin die
Empfänger ein, wählt den Versandtag und schaltet den Versand ein. „Testmail an mich schicken“ zeigt vorher, was ankommt.

- Die Mail nennt die wichtigsten Zahlen des Vormonats mit der Veränderung zum Monat davor und führt über einen Freigabelink
  zum ganzen Bericht. Jeder Empfänger bekommt einen eigenen Link; er gilt so lange wie andere Freigabelinks und lässt sich
  einzeln zurückziehen.
- Verschickt wird erst, wenn der Monat abgeschlossen ist (`stats.period_close_delay`, Vorgabe 7 Tage). Ein früherer Versandtag
  verschiebt sich auf den Tag nach dem Abschluss. Wer nach dem Versandtag dazukommt oder den Versand später einschaltet, beginnt
  mit dem nächsten Monat.
- Je Empfänger und Monat gibt es genau einen Eintrag. Startet der Worker neu oder kommt ein Auftrag doppelt an, bleibt es bei
  einer Mail. Nimmt der Mailserver sie nicht an, folgen weitere Versuche (`reports.mail_retries`, `reports.mail_retry_minutes`).
- Abmelden geht ohne Konto: über den Link am Ende der Mail oder mit einem Klick im Mailprogramm (RFC 8058). Eine abgemeldete
  Adresse bleibt als gesperrt in der Liste, damit sie niemand versehentlich wieder einträgt. Wieder anmelden kann sich nur die
  Person selbst, über denselben Link.
- Uhrzeit, Kennzahlen und Zahl der Empfänger stehen in den Einstellungen (`reports.mail_hour`, `reports.mail_figures`,
  `reports.mail_max_recipients`).

## Sendemeldung für GEMA und GVL

Der Reiter „Sendemeldung“ eines Senders liefert drei CSV-Dateien für einen Monat, ein Quartal oder einen eigenen Zeitraum:

| Datei | Inhalt |
|---|---|
| Ausstrahlungen | Jede Ausstrahlung mit Datum, Uhrzeit, Dauer, Interpret, Titel, Album, Label, Labelcode, ISRC und Katalognummer |
| Titel mit Anzahl | Jeder Titel einmal, mit Zahl der Ausstrahlungen und gesamter Spieldauer |
| Lücken | Zeiten ohne gemeldeten Titel mit ihrem Grund und Titel, die auffällig lange liefen |

Dazu stehen im Reiter die Zahlen, nach denen die Verträge fragen: Sendestunden, Musikanteil, Hörer im eigenen Land je
Sendestunde, Anteil der Hörzeit im Ausland und Hörer je Tag. Welches Dateiformat angenommen wird, steht im Vertrag des
Senders oder im Lizenzportal.

ISRC, Label und die übrigen Angaben übernimmt die Plattform aus den Feldern, die das Sendeprogramm zusammen mit dem Titel
schickt. Bei Icecast sind das zusätzliche Parameter der Titelmeldung:

```
/admin/metadata?mode=updinfo&mount=/live&song=Interpret%20-%20Titel&isrc=DEA122600001&label=Kutter%20Records&labelcode=01234
```

Welche Feldnamen gelten, bestimmt die Einstellung „Felder der Quelle für die Sendemeldung“. Was fehlt, trägt die
Verwaltung des Senders im Reiter einmal je Titel nach. Nachrichten und Jingles bekommen dort die Markierung „Keine Musik“
und fehlen dann in der Meldung.

Die Sendezeit rechnet die Plattform aus den Verbindungen der Zuspielung. Sie bleiben 200 Tage gespeichert, das reicht für
ein Quartal und die drei Monate danach. Ältere Zeiträume zeigt der Reiter mit dem Hinweis „unvollständig“.

## Mitschnitt des Programms

Im Reiter „Mitschnitt“ schaltet die Verwaltung eines Senders die Aufzeichnung ein, wählt den Stream und die Frist in Tagen.
Danach lässt sich jede Stunde im Browser nachhören, zu einer Uhrzeit springen und ein Ausschnitt als Datei herunterladen.
Aufgezeichnet wird, was die Hörer bekommen, ohne neue Kodierung. Lücken stehen in der Liste des Tages.

Die Vorgabe sind sechs Wochen. So lange bewahren Rundfunkveranstalter in Hamburg und Schleswig-Holstein ihre Sendungen auf,
in Mecklenburg-Vorpommern drei Monate. Wird eine Sendung beanstandet, muss ihre Aufzeichnung bis zur Klärung bleiben: Lade
sie dann herunter, denn auf der Plattform verschwindet sie nach der Frist.

Ein Stream mit 128 kbit/s braucht 1,4 GB am Tag, sechs Wochen also rund 58 GB. Der Reiter rechnet das vor dem Einschalten
aus. Wird der Platz auf dem Server knapp, pausieren die Mitschnitte und die Betreiber bekommen eine Mail; die Sendung läuft
weiter. Dieselbe Mail kommt, wenn trotz eingeschaltetem Mitschnitt kein neuer Ton auf der Platte landet. Wo die Dateien
liegen, steht in [deploy/origin/README.md](deploy/origin/README.md) unter „Mitschnitt des Programms“.

## Prüfen

| Was | Befehl | Ort |
|---|---|---|
| Tests der Steuerung gegen PostgreSQL 17 | `php bin/phpunit` | `control/` |
| Statische Analyse | `vendor/bin/phpstan analyse` | `control/` |
| Oberfläche | `npm test` und `npm run typecheck` | `control/frontend/` |
| control vollständig wie in der CI, in gleichzeitigen Teilen (`DATABASE_URL` nennt ein PostgreSQL) | `bash tests/ci/control-tests.sh` | Wurzel |
| Rust-Dienste | `cargo test` und `cargo clippy --all-targets -- -D warnings` | `services/` |
| Startbefehl des Icecast-Abbilds mit dem Speiser der Überbrückung | `bash icecast/tests/entrypoint.test.sh` | Wurzel |
| Kennung für den Inhalt eines Abbilds (gleicher Inhalt behält sein Abbild) | `bash tests/content-id.sh` | Wurzel |
| Encoder im Lauf: AAC, MP3, Durchleitung, Shoutcast, Reservequelle, Ersatzprogramm, Störungen, Klang und Vorhören | `bash encoder/tests/integration.sh` | Wurzel |
| Tägliche Sicherung gegen PostgreSQL, S3 und SFTP | `bash backup/tests/integration.sh` | Wurzel |
| Sicherung über `deploy.sh`: einrichten, zurückholen, Rückweg | `bash deploy/origin/tests/remote-backup.test.sh` | Wurzel |
| Gesamtlauf: control, Worker, Agent, Liquidsoap, Icecast, balancer, Hörer über einen Neustart des Encoders | `bash tests/e2e/streams.sh` | Wurzel |
| Edge-Server als Container gegen den Gesamtlauf: Start über control, Relay, Messwerte, Trennen der Hörer, Ausfall des Origin | `bash deploy/edge/tests/edge.sh` | Wurzel |
| Lasttest der Edge-Server mit Consul, `eas` und einer Attrappe der Hetzner-API (Lauf von Hand, [Ablauf](deploy/edge/tests/scale.md)) | `bash deploy/edge/tests/scale.sh` | Wurzel |
| Video über zwei Edge-Server: Testbild per RTMP, Zuschauer über HLS, eine Sitzung je Zuschauer (Lauf von Hand, [Ablauf](deploy/edge/tests/scale.md#lokaler-lauf-mit-bild-videosh)) | `bash deploy/edge/tests/video.sh` | Wurzel |

Die Läufe mit Encoder, der Gesamtlauf und `backup/tests/integration.sh` bauen ihre Abbilder selbst; `BUILD=0` nimmt vorhandene,
`KEEP=1` lässt Container und Netz zum Nachsehen stehen. `remote-backup.test.sh` nimmt das Abbild aus `BACKUP_IMAGE`.
Aufgeräumt wird nur, was der Lauf selbst angelegt hat (Label `rp-it`, `rp-e2e` oder `rp-bt`, bei `remote-backup.test.sh` das eigene Compose-Projekt).

Der Gesamtlauf öffnet die Oberfläche zusätzlich in einem Browser und meldet jeden Verstoß gegen die Content-Security-Policy:
alle Seiten angemeldet unter der Richtlinie aus `deploy/origin/compose.yaml` (`TRAEFIK_CSP`), das Popup des Players unter seiner
eigenen (`tests/e2e/csp-check.mjs`). Danach meldet er sich dort über einen Anmeldelink an, richtet einen Passkey ein und kommt damit
wieder herein (`tests/e2e/passkey-check.mjs`). Dafür braucht der Rechner des Laufs Node 22 oder neuer und Chrome, Chromium oder Edge.
Fehlt eines davon, meldet der Lauf die Prüfung als übersprungen; mit `CSP_CHECK=required` zählt das als Fehler, so läuft sie in der CI.

In der CI (`.github/workflows/ci.yml`) laufen unabhängige Prüfungen gleichzeitig (`tests/ci/parallel.sh`), die Abbilder eines Jobs
entstehen zusammen (`tests/ci/images.hcl`). Die Repo-Variable `CI_RUNNER` schickt die Jobs auf eigene Runner; Aufbau, Grenzen und
Rückweg stehen in `ci/runner/README.md`. Ohne sie laufen alle Jobs auf Rechnern von GitHub.

## Version und Tag

Die Version steht in der Datei `VERSION`. Sie wird nie von Hand geändert. Beim Merge eines Pull Requests nach `main` berechnet die CI
die nächste Version (`.github/workflows/release.yml`, Rechnung in `bin/next-version`) von der aktuellen `VERSION` auf `origin/main`,
schreibt sie mit `bin/write-version` in `VERSION`, in die Zeile „Aktuelle Version“ dieser README und anstelle des Platzhalters
`@@VERSION@@` in `README.md` und `docs/`, <!--keep-->
legt einen Commit mit `[skip ci]` und das annotierte Tag `vMAJOR.MINOR.PATCH` an (`bin/assign-version`). Werden mehrere Pull Requests kurz nacheinander gemergt, bekommt jeder
seine eigene Nummer: Bewegt sich `main` zwischen Rechnen und Push, rechnet der Lauf neu. Zeilen, die den Platzhalter beschreiben,
tragen die Marke `keep` (ein HTML-Kommentar) und bleiben unberührt.

Die Stufe steht als genau ein Label am Pull Request:

| Label | Wann | Beispiel |
|---|---|---|
| `major` | Bruch mit bisherigem Verhalten | 0.4.2 → 1.0.0 |
| `minor` | neue Funktion | 0.4.2 → 0.5.0 |
| `patch` | Korrektur | 0.4.2 → 0.4.3 |

Ohne Label gilt `patch`. Pull Requests von Dependabot heben die Version immer um `patch`: Dependabot hängt die Stufe des Pakets
als Label an, über die Stufe der Plattform sagt sie nichts (Autoren und Stufe: Repository-Variablen `RELEASE_FIXED_LEVEL_AUTHORS`
und `RELEASE_FIXED_LEVEL`). Wo im Text eine Versionsnummer steht, schreibt der Pull Request `@@VERSION@@`. <!--keep-->
