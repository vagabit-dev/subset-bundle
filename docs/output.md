# Choose an export format and destination

The bundle can write SQL for database import, CSV for spreadsheets and analysis, or multiple registered formats in one run. It collects the selected records once and shares that selection between the chosen exporters.

## Choose where files go

Set `output_dir` globally or on an individual dump. A per-dump directory takes precedence over the global directory. SQL uses `<directory>/<dump>.sql`; CSV creates `<directory>/<dump>/` with one file per table.

```yaml
vagabit_subset:
    output_dir: '%kernel.project_dir%/var/subsets'
    dumps:
        orders:
            entities: [App\Entity\PurchaseOrder]
            output_dir: '%kernel.project_dir%/var/order-files'
```

To choose the exact destination for a single-format dump, use `output_file` instead. A dump cannot set both `output_dir` and `output_file`. `output_file` is not available when multiple formats are selected. The command's `--output-dir` option overrides the destination for one run.

## SQL output

SQL is the default format. It contains data statements; database schema is not included unless requested. The command can add all mapped schema with `--schema`, or only schema for tables represented in the selection with `--involved-schema`. These options cannot be used together. The schema does not include triggers or stored procedures.

SQL comment headers use `simple` by default. Choose `none`, `simple`, or `rich` in configuration or with `--header`. The rich header includes a UTC time, software versions, a configuration hash, and counts by table. Headers do not affect CSV files.

The default SQL writer emits one row per `INSERT`. Set `insert_batch_size` to group rows from the same table and columns into multi-row inserts. Oracle remains one row per statement; SQL Server batches are capped at 1000 rows.

Other useful SQL options:

- `deterministic_order: true` sorts records by table and identifier for repeatable output. `--no-deterministic` disables this ordering; limited seed selections remain ordered by identifier.
- `disable_foreign_keys: true` asks the platform to disable foreign-key checks while importing. The default is `true`.
- `transaction: true` adds transaction statements to the dump. When it is not enabled, the importer wraps data statements in one transaction.
- `reset_sequences: true` adds sequence reset statements where supported, for PostgreSQL and SQLite.
- `dump_unmapped_columns: true` includes columns not mapped by Doctrine on mapped entity tables. Such columns may contain values that have no anonymization rule.

## CSV output

Select CSV with `format: csv`, globally or on a dump, or use `--format=csv`. Each table has one CSV file with a header row and quoted fields. CSV does not include schema and cannot be loaded by this bundle's importer.

Database `NULL` and an empty string have no distinct standard representation in CSV. By default, `NULL` is written as an empty field; use `csv_null_value` to choose another marker if you need to distinguish them. Existing files in a CSV output directory that are not part of the new export are not removed.

## Select more than one format

Use a list or repeat the command option:

```yaml
vagabit_subset:
    format: [sql, csv]
```

```bash
bin/console vagabit:subset:dump orders --format=sql,csv
```

The graph is collected once. Each format writes to its own destination beneath the output directory. A later exporter failure does not undo files already written by an earlier exporter.

## Add your own export format

The built-in exporters write SQL and CSV. Add a custom exporter when your application needs another format. The bundle collects the records first; your exporter receives that collected graph and writes it to a destination.

An exporter is a Symfony service that implements `DumpExporterInterface`. Its format name must be unique. Bundle service autoconfiguration tags implementations automatically; otherwise add the `Vagabit\SubsetBundle\Exporter\DumpExporterInterface` tag.

### Choose a starting point

There are two ways to write an exporter:

- **Extend a base class (recommended for most formats).** `AbstractRowDumpExporter` and `AbstractTableDumpExporter` already do the common work: they reject schema options the format cannot write, create the output folder, pass you the records in the right order, deal with records that refer to each other in a loop, and close your file even when writing fails. You only write the code that turns one record (or one table) into your format.
- **Implement `DumpExporterInterface` directly.** Choose this only when your output is not a list of rows: for example, when you need every record at once, when you use the links between records rather than their values, when you write somewhere other than a single local file or folder, or when your format can include the database schema. You then handle validation, folders, ordering and cleanup yourself.

If you are unsure, start with a base class.

### Example: extend a base class

Newline-delimited JSON (NDJSON) writes one JSON value per line, so each record becomes one line. This is a typical row format, so it extends `AbstractRowDumpExporter` and only has to open the file, write a row, and close the file:

