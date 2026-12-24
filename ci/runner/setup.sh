#!/usr/bin/env bash
# Richtet auf einem Linux-Server einen abgeschotteten Platz für GitHub-Runner ein: ein Benutzer ohne root-Rechte mit
# eigenem Docker (rootless), eigenem Dateisystem fester Größe, festen Grenzen für CPU und Speicher, ohne Sicht auf die
# übrigen Daten des Servers und ohne Zugriff auf dessen lokale Dienste. Mehrfaches Ausführen ist erlaubt.
#   sudo bash setup.sh            einrichten oder auf neue Einstellungen bringen
#   sudo bash setup.sh check      prüfen, ob Rechte, Grenzen und Sperren greifen
#   sudo bash setup.sh remove     anhalten und alles entfernen, was dieses Skript angelegt hat
# Einstellungen: settings.sh (Vorgaben), /etc/ci-runner.conf (eigene Werte).
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=settings.sh
. "$HERE/settings.sh"
if [ -f /etc/ci-runner.conf ]; then . /etc/ci-runner.conf; fi

say() { printf '%s\n' "$*"; }
die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
number() { # name von bis
  case "${!1}" in ''|*[!0-9]*) die "$1 muss eine ganze Zahl von $2 bis $3 sein, eingetragen ist „${!1}“. Ändere den Wert in /etc/ci-runner.conf." ;; esac
  [ "${!1}" -ge "$2" ] && [ "${!1}" -le "$3" ] || die "$1 muss zwischen $2 und $3 liegen, eingetragen ist ${!1}. Ändere den Wert in /etc/ci-runner.conf."
}
[ "$(id -u)" -eq 0 ] || die "Die Einrichtung braucht root. Aufruf: sudo bash $0"
number RUNNER_UID 1000 59999; number RUNNER_DISK_GB 20 2000; number RUNNER_DISK_MEMORY_GB 4 2000; number RUNNER_CPU_PERCENT 100 25600
number RUNNER_CPU_WEIGHT 1 10000; number RUNNER_IO_WEIGHT 1 10000; number RUNNER_TASKS_MAX 1024 4000000
number RUNNER_MEMORY_HIGH_GB 2 4096; number RUNNER_MEMORY_MAX_GB 2 4096; number RUNNER_BUILD_CACHE_GB 5 2000
number RUNNER_IMAGE_KEEP_HOURS 1 8760; number RUNNER_CONTAINER_MAX_HOURS 2 168
[ "$RUNNER_MEMORY_HIGH_GB" -le "$RUNNER_MEMORY_MAX_GB" ] || die "RUNNER_MEMORY_HIGH_GB ($RUNNER_MEMORY_HIGH_GB) darf nicht über RUNNER_MEMORY_MAX_GB ($RUNNER_MEMORY_MAX_GB) liegen."
for path in "$RUNNER_ROOT" "$RUNNER_STATE_DIR" "$RUNNER_LIB"; do
  [[ "$path" =~ ^/[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)+$ ]] || die "„$path“ ist kein zulässiger Ordner. Erlaubt sind absolute Pfade mit mindestens zwei Ebenen aus Buchstaben, Ziffern, Punkt und Strich."
done

UNIT_DISK=ci-runner-disk.service
UNIT_FIREWALL=ci-runner-firewall.service
UNIT_CLEAN=ci-runner-clean
UNIT_START=ci-runner-start.service
SLICE_DIR="/etc/systemd/system/user-$RUNNER_UID.slice.d"
MANAGER_DIR="/etc/systemd/system/user@$RUNNER_UID.service.d"

CHANGED=0
write() { # datei rechte < inhalt
  local file="$1" mode="$2" new; new="$(mktemp)"; cat > "$new"
  if ! cmp -s "$new" "$file"; then install -D -m "$mode" "$new" "$file"; say "geschrieben: $file"; CHANGED=1; fi
  rm -f "$new"
}

