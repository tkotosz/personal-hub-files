# The tasks of files. They need only Docker.
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)
DEV := docker compose -f compose.dev.yaml
RUN := $(DEV) run --rm --no-TTY

.PHONY: test test-drive lint serve serve-down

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

test-drive: ## The Google Drive adapter against the real Drive (DRIVE_TEST_ACCESS_TOKEN in the environment, full Drive access; a folder personal-hub-test-k, deleted after)
	$(DEV) build -q files-dev
	$(RUN) -e DRIVE_TEST_ACCESS_TOKEN files-dev vendor/bin/phpunit --filter GoogleDriveStorageTest
