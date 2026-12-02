#syntax=docker/dockerfile:1

# Versions (tag + digest; Renovate keeps both up to date)
FROM dunglas/frankenphp:1-php8.4@sha256:61ea4bb945e3a85826e28df012cbcea3ef7f0d73c993f6c700b872e99c0f9f4b AS frankenphp_upstream
FROM oven/bun:1.4.5@sha256:3aa040e5445efa09d75bb428a64ba50db13e2b3ac9b6b0c7f145615f62b2ee18 AS bun_upstream

# The different stages of this Dockerfile are meant to be built into separate images
# https://docs.docker.com/develop/develop-images/multistage-build/#stop-at-a-specific-build-stage
# https://docs.docker.com/compose/compose-file/#target


# Frontend toolchain. Also the dev "assets" Compose service (project bind-mounted, see compose.override.yaml).
FROM bun_upstream AS assets_base

WORKDIR /app


# Production asset build (Webpack Encore). It needs nothing from vendor/: assets/controllers.json is empty and
# package.json has no "file:vendor/..." dependencies. If Symfony UX packages are added, copy vendor/ (or the
# needed packages) into this stage first.
FROM assets_base AS assets_build

COPY --link package.json bun.lock ./
RUN --mount=type=cache,target=/root/.bun/install/cache \
	bun install --frozen-lockfile

# Tailwind scans the project for class names, so templates and sources are part of the build input.
COPY --link webpack.config.js postcss.config.mjs ./
COPY --link assets/ assets/
COPY --link templates/ templates/
COPY --link src/ src/
RUN bun run build



# Base FrankenPHP image: what the application needs at runtime, and nothing else (it is the base of the production image)
FROM frankenphp_upstream AS frankenphp_base

WORKDIR /app

VOLUME /app/var/

