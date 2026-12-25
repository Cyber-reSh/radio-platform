# Lasttest der Edge-Server

Zwei Läufe prüfen, dass Hörer sich bei Last auf Edge-Server verteilen, dass `eas` Server dazunimmt und wieder entfernt
und dass dabei kein Hörer verloren geht und die Statistik jeden Hörer als eine Sitzung führt.

| Lauf | Wo | Server | Kosten |
|---|---|---|---|
| `scale.sh` | ein Rechner mit Docker | Container, bestellt bei einer Attrappe der Hetzner-API | keine |
| Hetzner Cloud | Origin mit `EDGE_DOMAIN` | echte Server über die Hetzner-API | Server nach Laufzeit, siehe unten |

## Lokaler Lauf: `scale.sh`

```sh
sudo bash deploy/edge/tests/scale.sh
```

Der Lauf baut die Abbilder, startet den Origin aus `deploy/test/compose.yaml` zusammen mit Consul und `eas` aus
`deploy/origin/compose.edges.yaml` und stellt `eas` eine Attrappe der Hetzner-API hin (`fake_cloud.py`). Für jeden
Server, den `eas` dort bestellt, startet das Skript einen Edge-Server als Compose-Projekt: Startdaten aus `user_data`,
Paket von control, `setup.sh start`, genau wie cloud-init es auf einem echten Server tut. Die Hörer spielt der
Lastgenerator `services/loadgen` in vier Wellen.

Geprüft wird in dieser Reihenfolge:

1. `eas` bestellt den ersten Server, Consul meldet ihn gesund, der Verteiler schickt Hörer dorthin.
2. Mit jeder Welle steigt die Auslastung über die Schwelle; `eas` nimmt den zweiten und dritten Server dazu, und alle
   drei tragen Hörer. Die Live-Ansicht zählt alle Hörer.
3. Die Gruppe braucht weniger Server. `eas` trennt die Hörer zweier Server, wartet `EAS_RETIRE_FLUSH_SECONDS` und
   löscht sie. Die Hörer verbinden sich neu und landen auf dem verbleibenden Server.
4. Der Lastgenerator meldet keinen verlorenen Hörer, mindestens einen Umzug und eine längste Pause unter
   15 Sekunden. Die Statistik führt je Hörer genau eine Sitzung, kennt die Verbindungen aller drei Server, und die
   Sitzungen der ersten Welle decken den ganzen Lauf.
5. `eas` startet neu, findet seinen Server wieder und bestellt keinen weiteren.

Einstellungen des Laufs:

| Variable | Vorgabe | Wirkung |
|---|---|---|
| `SCALE_WAVES` | `6,6,12,6` | Hörer je Welle, vier Zahlen von 1 bis 500 |
| `SCALE_BURST_BYTES` | `8192` | Startpuffer, den Icecast einem neuen Hörer schickt (0 bis 1048576) |
| `SCALE_CAPACITY_MBIT` | `2` | Bandbreite je Server (1 bis 1000), aus der `eas` die Auslastung rechnet |
| `SCALE_WAIT_SECONDS` | `240` | so lange wartet der Lauf auf jeden Schritt (60 bis 1800) |
| `SCALE_CLOUD_SERVER_LIMIT` | `10` | mehr Server lehnt die Attrappe mit `resource_limit_exceeded` ab |
| `BUILD=0` | | nutzt vorhandene Abbilder (`CONTROL_IMAGE`, `ICECAST_IMAGE`, `BALANCER_IMAGE`, `NSS_IMAGE`, `EAS_IMAGE`, `LOADGEN_IMAGE`, `TOOLS_IMAGE`) |
| `KEEP=1` | | lässt Container und Arbeitsordner zum Nachsehen stehen |

Die Wellen passen zur Bandbreite: Ein Hörer des Teststreams braucht 128 kbit/s. Mit 2 Mbit/s je Server und der
Schwelle 70 % ist ein Server ab 11 Hörern ausgelastet: Nach Welle 2 trägt der erste Server 12 Hörer, nach Welle 3
tragen zwei Server zusammen 24. Wer `SCALE_CAPACITY_MBIT` ändert, passt `SCALE_WAVES` an.

Der Startpuffer ist im Test klein. Mit der Vorgabe des Betriebs (131072 Bytes, rund 1 Mbit je neuem Hörer) füllen
schon zwei neue Hörer je Sekunde die Bandbreite des Tests: `eas` bestellt dann für diese Spitze einen Server, und der
Verteiler schickt Hörer so lange zum Origin (Issue 262).

Der Lauf gehört nicht zur CI: Er startet bis zu 30 Container und braucht einen Rechner, auf dem Docker Netze und
Container frei anlegen darf.

## Lokaler Lauf mit Bild: `video.sh`

```sh
sudo bash deploy/edge/tests/video.sh
```

Der Lauf startet denselben Origin wie `scale.sh`, dazu die Annahme von Video aus `deploy/origin/compose.video.yaml`.
`eas` bestellt bei der Attrappe zwei Server, das Skript startet beide als Edge-Server. Eine Quelle sendet ein
Testbild mit Ton per RTMP, die Annahme kodiert die Qualitäten des Senders, und der Lastgenerator spielt die
Zuschauer: Jeder holt die Hauptliste beim Verteiler, liest die Liste seiner Qualität alle zwei Sekunden neu und lädt
jedes neue Segment einmal vom Edge-Server, wie ein Player.

