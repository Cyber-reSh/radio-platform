# Origin-Server: Einrichten, Ausrollen, Rückweg

Der Origin trägt die ganze Plattform in Phase 1: Traefik mit HTTPS, die Oberfläche `control` mit Worker, PostgreSQL,
Icecast, den Encoder mit Liquidsoap und den Verteiler. Alles läuft per Docker Compose und wird nur über `deploy.sh`
gestartet und aktualisiert.

## Kurz erklärt

`deploy.sh deploy 0.4.0` baut zuerst den Encoder aus dem Quelltext der Version; die laufende Version sendet dabei
weiter. Dann sichert das Skript die Datenbank und prüft die Sicherung. Danach holt es die übrigen Abbilder, migriert
die Datenbank, startet die Dienste und wartet, bis alle gesund sind. Läuft die neue Version nicht an,
startet es die vorige wieder. Die Sicherung bleibt liegen und lässt sich mit `deploy.sh restore` zurückholen.

Diese Sicherungen liegen auf demselben Server und gehen mit ihm verloren. Dagegen hilft die tägliche Sicherung auf
einem anderen Server; sie braucht nur ein Ziel in der `.env` (Abschnitt „Tägliche Sicherung auf einem anderen Server“).

## Server vorbereiten

1. Docker Engine mit Compose installieren. In `/etc/docker/daemon.json` `"userland-proxy": false` setzen: Mit
   `ENCODER_PORTS_PUBLIC=1` gibt der Encoder viele Ports frei, und der Proxy-Prozess je Port kostet sonst Speicher.
2. Firewall öffnen: 22 (SSH), 80 und 443 (Traefik), `INGEST_LEGACY_PORT` (Sendeprogramme ohne TLS, Vorgabe 8000) und die
   Ports aus `LEGACY_LISTENER_PORTS` (alte Hörer-Adressen). Den Bereich aus `ENCODER_PORT_RANGE` nur mit
   `ENCODER_PORTS_PUBLIC=1`.
3. Dieses Verzeichnis nach `/srv/radio-platform/deploy` kopieren, `.env` aus `.env.example` anlegen und ausfüllen
   (`chmod 600 .env`). Alle Geheimnisse kommen aus dem Tresor.
4. `traefik.env` mit den Zugangsdaten des DNS-Anbieters anlegen (`chmod 600`), bei Cloudflare:
   `CF_DNS_API_TOKEN=…` mit dem Recht „Zone DNS bearbeiten“ nur für die Zone der Plattform.
5. `git` installieren. Das Encoder-Abbild enthält FDK-AAC und wird nicht verteilt: Docker holt beim Ausrollen das Tag
   `v<version>` aus `ENCODER_SOURCE` und baut den Encoder auf dem Server. Der erste Bau übersetzt Liquidsoap
   vollständig, spätere Versionen nutzen den Zwischenspeicher von Docker. Die übrigen Abbilder sind öffentlich, ein
   `docker login` braucht der Server nicht.
6. DNS: `<domain>`, `*.<domain>` und die Ebenen der Adressen je Sender als A- und AAAA-Eintrag auf diesen Server:
   `*.in.<domain>`, `*.in-legacy.<domain>` und `*.out.<domain>` (oder die Werte aus `INGEST_DOMAIN`,
   `INGEST_LEGACY_DOMAIN`, `OUT_DOMAIN`). Ein Eintrag `*.<domain>` deckt nur eine Ebene ab, `wismar.out.<domain>`
   braucht deshalb einen eigenen.

## Adressen je Sender

Jeder Sender bekommt eigene Adressen aus seinem Kürzel, etwa für `wismar`:

| Adresse | Wofür |
|---|---|
| `wismar.in.<domain>`, Port 443, TLS | Sendeprogramme mit Icecast-Protokoll (BUTT, Mixxx, RadioBOSS, Liquidsoap, LibreTime) |
| `wismar.in-legacy.<domain>`, Port `INGEST_LEGACY_PORT` | Sendeprogramme ohne TLS; das Passwort geht hier unverschlüsselt über die Leitung |
| `wismar.out.<domain>` | Hörer über HTTPS (mit HSTS) und HTTP (für ältere Internetradios), etwa `/mp3`, `/mp3.m3u` |
| `wismar.out.<domain>/hls/live.m3u8` | HLS mit wechselnder Qualität, sobald der Sender es einschaltet (Abschnitt „HLS“) |
| `stream.<domain>/wismar/mp3` | bisherige Hörer-Adresse, gilt weiter |

Traefik beendet TLS und reicht die Zuspielung als TCP an ein Gateway im Verteiler (`INGEST_GATEWAY_PORT`). Das liest
den Host aus der Anfrage des Sendeprogramms und verbindet mit dem Port des Senders im Encoder. Ein HTTP-Proxy ginge
nicht, weil Sendeprogramme den Ton ohne Längenangabe schicken. Shoutcast-v1-Sendeprogramme schicken keinen Servernamen;
sie brauchen die direkten Ports (`ENCODER_PORTS_PUBLIC=1`).

Mit dem Schalter „Shoutcast-kompatibel“ an einem Stream bekommt `wismar.out.<domain>` dazu die Pfade von Shoutcast:
`/` und `/;` (Stream 1), `/stream/<sid>/`, `/listen.pls?sid=<sid>`, `/stats?sid=<sid>` (XML, mit `&json=1` als
JSON), `/7.html`, `/currentsong` und `/played`. Die Stream-Nummer `sid` zählt die Shoutcast-Streams des Senders, MP3
zuerst. Ein eigener Shoutcast-Server läuft dafür nicht.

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

### Anmelden ohne Passwort

```bash
./deploy.sh login-link <e-mail>        # einmaliger Link, der dieses Konto direkt anmeldet
./deploy.sh login-link <e-mail> 1440   # derselbe Link, gültig für 1440 Minuten
./deploy.sh login-link <e-mail> --unlock   # hebt dabei eine Sperre des Kontos auf
```

Der Link gilt ein Mal und ohne Angabe so lange, wie `auth.login_link_ttl_minutes` in den Einstellungen sagt (Vorgabe
60 Minuten). Wer ihn hat, ist in diesem Konto angemeldet; gib ihn deshalb nur der Person selbst. Gespeichert ist nur seine
Prüfsumme, und das Protokoll der Oberfläche hält fest, dass er erzeugt und benutzt wurde. Hat das Konto noch keinen Passkey,
führt der Link zu „Mein Konto“. Dort legt „Passkey einrichten“ einen Passkey auf dem Gerät an; danach genügt auf der
Anmeldeseite „Mit Passkey anmelden“ samt Fingerabdruck, Gesicht oder PIN. Das Passwort gilt weiter.

Passkeys hängen am Namen der Oberfläche (`APP_HOST`, abweichend `PASSKEY_ORIGIN`). Zieht sie auf einen anderen Namen um,
richten alle Konten neue Passkeys ein. Wie viele ein Konto haben darf und wie lange das Gerät Zeit für die Bestätigung hat,
steht in den Einstellungen unter „Anmeldung und Konten“.

### Zweiter Faktor, gesperrte Konten und der Weg zurück

Den zweiten Faktor richtet jede Person unter „Mein Konto“ ein. Die Einstellung „Zweiter Faktor für Betreiber Pflicht“
verlangt ihn von allen Betreibern: Wer noch keinen hat, kommt nach dem Anmelden nur zu „Mein Konto“ und richtet ihn dort ein.
Eine Anmeldung mit Passkey gilt bereits als zweiter Faktor.

| Lage | Weg |
|---|---|
| Telefon weg, Wiederherstellungscodes da | auf der Anmeldeseite „Telefon nicht zur Hand?“ und einen der Codes eingeben |
| Telefon und Codes weg | ein Betreiber setzt den zweiten Faktor unter „Konten“ zurück; danach genügt das Passwort |
| Einziger Betreiber, Telefon und Codes weg | `./deploy.sh login-link <e-mail>`: Der Link meldet ohne Code an, ausschalten geht dann unter „Mein Konto“ |
| Konto gesperrt, kein anderer Betreiber da | `./deploy.sh login-link <e-mail> --unlock`: hebt die Sperre auf und erzeugt den Link |

