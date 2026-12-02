# Configuration for backup destinations (paths inside the php container, the project is mounted at /app in dev)
PG_BACKUP_FILE ?= backup/postgres_backup.sql
MONGO_BACKUP_DIR ?= backup/mongo_backup

# Executables (local)
# Compose reads .env by default; .env.local (uncommitted, created by "make .env.local") overrides it.
# $(shell) instead of $(wildcard): the file may be created earlier in the same make run.
DOCKER_COMP = docker compose --env-file .env $(shell [ -f .env.local ] && echo '--env-file .env.local')

# The assets service writes into the bind mount as the host user (see compose.override.yaml)
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)

# Docker containers
PHP_CONT = $(DOCKER_COMP) exec php

# Executables
PHP      = $(PHP_CONT) php
COMPOSER = $(PHP_CONT) composer
SYMFONY  = $(PHP) bin/console

# Guard for destructive targets: $(call confirm,<what will be deleted>)
define confirm
	@if [ "$(CONFIRM)" != "yes" ]; then \
		echo "Refusing to run '$@': $(1)"; \
		echo "Run it again with CONFIRM=yes to proceed, for example: make $@ CONFIRM=yes"; \
		exit 1; \
	fi
endef

# Misc
.DEFAULT_GOAL = help
.PHONY        : help build up start down logs sh bash test assets assets-watch demo demo-images demo-smoke \
                phpstan ecs ecs-fix rector rector-fix infection quality release-check \
                composer vendor sf cc sf-migrate sf-mongo-indexes sf-money-update sf-setup-database \
                sf-import-ws-jp sf-import-ws-en eval-recognition sample-set \
                export-postgres import-postgres export-mongo import-mongo

