# Origin-Icecast der Plattform. Die Konfiguration entsteht beim Start aus Umgebungsvariablen.
ARG DEBIAN_IMAGE=debian:trixie-slim
FROM ${DEBIAN_IMAGE}
RUN apt-get update \
 && apt-get install -y --no-install-recommends icecast2 gettext-base tini ca-certificates \
 && rm -rf /var/lib/apt/lists/* \
 && mkdir -p /var/log/icecast2 /etc/icecast2 \
 && chown -R icecast2:icecast /var/log/icecast2 /etc/icecast2 \
 && ln -sf /dev/stderr /var/log/icecast2/error.log.stderr
COPY icecast/icecast.xml.template /etc/icecast2/icecast.xml.template
COPY icecast/entrypoint.sh /usr/local/bin/icecast-entrypoint
RUN chmod 0755 /usr/local/bin/icecast-entrypoint
USER icecast2
EXPOSE 8000
# /dev/tcp gibt es nur in bash (sh ist hier dash). Gesund heißt: Icecast beantwortet die Statusseite mit 200.
HEALTHCHECK --interval=15s --timeout=3s CMD ["bash", "-c", "exec 3<>/dev/tcp/127.0.0.1/8000 && printf 'GET /status-json.xsl HTTP/1.0\\r\\n\\r\\n' >&3 && head -c 12 <&3 | grep -q ' 200'"]
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/icecast-entrypoint"]
