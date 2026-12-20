# Work with a full database

## Why a full-database workflow exists

A subset starts from root records and follows relations, so it contains only the data that those roots need. That is usually what you want. Sometimes, though, you need every row: a staging environment that behaves like production, a performance test that needs realistic data volumes, or a bug that you cannot trace to a few root records.

Copying production as-is would also copy its personal data. The full-database workflows let you keep every table and every row while the anonymization rules you already use for subsets replace the personal fields.

There are two workflows. Choose one based on where the anonymized data should end up:

![The source database is only read: one strategy anonymizes a separate copy in place, the other streams every table to SQL or CSV files](images/full-database-strategies.svg)

| You want... | Use | What changes |
| --- | --- | --- |
| A working database that you can connect to right away | [Anonymize a separate database copy](#anonymize-a-separate-database-copy) | A **copy** of the database is updated in place. The source is only read. |
| A file you can ship, archive, or load somewhere else | [Stream every table to SQL or CSV](#stream-every-table-to-sql-or-csv) | No database is changed. Rows are anonymized in memory and written to files. |

Both workflows apply to every table. You therefore cannot rely on a subset's selection to leave sensitive tables out. To make that safe, both workflows:

- need a **named anonymization profile**. A dump without a profile is refused.
- always behave as **`strict: true`**. Every mapped field and every configured unmapped column must be classified in the profile before any data changes. See [anonymization and profile review](anonymization.md).
- refuse a **plain** (`anonymization: none`) run unless the dump sets `allow_plain: true` or you pass `--allow-plain`.

Configure a full-database dump as a dump with no roots and `full: true`:

```yaml
vagabit_subset:
    dumps:
        development_copy:
            options:
                full: true
            anonymization: gdpr
```

## Anonymize a separate database copy

### What it does

`vagabit:subset:anonymize-database` changes the rows of a target database so that the personal fields hold anonymized values. Everything else stays the same, including the schema, indexes, other columns, and tables without rules. You get a normal database that your application can use right away.

The command changes data in place, so it must never run against the original. It refuses to start when the target connection points to the same database as the source, or when the two use different database platforms.

### Run it

Create an empty target database first. Then let the command copy the source into it and anonymize the copy:

```bash
bin/console vagabit:subset:anonymize-database development_copy --connection=anon --copy-from=default
```

- `development_copy` is the dump whose profile and rules are used.
- `--connection` is the target Doctrine connection or entity manager. This database is changed.
- `--copy-from` is the source connection. It is only read.

If you already have a copy, for example a restored backup, omit `--copy-from` and the command anonymizes the existing target.

Preview the work before you change any data:

```bash
bin/console vagabit:subset:anonymize-database development_copy --connection=anon --dry-run
```

The dry run lists every table with its row count and shows which columns are handled by SQL rules and which by PHP rules. It also prints the warnings described below.

The command asks for confirmation. A non-interactive run, such as a CI job, requires `--force`.

### How it works

![Copy the source, plan and split the rules, apply PHP rules in batches, then apply SQL rules with one UPDATE per table](images/full-database-anonymize-copy.svg)

1. **Copy (optional).** With `--copy-from`, the source is copied into the target using the platform's own tools:
   - PostgreSQL uses `pg_dump` and `pg_restore`.
   - MySQL/MariaDB uses `mysqldump` and `mysql`.

   These tools must be on `PATH`, and the target must contain no tables. The intermediate dump is a temporary file readable only by the current user and is deleted afterwards. With SQLite, the source file replaces the target file, which must be file-backed.
2. **Plan.** The bundle reads the Doctrine mapping and lists every physical table in the database, including tables without an entity. It resolves the effective rules from the profile and the dump, validates the profile strictly, and then sorts each rule into one of two groups:
   - **SQL rules** can be expressed as a plain `UPDATE`: `fixed`, `null`, simple `field` copies and `template` values built from columns of the same row, and `hmac` on PostgreSQL text columns.
   - **PHP rules** need the bundle's anonymizer for each row. Examples include `custom` anonymizers, `hmac` on other platforms, and `field` or `template` rules that read related entities or columns that are themselves anonymized in PHP.
3. **Apply PHP rules, batch by batch.** For each table with PHP rules, rows are read in primary-key order, `--batch-size` rows at a time (default `1000`). The matching entities are loaded through the source connection, so the rules see the original values. Only the changed columns are written back, by primary key, with one transaction per batch. A table that needs PHP rules must have a primary key.
4. **Apply SQL rules.** Each table with SQL rules then receives a single `UPDATE` statement covering all of its SQL-handled columns. This is much faster than processing rows in PHP, which is why the bundle uses SQL rules wherever it can.

Tables without rules are never touched.

### Generate an SQL script instead

`--sql-only` writes the SQL rules as a script that you can review or run yourself, for example with database tools in a locked-down environment. You can pass a file name, or omit it to print the script:

```bash
bin/console vagabit:subset:anonymize-database development_copy --connection=anon --sql-only=var/anonymize.sql
```

The command stops and lists the affected columns when any rule must run in PHP, because a script cannot express those rules. When an `hmac` rule is included, the script contains the resolved HMAC secret. The file is created readable only by its owner and starts with a warning. Do not commit or share it.

### Warnings and failure behavior

- **Unmapped tables without rules** remain unchanged. The command lists them so you can add table rules if they contain personal data.
- **Unique indexes.** A `fixed` or `null` rule on a column with a unique index is flagged because many rows receiving the same value can violate the index. Also check other rules that change unique values. Database constraints, triggers, and cascades can affect the result.
- **No global rollback.** Each batch and each `UPDATE` is committed separately. If the run fails, earlier tables or batches are already anonymized and the rest are not. Do not try to resume a partial run. Start again from a fresh copy.
- Until anonymization has finished, the target contains real source data. Protect it as you would the source.

## Stream every table to SQL or CSV

### What it does

A streaming export reads every physical table and writes anonymized rows to SQL or CSV files. It never writes to a database: the source is only read, and no copy is needed. This makes it the right choice when the result should leave your infrastructure as a file, or when you cannot create a second database.

Unlike a subset dump, a streaming export does not build a graph of related records. It reads table by table, so memory use depends on the batch size rather than the database size.

### Run it

```yaml
vagabit_subset:
    dumps:
        full_export:
            options:
                full: true
                header: rich
            anonymization: gdpr
            format: sql
```

```bash
bin/console vagabit:subset:dump full_export
bin/console vagabit:subset:dump full_export --format=csv
```

You can also pass `--full` to `vagabit:subset:dump` to turn a configured dump into a streaming export for one run.

### How it works

![Every table is read in batches, anonymized in PHP, and written to SQL or CSV files without changing any database](images/full-database-stream.svg)

1. The same planning step as above determines the rules for every table and validates the profile strictly.
2. Each table is read in batches. A table with a primary key is read in key order. A table without one is read with a database cursor.
3. Every row in the batch passes through the bundle's anonymizer in PHP. All rules run, so the SQL/PHP split does not matter here. The anonymized rows are then passed to the SQL or CSV writer.
4. The source database is never modified.

### What you get and what you don't

- **Rows only.** The output contains rows, not schema definitions. The target must already have a compatible schema.
- **SQL** output can be loaded with `vagabit:subset:import` (see [import and delete](import-and-delete.md)).
- **CSV** output contains one file per table. It cannot be loaded with the bundle importer.
- Streaming exports cannot be combined with entity or table roots, schema output, incremental mode, deletion, or summary. They also cannot be combined with `unmapped_tables_exclude`, because every table is exported.
- Unmapped tables without profile rules are exported unchanged, and the command reports them.

## Before you rely on the result

The full-database workflows are only as good as the profile. Strict validation ensures every field has been classified. It does not ensure the classification is correct. Review the profile, check the destination after a run, and treat any unchanged unmapped table as a decision you made on purpose.
