# balancer: Verteiler für alle Adressen der Sender. Ein statisches Programm auf einem schlanken Debian.

ARG RUST_IMAGE=rust:1-slim-trixie
ARG DEBIAN_IMAGE=debian:trixie-slim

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
