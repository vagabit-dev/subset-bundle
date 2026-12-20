<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Exporter;

use Doctrine\ORM\EntityManagerInterface;
use Vagabit\SubsetBundle\Config\DumpConfig;

/**
 * Immutable configuration and destination information supplied to an exporter for one dump.
 *
 * The output path is resolved for the current format. Metadata contains scalar connection and
 * dump details and may include null values when a database setting is unavailable.
 */
final class ExportContext
{
    /**
     * @param DumpConfig                 $dump         Configuration of the dump being exported.
     * @param EntityManagerInterface    $entityManager ORM entity manager selected by the dump.
     * @param string                    $outputPath   Resolved file or directory path for this format.
     * @param string                    $schemaMode   Schema mode: `none`, `full`, or `involved`.
     * @param array<string, scalar|null> $metadata    Available dump and database metadata.
     * @param array<string, true>        $updateKeys   Modified records to emit as UPDATE statements or CSV update rows.
     * @param list<TableInfo>            $streamTables Physical table information for streaming full-database exports.
     */
    public function __construct(
        public readonly DumpConfig $dump,
        public readonly EntityManagerInterface $entityManager,
        public readonly string $outputPath,
        public readonly string $schemaMode,
        public readonly array $metadata = [],
        public readonly array $updateKeys = [],
        public readonly array $streamTables = [],
    ) {
    }
}