Geprüft wird in dieser Reihenfolge:

1. Zwei Edge-Server sind aktiv, der Sender hat Video eingeschaltet, control kennt die laufende Übertragung.
2. Der Verteiler nennt jede Qualität. Die signierten Segmentlinks zeigen auf beide Edge-Server, ein veränderter Link
   wird dort abgelehnt. Ein Player (ffmpeg) bekommt Bild in jeder Qualität und Ton. Die Seite für Zuschauer und ihr
   Skript werden ausgeliefert.
3. Alle Zuschauer sehen zugleich zu. Der Lastgenerator meldet keinen Abbruch, keinen gescheiterten Abruf und
   Segmente von beiden Edge-Servern.
4. Die Statistik führt je Zuschauer genau eine Sitzung in der Tabelle der Zuschauer und keine bei den Hörern. Die
   Sitzungen decken die Zeit, in der alle zusahen, nennen die gesehenen Qualitäten, und die Zahlen der Oberfläche
   stimmen mit der Tabelle überein. Damit ein kurzer Lauf zählt, stellt das Skript die Mindestdauer einer Sitzung
   (`stats.min_session_duration`) auf 10 Sekunden.
5. Die Quelle hört auf. Der Verteiler antwortet mit 404 und sagt, dass der Sender gerade kein Bild überträgt.

Einstellungen des Laufs:

| Variable | Vorgabe | Wirkung |
|---|---|---|
| `VIDEO_E2E_VIEWERS` | `200` | Zuschauer (1 bis 2000) |
| `VIDEO_E2E_HOLD_SECONDS` | `60` | so lange sehen alle zugleich zu (20 bis 3600) |
| `VIDEO_E2E_RAMP_PER_SECOND` | `10` | neue Zuschauer je Sekunde (1 bis 1000) |
| `VIDEO_E2E_LADDER` | `360:500,240:250` | Qualitäten des Senders als Bildhöhe:kbit/s |
| `VIDEO_E2E_SOURCE_SIZE`, `VIDEO_E2E_SOURCE_FPS`, `VIDEO_E2E_SOURCE_KBPS` | `640x360`, `15`, `800` | Testbild der Quelle |
| `VIDEO_E2E_CPU_SHARES` | `4096` | Gewicht von Quelle und Kodierung bei knapper Rechenzeit (2 bis 262144) |
| `VIDEO_E2E_WAIT_SECONDS` | `240` | so lange wartet der Lauf auf jeden Schritt (60 bis 1800) |
| `BUILD=0` | | nutzt vorhandene Abbilder wie bei `scale.sh`, dazu `VIDEO_INGEST_IMAGE` |
| `KEEP=1` | | lässt Container und Arbeitsordner zum Nachsehen stehen |

Bild und Leiter sind klein gewählt: Kodierung, zwei Edge-Server und alle Zuschauer teilen sich in diesem Lauf einen
Rechner. Mit den Vorgaben fließen bei 200 Zuschauern rund 100 Mbit/s durch die Edge-Server. Die Rechenlast der
Kodierung in den Größen des Betriebs steht in `deploy/origin/README.md`, Abschnitt „Rechenlast“.

Im Betrieb weicht die Kodierung bei knapper Rechenzeit den übrigen Diensten des Origin (`VIDEO_CPU_SHARES=256`).
In diesem Lauf bekommt sie Vorrang (`VIDEO_E2E_CPU_SHARES`): Mit dem kleinen Gewicht fiel sie auf einem Rechner mit
zwei Kernen hinter die Echtzeit zurück, sobald 200 Zuschauer kamen. Die Annahme meldet dann
„reader is too slow“, trennt die Kodierung, und bis zum Neustart kommen rund 30 Sekunden keine neuen Segmente.

### Lastgenerator über HLS

Zeigt `LOADGEN_URL` auf eine Liste (Endung `.m3u8`), spielt der Lastgenerator Zuschauer oder Hörer über HLS. Ein
Zuschauer zählt als verbunden, solange Liste und Segmente kommen. Bleibt die Liste `LOADGEN_STALL_TIMEOUT_MS` ohne
neues Segment oder scheitert ein Abruf, zählt das als Unterbrechung, und der Zuschauer holt die Hauptliste neu (eine
neue Sitzung). `hosts` nennt die Server, die Segmente geliefert haben; wechselt der Server innerhalb einer Sitzung,
zählt das als Umzug.

| Variable | Vorgabe | Wirkung |
|---|---|---|
| `LOADGEN_HLS_POLL_MS` | `2000` | Abstand, in dem ein Zuschauer seine Liste neu liest (50 bis 60000) |
| `LOADGEN_HLS_START_SEGMENTS` | `3` | so viele Segmente vom Ende der Liste lädt ein neuer Zuschauer zuerst (1 bis 20) |

## Lauf in der Hetzner Cloud

