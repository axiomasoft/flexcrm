SHELL := /usr/bin/env bash
.DEFAULT_GOAL := help

CELL ?= crm
DEST ?= /tmp/p16-$(CELL).oci.tar
PHP_BIN ?= $(shell command -v php8.6 || echo php)
PHPUNIT ?= tools/vendor/bin/phpunit

.PHONY: help up down ps logs check-php prod-check prod-doctor image-build verify-oci test-docker lint-php

help:
	@printf '%s\n' \
	  'FlexCRM Canonical Compose & Supply Chain Targets:' \
	  '  make up            Start dev/CI stack (compose.yaml w/ SeaweedFS)' \
	  '  make down          Stop dev/CI stack' \
	  '  make prod-check    Validate the production Compose manifest' \
	  '  make prod-doctor   Run production hardening & secret rotation diagnostics' \
	  '  make image-build   Build OCI archive w/ SPDX SBOM + SLSA v1 (CELL=<cell> DEST=<path>)' \
	  '  make verify-oci    Verify SPDX SBOM + SLSA v1 predicates in OCI archive (OCI_TAR=<path>)' \
	  '  make test-docker   Run S3 & Docker tests with the tools and ai Composer dependencies' \
	  '  make lint-php      Syntax-check tracked PHP files and CLI entry points with PHP 8.6'

up:
	docker compose -f compose.yaml up -d

down:
	docker compose -f compose.yaml down --remove-orphans

ps:
	docker compose -f compose.yaml ps

logs:
	docker compose -f compose.yaml logs -f --tail=100

check-php:
	@"$(PHP_BIN)" -n -r 'if (PHP_MAJOR_VERSION !== 8 || PHP_MINOR_VERSION !== 6) { fwrite(STDERR, "FlexCRM requires PHP 8.6.x, got ".PHP_VERSION."\n"); exit(1); }'

prod-check: check-php
	"$(PHP_BIN)" tools/bin/compose-prod --check

prod-doctor: check-php
	"$(PHP_BIN)" tools/bin/prod-doctor --verify-secret-rotation

image-build: check-php
	"$(PHP_BIN)" tools/bin/image build --cell=$(CELL) --output=oci --dest=$(DEST)

verify-oci:
	@test -n "$(OCI_TAR)" || { echo "Usage: make verify-oci OCI_TAR=/path/to/archive.oci.tar" >&2; exit 2; }
	tools/bin/verify-oci-attestations.sh "$(OCI_TAR)"

test-docker: check-php
	@test -r apps/ai/vendor/autoload.php || { echo 'Install the Composer dependencies in apps/ai for the Docker tests.' >&2; exit 1; }
	APP_ENV=testing TEST_SERVICE_PATH=apps/ai "$(PHP_BIN)" "$(PHPUNIT)" --no-configuration \
		--bootstrap packages/testing/tests/integration-bootstrap.php --do-not-cache-result \
		--fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --fail-on-deprecation \
		--fail-on-notice --fail-on-warning --fail-on-phpunit-deprecation --fail-on-risky tools/tests/Docker

lint-php: check-php
	@set -o pipefail; \
	{ git ls-files -z --error-unmatch --format='./%(path)' -- '*.php' && \
	  { git grep -Ilz -E '^#!.*[/ ]php([[:space:]]|$$)' -- 'apps/*/artisan' 'tools/bin/*' ':(exclude)*.php' || test $$? -eq 1; }; \
	} | xargs -0 -r "$(PHP_BIN)" -n -l | sed '/^No syntax errors detected in /d'
