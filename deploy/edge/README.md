# Edge-Server: Einrichten, Betrieb, Fehlersuche

Ein Edge-Server reicht die Streams des Origin an Hörer weiter. Der Verteiler schickt Hörer dorthin, sobald Edge-Server
bereitstehen; ohne sie hören alle am Origin. Der Dienst `eas` auf dem Origin legt Edge-Server je nach Auslastung bei
Hetzner an und baut sie wieder ab. Von Hand richtest du nur den Origin ein.

## Kurz erklärt

In der Oberfläche unter „Edge-Server“ legst du eine Gruppe an: Standort, Servertyp, Bandbreite je Server und die Grenzen,
ab denen ein Server dazukommt oder geht. `eas` vergleicht alle paar Sekunden die gemessene Bandbreite jeder Gruppe mit
diesen Grenzen. Wird es eng, bestellt er einen Server, trägt dessen Namen im DNS ein und wartet, bis der Server Streams
weiterreicht. Bei wenig Last nimmt er einen Server aus der Verteilung, lässt die Hörer dort zu Ende hören und löscht ihn.

Jeder Edge-Server kostet bei Hetzner Geld, solange er existiert. Die Zahl der Server begrenzt du je Gruppe mit
„Server höchstens“.

## Was auf einem Edge-Server läuft

| Dienst | Aufgabe |
|---|---|
| `traefik` | nimmt Hörer auf den Ports 80 und 443 an, liefert das Zertifikat aus und holt die Streams beim Origin ab |
| `icecast` | hält je Stream eine Verbindung zum Origin und verteilt sie an die Hörer |
| `hls-cache` | hält die Segmente von HLS bereit: prüft den signierten Link jedes Abrufs und holt ein Segment einmal am Origin |
| `nss` | misst Bandbreite und Hörerzahl; `eas` fragt die Werte über Port 443 ab |
| `vector` | schickt das Zugriffsprotokoll an control, damit die Hörer in der Statistik stehen |
| `logrotate` | dreht das Zugriffsprotokoll |

Der Server kennt drei Geheimnisse, die nur für ihn gelten: ein Token für control, ein Passwort für den Abruf der Streams
am Origin und das Kennwort, mit dem `eas` die Messwerte abfragt. Beim Abbau widerruft `eas` Token und Passwort.

## HLS auf den Edge-Servern

Sender mit HLS liefern ihre Wiedergabelisten am Origin aus. Darin steht je Segment ein Link auf einen Edge-Server mit
freier Bandbreite; der Link trägt eine Frist und eine Signatur. `hls-cache` prüft beides mit demselben Schlüssel wie der
Verteiler am Origin (`HLS_SIGNING_KEY`; `deploy.sh` erzeugt ihn, und Edge-Server bekommen ihn mit ihren Einstellungen
von control). Ein Segment holt der Server einmal am Origin, auch wenn es viele Hörer gleichzeitig abrufen, und hält es
so lange bereit, wie der Origin es nennt.

| Antwort | Bedeutung |
|---|---|
| 403 „Der Link ist abgelaufen. …“ | Die Frist ist vorbei. Player laden die Wiedergabeliste neu und bekommen frische Links. |
| 403 „Der Link ist ungültig. …“ | Signatur, Frist oder Pfad passen nicht zusammen, etwa nach einem neuen Schlüssel am Origin. |
| 404 „HLS ist auf diesem Server nicht eingerichtet. …“ | Der Server hat keinen Schlüssel. Er kommt beim nächsten Start mit den Einstellungen von control, sobald `HLS_SIGNING_KEY` in der `.env` des Origin steht. |

Nach einem neuen `HLS_SIGNING_KEY` am Origin gelten die Links erst wieder, wenn die Edge-Server neu gestartet sind
(`sh /opt/edge/setup.sh start`) oder durch neue ersetzt wurden.