Dieser Lauf prüft, was Container nicht zeigen: cloud-init auf einem frischen Debian, die Firewall des Servers
(`setup.sh firewall`), TLS mit dem Zertifikat der Edge-Domain, DNS über Cloudflare und die Wege über das Internet.

### Kosten

Hetzner rechnet Server stundenweise ab, jede angefangene Stunde zählt. Der Lauf braucht drei Server des Typs, den die
Knotengruppe nennt, und endet damit, dass `eas` zwei davon löscht; den dritten löschst du am Ende über die Gruppe
(Schritt 7).

| Posten | Menge | Preis |
|---|---|---|
| Server, z. B. CPX22 (2 vCPU, 4 GB) | 3 Server, je bis zu 2 angefangene Stunden | Stundenpreis laut Preisliste von Hetzner mal 6 |
| Datenverkehr | rund 10 GB, im Freivolumen jedes Servers enthalten | 0 € |
| DNS bei Cloudflare, Zertifikat von Let's Encrypt | je ein Eintrag je Server, ein Wildcard-Zertifikat | 0 € |

Vergleichsseiten nannten im November 2026 für den CPX22 rund 0,03 € netto je Stunde; damit kostet der Lauf weniger
als 1 €. Den gültigen Preis zeigt die Preisliste von Hetzner; prüfe ihn vor dem Lauf. Für den Test reicht der
kleinste Typ, den der Standort anbietet.

Jeder Lauf gegen die echte Hetzner Cloud braucht vorher die Zustimmung des Betreibers.

### Voraussetzungen

- Ein Projekt in der Hetzner Cloud mit einem API-Token (Lesen und Schreiben) als `HCLOUD_TOKEN`. Ein eigenes Projekt
  für den Test hält die Server von anderen getrennt; das Limit des Projekts muss drei Server zulassen.
- Eine Zone bei Cloudflare für `EDGE_DOMAIN` mit `CLOUDFLARE_API_TOKEN` (DNS bearbeiten) und `CLOUDFLARE_ZONE_ID`.
- Der Origin läuft mit `EDGE_DOMAIN`, `INTERNAL_TOKEN_EAS` und `EAS_NSS_TOKEN` in `.env`; die Seite „Edge-Server“
  zeigt ein gültiges Zertifikat. Einrichten: `deploy/edge/README.md`.
- Die Tokens liegen im Tresor und stehen nur in der `.env` des Origin.

### Ablauf

1. Unter „Edge-Server“ eine Gruppe `lasttest` anlegen: Servertyp und Standort wie gewünscht, Bandbreite 20 Mbit/s je
   Server, Schwellen 70 % und 30 %, mindestens 1 aktiv, höchstens 3 Server, Reserve 0.
2. Warten, bis die Seite den ersten Server als aktiv zeigt. Auf dem Server prüfen: `cloud-init status --long` meldet
   `done`, `sh /opt/edge/setup.sh status` zeigt fünf laufende Dienste, `nft list table inet edge_filter` zeigt die Regeln.
3. Den Lastgenerator von einem Rechner außerhalb des Origin starten, je Welle ein Aufruf mit eigenem Namen:

   ```sh
   docker build -f loadgen/Dockerfile -t radio-platform-loadgen .
   docker run --rm -e LOADGEN_URL=https://<PLATFORM_HOST>/<sender>/mp3 -e LOADGEN_STAGES=60:3600 \
     -e LOADGEN_RAMP_PER_SECOND=1 -e LOADGEN_USER_AGENT=radio-loadgen-w1 radio-platform-loadgen
   ```

   Ein neuer Hörer je Sekunde hält den Startpuffer von Icecast (rund 1 Mbit je neuem Hörer) klein gegenüber der
   Bandbreite der Gruppe. Die nächste Welle (60, dann 120, dann 60 Hörer) startet, sobald die Seite einen weiteren
   aktiven Server zeigt. Bei 128 kbit/s je Hörer empfängt der Rechner am Ende rund 40 Mbit/s.
4. Mit drei aktiven Servern prüfen: Jeder trägt Hörer, die Live-Ansicht des Senders zählt alle 300.
5. Die Bandbreite der Gruppe auf 200 Mbit/s stellen und „Hörer, ab denen ein auslaufender Server geht“ in den
   Einstellungen auf 100000. `eas` trennt die Hörer zweier Server und löscht sie; im Projekt bei Hetzner bleibt ein
   Server.
6. Die Lastgeneratoren mit Strg+C beenden. Jede Zusammenfassung nennt `lost: 0`; in Summe steht mindestens ein
   Umzug (`moves`). Die Statistik des Senders zeigt für den Zeitraum 300 Sitzungen.
7. Aufräumen: die Gruppe `lasttest` löschen. Der letzte Server läuft aus und wird entfernt, sobald weniger Hörer
   verbunden sind als die Schwelle aus Schritt 5; danach die Einstellung zurückstellen. Prüfen, dass im Projekt bei
   Hetzner kein Server der Gruppe mehr steht und die DNS-Einträge der Server auf den Origin zeigen.

Das Ergebnis des Laufs steht im Serverprotokoll des Betreibers.
