# Work with a full database

A subset is not always enough. The bundle has two full-database workflows: make a separate copy and anonymize it in place, or stream a full SQL or CSV export. Both require a named, strict anonymization profile so fields are reviewed before personal data is transformed.

## Anonymize a separate database copy

Configure a rootless dump with `full: true` and a reviewed profile:

```yaml
vagabit_subset:
    dumps:
        development_copy:
            options:
                full: true
            anonymization: gdpr
```

Create the target database first. Use `--copy-from` to copy a source database into the target before anonymizing it:

```bash
bin/console vagabit:subset:anonymize-database development_copy --connection=anon --copy-from=default
```

For an existing target copy, omit `--copy-from`. Preview row counts and the split between SQL and PHP rules before changing data:

```bash
bin/console vagabit:subset:anonymize-database development_copy --connection=anon --dry-run
```

The command requires `--force` when running non-interactively; otherwise it asks for confirmation. Use `--batch-size` to set the number of rows handled by each PHP batch. `--sql-only` writes a script containing rules that can run in SQL; the generated script may contain the resolved HMAC secret, so protect it and do not commit or share it.

PostgreSQL and MySQL/MariaDB copy helpers need an empty target and the matching database utilities (`pg_dump`/`pg_restore` or `mysqldump`/`mysql`) on `PATH`. SQLite replaces a file-backed target database. The source and target must use the same database platform and must not be the same database. Keep the copied source data protected until anonymization is complete.

A failure during in-place anonymization can leave earlier table updates or batches in place. Start again from a fresh target copy. Review rules that change unique values: database constraints, triggers, and cascades can affect the result.

## Stream every table to SQL or CSV

Streaming exports read every physical table without collecting a subset graph or creating another database. Configure a rootless dump with a strict profile and select SQL or CSV:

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

Streaming exports contain rows, not schema definitions. The target must already have a compatible schema. CSV creates one file per table and cannot be loaded with the bundle importer; SQL can be imported with `vagabit:subset:import`.

Full export does not support entity or table roots, schema output, incremental mode, deletion, or summary. A profile must classify every mapped field and configured unmapped column. Fully unmapped tables without profile rules remain unchanged and are reported. Do not treat either full workflow as a substitute for checking the destination and reviewing the profile.