Segmente mit Bild (Video) laufen über denselben Speicher: Der Link beginnt mit `/video/`, das Segment endet auf
`.ts`, und Prüfung, Antworten und Haltedauer sind dieselben. Bild braucht deutlich mehr Platz als Ton: Ein Sender mit
720p und 480p belegt bei den Vorgaben etwa 60 MB, solange Zuschauer ihn abrufen. Reicht `HLS_CACHE_MAX_MB` nicht für
alle Sender, weichen zuerst die Segmente, die am längsten niemand abgerufen hat; für mehrere Sender mit Bild lohnt ein
größerer Wert samt `HLS_CACHE_TMPFS_MB`.

## Einrichten auf dem Origin

1. **Domain wählen**, unter der die Edge-Server ihre Namen bekommen, etwa `edge.radio.example`. Sie liegt in einer Zone
   bei Cloudflare.
2. **Zertifikat für die Domain.** Traefik holt ein Zertifikat für `*.edge.radio.example` über den DNS-Zugang aus
   `traefik.env` (derselbe wie für die Adressen der Sender, siehe `deploy/origin/README.md`, Abschnitt „Adressen je
   Sender“). Ohne diesen Zugang gibt es kein Zertifikat, und die Oberfläche zeigt das unter „Edge-Server“ an.
3. **Zugänge anlegen:**
   - Hetzner Cloud: ein eigenes Projekt, darin ein API-Token mit Lese- und Schreibrecht.
   - Cloudflare: ein Token mit dem Recht „DNS bearbeiten“ für die Zone, dazu die Kennung der Zone.
4. **`.env` des Origin ergänzen:**

   ```bash
   EDGE_DOMAIN=edge.radio.example
   INTERNAL_TOKEN_EAS=…        # openssl rand -hex 24
   EAS_NSS_TOKEN=…             # openssl rand -hex 24
   HCLOUD_TOKEN=…
   CLOUDFLARE_API_TOKEN=…
   CLOUDFLARE_ZONE_ID=…
   ```

   Die Geheimnisse gehören zusätzlich in den Tresor. Alle weiteren Einstellungen mit Vorgabe und Grenzen stehen in
   `deploy/origin/.env.example` im Abschnitt „Edge-Server“.
5. **Ausrollen:** `./deploy.sh deploy <version>`. Mit `EDGE_DOMAIN` starten zusätzlich `consul` (Stand der Server),
   `eas` und `edge-certificate` (legt das Zertifikat für control ab). Das Skript prüft die Einstellungen vorher und nennt
   bei einem Fehler den Wert und den nächsten Schritt.
6. **Gruppe anlegen** in der Oberfläche unter „Edge-Server“. Mit „Server mindestens“ ab 1 bestellt `eas` sofort einen
   Server.

Ein leeres `EDGE_DOMAIN` schaltet alles wieder ab: Die drei Dienste entfallen beim nächsten Ausrollen, der Verteiler
schickt alle Hörer zum Origin. Vorhandene Server löschst du vorher, indem du in jeder Gruppe „Server mindestens“ und
„Server höchstens“ auf 0 setzt und wartest, bis die Liste leer ist.

## So startet ein Server

1. `eas` lässt control Token und Passwort für den neuen Namen ausstellen und bestellt den Server bei Hetzner. Die
   Startdaten (cloud-init) enthalten die Adresse von control, die drei Geheimnisse und den Namen.
2. Der Server installiert Docker, holt bei control das Paket mit `compose.yaml`, `setup.sh` und den Vorlagen und führt
   `setup.sh start` aus: Einstellungen und Zertifikat holen, Passwörter für Icecast erzeugen, Dienste starten.
3. `setup.sh firewall` schließt alle Ports außer 80 und 443.
4. `eas` trägt den Namen im DNS ein. Sobald `nss` Messwerte liefert, gilt der Server als bereit und danach als aktiv.
   Consul fragt zusätzlich die Prüfadresse `https://<name>.<EDGE_DOMAIN>/healthz` ab.

Die Abbilder von Icecast und `nss` nimmt ein Server in der Version, die der Origin bei seinem Start hatte. Er behält sie,
bis `eas` ihn abbaut. Nach einem Ausrollen des Origin laufen neue Server mit der neuen Version, bestehende mit der alten.

