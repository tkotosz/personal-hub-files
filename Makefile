# files' tasks. `make up` needs personal-hub running beside this repository (../personal-hub,
# or PLATFORM_DIR); `make test`, `make lint` and `make serve` run on their own.
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)
PLATFORM_DIR ?= ../personal-hub
DEV := docker compose -f compose.dev.yaml
RUN := $(DEV) run --rm --no-TTY

.PHONY: setup up down logs test test-drive lint serve serve-down

setup: ## Create .env, the database, broker user and token secret (in the running platform)
	PLATFORM_DIR=$(PLATFORM_DIR) bin/setup

up: setup ## Build and start files next to the platform, then compose the gateways' schemas
	PLATFORM_DIR=$(PLATFORM_DIR) docker compose up -d --build --wait files files-migrate files-worker
	$(MAKE) -C $(PLATFORM_DIR) compose-schema

down: ## Stop files (its data stays in the platform's database and its volumes)
	docker compose down

logs:
	docker compose logs -f

test: ## PHPUnit against a PostgreSQL of its own (no platform needed)
	$(DEV) build -q files-dev
	$(RUN) files-dev sh -c 'composer install -q --no-progress && bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration -q && vendor/bin/phpunit'

lint: ## PHPStan
	$(DEV) build -q files-dev
	$(RUN) --no-deps files-dev sh -c 'composer install -q --no-progress && vendor/bin/phpstan analyse --no-progress --memory-limit=512M'

serve: ## The service on http://127.0.0.1:58100 with local-disk storage (tokens: SERVICE_TOKEN_SECRET in compose.dev.yaml)
	$(DEV) build -q files-dev
	$(DEV) --profile serve up -d files-serve

serve-down:
	$(DEV) --profile serve --profile tools down -v

test-drive: ## The Google Drive adapter against the real Drive (DRIVE_TEST_* in the environment, full Drive access; a folder personal-hub-test-k, deleted after)
	$(DEV) build -q files-dev
	$(RUN) -e DRIVE_TEST_CLIENT_ID -e DRIVE_TEST_CLIENT_SECRET -e DRIVE_TEST_REFRESH_TOKEN files-dev vendor/bin/phpunit --filter GoogleDriveStorageTest
