# Measure and manage performance

The bundle collects the selected records into a graph before writing exports. The graph is held in memory, so the number and size of selected records matter. Start with a clear selection and measure a representative run before increasing the scope.

## Measure one dump

Use `--profile` to print elapsed time, SQL query counts, row counts, and memory use for collection and each exporter:

```bash
bin/console vagabit:subset:dump customer_orders --profile --env=prod --no-debug
```

Use `--env=prod --no-debug` for comparable memory measurements: Doctrine's debug query logging can keep every SQL statement in memory. Query counting is enabled only while profiling is active. Phase measurements include work done by their nested phases, so do not add nested times or query counts together.

## Reduce work and control memory

- Limit the seed selection with IDs, a `where` condition, or `limit`.
- Choose `follow_many_to_many: owning` or `none` when following both directions would bring in too many records.
- Set a finite `autodiscovery_depth` and exclude classes that should not be discovered backwards.
- Set `max_records` as a safety ceiling. Collection stops with an error when the cap is exceeded; it does not export a partial result.
- Select only the unmapped tables and rows you need. Use `limit` or `unmapped_tables_exclude` for broad selections.
- Increase `insert_batch_size` to write fewer SQL statements during import. It changes output size and import behavior, not how much of the selected graph is held in memory.

The bundle loads records in batches, so query counts depend more on the tables, classes, associations, and batch count than on the number of individual rows. Very large selections still need memory while the graph is assembled.

## Compare published measurements

The [benchmark results](benchmarks.md) show measurements for PostgreSQL, MySQL, MariaDB, and SQLite at several generated data sizes. They are reference points, not predictions for your database: schema, hardware, data shape, and selection size all affect the result.