# Phase 2: Edge-Server mit automatischer Skalierung – Plan

> **Für ausführende Agenten:** Pflicht-Skill: superpowers:subagent-driven-development (empfohlen) oder
> superpowers:executing-plans, Aufgabe für Aufgabe. Schritte stehen als Checkliste (`- [ ]`).

**Ziel:** Hörer verteilen sich bei Last auf Edge-Server in der Hetzner Cloud, die EAS nach Bandbreite startet und
schonend wieder abbaut, ohne dass Hörer abbrechen oder Sitzungen in der Statistik zerfallen.

**Aufbau:** Edges sind Hetzner-Cloud-Server mit Icecast als Relay des Origin über das private Netz. NSS meldet
Bandbreite und Hörerzahl per gRPC, EAS skaliert je Knotengruppe, Consul hält Dienste und Knotengruppen, der balancer
schickt neue Hörer auf aktive Edges. Vector auf jedem Edge liefert das Zugriffsprotokoll an `control` wie in Phase 1b.

**Technik:** Rust (tokio 1, tonic, reqwest, serde), Consul 1.2x, Hetzner Cloud API, Cloudflare DNS API, cloud-init,
Docker Compose auf dem Edge, Icecast 2.4 als Relay.

**Entwurf:** `docs/superpowers/specs/2026-12-16-radio-platform-design.md`, Abschnitt „Edge-Server, EAS und NSS“.
**Vorlage:** `grosp-eas`, `grosp-nss`, `grosp-nss-proto`, `grosp-edge-node-ansible` von peaceman.

## Global Constraints

- Zustände je Knoten wie in GRoSP: Initializing → Provisioning/Exploring/Discovering → Ready → Active → Draining →
  De-Provisioning → De-Provisioned. Neu ist die Bedingung zum Verlassen von Draining (siehe unten).
- Draining endet erst, wenn die Hörerzahl des Knotens unter `edges.drain_listener_threshold` (Vorgabe 3) fällt oder
  `edges.drain_max_duration` (Vorgabe 6 h) abläuft.
- Nach dem Abbau zeigt der DNS-Name des Edge `edges.dns_redirect_duration` (Vorgabe 24 h) auf den balancer.
- Knotengruppen (Kapazität je Knoten, Schwellen in Prozent, Mindest- und Höchstzahl, Reserve) pflegt der Betreiber in
  `control`; `control` schreibt sie nach Consul-KV `eas_node_groups`, EAS liest nur dort.
- Zugangsdaten für Hetzner und Cloudflare liegen im Tresor und kommen per Umgebung in EAS; nie in Consul-KV,
  cloud-init-Klartext im Repository oder Logs.
- Jeder Edge hat eigene Zugangsdaten (Ingest-Token, Relay-Passwort), ausgestellt von `control`, gelöscht beim Abbau.
- Kosten: Jeder Lauf gegen die echte Hetzner Cloud braucht vorher Mathias' Zustimmung (Braucht dich).
- Alle Regeln aus `CLAUDE.md` des Repositorys.

## Review Focus

1. EAS startet neu, während Knoten laufen: Es findet sie über Consul und die Cloud wieder (Exploring/Discovering) und
   legt keine doppelten Server an. Test in Aufgabe 3.
2. Ein Knoten im Draining bekommt wieder Last, weil die Gruppe hochskalieren müsste: Er kehrt nach Active zurück,
   bevor ein neuer Server startet. Test in Aufgabe 3.
3. Der Origin ist für einen Edge kurz nicht erreichbar: Icecast-Relay verbindet neu, NSS meldet weiter, EAS baut den
   Knoten nicht ab. Test in Aufgabe 5.
4. Ein Hörer wird vom balancer auf Edge A geschickt, A geht in Draining, der Player verbindet neu: Er landet auf
   Edge B, die Statistik zählt eine Sitzung. Test in Aufgabe 7.
5. Hetzner meldet „resource_limit_exceeded“ oder ist nicht erreichbar: EAS versucht es mit Abstand erneut, zeigt die
   Meldung in der Edge-Ansicht von `control` und hört nicht auf, die übrigen Gruppen zu führen. Test in Aufgabe 2.

---

### Aufgabe 1: `services/nss` – Bandbreite und Hörer des Knotens

**Dateien:**
- Neu: `services/nss-proto/node_stats.proto` (aus `grosp-nss-proto`, ergänzt um `uint32 listeners = 2` in `NodeStats`)
- Neu: `services/nss/` (tonic 0.12; Bandbreite aus `/proc/net/dev` als Zählerrate über `NSS_INTERFACE`, Hörer aus
  `status-json.xsl` des lokalen Icecast über `NSS_ICECAST_STATUS_URL`, Abstand `NSS_INTERVAL_MS`)
- Test: `services/nss/tests/stream.rs`