## Hörerzahlen in der Live-Ansicht

Jeder Edge-Server meldet neben Bandbreite und Gesamtzahl die Hörer je Stream. `eas` gibt die Zahlen alle
`EAS_REPORT_SECONDS` an control weiter. Die Live-Ansicht zeigt je Stream die Hörer am Origin plus die Hörer an allen
Edge-Servern. Am Origin zählt Icecast jeden Edge-Server, der einen Stream abholt, als einen Hörer; diese Abrufe zieht
control ab. Mit `RELAY_ON_DEMAND=1` holt ein Server einen Stream erst mit dem ersten Hörer ab, dann zählt der Abruf
auch erst ab diesem Moment.

Meldet `eas` länger als „Stille von eas bis zur Warnung“ (Einstellungen, Vorgabe 90 Sekunden) nichts, zeigt die
Live-Ansicht die Zahl des Origin allein, bis wieder ein Bericht kommt. Die Statistik ist davon unabhängig: Sie
entsteht aus den Zugriffsprotokollen, die jeder Edge-Server selbst an control schickt.

## Wenn ein Server geht

Braucht eine Gruppe weniger Server, bekommt einer keine neuen Hörer mehr und läuft aus, bis weniger Hörer verbunden
sind als „Hörer, ab denen ein auslaufender Server geht“ (Einstellungen), spätestens nach der „Höchstdauer des
Auslaufens“. Dann bittet `eas` den Server, seine Hörer zu trennen, wartet `EAS_RETIRE_FLUSH_SECONDS` (`.env` des
Origin, Vorgabe 20, 0 bis 600; 0 löscht ohne Trennen) und löscht ihn. Die Player verbinden sich neu und landen über den Verteiler auf einem anderen Server; die Statistik führt
das als eine Sitzung weiter.

Das Trennen hat einen Grund: Icecast schreibt eine Verbindung erst an ihrem Ende ins Zugriffsprotokoll. Ein Server,
der mit verbundenen Hörern gelöscht würde, nähme deren Hörzeit mit. Von Hand geht derselbe Schritt auf dem Server mit
`sh /opt/edge/setup.sh retire`, etwa vor Wartungsarbeiten an einem einzelnen Server. Der Server holt die Streams
danach von selbst wieder ab.

## Wohin der Verteiler Hörer schickt

Der Verteiler fragt Consul alle `BALANCER_EDGE_REFRESH_SECONDS` (Vorgabe 5) nach den Edge-Servern. Einen Hörer schickt
er zu einem Edge-Server, wenn alle vier Punkte gelten:

1. Der Stream steht in der Oberfläche auf „Zum nächsten freien Server weiterleiten“. Streams, die der Verteiler
   selbst durchleitet, bleiben bei ihm.
2. Der Server ist aktiv. Server im Aufbau und im Abbau bekommen keine neuen Hörer.
3. Die Prüfung von Consul gelingt, und es liegt eine aktuelle Messung der Bandbreite vor.
4. Mehr als `BALANCER_EDGE_MIN_FREE_PERCENT` (Vorgabe 5) der Bandbreite des Servers sind frei.

Unter mehreren passenden Servern wählt der Verteiler zufällig, gewichtet nach freier Bandbreite: Ein Server mit
900 Mbit/s frei bekommt neunmal so viele neue Hörer wie einer mit 100 Mbit/s. Passt kein Server, hört der Hörer am
Origin. Antwortet Consul nicht, gilt der letzte Stand noch `BALANCER_EDGE_POOL_MAX_AGE_SECONDS` (Vorgabe 60) weiter;
danach gehen neue Hörer zum Origin, bis Consul wieder antwortet.

## Einstellungen für alle Edge-Server

`EDGE_ENV` in der `.env` des Origin nimmt weitere Einstellungen als `NAME=wert`, durch Komma getrennt. Sie gelten für
Server, die danach starten.

