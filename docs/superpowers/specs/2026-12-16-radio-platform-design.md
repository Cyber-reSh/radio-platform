# Radio-Plattform auf Basis von GRoSP – Entwurf

Stand: 16.12.2026 · Arbeitstitel `radio-platform` · Bauweg 1 (vom Betreiber gewählt)

## Kurz erklärt

Lokale Radiosender wie wismar.fm, Visador Radio und Radio Lübeck senden ihr Programm an diese Plattform. Die
Plattform nimmt das Signal so an, wie die Sender es heute schon verschicken (Icecast- oder Shoutcast-Protokoll),
wandelt es in AAC und MP3 um und liefert es an die Hörer aus. Jede Hörsitzung wird einzeln erfasst. Daraus
entstehen Statistiken für die Sender und Mediadaten für Werbekunden. Eine Weboberfläche dient zur Verwaltung. Wächst
die Zahl der Hörer, startet die Plattform zusätzliche Auslieferungsserver und baut sie wieder ab, sobald die Last
sinkt. Diese Technik stammt aus GRoSP von peaceman. Video folgt in einer späteren Phase auf derselben Grundlage.

## Anlass und Zweck

- bright color will eine eigene Streaming-Plattform für mehrere Sender, Grundlage sind die grosp-Repos von peaceman.
- Audio ist wichtiger als Video. Video kommt später dazu.
- Die Statistiken lesen die Sender selbst und deren Werbekunden. Sie dienen als Mediadaten für die Vermarktung,
  deshalb müssen die Zahlen genau, nachvollziehbar und schwer zu schönen sein.
- Betrieb in Docker. Ansible aus GRoSP fällt weg.

## Ziele

1. Ein Sender verbindet sein bestehendes Sendeprogramm (LibreTime, RadioBOSS, mAirList und Ähnliche) mit der
   Plattform und ändert dafür nur Server, Port und Zugangsdaten.
2. Hörer bekommen je Sender mehrere Streams: AAC in zwei Stufen und MP3 für ältere Geräte und Smart Speaker.
3. Jede Hörsitzung ist mit Beginn, Ende, Region, Player und Verbreitungsweg erfasst. Sender und Werbekunden
   sehen daraus Kennzahlen und Mediadaten.
4. Die Sender verwalten ihre Streams, ihr Team und ihre Freigaben selbst in der Weboberfläche.
5. Die Auslieferung wächst mit der Last über Edge-Server, die sich selbst starten und abbauen (Phase 2).
6. Video-Livestreams laufen später über dieselben Edge-Server (Phase 3).

## Nicht-Ziele (vorerst)

- Ausspielung, AutoDJ und Musikarchiv: Die Sender behalten ihre eigene Sendesoftware.
- Werbeeinblendung in den Stream.
- Abrechnung und Anbindung an das Kundenpanel (FossBilling). Das bleibt eine spätere Erweiterung.
- Eigene Apps.
- Ein Shoutcast-DNAS-Server auf der Plattform. Shoutcast-Quellen und Shoutcast-Player werden trotzdem bedient
  (siehe „Annahme“ und „Weitergabe“).

## Anti-Ziele (das wäre ein Fehlschlag, auch wenn es technisch läuft)

- Die Statistik bremst oder blockiert das Hören. Fällt die Statistik aus, laufen die Streams weiter.
- Zahlen, die einer Prüfung durch Werbekunden nicht standhalten: Bots, Monitoring-Abrufe und Wiederverbindungen
  zählen als Hörer.
- Gespeicherte IP-Adressen der Hörer.
- Hörer verlieren beim Umzug eines Senders ihre gewohnte Adresse.

## Bestand

### Die Sender heute

| Sender | Heute | Folge für die Plattform |
|---|---|---|
| wismar.fm | LibreTime | LibreTime bekommt die Plattform als weitere Ausgabe |
| Visador Radio | RadioBOSS sendet 128 kbps MP3 an einen eigenen Icecast (`listen.visador-radio.de:8040/visador.mp3`) | Altadresse mit Port 8040 muss weiter funktionieren |
| Radio Lübeck | 192 kbps MP3 über den Fremdanbieter derstream.net | Übergang per Abholung des bestehenden Streams möglich |

### GRoSP (peaceman, Stand 2020)