Die Schlüssel der Authenticator-Apps liegen mit `APP_ENCRYPTION_KEY` verschlüsselt in der Datenbank, die
Wiederherstellungscodes nur als Prüfsumme. Ändert sich `APP_ENCRYPTION_KEY`, gelten beim Anmelden nur noch die
Wiederherstellungscodes; ein Betreiber setzt den zweiten Faktor dann je Konto zurück, und die Person richtet ihn neu ein.

### Icecast läuft über ein Ausrollen weiter

Die Hörer hängen an Icecast. Solange sich an Icecast nichts ändert, läuft sein Container deshalb über ein Ausrollen
weiter und die Hörer bleiben verbunden. Die Encoder starten mit der neuen Version neu; diese Sekunden füllt die
Überbrückung (Abschnitt „Überbrückung bei einem Neustart des Encoders“).

So greifen die Teile ineinander:

1. Beim Bau einer Version bildet der Bauplan (`bin/image-plan`, aufgerufen von `.github/workflows/images.yml`) eine
   Kennung aus allem, woraus das Icecast-Abbild entsteht (`bin/content-id` über `icecast/`, `services/` und
   `.dockerignore`). Gibt es für diese Kennung schon ein Abbild, bekommt es die Tags der neuen Version. Sein Digest
   bleibt gleich.
2. `deploy.sh` holt das Abbild über das Tag der Version und nennt es Compose mit seinem Digest. Ist der Digest
   derselbe wie beim laufenden Container und sind dessen Einstellungen gleich, lässt Compose ihn stehen.
   Folgen zwei Versionen so dicht aufeinander, dass der Bau der ersten noch läuft, baut jede ihr eigenes Abbild. Beide
   tragen dieselbe Kennung im Label `radio-platform.content-id`; `deploy.sh` erkennt daran den gleichen Inhalt und
   bleibt beim laufenden Abbild.
3. Vor dem Start sagt `deploy.sh`, was passiert: „Das Abbild von Icecast ist in Version … unverändert: Icecast läuft
   weiter …“ oder „… hat sich mit Version … geändert: Icecast startet neu …“.

Icecast startet beim Ausrollen neu, wenn sich sein Abbild geändert hat (Icecast selbst, der Speiser der Überbrückung,
das Basisabbild) oder eine seiner Einstellungen in `.env` oder `compose.yaml`. Beim ersten Ausrollen einer Version mit
diesem Verfahren startet er einmal neu, weil der laufende Container noch mit dem Tag angelegt wurde. Ein Abbild, das
unverändert weiterläuft, trägt im Label `org.opencontainers.image.version` die Version, mit der es gebaut wurde.

Rückweg: `DEPLOY_KEEP_ICECAST=0` in `.env` startet Icecast wieder bei jedem Ausrollen mit dem Tag der Version neu.

Die Hörer hängen über Traefik an Icecast. Ein Ausrollen holt auch die fremden Abbilder (`TRAEFIK_IMAGE`, `POSTGRES_IMAGE`,
`VECTOR_IMAGE`, `LOGROTATE_IMAGE`); zeigt ein Tag inzwischen auf ein anderes Abbild, startet der Dienst neu. `deploy.sh`
sagt das nach dem Holen an, bevor es etwas ändert. Mit `DEPLOY_UPDATE_BASE_IMAGES=0` in `.env` bleiben die fremden Abbilder beim
Ausrollen, wie sie sind; aktualisiert wird dann zu einem Zeitpunkt deiner Wahl mit dem Wert 1. Ganz fest wird ein Stand
mit Digest (`traefik:v3.6@sha256:…`), denn ein Tag kann auch ein anderes Projekt auf demselben Server neu holen.

## Rückweg

| Lage | Befehl | Wirkung |
|---|---|---|
| Encoder lässt sich nicht bauen | passiert von selbst | Abbruch vor der Sicherung, die laufende Version bleibt unverändert |
| Neue Version läuft nicht an | passiert von selbst (`DEPLOY_AUTO_ROLLBACK=1`) | vorige Version startet, Datenbank bleibt migriert |
| Neue Version läuft, macht aber Ärger | `./deploy.sh rollback` | vorige Version startet, Datenbank bleibt, wie sie ist |
| Alte Version verträgt das neue Schema nicht | `./deploy.sh restore <sicherung> --yes` | jetziger Stand wird gesichert, dann die Sicherung zurückgespielt |
| Daten versehentlich gelöscht | `./deploy.sh remote-restore <kennung> --yes` | jetziger Stand wird gesichert, dann kommen Datenbank und Ersatzdateien vom anderen Server zurück |
| Server ausgefallen | Abschnitt „Neuer Server nach einem Ausfall“ | Einstellungen, Datenbank und Ersatzdateien kommen vom anderen Server |

Der Encoder jeder ausgerollten Version bleibt als `ENCODER_IMAGE:<version>` auf dem Server liegen, der Rückweg braucht
keinen neuen Bau. Fehlt das Abbild doch, baut Docker es beim Start aus dem Tag der Version neu.

Sicherungen liegen unter `DEPLOY_STATE_DIR/backup` als `radio-<zeit>-<version>.dump` (Format `pg_dump -Fc`). Vor jedem
Update entsteht eine; `BACKUP_KEEP` legt fest, wie viele bleiben (0 behält alle). Daten, die zwischen Sicherung und
`restore` entstanden sind, stehen nur noch in der Sicherung, die `restore` vorher anlegt. Die Datenbank wird in einem
Schritt ersetzt und danach auf das Schema der laufenden Version gebracht. Scheitert dabei etwas, gilt wieder der Stand
davor, und alle Dienste starten von selbst.

Nach jedem erfolgreichen Ausrollen räumt `deploy.sh` auf, damit die Platte nicht vollläuft. Von den Abbildern der
Plattform (control, icecast, balancer, Encoder) bleiben die laufende und die vorige Version, aufgefüllt mit den neuesten
bis `DEPLOY_IMAGE_KEEP` (Vorgabe 2, 0 behält alle). Ältere entfernt es; ein Abbild, das noch ein Container nutzt, bleibt
mit Hinweis liegen. Der Build-Cache von Docker wird auf `DEPLOY_BUILD_CACHE_MAX` begrenzt (Vorgabe `10gb`, 0 lässt ihn
unberührt). Dieser Cache gehört dem ganzen Server; die zuletzt genutzten Einträge bleiben, auch die anderer Projekte. `docker buildx du`
kann danach mehr zeigen: Unter „Shared“ stehen Schichten, die der Cache mit vorhandenen Abbildern teilt. Sie zählen nicht
zur Grenze und werden frei, sobald die Abbilder weg sind.

Der Bau des Encoders läuft mit niedrigem CPU-Gewicht (`DEPLOY_BUILD_CPU_WEIGHT`, Vorgabe 128, ein Dienst ohne Angabe hat
1024): Wird die Rechenzeit knapp, haben die laufenden Dienste Vorrang; sind Kerne frei, nutzt der Bau sie ganz. Das zählt vor
allem bei einem neuen Basisabbild, dann übersetzt Docker Liquidsoap samt Abhängigkeiten neu. Kennt Docker
`docker build --resource` nicht, baut `deploy.sh` ohne Gewicht und meldet das. Rückweg: `DEPLOY_BUILD_CPU_WEIGHT=off` in `.env`.

## Tägliche Sicherung auf einem anderen Server

Der Dienst `backup` sichert einmal am Tag die Datenbank, die Ersatzdateien und die Einstellungen dieses Ordners (`.env`,
`traefik.env` und alles daneben) auf einen anderen Server. restic verschlüsselt die Daten hier, bevor sie den Server
verlassen, und überträgt nur, was sich seit der letzten Sicherung geändert hat. Ohne Ziel gibt es den Dienst nicht.

**Einrichten mit S3** (eigener S3-Server oder ein Anbieter). Leg dort einen Bucket und einen Zugang nur für diesen Bucket
an und trag ihn in `.env` ein:

```bash
BACKUP_REPOSITORY=s3:https://s3.example.org/radio-backup/origin
BACKUP_PASSWORD=…              # openssl rand -hex 32, zusätzlich in den Tresor
BACKUP_S3_ACCESS_KEY=…
BACKUP_S3_SECRET_KEY=…
```