**Schnittstellen:**
- Erzeugt: gRPC `NodeStatsService.GetLiveStats` als Strom von `NodeStats { used_bandwidth { tx_bps, rx_bps }, listeners }`.

- [ ] Schritt 1: Tests `counter_rate_handles_wraparound`, `listeners_sum_all_mounts`, `stream_reports_every_interval`
  (Abstand 200 ms im Test), `icecast_unreachable_reports_zero_and_logs_once`.
- [ ] Schritt 2: Umsetzen, Dockerfile `services/nss/Dockerfile`, Job in `ci.yml`.
- [ ] Schritt 3: Commit.

### Aufgabe 2: `services/eas` – Gerüst, Anbieter und Konfiguration

**Dateien:**
- Neu: `services/eas/` mit Modulen `cloud_provider` (Hetzner, Attrappe), `dns_provider` (Cloudflare, Attrappe),
  `node_groups/discovery` (Consul-KV, Datei), `node/discovery` (Consul-Katalog, Datei), `cloud_init` (Vorlage aus
  Aufgabe 5), `config.rs` (alle Werte aus Umgebung mit Vorgaben und deutschen Fehlermeldungen)
- Vorlage aus `grosp-eas`, umgestellt von act-zero und tokio 0.2 auf tokio 1 mit eigenen Tasks und `mpsc`-Kanälen
- Test: `services/eas/tests/providers.rs`

**Schnittstellen:**
- Erzeugt: `trait CloudProvider { create_node(&NodeSpec) -> Result<CloudNode>; delete_node(&str); list_nodes() }`,
  `trait DnsProvider { upsert(&str, RecordTarget); delete(&str) }`, `RecordTarget::{Addresses(Vec<IpAddr>), Cname(String)}`.

- [ ] Schritt 1: Tests gegen einen HTTP-Mock (wiremock): Server anlegen mit Labels `radio-platform=edge`,
  `node-group=<name>`, Löschen, Fehlertexte von Hetzner (`resource_limit_exceeded`, 5xx) werden zu verständlichen
  Meldungen mit Rückversuch nach `EAS_RETRY_BACKOFF_SECONDS`.
- [ ] Schritt 2: Umsetzen.
- [ ] Schritt 3: Commit.

### Aufgabe 3: EAS – Zustandsmaschine und Skalierung

**Dateien:**
- Neu: `services/eas/src/node/state_machine/*.rs`, `services/eas/src/node_groups/scaler.rs`
- Test: `services/eas/tests/scaling.rs` (mit Attrappen für Cloud, DNS, Consul und NSS)

**Schnittstellen:**
- Verbraucht: `NodeStats` aus Aufgabe 1, Anbieter aus Aufgabe 2.
- Erzeugt: Zustand je Knoten in Consul (`edge/<hostname>/state`), Ereignisse an `control`
  (`POST /api/internal/edges/events` mit `EAS_CONTROL_TOKEN`).

- [ ] Schritt 1: Tests `scales_up_above_threshold`, `keeps_min_active_and_spare`, `respects_max_nodes`,
  `draining_waits_for_listener_threshold` (auch mit Schwelle 10), `draining_ends_after_max_duration` (auch mit 30 min),
  `draining_node_returns_to_active_before_new_node`, `restart_rediscovers_without_duplicates`,
  `dns_points_to_balancer_after_deprovision` (auch mit 2 h).
- [ ] Schritt 2: Umsetzen nach dem Zustandsbild aus `grosp-eas/docs/node-controller-state-machine.dot`.
- [ ] Schritt 3: Commit.

### Aufgabe 4: `control` – Knotengruppen, Edge-Zugangsdaten und Edge-Ansicht

**Dateien:**
- Neu: `control/src/Edges/Domain/NodeGroup.php` (`node_groups`: Name, Kapazität tx/rx in Mbit/s, Schwellen hoch/runter
  in Prozent, min aktiv, max, min/max Reserve, Servertyp, Standort), `EdgeNode.php` (`edge_nodes`: Hostname, Gruppe,
  Zustand, letzte Werte, letzte Meldung, Tokens als Hash)
- Neu: `control/src/Edges/Infrastructure/ConsulKvWriter.php` (schreibt `eas_node_groups` nach jeder Änderung, prüft
  die Antwort), `EdgeCredentialsController.php` (`POST /api/internal/edges/{hostname}/credentials` für EAS: stellt
  Ingest-Token und Relay-Passwort aus; `DELETE` beim Abbau), `EdgeEventsController.php`
- Neu: `control/frontend/src/views/EdgesView.vue` (Gruppen bearbeiten, Knoten mit Zustand als Icon, Bandbreite, Hörer,
  letzter Meldung von EAS), nur für den Betrieb
- Ändern: `IngestController` aus Phase 1b nimmt Tokens der Edges an.
- Test: `control/tests/Edges/*Test.php`, `control/frontend/tests/edges.spec.ts`

