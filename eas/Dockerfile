# eas: Edge Auto Scaler, startet und entfernt Edge-Server je Knotengruppe. Ein statisches Programm auf einem schlanken Debian.

# Basisabbilder mit festem Stand (Tag und Digest). Dependabot pflegt die FROM-Zeilen der Stufen „…-pinned“; ein
# Build-Argument ersetzt eine Vorgabe bei Bedarf durch ein anderes Abbild, etwa aus einem Spiegel.
ARG RUST_IMAGE=rust-pinned
ARG DEBIAN_IMAGE=debian-pinned

FROM rust:1-slim-trixie@sha256:bdf548b9314415469f081d13981d641e7720fb716ca288af2006993cdf8fd819 AS rust-pinned
FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS debian-pinned

FROM ${RUST_IMAGE} AS build
WORKDIR /src
COPY services/ ./
# Geladene Pakete und Übersetztes bleiben im Zwischenspeicher des Baus, den alle Rust-Abbilder teilen (je Prozessorart
# einer). cargo erkennt Änderungen nur an der Zeit der Dateien. Deshalb hat immer ein Bau allein Zugriff (locked) und
# setzt die Zeiten des eigenen Quelltexts neu: Die eigenen Programme entstehen jedes Mal frisch, fremde Pakete nur einmal.
ARG TARGETARCH
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,id=cargo-target-${TARGETARCH},target=/src/target,sharing=locked \
    find . -path ./target -prune -o -type f -exec touch {} + && cargo build --release --locked -p eas && install -D target/release/eas /out/eas

FROM ${DEBIAN_IMAGE} AS runtime
RUN apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates tini \
 && rm -rf /var/lib/apt/lists/* \
 && useradd --system --uid 10006 --no-create-home --shell /usr/sbin/nologin eas
COPY --from=build /out/eas /usr/local/bin/eas
# Startdaten eines Edge-Servers; EAS_CLOUD_INIT_TEMPLATE nennt bei Bedarf eine eigene Vorlage.
COPY deploy/edge/cloud-init.yaml.tmpl /etc/eas/cloud-init.yaml.tmpl
USER eas
ENTRYPOINT ["/usr/bin/tini", "--"]
HEALTHCHECK --interval=15s --timeout=3s CMD ["/usr/local/bin/eas", "--healthcheck"]
CMD ["/usr/local/bin/eas"]
