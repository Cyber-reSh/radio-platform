# Origin-Server: Einrichten, Ausrollen, Rückweg

Der Origin trägt die ganze Plattform in Phase 1: Traefik mit HTTPS, die Oberfläche `control` mit Worker, PostgreSQL,
Icecast, den Encoder mit Liquidsoap und den Verteiler. Alles läuft per Docker Compose und wird nur über `deploy.sh`
gestartet und aktualisiert.

## Kurz erklärt

`deploy.sh deploy 0.4.0` baut zuerst den Encoder aus dem Quelltext der Version; die laufende Version sendet dabei
weiter. Dann sichert das Skript die Datenbank und prüft die Sicherung. Danach holt es die übrigen Abbilder, migriert
die Datenbank, startet die Dienste und wartet, bis alle gesund sind. Läuft die neue Version nicht an,
startet es die vorige wieder. Die Sicherung bleibt liegen und lässt sich mit `deploy.sh restore` zurückholen.

## Server vorbereiten

1. Docker Engine mit Compose installieren. In `/etc/docker/daemon.json` `"userland-proxy": false` setzen: Der Encoder
   gibt viele Ports frei, und der Proxy-Prozess je Port kostet sonst Speicher.
2. Firewall öffnen: 22 (SSH), 80 und 443 (Traefik), den Bereich aus `ENCODER_PORT_RANGE` (Sendeprogramme) und die Ports
   aus `LEGACY_LISTENER_PORTS` (alte Hörer-Adressen).
3. Dieses Verzeichnis nach `/srv/radio-platform/deploy` kopieren, `.env` aus `.env.example` anlegen und ausfüllen
   (`chmod 600 .env`). Alle Geheimnisse kommen aus dem Tresor.
4. `traefik.env` mit den Zugangsdaten des DNS-Anbieters anlegen (`chmod 600`), bei Cloudflare:
   `CF_DNS_API_TOKEN=…` mit dem Recht „Zone DNS bearbeiten“ nur für die Zone der Plattform.
5. `git` installieren. Das Encoder-Abbild enthält FDK-AAC und wird nicht verteilt: Docker holt beim Ausrollen das Tag
   `v<version>` aus `ENCODER_SOURCE` und baut den Encoder auf dem Server. Der erste Bau übersetzt Liquidsoap
   vollständig, spätere Versionen nutzen den Zwischenspeicher von Docker. Die übrigen Abbilder sind öffentlich, ein
   `docker login` braucht der Server nicht.
6. DNS: `<domain>` und `*.<domain>` als A- und AAAA-Eintrag auf diesen Server.

## Ausrollen

```bash
./deploy.sh deploy 0.4.0     # encoder bauen, sichern, holen, migrieren, starten, prüfen
./deploy.sh status           # Version, Dienste, letzte Sicherungen
```

Beim ersten Start gibt es noch kein Admin-Konto. Jede Adresse der Oberfläche führt dann auf die Ersteinrichtung unter
`https://app.<domain>/setup`. Sie verlangt den Einrichtungscode, den nur der Server zeigt:

```bash
./deploy.sh setup-code
```

Mit dem Code legst du das erste Admin-Konto an. Danach ist die Einrichtung geschlossen und antwortet mit 404.

## Rückweg

| Lage | Befehl | Wirkung |
|---|---|---|
| Encoder lässt sich nicht bauen | passiert von selbst | Abbruch vor der Sicherung, die laufende Version bleibt unverändert |
| Neue Version läuft nicht an | passiert von selbst (`DEPLOY_AUTO_ROLLBACK=1`) | vorige Version startet, Datenbank bleibt migriert |
| Neue Version läuft, macht aber Ärger | `./deploy.sh rollback` | vorige Version startet, Datenbank bleibt, wie sie ist |
| Alte Version verträgt das neue Schema nicht | `./deploy.sh restore <sicherung> --yes` | jetziger Stand wird gesichert, dann die Sicherung zurückgespielt |

Der Encoder jeder ausgerollten Version bleibt als `ENCODER_IMAGE:<version>` auf dem Server liegen, der Rückweg braucht
keinen neuen Bau. Fehlt das Abbild doch, baut Docker es beim Start aus dem Tag der Version neu.

