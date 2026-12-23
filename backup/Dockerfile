# backup: tägliche, verschlüsselte Sicherung auf einen anderen Server (restic) mit pg_dump für PostgreSQL 17.

# Basisabbild mit festem Stand (Tag und Digest). Dependabot pflegt die FROM-Zeile der Stufe „…-pinned“; ein
# Build-Argument ersetzt die Vorgabe bei Bedarf durch ein anderes Abbild, etwa aus einem Spiegel.
ARG ALPINE_IMAGE=alpine-pinned
FROM alpine:3.22@sha256:49340b346798875b5592e5d420241f2f9cfba5f47e62ebb1446a1b34734e898f AS alpine-pinned

FROM ${ALPINE_IMAGE}
RUN apk add --no-cache bash coreutils jq openssh-client-default postgresql17-client restic tini tzdata \
 && mkdir -p /state /work /data/fallback /data/config
COPY backup/radio-backup.sh /usr/local/bin/radio-backup
RUN chmod 0755 /usr/local/bin/radio-backup
VOLUME ["/state", "/work"]
# -g: Beim Anhalten bekommen auch pg_dump und restic das Signal und beenden sich sauber.
ENTRYPOINT ["/sbin/tini", "-g", "--", "/usr/local/bin/radio-backup"]
CMD ["serve"]
