# Alarme aufs Handy

## Kurz erklärt

Fällt die Zuspielung eines Senders aus oder kommt nur noch Stille an, schreibt die Plattform den Kontakten eine Mail.
Zusätzlich schickt sie jeden Alarm und jede Entwarnung über Kanäle, die du je Sender anlegst: an die App ntfy, an
Telegram oder an ein eigenes System (Webhook). So klingelt nachts das Handy des Bereitschaftsdienstes.

Du findest die Kanäle auf der Seite des Senders im Reiter „Allgemein“ unter „Alarme aufs Handy“. Anlegen und ändern
dürfen sie Sender-Admins und Betreiber.

## ntfy einrichten

ntfy ist eine freie App für Android und iPhone. Sie zeigt alles an, was in einem Thema ankommt, und braucht kein Konto.

1. Installiere die App ntfy auf dem Handy.
2. Wähle bei „Kanal hinzufügen“ den Dienst ntfy und übernimm das vorgeschlagene Thema.
3. Abonniere in der App genau dieses Thema.
4. Tippe in der Liste der Kanäle auf die Glocke. Der Testalarm erscheint auf dem Handy.

Wer das Thema kennt, kann mitlesen. Deshalb endet der Vorschlag auf zwölf zufällige Zeichen. Betreibst du einen
eigenen ntfy-Server, trägst du ihn als Server ein, bei Bedarf mit Zugriffstoken. Den Vorschlag für neue Kanäle ändert
der Betreiber in den Einstellungen, Gruppe „Alarme“.

Ausfall und Stille kommen mit hoher Dringlichkeit an. Damit das Handy auch im Ruhemodus klingelt, erlaubst du der App
in den Einstellungen des Handys, „Nicht stören“ zu übergehen.

## Telegram einrichten

1. Schreib in Telegram an @BotFather, lege mit `/newbot` einen Bot an und kopiere sein Token.
2. Öffne den neuen Bot und tippe auf „Start“. Für eine Gruppe fügst du ihn der Gruppe hinzu und schreibst dort etwas.
3. Öffne `https://api.telegram.org/bot<Token>/getUpdates` im Browser. Die Zahl bei „chat“ unter „id“ ist die Chat-ID;
   bei Gruppen beginnt sie mit einem Minus.
4. Trag Token und Chat-ID ein und schick mit der Glocke einen Testalarm.

## Webhook

Die Plattform schickt jeden Alarm als JSON per POST an deine Adresse und erwartet eine Antwort mit einem Status von 200
bis 299. Weiterleitungen folgt sie nicht.

```json
{
  "event": "source_down",
  "station": { "slug": "beispiel", "name": "Beispielradio" },
  "title": "Beispielradio: Die Zuspielung ist getrennt",
  "message": "…",
  "occurred_at": "2026-12-24T23:10:00+01:00",
  "url": "https://panel.example.org/stations/beispiel/live"
}
```

| `event` | Bedeutung |
|---|---|
| `source_down`, `source_back` | Zuspielung ausgefallen, wieder da |
| `source_silent`, `sound_back` | es kommt nur Stille an, wieder Ton |
| `source_rejected` | Anmeldungen des Sendeprogramms werden abgelehnt |
| `host_missing` | Hörer-Adresse zeigt nicht mehr auf die Plattform |
| `encoder_fallback`, `encoder_current` | der Encoder sendet mit der letzten funktionierenden Konfiguration, wieder mit der aktuellen |
| `test` | Testalarm aus der Oberfläche |

Mit einem Geheimnis unterschreibt die Plattform jede Meldung. Die Kopfzeile `X-Radio-Signature` enthält `sha256=` und
den HMAC-SHA256 des unveränderten Inhalts. So prüft PHP sie:

```php
$expected = 'sha256='.hash_hmac('sha256', file_get_contents('php://input'), $secret);
$valid = hash_equals($expected, $_SERVER['HTTP_X_RADIO_SIGNATURE'] ?? '');
```

## Wenn ein Kanal ausfällt

- Die übrigen Kanäle und die E-Mail kommen trotzdem an.
- Die Plattform versucht es mehrmals erneut. Ist der Ausfall inzwischen vorbei, entfallen die weiteren Versuche.
- In der Liste steht am Kanal ein rotes Zeichen mit dem Grund, bis wieder ein Alarm oder Testalarm ankommt.

Zahl und Abstand der Versuche, Wartezeit, Dringlichkeit und die Höchstzahl der Kanäle stellt der Betreiber in den
Einstellungen ein, Gruppe „Alarme“.

## Sicherheit

Token, Geheimnisse und Adressen liegen verschlüsselt in der Datenbank, und die Oberfläche zeigt sie nach dem Speichern
nicht wieder an. Die Plattform verbindet nur zu öffentlich erreichbaren Servern. Ein Ziel im eigenen Netz gibt der
Betreiber wie bei Weitergaben frei. Neue Kanäle brauchen `https`, solange der Betreiber es verlangt.
