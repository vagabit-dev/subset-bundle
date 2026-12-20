# Contributing

## Use the provided Docker environment

This repository includes a Docker environment for development and tests. It is the preferred option: Docker supplies the PHP version and extensions used by the project, so you do not need to install PHP or run Composer on your computer. You need Docker with the Compose plugin and `make`.

```bash
make test
make test PHP=8.2
make test PHP=8.3 SYMFONY='7.4.*'
make shell
make help
```

`make test` builds and runs the test container, prepares its Composer dependencies, and runs the strict test suite. `make shell` opens a shell in the selected PHP container; the default PHP version is 8.3. You can set `PHP` to another supported version and `SYMFONY` to a Composer constraint. Each PHP version has its own Docker image and `vendor/` volume, so changing versions does not overwrite your host's dependencies. Composer may write a lock file in the project directory; it is ignored by Git.

The test suite includes graph ordering and cycle cases, configuration and extension behavior, command behavior, and SQL dialect and literal checks. SQLite integration tests use an in-memory database. `make test` runs `composer test:strict`, which fails when any test is skipped.

To remove the named dependency volumes for PHP 8.1–8.5, run `make clean`.

## Install dependencies on your computer instead

You can work without Docker if your computer has a supported PHP version, the required extensions (including `pdo_sqlite`), and Composer. Install dependencies and run tests with:

```bash
composer install
composer test:strict
```

The Docker environment is still preferred because it gives contributors a consistent PHP and dependency setup.

## Test other dependency versions

The CI matrix covers PHP 8.1–8.5 with Symfony 6.4, 7.4, and 8.1 using the highest dependencies, plus PHP 8.1/Symfony 6.4 with the lowest dependencies. Unsupported combinations are excluded (Symfony 7.4 requires PHP 8.2 or later; Symfony 8.1 requires PHP 8.4 or later). The following Docker targets test the lowest and highest supported combinations, or the full local matrix:

```bash
make test-lowest
make test-highest
make test-all
```

Omit `SYMFONY` to use the newest dependencies allowed by `composer.json`.

### Testing the matrix locally with `act`

