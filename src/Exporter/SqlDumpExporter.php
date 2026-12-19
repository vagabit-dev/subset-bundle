<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Exporter;

use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\SchemaWriter;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;

final class SqlDumpExporter implements DumpExporterInterface
{
    public function __construct(
        private readonly SqlWriter $sqlWriter,
        private readonly SchemaWriter $schemaWriter,
    ) {
    }

    public function getFormat(): string
    {
        return 'sql';
    }

    public function getOutputPath(string $directory, string $dumpName): string
    {
        return rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$dumpName.'.sql';
    }

    public function validate(ExportContext $context): void
    {
    }

    public function export(DumpGraph $graph, ExportContext $context): void
    {
        $schemaStatements = match ($context->schemaMode) {
            SubsetDumper::SCHEMA_FULL => $this->schemaWriter->createStatements(
                $context->entityManager,
                includeUnmappedColumns: $context->dump->options->dumpUnmappedColumns,
                graph: $graph,
            ),
            SubsetDumper::SCHEMA_INVOLVED => $this->schemaWriter->createStatements(
                $context->entityManager,
                $graph,
                $context->dump->options->dumpUnmappedColumns,
            ),
            default => [],
        };

        $directory = dirname($context->outputPath);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Unable to create dump directory "%s".', $directory));
        }

        // Keep the output streamed to disk; peak memory does not grow with the SQL dump size.
        $handle = @fopen($context->outputPath, 'cb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Unable to write SQL dump to "%s".', $context->outputPath));
        }
        try {
            if (!flock($handle, LOCK_EX) || !ftruncate($handle, 0)) {
                throw new \RuntimeException(sprintf('Unable to write SQL dump to "%s".', $context->outputPath));
            }
            try {
                $connection = $context->entityManager->getConnection();
                $this->sqlWriter->writeTo(
                    $handle,
                    $graph,
                    $connection->getDatabasePlatform(),
                    $context->dump->options,
                    $schemaStatements,
                    $context->metadata,
                    $context->updateKeys,
                );
            } catch (\RuntimeException $exception) {
                throw new \RuntimeException(sprintf('Unable to write SQL dump to "%s".', $context->outputPath), 0, $exception);
            }
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }
}