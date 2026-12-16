# radio-platform

Streaming-Plattform für lokale Radiosender. Die Sender schicken ihr Programm wie gewohnt per Icecast- oder Shoutcast-Protokoll,
die Plattform kodiert es in HE-AAC, AAC-LC und MP3, liefert es über HTTPS an die Hörer aus und erfasst jede Hörsitzung für
Statistik und Mediadaten. Grundlage ist GRoSP von peaceman.

Aktuelle Version: @@VERSION@@

## Aufbau

| Teil | Ordner | Aufgabe |
|---|---|---|
| Steuerung | `control/` | Symfony 7.4 und Vue 3: Weboberfläche, API, Konten, Sender, Streams, Statistik |
| Kodierung | `encoder/` | Liquidsoap mit FDK-AAC, ein Prozess je Sender, geführt von `encoder-agent` |
| Origin | `icecast/` | Icecast nimmt die Streams von Liquidsoap an und liefert sie aus |
| Dienste | `services/` | Rust: `balancer` (Verteiler), `encoder-agent`, später `eas` und `nss` |
| Betrieb | `deploy/` | Docker Compose für Entwicklung, Tests und den Server |

Entwurf: [docs/superpowers/specs/2026-12-16-radio-platform-design.md](docs/superpowers/specs/2026-12-16-radio-platform-design.md)

## Ersteinrichtung

Wird mit dem Ausrollen beschrieben (Plan Phase 1a, Aufgabe 15).

## Version und Tag

Die Version steht in der Datei `VERSION`. Sie wird nie von Hand geändert. Beim Merge eines Pull Requests nach `main` berechnet die CI
die nächste Version (`.github/workflows/release.yml`, Rechnung in `bin/next-version`), schreibt sie in `VERSION`, ersetzt den
Platzhalter `@@VERSION@@` in `README.md` und `docs/`, legt einen Commit mit `[skip ci]` und das annotierte Tag `vMAJOR.MINOR.PATCH` an.

Die Stufe steht als genau ein Label am Pull Request:

| Label | Wann | Beispiel |
|---|---|---|
| `major` | Bruch mit bisherigem Verhalten | 0.4.2 → 1.0.0 |
| `minor` | neue Funktion | 0.4.2 → 0.5.0 |
| `patch` | Korrektur | 0.4.2 → 0.4.3 |

Ohne Label gilt `patch`. Wo im Text eine Versionsnummer steht, schreibt der Pull Request `@@VERSION@@`.
