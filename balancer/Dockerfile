# balancer: Verteiler für alle Adressen der Sender. Ein statisches Programm auf einem schlanken Debian.

# Basisabbilder mit festem Stand (Tag und Digest). Dependabot pflegt die FROM-Zeilen der Stufen „…-pinned“; ein
# Build-Argument ersetzt eine Vorgabe bei Bedarf durch ein anderes Abbild, etwa aus einem Spiegel.
ARG RUST_IMAGE=rust-pinned
ARG DEBIAN_IMAGE=debian-pinned

FROM rust:1-slim-trixie@sha256:bdf548b9314415469f081d13981d641e7720fb716ca288af2006993cdf8fd819 AS rust-pinned
FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS debian-pinned

FROM ${RUST_IMAGE} AS build
WORKDIR /src
COPY services/ ./
RUN cargo build --release --locked -p balancer

FROM ${DEBIAN_IMAGE} AS runtime
RUN apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates tini \
 && rm -rf /var/lib/apt/lists/* \
 && useradd --system --uid 10003 --home-dir /data --shell /usr/sbin/nologin balancer \
 && mkdir -p /data && chown balancer:balancer /data
COPY --from=build /src/target/release/balancer /usr/local/bin/balancer
USER balancer
VOLUME ["/data"]
EXPOSE 8080
ENTRYPOINT ["/usr/bin/tini", "--"]
HEALTHCHECK --interval=15s --timeout=3s CMD ["/usr/local/bin/balancer", "--healthcheck"]
CMD ["/usr/local/bin/balancer"]
