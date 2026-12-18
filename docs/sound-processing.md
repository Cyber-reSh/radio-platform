# Klang: Bearbeitung je Sender

## Kurz erklärt

Jeder Sender kann sein Programm auf der Plattform bearbeiten lassen: angleichen, verdichten, Bässe und Höhen
formen, Spitzen begrenzen. Das stellst du im Reiter „Klang“ des Senders ein. Du änderst dort einen Entwurf, hörst
ihn im Vorhör-Stream ab und übernimmst ihn erst dann auf Sendung. Ob die Bearbeitung überhaupt läuft, schaltest du
getrennt davon um: sofort oder geplant, etwa nachts zur ruhigsten Zeit oder sobald niemand zuhört.

## Die Stufen

Die Bearbeitung läuft in dieser Reihenfolge. Jede Stufe außer dem Eingang lässt sich einzeln abschalten.

| Stufe | Was sie tut |
|---|---|
| Eingang | hebt oder senkt das Signal der Zuspielung, bevor die Bearbeitung beginnt |
| Trittschallfilter | entfernt tiefes Rumpeln, das niemand hört, das aber Lautheit und Begrenzer belastet |
| Regelverstärker | gleicht leise und laute Beiträge langsam auf eine gemeinsame Lautheit an (Ziel in LUFS, also Lautheit, wie das Ohr sie empfindet) |
| Equalizer | hebt oder senkt Bass, Präsenz und Höhen |
| Mehrband-Kompressor | verdichtet vier Frequenzbereiche getrennt; das macht den Klang dichter und gleichmäßiger |
| Stereobreite | macht das Stereobild breiter oder schmaler |
| Begrenzer | hält Spitzen unter der Obergrenze; ein Clipper fängt den Rest ab |

Vier Voreinstellungen geben einen Startpunkt: „Nur Begrenzer“ für fertig bearbeitete Zuspielungen, „Sanft“ für Wort und
Klassik, „Radio“ für die meisten Musikprogramme und „Kräftig“ für Pop und Dance. Jeder Regler danach macht daraus eine
eigene Einstellung.

## Entwurf, Vorhören, Übernehmen

1. Regler im Reiter „Klang“ bewegen. Die Werte gehen sofort in den Entwurf; auf Sendung ändert sich nichts.
2. „Vorhören starten“ spielt den Entwurf im Browser. „Original“ und „Bearbeitet“ schalten zum Vergleich um. Der
   Vorhör-Stream endet von selbst, wenn niemand mehr zuhört (Einstellung `sound.preview_idle_seconds`).
3. „Auf Sendung übernehmen“ blendet die neuen Werte weich über (`sound.apply_ramp_ms`). Niemand verliert die Verbindung.

Die Pegel zeigen Eingang, Sendung und Vorhören nebeneinander, dazu wie stark Regelverstärker und Begrenzer gerade
arbeiten. Gemessen wird nur, solange jemand den Reiter offen hat.

Werte und Entwurf ändern das Skript des Encoders nicht. Sie gehen über einen Steuer-Socket (eine Datei, über die
Liquidsoap Befehle annimmt) direkt in den laufenden Prozess. Liquidsoap prüft jeden Wert ein zweites Mal gegen seine
Grenzen und lehnt alles ab, was nicht passt.

## Ein- und Ausschalten

„Einschalten …“ und „Ausschalten …“ öffnen einen Dialog mit vier Wegen:

| Weg | Was passiert |
|---|---|
| Sofort | Die Bearbeitung geht gleich an oder aus. |
| Zu einer Uhrzeit | Die Umstellung passiert zum gewählten Zeitpunkt. |
| Zur ruhigsten Zeit | Die Plattform sucht im Zeitfenster die Zeit mit den wenigsten Hörern laut Verlauf und stellt dann um. Auf Wunsch schon früher, sobald niemand zuhört. |
| Sobald niemand zuhört | Die Umstellung wartet, bis eine Weile niemand zuhört (`planning.idle_seconds`). Kommt bis zum Ende des Fensters keine solche Zeit, wird trotzdem umgestellt oder die Umstellung verworfen, je nach Wahl. |

„Niemand hört zu“ zählt nur mit frischen Live-Daten. Antwortet Icecast nicht, wartet der Plan, statt das als null
Hörer zu deuten.

Die ruhigste Zeit kommt aus Hörerproben, die die Plattform alle `planning.sample_interval_minutes` Minuten nimmt und
`planning.history_days` Tage aufbewahrt. Gibt es genug gleiche Wochentage (`planning.min_history_days`), zählt der
Wochentag, sonst das Mittel über alle Tage. Ohne Verlauf ist dieser Weg gesperrt.

Gibt ein Stream die Zuspielung unverändert weiter (gleiches Format, gleiche Bitrate) oder sendet der Sender an fremde Server, startet
das Umschalten den Encoder neu, damit die Durchleitung auf die bearbeitete Fassung wechselt. Der Dialog nennt das und
die Zahl der Hörer vorher.

Jede Übernahme, jedes Umschalten und jeder Plan steht im Protokoll.

## Einstellungen

Alle Werte stehen in der Oberfläche unter „Einstellungen“, Gruppen „Klang“ und „Geplante Umstellungen“, jeweils mit Grenzen und Hinweis.
Für das Ausrollen gibt es zwei Werte in `deploy/origin/.env.example`:

| Wert | Vorgabe | Wirkung |
|---|---|---|
| `ENCODER_PREVIEW_PORT_OFFSET` | `10000` | Abstand der Vorhör-Ports zu den Ports der Sendeprogramme. Die Vorhör-Ports bleiben im internen Netz. |
| `AGENT_SOCKET_TIMEOUT` | `2s` | So lange wartet der encoder-agent auf eine Antwort von Liquidsoap. |

## Wenn etwas nicht geht

| Meldung | Ursache | Was tun |
|---|---|---|
| „Der Encoder antwortet gerade nicht.“ | encoder-agent oder Liquidsoap nicht erreichbar | Dienst `encoder` prüfen; die Ursache steht im Log von control. |
| „Gespeichert … gelten mit dem nächsten Abgleich“ | Werte sind gespeichert, der Encoder hat sie noch nicht | Nichts tun; der Abgleich holt sie nach, sobald der Encoder wieder antwortet. |
| „Für diesen Sender gibt es noch keinen Hörerverlauf.“ | noch keine Hörerproben | Uhrzeit oder „sobald niemand zuhört“ wählen. |
