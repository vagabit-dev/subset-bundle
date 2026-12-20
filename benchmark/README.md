# Benchmarks

A standalone suite that measures the bundle on real PostgreSQL, MySQL, MariaDB and SQLite databases filled with generated data (about 100k, 300k, 1M, 3M and 10M rows). It is run by hand from time to time, for example before a release, and the results are published in [`docs/benchmarks.md`](../docs/benchmarks.md).

It is not part of the test suite: PHPUnit only discovers `tests/`, CI never runs it, and `/benchmark` is excluded from the Composer archive (`.gitattributes`). For a quick SQLite-only profile of the test fixtures, use `php tests/Benchmark/profile_dump.php` instead.

## Quick start

Everything runs in Docker through `make`:

```bash
make bench-up                 # start PostgreSQL, MySQL and MariaDB (compose profile "bench")
make bench-pgsql-100k         # seed bench_100k on PostgreSQL if needed, then run every scenario
make bench-report             # render docs/benchmarks.md from the latest results
make bench-down               # stop the databases (WIPE=1 also deletes the seeded data)
```

Refresh the published numbers with `make bench-all ITERATIONS=3`, which seeds and runs every engine and scale (smallest scale first, one combination at a time) and then renders the report.

## Targets

Engines are `pgsql`, `mysql`, `mariadb` and `sqlite`; scales are `100k`, `300k`, `1m`, `3m` and `10m`. Every combination has its own targets, generated from `BENCH_ENGINES` and `BENCH_SCALES` in the `Makefile` (`make help` lists them):

| Target | What it does | Example |
|---|---|---|
| `bench-seed-<engine>-<scale>` | Seeds one combination | `make bench-seed-pgsql-1m` |
| `bench-run-<engine>-<scale>` | Runs the scenarios on one combination | `make bench-run-mysql-100k` |
| `bench-<engine>-<scale>` | Seeds, then runs | `make bench-mariadb-10m` |
| `bench-<engine>` | One engine, all scales | `make bench-sqlite` |
| `bench-<scale>` | One scale, all engines | `make bench-100k` |
| `bench-seed-all` / `bench-run-all` | Every combination, seed only / run only | `make bench-seed-all` |
| `bench-all` | Every combination, then `bench-report` | `make bench-all ITERATIONS=5` |
| `bench-seed` / `bench-run` | Generic targets; `ENGINE` and `SCALE` accept `all` | `make bench-run ENGINE=all SCALE=1m` |

Variables:

| Variable | Default | Meaning |
|---|---|---|
| `ITERATIONS` | `3` | Measured iterations per scenario (plus one unmeasured warm-up); the median is reported. |
| `SCENARIO` | all | One or more scenarios, comma-separated: `make bench-pgsql-1m SCENARIO=subset_10pct,csv`. |
| `MEMORY_LIMIT` | `-1` | PHP memory limit of each scenario process, for example `512M` to mimic production. |
| `FORCE` | – | `FORCE=1` reseeds even if the database is already seeded. |
| `RESULTS` | latest | Results directory for `bench-report`, for example `RESULTS=benchmark/results/2026-12-20-abc1234`. |
| `WIPE` | – | `WIPE=1` makes `bench-down` delete the data volumes. |
| `PHP` | `8.3` | PHP version of the runner image, as for `make test`. |

The scripts can also be run directly inside the PHP container (`make shell`): `php benchmark/bin/seed.php --engine=pgsql --scale=1m [--force] [--checksum]`, `php benchmark/bin/run.php --engine=pgsql --scale=1m [--iterations=3] [--scenario=a,b] [--memory-limit=512M] [--timeout=7200] [--results-dir=path]` and `php benchmark/bin/report.php [--results=dir] [--output=file]`. Unknown engines, scales, scenarios or options exit with code 2.

## How it works

See [Model and scenario strategy](MODEL.md) for what the generated schema exercises, why it includes skew and composite keys, and how the focused scenarios isolate those costs.

