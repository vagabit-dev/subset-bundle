<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Exporter;

interface StreamingDumpExporterInterface extends DumpExporterInterface
{
    /** Opens the export destination and initializes full-dump state. */
    public function begin(ExportContext $context): void;

    /** @param iterable<array<string, mixed>> $rows Writes one bounded batch from a physical table. */
    public function writeRows(TableInfo $table, iterable $rows): void;

    /** Flushes and closes the destination after the last table. */
    public function finish(): void;
}