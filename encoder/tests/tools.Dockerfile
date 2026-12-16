# Hilfsabbild für encoder/tests/integration.sh: ffmpeg als Quelle und Prüfwerkzeug, Python für Stub und Prüfungen.
FROM debian:trixie-slim
RUN apt-get update \
 && apt-get install -y --no-install-recommends ffmpeg python3 curl ca-certificates \
 && rm -rf /var/lib/apt/lists/*
COPY encoder/tests/stub_control.py encoder/tests/checks.py encoder/tests/shout_source.py /opt/it/
COPY encoder/tests/fixtures /opt/it/fixtures
WORKDIR /work
