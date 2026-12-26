# Abbild von control: FrankenPHP (Caddy mit PHP 8.4) liefert Oberfläche, API und statische Dateien aus einem Prozess.
# Dasselbe Abbild läuft als Worker (`worker`), als Mitschnitt (`recorder`) und für Migrationen (`migrate`), siehe docker/entrypoint.sh.
# Bauen aus der Wurzel des Repositorys: docker build -f control/docker/Dockerfile .

# Basisabbilder mit festem Stand (Tag und Digest). Dependabot pflegt die FROM-Zeilen der Stufen „…-pinned“; ein
# Build-Argument ersetzt eine Vorgabe bei Bedarf durch ein anderes Abbild, etwa aus einem Spiegel.
ARG NODE_IMAGE=node-pinned
ARG COMPOSER_IMAGE=composer-pinned
ARG PHP_IMAGE=php-pinned

FROM node:24-trixie-slim@sha256:fc3d17e5f2086c620cceb5410af6a7b1e44e6e3079865fbd991101784c896fe6 AS node-pinned
FROM composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer-pinned
FROM dunglas/frankenphp:1-php8.4-trixie@sha256:50b1f31c3e88c9e5fb76e7e3892fe0bb2e40fc5262fbb45de81d678b865a5e6b AS php-pinned

FROM ${NODE_IMAGE} AS frontend
WORKDIR /build/frontend
COPY control/frontend/package.json control/frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY control/frontend/ ./
RUN mkdir -p /build/public && npx vite build && npx vite build --config vite.player.config.ts && npx vite build --config vite.player-hls.config.ts \
 && npx vite build --config vite.player-video.config.ts \
 && node scripts/size-player.mjs

FROM ${COMPOSER_IMAGE} AS composer

FROM composer AS vendor
WORKDIR /build
COPY control/composer.json control/composer.lock control/symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist --ignore-platform-reqs

# Paket mit den Dateien eines Edge-Servers (deploy/edge samt der Vector-Konfiguration und der Protokolldrehung des
# Origin). control liefert es unter /api/edge/bundle an neue Edge-Server aus; so passen die Dateien immer zur Version.
# Zeiten und Besitzer sind fest, damit gleicher Inhalt dieselbe Datei ergibt.
FROM ${PHP_IMAGE} AS edge-bundle
COPY deploy/edge/ /bundle/
COPY deploy/origin/vector/vector.yaml deploy/origin/logrotate.sh /bundle/
RUN rm -rf /bundle/tests /bundle/README.md /bundle/cloud-init.yaml.tmpl \
 && chmod 0755 /bundle/setup.sh /bundle/icecast/entrypoint.sh \
 && tar -czf /edge-bundle.tar.gz --sort=name --owner=0 --group=0 --numeric-owner --mtime=@0 -C /bundle .

FROM ${PHP_IMAGE} AS app
RUN apt-get update \
 && apt-get install -y --no-install-recommends ffmpeg curl \
 && rm -rf /var/lib/apt/lists/* \
 && install-php-extensions gd pdo_pgsql intl opcache zip
ENV APP_ENV=prod \
    APP_DEBUG=0 \
    FFMPEG_BIN=/usr/bin/ffmpeg \
    FALLBACK_DIR=/fallback \
    RECORDINGS_DIR=/recordings \
    RECORDINGS_SENDFILE=1 \
    SETUP_CODE_PATH=/app/var/setup-code \
    APP_CACHE_DIR=/app/cache \
    PHP_TIMEZONE=Europe/Berlin \
    PHP_UPLOAD_MAX_FILESIZE=60M \
    PHP_POST_MAX_SIZE=64M \
    PHP_MEMORY_LIMIT=256M
COPY control/docker/php.ini $PHP_INI_DIR/conf.d/zz-control.ini
COPY control/docker/Caddyfile /etc/frankenphp/Caddyfile
COPY control/docker/entrypoint.sh /usr/local/bin/control-entrypoint
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY control/ ./
# /api/meta und die Seitenleiste nennen die Version aus dieser Datei; sie liegt im Wurzelverzeichnis des Repositorys.
COPY VERSION ./VERSION
COPY --from=vendor /build/vendor ./vendor
COPY --from=frontend /build/public/app ./public/app
COPY --from=frontend /build/public/player ./public/player
COPY --from=edge-bundle /edge-bundle.tar.gz ./edge-bundle.tar.gz
# check-platform-reqs bricht den Bau ab, wenn dem Abbild eine PHP-Erweiterung aus composer.json fehlt.
# Der Zwischenspeicher liegt unter /app/cache im Abbild, nicht im Volume für /app/var: Jede Version bringt ihren eigenen mit.
RUN rm -rf frontend tests var .env.local .env.test phpunit.dist.xml phpstan.dist.neon bin/dev-router.php \
 && mkdir -p var/log cache /fallback /geoip /recordings \
 && composer check-platform-reqs --no-dev --no-interaction \
 && composer dump-autoload --no-dev --classmap-authoritative --no-interaction \
 && APP_SECRET=build-only php bin/console cache:warmup --no-optional-warmers \
 && chmod 0755 /usr/local/bin/control-entrypoint \
 && useradd --system --uid 10002 --home-dir /app --shell /usr/sbin/nologin control \
 && chown -R control:control var cache /fallback /geoip /recordings /data /config
USER control
EXPOSE 8080
HEALTHCHECK --interval=15s --timeout=3s --start-period=20s CMD ["curl", "-fsS", "-o", "/dev/null", "http://127.0.0.1:8080/healthz"]
ENTRYPOINT ["/usr/local/bin/control-entrypoint"]
CMD ["web"]
