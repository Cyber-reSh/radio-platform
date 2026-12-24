# Vorgaben für den Runner-Platz. Eigene Werte stehen in /etc/ci-runner.conf (gleiche Namen, Form NAME=wert) und gehen vor.
# setup.sh und runner.sh lesen diese Datei; dort stehen keine eigenen Vorgaben.

# Benutzer ohne root-Rechte, unter dem alles läuft. Er wird mit gesperrtem Kennwort und ohne Anmeldung angelegt.
RUNNER_USER=ghrunner
RUNNER_UID=1500
# Einhängepunkt für alles, was die Runner schreiben: Docker-Daten, Arbeitsordner und Zwischenspeicher.
RUNNER_ROOT=/srv/ci-runner
# Der Platz liegt komprimiert im Arbeitsspeicher (zram): Die CI schreibt viel und kurzlebig, und Festplatten, die auch
# andere Dienste tragen, vertragen das schlecht. RUNNER_DISK_GB ist die Größe des Dateisystems, RUNNER_DISK_MEMORY_GB der
# Arbeitsspeicher, den es höchstens belegt. Nach einem Neustart des Servers entsteht der Inhalt neu.
RUNNER_DISK_GB=60
RUNNER_DISK_MEMORY_GB=20
RUNNER_DISK_COMPRESSION=zstd
# Was einen Neustart überdauert: die Anmeldung der Runner bei GitHub. Nur root liest dort.
RUNNER_STATE_DIR=/var/lib/ci-runner
# Grenzen für alles zusammen. 100 % CPU sind ein Thread; das Gewicht (Vorgabe des Systems: 100) lässt anderen Diensten
# den Vortritt, sobald es eng wird.
RUNNER_CPU_PERCENT=1200
RUNNER_CPU_WEIGHT=20
RUNNER_IO_WEIGHT=20
RUNNER_MEMORY_HIGH_GB=16
RUNNER_MEMORY_MAX_GB=20
RUNNER_TASKS_MAX=16384
# Ziele auf dem Server selbst sind gesperrt, nur Namensauflösung bleibt. Diese Ports sind auch nach außen gesperrt (Mail).
RUNNER_BLOCKED_PORTS="25 465 587"
# Mailserver im Internet, gegen den setup.sh check diese Sperre prüft.
RUNNER_CHECK_MAIL_HOST=smtp.gmail.com
# Fassung von Docker (statische Programme von download.docker.com), unabhängig vom Docker des Systems.
RUNNER_DOCKER_VERSION=29.10.2
RUNNER_DOCKER_URL=https://download.docker.com/linux/static/stable
# So lange wartet der Start nach einem Neustart des Servers, bis Docker antwortet.
RUNNER_DOCKER_WAIT_SECONDS=120
# Größe, ab der BuildKit alte Schichten wegräumt, und Alter, ab dem ungenutzte Abbilder verschwinden.
RUNNER_BUILD_CACHE_GB=20
RUNNER_IMAGE_KEEP_HOURS=336
# Container, die ein abgebrochener Lauf zurücklässt, entfernt der stündliche Aufräumlauf nach so vielen Stunden. Der Wert
# liegt über der längsten Laufzeit eines Jobs.
RUNNER_CONTAINER_MAX_HOURS=3

# Runner bei GitHub: Repository, Zahl, Namen und Label. Das Label gehört in die Repo-Variable CI_RUNNER.
RUNNER_REPOSITORY=
RUNNER_COUNT=8
RUNNER_NAME_PREFIX=ci
RUNNER_LABEL=radio-ci
RUNNER_IMAGE=ci-runner:current
RUNNER_CLI_IMAGE=docker:29-cli
# Benutzer im Abbild der Runner (siehe Dockerfile). Seine Gruppe darf den Docker-Socket benutzen.
RUNNER_CONTAINER_UID=1001

# Ablageort der Programme und Einstellungen; gehört root, die Runner lesen dort nur.
RUNNER_LIB=/usr/local/lib/ci-runner