```php
use Vagabit\SubsetBundle\Dumper\Record;
use Vagabit\SubsetBundle\Exporter\AbstractRowDumpExporter;
use Vagabit\SubsetBundle\Exporter\ExportContext;

final class NdjsonDumpExporter extends AbstractRowDumpExporter
{
    /** @var resource|null */
    private $handle = null;

    public function getFormat(): string
    {
        return 'ndjson';
    }

    public function getOutputPath(string $directory, string $dumpName): string
    {
        return rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$dumpName.'.ndjson';
    }

    protected function begin(ExportContext $context): void
    {
        $this->handle = fopen($context->outputPath, 'wb');
        if ($this->handle === false) {
            throw new \RuntimeException(sprintf('Unable to write dump to "%s".', $context->outputPath));
        }
    }

    protected function writeRow(Record $record, array $values): void
    {
        $line = json_encode(['table' => $record->table, 'values' => $values], JSON_THROW_ON_ERROR);
        if (fwrite($this->handle, $line."\n") === false) {
            throw new \RuntimeException('Unable to write a row.');
        }
    }

    protected function end(ExportContext $context): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
    }
}
```

Use the format name in configuration or on the command line:

```yaml
vagabit_subset:
    format: ndjson
```

```bash
bin/console vagabit:subset:dump orders --format=ndjson
```

### Which base class to extend

- `AbstractRowDumpExporter` calls `writeRow()` once per record, with records a row depends on written first. This suits file formats where records are written one at a time, like the NDJSON example.
- `AbstractTableDumpExporter` groups records by table and supplies the table's column list and row count. This suits formats that need a header or file per table, such as CSV.

Both base classes reject schema output by default. Override `validateDestination()` to add your own checks before anything is written. Records that refer to each other in a loop are passed with their complete values; an exporter that wants to write those values later, as a separate update, must opt in with `deferCycleColumns()` and implement `writeDeferredUpdate()`.

### Example: implement the interface directly

Suppose you want to see how the exported records are linked before you share a dump. A [Graphviz](https://graphviz.org/) DOT file draws each record as a box and each reference as an arrow. This output does not contain column values, and it needs the links between records rather than a stream of rows, so the base classes do not help here. The exporter implements `DumpExporterInterface` and reads the whole collected graph:

```php
use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Exporter\DumpExporterInterface;
use Vagabit\SubsetBundle\Exporter\ExportContext;

final class DotDumpExporter implements DumpExporterInterface
{
    public function getFormat(): string
    {
        return 'dot';
    }

    public function getOutputPath(string $directory, string $dumpName): string
    {
        return rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$dumpName.'.dot';
    }

    public function validate(ExportContext $context): void
    {
        // Only check here; do not create files or folders.
        if ($context->schemaMode !== SubsetDumper::SCHEMA_NONE) {
            throw new \InvalidArgumentException('DOT export does not support schema output.');
        }
    }

    public function export(DumpGraph $graph, ExportContext $context): void
    {
        $directory = dirname($context->outputPath);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Unable to create "%s".', $directory));
        }

        $handle = fopen($context->outputPath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Unable to write dump to "%s".', $context->outputPath));
        }

        try {
            $records = $graph->records();
            fwrite($handle, "digraph subset {\n");
            foreach ($records as $key => $record) {
                fwrite($handle, sprintf("  %s [label=%s];\n", json_encode($key), json_encode($record->table)));
                foreach ($record->dependencies as $dependencyKey) {
                    if (isset($records[$dependencyKey])) {
                        fwrite($handle, sprintf("  %s -> %s;\n", json_encode($key), json_encode($dependencyKey)));
                    }
                }
            }
            fwrite($handle, "}\n");
        } finally {
            fclose($handle);
        }
    }
}
```

Run `bin/console vagabit:subset:dump orders --format=dot`, then turn the file into an image with `dot -Tsvg var/subsets/orders.dot -o orders.svg`. Because the formats share one collection, `--format=sql,dot` writes the data and its diagram in one run.

### Rules for every exporter

Implement `validate()` so unsupported settings are rejected before collection or file writing. Implement `getOutputPath()` as a path calculation without filesystem changes. The export method must serialize the supplied graph rather than query the database again. Close resources when writing fails. Selected exporters run in order; an error does not remove outputs already written by earlier exporters.