as_runner() { runuser -u "$RUNNER_USER" -- env "XDG_RUNTIME_DIR=/run/user/$RUNNER_UID" "PATH=$RUNNER_LIB/docker:/usr/bin:/bin" "DOCKER_HOST=unix:///run/user/$RUNNER_UID/docker.sock" "$@"; }

setup() {
  local version
  [ "$(stat -fc %T /sys/fs/cgroup)" = cgroup2fs ] || die "Der Server nutzt noch cgroup v1. Die Grenzen für CPU und Speicher brauchen cgroup v2."
  version="$(systemctl --version | awk 'NR==1{print $2}')"
  [ "$version" -ge 247 ] || die "systemd $version ist zu alt, nötig ist mindestens 247."

  local missing=()
  command -v newuidmap >/dev/null || missing+=(uidmap)
  command -v slirp4netns >/dev/null || missing+=(slirp4netns)
  if [ "${#missing[@]}" -gt 0 ]; then
    say "Pakete: ${missing[*]}"
    DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends "${missing[@]}"
  fi

  # Benutzer ohne Anmeldung. useradd vergibt dabei auch den Bereich untergeordneter Kennungen für die Container.
  if ! getent passwd "$RUNNER_USER" >/dev/null; then
    getent passwd "$RUNNER_UID" >/dev/null && die "Die Benutzerkennung $RUNNER_UID ist schon vergeben. Trag in RUNNER_UID eine freie ein."
    useradd --uid "$RUNNER_UID" --user-group --home-dir "$RUNNER_ROOT/home" --no-create-home --shell /usr/sbin/nologin --comment 'CI-Runner ohne root' "$RUNNER_USER"
    say "Benutzer $RUNNER_USER ($RUNNER_UID) angelegt"
  fi
  [ "$(id -u "$RUNNER_USER")" = "$RUNNER_UID" ] || die "Der Benutzer $RUNNER_USER hat die Kennung $(id -u "$RUNNER_USER"), eingestellt ist $RUNNER_UID."
  grep -q "^$RUNNER_USER:" /etc/subuid || die "Für $RUNNER_USER fehlt ein Bereich in /etc/subuid. Vergib ihn mit usermod --add-subuids und --add-subgids."
  local sub_first sub_count
  IFS=: read -r _ sub_first sub_count < <(grep "^$RUNNER_USER:" /etc/subuid)

  install -d -m 0755 "$RUNNER_LIB" "$RUNNER_LIB/docker" "$RUNNER_LIB/src" "$RUNNER_ROOT"
  install -d -m 0700 "$RUNNER_STATE_DIR" "$RUNNER_STATE_DIR/runners"
  modprobe zram num_devices=0 || die "Das Kernelmodul zram fehlt. Unter Ubuntu steckt es im Paket linux-modules-extra-$(uname -r)."
  local probe
  probe="$(zramctl --find --size 16M --algorithm "$RUNNER_DISK_COMPRESSION" 2>/dev/null)" || die "Ein Gerät im Arbeitsspeicher mit RUNNER_DISK_COMPRESSION=$RUNNER_DISK_COMPRESSION ließ sich nicht anlegen. Üblich sind zstd, lz4 und lzo-rle."
  zramctl --reset "$probe"
  # Eigenes Dateisystem im Arbeitsspeicher, mit fester Größe und fester Obergrenze. „discard“ gibt den Speicher
  # gelöschter Dateien sofort frei.
  write "$RUNNER_LIB/disk.sh" 0755 <<DISK
#!/bin/sh
# Legt das Dateisystem der CI-Runner im Arbeitsspeicher an (start) oder gibt es frei (stop). Angelegt von ci/runner/setup.sh.
set -eu
root='$RUNNER_ROOT'
case "\$1" in
  start)
    if mountpoint -q "\$root"; then exit 0; fi
    modprobe zram num_devices=0
    device="\$(zramctl --find --size ${RUNNER_DISK_GB}G --algorithm $RUNNER_DISK_COMPRESSION)"
    echo ${RUNNER_DISK_MEMORY_GB}G > "/sys/block/\${device#/dev/}/mem_limit"
    mkfs.ext4 -q -F -m 0 -O ^has_journal -E nodiscard -L ci-runner "\$device"
    mount -t ext4 -o noatime,nodev,nosuid,discard "\$device" "\$root" || { zramctl --reset "\$device"; exit 1; }
    install -d -m 0711 -o $RUNNER_UID -g $RUNNER_UID "\$root"
    install -d -m 0700 -o $RUNNER_UID -g $RUNNER_UID "\$root/home" "\$root/docker"
    install -d -m 0711 -o $RUNNER_UID -g $RUNNER_UID "\$root/runners"
    ;;
  stop)
    mountpoint -q "\$root" || exit 0
    device="\$(findmnt -n -o SOURCE "\$root")"
    umount "\$root"
    zramctl --reset "\$device"
    ;;