This bundle supports multiple PHP and Symfony versions. You can simulate the full GitHub Actions CI matrix locally using [`act`](https://github.com/nektos/act):

```bash
# Run the entire test matrix locally
act -j tests

# Run a specific matrix target (e.g. PHP 8.1 with lowest dependencies)
act -j tests --matrix php:8.1 --matrix 'symfony:6.4.*' --matrix dependencies:lowest --container-architecture linux/amd64
```

The repository's `.actrc` maps the `ubuntu-26.04` runner to an `act`-compatible image and selects `linux/amd64` containers. This lets `act -j tests` use the same commands on Apple Silicon and Intel Macs.

> **Tip for Apple Silicon (M1/M2/M3/M4) users:** GitHub Actions runner images and action tools are compiled for `linux/amd64`. To avoid typing `--container-architecture linux/amd64` on every command, you can create a `.actrc` file in the repository root or in your home directory (`~/.actrc`):
>
> ```text
> --container-architecture linux/amd64
> ```

## Benchmarks

The published [benchmark results](docs/benchmarks.md) come from a separate suite in [`benchmark/`](benchmark/README.md). It measures how long the bundle takes, how many queries it runs, and how much memory it uses on real databases. The suite runs only by hand: it is never part of `composer test` or CI, and it is not included in the Composer package.

### How a benchmark run works

A run uses three ideas:

- **Engine**: the database being measured: `pgsql` (PostgreSQL), `mysql`, `mariadb`, or `sqlite`.
- **Scale**: the size of the generated test database: `100k`, `300k`, `1m`, `3m`, or `10m` rows (approximately). The data is generated from a fixed starting value, so the same scale always contains the same rows on every engine.
- **Scenario**: one measured task with fixed settings, such as "dump 1% of the customers with their orders as SQL". Each scenario runs once as a warm-up and then several more times; the report shows the middle (median) time. Each scenario runs in its own PHP process, so its memory use is measured on its own and a failure stops only that scenario.

The current scenarios are:

| Scenario | What it measures |
|---|---|
| `single_root` | One customer with its orders, order lines, and products, as SQL. |
| `subset_1pct`, `subset_10pct` | 1% or 10% of customers with their orders, order lines, and linked unmapped rows, as SQL. |
| `subset_fixed` | The first 200 customers with their orders, order lines, and linked unmapped rows, as SQL; the selected customer count stays fixed across scales. |
| `autodiscovery_d1`, `autodiscovery_d2`, `autodiscovery_d3` | Finding records that point to the selected records, searching 1, 2, or 3 levels deep. |
| `anonymized` | `subset_1pct` with several anonymization rules. |
| `csv`, `sql+csv` | `subset_1pct` written as CSV, or as SQL and CSV from one collection. |
| `summary` | Collecting `subset_1pct` without writing files, like `--summary`. |
| `delete_1pct`, `import_1pct` | Deleting the `subset_1pct` records, and importing them again. The rows are restored after each run. |

### Run the benchmarks

Everything runs in Docker through `make`:

```bash
make bench-up                               # start the PostgreSQL, MySQL and MariaDB containers
make bench-pgsql-1m                         # create the 1m database on PostgreSQL if needed, then run every scenario
make bench-pgsql-1m SCENARIO=subset_10pct   # run only one scenario again, e.g. to check an optimization
make bench-report                           # write docs/benchmarks.md from the latest results
make bench-down                             # stop the containers (WIPE=1 also deletes the generated data)
```

Other `make` targets cover other combinations:

- `bench-<engine>-<scale>` creates the database if needed and runs every scenario, for example `make bench-mariadb-100k`.
- `bench-seed-<engine>-<scale>` only creates the data; `bench-run-<engine>-<scale>` only runs the scenarios.
- `bench-<engine>` runs one engine at every scale, for example `make bench-sqlite`; `bench-<scale>` runs one scale on every engine, for example `make bench-100k`.
- `bench-all` runs every combination one after another, then writes the report.

Useful variables are `SCENARIO` (one or more comma-separated scenario names), `ITERATIONS` (measured runs per scenario, default 3), `MEMORY_LIMIT` (for example `512M`), and `FORCE=1` (create the data again). Run `make help` to list every target.

Results are saved in `benchmark/results/<date>-<commit>/`. Compare results only with runs from the same machine. Before a release, refresh the published numbers on a quiet Linux host with `make bench-all ITERATIONS=3`; this includes all five scales and automatically regenerates `docs/benchmarks.md`. For a partial run, use `make bench-report RESULTS=benchmark/results/<run>` to render from its JSON results, then commit the selected results directory and report.

See [`benchmark/README.md`](benchmark/README.md) for every option, expected run time and disk space, how the data is generated, and how to add a scenario.

### Profile a dump with the test data

For a quick measurement without the benchmark databases, run `php tests/Benchmark/profile_dump.php 100 1` against the bundle's SQLite test data. The two numbers set the number of test rows and the SQL insert batch size; add `--cycle` to include records that refer to each other in a loop. This script is for development measurements only.

## Releases

The Git tag is the package version: `composer.json` has no `version` field, and Packagist reads versions from tags. To release, add a `## [X.Y.Z] - YYYY-MM-DD` section and a `[X.Y.Z]: https://...` compare link to `CHANGELOG.md`, commit, then tag the commit as `vX.Y.Z` and push the tag.

Enable the repository's Git hooks once per clone:

```bash
make hooks
```

The `pre-push` hook in `.githooks/` checks each pushed tag against the tagged commit. The tag must match `vMAJOR.MINOR.PATCH` (a pre-release suffix such as `-rc.1` is allowed), `CHANGELOG.md` must contain the dated section and the link reference, and `composer.json` must not contain a `version` field. `git push --no-verify` skips the hook.