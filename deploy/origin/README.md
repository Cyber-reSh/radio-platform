# Origin-Server: Einrichten, Ausrollen, Rückweg

Der Origin trägt die ganze Plattform in Phase 1: Traefik mit HTTPS, die Oberfläche `control` mit Worker, PostgreSQL,
Icecast, den Encoder mit Liquidsoap und den Verteiler. Alles läuft per Docker Compose und wird nur über `deploy.sh`
gestartet und aktualisiert.

## Kurz erklärt

`deploy.sh deploy 0.4.0` sichert zuerst die Datenbank und prüft die Sicherung. Danach holt das Skript die Abbilder der
Version, migriert die Datenbank, startet die Dienste und wartet, bis alle gesund sind. Läuft die neue Version nicht an,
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
5. `docker login ghcr.io` mit einem Token, das nur Pakete lesen darf. Das Encoder-Abbild enthält FDK-AAC und ist
   deshalb privat.
6. DNS: `<domain>` und `*.<domain>` als A- und AAAA-Eintrag auf diesen Server.

## Ausrollen

```bash
./deploy.sh deploy 0.4.0     # sichern, holen, migrieren, starten, prüfen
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
| Neue Version läuft nicht an | passiert von selbst (`DEPLOY_AUTO_ROLLBACK=1`) | vorige Version startet, Datenbank bleibt migriert |
| Neue Version läuft, macht aber Ärger | `./deploy.sh rollback` | vorige Version startet, Datenbank bleibt, wie sie ist |
| Alte Version verträgt das neue Schema nicht | `./deploy.sh restore <sicherung> --yes` | jetziger Stand wird gesichert, dann die Sicherung zurückgespielt |

Sicherungen liegen unter `DEPLOY_STATE_DIR/backup` als `radio-<zeit>-<version>.dump` (Format `pg_dump -Fc`). Vor jedem
Update entsteht eine; `BACKUP_KEEP` legt fest, wie viele bleiben (0 behält alle). Daten, die zwischen Sicherung und
`restore` entstanden sind, stehen nur noch in der Sicherung, die `restore` vorher anlegt.

## Altadressen und eigene Domains

- Alte Ports wie `:8040` trägt `LEGACY_LISTENER_PORTS` ein; `deploy.sh` erzeugt daraus `compose.ports.yaml`. Ein Port
  im Bereich der Sendeprogramme oder 80, 443, 8080 wird mit Meldung abgelehnt.
- Eigene Domains der Sender (etwa `listen.sender.de`) legt der Sender in der Oberfläche an. Traefik bekommt sie erst,
  wenn die DNS-Prüfung bestanden ist, und holt dann ein Zertifikat per HTTP-01.
