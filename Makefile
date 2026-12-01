# Configuration for backup destinations
PG_BACKUP_FILE ?= backup/postgres_backup.sql
MONGO_BACKUP_DIR ?= backup/mongo_backup

DATABASE_URL=postgresql://app:!ChangeMe!@database:5432/app
MONGODB_URI=mongodb://root:root@mongodb:27017/?directConnection=true

# Executables (local)
# Compose reads .env by default; .env.local (uncommitted) may override ports and host names.
DOCKER_COMP = docker compose --env-file .env $(if $(wildcard .env.local),--env-file .env.local)

# Docker containers
PHP_CONT = $(DOCKER_COMP) exec php

# Executables
PHP      = $(PHP_CONT) php
COMPOSER = $(PHP_CONT) composer
SYMFONY  = $(PHP) bin/console

# Misc
.DEFAULT_GOAL = help
.PHONY        : help build up start down logs sh composer vendor sf cc test phpstan ecs ecs-fix rector rector-fix infection quality

## —— 🎵 🐳 The Symfony Docker Makefile 🐳 🎵 ——————————————————————————————————
help: ## Outputs this help screen
	@grep -E '(^[a-zA-Z0-9\./_-]+:.*?##.*$$)|(^##)' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}{printf "\033[32m%-30s\033[0m %s\n", $$1, $$2}' | sed -e 's/\[32m##/[33m/'

## —— Docker 🐳 ————————————————————————————————————————————————————————————————
build: ## Builds the Docker images
	@$(DOCKER_COMP) build --pull --no-cache

up: ## Start the docker hub in detached mode (no logs)
	@$(DOCKER_COMP) up --detach

start: build up ## Build and start the containers

down: ## Stop the docker hub
	@$(DOCKER_COMP) down --remove-orphans

logs: ## Show live logs
	@$(DOCKER_COMP) logs --tail=0 --follow

sh: ## Connect to the FrankenPHP container
	@$(PHP_CONT) sh

bash: ## Connect to the FrankenPHP container via bash so up and down arrows go to previous commands
	@$(PHP_CONT) bash

test: ## Start tests with phpunit, pass the parameter "c=" to add options to phpunit, example: make test c="--group e2e --stop-on-failure"
	@$(eval c ?=)
	@$(DOCKER_COMP) exec -e APP_ENV=test php bin/phpunit $(c)


## —— Code Quality 🔍 —————————————————————————————————————————————————————————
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

infection: ## Run Infection mutation testing (requires Xdebug coverage)
	@$(DOCKER_COMP) exec -e XDEBUG_MODE=coverage php vendor/bin/infection --show-mutations --threads=4

quality: ecs phpstan rector ## Run all code quality checks (ECS + PHPStan + Rector dry-run)

## —— Composer 🧙 ——————————————————————————————————————————————————————————————
composer: ## Run composer, pass the parameter "c=" to run a given command, example: make composer c='req symfony/orm-pack'
	@$(eval c ?=)
	@$(COMPOSER) $(c)

vendor: ## Install vendors according to the current composer.lock file
vendor: c=install --prefer-dist --no-dev --no-progress --no-scripts --no-interaction
vendor: composer

## —— Symfony 🎵 ———————————————————————————————————————————————————————————————
sf: ## List all Symfony commands or pass the parameter "c=" to run a given command, example: make sf c=about
	@$(eval c ?=)
	@$(SYMFONY) $(c)

cc: c=c:c ## Clear the cache
cc: sf

sf-migrate:
	@$(SYMFONY) doctrine:migrations:migrate
sf-money-update:
	@$(SYMFONY) tbbc:money:ratio-fetch
sf-setup-database:
	@$(SYMFONY) doctrine:schema:drop --force
	@$(SYMFONY) doctrine:schema:create
	@$(SYMFONY) doctrine:mongodb:schema:drop
	@$(SYMFONY) doctrine:mongodb:schema:create
sf-price-import:
	@$(SYMFONY) app:import:yuyutei-prices "https://yuyu-tei.jp/sell/ws/s/uma3.0#newest"
sf-import-ws-jp:
	@$(DOCKER_COMP) exec php php -d memory_limit=-1 bin/console app:load-tcg-cards --root files/WeissSchwarz-JP-DB --language=jp
sf-import-ws-en:
	@$(DOCKER_COMP) exec php php -d memory_limit=-1 bin/console app:load-tcg-cards --root files/WeissSchwarz-ENG-DB --language=en

# --- PostgreSQL Commands ---

.PHONY: export-postgres
export-postgres: ## Export the PostgreSQL database to a file inside the container
	@echo "Exporting PostgreSQL database..."
	$(DOCKER_COMP) exec php mkdir -p backup
	$(DOCKER_COMP) exec -e DATABASE_URL="$(DATABASE_URL)" php sh -c 'pg_dump "$$DATABASE_URL" --clean --if-exists --no-owner --no-privileges -f $(PG_BACKUP_FILE)'
	@echo "✅ PostgreSQL export complete: $(PG_BACKUP_FILE)"

.PHONY: import-postgres
import-postgres: ## Import the PostgreSQL database from a file inside the container
	@echo "Importing PostgreSQL database from $(PG_BACKUP_FILE)..."
	@$(DOCKER_COMP) exec -e DATABASE_URL="$(DATABASE_URL)" php sh -c 'psql "$$DATABASE_URL" -f $(PG_BACKUP_FILE)'
	@echo "✅ PostgreSQL import complete."

# --- MongoDB Atlas Commands ---

.PHONY: export-mongo
export-mongo: ## Export the MongoDB database to a directory inside the container
	@echo "Exporting MongoDB database..."
	@$(DOCKER_COMP) exec php mkdir -p backup
	@$(DOCKER_COMP) exec -e MONGODB_URI="$(MONGODB_URI)" php sh -c 'mongodump --uri="$$MONGODB_URI" --out=$(MONGO_BACKUP_DIR)'
	@echo "✅ MongoDB export complete. Data saved to: $(MONGO_BACKUP_DIR)/"

.PHONY: import-mongo
import-mongo: ## Import the MongoDB database from a directory inside the container
	@echo "Importing MongoDB database from $(MONGO_BACKUP_DIR)..."
	@$(DOCKER_COMP) exec -e MONGODB_URI="$(MONGODB_URI)" php sh -c 'mongorestore --uri="$$MONGODB_URI" --drop $(MONGO_BACKUP_DIR)'
	@echo "✅ MongoDB import complete."
