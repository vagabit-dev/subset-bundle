<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Exporter;

use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\Record;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;

/**
 * Template for exporters that serialize records grouped one table at a time.
 *
 * The context's outputPath is treated as a directory and is created before begin() is called.
 * The export lifecycle is validate(), ensure the destination directory exists, begin(), then for
 * each table beginTable(), writeRow() for its records, and endTable(); finally end() is called.
 * Records within a table and the table groups themselves follow the graph's dependency order.
 * Each TableInfo contains the ordered union of columns, and every row has all those keys with
 * null for columns missing from that record. Values come from the original records, including
 * values in columns temporarily nulled in orderedRecords() for cycle handling.
 *
 * Subclasses must implement writeRow(). Lifecycle hooks and destination validation can be
 * overridden when needed. The final validate() and export() methods preserve this traversal
 * contract; validation is repeated at the start of export(), so validation hooks must be repeatable
 * and must not perform output I/O. endTable() runs in a finally block after beginTable() succeeds,
 * and end() runs in a finally block after begin() succeeds.
 */
abstract class AbstractTableDumpExporter implements DumpExporterInterface
{
    /**
     * Performs the common schema check and then calls validateDestination().
     *
     * This final method is run during preflight, before graph collection, and again by export().
     * Override validateDestination() for additional format-specific checks; do not write output
     * during validation.
     *
     * @throws \InvalidArgumentException If this format does not support the requested schema mode.
     */
    final public function validate(ExportContext $context): void
    {
        if ($context->schemaMode !== SubsetDumper::SCHEMA_NONE) {
            throw new \InvalidArgumentException(sprintf('%s export does not support schema output.', strtoupper($this->getFormat())));
        }

        $this->validateDestination($context);
    }

    /**
     * Hook for checking additional destination constraints before output is written.
     *
     * Override this method when the exporter needs to reject a path or context early. It is called
     * as part of validate(), including its repeat invocation at the start of export(), so it must
     * be safe to call more than once and must not create or modify output.
     */
    protected function validateDestination(ExportContext $context): void
    {
    }

    /**
     * Traverses the graph and calls the table and row lifecycle hooks.
     *
     * This final template creates the output directory, invokes begin(), groups original records
     * by table in dependency order, supplies the ordered column union in TableInfo, writes each
     * row, then invokes the matching end hooks. Override the hooks rather than this method to keep
     * the common ordering and cleanup behavior.
     *
     * @throws \Throwable If validation, directory creation, a lifecycle hook, or row serialization fails.
     */
    final public function export(DumpGraph $graph, ExportContext $context): void
    {
        $this->validate($context);
        $this->ensureDirectory($context->outputPath, sprintf('Unable to create %s dump directory "%%s".', strtoupper($this->getFormat())));
        $this->begin($context);
        try {
            $records = $graph->records();
            /** @var array<string, array{columns: array<string, true>, binaryColumns: array<string, true>, records: list<Record>}> $tables */
            $tables = [];
            foreach ($graph->orderedRecords() as $orderedRecord) {
                $record = $records[$orderedRecord->key] ?? $orderedRecord;
                $tables[$record->table] ??= ['columns' => [], 'binaryColumns' => [], 'records' => []];
                foreach (array_keys($record->columns) as $column) {
                    $tables[$record->table]['columns'][(string) $column] = true;
                }
                foreach ($record->binaryColumns as $column) {
                    $tables[$record->table]['binaryColumns'][$column] = true;
                }
                $tables[$record->table]['records'][] = $record;
            }

            foreach ($tables as $table => $tableData) {
                $columns = array_map('strval', array_keys($tableData['columns']));
                $info = new TableInfo(
                    (string) $table,
                    $columns,
                    array_map('strval', array_keys($tableData['binaryColumns'])),
                    count($tableData['records']),
                );
                $this->beginTable($info, $context);
                try {
                    foreach ($tableData['records'] as $record) {
                        $row = [];
                        foreach ($columns as $column) {
                            $row[$column] = $record->columns[$column] ?? null;
                        }
                        $this->writeRow($row, $record, $info);
                    }
                } finally {
                    $this->endTable($info);
                }
            }
        } finally {
            $this->end($context);
        }
    }

    /**
     * Called once after validation and output-directory creation, before table processing begins.
     *
     * Use this optional hook to initialize output-level resources. If it throws, end() is not
     * called; after it returns successfully, end() is called even if later processing fails.
     */
    protected function begin(ExportContext $context): void
    {
    }

    /**
     * Called before the rows for one table are passed to writeRow().
     *
     * Override to open a per-table file or emit a table header. If this hook succeeds,
     * endTable() is called after the table's rows, even when row serialization throws.
     */
    protected function beginTable(TableInfo $table, ExportContext $context): void
    {
    }

    /**
     * Serializes one original record as a row in the current table.
     *
     * This is the required subclass method. The row is keyed by every column in
     * `$table->columns`, in that order; a missing column has a null value. Values are from the
     * original record, not the cycle-breaking version in orderedRecords(). Use the record for
     * identity and dependency metadata, and TableInfo for table-wide column and binary metadata.
     *
     * @param array<string, mixed> $row    Full row values keyed by column name.
     * @param Record               $record Original graph record represented by this row.
     * @param TableInfo            $table  Metadata for the current table group.
     */
    abstract protected function writeRow(array $row, Record $record, TableInfo $table): void;

    /**
     * Called after all rows for a table have been passed to writeRow().
     *
     * This hook is called in a finally block after beginTable() succeeds, including when a row
     * fails; use it to release table-level resources. It is not called if beginTable() itself
     * throws.
     */
    protected function endTable(TableInfo $table): void
    {
    }

    /**
     * Called once after table processing when begin() completed successfully.
     *
     * This hook runs in a finally block, including after a table or row failure. Use it to flush
     * and release output-level resources opened by begin().
     */
    protected function end(ExportContext $context): void
    {
    }

    /**
     * Creates a directory and its missing parents if necessary.
     *
     * This protected helper is available to subclasses. An existing directory is left unchanged;
     * failure to create the requested directory raises RuntimeException.
     *
     * @param string $directory   Directory path to create.
     * @param string $errorMessage sprintf() format string that receives the directory path.
     *
     * @throws \RuntimeException If the directory cannot be created.
     */
    protected function ensureDirectory(string $directory, string $errorMessage): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf($errorMessage, $directory));
        }
    }

    /**
     * Opens a file for writing, takes an exclusive lock, and truncates its previous contents.
     *
     * This helper is available to subclasses for files inside the output directory. The caller
     * must pass the returned stream to closeFile(), including on exceptional paths.
     *
     * @param string $file         File path to open.
     * @param string $errorMessage sprintf() format string that receives the file path.
     *
     * @return resource Locked writable stream.
     *
     * @throws \RuntimeException If the file cannot be opened, locked, or truncated.
     */
    protected function openFile(string $file, string $errorMessage)
    {
        $handle = @fopen($file, 'cb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf($errorMessage, $file));
        }
        if (!flock($handle, LOCK_EX) || !ftruncate($handle, 0)) {
            fclose($handle);
            throw new \RuntimeException(sprintf($errorMessage, $file));
        }

        return $handle;
    }

    /**
     * Flushes, unlocks, and closes a stream opened with openFile().
     *
     * @param resource $handle Stream to release.
     */
    protected function closeFile($handle): void
    {
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}