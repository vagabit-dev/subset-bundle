# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.4.0] - Unreleased

### Added

- Named anonymization profiles in simple or directory-based configuration, static scope validation, strict dumps, and the `vagabit:subset:anonymization:scan` command for preview, CI checks, deterministic writes, and pending-file merges.
- Explicit plain-dump opt-in (`allow_plain` or `--allow-plain`) and validation reports for changed, missing, unreviewed, removed, and unmapped fields.
- Table-specific anonymization rules for unmapped Doctrine columns.
- Opt-in directory-based configuration through `config_dir` (default `null`); directory YAML definitions can be combined with simple configuration, while duplicate dump names are rejected.
- Added the `symfony/yaml` `^6.4 || ^7.0 || ^8.0` runtime dependency for directory configuration and profile files.
- Added `vagabit:subset:anonymize-database` with optional DBMS copy helpers, strict profile validation, SQL/PHP anonymization passes, dry-run reporting, and SQL-only script output.
- Added streaming full-database SQL/CSV exports through `vagabit:subset:dump --full` or `options.full: true`, without collecting the subset graph.
- Added `symfony/process` `^6.4` for safe PostgreSQL and MySQL/MariaDB copy commands; credentials are supplied through environment variables.

### Changed

- `options.dump_unmapped_columns` defaults to `true`, preserving existing exports; set it to `false` if exporting unmapped columns is a privacy concern.

## [1.3.0] - 2026-12-19

### Added

- Incremental subset dumps with versioned JSON manifests, pluggable manifest stores, SHA-256 row fingerprints, optional timestamp/version detection, `new` / `changes` / `report` modes, SQL updates, CSV update files, and machine-readable change reports.
- Global `incremental.enabled` / `manifest_dir` configuration, per-dump `incremental.default_mode`, per-entity `change_detection` / `version_field`, and `--no-manifest-update` / `--incremental-reset` command options.
- Configurable SQL headers (`none`, `simple`, or `rich`) through YAML options and `--header`; rich headers include UTC generation time, version and configuration metadata, and per-table counts.
- Deterministic record ordering by table and identifier, enabled by default and configurable with `deterministic_order` or `--no-deterministic`.
- Configured and automatic unmapped-table collection with whole-table, ID/ID-file, trusted SQL `where`/`limit`, and foreign-key-linked row selection.
- Dependency-aware SQL/CSV export, deletion, summaries, max-record accounting, and full/involved schema DDL for collected unmapped tables.

## [1.2.1] - 2026-12-19

### Fixed

- `SubsetDeleter` now uses Doctrine DBAL `ParameterType` values instead of plain integers when binding delete parameters.
- The deleter batching test and the profiling benchmark enable Doctrine native lazy objects on PHP 8.4+.

## [1.2.0] - 2026-12-19

### Added

- Delete mode (`--delete`) removes a configured subset and its collected dependencies in a single transaction:
  - asks for confirmation before each dump; `--force` skips it, and non-interactive deletion without `--force` is refused;
  - `--disable-foreign-keys` disables and then restores the platform's foreign-key checks while deleting;
  - when foreign keys stay enabled, rows are deleted in reverse dependency order and nullable cycle-breaking references are set to null first.
- Autowired `Vagabit\SubsetBundle\Dumper\SubsetDeleter` service that returns a `DeleteResult`, so deletion can run without the console command.
- `--dry-run` previews an export (no files written) or a deletion (reports matching rows, no data changed). `SubsetDumper::dump()` also accepts `dryRun: true`.
- Ad-hoc selection with `--entity` and `--ids`, including composite IDs (`field=value;field=value`). Without a dump name it builds an `adhoc` dump; with one dump name it replaces only that dump's entity selections.
- Reverse-reference autodiscovery: finds rows that reference selected records through owning to-one associations.
  - Configuration keys `autodiscovery`, `autodiscovery_depth` (default `1`, `null` = unlimited) and `autodiscovery_exclude`, set globally or per dump.
  - Per-run overrides: `--autodiscovery`, `--no-autodiscovery`, `--autodiscovery-depth`, `--autodiscovery-exclude`.
  - In delete mode, non-nullable references cut off by the depth limit stop the run before anything is deleted; nullable ones are reported as warnings.