| Repo | Inhalt | Verwendung |
|---|---|---|
| `grosp-eas` | Edge Auto Scaler in Rust: Knotengruppen, Zustandsmaschine je Knoten (Initializing → Provisioning → Ready → Active → Draining → De-Provisioned), Hetzner Cloud, DNS über Hetzner oder Cloudflare, Knotengruppen aus Datei oder Consul-KV | wird übernommen und modernisiert (Phase 2) |
| `grosp-nss` | Node Stats Service: Bandbreite des Knotens als gRPC-Stream | wird übernommen (Phase 2) |
| `grosp-bps` | Balancing Playlist Spreader: schreibt m3u8 um, verteilt Segmente auf Edges aus Consul, signiert Links | wird zum Verteiler für Audio umgebaut (Phase 1), HLS-Teil bleibt für Video (Phase 3) |
| `grosp-edge-node-ansible` | Edge als nginx-Cache mit HMAC-Prüfung, Anmeldung bei Consul | Aufbau wird übernommen, Ansible durch cloud-init mit Docker Compose ersetzt |
| `ansible-grosp`, `grosp-test-hcloud` | Ansible-Rollen und Testumgebung (nginx-rtmp-Ingest mit JWT-Streamkey, livego, Consul, Prometheus, ELK) | dient nur als Vorlage, besonders der RTMP-Ingest für Phase 3 |

Der Rust-Code nutzt Abhängigkeiten von 2020 (tokio 0.2, tonic 0.3, act-zero 0.3) und muss auf aktuelle Versionen.

## Rahmenbedingungen

- **Docker:** Jeder Dienst läuft als Container, Hosts mit Docker Compose, Edges per cloud-init.
- **Regeln des Betreibers** gelten für den ganzen Code: englische Bezeichner und Adressen, deutsche Oberfläche
  mit echten Umlauten, verständliche Fehlermeldungen, alle Schwellen und Listen als Einstellungen mit Vorgabe,
  Ersteinrichtung mit Einrichtungscode, Spam-Hinweis bei jeder Mail-Ankündigung samt Wächter-Test, Versionen
  vergibt die CI (Vorlage `release.yml` und `bin/next-version` aus lobecaOS).
- **Lizenz von GRoSP:** Die Repos haben keine Lizenzdatei. Die Nutzung ist am 16.12.2026 mit peaceman geklärt,
  der Code darf übernommen werden.
- **FDK-AAC:** HE-AAC gibt es frei nur über Fraunhofer FDK-AAC. Das Liquidsoap-Image wird mit FDK-AAC selbst gebaut
  und nicht weitergegeben: Die Lizenz von FDK-AAC verträgt sich nicht mit der GPL von Liquidsoap. Das Dockerfile ist
  öffentlich; jeder Server baut das Image selbst aus dem Quelltext (Nachtrag vom 16.12.2026, siehe Plan zu Phase 1a).
- **DSGVO:** IP-Adressen werden nur im Moment der Verarbeitung genutzt (Region, Netzbetreiber, Hörer-Schlüssel) und
  nie gespeichert. Rohprotokolle auf den Servern werden nach einer einstellbaren Frist gelöscht.

## Bauwege

| Weg | Kurz | Vorteil | Nachteil |
|---|---|---|---|
| **1. Eigene Plattform auf GRoSP-Basis (gewählt)** | Icecast und Liquidsoap als Kern, eigene Weboberfläche, Statistik über die Zugriffsprotokolle von Icecast, EAS und NSS aus GRoSP | Statistik genau nach Bedarf der Mediadaten, alles nach den eigenen Regeln, Video passt in dieselbe Plattform | größter Bauumfang bis zum ersten Sender, alter Rust-Code muss erneuert werden |
| 2. AzuraCast-Fork mit Tabler-UI | AzuraCast übernehmen, Oberfläche nach einem eigenen Tabler-Entwurf | Streams, Rollen und Grundberichte sofort vorhanden | AzuraCast zählt Hörer über regelmäßige Abfragen, für Mediadaten umzubauen; dauerhafte Arbeit am großen Fremdcode, AGPL-3.0 |
| 3. AzuraCast unverändert plus Statistikportal | AzuraCast für Streams, eigener Dienst für Messung und Mediadaten | wenig Pflege an AzuraCast | zwei Oberflächen, AzuraCast-Aussehen bleibt, GRoSP kaum genutzt |