- [ ] Schritt 1: Tests `testGroupLimitsAreValidated` (Schwelle runter < hoch, min ≤ max, mit deutscher Meldung),
  `testKvIsWrittenOnChange`, `testConsulDownIsShown` („Consul antwortet nicht. Die Gruppen gelten weiter mit dem
  letzten Stand; prüfe den Dienst consul auf dem Origin.“), `testCredentialsAreOnlyShownOnce`,
  `testRevokedEdgeTokenIsRejected`.
- [ ] Schritt 2: Umsetzen, Audit für jede Änderung.
- [ ] Schritt 3: Commit.

### Aufgabe 5: Edge-Abbild per cloud-init

**Dateien:**
- Neu: `deploy/edge/compose.yaml` (Icecast-Relay, NSS, Consul-Agent, Vector, node-exporter),
  `deploy/edge/icecast.xml.template` (`<master-server>` auf den Origin im privaten Netz, Relay aller Mounts),
  `deploy/edge/cloud-init.yaml.tmpl` (Docker installieren, Abbilder ziehen, Zugangsdaten und Zertifikat über
  `control` holen, Compose starten, Firewall: nur 80/443 öffentlich)
- Neu: `control` liefert das Wildcard-Zertifikat geschützt aus (`GET /api/internal/edges/certificate`, Edge-Token)
- Test: `deploy/edge/tests/edge.sh` (Edge als Container gegen den Test-Compose des Origin)

- [ ] Schritt 1: Test: Edge startet, holt Zugangsdaten, spielt `/e2e/mp3` als Relay, meldet sich in Consul als
  `edge` mit Gruppe und Zustand, NSS meldet Hörer.
- [ ] Schritt 2: Test: Origin für 20 s weg, Relay kommt zurück, Hörer am Edge hören danach die Ersatzdatei bzw. das
  Programm weiter.
- [ ] Schritt 3: Commit.

### Aufgabe 6: balancer – Auswahl des Edge

**Dateien:**
- Ändern: `services/balancer/src/` um `edge_pool` (Consul-Katalog, Dienst `edge` im Zustand Active, Abfrage alle
  `BALANCER_EDGE_REFRESH_SECONDS`), Auswahl gewichtet nach freier Bandbreite (`capacity - tx_bps`), Rückfall auf den
  Origin, wenn kein Edge aktiv ist
- Test: `services/balancer/tests/edges.rs`

- [ ] Schritt 1: Tests `prefers_edges_with_free_bandwidth`, `never_picks_draining_edges`, `falls_back_to_origin`,
  `consul_unreachable_keeps_last_pool` (mit Höchstalter `BALANCER_EDGE_POOL_MAX_AGE_SECONDS`).
- [ ] Schritt 2: Umsetzen; Weiterleitung auf `https://<edge-host>.<PLATFORM_DOMAIN>/<slug>/<stream>` mit `?src=`.
- [ ] Schritt 3: Commit.

### Aufgabe 7: Lasttest und Abnahme

**Dateien:**
- Neu: `services/loadgen/` (öffnet N Hörerverbindungen über den balancer, folgt Weiterleitungen, verbindet nach
  Abbruch neu, misst Abbrüche)
- Neu: `deploy/edge/tests/scale.md` (Ablauf und Kosten des Lasttests in der Hetzner Cloud)

- [x] Schritt 1: Lokaler Lauf mit Attrappe als Cloud: 3 Edges als Container, Last steigt und fällt, EAS skaliert hoch
  und runter, kein Hörer bricht ab, Statistik zählt je Hörer eine Sitzung.
  Ergebnis vom 25.12.2026 (`deploy/edge/tests/scale.sh`, 36 Prüfungen): 30 Hörer in vier Wellen, drei Server, zwei
  davon wieder entfernt. 19 Hörer zogen um, längste Pause 865 ms, kein Hörer länger als 15 Sekunden ohne Ton. Die
  Statistik führt 30 Sitzungen und kennt die Verbindungen aller drei Server. Dazu gehört Aufgabe 7a: EAS bittet einen
  Server vor dem Löschen, seine Hörer zu trennen (`EAS_RETIRE_FLUSH_SECONDS`); ohne diesen Schritt fehlten die
  Verbindungen der gelöschten Server in der Statistik (Gegenprobe mit `EAS_RETIRE_FLUSH_SECONDS=0`).
- [ ] Schritt 2: Braucht dich: Kosten des Laufs in der Hetzner Cloud nennen und Zustimmung abwarten.
- [ ] Schritt 3: Lauf in der Hetzner Cloud, Ergebnis im Plan und im Serverprotokoll.
- [ ] Schritt 4: Pull Request „Edge-Server“ (`--label minor`), Auto-fix, mergen bei grüner CI, ausrollen.
