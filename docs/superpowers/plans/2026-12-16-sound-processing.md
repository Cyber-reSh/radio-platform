# Klangbearbeitung je Sender – Bauplan

> Ausführung: seriell von Claude in dieser Sitzung (Vorgabe des Betreibers: bauen seriell, gegenlesen danach).

**Ziel:** Klangbearbeitung mit den eingebauten Werkzeugen von Liquidsoap je Sender, live einstellbar mit Vorhören,
Umschalten planbar.

**Aufbau:** control speichert Regler und Pläne, rendert die Kette ins Skript und schickt Werte über den encoder-agent
an einen Unix-Socket des Liquidsoap-Prozesses. Vorhören über `output.harbor`, von control durchgereicht.

**Entwurf:** `docs/superpowers/specs/2026-12-16-sound-processing-design.md`

## Feste Vorgaben

- Bezeichner, Routen, Schlüssel englisch; Oberfläche, Meldungen, Kommentare, Commits deutsch mit Umlauten.
- Jede Einstellung mit Vorgabe, Grenzen, deutscher Fehlermeldung, Beschreibung; Tests auch mit anderen Werten.
- Fehler `{"error": {"code", "message"}}` mit Ursache und nächstem Schritt.
- Tests gegen PostgreSQL 17; Version und Tags fasst der Pull Request nicht an, Label `minor`.

## Schwerpunkte der Prüfung

1. Veraltete Live-Daten dürfen nie als „0 Hörer“ zählen und einen Plan auslösen.
2. Ein Wert außerhalb der Grenzen kommt weder über control noch über den Socket in den Prozess.
3. Ein hängender Vorhör-Hörer oder Agent hält die Sendung nicht an (Aussetzer-Zählung im Encoder-Lauf).
4. Gespeicherte Werte ohne neuen Regler fallen auf die Vorgabe zurück.
5. Die Werte ändern den Skript-Hash nicht; das Umschalten bei Durchleitung ändert ihn.

## Aufgaben

### 1. Regler, Voreinstellungen, Prüfung
- `control/src/Sound/Application/SoundParameters.php` (Definition je Regler, Stufen, Voreinstellungen,
  `defaults()`, `normalize(array): array` mit Rückfall, `validate(array): list<violation>`).
- Test `control/tests/Sound/SoundParametersTest.php`: Grenzen, unbekannte Schlüssel, Rückfall, jede Voreinstellung
  gültig, Vorgabe innerhalb der Grenzen.

### 2. Daten und Durchleitung
- Entität `StationSound`, `SoundSwitchPlan`, `ListenerSample`, Migration.
- `StationStream::isPassthrough()` berücksichtigt die Bearbeitung; `StationSound::switchRestartsStation()`.
- Tests: Durchleitung aus bei Bearbeitung, Neustart nur bei durchleitbaren Streams oder Weitergaben.

### 3. Skript
- `station.liq.twig`: Socket, Werte aus Datei, Kette zweimal, Umschalter mit Überblendung, Messbefehle,
  Vorhör-Ausgang mit Token und Selbst-Stopp. `ScriptRenderer` liefert Vorgaben, Port des Vorhörens, Bitrate,
  Regelbereich.
- Golden Files neu, `liquidsoap --check` im Abbild für alle drei.

### 4. Skriptliste
- `InternalEncoderController::scripts` mit `sound`; Hash nur über das Skript. Test.

### 5. encoder-agent
- `sound.rs` (Socket-Client, Datei), Erweiterung `agent.rs` (Datei vor Start, Push bei Änderung), `status.rs`
  (neue Routen mit Token), `runner.rs` (Umgebung je Prozess). Tests gegen einen Test-Socket.

### 6. control-Schnittstelle
- `EncoderAgentClient`, `SoundController` (GET, draft, apply, discard, meters, preview, stream), Einstellungen
  `sound.*`, Audit. Tests je Rolle und Fehlerfall mit gefälschtem Agent.

### 7. Planen
- Proben im LivePoller, `QuietestTime` (Vorhersage), `SoundSwitchExecutor`, Nachricht und Handler, Schedule,
  Endpunkte switch, plan, suggestion. Tests mit anderen Einstellungswerten.

### 8. Oberfläche
- Reiter „Klang“: `SoundTab.vue`, `SoundMeters.vue`, `SoundStage.vue`, `SwitchDialog.vue`, `lib/sound.ts`,
  Gruppentitel `sound`, `planning`, Audit-Bezeichnungen. Vitest.

### 9. Lauf und Ausrollen
- `encoder/tests/integration.sh`: Kette, `sound.apply`, Vorhören mit und ohne Token, keine Aussetzer.
- `.env.example`, `compose.yaml`, README, Anleitung.

### 10. Abschluss
- Alle Prüfungen lokal, Bild der Oberfläche hell, dunkel, Handy; Pull Request mit Label `minor`.