| Name | Vorgabe | Wirkung |
|---|---|---|
| `ICECAST_MAX_CLIENTS` | 20000 | Hörer je Server, ab denen Icecast weitere ablehnt |
| `RELAY_UPDATE_SECONDS` | 15 | Abstand, in dem der Server die Liste der Streams liest und abgebrochene Verbindungen zum Origin neu aufbaut |
| `RELAY_ON_DEMAND` | 0 | 1: ein Stream läuft erst mit dem ersten Hörer; spart Bandbreite, der erste Hörer wartet kurz |
| `EDGE_SSH_PORT` | leer | Port, den die Firewall für SSH öffnet; leer lässt SSH geschlossen |
| `EDGE_HSTS_SECONDS` | 31536000 | Dauer, für die Browser den Server nur über HTTPS ansprechen |
| `LOG_RETENTION_DAYS` | 2 | Tage, die das Zugriffsprotokoll auf dem Server bleibt |
| `NSS_INTERVAL_MS` | 1000 | Abstand zwischen zwei Messungen |
| `NSS_MAX_MOUNTS` | 500 | Zahl der Streams, deren Hörer der Server einzeln meldet (1 bis 5000); die Gesamtzahl zählt immer alle |
| `ICECAST_BURST_SIZE`, `ICECAST_QUEUE_SIZE` | 131072, 524288 | Puffer je Hörer in Bytes |
| `HLS_CACHE_MAX_MB` | 256 | Platz für HLS-Segmente im Arbeitsspeicher (16 bis 1048576); ein Sender mit drei Qualitäten Hörfunk belegt etwa 2 MB, ein Sender mit Bild in 720p und 480p etwa 60 MB. `HLS_CACHE_TMPFS_MB` (Vorgabe 320) muss etwas größer sein |
| `HLS_CACHE_INACTIVE_SECONDS` | 120 | Sekunden, nach denen ein nicht mehr abgerufenes Segment weicht (10 bis 86400) |
| `HLS_CACHE_LOCK_SECONDS` | 5 | Sekunden, die gleichzeitige Abrufe desselben Segments auf den ersten warten (1 bis 60) |
| `HLS_CACHE_UPSTREAM_TIMEOUT_SECONDS` | 10 | Sekunden Wartezeit auf den Origin (1 bis 120) |

Alle Namen mit Vorgabe stehen in `compose.yaml` in diesem Ordner. Namen, die die Plattform je Server selbst vergibt
(`EDGE_TOKEN`, `RELAY_PASSWORD`, `ORIGIN_URL` und weitere), lehnt `deploy.sh` in `EDGE_ENV` ab.

Eigene Abbilder, etwa aus einem Spiegel, setzt du mit `EDGE_ICECAST_IMAGE` und `EDGE_NSS_IMAGE`.

## Zertifikat

Der Dienst `edge-certificate` auf dem Origin liest das Zertifikat für `*.<EDGE_DOMAIN>` aus der Ablage von Traefik und
legt es für control ab. Er prüft im Abstand von `EDGE_CERTIFICATE_INTERVAL_SECONDS` (Vorgabe 3600), ob Traefik es
erneuert hat. Jeder Edge-Server holt es einmal am Tag neu (`edge-refresh.timer`); Traefik dort übernimmt ein neues
Zertifikat im laufenden Betrieb.

Die Oberfläche zeigt unter „Edge-Server“ einen Hinweis, wenn das Zertifikat fehlt, sich nicht lesen lässt, abgelaufen
ist oder in weniger als `edges.certificate_warn_days` Tagen abläuft (Einstellung in der Oberfläche, Vorgabe 14).

## Wenn der Origin ausfällt

Der Edge-Server bleibt in Betrieb und meldet weiter Messwerte. Seine Hörer verlieren die Verbindung, weil kein Programm
mehr ankommt; Player verbinden sich neu und landen über den Verteiler wieder bei einem Server mit Programm. Sobald der
Origin wieder sendet, baut der Edge-Server die Verbindung innerhalb von `RELAY_UPDATE_SECONDS` neu auf.
`deploy/edge/tests/edge.sh` prüft diesen Ablauf.

## Fehlersuche