Gewählt am 16.12.2026: Weg 1. Gründe: GRoSP als gewünschte Basis, sekundengenaue Sitzungen für die
Mediadaten, Video später auf derselben Plattform.

## Aufbau

```
 Sendeprogramm des Senders                      Hörer (Browser, App, radio.de, Alexa …)
 (LibreTime, RadioBOSS …)                                   │
        │ Icecast- oder Shoutcast-v1-Quelle                 │ https://stream.<domain>/<sender>/<stream>
        ▼                                                   ▼
 ┌──────────────┐  Mounts   ┌──────────────┐  Relay   ┌──────────────┐   302 auf Edge oder Origin
 │ encoder      │──────────▶│ Origin-      │─────────▶│ Edge-Server  │◀───────┐
 │ Liquidsoap   │           │ Icecast      │          │ Icecast      │        │
 │ je Sender    │           └──────┬───────┘          └──────┬───────┘   ┌────┴──────┐
 └──────┬───────┘                  │ access.log              │ access.log│ balancer  │
        │ Ereignisse               ▼                         ▼           │ (aus BPS) │
        │ (Quelle, Titel)   ┌──────────────────────────────────────┐     └────┬──────┘
        └──────────────────▶│ control: Weboberfläche, API,         │          │ Consul
                            │ Statistik, Mediadaten (PostgreSQL)   │◀── EAS, NSS (Phase 2)
                            └──────────────────────────────────────┘
```

### Annahme und Kodierung (`encoder`)

- Je Sender läuft ein Liquidsoap-Prozess. Er nimmt die Quelle über `input.harbor` an, mit Icecast-Protokoll und
  Shoutcast-v1-Protokoll (`icy=true`), mit eigenen Zugangsdaten je Sender.
- Alternativ holt Liquidsoap einen bestehenden Stream über `input.http` ab („Quelle abholen“). Das dient dem Übergang
  (Radio Lübeck über derstream.net) und Sendern, die ihr Sendeprogramm nicht umstellen können.
- Bricht die Quelle ab, spielt Liquidsoap nach einer einstellbaren Frist eine Ersatzdatei des Senders oder Stille.
  Die Hörer bleiben so verbunden.
- Ausgabe je Sender nach Stream-Vorlagen (Einstellung, Vorgabe): HE-AAC v2 48 kbps, AAC-LC 128 kbps, MP3 128 kbps,
  jeweils als Mount auf dem Origin-Icecast. Abtastrate und Kanäle kommen aus der Vorlage.
- **Durchleitung** (Entscheidung von Claude): Passt ein Stream in Format und Bitrate zur Quelle (etwa MP3 aus
  RadioBOSS), reicht Liquidsoap die Quelle unverändert durch. Jede Umwandlung von einem verlustbehafteten Format ins
  nächste kostet hörbar Qualität. Die Ersatzdatei liegt dafür im passenden Format vor. Sender dürfen zusätzlich eine
  höherwertige Quelle schicken (etwa MP3 320 kbps oder AAC 256 kbps), die Vorlagen nutzen dann diese.
- **Weitergabe:** Je Sender lassen sich zusätzliche Ausgaben an fremde Icecast- oder Shoutcast-Server einrichten
  (`output.icecast`, `output.shoutcast`), etwa für das Shoutcast-Verzeichnis oder für einen Parallelbetrieb.
- Liquidsoap meldet Ereignisse an `control`: Quelle verbunden oder getrennt, Titelwechsel (ICY-Metadaten).
- Die Konfiguration je Sender schreibt `control`. Ein kleiner Steuerdienst auf dem Origin erzeugt daraus die
  Liquidsoap-Skripte und startet die Prozesse neu. Die Web-Anwendung bekommt keinen Zugriff auf den Docker-Socket.

### Origin-Icecast

- Nimmt die Mounts von Liquidsoap an und liefert in Phase 1 alle Hörer selbst aus.
- In Phase 2 holen die Edge-Server die Mounts als Relay vom Origin.
- Schreibt ein Zugriffsprotokoll (`access.log`), das die Statistik nicht nutzt: Icecast 2.4.4 steht hinter Traefik,
  wertet `X-Forwarded-For` nicht aus und lässt die Parameter der Adresse weg (siehe „Rohquelle der Statistik“).

