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
