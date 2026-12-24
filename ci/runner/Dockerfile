# Abbild der eigenen GitHub-Runner: der Runner und alle Werkzeuge, die die CI sonst bei jedem Lauf neu installiert.
# Es läuft auf einem Docker ohne root (siehe setup.sh) und enthält kein sudo. Gebaut wird es auf dem Server selbst mit
# runner.sh build; veröffentlicht wird es nicht.

# Basisabbilder mit festem Stand (Tag und Digest). Dependabot pflegt die FROM-Zeilen.
FROM node:24-trixie-slim@sha256:fc3d17e5f2086c620cceb5410af6a7b1e44e6e3079865fbd991101784c896fe6 AS node-pinned
FROM composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer-pinned
FROM docker:29-cli@sha256:cc8dfc3346c62e18fef4a763004e6a4a09edbe23c2796b5a531bc416fea27439 AS docker-pinned
FROM rust:1-slim-trixie@sha256:bdf548b9314415469f081d13981d641e7720fb716ca288af2006993cdf8fd819 AS rust-pinned
RUN rustup component add rustfmt clippy

FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979 AS downloads
ARG RUNNER_VERSION=2.339.1
ARG RUNNER_SHA256=54f810059f43463d2caf9d57fec2fc04fab8f57fd207c6d77be57ff7f07ba11f
ARG CARGO_AUDIT_VERSION=0.23.0
ARG CARGO_AUDIT_SHA256=4f01c74ed84b2dffd0b1d37012a62cdf2a92c96e25bdf8eec7fcc0d4d3eb7811
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates curl && rm -rf /var/lib/apt/lists/*
RUN curl -fsSL -o /runner.tgz "https://github.com/actions/runner/releases/download/v$RUNNER_VERSION/actions-runner-linux-x64-$RUNNER_VERSION.tar.gz" \
 && echo "$RUNNER_SHA256  /runner.tgz" | sha256sum -c - \
 && mkdir /runner && tar -xzf /runner.tgz -C /runner && echo "$RUNNER_VERSION" > /runner/.image-version
RUN curl -fsSL -o /audit.tgz "https://github.com/rustsec/rustsec/releases/download/cargo-audit%2Fv$CARGO_AUDIT_VERSION/cargo-audit-x86_64-unknown-linux-musl-v$CARGO_AUDIT_VERSION.tgz" \
 && echo "$CARGO_AUDIT_SHA256  /audit.tgz" | sha256sum -c - \
 && tar -xzf /audit.tgz --strip-components=1 -C /usr/local/bin && cargo-audit --version

FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979
# Kennung des Benutzers im Container; setup.sh gibt derselben Gruppe Zugriff auf den Docker-Socket.
ARG CONTAINER_UID=1001
RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      bash ca-certificates curl file git gettext-base iproute2 jq openssh-client openssl procps python3 rsync tini unzip xz-utils zip \
      build-essential pkg-config \
      ffmpeg chromium fonts-dejavu-core \
      php8.4-cli php8.4-curl php8.4-gd php8.4-intl php8.4-mbstring php8.4-pgsql php8.4-xml php8.4-zip \
      libicu76 liblttng-ust1t64 libkrb5-3 zlib1g \
 && rm -rf /var/lib/apt/lists/* \
 && groupadd --gid "$CONTAINER_UID" runner \
 && useradd --uid "$CONTAINER_UID" --gid runner --create-home --shell /bin/bash runner \
 && install -d -o runner -g runner /cache
COPY --from=node-pinned /usr/local/bin/node /usr/local/bin/node
COPY --from=node-pinned /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx
COPY --from=composer-pinned /usr/bin/composer /usr/local/bin/composer
COPY --from=docker-pinned /usr/local/bin/docker /usr/local/bin/docker
COPY --from=docker-pinned /usr/local/libexec/docker/cli-plugins /usr/local/libexec/docker/cli-plugins
COPY --from=rust-pinned /usr/local/cargo/bin /usr/local/cargo/bin
COPY --from=rust-pinned /usr/local/rustup /usr/local/rustup
COPY --from=downloads /usr/local/bin/cargo-audit /usr/local/cargo/bin/cargo-audit
COPY --from=downloads --chown=runner:runner /runner /opt/actions-runner
COPY --chmod=0755 start.sh clean-job.sh /usr/local/lib/ci/

# Zwischenspeicher der Paketverwaltungen liegen in einem gemeinsamen Volume und überdauern die Läufe.
ENV PATH=/usr/local/cargo/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    LANG=C.UTF-8 \
    RUSTUP_HOME=/usr/local/rustup CARGO_HOME=/cache/cargo CARGO_TARGET_DIR=/cache/cargo-target \
    COMPOSER_CACHE_DIR=/cache/composer npm_config_cache=/cache/npm \
    CHROME_BIN=/usr/bin/chromium \
    ACTIONS_RUNNER_HOOK_JOB_STARTED=/usr/local/lib/ci/clean-job.sh \
    ACTIONS_RUNNER_HOOK_JOB_COMPLETED=/usr/local/lib/ci/clean-job.sh
USER runner
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/lib/ci/start.sh"]