### Verteiler (`balancer`, aus `grosp-bps`)

- Alle öffentlichen Hörer-Adressen zeigen auf den Verteiler, von Anfang an. Kommen in Phase 2 Edges dazu, ändert sich
  für Hörer und Verzeichnisse keine Adresse.
- `GET /<station>/<stream>` antwortet mit 302 auf einen aktiven Edge der Knotengruppe (aus Consul), ohne aktive Edges
  auf den Origin.
- `GET /<station>/<stream>.m3u` und `.pls` liefern Playlists mit der Verteiler-Adresse.
- Parameter wie `?src=radiode` reicht der Verteiler an den Ziel-Server weiter. So steht der Verbreitungsweg im
  Zugriffsprotokoll (siehe Statistik).
- **Eigene Domains und Altadressen:** Je Sender lassen sich Hostnamen (CNAME, etwa `listen.visador-radio.de`), Ports
  (etwa 8040) und alte Pfade (etwa `/visador.mp3`) einem Stream zuordnen. Zuordnungen kommen aus `control` über
  Consul-KV.
- Je Stream einstellbar: Weiterleitung (302) oder Durchleitung durch den Verteiler, für alte Empfänger, die keiner
  Weiterleitung folgen.
- **Statusadressen** (Entscheidung von Claude, Phase 1a): Websites und Apps der Sender fragen heute oft
  `status-json.xsl`, `/7.html`, `/currentsong` oder `played.html` beim alten Server ab. Der Verteiler beantwortet diese
  Adressen je Sender im gewohnten Format, aus den Daten von `control`.
- **Umzugsliste je Sender** (Entscheidung von Claude): Vor dem Umzug sammelt `control` alle bisherigen Adressen des
  Senders (Website, Apps, radio.de, TuneIn, Alexa-Skill, Statusabfragen) und zeigt je Adresse, ob sie schon auf die
  Plattform zeigt. Adressen bei Fremdanbietern wie derstream.net bleiben nur mit deren Hilfe erhalten; sonst trägt der
  Sender die neuen Adressen bei den Verzeichnissen ein.

### Edge-Server, EAS und NSS (Phase 2)

- Ein Edge ist ein Hetzner-Cloud-Server, gestartet von EAS mit cloud-init. cloud-init installiert Docker und startet
  per Compose: Icecast als Relay aller Mounts, NSS, Consul-Agent, Vector, Node-Exporter.
- Der Edge meldet sich bei Consul als Dienst `edge` mit Knotengruppe und Zustand an, wie in GRoSP.
- EAS skaliert nach Bandbreite aus NSS. Knotengruppen (Kapazität je Knoten, Schwellen, Mindest- und Höchstzahl,
  Reserve) pflegt der Betreiber in `control`, `control` schreibt sie nach Consul-KV (`eas_node_groups`), EAS liest dort.
- Beim Abbau setzt EAS den Knoten auf „Draining“. Der Verteiler schickt keine neuen Hörer mehr hin.
  **Entscheidung von Claude:** Der Knoten fährt erst herunter, wenn seine Hörerzahl unter eine Schwelle fällt
  (`edges.drain_listener_threshold`, Vorgabe 3) oder die Höchstwartezeit abläuft (`edges.drain_max_duration`,
  Vorgabe 6 h). GRoSP wartete 60 Sekunden, das passt zu HLS-Segmenten. Icecast-Verbindungen dauern Stunden, und viele
  Browser-Player, Smart Speaker und Empfänger hören nach einem Abbruch auf. Die Zustandsmaschine von EAS bekommt dafür
  diese Bedingung. Die längere Laufzeit kostet etwas Serverzeit bei Hetzner.
- Nach dem Abbau zeigt der DNS-Name des Edge für eine Frist (`edges.dns_redirect_duration`, Vorgabe 24 h) auf den
  Verteiler. Player, die den alten Namen erneut anfragen, landen so auf einem aktiven Server. Die Statistik fügt
  Wiederverbindungen zu einer Sitzung zusammen.
- DNS der Edges über Cloudflare (Provider aus EAS). Zertifikat: Wildcard per DNS-01, die Edges holen es beim Start
  über einen geschützten Endpunkt.

### Steuerung und Weboberfläche (`control`)

