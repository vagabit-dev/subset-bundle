<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Exporter;

use Vagabit\SubsetBundle\Dumper\DeferredUpdate;
use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\Record;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;

/**
 * Template for exporters that serialize one record at a time in dependency order.
 *
 * The context's outputPath is treated as a file path; its parent directory is created before
 * begin() is called. The lifecycle is validate(), ensure the parent directory exists, begin(),
 * writeRow() for each ordered record, optional writeDeferredUpdate() calls, and finally end().
 * Complete original column values are supplied by default. A subclass may opt into temporary
 * cycle-breaking values by overriding deferCycleColumns(); when enabled, it must implement
 * writeDeferredUpdate() to serialize the values restored after all rows.
 *
 * The final validate() and export() methods preserve this traversal contract. Validation runs
 * before graph collection and again at the start of export(), so validation hooks must be safe to
 * repeat and must not perform output I/O. end() runs in a finally block after begin() succeeds.
 */
abstract class AbstractRowDumpExporter implements DumpExporterInterface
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
     * Override when this format needs extra checks. It is called as part of validate(), including
     * the repeat invocation at the start of export(), so it must be repeatable and side-effect free.
     */
    protected function validateDestination(ExportContext $context): void
    {
    }

    /**
     * Traverses the graph in dependency order and invokes the row lifecycle hooks.
     *
     * This final template creates the parent directory of outputPath, invokes begin(), writes all
     * ordered records, optionally emits deferred cycle updates, and invokes end(). Override the
     * hooks rather than this method to preserve the traversal and cleanup behavior.
     *
     * @throws \Throwable If validation, directory creation, a lifecycle hook, or serialization fails.
     */
    final public function export(DumpGraph $graph, ExportContext $context): void
    {
        $this->validate($context);
        $this->ensureDirectory(dirname($context->outputPath), sprintf('Unable to create %s dump directory "%%s".', strtoupper($this->getFormat())));
        $this->begin($context);
        try {
            $records = $graph->records();
            $deferCycleColumns = $this->deferCycleColumns();
            foreach ($graph->orderedRecords() as $orderedRecord) {
                $record = $records[$orderedRecord->key] ?? $orderedRecord;
                $values = $deferCycleColumns ? $orderedRecord->columns : $record->columns;
                $this->writeRow($record, $values);
            }
            if ($deferCycleColumns) {
                foreach ($graph->deferredUpdates() as $update) {
                    $this->writeDeferredUpdate($update);
                }
            }
        } finally {
            $this->end($context);
        }
    }

    /**
     * Called once after validation and parent-directory creation, before the first row.
     *
     * Use this optional hook to open the output destination or initialize serialization state. If
     * it throws, end() is not called; after it returns successfully, end() is called even when a
     * later row or deferred update fails.
     */
    protected function begin(ExportContext $context): void
    {
    }

    /**
     * Serializes one graph record using the supplied column values.
     *
     * This is the required subclass method. Calls occur in dependency order. With the default
     * deferCycleColumns() behavior, `$values` contains the complete original values from the
     * record. When deferCycleColumns() returns true, values for cycle-breaking columns may instead
     * be temporary nulls; those original values are delivered later through writeDeferredUpdate().
     * The `$record` still describes the original graph record and includes its table and identity.
     *
     * @param Record               $record Record being serialized.
     * @param array<string, mixed> $values Column values to write for this record.
     */
    abstract protected function writeRow(Record $record, array $values): void;

    /**
     * Called once after row and deferred-update processing when begin() completed successfully.
     *
     * This hook runs in a finally block even when writing fails; use it to flush and release
     * resources opened by begin().
     */
    protected function end(ExportContext $context): void
    {
    }

    /**
     * Controls whether cycle-breaking columns are emitted as temporary nulls and restored later.
     *
     * The default is false, so writeRow() receives complete original values and no deferred update
     * callbacks are made. Return true only when the format can represent a later update; then
     * override writeDeferredUpdate() to serialize each deferred set of original values.
     *
     * @return bool True to defer cycle columns until after all records have been written.
     */
    protected function deferCycleColumns(): bool
    {
        return false;
    }

    /**
     * Serializes values deferred while writing records involved in dependency cycles.
     *
     * Called after every row when deferCycleColumns() returns true, once for each graph deferred
     * update. The update identifies the original record and the column values to restore. The
     * default implementation throws LogicException, so subclasses opting into deferred values
     * must override this method.
     *
     * @param DeferredUpdate $update Record and original values to apply after row serialization.
     *
     * @throws \LogicException If deferred values are requested but this method is not implemented.
     */
    protected function writeDeferredUpdate(DeferredUpdate $update): void
    {
        throw new \LogicException(sprintf('Exporter "%s" has not implemented deferred cycle updates.', $this->getFormat()));
    }

    /**
     * Creates a directory and its missing parents if necessary.
     *
     * This protected helper is available to subclasses, for example when creating a secondary
     * destination. An existing directory is left unchanged; failure raises RuntimeException.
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
}