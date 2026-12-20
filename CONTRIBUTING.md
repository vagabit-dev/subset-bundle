# Contributing

## Development and tests

Install dependencies and run the test suite:

```bash
composer install
composer test
```

The test suite includes graph ordering/cycle cases, configuration/extension behavior, command behavior, and SQL dialect/literal checks. SQLite integration tests use an in-memory database and require the `pdo_sqlite` extension. Use `composer test:strict` to fail when any test is skipped.

Docker is available for running tests with a pinned PHP version without installing PHP locally. Use `make` for short commands; the default PHP version is 8.3:

```bash
make test
make test PHP=8.2
make test PHP=8.3 SYMFONY='7.4.*'
make test-lowest
make test-highest
make test-all
```

CI tests PHP 8.1–8.5 with Symfony 6.4, 7.4, and 8.1 using the highest dependencies, plus PHP 8.1/Symfony 6.4 with the lowest dependencies. Unsupported combinations are excluded (Symfony 7.4 requires PHP 8.2 or later; Symfony 8.1 requires PHP 8.4 or later). `make test-lowest` uses PHP 8.1 and Symfony 6.4 with the lowest supported dependencies, while `make test-highest` uses PHP 8.4 and Symfony 8.1 with the newest dependencies. Set `SYMFONY` to a Composer constraint for another Symfony line, such as `make test PHP=8.3 SYMFONY='7.4.*'`; omit it to use the newest dependencies allowed by `composer.json`. `make test-all` runs both ends of the matrix plus the default PHP version. Each PHP version has its own Docker image and `vendor/` volume, so changing versions does not overwrite the host's dependencies. Composer's lock file is still generated in the project directory and ignored by Git.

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

```bash
make shell
make help
make clean
```

Use `make clean` to remove the named dependency volumes for PHP 8.1–8.5.

## Benchmarks

The published [benchmarks](docs/benchmarks.md) come from the standalone suite in [`benchmark/`](benchmark/README.md). It seeds PostgreSQL, MySQL, MariaDB and SQLite with about 100k, 1M or 10M generated rows and measures dumps, autodiscovery, anonymization, CSV export, delete and import. It runs only by hand: never under `composer test` or in CI, and it is not shipped in the Composer package.

```bash
make bench-up                               # start the benchmark databases
make bench-pgsql-1m                         # seed once if needed, then run every scenario
make bench-pgsql-1m SCENARIO=subset_10pct   # rerun one scenario, e.g. to check an optimization
make bench-report                           # render docs/benchmarks.md
make bench-down                             # stop the databases (WIPE=1 deletes the data)
```

Every engine and scale combination has its own target (`bench-<engine>-<scale>`, `bench-<engine>`, `bench-<scale>`, `bench-all`); see `make help`. Compare results only with runs from the same machine. Before a release, refresh the published numbers on a quiet Linux host with `make bench-all ITERATIONS=3`, then commit the new `benchmark/results/<run>/` directory and `docs/benchmarks.md`. See [`benchmark/README.md`](benchmark/README.md) for options, time and disk expectations, and how to add a scenario.

## Releases

The Git tag is the package version: `composer.json` has no `version` field, and Packagist reads versions from tags. To release, add a `## [X.Y.Z] - YYYY-MM-DD` section and a `[X.Y.Z]: https://...` compare link to `CHANGELOG.md`, commit, then tag the commit as `vX.Y.Z` and push the tag.

Enable the repository's Git hooks once per clone:

```bash
make hooks
```

The `pre-push` hook in `.githooks/` checks each pushed tag against the tagged commit. The tag must match `vMAJOR.MINOR.PATCH` (a pre-release suffix such as `-rc.1` is allowed), `CHANGELOG.md` must contain the dated section and the link reference, and `composer.json` must not contain a `version` field. `git push --no-verify` skips the hook.