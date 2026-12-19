.DEFAULT_GOAL := help

PHP ?= 8.3
SYMFONY ?=
export PHP_VERSION := $(PHP)
export SYMFONY

RUN = docker compose run --rm php

help: ## List available targets
	@awk 'BEGIN {FS = ":.*##"} /^[a-zA-Z_-]+:.*##/ {printf "  %-14s %s\n", $$1, $$2}' $(MAKEFILE_LIST)

build: ## Build the selected PHP test image
	docker compose build php

test: ## Run strict tests on the selected PHP version
	$(MAKE) _test PHP=$(PHP)

test-lowest: ## Run PHP 8.1 tests with lowest dependencies
	$(MAKE) _test PHP=8.1 SYMFONY='6.4.*' COMPOSER_FLAGS='--prefer-lowest --prefer-stable'

test-highest: ## Run tests on PHP 8.4 with latest dependencies
	$(MAKE) _test PHP=8.4 SYMFONY='8.1.*'

test-all: ## Run lowest, default, and highest dependency tests
	$(MAKE) test-lowest
	$(MAKE) test
	$(MAKE) test-highest

shell: build ## Open a shell in the selected PHP container
	$(RUN) sh

hooks: ## Enable the repository Git hooks (.githooks)
	git config core.hooksPath .githooks

clean: ## Remove the per-PHP vendor volumes
	@for version in 8.1 8.2 8.3 8.4 8.5; do docker volume rm "vagabit-subset-vendor-$$version" 2>/dev/null || true; done

_test: build
	$(RUN) sh -lc 'composer update -q --no-scripts $(COMPOSER_FLAGS) && composer test:strict'

.PHONY: help build test test-lowest test-highest test-all shell hooks clean _test