- **Gestaltung (Entscheidung des Betreibers):** bright color Werkbank wie im Invoicer, hell und dunkel: Titel und Name
  in Anton-Versalien, gelber Hauptknopf, dunkles Menü in beiden Modi, oben das Band in den vier Farben, vor jedem
  Seitentitel ein rosa Quadrat. Grundlage sind der Skill `bright-color-design` (Ausprägung Werkbank) und die
  Farbwelt `werkbank` des Invoicers (`invoicer/frontend/src/style.css`, `skinschrift.ts`, Handbuch
  `docs/handbuch/01-05-darstellung.md`).
- **Technik (Entscheidung von Claude):** derselbe Aufbau wie im Invoicer, damit Design und Bausteine direkt
  übernommen werden können: Symfony 7.4 als Backend mit API, Vue 3 mit TypeScript und Vite als Oberfläche,
  PostgreSQL, Symfony Messenger als Warteschlange, Symfony Scheduler als Planer. In Phase 1a trägt PostgreSQL
  auch Cache, Sitzungen und Warteschlange; Valkey kommt erst dazu, wenn die Statistik in Phase 1b schnelle Zähler
  braucht (Entscheidung beim Bau am 16.12.2026: ein Dienst weniger im Betrieb, gleiche Funktion). Rechte über Rollen und
  Voter, jeder Datensatz eines Senders hängt am Sender.
- Bereiche: Betrieb (bright color), Sender (Team des Senders), Werbekunden (nur freigegebene Berichte).

### Video (Phase 3)

- Ingest per RTMP oder SRT mit JWT als Streamkey (Vorlage `nginx_rtmp_hls` aus `ansible-grosp`), HLS-Segmente,
  Edge-Cache mit HMAC-signierten Links (Vorlage `proxycache.conf.j2`), Playlist-Umschreiben aus `grosp-bps`.
- Dieselben Edges tragen Audio und Video. Audio als HLS kommt in dieser Phase mit, zusätzlich zu Icecast: HLS lässt sich gut zwischenspeichern, wechselt die Bitrate und übersteht Netzwechsel, hängt aber 10 bis 30 Sekunden hinterher und läuft auf vielen Smart Speakern und Empfängern nicht. Icecast bleibt deshalb der Hauptweg; Icecast selbst kann kein HLS, die Segmente schreibt Liquidsoap (`output.file.hls`).
- Video-Statistik aus den Segmentabrufen der Edges.

## Statistik und Mediadaten

### Rohquelle der Statistik (Entscheidung von Claude, 17.12.2026)

Gemessen mit Icecast 2.4.4 aus Debian trixie hinter Traefik:

- Icecast schreibt als Adresse des Hörers die von Traefik. `<x-forwarded-for>` mit der Adresse von Traefik ändert
  daran nichts; die Einstellung kennt erst eine spätere Fassung von Icecast.
- Icecast schreibt den Pfad ohne Parameter: aus `/test.mp3?src=radiode` wird `/test.mp3`. Der Verbreitungsweg ginge
  verloren.
- Traefik schreibt je Anfrage eine JSON-Zeile mit Adresse des Hörers, Pfad samt Parametern, Referer, User-Agent,
  Status, Bytes, Beginn und Dauer, auch für einen Stream, der Minuten läuft (Zeile beim Ende der Verbindung).

Die Statistik liest deshalb das Zugriffsprotokoll von Traefik. Jede Hörer-Adresse läuft über Traefik, auch die
Altports (etwa `:8040`): Traefik bekommt dafür je Altport einen Eingang, der Verteiler erfährt den ursprünglichen Port
aus `X-Forwarded-Port`. Weiterleitungen (302) des Verteilers zählen nicht als Verbindung; die Verbindung ist die
Anfrage an den Origin, die den Parameter `src` aus der Weiterleitung mitbringt. Bei Durchleitung ist es die Anfrage an
den Verteiler. In Phase 2 bekommen die Edges denselben Eingang.

### Datenweg

1. Traefik schreibt das Zugriffsprotokoll als JSON auf Origin und Edges; Kopfzeilen außer Referer und User-Agent
   fallen weg.
2. Vector liest die Datei, puffert auf der Platte und schickt die Zeilen mit einem Schlüssel je Knoten an
   `control` (`POST /api/ingest/access-log`). Ist `control` nicht erreichbar, wartet Vector und liefert nach. Das
   Hören läuft davon unberührt weiter.