**Einrichten mit SFTP.** Leg den Schlüssel in diesem Ordner an, hinterlege `id_ed25519.pub` beim Konto auf dem anderen
Server und vergleiche den Fingerabdruck des Servers mit dessen Betreiber:

```bash
mkdir -m 700 backup-ssh
ssh-keygen -t ed25519 -N '' -C radio-backup -f backup-ssh/id_ed25519
ssh-keyscan -p 2222 backup.example.org > backup-ssh/known_hosts
ssh-keygen -lf backup-ssh/known_hosts
```

In `.env` steht dann `BACKUP_REPOSITORY=sftp://radio@backup.example.org:2222/origin` und `BACKUP_PASSWORD`. Ein Pfad mit
zwei Schrägstrichen (`…:2222//srv/backup/origin`) beginnt an der Wurzel des Servers, mit einem im Ordner des Kontos.

**Das Kennwort `BACKUP_PASSWORD` gehört zusätzlich in den Tresor.** Geht der Server verloren, ist es sonst auch weg, und
ohne das Kennwort lässt sich keine Sicherung öffnen.

```bash
./deploy.sh remote-backup      # Dienst starten und sofort sichern
./deploy.sh remote-list        # Sicherungen auf dem anderen Server mit Kennung
./deploy.sh status             # Stand der letzten Sicherung
```

So läuft es danach:

- Gesichert wird täglich um `BACKUP_TIME`. War der Server da aus, holt der Dienst die Sicherung nach; nach einem
  Fehlschlag versucht er es alle `BACKUP_RETRY_MINUTES` erneut. Scheitert er, senden die Streams weiter.
- Alle `BACKUP_CHECK_INTERVAL_DAYS` Tage liest er die Datenbank und einen Teil aller Daten vom anderen Server zurück und
  vergleicht sie. Findet er einen Fehler, bleiben alle älteren Sicherungen stehen.
- Alte Sicherungen räumt er nach den Werten aus `BACKUP_KEEP_*` auf.
- Betreiber sehen den Stand in der Übersicht. Ist seit 30 Stunden keine Sicherung gelungen, bekommen alle Betreiber eine
  Mail, später eine Erinnerung und am Ende die Entwarnung (Einstellungen, Gruppe „Alarme“).

Der Dienst liest Datenbank, Ersatzdateien und diesen Ordner und schreibt nur in seine eigenen Volumes. Bei knapper
Rechenzeit haben die übrigen Dienste Vorrang (`BACKUP_CPU_WEIGHT`), und `BACKUP_UPLOAD_LIMIT_KIB` lässt den Streams
genug Leitung.

Wer in diesen Server eindringt, findet hier auch den Zugang zum anderen. Schütz die Sicherungen deshalb zusätzlich dort,
etwa mit eigenen Momentaufnahmen oder Versionierung auf dem anderen Server, an die dieser Zugang nicht herankommt.

### Eine Sicherung zurückholen

```bash
./deploy.sh remote-list
./deploy.sh remote-restore 1a2b3c4d --yes      # oder latest
```

`deploy.sh` holt zuerst alles vom anderen Server und prüft es. Dann sichert es den jetzigen Stand, hält Oberfläche und
Encoder an, ersetzt die Datenbank in einem Schritt und bringt sie auf das Schema der laufenden Version. Scheitert das
Ersetzen, bleibt die Datenbank, wie sie war. Zum Schluss kommen die Ersatzdateien zurück; Dateien, die seit der Sicherung
dazugekommen sind, bleiben liegen. Die geholte Datenbank liegt danach als `remote-<zeit>-<kennung>.dump` unter
`DEPLOY_STATE_DIR/backup` und bleibt dort, bis du sie löschst.

### Neuer Server nach einem Ausfall

Du brauchst aus dem Tresor `BACKUP_REPOSITORY`, `BACKUP_PASSWORD` und den Zugang zum anderen Server.

1. Den neuen Server nach „Server vorbereiten“ einrichten, Schritte 1, 2 und 5, und den Ordner `/srv/radio-platform/deploy`
   anlegen.
2. Die Einstellungen zurückholen. Das Kennwort und der Schlüssel stehen dabei in einer Datei, damit sie nicht im Verlauf
   der Kommandozeile landen:

   ```bash
   cd /srv/radio-platform/deploy
   umask 077
   nano /root/backup.env       # BACKUP_REPOSITORY, BACKUP_PASSWORD, BACKUP_S3_ACCESS_KEY, BACKUP_S3_SECRET_KEY
   docker run --rm --env-file /root/backup.env ghcr.io/cyber-resh/radio-platform-backup:latest config latest | tar -x
   rm /root/backup.env
   ```

   Stand in der alten `.env` ein eigener `NODE_NAME`, gehört er als `BACKUP_NODE=…` in die Datei. Mit SFTP kommt
   `-v "$PWD/backup-ssh:/data/config/backup-ssh:ro"` dazu, mit einem Schlüssel, den der andere Server kennt.
3. Den Inhalt von `deploy/origin` der neuesten Version darüber kopieren. `.env` und `traefik.env` bleiben dabei, wie sie
   sind.
4. Die neueste Version ausrollen und die Sicherung zurückspielen. Der Dienst `backup` startet mit, wartet aber: Solange es
   kein Admin-Konto gibt, legt er keine leere Sicherung an.

   ```bash
   ./deploy.sh deploy <version>
   ./deploy.sh remote-list
   ./deploy.sh remote-restore latest --yes
   ```

5. Die DNS-Einträge auf den neuen Server umstellen (Schritt 6 unter „Server vorbereiten“). Hat er eine andere Adresse,
   passen auch `PLATFORM_PUBLIC_IPS` und ähnliche Werte in `.env` nicht mehr; danach noch einmal `./deploy.sh deploy <version>`.

## Edge-Server

Edge-Server reichen die Streams an Hörer weiter und entlasten den Origin. Der Dienst `eas` legt sie je nach Auslastung
bei Hetzner an und baut sie wieder ab; jeder Server kostet, solange er existiert. Eingeschaltet wird das mit einer
Domain in `.env`:

```bash
EDGE_DOMAIN=edge.radio.example
INTERNAL_TOKEN_EAS=…        # openssl rand -hex 24
EAS_NSS_TOKEN=…             # openssl rand -hex 24
HCLOUD_TOKEN=…
CLOUDFLARE_API_TOKEN=…
CLOUDFLARE_ZONE_ID=…
```

Mit `EDGE_DOMAIN` nimmt `deploy.sh` die Datei `compose.edges.yaml` dazu. Sie bringt drei Dienste mit:

| Dienst | Aufgabe |
|---|---|
| `consul` | hält die Knotengruppen und den Stand jedes Edge-Servers und prüft, ob jeder antwortet; erreichbar nur im Netz `edges` |
| `eas` | vergleicht Auslastung und Grenzen der Gruppen, legt Server an, trägt ihre Namen im DNS ein und baut sie ab |
| `edge-certificate` | legt das Zertifikat für `*.<EDGE_DOMAIN>` aus der Ablage von Traefik für control ab |

Der Verteiler liest die aktiven Edge-Server aus Consul und schickt Hörer dorthin, wo Bandbreite frei ist; ohne
passenden Server hören sie am Origin. Traefik bekommt am Origin zusätzliche Wege: Edge-Server holen die Streams unter `/_edge/` mit ihrem Passwort ab, und
Namen unter `EDGE_DOMAIN`, die auf den Origin zeigen (abgebaute Server), landen beim Icecast des Origin. Die Gruppen
pflegst du in der Oberfläche unter „Edge-Server“. Einrichten Schritt für Schritt, alle Einstellungen und die
Fehlersuche: `deploy/edge/README.md`.

Ein leeres `EDGE_DOMAIN` schaltet die Edge-Server ab; die drei Dienste entfallen beim nächsten Ausrollen.

## Mitschnitt des Programms

Der Dienst `recorder` holt die Streams der Sender mit eingeschaltetem Mitschnitt direkt bei Icecast ab und legt sie in
Stundendateien ab. Er zählt dabei nicht als Hörer. Welche Sender mitschneiden und wie lange die Dateien bleiben, steht in
der Oberfläche (Reiter „Mitschnitt“ des Senders, Vorgaben unter Einstellungen, „Mitschnitt“).

