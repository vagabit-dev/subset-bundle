# Vagabit Subset Bundle

[![CI Test Suite](https://github.com/vagabit-dev/subset-bundle/actions/workflows/tests.yml/badge.svg)](https://github.com/vagabit-dev/subset-bundle/actions/workflows/tests.yml)
[![Latest Stable Version](https://img.shields.io/packagist/v/vagabit/subset-bundle.svg?style=flat-square)](https://packagist.org/packages/vagabit/subset-bundle)
[![PHP Version](https://img.shields.io/packagist/dependency-v/vagabit/subset-bundle/php.svg?style=flat-square)](https://packagist.org/packages/vagabit/subset-bundle)
[![License](https://img.shields.io/github/license/vagabit-dev/subset-bundle.svg?style=flat-square)](LICENSE)

Database subsetting is the process of extracting a smaller, representative slice of data from a large production database into a non-production environment.

![A small connected subset selected from a much larger database and exported as subset.sql](docs/images/subset-hero.svg)

Vagabit Subset Bundle exports selected Doctrine ORM records, recursively including the entities referenced by owning foreign-key associations. It can also include configured unmapped tables—such as Doctrine migration tables—or automatically include unmapped tables with exclusions. The default SQL format emits `INSERT` statements with referenced rows before dependent rows; the CSV format writes one file per table. Select multiple formats in one run to reuse the same collected subset graph. Owning many-to-many relations also include their join-table rows.

![A full production database copy compared with a small anonymized subset for development, QA, and vendor access](docs/images/why-subset.svg)

The SQL format is intended for fixture creation, focused database analysis or customer data export. By default it contains database records only; the command can optionally include the full mapped schema or just the schema for tables involved in the dump. Import SQL exports using the same database platform and an account with the required permissions. CSV exports are useful for analysis and portability; they do not include schema and cannot be imported by the bundle.

![How the bundle selects seed records, follows owning and configured incoming references, applies anonymization, and exports SQL, CSV, or custom formats from one collected subset](docs/images/subsetting.svg)

## Features

- Select seed records with inline IDs, ID files, Doctrine criteria, or custom selectors, and control the scope with limits.
- Include unmapped tables using whole-table, ID, trusted SQL `where`, or foreign-key-linked row selection; optionally auto-include all unmapped tables with exclusions.
- Recursively include owning dependencies and optionally discover incoming to-one references to a configurable depth, with exclusions and many-to-many controls.
- Export dependency-ordered SQL `INSERT` statements or one CSV file per table, combine formats in a single run using the same collected subset graph, and add formats with custom exporters.
- Include the full mapped schema or only the schema for tables involved in a SQL export.
- Choose a SQL header mode (`none`, `simple`, or `rich`) in configuration or with `--header`.
- Write records in canonical table/identifier order by default, with a `deterministic_order` configuration option and `--no-deterministic` override.
- Anonymize configured fields with fixed, field-based, templated, HMAC, null, or custom strategies without changing source data.
- Anonymize a complete database copy in place or stream a strict-profile full SQL/CSV export without collecting a subset graph.
- Bind dumps to reviewed anonymization profiles, validate schema changes, and generate/merge pending review files.
- Guard explicit plain exports and require every profile field to be classified as a rule, `keep`, or `rule: ~` for review.
- Export only new records, export new and modified records, or report changes since the previous dump using a versioned manifest.
- Delete a configured subset transactionally with confirmation, or preview exports and deletions with `--dry-run`.
- Define dumps in YAML or PHP services, then list, export, delete, and import them with Symfony console commands or bundle services.

## Example use cases:

 * Extract and anonymize a subset of entities (and related entities) to create meaningful fixtures for tests (automated, UAT etc.)
 * GDPR, CCPA, and HIPAA Compliance: Minimizing the footprint of Personally Identifiable Information (PII) or Protected Health Information (PHI) across non-production environments to shrink the compliance scope.
 * Safe Third-Party & Offshore Access: Providing external contractors, vendors, or support partners with realistic—but stripped-down and anonymized—datasets to troubleshoot issues without exposing the full customer base.
 * Tenant Offboarding & Data Portability: Extracting all relational records belonging to a single enterprise customer when they leave a SaaS platform and request a portable export of their data.
 * Selective Data Archiving: Moving historical records (such as closed accounts or transactions older than seven years) out of the primary transactional database into cold storage while preserving complete relational history.

## Requirements

- PHP 8.1 or later
- Symfony 6.4, 7, or 8
- Doctrine ORM 2.15 or 3.x and DBAL 3.6 or 4.x
- DoctrineBundle 2.10 or later

## Installation

```bash
composer require vagabit/subset-bundle
```

When Symfony Flex can find this bundle's recipe on a configured recipe endpoint, it registers `Vagabit\SubsetBundle\VagabitSubsetBundle` and creates `config/packages/subset.yaml` with a commented configuration example. The recipe is included in this repository at `recipe/vagabit/subset-bundle/1.0`; it can be published to Symfony's recipes-contrib repository or served from a private Flex recipe endpoint.

For a private endpoint, add its index URL to the application's `extra.symfony.endpoint` list in `composer.json` (keeping the standard Symfony endpoint as well), and enable contrib recipes if appropriate:

```json
{
    "extra": {
        "symfony": {
            "endpoint": [
                "https://recipes.example.com/index.json",
                "https://api.github.com/repos/symfony/recipes/contents/index.json?ref=main"
            ],
            "allow-contrib": true
        }
    }
}
```

After the recipe is available from the configured endpoint, run `composer require vagabit/subset-bundle`. If Flex recipes are not used, register the bundle manually and copy the example from `recipe/vagabit/subset-bundle/1.0/config/packages/subset.yaml` to `config/packages/subset.yaml`.

## Quickstart

This example assumes your application has an `App\Entity\PurchaseOrder` with ID `42`, related `App\Entity\OrderLine` records, and related `App\Entity\Customer` records whose `email` field should be anonymized. Replace the classes and ID with values from your application.

Add this to `config/packages/subset.yaml`:

```yaml
vagabit_subset:
    output_dir: '%kernel.project_dir%/var/subsets'
    options:
        header: simple
        follow_many_to_many: owning
    dumps:
        customer_orders:
            entities:
                - class: App\Entity\PurchaseOrder
                  ids: [42]
                  referencing:
                      - class: App\Entity\OrderLine
            anonymization:
                entities:
                    App\Entity\Customer:
                        email:
                            strategy: fixed
                            value: '[redacted]'
```

SQL headers default to `simple`, which preserves the existing dump comments. Use `header: none` to omit them or `header: rich` to include a UTC timestamp, bundle/PHP versions, configuration hash, and counts per table; the CLI accepts the same modes, for example `--header=rich`.

Records default to deterministic ordering by table and identifier, so dumps may be reordered on the first run after upgrading. Set `deterministic_order: false` or pass `--no-deterministic` to retain collection order; limited seed selections are still ordered by identifier so they select a stable subset.

List the configured dump, then export it:

```bash
bin/console vagabit:subset:dump --list
bin/console vagabit:subset:dump customer_orders
bin/console vagabit:subset:dump customer_orders --dry-run
bin/console vagabit:subset:dump customer_orders --incremental=new
bin/console vagabit:subset:dump customer_orders --incremental=changes
bin/console vagabit:subset:dump customer_orders --incremental=report
bin/console vagabit:subset:dump customer_orders --delete
bin/console vagabit:subset:dump --entity='App\Entity\User' --ids=42 --autodiscovery
bin/console vagabit:subset:dump --entity='App\Entity\User' --ids=42,43 --autodiscovery --summary
```

`--ids` takes the IDs of the `--entity` class, separated by commas. Only if that entity has a multi-column primary key, write each ID as `field=value` pairs joined by `;` (commas still separate records):

```bash
bin/console vagabit:subset:dump --entity='App\Entity\OrderLine' --ids='order=1;line=2,order=1;line=3'
```

Configure `autodiscovery`, `autodiscovery_depth` (default `1`, or `null` for unlimited), and `autodiscovery_exclude` globally or per dump. The `--entity`/`--ids` options run an ad-hoc dump or replace the roots of one named dump; `--summary` reports entity and table counts, reverse depths, discovered associations, and rows left beyond the depth limit without writing files. See the [command and configuration documentation](docs/documentation.md#commands) for details and delete-safety behavior.

Incremental modes are `--incremental=new`, `--incremental=changes`, and `--incremental=report` (bare `--incremental` means `changes`). A JSON manifest is stored under `var/subset` by default; see the [incremental dump guide](docs/documentation.md#incremental-dumps) for configuration, SQL/CSV delta behavior, and custom manifest stores.

The SQL file is written to `var/subsets/customer_orders.sql`. To load it into a target environment, configure that application's database connection and run:

```bash
bin/console vagabit:subset:import customer_orders --force
```

## Profiling

Use `--profile` to print elapsed time, SQL query counts, row counts, and memory deltas for collection phases and each exporter. For comparable measurements, run with `--env=prod --no-debug` so debug query logging does not retain every SQL statement:

```bash
bin/console vagabit:subset:dump customer_orders --profile --env=prod --no-debug
```

Nested phase measurements are inclusive, so their times and query counts overlap and should not be summed. Query counting is active only during a profiled command run.

To profile the bundle against its SQLite fixtures, run `php tests/Benchmark/profile_dump.php 100 1` (row count and insert batch size are configurable); add `--cycle` to include nullable cyclic references.

See the [benchmarks](docs/benchmarks.md) for timings, query counts and memory use on PostgreSQL, MySQL, MariaDB and SQLite with about 100k, 1M and 10M generated rows, and for how to estimate your own case. They are produced by the suite in [`benchmark/`](benchmark/README.md), which you can run yourself with `make bench-all`.

## Documentation

See the [full documentation](docs/documentation.md) for YAML configuration, unmapped-table selection, ID files and selectors, anonymization profiles and scanning, [full-database workflows](docs/documentation.md#full-database-anonymization), incremental dumps, code-based dumps, commands, and behavior and limitations. The [Upgrade to 1.4.0 guide](UPGRADE.md) explains the opt-in directory configuration.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for test and development instructions.

## License

MIT. See [LICENSE](LICENSE).
