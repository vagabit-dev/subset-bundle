.DEFAULT_GOAL := help

PHP ?= 8.3
SYMFONY ?=
export PHP_VERSION := $(PHP)
export SYMFONY

RUN = docker compose run --rm php

# Benchmarks (see benchmark/README.md). Never run by `make test` or CI.
BENCH_ENGINES := pgsql mysql mariadb sqlite
BENCH_SCALES := 100k 300k 1m 3m 10m
ENGINE ?= pgsql
SCALE ?= 100k
ITERATIONS ?= 3
SCENARIO ?=
FORCE ?=
RESULTS ?=
WIPE ?=
MEMORY_LIMIT ?=
BENCH_COMPOSE = docker compose --profile bench
BENCH_SERVICES := postgres mysql mariadb
BENCH_SERVICE_pgsql := postgres
BENCH_SERVICE_mysql := mysql
BENCH_SERVICE_mariadb := mariadb
BENCH_SERVICE_sqlite :=
# $(1): script and arguments below benchmark/bin
BENCH_PHP = $(BENCH_COMPOSE) run --rm --no-deps -e BENCH_HOST_OS='$(BENCH_HOST_OS)' -e BENCH_HOST_CPU='$(BENCH_HOST_CPU)' php sh -lc 'test -f vendor/autoload.php || composer install -q --no-scripts; composer dump-autoload -q && php -d memory_limit=-1 benchmark/bin/$(1)'
BENCH_HOST_OS := $(shell uname -srm)
BENCH_HOST_CPU := $(shell (sysctl -n machdep.cpu.brand_string 2>/dev/null || sed -n 's/^model name[[:space:]]*: //p' /proc/cpuinfo 2>/dev/null | head -n 1) | tr -d "'")
# $(1): requested value, $(2): allowed values; "all" expands to every allowed value
bench_list = $(if $(filter all,$(1)),$(2),$(1))
bench_check = $(if $(filter-out $(BENCH_ENGINES),$(1)),$(error Unknown ENGINE "$(1)"; expected one of: $(BENCH_ENGINES) or all))$(if $(filter-out $(BENCH_SCALES),$(2)),$(error Unknown SCALE "$(2)"; expected one of: $(BENCH_SCALES) or all))

help: ## List available targets
	@awk 'BEGIN {FS = ":.*##"} /^[a-zA-Z_-]+:.*##/ {printf "  %-14s %s\n", $$1, $$2}' $(MAKEFILE_LIST)
	@printf '\n  Benchmark shortcuts (engines: %s; scales: %s):\n' '$(BENCH_ENGINES)' '$(BENCH_SCALES)'
	@printf '  %-30s %s\n' \
		'bench-seed-<engine>-<scale>' 'Seed one combination, e.g. bench-seed-pgsql-1m' \
		'bench-run-<engine>-<scale>' 'Run the scenarios on one combination' \
		'bench-<engine>-<scale>' 'Seed, then run one combination, e.g. bench-mariadb-10m' \
		'bench-<engine>' 'One engine, all scales, e.g. bench-mysql' \
		'bench-<scale>' 'One scale, all engines, e.g. bench-100k' \
		'bench-seed-all / bench-run-all' 'Every combination, seed only / run only' \
		'bench-all' 'Every combination, then bench-report'
	@printf '\n  Generated: %s\n' '$(foreach s,$(BENCH_SCALES),$(foreach e,$(BENCH_ENGINES),bench-$(e)-$(s)))'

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

bench-up: build ## Start the benchmark databases (PostgreSQL, MySQL, MariaDB)
	$(BENCH_COMPOSE) up -d --wait $(BENCH_SERVICES)

bench-seed: ## Seed ENGINE=<engine|all> SCALE=<scale|all> [FORCE=1]
	$(call bench_check,$(call bench_list,$(ENGINE),$(BENCH_ENGINES)),$(call bench_list,$(SCALE),$(BENCH_SCALES)))
	$(foreach s,$(call bench_list,$(SCALE),$(BENCH_SCALES)),$(foreach e,$(call bench_list,$(ENGINE),$(BENCH_ENGINES)),$(MAKE) --no-print-directory _bench-seed-one ENGINE=$(e) SCALE=$(s) &&)) true

