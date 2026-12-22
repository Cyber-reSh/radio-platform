# Hilfsabbild für encoder/tests/integration.sh: ffmpeg als Quelle und Prüfwerkzeug, Python für Stub und Prüfungen.
# Das Basisabbild steht mit Tag und Digest fest; Dependabot pflegt die Zeile.
FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979
RUN apt-get update \
 && apt-get install -y --no-install-recommends ffmpeg python3 curl ca-certificates \
 && rm -rf /var/lib/apt/lists/*
COPY encoder/tests/stub_control.py encoder/tests/checks.py encoder/tests/shout_source.py /opt/it/
COPY encoder/tests/fixtures /opt/it/fixtures
WORKDIR /work
