# Changelog

All notable changes to this project are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- The production image no longer contains Composer, git, `pg_dump`/`psql`, `mongodump`/`mongorestore` or the
  `imagick` extension. They stay in the dev image (the backup targets of the `Makefile` run there); vendors are
  installed in a separate build stage. `bin/release-check.sh prod` asserts that the tools are absent.
- Selenium (the E2E browser) is in the Compose profile `e2e`: `make up` and `make start` no longer pull or start it.
  `make test` starts it itself; CI and `make down` use the profile too.
- Frontend build: `@symfony/webpack-encore` 7, Babel 8, webpack-cli 7 and webpack 5.113 (`bun audit` reports no
  vulnerabilities and the `overrides` pins are gone). `webpack.config.js` is an ES module now; Babel 8 has no
  `core-js` polyfill injection, so `core-js` and `regenerator-runtime` were dropped.

### Removed

- Unused Composer packages and their configuration: `symfony/notifier`, `symfony/doctrine-messenger` (and with it
  `symfony/messenger`; mails are sent synchronously as before), `symfony/web-link`, `symfony/expression-language`,
  `symfony/intl`, `symfony/process` (still installed for the dev tools), `twig/extra-bundle` and
  `tales-from-a-dev/twig-tailwind-extra`.

## [0.1.0] - 2026-12-01

First public release.

### Added

- Card matching by image: a photo is embedded with Voyage `voyage-multimodal-3.5` and matched against the card
  database with MongoDB Atlas Vector Search.
- Camera scan page with automatic capture, a candidate list for uncertain matches, and automatic add to the
  collection for confident matches.
- Card browser (games, sets, cards) and a personal collection.
- Import pipeline for Weiss Schwarz card data (JSON) and a command that generates the embeddings.
- Accounts with email verification. Self-registration is off by default; `app:user:create` and `app:user:verify`
  manage users from the command line.
- Demo mode (`make demo`): try the app without an API key or card data. It uses its own databases, twelve invented
  sample cards and a simulated recognition, and makes no outbound calls.
- Docker setup with FrankenPHP, PostgreSQL and MongoDB: development stack, production image and CI.

### Security and deployment

- Symfony now trusts the reverse proxies listed in `CADDY_TRUSTED_PROXIES` (via `SYMFONY_TRUSTED_PROXIES`, derived by the
  entrypoint), so the login throttling and the registration limiter see the real client IP behind a proxy.
- `tls internal` moved from the Caddyfile to the dev, demo and test stacks. Production uses Caddy's automatic HTTPS for
  `SERVER_NAME` (or `SERVER_NAME=:80` behind a TLS-terminating proxy).
- The production container runs as an unprivileged user. Caddy volumes created by an older root-run container must be
  chowned (or recreated) once.
- `compose.prod.yaml` takes the publish address from `PROD_BIND_ADDRESS` (default all interfaces); the release gate
  binds to 127.0.0.1.
- GitHub Actions are pinned to commit SHAs; the release gate runs actionlint and zizmor; the Postgres image is pinned
  by digest.
- The Weiss Schwarz importer no longer stores the publisher's logo URL, and the game library never loads a remote logo.
- The dev stack really runs in debug mode now (empty `APP_DEBUG` removed); `DEFAULT_URI` comes from `APP_DEFAULT_URI`;
  Doctrine uses `serverVersion=16` everywhere.

### Changed

- The scan page shows `SERVICE ERROR`, `TOO MANY REQUESTS` and `NO MATCH` instead of silently resetting; a failing
  Voyage or MongoDB call answers HTTP 502. An expired session leads to the login page.
- The scan page has a menu with links to the collection, the card browser and log out.
- `make test` creates and migrates the test database first.
- `ai:store:vectorize` takes `--chunk-size` (default 50) and continues after a failing chunk.
- The collection page lost its search form, which never filtered anything; the login form lost "Remember me", which
  had no effect.
- README: credits and third-party notices, phone access, mail in the dev stack, and a start order that makes the
  Voyage key visible to the app.