3. `control` verarbeitet die Zeilen in der Warteschlange: Region und Netzbetreiber aus der IP (GeoIP-Datenbank),
   Hörer-Schlüssel, Player, Verbreitungsweg, Filter. Danach wird die IP verworfen.
4. Die laufende Hörerzahl für die Live-Ansicht fragt `control` über `status-json.xsl` ab (Abstand als Einstellung).
5. Titelwechsel aus Liquidsoap und der Sendeplan des Senders ordnen Sitzungen Titeln und Sendungen zu.

### Begriffe

| Begriff | Bedeutung | Einstellung (Vorgabe) |
|---|---|---|
| Verbindung | eine Zeile im Zugriffsprotokoll von Traefik mit Status 200 zu einem Stream: Beginn und Dauer aus der Zeile | – |
| Sitzung | Verbindungen desselben Hörers zum selben Sender mit Lücke bis zur Schwelle, zusammengefasst | `stats.session_merge_gap` (30 s) |
| gezählte Sitzung | Sitzung ab Mindestdauer; nur sie fließt in Mediadaten | `stats.min_session_duration` (60 s) |
| Hörer-Schlüssel | HMAC aus IP und User-Agent mit einem Schlüssel, der je Zeitraum wechselt und danach gelöscht wird | `stats.listener_key_period` (Kalendermonat) |
| Verbreitungsweg | aus Parameter `src`, Referer und User-Agent nach einer Musterliste, etwa Web-Player, App, radio.de, TuneIn, Alexa | `stats.platform_patterns` |
| Filter | Bots (User-Agent-Muster), Rechenzentrumsnetze (ASN-Liste), eigene Prüfadressen | `stats.bot_patterns`, `stats.excluded_asns`, `stats.excluded_networks` |

Folge des wechselnden Hörer-Schlüssels: Einzelne Hörer lassen sich innerhalb eines Zeitraums zählen, über die
Grenze hinweg absichtlich nicht.

**Zählregeln nur für den Betreiber** (Entscheidung von Claude): Mindestdauer, Zusammenfassung, Bot-Muster und
Ausschlusslisten ändert nur der Betreiber, jede Änderung steht im Audit. Sender bekommen keine eigenen Abweichungen.
So hält jede Zahl auch dann, wenn ein Werbekunde einen Sender verdächtigt. Eine Erkennung gekaufter Hörer aus
Privatanschlüssen (Auffälligkeiten im Muster) ist eine spätere Erweiterung.

### Kennzahlen

- Sitzungen, Hörstunden, durchschnittliche Hördauer
- einzelne Hörer je Tag, Woche und Monat
- gleichzeitige Hörer: Spitze, Durchschnitt je Viertelstunde, Verlauf
- Verteilung nach Stunde und Wochentag, Vergleich mit dem Vorzeitraum und dem Vorjahr
- Region (Land, Bundesland, Stadt), Verbreitungsweg, Player und Gerät, Stream und Format
- Kennzahlen je Sendung (aus dem Sendeplan) und Hörer je Titel

Alle Kennzahlen lassen sich nach Sender, Stream, Zeitraum und Verbreitungsweg filtern und als CSV ausgeben.

### Mediadaten

- Bericht je Sender und Zeitraum als Seite und als PDF mit Logo und Farbe des Senders.
- Jede Kennzahl im Bericht nennt ihre Definition (Mindestdauer, Filter), damit Werbekunden sie prüfen können.
- Freigabe an Werbekunden: als Konto mit Zugriff auf bestimmte Sender oder als Link mit Ablaufdatum.

### Abschluss von Zeiträumen (Entscheidung des Betreibers)

- Veröffentlichte Mediadaten bleiben fest. Ein Monat wird nach einer Frist abgeschlossen
  (`stats.period_close_delay`, Vorgabe 7 Tage). Bis dahin sind auch lange Sitzungen über die Monatsgrenze im
  Zugriffsprotokoll angekommen und nachgelieferte Daten von Vector verarbeitet.
- Eine Sitzung über eine Zeitraumgrenze zählt in jedem Zeitraum mit dem Anteil, der in ihn fällt.
- Beim Abschluss entsteht eine Fassung des Berichts mit dem Regelstand (Mindestdauer, Filter, Listen). Berichte und
  Freigaben zeigen immer eine solche Fassung.