**Ablage.** Ohne Angabe liegen die Dateien im Docker-Volume `recordings` auf der Platte von Docker. Für einen eigenen
Ordner, etwa auf einer zweiten Platte, trag ihn in `.env` ein und gib ihn dem Benutzer der Plattform:

```bash
mkdir -p /mnt/aufnahmen && chown 10002 /mnt/aufnahmen
# in .env
RECORDINGS_PATH=/mnt/aufnahmen
```

Danach `./deploy.sh deploy <aktuelle Version>`. Vorhandene Dateien zieht das Skript nicht um: Halte dafür den Dienst an
(`docker compose stop recorder`) und kopiere den Inhalt des Volumes mit seinen Rechten in den neuen Ordner.

**Platz.** Ein Stream mit 128 kbit/s braucht 1,4 GB am Tag. Sind weniger als 10 GB frei (`recording.min_free_gb`),
pausieren alle Mitschnitte und die Betreiber bekommen eine Mail. Je Sender gilt außerdem eine Obergrenze
(`recording.station_max_gb`, Vorgabe 100 GB); darüber fallen die ältesten Stunden weg.

**Sicherung.** Die tägliche Sicherung lässt die Mitschnitte aus. Was länger bleiben muss, etwa bei einer Beanstandung,
lädst du herunter.

**Wenn er steht.** Die Streams laufen weiter. Den Grund zeigt `docker compose logs recorder`, den Stand
`./deploy.sh status`. Beim Ausrollen startet der Dienst neu; Icecast schickt beim Verbinden einige Sekunden nach, so bleibt
höchstens eine kurze Lücke. Ein Rückweg auf eine Version ohne Mitschnitt startet ohne diesen Dienst, die Dateien bleiben
liegen.

## Worker-Betrieb von control

Oberfläche und API laufen im Worker-Betrieb von FrankenPHP: PHP hält die Anwendung zwischen den Anfragen geladen.
Gemessen auf einem Server mit zwei Kernen (dasselbe Abbild, je 200 Anfragen):

| | klassisch (`CONTROL_WORKERS=0`) | 4 Worker (Vorgabe) |
|---|---|---|
| Antwortzeit `/api/meta` | 26 ms | 3 ms |
| Rechenzeit je Anfrage | 13,7 ms | 2,4 ms |
| Durchsatz bei 8 Verbindungen | rund 70 Anfragen je Sekunde | rund 680 Anfragen je Sekunde |
| Arbeitsspeicher | 51 MB | 53 MB |

| Einstellung in `.env` | Vorgabe | Wirkung |
|---|---|---|
| `CONTROL_WORKERS` | 4 | So viele Worker beantworten Anfragen gleichzeitig (0 bis 64). Ein laufendes Vorhören belegt einen Worker. |
| `CONTROL_WORKER_MAX_REQUESTS` | 500 | Nach so vielen Anfragen startet ein Worker frisch (0 lässt ihn durchlaufen). |
| `DATABASE_IDLE_CHECK_SECONDS` | 2 | Nach so vielen Sekunden Ruhe prüft control die Verbindung zur Datenbank vor der nächsten Anfrage. |
| `DATABASE_JIT` | 0 | Mit 1 übersetzt PostgreSQL größere Abfragen erst in Maschinencode. Bei der Statistik dauert das länger als die Abfrage selbst. |
| `SESSION_DB_PERSISTENT` | 1 | Die Verbindung der Sitzungen zur Datenbank bleibt bestehen (0 baut sie bei jeder Anfrage neu auf). |

Die Verbindung zur Datenbank bleibt im Worker-Betrieb offen. Vor jeder Anfrage rollt control eine offen gebliebene
Transaktion zurück und ersetzt eine abgerissene Verbindung. Nach einem Neustart der Datenbank antworten die Worker
deshalb ohne Fehler weiter (geprüft mit 40 Anfragen direkt nach dem Neustart).

Die Sitzungen liegen in der Datenbank und nutzen eine eigene Verbindung, weil die Sitzung ihre Zeile für die Dauer der
Anfrage sperrt. Mit `SESSION_DB_PERSISTENT=1` bleibt auch diese Verbindung bestehen. Gemessen mit 4 Workern, je 200
angemeldete Anfragen:

| | neue Verbindung je Anfrage (`SESSION_DB_PERSISTENT=0`) | dauerhafte Verbindung (Vorgabe) |
|---|---|---|
| Antwortzeit `/api/me` | 26,4 ms | 5,5 ms |
| Antwortzeit `/api/stations` | 25,5 ms | 4,8 ms |
| Rechenzeit je Anfrage (`/api/me`) | 9,7 ms | 3,0 ms |

Reißt die Verbindung der Sitzungen ab, verbindet control beim Lesen der Sitzung einmal neu; 40 angemeldete Anfragen
direkt nach einem Neustart der Datenbank liefen ohne Fehler. Jeder Worker hält damit bis zu zwei Verbindungen zur
Datenbank offen (Anwendung und Sitzungen). PostgreSQL lässt in der Vorgabe 100 Verbindungen zu, das reicht für rund
40 Worker neben den übrigen Diensten.

Rückweg: `CONTROL_WORKERS=0` in `.env` und `./deploy.sh deploy <laufende Version>` starten den klassischen Betrieb, in
dem jede Anfrage die Anwendung neu startet.

## Überbrückung bei einem Neustart des Encoders

Ändert jemand einen Sender (Quelle, Streams, Klang) oder stürzt Liquidsoap ab, startet der Encoder-Prozess dieses
Senders neu. Die Hörer bleiben dabei verbunden: Icecast zieht sie für die Dauer des Neustarts auf einen Ausweich-Mount
mit Stille und holt sie zurück, sobald der Sender wieder sendet. Im Player ist das eine kurze Pause im Ton.

So entsteht der Ausweich:

1. control nennt dem Encoder je Stream das Format, mit derselben Encoder-Zeile wie im Skript des Senders.
2. Der `encoder-agent` lässt Liquidsoap je Format einmal Stille schreiben und legt sie zusammen mit dem Verzeichnis
   `manifest.json` ins Volume `standby`.
3. Im Icecast-Container liest der `standby-feeder` das Verzeichnis. Er trägt je Stream den Mount samt verstecktem
   Ausweich-Mount (`/_standby/<sender>/<stream>`) in die Icecast-Konfiguration ein, lässt Icecast sie neu lesen und
   speist jeden Ausweich-Mount im Takt der Stille.

| Einstellung | Ort | Vorgabe | Wirkung |
|---|---|---|---|
| Hörer über einen Neustart des Encoders halten | Oberfläche, Einstellungen | an | Schaltet die Überbrückung für alle Sender an oder aus. |
| Länge der Stille für die Überbrückung | Oberfläche, Einstellungen | 10 Sekunden | So lang ist die Stille, die als Schleife läuft (2 bis 60). |
| Haltefrist bei einem Ausfall | Oberfläche, Einstellungen | 180 Sekunden | Kehrt ein Sender so lange nicht zurück, trennt der Speiser die wartenden Hörer (5 bis 86400). |
| Pfad der Ausweich-Mounts | Oberfläche, Einstellungen | `/_standby` | Unter diesem Pfad liegen die Ausweich-Mounts; die Statistik zählt Abrufe dieses Pfads nicht. |
| `ICECAST_STANDBY` | `.env` | 1 | 0 startet Icecast ohne Speiser (Rückweg auf dem Server). |
| `ICECAST_MAX_SOURCES` | `.env` | 400 | Jeder Stream belegt zwei Quellen: den Sender und seinen Ausweich. 400 reichen für 200 Streams. |
| `ICECAST_STANDBY_RESTART_DELAY` | `.env` | 5 | Pause in Sekunden, bevor ein beendeter Speiser neu startet. |
| `AGENT_STANDBY_TIMEOUT`, `AGENT_STANDBY_RETRY` | `.env` | 120s, 60s | Zeitgrenze je Stille-Datei und Pause nach einem Fehlschlag. |
| `AGENT_ROLLBACK_ATTEMPTS`, `AGENT_PROVEN_AFTER` | `.env` | 3, 60s | Endet ein geändertes Skript so oft hintereinander kurz nach dem Start, läuft der Sender mit der letzten Fassung weiter, die so lange lief. 0 Versuche schalten das ab. |
| `STANDBY_…` | `.env` | siehe `.env.example` | Feinwerte des Speisers: Abgleich, Abfrage der wartenden Hörer, Takt, Vorlauf, Fristen, Obergrenzen. |

