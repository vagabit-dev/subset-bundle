# User guide

This guide introduces the bundle and helps you choose the next topic. It starts with the ideas behind a dump, then walks through a first export. Later pages cover more advanced ways to choose, protect, and share data.

## What the bundle does

A database usually contains far more records than a developer needs for one task. The bundle copies a smaller group of related records to a file, so a development or test database can contain useful examples without needing a full production copy.

A **subset** is that smaller group of records. A **dump** is the export file, or set of files, created from a selection. The bundle reads records through Doctrine ORM and can write SQL or CSV.

![The bundle selects a connected group of records, then exports it](images/subsetting.svg)

### Words used in this guide

- **Seed record**: a record you choose directly, for example an order with ID `42`. The bundle starts from these records.
- **Dependency**: a record needed by another selected record. For example, an order line may refer to an order. Dependencies are followed through Doctrine relationships.
- **Reference**: a relationship from one record to another. A foreign key is a database value that points to a record in another table.
- **Unmapped table**: a database table that has no Doctrine entity. Migration history and old application tables are common examples.
- **Anonymization**: changing personal or sensitive values so they no longer identify a person. **Pseudonymization** replaces identifying values with consistent substitutes; it can still allow a person to be linked across records, so the data may remain personal data. Neither term is a promise that re-identification is impossible.
- **Anonymization profile**: a reviewed list that says which fields are transformed, which may remain unchanged, and which still need review.
- **Manifest**: a small file that remembers the records and values from an earlier export so a later run can identify changes.

## Install the bundle

The bundle requires PHP 8.1 or later, Symfony 6.4, 7, or 8, Doctrine ORM 2.15 or 3.x, DBAL 3.6 or 4.x, and DoctrineBundle 2.10 or later.

Install it with Composer:

```bash
composer require vagabit/subset-bundle
```

When Symfony Flex can find the bundle's recipe, it registers the bundle and creates a sample `config/packages/subset.yaml`. If Flex does not find the recipe, register `Vagabit\SubsetBundle\VagabitSubsetBundle` in your application and copy the recipe configuration into that file.

If your organization serves a private Flex recipe endpoint, add its index URL to `extra.symfony.endpoint` in `composer.json` and keep Symfony's standard recipe endpoint too:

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

## Make your first dump

Create a named dump in `config/packages/subset.yaml`. This example selects one order and replaces a customer's email before exporting it. Replace the class and ID with values from your application.

```yaml
vagabit_subset:
    output_dir: '%kernel.project_dir%/var/subsets'
    dumps:
        customer_orders:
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

Run a preview first. It collects the records but does not write an export:

```bash
bin/console vagabit:subset:dump customer_orders --dry-run
```

If the selection looks right, create the export:

```bash
bin/console vagabit:subset:dump customer_orders
```

By default, the SQL file is written to `var/subsets/customer_orders.sql`. The source database is read, not changed. The import command loads the SQL into the database connection configured for the dump:

```bash
bin/console vagabit:subset:import customer_orders --force
```

Use import only after checking that the target connection is the database you intend to change. SQL imports use the same database platform as the export and need suitable database permissions. See [import and delete](import-and-delete.md) for confirmation and foreign-key behavior.

## Follow the guides

Start with the choices you need, then continue to advanced workflows:

1. [Select starting records](selecting-records.md): class names, IDs, filters, files, and custom selectors.
2. [Include related records](related-records.md): dependencies, incoming references, and graph size controls.
3. [Include unmapped tables](unmapped-tables.md): pick rows from tables without Doctrine entities.
4. [Choose and configure output](output.md): SQL, CSV, headers, schema, and file destinations.
5. [Import or delete records](import-and-delete.md): load an export or remove a selected group.
6. [Anonymize fields and review anonymization profiles](anonymization.md).
7. [Export only changes](incremental-dumps.md), or use a [full-database workflow](full-database.md) when a subset is not enough.
8. [Work with dumps programmatically](programmatic-dumps.md), including YAML-defined dumps and dumps provided in PHP.
9. Find every setting and command option in the [configuration and command reference](reference.md).
10. For profiling and performance, see [measure a dump](performance.md) and review the [benchmark results](benchmarks.md).

Configuration and commands are intended for application use. Instructions for tests, benchmarks, and contributions are kept in [CONTRIBUTING.md](../CONTRIBUTING.md).
