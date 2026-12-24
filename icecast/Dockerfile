# Origin-Icecast der Plattform. Die Konfiguration entsteht beim Start aus Umgebungsvariablen. Neben Icecast läuft der
# standby-feeder: Er speist je Stream einen Ausweich-Mount mit Stille, damit Hörer einen Neustart des Encoders überstehen.

# Basisabbilder mit festem Stand (Tag und Digest). Dependabot pflegt die FROM-Zeilen der Stufen „…-pinned“; ein
# Build-Argument ersetzt eine Vorgabe bei Bedarf durch ein anderes Abbild, etwa aus einem Spiegel.
ARG RUST_IMAGE=rust-pinned
ARG DEBIAN_IMAGE=debian-pinned

FROM rust:1-slim-trixie@sha256:bdf548b9314415469f081d13981d641e7720fb716ca288af2006993cdf8fd819 AS rust-pinned
FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS debian-pinned

FROM ${RUST_IMAGE} AS feeder-build
WORKDIR /src
COPY services/ ./
# Geladene Pakete und Übersetztes bleiben im Zwischenspeicher des Baus, den alle Rust-Abbilder teilen (je Prozessorart
# einer). cargo erkennt Änderungen nur an der Zeit der Dateien. Deshalb hat immer ein Bau allein Zugriff (locked) und
# setzt die Zeiten des eigenen Quelltexts neu: Die eigenen Programme entstehen jedes Mal frisch, fremde Pakete nur einmal.
ARG TARGETARCH
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,id=cargo-target-${TARGETARCH},target=/src/target,sharing=locked \
    find . -path ./target -prune -o -type f -exec touch {} + && cargo build --release --locked -p standby-feeder && install -D target/release/standby-feeder /out/standby-feeder

FROM ${DEBIAN_IMAGE}
RUN apt-get update \
 && apt-get install -y --no-install-recommends icecast2 gettext-base tini ca-certificates \
 && rm -rf /var/lib/apt/lists/* \
 && mkdir -p /var/log/icecast2 /etc/icecast2 \
 && chown -R icecast2:icecast /var/log/icecast2 /etc/icecast2
COPY --from=feeder-build /out/standby-feeder /usr/local/bin/standby-feeder
COPY icecast/icecast.xml.template /etc/icecast2/icecast.xml.template
COPY icecast/entrypoint.sh /usr/local/bin/icecast-entrypoint
RUN chmod 0755 /usr/local/bin/icecast-entrypoint
USER icecast2
EXPOSE 8000
# /dev/tcp gibt es nur in bash (sh ist hier dash). Gesund heißt: Icecast beantwortet die Statusseite mit 200.
HEALTHCHECK --interval=15s --timeout=3s CMD ["bash", "-c", "exec 3<>/dev/tcp/127.0.0.1/8000 && printf 'GET /status-json.xsl HTTP/1.0\\r\\n\\r\\n' >&3 && head -c 12 <&3 | grep -q ' 200'"]
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/icecast-entrypoint"]