Was dabei gilt:

- Die Stille entsteht in Echtzeit. Ein neuer Stream oder ein geändertes Format ist überbrückt, sobald seine Datei
  fertig ist; das dauert etwa so lang wie die eingestellte Stille.
- Bleibt der Sender länger weg als die Haltefrist, trennt der Speiser die wartenden Hörer. So zählt niemand dauerhaft
  als Hörer eines Senders, der gerade nichts sendet.
- Der Speiser fragt Icecast alle `STANDBY_HOLD_CHECK_INTERVAL` (Vorgabe 10 Sekunden) nach wartenden Hörern. Die
  Haltefrist beginnt deshalb höchstens um diesen Abstand verspätet. Wartet jemand, fragt er bei jedem Abgleich, und
  die Frist endet auf den Abgleich genau.
- Entfällt ein Stream oder wird die Überbrückung abgeschaltet, endet sein Ausweich. Hörer, die in diesem Moment dort
  warten, werden getrennt.
- Die Hörer zählen in der Statistik durchgehend unter der Adresse ihres Streams.
- Ein Neustart des Icecast-Containers selbst trennt die Hörer. Beim Ausrollen läuft er weiter, solange sein Abbild
  und seine Einstellungen gleich bleiben (Abschnitt „Icecast läuft über ein Ausrollen weiter“).

Nachsehen, ob die Überbrückung steht: `docker compose logs icecast` zeigt je Stream die Zeile „Ausweich für
/sender/stream steht“ und nach jeder Änderung „Icecast hat die Konfiguration neu gelesen: N Mounts mit Ausweich.“;
`docker compose logs encoder` nennt jede erzeugte Stille-Datei und jeden Fehlschlag mit Ursache.

Rückweg: In der Oberfläche die Einstellung „Hörer über einen Neustart des Encoders halten“ ausschalten; das wirkt
ohne Neustart. Auf dem Server schaltet `ICECAST_STANDBY=0` in `.env` mit `./deploy.sh deploy <laufende Version>` den
Speiser ab.

## Geteilter Server

Läuft auf dem Server schon ein anderer Proxy auf 80 und 443, gibt Traefik der Plattform diese Ports nicht selbst frei. Es hängt sich stattdessen in das Docker-Netz des anderen Proxys. Dafür gibt es drei Einstellungen in `.env`:

| Einstellung | Wirkung |
|---|---|
| `FRONT_PROXY_NETWORK` | Name des Docker-Netzes, in dem der andere Proxy hängt, etwa `root_netbird` |
| `FRONT_PROXY_TRUSTED_IPS` | Adresse des anderen Proxys als CIDR, etwa `172.30.0.10/32`. Nur von dort übernimmt Traefik `X-Forwarded-For`, damit die Statistik die Adressen der Hörer sieht |
| `SERVICE_MEMORY_LIMITS` | Speichergrenzen je Dienst, etwa `encoder=2g,postgres=512m,control=384m`. Der Encoder braucht je Sender rund 0,5 GB |
| `SERVICE_CPU_WEIGHTS` | CPU-Gewichte je Dienst bei knapper Rechenzeit, Vorgabe `encoder=4096,icecast=4096,traefik=2048,balancer=2048` (ohne Angabe 1024); `off` schaltet sie ab |

Der andere Proxy beendet TLS und reicht `APP_HOST`, `PLATFORM_HOST`, `ORIGIN_HOST` und `*.<OUT_DOMAIN>` per HTTP an `http://radio-platform-traefik-1:80` weiter, mit der Kopfzeile `X-Forwarded-Proto: https`. Die Zuspielung `*.<INGEST_DOMAIN>` reicht er ohne TLS zu beenden als TCP an `radio-platform-traefik-1:443` weiter (bei Traefik: TCP-Router mit `HostSNIRegexp` und `tls.passthrough: true`); das Zertifikat holt Traefik der Plattform selbst. `deploy.sh render` schreibt die passenden Abschnitte nach `compose.ports.yaml`; `INGEST_LEGACY_PORT`, die Altports und mit `ENCODER_PORTS_PUBLIC=1` die Ports der Sendeprogramme bleiben direkt am Server offen.

## Netze und Härtung

Die Dienste liegen in getrennten Netzen, damit ein Dienst nur erreicht, was er braucht:

| Netz | Dienste | Zweck |
|---|---|---|
| `default` | traefik, control, worker, migrate, icecast, balancer, vector | Oberfläche, Streams, Protokollversand, Laden der GeoIP-Daten |
| `db` | postgres, control, worker, recorder, migrate | Datenbank, ohne Weg nach außen |
| `encoding` | encoder, control, worker, recorder, icecast, balancer | Der Encoder verarbeitet fremde Audiodaten und liegt nur hier |
| `edges` | consul, eas, control, worker, balancer | Stand der Edge-Server, ohne Weg nach außen; nur mit `EDGE_DOMAIN` |
| `edge-checks` | consul | Weg nach außen für die Prüfung der Edge-Server; nur mit `EDGE_DOMAIN` |

Der Encoder erreicht damit control und icecast, aber weder die Datenbank noch Traefik. `logrotate` hat kein Netz.
Jeder Dienst gibt alle Fähigkeiten ab (`cap_drop: ALL`) und darf keine neuen Rechte erlangen (`no-new-privileges`).
Zusätzlich bekommen nur Traefik (Ports 80 und 443), postgres (Start des offiziellen Abbilds) und die Dienste aus dem
control-Abbild (Dateifähigkeit des Programms) einzelne Fähigkeiten zurück. Geprüft wird das in
`deploy/origin/tests/compose.test.sh` und im Gesamtlauf.

## Bisherige Stream-Adressen und eigene Domains

- Alte Ports wie `:8040` trägt `LEGACY_LISTENER_PORTS` ein; `deploy.sh` erzeugt daraus `compose.ports.yaml`. Traefik
  nimmt die Ports an und reicht sie an denselben Port des Verteilers weiter, damit auch diese Hörer im
  Zugriffsprotokoll stehen. Ein Port im Bereich der Sendeprogramme oder 80, 443, 8080 wird mit Meldung abgelehnt.
- Eigene Domains der Sender (etwa `listen.sender.de`) legt der Sender in der Oberfläche an. Traefik bekommt sie erst,
  wenn die DNS-Prüfung bestanden ist. Das Zertifikat kommt auf einem von zwei Wegen, den der Sender je Domain wählt:
  - **HTTP (Vorgabe):** Let's Encrypt prüft über Port 80 (HTTP-01). Dafür muss Port 80 der Plattform von außen
    erreichbar sein; hinter einem vorgelagerten Proxy muss dieser `/.well-known/acme-challenge/` durchreichen.
  - **DNS-Alias:** Der Sender legt zusätzlich `_acme-challenge.<domain>` als CNAME auf
    `<domain-mit-bindestrichen>.ACME_ALIAS_DOMAIN` an. Traefik folgt dem CNAME und schreibt den TXT-Eintrag mit dem
    Zugang aus `traefik.env` in die Zone der Plattform (Resolver `custom-domains-dns`). Port 80 ist dann unnötig, und
    der Sender gibt keinen Zugang zu seinem DNS heraus. Ohne `ACME_ALIAS_DOMAIN` ist dieser Weg aus.
  Die Plattform prüft beide Einträge regelmäßig und legt Router erst an, wenn der Eintrag für den gewählten Weg stimmt.
  Auf eigenen Domains laufen auch die Player-Pfade (`/player.js`, `/player/…`, `/now-playing…`) zu control.

## Player zum Einbetten

