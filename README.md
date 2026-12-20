# Vagabit Subset Bundle

[![CI Test Suite](https://github.com/vagabit-dev/subset-bundle/actions/workflows/tests.yml/badge.svg)](https://github.com/vagabit-dev/subset-bundle/actions/workflows/tests.yml)
[![Latest Stable Version](https://img.shields.io/packagist/v/vagabit/subset-bundle.svg?style=flat-square)](https://packagist.org/packages/vagabit/subset-bundle)
[![PHP Version](https://img.shields.io/packagist/dependency-v/vagabit/subset-bundle/php.svg?style=flat-square)](https://packagist.org/packages/vagabit/subset-bundle)
[![License](https://img.shields.io/github/license/vagabit-dev/subset-bundle.svg)](LICENSE)

Vagabit Subset Bundle copies a chosen, connected group of Doctrine records into a SQL or CSV export. Use it to create smaller datasets for development, testing, analysis, or sharing. You can anonymize selected fields before export so personal data is not copied unchanged.

![A connected group of records selected from a larger database](docs/images/subset-hero.svg)

## Features

- Select records by ID, filter, or application-specific rules, then include related records.
- Add rows from database tables that do not have Doctrine entities.
- Change sensitive fields in the export, and review field-by-field anonymization profiles.
- Export SQL or CSV, choose schema and output settings, or add another format.
- Export only new or changed records, or anonymize and export a full database.
- Preview, import, and delete selections with command-line commands or bundle services.
- Define dumps in YAML or PHP and use them from the command line or application code.

## Quickstart

Install the bundle:

```bash
composer require vagabit/subset-bundle
```

Add a dump to `config/packages/subset.yaml`. Replace the entity class and ID with ones from your application:

```yaml
vagabit_subset:
    output_dir: '%kernel.project_dir%/var/subsets'
    dumps:
        order_example:
            entities:
                - class: App\Entity\PurchaseOrder
                  ids: [42]
            anonymization:
                entities:
                    App\Entity\Customer:
                        email:
                            strategy: fixed
                            value: '[redacted]'
```

Preview the selection, then create the SQL file:

```bash
bin/console vagabit:subset:dump order_example --dry-run
bin/console vagabit:subset:dump order_example
```

Example output (abridged; the count depends on your selection):

```text
[OK] Dry run: collected 4 records for "order_example"; no export dump was written.
```

The bundle follows Doctrine relationships to include records needed by the selected order. Import the SQL into a configured target database with `bin/console vagabit:subset:import order_example --force`. Exports do not change the source database.

![A full database and a smaller anonymized copy for non-production use](docs/images/why-subset.svg)

## Documentation

Start with the [user guide](docs/documentation.md), then follow a topic as needed:

- [Select records](docs/selecting-records.md) · [include related records](docs/related-records.md) · [include unmapped tables](docs/unmapped-tables.md)
- [Choose output](docs/output.md) · [import and delete](docs/import-and-delete.md)
- [Anonymize fields and review profiles](docs/anonymization.md)
- [Incremental exports](docs/incremental-dumps.md) 
- [Work with a full database](docs/full-database.md)
- [Work with dumps programmatically](docs/programmatic-dumps.md) 
- [Configuration and command reference](docs/reference.md)
- Performance: [profile a dump and improve performance](docs/performance.md) · [benchmark results](docs/benchmarks.md)

See [CONTRIBUTING.md](CONTRIBUTING.md) for development and test instructions. This project is licensed under the [MIT License](LICENSE).
