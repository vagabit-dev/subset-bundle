# Import or delete records

## Import a SQL export

The importer reads the configured `<dump>.sql` file and executes statements in chunks. CSV exports are not supported by the bundle importer. Configure the dump's database connection to point at the target database before importing.

```bash
bin/console vagabit:subset:import customer_orders
```

The command asks for confirmation when run interactively. Use `--force` to skip the prompt, or `--input-dir` to read the SQL file from another directory:

```bash
bin/console vagabit:subset:import customer_orders --input-dir=/tmp/subsets --force
```

Foreign-key checks are disabled and restored by default. Use `--no-disable-foreign-keys` to leave them enabled. Unless the SQL file contains its own transaction statements (`transaction: true`), the importer wraps data statements in a transaction and rolls it back if a statement fails. The SQL must be made for the same database platform as the target and the database account must have the needed permissions.

## Delete the selected records

The dump command can delete the selected records and collected dependencies instead of writing a file. Always preview first:

```bash
bin/console vagabit:subset:dump customer_orders --delete --dry-run
```

Then run the deletion and confirm it:

```bash
bin/console vagabit:subset:dump customer_orders --delete
```

Use `--force` to skip the interactive confirmation. A non-interactive deletion requires `--force`. Deletion runs in a transaction. Anonymization settings are not applied, and the source rows are removed.

When foreign keys remain enabled, deletion follows reverse dependency order and handles nullable cycle-breaking references. If an outside row points to a row being deleted, the database rejects the operation and the transaction is rolled back. `--disable-foreign-keys` can allow deletion despite those outside references, but may leave those rows without a valid target. Use it only when that outcome is acceptable and the database account permits it.

Deletion cannot be combined with export-only options such as `--format`, `--output-dir`, `--schema`, or `--involved-schema`.

## Use deletion or preview from PHP

Inject `Vagabit\SubsetBundle\Dumper\SubsetDeleter` and call `delete()` with a `DumpConfig`; its result includes matching or deleted row counts and warnings. Inject `SubsetDumper` and call `dump()` with `dryRun: true` to collect and validate a selection without writing an export. The PHP services do not ask for confirmation; confirmation is handled by the console command.