Sicherungen liegen unter `DEPLOY_STATE_DIR/backup` als `radio-<zeit>-<version>.dump` (Format `pg_dump -Fc`). Vor jedem
Update entsteht eine; `BACKUP_KEEP` legt fest, wie viele bleiben (0 behält alle). Daten, die zwischen Sicherung und
`restore` entstanden sind, stehen nur noch in der Sicherung, die `restore` vorher anlegt.

## Geteilter Server

Läuft auf dem Server schon ein anderer Proxy auf 80 und 443, gibt Traefik der Plattform diese Ports nicht selbst frei. Es hängt sich stattdessen in das Docker-Netz des anderen Proxys. Dafür gibt es drei Einstellungen in `.env`:

| Einstellung | Wirkung |
|---|---|
| `FRONT_PROXY_NETWORK` | Name des Docker-Netzes, in dem der andere Proxy hängt, etwa `root_netbird` |
| `FRONT_PROXY_TRUSTED_IPS` | Adresse des anderen Proxys als CIDR, etwa `172.30.0.10/32`. Nur von dort übernimmt Traefik `X-Forwarded-For`, damit die Statistik die Adressen der Hörer sieht |
| `SERVICE_MEMORY_LIMITS` | Speichergrenzen je Dienst, etwa `encoder=2g,postgres=512m,control=384m` |

Der andere Proxy beendet TLS und reicht `APP_HOST`, `PLATFORM_HOST` und `ORIGIN_HOST` per HTTP an `http://radio-platform-traefik-1:80` weiter, mit der Kopfzeile `X-Forwarded-Proto: https`. `deploy.sh render` schreibt die passenden Abschnitte nach `compose.ports.yaml`; die Ports der Sendeprogramme (`ENCODER_PORT_RANGE`) und die Altports bleiben direkt am Server offen.

## Bisherige Stream-Adressen und eigene Domains

- Alte Ports wie `:8040` trägt `LEGACY_LISTENER_PORTS` ein; `deploy.sh` erzeugt daraus `compose.ports.yaml`. Traefik
  nimmt die Ports an und reicht sie an denselben Port des Verteilers weiter, damit auch diese Hörer im
  Zugriffsprotokoll stehen. Ein Port im Bereich der Sendeprogramme oder 80, 443, 8080 wird mit Meldung abgelehnt.
- Eigene Domains der Sender (etwa `listen.sender.de`) legt der Sender in der Oberfläche an. Traefik bekommt sie erst,
  wenn die DNS-Prüfung bestanden ist, und holt dann ein Zertifikat per HTTP-01.

## Zugriffsprotokoll für die Statistik

- Traefik schreibt je Hörerverbindung eine JSON-Zeile nach `/logs/access.log` (Volume `traefik-logs`), beim Ende der
  Verbindung. Die Oberfläche steht nicht darin; von den Kopfzeilen bleiben nur User-Agent und Referer.
- `logrotate` dreht die Datei alle `LOG_ROTATE_INTERVAL` Sekunden und entfernt gedrehte Dateien nach
  `LOG_RETENTION_DAYS` Tagen. Nur diese Dateien enthalten IP-Adressen; control speichert keine.
- `vector` liefert jede Zeile an control (`INGEST_TOKEN`). Antwortet control nicht, puffert Vector bis
  `VECTOR_BUFFER_MAX_BYTES` im Volume `vector-data` und liefert nach. Prüfen: `docker compose logs vector`.
- Test: `bash vector/tests/vector.test.sh` (Lieferung mit 503 und 202, Drehen, Aufbewahrung).
- control nimmt die Zeilen unter `/api/ingest/access-log` an, der Worker macht daraus Verbindungen und löscht die
  Rohzeilen samt Adressen. Gezählt wird ohne Bots, Rechenzentren und eigene Prüfadressen; die Muster dafür stehen in
  den Einstellungen unter „Statistik“.
- Region und Netzbetreiber kommen aus DB-IP Lite im Volume `geoip`. `migrate` lädt die Datenbanken, der Worker prüft
  täglich auf neue. Von Hand: `docker compose exec control php bin/console app:geoip:update --force`. Fehlen sie,
  bleiben Region und Netzbetreiber leer, gezählt wird trotzdem.