- Daten, die nach dem Abschluss für einen geschlossenen Zeitraum eintreffen, werden gespeichert und gezählt, ändern
  die Fassung aber nicht. Der Betreiber kann eine neue Fassung erzeugen; sie ist als neu gekennzeichnet, die alte
  bleibt abrufbar.
- Die Sitzungen werden dafür ohne IP, aber mit allen Merkmalen aufbewahrt (Zeiten, Hörer-Schlüssel, Region, ASN,
  User-Agent, Verbreitungsweg, Stream), damit eine neue Fassung mit geänderten Regeln rechenbar ist.

### Definitionen (Entscheidung des Betreibers)

Die Plattform nutzt eigene Definitionen. Jeder Bericht erklärt sie (siehe „Begriffe“). Eine Messung nach der
ma IP Audio der agma ist kein Ziel.

### Titel und Sendungen (Entscheidung des Betreibers)

Phase 1b speichert jeden Titelwechsel mit genauer Start- und Endzeit und allen Metadaten der Quelle (ICY-Text roh,
Interpret und Titel getrennt, weitere Felder, wenn die Quelle sie mitschickt). Damit lassen sich später Meldungen an
GEMA und GVL erzeugen. Die Exportformate kommen dazu, sobald ein Sender sie braucht.

### Aufbewahrung

| Daten | Einstellung (Vorgabe) |
|---|---|
| Rohprotokolle auf den Servern | `logs.retention` (7 Tage) |
| Sitzungen | `stats.session_retention` (25 Monate, für den Vorjahresvergleich) |
| verdichtete Werte (Stunde, Tag) | unbegrenzt |

## Weboberfläche

| Rolle | Darf |
|---|---|
| Betreiber | alles: Sender anlegen, Stream-Vorlagen, Knotengruppen und Edges, Einstellungen, alle Statistiken, Audit |
| Sender-Admin | eigener Sender: Streams, Zugangsdaten für das Sendeprogramm, Ersatzdatei, Weitergaben, Domains und Altadressen, Sendeplan, Team, Freigaben, Statistik, Mediadaten |
| Sender-Team | eigener Sender: Live-Ansicht, Statistik, Mediadaten |
| Werbekunde | freigegebene Berichte der freigebenden Sender, nur lesen |

Bereiche je Sender:

- **Live:** Quelle verbunden, Bitrate, aktueller Titel, Hörer jetzt
- **Streams:** Adressen je Verbreitungsweg zum Kopieren
- **Sendeprogramm verbinden:** Server, Port, Mount, Zugangsdaten, Anleitungen für LibreTime und RadioBOSS
- **Statistik** und **Mediadaten**
- **Einstellungen**

Alarme: Fehlt die Quelle länger als die Frist (`alerts.source_down_after`, Vorgabe 60 s), geht eine Mail an die
Kontakte des Senders. Die Oberfläche nennt dabei den Spam-Ordner.

Ersteinrichtung: Solange kein Administrator existiert, führt jeder Aufruf auf `/setup` mit Einrichtungscode aus
`bin/console app:setup-code` oder dem Serverlog. Danach antwortet `/setup` mit 404.

## Fehlerfälle

| Fall | Verhalten |
|---|---|
| Quelle bricht ab | Ersatzdatei nach Frist, Alarm-Mail, Live-Ansicht zeigt Zeitpunkt |
| `control` fällt aus | Streams laufen weiter, Vector puffert, Statistik wird nachgeholt |
| Origin fällt aus | Edges verlieren das Relay; Hörer brechen ab. Hochverfügbarkeit des Origin ist kein Ziel von Phase 1 |
| Edge fällt aus | Consul-Prüfung schlägt fehl, Verteiler nimmt ihn heraus, Player verbinden sich neu |
| falsche Zugangsdaten am Sendeprogramm | Liquidsoap lehnt ab, Ereignis an `control`, Live-Ansicht nennt den Grund |
| Ingest bekommt unlesbare Zeile | Zeile wird mit Grund verworfen und gezählt, Betreiberansicht zeigt die Zahl |

## Betrieb

- Ein Repository mit `control/` (Symfony und Vue), `services/` (Rust-Workspace: `balancer`, `eas`, `nss`), `encoder/`
  (Liquidsoap-Image, Steuerdienst, Vorlagen), `deploy/` (Compose für Origin, cloud-init für Edges), `docs/`.
