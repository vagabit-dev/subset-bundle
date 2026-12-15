<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Exporter;

use Vagabit\SubsetBundle\Dumper\DumpGraph;

/**
 * Serializes a collected subset graph in one output format.
 *
 * Register implementations as Symfony services. The bundle autoconfigures this interface; if
 * autoconfiguration is disabled, tag the service with this interface's service tag. Format names
 * must be unique among registered exporters because they are selected by configuration and the
 * dump command's `--format` option.
 *
 * A dump resolves each selected exporter's destination and calls validate() for every format
 * before collecting the graph. It then collects the graph once and calls export() in selected
 * format order. Validation is therefore a preflight operation: it must not create or modify
 * output. Exporter services may be reused, so initialize per-export state during export and
 * release resources even when writing fails.
 */
interface DumpExporterInterface
{
    /**
     * Returns this exporter's stable format identifier.
     *
     * Use a non-empty, preferably lowercase name such as `sql` or `csv`. It is the value users
     * place in configuration or pass to `--format`, and must not collide with another exporter.
     */
    public function getFormat(): string;

    /**
     * Calculates this format's default destination without performing filesystem I/O.
     *
     * The returned path may identify a file or a directory, as required by the format. The
     * dumper supplies the configured output directory and dump name. When a dump has an explicit
     * `output_file` and only one format is selected, that path is used instead of this result.
     *
     * @param string $directory Configured or invocation-level parent output directory.
     * @param string $dumpName  Name of the configured dump.
     *
     * @return string The complete output file or directory path for this format.
     */
    public function getOutputPath(string $directory, string $dumpName): string;

    /**
     * Checks whether this export can proceed for the supplied dump and destination.
     *
     * Called for every selected exporter before the graph is collected and before any exporter
     * writes output. Check format-specific options, schema support, and destination constraints
     * here, and throw an exception if the request cannot be fulfilled. Do not create directories,
     * open files, or otherwise modify the destination. The abstract exporter bases run their
     * final validation method again when export() starts, so validation must also be safe to repeat.
     *
     * @throws \Throwable When the selected options or destination are unsupported.
     */
    public function validate(ExportContext $context): void;

    /**
     * Writes the graph to the path provided in the export context.
     *
     * The graph is already collected; this method must not recollect entities. Honor
     * `$context->outputPath`, preserve dependency order where the format requires it, and release
     * any opened resources if an exception occurs. `DumpGraph::orderedRecords()` gives dependency
     * order and may contain temporary NULL values for columns deferred to break cycles;
     * `DumpGraph::records()` provides the original records and `DumpGraph::deferredUpdates()` the
     * corresponding deferred values. The table- and row-based abstract classes implement these
     * traversal conventions for common formats.
     *
     * @throws \Throwable When serialization or writing fails. A failure is propagated; outputs
     *                    already written by earlier exporters are not automatically rolled back.
     */
    public function export(DumpGraph $graph, ExportContext $context): void;
}