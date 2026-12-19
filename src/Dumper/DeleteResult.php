<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

final class DeleteResult
{
    /** @param list<string> $warnings @param array<string, int> $entityCounts */
    public function __construct(
        public readonly string $dump,
        public readonly int $recordCount,
        public readonly array $entityCounts,
        public readonly array $warnings,
        public readonly bool $dryRun,
        public readonly int $deletedRows,
    ) {
    }
}