# Encoder: Liquidsoap mit FDK-AAC (HE-AAC v1/v2, AAC-LC), FFmpeg und LAME, dazu der encoder-agent.
# FDK-AAC steht unter einer Lizenz, die die Weitergabe einschränkt: Dieses Abbild bleibt privat in GHCR.
#
# Stufen: liquidsoap-build (opam) → liquidsoap-runtime (schlank, für Tests ohne Agent) → agent-build (Rust) → runtime.

ARG LIQUIDSOAP_VERSION=2.4.7
ARG OCAML_IMAGE=ocaml/opam:debian-13-ocaml-5.3
ARG DEBIAN_IMAGE=debian:trixie-slim
ARG RUST_IMAGE=rust:1-slim-trixie

FROM ${OCAML_IMAGE} AS liquidsoap-build
ARG LIQUIDSOAP_VERSION
USER root
# libfdk-aac liegt bei Debian in non-free.
RUN sed -i 's/^Components: main$/Components: main contrib non-free/' /etc/apt/sources.list.d/debian.sources \
 && apt-get update
USER opam
RUN cd ~/opam-repository && git pull -q origin master && opam update -q
RUN opam install -y --confirm-level=unsafe-yes \
      "liquidsoap.${LIQUIDSOAP_VERSION}" fdkaac ffmpeg lame ssl \
 && opam clean -a -c -s --logs
# Laufzeitpakete aus den verknüpften Bibliotheken ableiten, damit die Endstufe genau diese installiert.
RUN set -eu; bin="$(opam var bin)/liquidsoap"; \
    "$bin" --build-config | tee /tmp/build-config.txt; \
    grep -qi 'fdkaac' /tmp/build-config.txt || { echo "Liquidsoap wurde ohne fdkaac gebaut." >&2; exit 1; }; \
    ldd "$bin" | awk '/=> \// {print $3}' | xargs -r -n1 readlink -f | xargs -r dpkg -S 2>/dev/null \
      | cut -d: -f1 | sort -u > /tmp/runtime-packages.txt; \
    cat /tmp/runtime-packages.txt; \
    mkdir -p /tmp/stage; cp "$bin" /tmp/stage/liquidsoap; \
    echo "$(opam var prefix)" > /tmp/stage/prefix

FROM ${DEBIAN_IMAGE} AS liquidsoap-runtime
COPY --from=liquidsoap-build /tmp/runtime-packages.txt /tmp/runtime-packages.txt
RUN sed -i 's/^Components: main$/Components: main contrib non-free/' /etc/apt/sources.list.d/debian.sources \
 && apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates tini $(cat /tmp/runtime-packages.txt) \
 && rm -rf /var/lib/apt/lists/* /tmp/runtime-packages.txt \
 && useradd --system --uid 10001 --home-dir /var/lib/encoder --create-home encoder
COPY --from=liquidsoap-build /tmp/stage/liquidsoap /usr/local/bin/liquidsoap
# Die Standardbibliothek von Liquidsoap liegt unter dem opam-Präfix; derselbe Pfad wie beim Bau.
COPY --from=liquidsoap-build /home/opam/.opam/5.3/share/liquidsoap-lang /home/opam/.opam/5.3/share/liquidsoap-lang
# Zeichensätze für Titel aus Shoutcast-Quellen (Latin-1 nach UTF-8).
COPY --from=liquidsoap-build /home/opam/.opam/5.3/share/camomile /home/opam/.opam/5.3/share/camomile
# Cache der Standardbibliothek beim Bau anlegen: Ohne ihn prüft Liquidsoap bei jedem Start die ganze Bibliothek neu
# und meldet „Error while loading cache … Permission denied“.
RUN liquidsoap --version && liquidsoap --build-config | grep -qi fdkaac \
 && liquidsoap --cache-stdlib \
 && chmod -R a+rX /home/opam/.opam/5.3/share/liquidsoap-lang
USER encoder
ENTRYPOINT ["/usr/bin/tini", "--"]
CMD ["liquidsoap", "--version"]

FROM ${RUST_IMAGE} AS agent-build
WORKDIR /src
COPY services/ ./
RUN cargo build --release --locked -p encoder-agent

FROM liquidsoap-runtime AS runtime
USER root
COPY --from=agent-build /src/target/release/encoder-agent /usr/local/bin/encoder-agent
RUN mkdir -p /run/encoder /data /fallback && chown encoder:encoder /run/encoder /data
USER encoder
ENV AGENT_SCRIPT_DIR=/run/encoder AGENT_CACHE_PATH=/data/scripts.json LIQUIDSOAP_BIN=/usr/local/bin/liquidsoap ENCODER_FALLBACK_DIR=/fallback
EXPOSE 9100
HEALTHCHECK --interval=15s --timeout=3s CMD ["/usr/local/bin/encoder-agent", "--healthcheck"]
CMD ["/usr/local/bin/encoder-agent"]