## —— Help ——————————————————————————————————————————————————————————————————————
help: ## Outputs this help screen
	@grep -E '(^[a-zA-Z0-9\./_-]+:.*?##.*$$)|(^##)' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}{printf "\033[32m%-30s\033[0m %s\n", $$1, $$2}' | sed -e 's/\[32m##/[33m/'

## —— Setup ———————————————————————————————————————————————————————————————————
# Created once, never overwritten: a fresh clone gets its own random APP_SECRET.
.env.local:
	@umask 077; printf 'APP_SECRET=%s\n' "$$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')" > .env.local
	@echo "Created .env.local with a generated APP_SECRET."

## —— Docker ———————————————————————————————————————————————————————————————————
build: .env.local ## Builds the Docker images (pulls newer base images, uses the layer cache)
	@$(DOCKER_COMP) --profile tools build --pull

up: .env.local ## Start the docker hub in detached mode (no logs)
	@$(DOCKER_COMP) up --detach

start: build assets up ## Build the images and frontend assets, then start the containers

down: ## Stop the docker hub
	@$(DOCKER_COMP) --profile e2e down --remove-orphans

logs: ## Show live logs
	@$(DOCKER_COMP) logs --tail=0 --follow

sh: ## Connect to the FrankenPHP container
	@$(PHP_CONT) sh

bash: ## Connect to the FrankenPHP container via bash so up and down arrows go to previous commands
	@$(PHP_CONT) bash

test: ## Run PHPUnit (starts Selenium, creates and migrates the test database first); pass options with c=, example: make test c="--testsuite=E2E --stop-on-failure"
	@$(eval c ?=)
	@$(DOCKER_COMP) --profile e2e up --detach --wait selenium
	@$(DOCKER_COMP) exec -e APP_ENV=test php bin/console doctrine:database:create --if-not-exists --env=test --no-interaction
	@$(DOCKER_COMP) exec -e APP_ENV=test php bin/console doctrine:migrations:migrate --env=test --no-interaction --allow-no-migration
	@$(DOCKER_COMP) exec -e APP_ENV=test php bin/phpunit $(c)

## —— Demo ————————————————————————————————————————————————————————————————————
# APP_ENV=demo gives the stack its own Postgres and MongoDB database, a simulated card recognition and no
# outbound API call. "make up" afterwards starts the normal environment again (the demo data stays in its databases).
demo: .env.local build assets ## Try the app without any API key: build, start in demo mode, load the sample cards
	@APP_ENV=demo $(DOCKER_COMP) up --detach --wait --wait-timeout 300 php database mongodb
	@APP_ENV=demo $(DOCKER_COMP) exec -T php bin/console app:demo:seed
	@echo ""
	@echo "Demo is ready: https://$$(APP_ENV=demo $(DOCKER_COMP) port php 443 | sed 's/^0\.0\.0\.0:/localhost:/;s/^127\.0\.0\.1:/localhost:/') (accept the self-signed certificate)"
	@echo "Login: demo@example.com / demo-password-2026"
	@echo "Card recognition is simulated: only the sample cards on the scan page are recognised."
	@echo "Back to the normal environment: make up"

demo-smoke: ## Check a running demo (login, sample match, no-match, pages), inside the php container
	@APP_ENV=demo $(DOCKER_COMP) exec -T php sh -c 'bash bin/demo-smoke.sh https://localhost'

demo-images: ## Regenerate the sample card images in demo/images (deterministic, needs the php container)
	@$(DOCKER_COMP) exec php php demo/generate-images.php

## —— Frontend assets ——————————————————————————————————————————————————————————
assets: ## Build the frontend assets once (production build into public/build, runs in the bun container)
	@$(DOCKER_COMP) --profile tools run --rm assets

assets-watch: ## Rebuild the frontend assets (development build) whenever a file changes
	@$(DOCKER_COMP) --profile tools run --rm assets sh -c "bun install --frozen-lockfile && bun run watch"

## —— Code Quality ————————————————————————————————————————————————————————————
phpstan: ## Run PHPStan static analysis
	@$(DOCKER_COMP) exec php php -d memory_limit=512M vendor/bin/phpstan analyse --no-progress

ecs: ## Run ECS coding standard check
	@$(DOCKER_COMP) exec php vendor/bin/ecs check

ecs-fix: ## Run ECS coding standard fix
	@$(DOCKER_COMP) exec php vendor/bin/ecs check --fix

rector: ## Run Rector dry-run
	@$(DOCKER_COMP) exec php vendor/bin/rector --dry-run

rector-fix: ## Run Rector auto-fix
	@$(DOCKER_COMP) exec php vendor/bin/rector

infection: ## Run Infection mutation testing (Xdebug coverage first, then the mutants; a few minutes)
	@$(DOCKER_COMP) exec -e XDEBUG_MODE=coverage -e APP_ENV=test php sh -c 'find var/infection/cov -delete 2>/dev/null; php -d memory_limit=2G vendor/bin/phpunit --order-by=default --testsuite="Project Test Suite" --exclude-source-from-xml-coverage --coverage-xml=var/infection/cov/coverage-xml --log-junit=var/infection/cov/junit.xml'
	@$(DOCKER_COMP) exec -e XDEBUG_MODE=coverage -e APP_ENV=test php php -d memory_limit=2G vendor/bin/infection --no-interaction --coverage=var/infection/cov --skip-initial-tests --show-mutations --threads=4

lint-translations: ## Check the syntax of the translation catalogues (translations/)
	@$(DOCKER_COMP) exec php bin/console lint:translations

quality: ecs phpstan rector lint-translations ## Run all code quality checks (ECS + PHPStan + Rector dry-run + translation lint)

## —— Release gate ——————————————————————————————————————————————————————————————
# Runs on the host (it drives Docker itself). RELEASE_CHECK_WORKTREE=1 includes uncommitted files.
release-check: ## Run the release gate (bin/release-check.sh); mode=static|prod|demo|all (default all)
	@$(eval mode ?= all)
	@bin/release-check.sh $(mode)

## —— Composer ————————————————————————————————————————————————————————————————
composer: ## Run composer, pass the parameter "c=" to run a given command, example: make composer c='req symfony/orm-pack'
	@$(eval c ?=)
	@$(COMPOSER) $(c)

vendor: ## Install vendors according to the current composer.lock file
vendor: c=install --prefer-dist --no-progress --no-interaction
vendor: composer

## —— Symfony ——————————————————————————————————————————————————————————————————
sf: ## List all Symfony commands or pass the parameter "c=" to run a given command, example: make sf c=about
	@$(eval c ?=)
	@$(SYMFONY) $(c)

cc: c=c:c ## Clear the cache
cc: sf

sf-migrate: ## Run the Doctrine migrations
	@$(SYMFONY) doctrine:migrations:migrate

sf-mongo-indexes: ## Create the MongoDB indexes and the vector search index (idempotent; also runs at container start)
	@$(SYMFONY) doctrine:mongodb:schema:create --collection --index --search-index --no-interaction

sf-money-update: ## Fetch the current currency exchange ratios
	@$(SYMFONY) tbbc:money:ratio-fetch

sf-setup-database: ## DESTRUCTIVE: drop and recreate the Postgres schema and the MongoDB collections (needs CONFIRM=yes)
	$(call confirm,this DROPS every table of the Postgres database and every MongoDB collection of the app, including all cards and users)
	@$(SYMFONY) doctrine:schema:drop --force
	@$(SYMFONY) doctrine:schema:create
	@$(SYMFONY) doctrine:mongodb:schema:drop
	@$(SYMFONY) doctrine:mongodb:schema:create

sf-import-ws-jp: ## Import the Weiss Schwarz JP cards from files/WeissSchwarz-JP-DB
	@$(DOCKER_COMP) exec php php -d memory_limit=-1 bin/console app:load-tcg-cards --root files/WeissSchwarz-JP-DB --language=jp

sf-import-ws-en: ## Import the Weiss Schwarz EN cards from files/WeissSchwarz-ENG-DB
	@$(DOCKER_COMP) exec php php -d memory_limit=-1 bin/console app:load-tcg-cards --root files/WeissSchwarz-ENG-DB --language=en

## —— Recognition ——————————————————————————————————————————————————————————————
# Photos must be inside the project folder (the php container sees only that). var/ is a Docker volume of the container;
# for photos from your phone use a folder that Git ignores, for example backup/recognition-photos. See docs/recognition-evaluation.md.
eval-recognition: ## Measure the recognition with a photo folder (PAID Voyage calls, one per photo); dir=<folder with manifest.csv>, options with c=, example: make eval-recognition dir=backup/recognition-photos c="--limit=20 --report=backup/report.csv"
	@test -n "$(dir)" || { echo "Usage: make eval-recognition dir=<folder with photos and manifest.csv> [c=\"--limit=20\"]"; exit 1; }
	@$(DOCKER_COMP) exec php php -d memory_limit=512M bin/console app:recognition:evaluate $(dir) $(c)

sample-set: ## Make a synthetic photo set from the card pictures (no paid call); dir=<folder> (default var/recognition-sample-set), options with c=, example: make sample-set c="--count=50 --difficulty=hard --seed=1"
	@$(DOCKER_COMP) exec php php -d memory_limit=512M bin/console app:recognition:make-sample-set $(dir) $(c)

## —— PostgreSQL ——————————————————————————————————————————————————————————————
# The commands use the DATABASE_URL of the php container. pg_dump and psql reject Symfony's
# "?serverVersion=...&charset=..." query string, hence the ${DATABASE_URL%%\?*}.
export-postgres: ## Export the PostgreSQL database to a file inside the php container (PG_BACKUP_FILE)
	@echo "Exporting PostgreSQL database..."
	@$(DOCKER_COMP) exec php sh -c 'mkdir -p "$$(dirname $(PG_BACKUP_FILE))" && pg_dump "$${DATABASE_URL%%\?*}" --clean --if-exists --no-owner --no-privileges -f $(PG_BACKUP_FILE)'
	@echo "PostgreSQL export complete: $(PG_BACKUP_FILE)"

import-postgres: ## DESTRUCTIVE: restore the PostgreSQL database from PG_BACKUP_FILE (needs CONFIRM=yes)
	$(call confirm,the dump drops and recreates the tables of the PostgreSQL database and replaces their rows with the content of $(PG_BACKUP_FILE))
	@echo "Importing PostgreSQL database from $(PG_BACKUP_FILE)..."
	@$(DOCKER_COMP) exec php sh -c 'psql "$${DATABASE_URL%%\?*}" -v ON_ERROR_STOP=1 -f $(PG_BACKUP_FILE)'
	@echo "PostgreSQL import complete."

## —— MongoDB ——————————————————————————————————————————————————————————————————
# The commands use the MONGODB_URI of the php container.
export-mongo: ## Export the MongoDB database to a directory inside the php container (MONGO_BACKUP_DIR)
	@echo "Exporting MongoDB database..."
	@$(DOCKER_COMP) exec php sh -c 'mkdir -p "$(MONGO_BACKUP_DIR)" && mongodump --uri="$$MONGODB_URI" --out="$(MONGO_BACKUP_DIR)"'
	@echo "MongoDB export complete. Data saved to: $(MONGO_BACKUP_DIR)/"

import-mongo: ## DESTRUCTIVE: restore MongoDB from MONGO_BACKUP_DIR dropping the existing collections (needs CONFIRM=yes)
	$(call confirm,mongorestore --drop first DROPS every MongoDB collection that is present in $(MONGO_BACKUP_DIR) and replaces it with the dump)
	@echo "Importing MongoDB database from $(MONGO_BACKUP_DIR)..."
	@$(DOCKER_COMP) exec php sh -c 'mongorestore --uri="$$MONGODB_URI" --drop "$(MONGO_BACKUP_DIR)"'
	@echo "MongoDB import complete."