bench-run: ## Run scenarios ENGINE=<engine|all> SCALE=<scale|all> [ITERATIONS=3] [SCENARIO=a,b] [MEMORY_LIMIT=512M]
	$(call bench_check,$(call bench_list,$(ENGINE),$(BENCH_ENGINES)),$(call bench_list,$(SCALE),$(BENCH_SCALES)))
	$(foreach s,$(call bench_list,$(SCALE),$(BENCH_SCALES)),$(foreach e,$(call bench_list,$(ENGINE),$(BENCH_ENGINES)),$(MAKE) --no-print-directory _bench-run-one ENGINE=$(e) SCALE=$(s) &&)) true

bench-report: build ## Render docs/benchmarks.md [RESULTS=benchmark/results/<dir>]
	$(call BENCH_PHP,report.php$(if $(RESULTS), --results=$(RESULTS)))

bench-down: ## Stop the benchmark databases [WIPE=1 also deletes seeded data]
	$(BENCH_COMPOSE) rm --stop --force $(BENCH_SERVICES)
	$(if $(WIPE),docker volume rm vagabit-subset-bench-pgsql vagabit-subset-bench-mysql vagabit-subset-bench-mariadb vagabit-subset-bench-sqlite)

_bench-db-up: build
	$(call bench_check,$(ENGINE),$(SCALE))
	$(if $(BENCH_SERVICE_$(ENGINE)),$(BENCH_COMPOSE) up -d --wait $(BENCH_SERVICE_$(ENGINE)))

_bench-seed-one: _bench-db-up
	$(call BENCH_PHP,seed.php --engine=$(ENGINE) --scale=$(SCALE)$(if $(FORCE), --force))

_bench-run-one: _bench-db-up
	$(call BENCH_PHP,run.php --engine=$(ENGINE) --scale=$(SCALE) --iterations=$(ITERATIONS)$(if $(SCENARIO), --scenario=$(SCENARIO))$(if $(MEMORY_LIMIT), --memory-limit=$(MEMORY_LIMIT)))

# Generated shortcuts. Grouped targets run their combinations one after another (smallest scale first), never in
# parallel, so runs don't compete for CPU and skew each other's timings.
define BENCH_COMBINATION_TARGETS
bench-seed-$(1)-$(2):
	$$(MAKE) --no-print-directory _bench-seed-one ENGINE=$(1) SCALE=$(2)

bench-run-$(1)-$(2):
	$$(MAKE) --no-print-directory _bench-run-one ENGINE=$(1) SCALE=$(2)

bench-$(1)-$(2):
	$$(MAKE) --no-print-directory bench-seed-$(1)-$(2)
	$$(MAKE) --no-print-directory bench-run-$(1)-$(2)

.PHONY: bench-seed-$(1)-$(2) bench-run-$(1)-$(2) bench-$(1)-$(2)
endef

define BENCH_ENGINE_TARGET
bench-$(1):
	$(foreach s,$(BENCH_SCALES),$$(MAKE) --no-print-directory bench-$(1)-$(s) &&) true

.PHONY: bench-$(1)
endef

define BENCH_SCALE_TARGET
bench-$(1):
	$(foreach e,$(BENCH_ENGINES),$$(MAKE) --no-print-directory bench-$(e)-$(1) &&) true

.PHONY: bench-$(1)
endef

$(foreach e,$(BENCH_ENGINES),$(foreach s,$(BENCH_SCALES),$(eval $(call BENCH_COMBINATION_TARGETS,$(e),$(s)))))
$(foreach e,$(BENCH_ENGINES),$(eval $(call BENCH_ENGINE_TARGET,$(e))))
$(foreach s,$(BENCH_SCALES),$(eval $(call BENCH_SCALE_TARGET,$(s))))

bench-seed-all: ## Seed every engine and scale
	$(foreach s,$(BENCH_SCALES),$(foreach e,$(BENCH_ENGINES),$(MAKE) --no-print-directory bench-seed-$(e)-$(s) &&)) true

bench-run-all: ## Run the scenarios on every engine and scale
	$(foreach s,$(BENCH_SCALES),$(foreach e,$(BENCH_ENGINES),$(MAKE) --no-print-directory bench-run-$(e)-$(s) &&)) true

bench-all: ## Seed and run every engine and scale, then render the report
	$(foreach s,$(BENCH_SCALES),$(foreach e,$(BENCH_ENGINES),$(MAKE) --no-print-directory bench-$(e)-$(s) &&)) true
	$(MAKE) --no-print-directory bench-report

.PHONY: help build test test-lowest test-highest test-all shell hooks clean _test \
	bench-up bench-seed bench-run bench-report bench-down _bench-db-up _bench-seed-one _bench-run-one \
	bench-seed-all bench-run-all bench-all