SSH ist auf Edge-Servern in der Vorgabe geschlossen. Für die Fehlersuche trägst du einen SSH-Schlüssel aus dem
Hetzner-Projekt in `EAS_HCLOUD_SSH_KEYS` und `EDGE_SSH_PORT=22` in `EDGE_ENV` ein; beides gilt für Server, die danach
starten. Ohne SSH hilft die Konsole im Hetzner-Portal.

| Zeichen | Ursache | Nächster Schritt |
|---|---|---|
| Server bleibt in der Oberfläche auf „wird eingerichtet“ | Paket oder Zertifikat ließ sich nicht holen | auf dem Server `/var/log/cloud-init-output.log` lesen; die Meldung von `setup.sh` nennt Adresse und Statuscode |
| „Zertifikat fehlt“ unter „Edge-Server“ | Traefik hat noch keines für `*.<EDGE_DOMAIN>` | DNS-Zugang in `traefik.env` prüfen, `./deploy.sh logs traefik` lesen |
| Server wird nach einiger Zeit ersetzt | `nss` liefert keine Messwerte mehr | auf dem Server `sh /opt/edge/setup.sh status` |
| Server ist aktiv, bekommt aber keine Hörer | Prüfung von Consul scheitert, Messung fehlt oder Bandbreite ist ausgeschöpft | `https://<name>.<EDGE_DOMAIN>/healthz` aufrufen; Auslastung unter „Edge-Server“ ansehen |
| Anlegen scheitert mit einer Meldung von Hetzner | Grenze des Projekts erreicht oder Standort ausverkauft | die Meldung steht unter „Edge-Server“ bei den Störungen; Grenze bei Hetzner erhöhen oder Standort und Servertyp der Gruppe ändern |
| Hörer am Edge-Server bekommen 404 | Stream ist am Origin aus, oder der Server hat die Liste noch nicht gelesen | Stream in der Oberfläche prüfen, `RELAY_UPDATE_SECONDS` abwarten |

Befehle auf dem Server:

```bash
sh /opt/edge/setup.sh status            # Stand der Dienste
sh /opt/edge/setup.sh stats             # Messwerte, wie eas sie liest
sh /opt/edge/setup.sh retire            # alle Hörer trennen, wie eas vor dem Entfernen
sh /opt/edge/setup.sh refresh           # Zertifikat neu holen
sh /opt/edge/setup.sh firewall --print  # Regeln der Firewall zeigen
```

`stats` antwortet mit einer Zeile JSON: gesendete und empfangene Bandbreite, Hörerzahl und Hörer je Stream. Bei einem
Fehler nennt der Befehl die Ursache, etwa einen Messdienst, der nicht läuft.

## Prüfungen

- `deploy/edge/tests/edge.sh`: ein Edge-Server als Container gegen den Gesamtlauf des Origin, mit Ausfall des Origin.
- `deploy/edge/tests/cache.sh`: der Zwischenspeicher für HLS gegen einen nachgestellten Origin: ein Abruf am Origin
  für viele gleichzeitige Hörer, abgelaufene und gefälschte Links, dieselben Prüfwerte wie im Test des Verteilers.
- `deploy/edge/tests/scale.sh`: Lasttest mit drei Edge-Servern, echtem Consul und einer Attrappe der Hetzner-API;
  Ablauf und der Lauf in der Hetzner Cloud stehen in `deploy/edge/tests/scale.md`.
- `deploy/edge/tests/video.sh`: Video über zwei Edge-Server mit Testbild und Zuschauern aus dem Lastgenerator;
  Ablauf in `deploy/edge/tests/scale.md`.
- `deploy/origin/tests/traefik.test.sh`: die Wege für Edge-Server am Origin (Abruf mit Passwort, Liste der Streams,
  Rückfall für Namen abgebauter Server).
- `deploy/origin/tests/deploy.test.sh` und `compose.test.sh`: Einstellungen, Start und Härtung der Dienste am Origin.
- `control/tests/Edges/`: Zugangsdaten, Zertifikat, Paket und Einstellungen in control.
