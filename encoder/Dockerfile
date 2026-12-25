# Encoder: Liquidsoap mit FDK-AAC (HE-AAC v1/v2, AAC-LC), FFmpeg und LAME, dazu der encoder-agent.
# FDK-AAC steht unter einer Lizenz, die die Weitergabe einschränkt: Dieses Abbild bleibt privat in GHCR.
#
# Stufen: liquidsoap-build (opam) → liquidsoap-runtime (schlank, für Tests ohne Agent) → agent-build (Rust) → runtime.

ARG LIQUIDSOAP_VERSION=2.4.7

# Basisabbilder mit festem Stand (Tag und Digest). Dependabot pflegt die FROM-Zeilen der Stufen „…-pinned“; ein
# Build-Argument ersetzt eine Vorgabe bei Bedarf durch ein anderes Abbild, etwa aus einem Spiegel.
ARG OCAML_IMAGE=ocaml-pinned
ARG DEBIAN_IMAGE=debian-pinned
ARG RUST_IMAGE=rust-pinned

FROM ocaml/opam:debian-13-ocaml-5.5@sha256:e14c728f9bae325f919f1000c5b9c75e700355e5cf2cb16e2bd52e2592fffb1b AS ocaml-pinned
FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS debian-pinned
FROM rust:1-slim-trixie@sha256:bdf548b9314415469f081d13981d641e7720fb716ca288af2006993cdf8fd819 AS rust-pinned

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
# Der opam-Präfix trägt die OCaml-Version des Basisabbilds. /tmp/stage/root bildet ihn nach, damit die Endstufe die
# Dateien unter demselben Pfad bekommt und die Version nur in der FROM-Zeile steht.
RUN set -eu; bin="$(opam var bin)/liquidsoap"; \
    "$bin" --build-config | tee /tmp/build-config.txt; \
    grep -qi 'fdkaac' /tmp/build-config.txt || { echo "Liquidsoap wurde ohne fdkaac gebaut." >&2; exit 1; }; \
    ldd "$bin" | awk '/=> \// {print $3}' | xargs -r -n1 readlink -f | xargs -r dpkg -S 2>/dev/null \
      | cut -d: -f1 | sort -u > /tmp/runtime-packages.txt; \
    cat /tmp/runtime-packages.txt; \
    mkdir -p /tmp/stage; cp "$bin" /tmp/stage/liquidsoap; \
    prefix="$(opam var prefix)"; echo "$prefix" > /tmp/stage/prefix; \
    mkdir -p "/tmp/stage/root$prefix/share"; \
    cp -a "$prefix/share/liquidsoap-lang" "$prefix/share/camomile" "/tmp/stage/root$prefix/share/"

FROM ${DEBIAN_IMAGE} AS liquidsoap-runtime
COPY --from=liquidsoap-build /tmp/runtime-packages.txt /tmp/runtime-packages.txt
RUN sed -i 's/^Components: main$/Components: main contrib non-free/' /etc/apt/sources.list.d/debian.sources \
 && apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates tini $(cat /tmp/runtime-packages.txt) \
 && rm -rf /var/lib/apt/lists/* /tmp/runtime-packages.txt \
 && useradd --system --uid 10001 --home-dir /var/lib/encoder --create-home encoder
COPY --from=liquidsoap-build /tmp/stage/liquidsoap /usr/local/bin/liquidsoap
# Die Standardbibliothek von Liquidsoap und die Zeichensätze für Titel aus Shoutcast-Quellen (Latin-1 nach UTF-8)
# liegen unter dem opam-Präfix; die Endstufe bekommt beide unter demselben Pfad wie beim Bau.
COPY --from=liquidsoap-build /tmp/stage/root/ /
COPY --from=liquidsoap-build /tmp/stage/prefix /usr/local/share/liquidsoap/prefix
# Cache der Standardbibliothek beim Bau anlegen: Ohne ihn prüft Liquidsoap bei jedem Start die ganze Bibliothek neu
# und meldet „Error while loading cache … Permission denied“.
RUN set -eu; prefix="$(cat /usr/local/share/liquidsoap/prefix)"; \
    test -d "$prefix/share/liquidsoap-lang" && test -d "$prefix/share/camomile" \
      || { echo "Unter $prefix/share fehlen liquidsoap-lang oder camomile aus der Baustufe." >&2; exit 1; }; \
    liquidsoap --version; liquidsoap --build-config | grep -qi fdkaac; \
    liquidsoap --cache-stdlib; \
    chmod -R a+rX "$prefix/share/liquidsoap-lang"
USER encoder
ENTRYPOINT ["/usr/bin/tini", "--"]
CMD ["liquidsoap", "--version"]

FROM ${RUST_IMAGE} AS agent-build
WORKDIR /src
COPY services/ ./
# Geladene Pakete und Übersetztes bleiben im Zwischenspeicher des Baus, den alle Rust-Abbilder teilen (je Prozessorart
# einer). cargo erkennt Änderungen nur an der Zeit der Dateien. Deshalb hat immer ein Bau allein Zugriff (locked) und
# setzt die Zeiten des eigenen Quelltexts neu: Die eigenen Programme entstehen jedes Mal frisch, fremde Pakete nur einmal.
ARG TARGETARCH
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,id=cargo-target-${TARGETARCH},target=/src/target,sharing=locked \
    find . -path ./target -prune -o -type f -exec touch {} + && cargo build --release --locked -p encoder-agent && install -D target/release/encoder-agent /out/encoder-agent

FROM liquidsoap-runtime AS runtime
USER root
COPY --from=agent-build /out/encoder-agent /usr/local/bin/encoder-agent
# /standby nimmt die Stille für die Überbrückung auf; ein neues Volume übernimmt Besitzer und Rechte von hier, und der
# Icecast-Container liest es unter einem anderen Nutzer.
# /hls nimmt Listen und Segmente für HLS auf; der Verteiler liest sie unter einem anderen Nutzer.
RUN mkdir -p /run/encoder /data /fallback /standby /hls && chown encoder:encoder /run/encoder /data /standby /hls && chmod 0755 /standby /hls
USER encoder
ENV AGENT_SCRIPT_DIR=/run/encoder AGENT_CACHE_PATH=/data/scripts.json LIQUIDSOAP_BIN=/usr/local/bin/liquidsoap ENCODER_FALLBACK_DIR=/fallback ENCODER_HLS_DIR=/hls
EXPOSE 9100
HEALTHCHECK --interval=15s --timeout=3s CMD ["/usr/local/bin/encoder-agent", "--healthcheck"]
CMD ["/usr/local/bin/encoder-agent"]