esac
DISK
  write "/etc/systemd/system/$UNIT_DISK" 0644 <<UNIT
[Unit]
Description=Dateisystem der CI-Runner im Arbeitsspeicher
Before=user@$RUNNER_UID.service

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=$RUNNER_LIB/disk.sh start
ExecStop=$RUNNER_LIB/disk.sh stop

[Install]
WantedBy=multi-user.target
UNIT

  # Die Runner erreichen keinen Dienst des Servers: weder über 127.0.0.1 noch über seine eigenen Adressen, denn beides
  # läuft über die Schnittstelle lo. Namensauflösung bleibt. Mailports sind auch nach außen gesperrt. Die Regeln gelten
  # nur für den Benutzer der Runner und seine untergeordneten Kennungen.
  write "$RUNNER_LIB/firewall.sh" 0755 <<FIREWALL
#!/bin/sh
# Sperren für den Benutzer der CI-Runner (start) oder deren Rücknahme (stop). Angelegt von ci/runner/setup.sh.
set -eu
chain=CI-RUNNER
for tool in iptables ip6tables; do
  for owner in $RUNNER_UID $sub_first-$((sub_first + sub_count - 1)); do
    while \$tool -w -D OUTPUT -m owner --uid-owner "\$owner" -j "\$chain" 2>/dev/null; do :; done
  done
  \$tool -w -F "\$chain" 2>/dev/null || true
  \$tool -w -X "\$chain" 2>/dev/null || true
  [ "\$1" = start ] || continue
  \$tool -w -N "\$chain"
  \$tool -w -A "\$chain" -o lo -p udp --dport 53 -j RETURN
  \$tool -w -A "\$chain" -o lo -p tcp --dport 53 -j RETURN
  \$tool -w -A "\$chain" -o lo -p tcp -j REJECT --reject-with tcp-reset
  \$tool -w -A "\$chain" -o lo -j REJECT
  for port in $RUNNER_BLOCKED_PORTS; do \$tool -w -A "\$chain" -p tcp --dport "\$port" -j REJECT --reject-with tcp-reset; done
  for owner in $RUNNER_UID $sub_first-$((sub_first + sub_count - 1)); do
    \$tool -w -A OUTPUT -m owner --uid-owner "\$owner" -j "\$chain"
  done
done
FIREWALL
  write "/etc/systemd/system/$UNIT_FIREWALL" 0644 <<UNIT
[Unit]
Description=Sperren für den Benutzer der CI-Runner
Before=user@$RUNNER_UID.service
After=network-pre.target

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=$RUNNER_LIB/firewall.sh start
ExecStop=$RUNNER_LIB/firewall.sh stop

[Install]
WantedBy=multi-user.target
UNIT

  # Grenzen für alles, was dem Benutzer gehört.
  write "$SLICE_DIR/50-ci-runner.conf" 0644 <<UNIT