- Traefik leitet auf jeder Hörer-Adresse `<kürzel>.OUT_DOMAIN` die Pfade `/player.js`, `/player-<version>.js` und
  `/player/…` an control (Router `out-player` und `out-player-http`, Priorität 100) und `/now-playing…` an den
  Verteiler (Router `out-feed` und `out-feed-http`, Priorität 110). Diese Aufrufe stehen nicht im Zugriffsprotokoll
  und zählen nicht als Hörer.
- Titel und Pegel fragt jeder laufende Player in kurzen Abständen ab. Der Verteiler beantwortet sie aus einem
  Kurzzeitspeicher und fragt control je Sender höchstens einmal je Frist, gleich wie viele Player laufen. Die Fristen
  nennt control in seiner Antwort (Kopfzeile `X-Edge-Cache`, sie geht nicht an den Hörer); sie stehen unter
  Einstellungen → „Player zum Einbetten“: Zwischenspeicher der Player-Daten, Zwischenspeicher der Pegel und „Letzter
  Titel bei einem Ausfall“. Antwortet control nicht, etwa während eines Updates, zeigt der Player den letzten Titel
  so lange weiter. Ein langsames control hält die Hörer nicht auf: Je Sender wartet höchstens eine Abfrage darauf,
  und nach einem Fehlschlag fragt der Verteiler für `EDGE_CACHE_ERROR_TTL` nicht erneut. Die Grenzen des Verteilers stehen als `EDGE_CACHE_*` in `.env`; `EDGE_CACHE_MAX_ENTRIES=0` ist
  der Rückweg, bei dem der Verteiler control bei jeder Abfrage fragt.
- Der Sendeplan für Hörer liegt unter `/player/schedule` und `/player/schedule.json`. Er antwortet mit 404, bis der
  Sender ihn freigibt. Browser halten ihn so lange, wie „Zwischenspeicher des öffentlichen Sendeplans“ angibt; so spät
  kommt eine Änderung am Plan höchstens an.
- Die Player-Datei baut das control-Abbild mit; die CI bricht ab, wenn sie gepackt größer als `PLAYER_MAX_GZIP_BYTES`
  (Vorgabe 30 KB) wird. Das Stück mit hls.js (`/player/hls-<version>.js`) entsteht im selben Bau und hat die Grenze
  `PLAYER_HLS_MAX_GZIP_BYTES` (Vorgabe 150 KB). Es laden nur Browser ohne eigenes HLS, bei Playern mit „HLS zuerst“
  und auf der Seite mit dem Bild eines Senders. Deren eigenes Skript hat die Grenze `PLAYER_VIDEO_MAX_GZIP_BYTES`
  (Vorgabe 10 KB).
- Der Verteiler sendet auf jeder Antwort `Access-Control-Allow-Origin: *` und die Kopfzeilen aus `CORS_EXPOSE_HEADERS`,
  damit der Player auf fremden Seiten Titel und Ton lesen kann.
- Abfragetakt, Zwischenspeicher, Wartezeiten bei Abbruch und Cover-Quelle stehen unter Einstellungen → „Player zum
  Einbetten“ (`player.*`).

Titel und Pegel, gemessen auf einem Server mit zwei Kernen (je 3000 Abfragen, 16 gleichzeitig):

| | direkt bei control | über den Verteiler |
|---|---|---|
| Titel: Antwortzeit einer Abfrage | 5,5 ms | 0,3 ms |
| Titel: Abfragen je Sekunde | 437 | 4167 |
| Pegel: Abfragen je Sekunde | 441 | 4762 |
| Rechenzeit von control für 3000 Titelabfragen | 6,4 s | 0,03 s |

Bei gestopptem control kam der letzte Titel weiter mit 200, die Pegel antworteten mit 503 und einer Erklärung.

## HLS

Ein Sender mit eingeschaltetem HLS (Reiter „Allgemein“) sendet zusätzlich über `https://<kürzel>.OUT_DOMAIN/hls/live.m3u8`.

- **Schlüssel:** Der Verteiler signiert jeden Link auf ein Segment mit `HLS_SIGNING_KEY` (`.env`). `deploy.sh` erzeugt
  den Schlüssel beim Ausrollen, wenn er fehlt. Ohne ihn bleibt HLS aus: Die Oberfläche sperrt den Schalter und nennt
  den Grund, die Adressen antworten mit 404. Edge-Server bekommen den Schlüssel mit ihren Einstellungen von control;
  nach einem Wechsel des Schlüssels holt `setup.sh start` ihn dort neu.
- **Speicher:** Listen und Segmente liegen im Arbeitsspeicher (Volume `hls`, Größe `HLS_VOLUME_MB`, Vorgabe 256 MB).
  Ein Sender belegt bei den Vorgaben etwa 2 MB. Ist das Volume voll oder fehlt dem Encoder das Schreibrecht, sendet
  der Sender ohne HLS weiter; `docker compose logs encoder` nennt den Grund.
- **Wege:** Traefik reicht `/hls/…` auf der Hörer-Adresse an den Verteiler. Der liefert Hauptliste und Medienlisten
  selbst und nennt für die Segmente einen Edge-Server mit freier Bandbreite, sonst die eigene Adresse. Edge-Server
  holen ein Segment einmal über `/_edge/hls/…` (Anmeldung der Relays, ohne Eintrag im Zugriffsprotokoll) und halten
  es vor; Einzelheiten in `deploy/edge/README.md`, Abschnitt „HLS auf den Edge-Servern“.
- **Statistik:** Jeder Abruf eines Segments steht im Zugriffsprotokoll und zählt eine Segmentlänge Hörzeit. Abrufe
  der Listen und abgelehnte Links zählen nicht.
- **Einstellungen:** Qualitäten, Länge und Zahl der Segmente, Gültigkeit der Links und die Lücke innerhalb einer
  Sitzung stehen unter Einstellungen → „HLS mit wechselnder Qualität“ (`hls.*`). Eine Änderung an Qualitäten oder
  Segmenten startet die Encoder der Sender mit HLS neu.

Prüfen nach dem Ausrollen:

```sh
docker compose exec encoder sh -c 'ls /hls'
grep -c '^HLS_SIGNING_KEY=.' .env
curl -s https://<kürzel>.OUT_DOMAIN/hls/live.m3u8
```

Die erste Zeile zeigt einen Ordner je Sender mit HLS, die zweite muss 1 ausgeben. Die dritte zeigt bei einem Sender
mit HLS eine Liste mit einer Zeile je Qualität. „404“ heißt: Der Sender hat
HLS ausgeschaltet oder der Schlüssel fehlt. „503“ mit Text heißt: Der Encoder hat die Liste noch nicht geschrieben.

## Video

Mit `VIDEO_ENABLED=1` in der `.env` nimmt die Plattform Bild und Ton der Sender per RTMP und SRT an und kodiert das
Bild in die Qualitäten des Senders. `deploy.sh` startet dafür den Dienst `video-ingest` (MediaMTX mit ffmpeg aus
`compose.video.yaml`) und erzeugt `INTERNAL_TOKEN_VIDEO`, wenn es fehlt. Mit `VIDEO_ENABLED=0` (Vorgabe) läuft die Annahme nicht, und die Oberfläche sperrt den Schalter „Video“
mit dem Grund.

- **Ports:** `VIDEO_RTMP_PORT` (Vorgabe 1935, TCP) und `VIDEO_SRT_PORT` (Vorgabe 8890, UDP) müssen in der Firewall
  des Servers und des Anbieters offen sein. Sender erreichen sie unter `INGEST_HOST`.
- **Adressen der Sender:** RTMP `rtmp://INGEST_HOST:1935/live/<kürzel>?token=<Schlüssel>`; Programme mit getrennten
  Feldern (OBS) bekommen als Server `rtmp://INGEST_HOST:1935/live` und als Streamschlüssel `<kürzel>?token=<Schlüssel>`.
  SRT `srt://INGEST_HOST:8890?streamid=publish:live/<kürzel>:key:<Schlüssel>`. Die Oberfläche zeigt beide fertig an.
- **Streamschlüssel:** Der Sender erzeugt ihn in der Oberfläche. Gespeichert ist nur sein Hash, zu sehen ist er genau
  einmal. Ein neuer Schlüssel gilt sofort; der bisherige wird bei der nächsten Anmeldung abgelehnt.