- `--summary` collects the graph and reports counts per entity and reverse depth, discovered referencing associations, cut-off rows and BFS levels, without writing files.
- `--profile` reports timings, SQL query counts, row counts and memory usage for each phase (seed selection, graph traversal, ordering, exporters), using the new `SubsetProfiler` and `QueryCountingMiddleware`.
- Profiling benchmark script (`tests/Benchmark/profile_dump.php`).

### Changed

- SQL records are now written in canonical table/identifier order by default; the first dump after upgrading may be reordered. Seed queries with a `limit` are ordered by identifier.
- `GraphCollector` was reworked to collect rows in breadth-first batches and track reverse depth; `DumpGraph` now holds discovery metadata (see `DiscoveryReport`).
- Documentation, README feature list and the Flex recipe now cover deletion, dry-run, ad-hoc selection, autodiscovery, summary and profiling.

## [1.1.0] - 2026-12-18

### Added

- Pluggable exporter system: `DumpExporterInterface`, `ExportContext`, `TableInfo` and the base classes `AbstractTableDumpExporter` and `AbstractRowDumpExporter` for writing custom formats.
- `SqlDumpExporter` (the existing SQL output, now built on the exporter system) and a new `CsvDumpExporter` that writes one CSV file per table.
- `format` configuration key (a single format or a list, e.g. `[sql, csv]`), set globally or per dump, and `csv_null_value` to control how `NULL` is written in CSV.
- `--format` command option to override the formats for a run (repeat it or separate formats with commas). Several formats can be written in one run from the same collected graph.
- `CONTRIBUTING.md`, plus `.actrc` for running the GitHub Actions workflow locally with `act`.
- Feature list and illustrations (`docs/images`) in the documentation.

### Changed

- The full documentation was moved from `README.md` to `docs/documentation.md`, and the README was shortened.
- The dump command output lists each format and its output path.
- The CI test matrix now covers PHP 8.1–8.5 with Symfony 6.4, 7.4 and 8.1, skipping combinations that are not compatible.
- Symfony Flex was added (with `auto-scripts`), and the Docker/Makefile setup was updated for Symfony 8.1.

### Fixed

- Symfony version badge and the "why subset" image in the documentation.

## [1.0.0] - 2026-12-14

### Added

- First release of the Vagabit Subset Bundle for Symfony and Doctrine.
- `vagabit:subset:dump` command that exports configured Doctrine entity selections, and their dependencies, as SQL `INSERT` statements in dependency order. Options: `--list`, `--output-dir`, `--check-cycles`, `--schema` and `--involved-schema`.
- Import command (`SubsetImportCommand`) and `SubsetImporter` service to load generated dumps.
- Seed selection by inline IDs, ID files (text, JSON, CSV), Doctrine criteria or custom selectors, with limits and a `max_records` safety cap.
- Recursive inclusion of owning associations, with configurable many-to-many and incoming-reference (`referencing`) traversal.
- Field anonymization with fixed, field-based, templated, HMAC, null or custom strategies, applied without changing the source data.
- Dumps can be defined in YAML or as PHP services; includes a Symfony Flex recipe.
- Supports PHP >= 8.1, Symfony 6.4 / 7.x / 8.x, Doctrine ORM 2.15+ / 3.x and DBAL 3.6+ / 4.x.
- Docker Compose development environment, Makefile and GitHub Actions test workflow.

[1.4.0]: https://github.com/vagabit-dev/subset-bundle/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/vagabit-dev/subset-bundle/compare/v1.2.1...v1.3.0
[1.2.1]: https://github.com/vagabit-dev/subset-bundle/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/vagabit-dev/subset-bundle/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/vagabit-dev/subset-bundle/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/vagabit-dev/subset-bundle/releases/tag/v1.0.0
