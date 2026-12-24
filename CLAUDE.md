# radio-platform – Projektregeln

Entwurf: `docs/superpowers/specs/2026-12-16-radio-platform-design.md`. Pläne: `docs/superpowers/plans/`.

## Sprache
- Bezeichner, Routen, Pfade, Abfrageparameter, Tabellen, Spalten, Einstellungsschlüssel, Umgebungsvariablen, Dateinamen: englisch.
- Oberfläche, Meldungen, Mails, Logs für Betreiber, Doku: deutsch mit echten Umlauten.
- Kommentare und Commit-Messages: deutsch.

## Code
- Nichts fest im Code: Schwellen, Fristen, Grenzen, Listen und Adressen sind Einstellungen mit Vorgabe.
  Laufzeit-Einstellungen: `control/src/Settings/Application/Definitions.php`. Einstellungen für das Ausrollen: `deploy/origin/.env.example`.
  Jede hat Grenzen, eine Prüfung mit deutscher Fehlermeldung und eine Beschreibung. Tests prüfen auch andere Werte als die Vorgabe.
- Fehlermeldungen nennen Ursache und nächsten Schritt. API-Fehler: `{"error": {"code": "...", "message": "..."}}`.
- Jede Meldung, die eine Mail ankündigt, nutzt `App\Shared\Mail\SpamFolderNotice` (Wächter-Test `SpamFolderNoticeGuardTest`).
- Tests laufen gegen echtes PostgreSQL 17, nie gegen eine gemockte Datenbank.
- Die Statistik darf das Hören nie bremsen oder blockieren.

## Ablauf
- Versionen vergibt die CI beim Merge (README, Abschnitt „Version und Tag“). Pull Requests ändern `VERSION` und Tags nie;
  die Stufe steht als Label `major`, `minor` oder `patch` am Pull Request.
- Jeder Pull Request bekommt Auto-fix. Grüne CI: mergen und ausrollen nach `deploy/origin/README.md`.
- Nebenfunde werden Issues in diesem Repository.
- Arbeiten am Server stehen im Serverprotokoll des Betreibers, nie im Repository.
- Geheimnisse gehören in den Tresor, nie in Commits, Chat oder Protokolle.

## Oberfläche
- Design „bright color Werkbank“ (Skill `bright-color-design`, Ausprägung Werkbank, hell und dunkel), Vorlage ist die Farbwelt
  `werkbank` des Invoicers. Zustände als Icons, Tabellen auf dem Handy zweizeilig.
