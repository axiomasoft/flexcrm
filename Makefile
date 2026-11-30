SHELL := /usr/bin/env bash
.DEFAULT_GOAL := help

CELL ?= crm-core
DEST ?= /tmp/p16-$(CELL).oci.tar
PHP_BIN ?= $(shell command -v php8.4 || command -v php)
PHPUNIT ?= packages/kernel/vendor/bin/phpunit

.PHONY: help up down ps logs prod-check prod-doctor image-build verify-oci test-docker lint-php

help:
	@printf '%s\n' \
	  'FlexCRM Canonical Compose & Supply Chain Targets:' \
	  '  make up            Start dev/CI stack (compose.yaml w/ SeaweedFS)' \
	  '  make down          Stop dev/CI stack' \
	  '  make prod-check    Lint canonical root compose.prod.yaml (19 containers, 29.25 GiB)' \
	  '  make prod-doctor   Run production hardening & secret rotation diagnostics' \
	  '  make image-build   Build OCI archive w/ SPDX SBOM + SLSA v1 (CELL=<cell> DEST=<path>)' \
	  '  make verify-oci    Verify SPDX SBOM + SLSA v1 predicates in OCI archive (OCI_TAR=<path>)' \
	  '  make test-docker   Run S3 CAS & Docker hardening tests (0 skipped)' \
	  '  make lint-php      Syntax-check tracked PHP files'

up:
	docker compose -f compose.yaml up -d

down:
	docker compose -f compose.yaml down --remove-orphans

ps:
	docker compose -f compose.yaml ps

logs:
	docker compose -f compose.yaml logs -f --tail=100

prod-check:
	tools/bin/compose-prod --check

prod-doctor:
	tools/bin/prod-doctor --verify-secret-rotation

image-build:
	tools/bin/image build --cell=$(CELL) --output=oci --dest=$(DEST)

verify-oci:
	@test -n "$(OCI_TAR)" || { echo "Usage: make verify-oci OCI_TAR=/path/to/archive.oci.tar" >&2; exit 2; }
	tools/bin/verify-oci-attestations.sh "$(OCI_TAR)"

test-docker:
	$(PHP_BIN) $(PHPUNIT) --bootstrap vendor/autoload.php tools/tests/Docker --fail-on-skipped --fail-on-incomplete --fail-on-deprecation --fail-on-risky

lint-php:
	@git ls-files -z '*.php' | xargs -0 -n 1 $(PHP_BIN) -l
