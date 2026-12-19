<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

final class MaxRecordsGuard
{
    public static function assertWithinLimit(DumpGraph $graph, ?int $maxRecords): void
    {
        $count = $graph->count();
        if ($maxRecords === null || $count <= $maxRecords) {
            return;
        }

        $countsByTable = [];
        foreach ($graph->records() as $record) {
            $countsByTable[$record->table] = ($countsByTable[$record->table] ?? 0) + 1;
        }
        ksort($countsByTable);
        $tableCounts = implode(', ', array_map(
            static fn (string $table, int $tableCount): string => sprintf('%s=%d', $table, $tableCount),
            array_keys($countsByTable),
            array_values($countsByTable),
        ));

        throw new \RuntimeException(sprintf(
            'The dump exceeded the configured max_records limit of %d (current record count: %d). Records by table: %s.',
            $maxRecords,
            $count,
            $tableCounts,
        ));
    }
}