- Images in GHCR, gebaut von der CI; das Encoder-Image baut der Server selbst. Versionen und Tags vergibt die CI beim
  Merge.
- Origin-Host: Compose mit Traefik (TLS), `control`, PostgreSQL, `encoder`, Origin-Icecast, `balancer`,
  Vector, Consul-Server.
- Geheimnisse (API-Schlüssel für Hetzner und Cloudflare, Schlüssel der Knoten) kommen in die `.env` und in den Tresor.
- Überwachung: `/healthz` und Prometheus-Metriken je Dienst, Prüfungen in Uptime Kuma.
- Protokoll der Arbeiten nach „Serverarbeiten protokollieren“.

## Phasen

| Phase | Inhalt | fertig, wenn |
|---|---|---|
| 1a Streams | `encoder` mit Durchleitung, Origin-Icecast, `balancer` ohne Edges mit Statusadressen, `control` mit Ersteinrichtung, Rollen, Sendern, Streams, Umzugsliste, Live, Alarmen | Visador läuft über die Plattform, Altadresse und Statusadressen funktionieren |
| 1b Statistik | Vector, Ingest, Sitzungen, Kennzahlen, Sendeplan, Mediadaten mit PDF und Freigaben | Visador und wismar.fm haben Mediadaten für einen vollen Monat, gemessen ab dem Tag, an dem ihre öffentlichen Adressen auf die Plattform zeigen |
| 2 Edges | EAS und NSS modernisiert, Edge-Image per cloud-init, Knotengruppen in `control`, Edge-Ansicht | Lasttest skaliert hoch und wieder herunter, Sitzungen bleiben zusammenhängend |
| 3 Video | RTMP/SRT-Ingest, HLS, Edge-Cache, Playlist-Umschreiben, Audio-HLS, Video-Statistik | ein Sender streamt Video über Edges |

## Dem Builder überlassen

- Steuerung der Liquidsoap-Prozesse (ein Container je Sender oder Prozesse in einem Container), solange die
  Web-Anwendung keinen Docker-Socket bekommt
- Auswahl des Edge im Verteiler (zufällig oder nach freier Bandbreite)
- Datenbankschema, Partitionierung der Sitzungen, Verdichtung
- Vector-Konfiguration, GeoIP-Quelle mit passender Lizenz
- PDF- und Diagrammbibliothek
- TLS am Origin und an den Edges im Einzelnen
- aktuelle stabile Versionen von Icecast, Liquidsoap, Vue, Rust-Bibliotheken; Symfony in der Version des Invoicers

## Entschieden vom Betreiber (16.12.2026)

| Frage | Antwort |
|---|---|
| Bauweg | Weg 1, eigene Plattform auf GRoSP-Basis |
| Mediadaten | bleiben nach dem Abschluss fest, neue Fassungen gekennzeichnet |
| Definitionen | eigene, im Bericht erklärt |
| Titeldaten | genau gespeichert, Exporte für GEMA und GVL später |
| Server für Origin und `control` | Hetzner-Cloud-VM; Edges holen die Streams in Phase 2 über das private Netz |
| Domain | kommt später; Einstellung `PLATFORM_DOMAIN`. Alle Streams per HTTPS mit Wildcard-Zertifikat `*.<domain>` über DNS-01 (Nachtrag vom 16.12.2026) |
| Name und Repository | Arbeitstitel `radio-platform`, öffentliches Repository `brightcolor/radio-platform` auf GitHub |
| Lizenz GRoSP | mit peaceman geklärt |
| Gestaltung | bright color Werkbank wie im Invoicer |

## Entscheidungen von Claude (zum Gegenlesen)

- Symfony 7.4 mit Vue 3 für `control`, wie im Invoicer, damit die Werkbank-Bausteine direkt passen
- Statistik aus dem Zugriffsprotokoll von Traefik über Vector, damit die Streams unabhängig von der Statistik laufen
- Durchleitung der Quelle, wenn Format und Bitrate zum Stream passen
- Statusadressen im alten Format und Umzugsliste je Sender ab Phase 1a
- Abbau eines Edge erst bei fast leerem Knoten, danach zeigt sein Name eine Frist lang auf den Verteiler
- Zählregeln und Ausschlusslisten nur für den Betreiber, mit Audit