- **Prüfung:** MediaMTX fragt control bei jeder Anmeldung (`/api/internal/video/auth`, von außen nicht erreichbar)
  und weist sich mit `INTERNAL_TOKEN_VIDEO` aus. Angenommen wird nur der Pfad `live/<kürzel>` mit dem Schlüssel
  dieses Senders. Ein Schlüssel eines anderen Senders steht danach im Audit (`video.foreign_key_rejected`). Antwortet
  die Datenbank nicht in der Frist aus Einstellungen → „Frist für die Prüfung des Streamschlüssels“, lehnt die
  Annahme ab, und das Sendeprogramm versucht es erneut.
- **Abgelehnte Anmeldungen:** Sendeprogramme melden nur „Verbindung fehlgeschlagen“. Den Grund der letzten Ablehnung
  zeigt die Oberfläche des Senders; `docker logs radio-platform-video-ingest-1` nennt Zeit, Weg und Adresse des Versuchs.
- **Kodierung:** Sobald Bild ankommt, holt die Annahme bei control den Kodierplan des Senders
  (`/api/internal/video/transcode/<kürzel>`) und startet ffmpeg (`video/ingest.sh`). ffmpeg liest das Bild in der
  Annahme über RTSP, das nur auf der eigenen Adresse des Containers hört, und schreibt HLS in das Volume `video`:
  je Sender die Hauptliste `master.m3u8` und je Qualität einen Ordner mit `index.m3u8` und den Segmenten. Qualitäten
  über der Bildhöhe der Zuspielung entfallen. Bricht die Zuspielung ab, bleibt die Liste `VIDEO_OFFLINE_KEEP_SECONDS`
  lang liegen und läuft bei der nächsten Verbindung mit `#EXT-X-DISCONTINUITY` weiter; danach gibt der Sender seinen
  Speicher frei.
- **Auslieferung:** Zuschauer rufen `https://<kürzel>.OUT_DOMAIN/video/live.m3u8` ab. Der Verteiler liest das Volume
  `video` (nur lesend, `VIDEO_ROOT`) und liefert die Hauptliste der Annahme mit Auflösung, Bandbreite und Codecs je
  Qualität, die Medienlisten unter `/video/<qualität>.m3u8` und die Segmente unter
  `/video/<kürzel>/<qualität>/<nummer>.ts`. Sitzungsschlüssel, Frist und Signatur der Segmentlinks sind dieselben wie
  beim Hörfunk (`HLS_SIGNING_KEY`, Einstellungen → „HLS“); eine Signatur gilt nur für die Art, für die sie vergeben
  wurde. Edge-Server holen ein Segment einmal über `/_edge/video/…` und halten es im selben Zwischenspeicher wie die
  Segmente des Hörfunks. Schickt der Sender seit einer Listenlänge (`hls.segment_seconds` × `hls.playlist_segments`)
  kein Bild, antwortet die Hauptliste mit 404 und dem Text „Der Sender überträgt gerade kein Bild. …“.
- **Seite für Zuschauer:** Unter `https://<kürzel>.OUT_DOMAIN/player/video` (und auf geprüften eigenen Domains) steht
  das Bild als Seite zum Aufrufen und zum Einbetten in fremde Seiten; den Code dafür zeigt der Reiter „Video“ des
  Senders. Die Seite setzt keine Cookies. Überträgt der Sender gerade kein Bild, sagt sie das und fragt nach der Pause
  aus Einstellungen → „Erneuter Versuch auf der Seite mit dem Bild“ von selbst wieder nach. Browser ohne eigenes HLS
  laden dafür dasselbe Stück mit hls.js wie der Player. Ein Parameter `?src=<weg>` nennt den Verbreitungsweg für die
  Statistik.
- **Zuschauer-Statistik:** Abrufe von Bildsegmenten werden Sitzungen der Zuschauer, nach denselben Regeln wie beim
  Hörfunk über HLS (Lücke `hls.session_gap_seconds`, Mindestdauer `stats.min_session_duration`, Ausschlüsse für Bots
  und Prüfnetze). Sie stehen in einer eigenen Tabelle und gehen in keine Zahl des Hörfunks ein. Der Reiter „Video“
  zeigt Zuschauer, Sitzungen, Sehdauer, Höchststand und die Anteile der Qualitäten; die Mediadaten bekommen den
  Abschnitt „Video“ in Monaten, in denen der Sender Bild gesendet hat.
- **Speicher und Rechenzeit:** Listen und Segmente liegen im Arbeitsspeicher (`VIDEO_VOLUME_MB`, Vorgabe 512 MB,
  getrennt vom Volume `hls` des Hörfunks). Ein Sender belegt bei den Vorgaben etwa 70 MB. Das Kodieren läuft mit
  kleinem Gewicht (`VIDEO_CPU_SHARES`, Vorgabe 256 gegenüber 1024 der übrigen Dienste): Wird die Rechenzeit knapp,
  bekommt der Hörfunk den Vorrang, und das Bild gerät ins Stocken. Was ein Server trägt, steht unter „Rechenlast“.
- **Einstellungen:** Qualitäten (`video.ladder`), Bitrate des Tons (`video.audio_kbps`), Gründlichkeit
  (`video.preset`), höchste Bildrate (`video.max_fps`), Spitzenbitrate und Ausgleichspuffer stehen unter
  Einstellungen → „Video“; ein Sender kann für seinen Kanal eine eigene Leiter eintragen. Für die öffentliche Seite
  mit dem Bild stehen dort die Pause bis zur nächsten Nachfrage (`video.page_retry_seconds`) und die Hersteller, deren
  Browser mit ihrem eigenen HLS spielen (`video.page_native_vendors`, Vorgabe Apple); alle anderen Browser nutzen
  hls.js. Länge und Zahl der Segmente
  gelten wie beim Hörfunk (`hls.segment_seconds`, `hls.playlist_segments`, `hls.spare_segments`). Änderungen gelten
  ab der nächsten Verbindung eines Sendeprogramms.

### Rechenlast

Das Kodieren von Bild braucht weit mehr Rechenzeit als der Hörfunk. Gemessen auf einem Server mit zwei ARM-Kernen, auf
dem daneben eine Plattform im Betrieb lief (ffmpeg 8.1, Testbild mit Bewegung, Segmente von 4 s):

| Zuspielung | Qualitäten | Gründlichkeit | Belegte Kerne | Hält Schritt |
|---|---|---|---|---|
| 1080p, 30 Bilder/s | 1080p, 720p, 480p | `veryfast` | 1,4 | nein, 5 von 7 Segmenten |
| 1080p, 30 Bilder/s | 1080p, 720p, 480p | `superfast` | 1,2 | nein, 6 von 7 Segmenten |
| 1080p, 30 Bilder/s | 720p, 480p | `veryfast` | 1,1 | ja, mit einzelnen verworfenen Bildern |
| 720p, 25 Bilder/s | 720p, 480p | `veryfast` | 0,8 | ja |
| 720p, 25 Bilder/s | 720p | `veryfast` | 0,5 | ja |
| 720p, 25 Bilder/s | 480p | `veryfast` | 0,4 | ja |

Daraus folgt für die Planung:

- Ein Server mit zwei Kernen trägt neben dem Hörfunk einen Sender, der in 720p zuspielt, mit den Qualitäten 720p und
  480p. Trag dafür unter Einstellungen → „Qualitäten für Video“ `720:3000` und `480:1200` ein.
- Die Vorgabe mit 1080p, 720p und 480p braucht bei einer Zuspielung in 1080p mehr als die zwei Kerne des Messservers.
  Als Schätzung aus der Messung gelten zwei freie Kerne je Sender; miss es auf dem eigenen Server nach.
- Gerät das Bild ins Stocken, steht im Protokoll der Annahme (`docker logs radio-platform-video-ingest-1`), dass ffmpeg
  Bilder verwirft. Fällt die Kodierung hinter die Echtzeit zurück, meldet die Annahme
  `reader is too slow, discarding … frames`; hält das an, trennt sie die Kodierung und startet sie neu, und die
  Zuschauer bekommen rund 30 Sekunden keine neuen Segmente. Abhilfe in dieser Reihenfolge: weniger oder kleinere
  Qualitäten, `video.preset` auf `superfast`, `video.max_fps` senken, ein Server mit mehr Kernen.
