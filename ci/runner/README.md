# Eigene Runner für die CI

GitHub-Runner auf einem eigenen Server: ohne root, vom übrigen Server abgeschottet, mit festen Grenzen. Der Server darf
nebenbei andere Aufgaben haben.

| Datei | Aufgabe |
|---|---|
| `setup.sh` | richtet den Platz ein (`setup`), prüft die Abschottung (`check`), baut alles zurück (`remove --yes`) |
| `runner.sh` | baut das Abbild der Runner, meldet sie an, startet, hält an, aktualisiert |
| `settings.sh` | alle Vorgaben; eigene Werte stehen in `/etc/ci-runner.conf` |
| `Dockerfile` | Abbild der Runner mit allen Werkzeugen der CI (PHP, Node, Rust, ffmpeg, Chromium, Docker-Programm) |
| `start.sh`, `clean-job.sh` | laufen im Abbild: Start eines Runners, Leeren des Arbeitsordners vor und nach jedem Job |

## Einrichten

Voraussetzung: Linux mit systemd ab Version 249, cgroup v2, zram, iptables und root für die Einrichtung (geprüft mit Ubuntu
22.04). Der Arbeitsspeicher muss für `RUNNER_DISK_MEMORY_GB` und `RUNNER_MEMORY_MAX_GB` zusammen reichen, neben allem, was der
Server sonst braucht. Mit den Vorgaben sind das höchstens 40 GB; weniger geht mit kleineren Werten und weniger Runnern.

```bash
# auf dem Server, im Ordner ci/runner
echo 'RUNNER_REPOSITORY=<konto>/<repo>' > /etc/ci-runner.conf
bash setup.sh setup && bash setup.sh check
bash runner.sh build
```

Das Anmelde-Token holt ein Rechner mit angemeldetem `gh`; es geht über die Standardeingabe an den Server:

```bash
gh api -X POST repos/<konto>/<repo>/actions/runners/registration-token --jq .token | ssh <server> 'bash <ordner>/runner.sh register'
ssh <server> 'bash <ordner>/runner.sh up'
gh variable set CI_RUNNER --body radio-ci
```

`CI_RUNNER` nennt das Label aus `RUNNER_LABEL`. Ab dann laufen die Prüfungen aus `.github/workflows/ci.yml` auf den eigenen
Runnern. Zurück auf Rechner von GitHub geht es mit `gh variable delete CI_RUNNER`, ohne Änderung am Server. Ein einzelner
Lauf auf einem bestimmten Runner: `gh workflow run ci.yml --ref <zweig> -f runner=ubuntu-latest`.

## Was die Runner dürfen

- Alles läuft unter einem Benutzer ohne root, ohne Kennwort, ohne `sudo` und ohne weitere Gruppen. Docker läuft ohne
  root unter diesem Benutzer; „root“ in einem Container ist auf dem Server dieser Benutzer.
- Vom Dateisystem des Servers sind nur Programme und Bibliotheken sichtbar. Webseiten, Datenbanken, Mails, Home-Ordner,
  Zertifikate und die Sockets anderer Dienste sind ausgeblendet, auch für einen Container mit allen Rechten.
- Die Runner haben ein eigenes Netz. Dienste des Servers und Mailversand sind gesperrt, das Internet ist offen.
- Speicherplatz, Arbeitsspeicher, Prozessor und Zahl der Prozesse haben feste Obergrenzen. Wird es eng, haben die
  anderen Dienste des Servers Vorrang.
- Die Liste der laufenden Prozesse bleibt sichtbar, wie für jeden Benutzer des Servers. Umgebungsvariablen und Dateien
  dieser Prozesse sind gesperrt.

`setup.sh check` prüft jeden dieser Punkte mit einem Container, der alle Rechte und das ganze Dateisystem verlangt.

## Öffentliches Repository

Ein Pull Request bringt eigenen Code mit, und die CI führt ihn aus. Deshalb gilt:

- Pull Requests aus Forks und von Dependabot laufen auf Rechnern von GitHub (`runs-on` in `ci.yml`).
- Ein Fork kann `ci.yml` in seinem Pull Request ändern. Vor dem Start steht deshalb die Freigabe: In den Einstellungen des
  Repositorys unter „Actions → General“ muss „Require approval for all external contributors“ gewählt sein. Vor einer
  Freigabe gehört ein Blick auf Änderungen unter `.github/` und `tests/`.
- Veröffentlichte Abbilder und Versionen (`images.yml`, `release.yml`) entstehen immer auf frischen Rechnern von GitHub.

## Betrieb

| Aufgabe | Befehl |
|---|---|
| Stand der Runner und Belegung | `bash runner.sh status` |
| Abbild aktualisieren (neue Runner-Version, neue Werkzeuge) | `bash runner.sh update` (ersetzt jeden Runner, sobald er frei ist) |
| Anhalten und starten | `bash runner.sh down`, `bash runner.sh up` |
| Belegter Arbeitsspeicher | `zramctl` (Spalte TOTAL) |
| Grenzen ändern | Wert in `/etc/ci-runner.conf` eintragen, `bash setup.sh setup`, danach `bash setup.sh check` |
| Protokoll von Docker | `journalctl _UID=1500 -n 100` |

Docker räumt seinen Zwischenspeicher ab `RUNNER_BUILD_CACHE_GB` selbst auf. Stündlich entfernt `ci-runner-clean.timer`
Container, Netze und Volumes abgebrochener Läufe sowie Abbilder, die lange niemand benutzt hat.

### Warum im Arbeitsspeicher

Abbilder, übersetzte Programme und Testdatenbanken bestehen aus sehr vielen kleinen, kurzlebigen Dateien. Auf Festplatten, die
auch andere Dienste tragen, stauen sich diese Schreibzugriffe: Jede Datenbank und jeder Mailserver auf demselben Dateisystem
wartet dann mit. Deshalb liegt der ganze Platz der Runner in einem komprimierten Dateisystem im Arbeitsspeicher (zram). Die
Platten des Servers bekommen von der CI fast nichts mit, und die CI wird schneller.

Nach einem Neustart des Servers ist dieser Platz leer. `ci-runner-start.service` baut das Abbild dann neu, holt die Anmeldung
der Runner aus `RUNNER_STATE_DIR` und startet sie; der erste Lauf danach baut die Abbilder der Tests einmal von vorn.

## Rückweg

```bash
gh variable delete CI_RUNNER
gh api -X POST repos/<konto>/<repo>/actions/runners/remove-token --jq .token | ssh <server> 'bash <ordner>/runner.sh unregister'
ssh <server> 'bash <ordner>/setup.sh remove --yes'
```

`remove` löscht den Benutzer, seinen Platz und alle Einstellungen, die `setup` angelegt hat.