# persistent / runtime deps (tesseract-ocr: reads the card number for the second opinion, English data only)
# hadolint ignore=DL3008
RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends \
		file \
		curl \
		ca-certificates \
		tesseract-ocr \
	; \
	rm -rf /var/lib/apt/lists/*; \
	install-php-extensions \
		apcu \
		intl \
		opcache \
		zip \
		gd \
		mongodb \
		bcmath \
	;

ENV PHP_INI_SCAN_DIR=":$PHP_INI_DIR/app.conf.d"

###> recipes ###
###> doctrine/mongodb-odm-bundle ###
# The mongodb extension is installed with the other extensions above (latest 2.x; composer.json needs ^2.5).
###< doctrine/mongodb-odm-bundle ###
###> doctrine/doctrine-bundle ###
RUN install-php-extensions pdo_pgsql
###< doctrine/doctrine-bundle ###
###< recipes ###

COPY --link frankenphp/conf.d/10-app.ini $PHP_INI_DIR/app.conf.d/
COPY --link --chmod=755 frankenphp/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
COPY --link frankenphp/Caddyfile /etc/frankenphp/Caddyfile

ENTRYPOINT ["docker-entrypoint"]

HEALTHCHECK --start-period=60s CMD curl http://localhost:2019/metrics --silent --show-error --fail --output /dev/null || exit 1
CMD [ "frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile" ]

# Build tooling (Composer, git): the base of the dev image and of the production build stage. Never shipped.
FROM frankenphp_base AS frankenphp_tools

# hadolint ignore=DL3008
RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends git; \
	rm -rf /var/lib/apt/lists/*; \
	install-php-extensions @composer

RUN git config --global --add safe.directory /app

# https://getcomposer.org/doc/03-cli.md#composer-allow-superuser
ENV COMPOSER_ALLOW_SUPERUSER=1

# Dev FrankenPHP image
FROM frankenphp_tools AS frankenphp_dev

ENV APP_ENV=dev
ENV XDEBUG_MODE=off
ENV FRANKENPHP_WORKER_CONFIG=watch

# Backup targets of the Makefile (pg_dump, psql) run in this image only.
# hadolint ignore=DL3008
RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends postgresql-client; \
	rm -rf /var/lib/apt/lists/*

# MongoDB database tools (mongodump/mongorestore for the backup targets). Pinned version and checksum per
# architecture; MongoDB publishes no Debian build for arm64, the Ubuntu one is a static Go binary.
ARG TARGETARCH
ARG MONGODB_TOOLS_VERSION=100.9.4
ARG MONGODB_TOOLS_SHA256_AMD64=f7563a232989f7dec41c9527972fdd195445e7bdc62360005c66ec37cdc9f62c
ARG MONGODB_TOOLS_SHA256_ARM64=1541163c55510bb1e578b0cae2b7d66446470cd251f8934959738d47ba20daff
RUN set -eux; \
	case "${TARGETARCH}" in \
		amd64) platform=debian12-x86_64; sha256="${MONGODB_TOOLS_SHA256_AMD64}" ;; \
		arm64) platform=ubuntu2204-arm64; sha256="${MONGODB_TOOLS_SHA256_ARM64}" ;; \
		*) echo "Unsupported architecture: ${TARGETARCH}" >&2; exit 1 ;; \
	esac; \
	dir="mongodb-database-tools-${platform}-${MONGODB_TOOLS_VERSION}"; \
	curl -fsSL -o /tmp/mongodb-tools.tgz "https://fastdl.mongodb.org/tools/db/${dir}.tgz"; \
	echo "${sha256}  /tmp/mongodb-tools.tgz" > /tmp/mongodb-tools.sha256; \
	sha256sum -c /tmp/mongodb-tools.sha256; \
	tar -xzf /tmp/mongodb-tools.tgz -C /tmp; \
	install -m 0755 "/tmp/${dir}/bin/mongodump" "/tmp/${dir}/bin/mongorestore" /usr/local/bin/; \
	rm -rf /tmp/mongodb-tools.tgz /tmp/mongodb-tools.sha256 "/tmp/${dir}"; \
	mongodump --version

RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

RUN set -eux; \
	install-php-extensions \
		xdebug \
	;

COPY --link frankenphp/conf.d/20-app.dev.ini $PHP_INI_DIR/app.conf.d/

CMD [ "frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile", "--watch" ]

# Production build stage: installs vendors, builds the autoloader and the compiled environment. Only /app is copied
# into the production image, so Composer and git stay behind.
FROM frankenphp_tools AS frankenphp_prod_build

ENV APP_ENV=prod

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --link frankenphp/conf.d/20-app.prod.ini $PHP_INI_DIR/app.conf.d/

# prevent the reinstallation of vendors at every changes in the source code
COPY --link composer.* symfony.* ./
RUN set -eux; \
	composer install --no-cache --prefer-dist --no-dev --no-autoloader --no-scripts --no-progress

# copy sources (public/build is excluded from the build context, see .dockerignore). The frontend tooling files only
# serve the assets_build stage; assets/ stays because StimulusBundle reads assets/controllers.json.
COPY --link --exclude=frankenphp/ --exclude=bun.lock --exclude=package.json --exclude=postcss.config.mjs --exclude=webpack.config.js . ./

# built frontend assets (Encore runs in strict mode: every page fails without them)
COPY --link --from=assets_build /app/public/build public/build

RUN set -eux; \
	mkdir -p var/cache var/log var/share; \
	composer dump-autoload --classmap-authoritative --no-dev; \
	composer dump-env prod; \
	composer run-script --no-dev post-install-cmd; \
	if [ -f importmap.php ]; then \
		php bin/console asset-map:compile; \
	fi; \
	chmod +x bin/console; sync

# Prod FrankenPHP image
FROM frankenphp_base AS frankenphp_prod

ENV APP_ENV=prod

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --link frankenphp/conf.d/20-app.prod.ini $PHP_INI_DIR/app.conf.d/

COPY --link --from=frankenphp_prod_build /app /app

# Run as an unprivileged user (FrankenPHP's non-root recipe, https://frankenphp.dev/docs/docker/#running-as-a-non-root-user).
# The application files stay owned by root and read-only for the app user; only the Caddy state and var/ are writable.
# frankenphp needs CAP_NET_BIND_SERVICE to listen on ports 80 and 443.
# hadolint ignore=DL3008
RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends libcap2-bin; \
	rm -rf /var/lib/apt/lists/*; \
	useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin app; \
	setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp; \
	mkdir -p /config/caddy /data/caddy; \
	chown -R app:app /config/caddy /data/caddy /app/var

USER app
