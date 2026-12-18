# radio-platform

Streaming-Plattform für lokale Radiosender. Die Sender schicken ihr Programm wie gewohnt per Icecast- oder Shoutcast-Protokoll,
die Plattform kodiert es in HE-AAC, AAC-LC und MP3, liefert es über HTTPS an die Hörer aus und erfasst jede Hörsitzung für
Statistik und Mediadaten. Grundlage ist GRoSP von peaceman.

Aktuelle Version: 0.1.0

## Aufbau

| Teil | Ordner | Aufgabe |
|---|---|---|
| Steuerung | `control/` | Symfony 7.4 und Vue 3: Weboberfläche, API, Konten, Sender, Streams, Statistik |
| Kodierung | `encoder/` | Liquidsoap mit FDK-AAC, ein Prozess je Sender, geführt von `encoder-agent` |
| Origin | `icecast/` | Icecast nimmt die Streams von Liquidsoap an und liefert sie aus |
| Dienste | `services/` | Rust: `balancer` (Verteiler), `encoder-agent`, später `eas` und `nss` |
| Betrieb | `deploy/` | Docker Compose für Entwicklung, Tests und den Server |

Entwurf: [docs/superpowers/specs/2026-12-16-radio-platform-design.md](docs/superpowers/specs/2026-12-16-radio-platform-design.md)

## Ersteinrichtung und Betrieb

Solange es kein Admin-Konto gibt, führt jede Adresse der Oberfläche auf die Ersteinrichtung. Sie verlangt einen
Einrichtungscode, den nur der Betreiber sieht: auf dem Server mit `./deploy.sh setup-code`, lokal mit
`php bin/console app:setup-code` im Ordner `control/`. Health-, API- und Statuspfade bleiben dabei erreichbar.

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
| Ersatzprogramm | Audiodatei, die läuft, solange die Zuspielung fehlt |
| Bisherige Stream-Adressen | Adressen vom alten Server, die die Plattform weiter beantwortet |
| An fremde Server senden | Die Plattform schickt einen Hörer-Stream zusätzlich an einen anderen Icecast- oder Shoutcast-Server |

Nach dem Anlegen eines Senders führt eine Einrichtungsliste auf der Senderseite durch die Schritte bis zum ersten Hörer.

## Klang

Jeder Sender kann sein Programm auf der Plattform bearbeiten lassen: Regelverstärker, Equalizer, Mehrband-Kompressor,
Stereobreite und Begrenzer aus Liquidsoap, einstellbar im Reiter „Klang“ mit Pegeln, Vorhör-Stream und Entwurf. Das
Ein- und Ausschalten lässt sich planen: zu einer Uhrzeit, zur ruhigsten Zeit laut Hörerverlauf oder sobald niemand
zuhört. Anleitung: [docs/sound-processing.md](docs/sound-processing.md).

## Prüfen

| Was | Befehl | Ort |
|---|---|---|
| Tests der Steuerung gegen PostgreSQL 17 | `php bin/phpunit` | `control/` |
| Statische Analyse | `vendor/bin/phpstan analyse` | `control/` |
| Oberfläche | `npm test` und `npm run typecheck` | `control/frontend/` |
| Rust-Dienste | `cargo test` und `cargo clippy --all-targets -- -D warnings` | `services/` |
| Encoder im Lauf: AAC, MP3, Durchleitung, Shoutcast, Ersatzprogramm, Störungen, Klang und Vorhören | `bash encoder/tests/integration.sh` | Wurzel |
| Gesamtlauf: control, Worker, Agent, Liquidsoap, Icecast, balancer | `bash tests/e2e/streams.sh` | Wurzel |

Beide Läufe bauen ihre Abbilder selbst; `BUILD=0` nimmt vorhandene, `KEEP=1` lässt Container und Netz zum Nachsehen stehen.
Aufgeräumt wird nur, was der Lauf selbst angelegt hat (Label `rp-it` bzw. `rp-e2e`).

## Version und Tag

Die Version steht in der Datei `VERSION`. Sie wird nie von Hand geändert. Beim Merge eines Pull Requests nach `main` berechnet die CI
die nächste Version (`.github/workflows/release.yml`, Rechnung in `bin/next-version`), schreibt sie in `VERSION`, ersetzt den
Platzhalter `0.1.0` in `README.md` und `docs/`, legt einen Commit mit `[skip ci]` und das annotierte Tag `vMAJOR.MINOR.PATCH` an.

Die Stufe steht als genau ein Label am Pull Request:

| Label | Wann | Beispiel |
|---|---|---|
| `major` | Bruch mit bisherigem Verhalten | 0.4.2 → 1.0.0 |
| `minor` | neue Funktion | 0.4.2 → 0.5.0 |
| `patch` | Korrektur | 0.4.2 → 0.4.3 |

Ohne Label gilt `patch`. Wo im Text eine Versionsnummer steht, schreibt der Pull Request `0.1.0`.