- Die Last hängt am Bild: viel Bewegung und hohe Bildraten kosten mehr. Die Zahl der Zuschauer ändert sie nicht, denn
  kodiert wird einmal je Sender.

Prüfen nach dem Ausrollen:

```sh
docker ps --filter name=radio-platform-video-ingest
docker logs --tail 20 radio-platform-video-ingest-1
grep -c '^INTERNAL_TOKEN_VIDEO=.' .env
docker exec radio-platform-video-ingest-1 ls /video
```

Die erste Zeile zeigt den Container mit „Up … (healthy)“, die zweite die Zeilen „[RTMP] started“ und „[SRT] started“,
die dritte muss 1 ausgeben, die vierte zeigt einen Ordner je Sender, der gerade Bild schickt. Sendet ein Sender,
steht im Protokoll „Kodierung startet (Bildhöhe …, Qualitäten: …)“. Steht im Protokoll „failed to authenticate: server replied with code 401“, passt der
Schlüssel nicht; bei „code 503“ hat die Datenbank zu lange gebraucht.

## Wie lange Daten bleiben

Der Worker räumt einmal am Tag auf. Die Fristen stehen in der Oberfläche unter Einstellungen, „Aufbewahrung“; hier die
Vorgaben. Was gelöscht wurde, steht als eine Zeile im Log des Dienstes `worker`.

| Daten | Einstellung | Vorgabe |
|---|---|---|
| IP-Adressen abgelehnter Anmeldungen der Zuspielung | `retention.source_address_days` | 7 Tage |
| Ablehnungen, Störungen und Titelmeldungen der Zuspielung | `retention.source_event_days` | 90 Tage |
| Verbindungen und Stille der Zuspielung, daraus rechnet die Sendemeldung die Sendezeit | `retention.source_state_days` | 200 Tage |
| Gespielte Titel | `retention.track_play_days` | 760 Tage |
| Einzelne Verbindungen der Hörer, ohne IP-Adresse | `retention.connection_days` | 90 Tage |
| Sitzungen der Hörer | `retention.session_months` | 25 Monate |
| Sitzungen der Zuschauer von Video | `retention.session_months` | 25 Monate |
| Mitschnitt des Programms | im Reiter „Mitschnitt“ des Senders, sonst `recording.default_days` | 42 Tage |
| Protokoll der Oberfläche | `retention.audit_days` | 730 Tage |
| Verschickte Alarme | `retention.alert_days` | 365 Tage |
| Abgelaufene Links zum Zurücksetzen des Passworts | `retention.password_reset_days` | 7 Tage |
| Abgelaufene Anmeldelinks | `retention.login_link_days` | 7 Tage |
| Abgelaufene und angenommene Einladungen | `retention.invitation_days` | 30 Tage |
| Abgelaufene Links aus Monatsmails mit der Adresse des Empfängers | `retention.report_mail_link_days` | 30 Tage |
| Gefundene Cover | `retention.cover_days` | 180 Tage |
| Gescheiterte Hintergrundaufgaben | `retention.failed_message_days` | 30 Tage |

Empfänger der Mediadaten bleiben, bis der Sender sie entfernt. Eine abgemeldete Adresse bleibt als gesperrt stehen, damit
sie niemand wieder einträgt.

Stundenwerte der Statistik und abgeschlossene Mediadaten bleiben; sie enthalten keine einzelnen Hörer. Die Dateien des
Zugriffsprotokolls entfernt `logrotate` nach `LOG_RETENTION_DAYS`.

## Zugriffsprotokoll für die Statistik

- Traefik schreibt je Hörerverbindung eine JSON-Zeile nach `/logs/access.log` (Volume `traefik-logs`), beim Ende der
  Verbindung. Die Oberfläche steht nicht darin; von den Kopfzeilen bleiben nur User-Agent und Referer.
- `logrotate` dreht die Datei alle `LOG_ROTATE_INTERVAL` Sekunden und entfernt gedrehte Dateien nach
  `LOG_RETENTION_DAYS` Tagen. Nur diese Dateien enthalten IP-Adressen; control speichert keine.
- Von der Webseite, über die jemand hört, speichert control nur den Namen, etwa `beispiel.de`. Der Player nennt ihn
  beim Start im Parameter `site`; fehlt die Angabe, gilt der Referer. Pfad und Parameter der Seite verwirft control
  beim Lesen der Zeile. Der Name bleibt so lange wie die Verbindung und die Sitzung, siehe „Wie lange Daten bleiben“.
- `vector` liefert jede Zeile an control (`INGEST_TOKEN`). Antwortet control nicht, puffert Vector bis
  `VECTOR_BUFFER_MAX_BYTES` im Volume `vector-data` und liefert nach. Das gilt auch, wenn control die Lieferung wegen
  eines falschen Tokens oder zu vieler Zeilen ablehnt. User-Agent, Referer und Pfad kürzt Vector auf
  `VECTOR_MAX_FIELD_LENGTH` Zeichen; Zeilen, die control trotzdem nicht lesen kann, überspringt es und nennt ihre Zahl im
  Log. Prüfen: `docker compose logs vector` und `docker compose logs control`.
- Der Leitstand zeigt Betreibern unter „Hörerdaten“, wann jeder Knoten zuletzt geliefert hat. Geht ein Hörer und kommt
  danach `alerts.ingest_silence_minutes` lang keine Zeile an, bekommen alle Betreiber eine Mail. Langes Schweigen allein
  löst nichts aus, denn eine Zeile entsteht erst am Ende einer Verbindung.
- Scheitert die Verarbeitung einer Lieferung nach allen Wiederholungen, bleibt sie `stats.failed_batch_days` Tage liegen.
  Bis dahin startet der Leitstand einen neuen Versuch, danach löscht die Plattform die Rohzeilen samt Adressen.
- Test: `bash vector/tests/vector.test.sh` (Lieferung mit Ablehnung und Annahme, Kürzen, Drehen, Aufbewahrung).
- control nimmt die Zeilen unter `/api/ingest/access-log` an, der Worker macht daraus Verbindungen und löscht die
  Rohzeilen samt Adressen. Gezählt wird ohne Bots, Rechenzentren und eigene Prüfadressen; die Muster dafür stehen in
  den Einstellungen unter „Statistik“.
- Player, Gerät und Verbreitungsweg ordnet der Worker beim Eintreffen eines Abrufs zu. Geänderte Muster gelten für neue
  Abrufe, gespeicherte Sitzungen behalten ihre Zuordnung. Einen Sprung in Diagrammen nach einer Änderung (oder nach
  einem Update mit neuen Mustern) liest du deshalb am besten zusammen mit ihrem Datum. Bot-Muster und Netzbetreiber
  wendet eine neue Fassung der Mediadaten auf den ganzen Monat an.
- Wer als derselbe Hörer zählt, bestimmen Internetanschluss und Player. Bei IPv6 zählt das Netz des Anschlusses
  (`stats.ipv6_prefix_bits`, Vorgabe 64), weil Geräte den Rest der Adresse regelmäßig wechseln. Die Regel steht je Monat
  fest: Eine Änderung gilt ab dem nächsten Monat, und Monate von vor dieser Regel zählen weiter die ganze Adresse. Die
  Mediadaten nennen die Regel ihres Monats.
- Icecast führt daneben ein eigenes Zugriffsprotokoll im Volume `icecast-logs`, das der Fehlersuche dient. Icecast
  dreht die Datei ab `ICECAST_LOG_SIZE_KB` (Vorgabe 100 MB) und behält genau eine ältere Datei (`access.log.old`): Das
  Protokoll belegt höchstens die doppelte Größe. Mit `ICECAST_LOG_ARCHIVE=1` bekommt jede gedrehte Datei einen
  Zeitstempel und bleibt liegen, bis du sie entfernst.
- Region und Netzbetreiber kommen aus DB-IP Lite im Volume `geoip`. `migrate` lädt die Datenbanken, der Worker prüft
  täglich auf neue. Von Hand: `docker compose exec control php bin/console app:geoip:update --force`. Fehlen sie,
  bleiben Region und Netzbetreiber leer, gezählt wird trotzdem.
