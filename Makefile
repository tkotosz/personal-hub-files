# files' tasks. `make test`, `make lint` and `make serve` run on their own; `make dev` puts this
# checkout's build into personal-hub's running platform (../personal-hub, or PLATFORM_DIR).
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)
PLATFORM_DIR ?= ../personal-hub
DEV := docker compose -f compose.dev.yaml
RUN := $(DEV) run --rm --no-TTY
IMAGE := tkotosz/personal-hub-files
# This repository's release: personal-hub's compose.yaml pins tkotosz/personal-hub-files:<VERSION>
# (a release: bump it, tag vVERSION, push; the image workflow publishes it).
VERSION := 0.1.1
PLATFORM := docker compose --project-directory $(PLATFORM_DIR) -f $(PLATFORM_DIR)/compose.yaml
CONTAINERS := files-migrate files files-worker

.PHONY: image dev dev-stop test test-drive lint serve serve-down

image: ## Build the release image locally, as the image workflow publishes it ($(IMAGE):$(VERSION))
	docker build -q --target prod -t $(IMAGE):$(VERSION) .

dev: ## Run this checkout's build in personal-hub's running platform instead of the pinned image
	docker build -q --target prod -t $(IMAGE):dev .
	$(PLATFORM) -f $(CURDIR)/compose.platform-dev.yaml up -d --wait $(CONTAINERS)
	$(MAKE) -C $(PLATFORM_DIR) compose-schema

dev-stop: ## Back to the pinned image in personal-hub's platform
	$(PLATFORM) up -d --wait $(CONTAINERS)
	$(MAKE) -C $(PLATFORM_DIR) compose-schema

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