[Slice]
CPUQuota=$RUNNER_CPU_PERCENT%
CPUWeight=$RUNNER_CPU_WEIGHT
IOWeight=$RUNNER_IO_WEIGHT
MemoryHigh=${RUNNER_MEMORY_HIGH_GB}G
MemoryMax=${RUNNER_MEMORY_MAX_GB}G
MemorySwapMax=0
TasksMax=$RUNNER_TASKS_MAX
UNIT

  # Sicht auf den Server: nur Programme, eigene Daten und die Dateien aus /etc, die Docker braucht. Webseiten, Postfächer,
  # Sicherungen, Datenbanken, Protokolle und die Sockets anderer Dienste kommen in diesem Namensraum nicht vor. Er entsteht
  # durch systemd mit root-Rechten; der Benutzer kann ihn nicht verlassen. Die Liste der laufenden Prozesse bleibt lesbar
  # wie für jeden Benutzer: Mit ProtectProc findet runc seine cgroup nicht, und systemd 249 übergeht dann die Maske für /run.
  local hidden=() entry
  for entry in /*; do
    case "$entry" in
      /bin|/sbin|/lib|/lib32|/lib64|/libx32|/usr|/etc|/run|/proc|/sys|/dev|/tmp|/var|/home|/srv|/opt|/mnt|/media) ;;
      *) [ -L "$entry" ] || hidden+=("-$entry") ;;
    esac
  done
  write "$MANAGER_DIR/50-ci-runner.conf" 0644 <<UNIT
[Unit]
Requires=$UNIT_DISK $UNIT_FIREWALL
After=$UNIT_DISK $UNIT_FIREWALL

[Service]
Delegate=cpu cpuset io memory pids
OOMScoreAdjust=500
PrivateTmp=yes
TemporaryFileSystem=/home:ro /srv:ro /opt:ro /mnt:ro /media:ro /var:ro /usr/local:ro /etc:ro /run /run/systemd/system:ro
BindPaths=$RUNNER_ROOT /run/user/$RUNNER_UID
BindReadOnlyPaths=$RUNNER_LIB /run/systemd/notify /run/systemd/journal
BindReadOnlyPaths=/etc/passwd /etc/group /etc/subuid /etc/subgid /etc/nsswitch.conf /etc/hosts /etc/resolv.conf /etc/localtime
BindReadOnlyPaths=/etc/ssl -/etc/ca-certificates /etc/alternatives /etc/ld.so.cache /etc/ld.so.conf /etc/ld.so.conf.d
BindReadOnlyPaths=/etc/pam.d /etc/security /etc/login.defs /etc/environment /etc/systemd /etc/machine-id -/etc/protocols -/etc/services -/etc/ethertypes
InaccessiblePaths=${hidden[*]}
UNIT

  # Docker ohne root, eigene Programme neben denen des Systems.
  if [ "$(cat "$RUNNER_LIB/docker/.version" 2>/dev/null)" != "$RUNNER_DOCKER_VERSION" ]; then
    local arch tmp name; arch="$(uname -m)"; tmp="$(mktemp -d)"
    for name in "docker-$RUNNER_DOCKER_VERSION" "docker-rootless-extras-$RUNNER_DOCKER_VERSION"; do
      curl -fsSL --retry 3 -o "$tmp/$name.tgz" "$RUNNER_DOCKER_URL/$arch/$name.tgz" || die "$name ließ sich nicht laden. Prüfe RUNNER_DOCKER_VERSION und die Verbindung zu download.docker.com."
      say "$(cd "$tmp" && sha256sum "$name.tgz")"
      tar -xzf "$tmp/$name.tgz" -C "$tmp" --no-same-owner
    done
    install -m 0755 "$tmp"/docker/* "$tmp"/docker-rootless-extras/* "$RUNNER_LIB/docker/"
    printf '%s\n' "$RUNNER_DOCKER_VERSION" > "$RUNNER_LIB/docker/.version"
    rm -rf "$tmp"
  fi
  write "$RUNNER_LIB/daemon.json" 0644 <<JSON
{
  "data-root": "$RUNNER_ROOT/docker",
  "group": "$RUNNER_CONTAINER_UID",
  "ip": "127.0.0.1",
  "default-address-pools": [{ "base": "10.201.0.0/16", "size": 24 }],
  "log-driver": "json-file",
  "log-opts": { "max-size": "10m", "max-file": "2" },
  "max-concurrent-downloads": 8,
  "builder": { "gc": { "enabled": true, "policy": [{ "all": true, "maxUsedSpace": "${RUNNER_BUILD_CACHE_GB}GB" }] } }
}
JSON
  write /etc/systemd/user/ci-docker.service 0644 <<UNIT
[Unit]
Description=Docker ohne root für die CI-Runner
ConditionUser=$RUNNER_UID

[Service]
Type=notify
NotifyAccess=all
Environment=PATH=$RUNNER_LIB/docker:/usr/sbin:/usr/bin:/sbin:/bin
Environment=HOME=$RUNNER_ROOT/home
Environment=DOCKERD_ROOTLESS_ROOTLESSKIT_NET=slirp4netns
Environment=DOCKERD_ROOTLESS_ROOTLESSKIT_PORT_DRIVER=builtin
Environment=DOCKERD_ROOTLESS_ROOTLESSKIT_DISABLE_HOST_LOOPBACK=true
# Mit der Vorgabe „true“ steckt „--network host“ im Netz des Servers. So ist es das eigene Netz dieses Docker, in dem die
# Runner ihre Container über deren Adresse und über 127.0.0.1 erreichen.
Environment=DOCKERD_ROOTLESS_ROOTLESSKIT_DETACH_NETNS=false
ExecStart=$RUNNER_LIB/docker/dockerd-rootless.sh --config-file $RUNNER_LIB/daemon.json
ExecReload=/bin/kill -s HUP \$MAINPID
Restart=always
RestartSec=5
TimeoutStartSec=120
Delegate=yes
KillMode=mixed
LimitNOFILE=1048576

[Install]
WantedBy=default.target
UNIT

  local needs_restart="$CHANGED" # das Aufräumen läuft für sich, Docker bleibt bei einer Änderung daran stehen
  write "$RUNNER_LIB/clean.sh" 0755 <<CLEAN
#!/usr/bin/env bash
# Räumt im Docker der CI-Runner auf: Container abgebrochener Läufe, danach Netze, Volumes und Abbilder ohne Nutzer.
# Die Runner selbst tragen das Label ci-runner und bleiben stehen. Diese Datei schreibt setup.sh.
set -uo pipefail
PATH=$RUNNER_LIB/docker:/usr/bin:/bin
limit=\$((\$(date +%s) - $RUNNER_CONTAINER_MAX_HOURS * 3600))
old() { [ "\$(date -d "\$1" +%s)" -lt "\$limit" ]; }
docker ps -aq --no-trunc | while read -r id; do
  IFS='|' read -r created name own < <(docker inspect -f '{{.Created}}|{{.Name}}|{{index .Config.Labels "ci-runner"}}' "\$id" 2>/dev/null) || continue
  [ -z "\$own" ] && old "\$created" || continue
  docker rm --force --volumes "\$id" > /dev/null && echo "Container \${name#/} entfernt (angelegt \$created)"
done
docker network prune --force --filter until=${RUNNER_CONTAINER_MAX_HOURS}h
# Benannte Volumes nur nach Alter: Ein laufender Test benutzt seine Volumes nicht jeden Augenblick.
docker volume ls -q --filter dangling=true | while read -r name; do
  created="\$(docker volume inspect -f '{{.CreatedAt}}' "\$name" 2>/dev/null)" || continue
  [ "\$name" != ci-cache ] && old "\$created" || continue
  docker volume rm "\$name" > /dev/null && echo "Volume \$name entfernt (angelegt \$created)"
done
docker image prune --all --force --filter until=${RUNNER_IMAGE_KEEP_HOURS}h
CLEAN
  write "/etc/systemd/system/$UNIT_CLEAN.service" 0644 <<UNIT
[Unit]
Description=Reste der CI-Runner entfernen
Requisite=user@$RUNNER_UID.service
After=user@$RUNNER_UID.service

[Service]
Type=oneshot
User=$RUNNER_USER
Environment=DOCKER_HOST=unix:///run/user/$RUNNER_UID/docker.sock
ExecStart=$RUNNER_LIB/clean.sh
UNIT
  write "/etc/systemd/system/$UNIT_CLEAN.timer" 0644 <<UNIT
[Unit]
Description=Stündlich Reste der CI-Runner entfernen

[Timer]
OnCalendar=*-*-* *:20:00
RandomizedDelaySec=5m
Persistent=true

[Install]
WantedBy=timers.target
UNIT


  # Nach einem Neustart des Servers ist der Platz leer: Dieser Dienst baut das Abbild der Runner und startet sie wieder.
  local file
  for file in settings.sh runner.sh Dockerfile start.sh clean-job.sh; do write "$RUNNER_LIB/src/$file" "$([ "${file%.sh}" = "$file" ] && echo 0644 || echo 0755)" < "$HERE/$file"; done
  write "/etc/systemd/system/$UNIT_START" 0644 <<UNIT
[Unit]
Description=CI-Runner starten
Wants=network-online.target user@$RUNNER_UID.service
After=network-online.target user@$RUNNER_UID.service $UNIT_FIREWALL
ConditionDirectoryNotEmpty=$RUNNER_STATE_DIR/runners

[Service]
Type=oneshot
ExecStart=$RUNNER_LIB/src/runner.sh start
TimeoutStartSec=45min
Restart=on-failure
RestartSec=2min

[Install]
WantedBy=multi-user.target
UNIT
  CHANGED="$needs_restart"

  systemctl daemon-reload
  systemctl --quiet --global enable ci-docker.service
  if [ "$CHANGED" -eq 1 ] && systemctl --quiet is-active "user@$RUNNER_UID.service"; then
    # Neue Grenzen gelten erst nach einem Neustart. Laufende Jobs enden dabei. Der Start wartet, bis der alte Lauf
    # restlos beendet ist; systemd bricht ihn sonst mit „status=219/CGROUP“ ab.
    say "Die Einstellungen haben sich geändert: Docker der Runner startet neu."
    systemctl stop "user@$RUNNER_UID.service"
    for _ in $(seq 50); do [ -d "/sys/fs/cgroup/user.slice/user-$RUNNER_UID.slice/user@$RUNNER_UID.service" ] || break; sleep 0.2; done
    systemctl restart "$UNIT_DISK" "$UNIT_FIREWALL"
  fi
  systemctl enable --quiet --now "$UNIT_DISK" "$UNIT_FIREWALL" "$UNIT_CLEAN.timer"
  systemctl enable --quiet "$UNIT_START"
  loginctl enable-linger "$RUNNER_USER"
  systemctl reset-failed "user@$RUNNER_UID.service" 2>/dev/null || true
  systemctl start "user@$RUNNER_UID.service"
  as_runner systemctl --user start ci-docker.service || { journalctl --no-pager -n 40 _UID="$RUNNER_UID" >&2; die "Docker der Runner startet nicht. Die letzten Meldungen stehen darüber."; }
  as_runner docker version --format 'Docker {{.Server.Version}} läuft ohne root unter '"$RUNNER_USER"
}

FAILURES=0
report() { if [ "$1" -eq 0 ]; then say "OK    $2"; else say "FEHLT $2"; FAILURES=$((FAILURES + 1)); fi; }

check() {
  local seen port open=() blocked=0 path code
  set +e # jede Prüfung meldet ihr Ergebnis selbst
  [ "$(id -nG "$RUNNER_USER")" = "$RUNNER_USER" ]; report $? "$RUNNER_USER ist in keiner weiteren Gruppe"
  [ "$(passwd -S "$RUNNER_USER" | awk '{print $2}')" = L ]; report $? "das Kennwort ist gesperrt"
  code=0; runuser -u "$RUNNER_USER" -- sudo -n true >/dev/null 2>&1 || code=$?
  [ "$code" -ne 0 ]; report $? "sudo ist nicht erlaubt"
  [[ "$(as_runner docker info --format '{{.SecurityOptions}}')" == *rootless* ]]; report $? "Docker läuft ohne root"

  # So viel sieht ein Job im schlimmsten Fall: ein Container mit allen Rechten und dem ganzen Dateisystem des Servers. Die
  # letzte Zeile „vollständig“ belegt, dass der Container wirklich lief.
  local foreign; foreign="$(ps -eo pid=,uid=,args= | awk -v own="$RUNNER_UID" '$2 != own && $2 < 100000 && $3 !~ /^\[/ {printf "%s ", $1}')"
  seen="$(as_runner docker run --rm --privileged --pid=host --network host -v /:/host debian:trixie-slim sh -c '
    for path in /home /srv /opt /mnt /media /var /usr/local /root /boot; do for entry in $(ls -A /host$path 2>/dev/null); do echo "sichtbar $path/$entry"; done; done
    for file in /host/etc/shadow /host/etc/ssh /host/etc/letsencrypt /host/etc/postfix /host/etc/mysql; do [ ! -e "$file" ] || echo "sichtbar ${file#/host}"; done
    for socket in $(find /host/run -type s 2>/dev/null); do echo "socket ${socket#/host}"; done
    for pid in '"$foreign"'; do [ "$(head -c 1 /proc/$pid/environ 2>/dev/null | wc -c)" -eq 0 ] || echo "prozess $pid"; done
    echo vollständig' 2>&1)"
  [[ "$seen" == *vollständig ]]; report $? "Prüfcontainer mit vollen Rechten lief"
  # Erlaubt sind nur der eigene Platz, die Programme der Runner und das leere eigene /var/tmp.
  path="$(grep '^sichtbar' <<< "$seen" | grep -vxE "sichtbar ($RUNNER_ROOT|${RUNNER_LIB%/*}|/var/tmp)")"
  [ -z "$path" ]; report $? "Daten des Servers sind unsichtbar${path:+ – sichtbar bleiben: $(tr '\n' ' ' <<< "$path")}"
  path="$(grep '^socket' <<< "$seen" | grep -vE "/user/$RUNNER_UID/|/systemd/(notify$|journal/)|/run/containerd/s/")"
  [ -z "$path" ]; report $? "Sockets anderer Dienste sind unsichtbar${path:+ – sichtbar bleiben: $(tr '\n' ' ' <<< "$path")}"
  path="$(grep -c '^prozess' <<< "$seen")"
  [ -n "$foreign" ] && [ "$path" -eq 0 ]; report $? "Umgebung fremder Prozesse ist gesperrt ($(wc -w <<< "$foreign") geprüft)"

  # Auch „--network host“ führt nur in das Netz dieses Docker: Keine Adresse des Servers taucht darin auf.
  seen="$(as_runner docker run --rm --network host debian:trixie-slim sh -c 'cat /proc/net/fib_trie /proc/net/if_inet6; echo vollständig' 2>&1)"
  path=''; for host in $(hostname -I); do case "$host" in *:*) ;; *) ! grep -qwF -- "$host" <<< "$seen" || path+=" $host" ;; esac; done
  [[ "$seen" == *vollständig ]] && [ -z "$path" ]; report $? "die Runner haben ihr eigenes Netz${path:+ – darin stehen Adressen des Servers:$path}"

  # Lokale Dienste: Was root auf 127.0.0.1 erreicht, darf der Benutzer der Runner nicht erreichen.
  reach() { "$@" timeout 1 bash -c "exec 3<>/dev/tcp/$host/$port" 2>/dev/null; }
  local host=127.0.0.1
  for port in $(ss -Hltn | awk '{print $4}' | sed 's/.*://' | sort -un); do [ "$port" != 53 ] && reach env && open+=("$port"); done
  for port in "${open[@]}"; do if reach as_runner; then say "      Port $port ist offen"; else blocked=$((blocked + 1)); fi; done
  [ "${#open[@]}" -gt 0 ] && [ "$blocked" -eq "${#open[@]}" ]; report $? "lokale Dienste sind gesperrt ($blocked von ${#open[@]} offenen Ports)"
  # Mail: Ein Ziel, das root erreicht, bleibt für die Runner zu.
  host="$(getent ahostsv4 "$RUNNER_CHECK_MAIL_HOST" | awk 'NR==1{print $1}')"; open=(); blocked=0
  for port in $RUNNER_BLOCKED_PORTS; do reach env && open+=("$port"); done
  for port in "${open[@]}"; do reach as_runner || blocked=$((blocked + 1)); done
  [ "${#open[@]}" -gt 0 ] && [ "$blocked" -eq "${#open[@]}" ]; report $? "Mailversand nach außen ist gesperrt ($blocked von ${#open[@]} erreichbaren Ports: ${open[*]})"
  as_runner docker run --rm debian:trixie-slim timeout 5 bash -c 'exec 3<>/dev/tcp/github.com/443'; report $? "das Internet ist aus den Containern erreichbar"

  say "--- Grenzen"
  systemctl show "user-$RUNNER_UID.slice" -p CPUQuotaPerSecUSec -p CPUWeight -p MemoryHigh -p MemoryMax -p MemorySwapMax -p TasksMax | sed 's/^/      /'
  df -h "$RUNNER_ROOT" | sed 's/^/      /'
  zramctl --output NAME,ALGORITHM,DISKSIZE,DATA,TOTAL,MEM-LIMIT "$(findmnt -n -o SOURCE "$RUNNER_ROOT")" | sed 's/^/      /'
  [ "$FAILURES" -eq 0 ] || die "$FAILURES Prüfung(en) nicht bestanden."
  say "Alle Prüfungen bestanden."
}

remove() {
  [ "${2:-}" = --yes ] || die "Das hält alle Runner an und löscht ihre Anmeldung samt Zwischenspeicher. Entferne vorher die Runner bei GitHub (runner.sh unregister) und bestätige mit: $0 remove --yes"
  loginctl disable-linger "$RUNNER_USER" || true
  systemctl stop "user@$RUNNER_UID.service" || true
  systemctl disable --quiet --now "$UNIT_START" "$UNIT_CLEAN.timer" "$UNIT_FIREWALL" "$UNIT_DISK" || true
  systemctl --quiet --global disable ci-docker.service || true
  rm -f "/etc/systemd/system/$UNIT_START" "/etc/systemd/system/$UNIT_DISK" "/etc/systemd/system/$UNIT_FIREWALL" "/etc/systemd/system/$UNIT_CLEAN.service" "/etc/systemd/system/$UNIT_CLEAN.timer" /etc/systemd/user/ci-docker.service
  rm -f "$SLICE_DIR/50-ci-runner.conf" "$MANAGER_DIR/50-ci-runner.conf"; rmdir "$SLICE_DIR" "$MANAGER_DIR" 2>/dev/null || true
  systemctl daemon-reload
  userdel "$RUNNER_USER" || true
  rmdir "$RUNNER_ROOT" 2>/dev/null || true
  rm -rf "${RUNNER_STATE_DIR:?}" "${RUNNER_LIB:?}"
  say "Entfernt. Die Pakete uidmap und slirp4netns bleiben installiert, /etc/ci-runner.conf bleibt liegen."
}

case "${1:-setup}" in
  setup) setup ;;
  check) check ;;
  remove) remove "$@" ;;
  *) die "Unbekannter Aufruf „$1“. Möglich sind: setup, check, remove --yes" ;;
esac