1. **Seeding** (`src/Seed/DataGenerator.php`) creates `bench_<scale>` with the ORM mapping in `src/Entity` (via `SchemaTool`) plus the unmapped `audit_log` table, and fills it from a fixed seed with explicit IDs: multi-row `INSERT`s of 1,000 rows, one commit per 50,000 rows, foreign-key checks disabled. The same scale yields identical data on every run and every engine (`seed.php --checksum` prints per-table checksums to verify this). A `bench_meta` row marks a completed seed, so seeding again is a no-op unless `FORCE=1` is set.
2. **Running** (`bin/run.php`) starts one PHP process per scenario (`bin/run-scenario.php`), so peak memory is measured per scenario and a crash or out-of-memory error only fails that scenario. Each scenario builds a `DumpConfig` (`src/Scenario`) and calls `SubsetDumper`, `SubsetDeleter`, `SubsetImporter` or `GraphCollector` directly, without a Symfony kernel, with `SubsetProfiler` and `QueryCountingMiddleware` enabled.
3. **Data-changing scenarios** (`delete_1pct`, `import_1pct`) make an unmeasured SQL dump of their subset first, run with foreign-key checks disabled, and restore the rows from that dump after every iteration. Row counts are verified; if they differ, the database is marked for reseeding and the remaining scenarios are skipped.
4. **Results** are written to `benchmark/results/<date>-<git sha>[-dirty]/<engine>-<scale>.json`: environment (CPU, cores, RAM, OS, host, PHP, engine, bundle, ORM and DBAL versions), settings, and per scenario the median/min/max wall time, queries, records, output size, peak memory, records per second and the profiler phases. Running a subset of scenarios again replaces only those entries. Failed and timed-out scenarios are recorded with their error instead of stopping the run.
5. **Reporting** (`bin/report.php`, `src/Report/MarkdownReport.php`) renders `docs/benchmarks.md` from one results directory: an estimation guide, a comparison table per scale, scaling tables and chart, one detailed table per engine and scale, the phase breakdown and the methodology. It adds a warning when the numbers are preliminary (fewer than 3 iterations, Docker on macOS, uncommitted changes or failed scenarios).

## Time and disk expectations

Rough figures: 100k and 1M were measured on an Apple M2 Max running Docker (OrbStack); 300k, 3M and 10M are estimates. A Linux host is usually faster and less noisy.

| Scale | Seeding per engine | Full scenario run per engine (1 iteration) | Data volume per engine |
|---|---|---|---|
| 100k | 1–3 s | under 10 s | tens of MB |
| 300k (estimated) | 3–6 s | under 20 s | 30–100 MB |
| 1M | 8–15 s | about 30 s | 100–300 MB (plus engine logs) |
| 3M (estimated) | 30–45 s | a few minutes; `subset_10pct` may need 1–2 GB of PHP memory | 300 MB–1 GB |
| 10M (estimated) | 2–3 min | tens of minutes; `subset_10pct` (about 1M records) needs several GB of PHP memory | 1–3 GB |

The MySQL and MariaDB volumes also hold about 1 GB of redo log, and PostgreSQL may keep up to 4 GB of WAL during seeding, so plan for **3–8 GB per engine** with all five scales seeded. These are rough estimates; each scale is seeded once and stays on the named volumes (`vagabit-subset-bench-*`) until `make bench-down WIPE=1`.

## Publishing results

1. Use a quiet Linux host (not Docker on macOS, which has slow file I/O and noisy timings) with a clean working tree, and note anything unusual about the machine.
2. Run `make bench-all ITERATIONS=3` (or more iterations). This now seeds and measures all five scales on all four engines, then automatically renders `docs/benchmarks.md` from the generated results.
3. Commit the new `benchmark/results/<run>/` directory together with the regenerated `docs/benchmarks.md`. Older run directories can stay for comparisons between versions.

For a partial run, first run the desired `make bench-<engine>-<scale>` targets. Then render the report from that run directory with `make bench-report RESULTS=benchmark/results/<run>`; the report includes scales and scenarios present in those JSON files. To add another scale or scenario to a future `bench-all`, update `Scale::TARGET_ROWS`/`Scale::PRODUCTS` or `ScenarioCatalog`, respectively; the report's detailed tables follow the result files automatically, while scaling scenarios must also be listed in `MarkdownReport::SCALING_SCENARIOS`.

The database containers share the same limits, `BENCH_DB_CPUS` (default 4) and `BENCH_DB_MEMORY` (default `4g`), set as environment variables for `docker compose`. Server DSNs can be overridden with `BENCH_PGSQL_DSN`, `BENCH_MYSQL_DSN` and `BENCH_MARIADB_DSN` (for example `pdo-pgsql://user:secret@db.example:5432`) to benchmark an external server; the account must be allowed to create and drop the `bench_*` databases and, for the delete and import scenarios, to disable foreign-key checks.

## Adding a scenario

Add an entry to `src/Scenario/ScenarioCatalog.php`. Most scenarios are a `DumpScenario` built from a `DumpConfig` (see `src/Scenario/Dumps.php`); implement `ScenarioInterface` for anything else, and restore the database in `restore()` if `mutatesData()` returns `true`. If you change the schema or the generator, bump `DataGenerator::SCHEMA_VERSION` so existing databases are reseeded.
