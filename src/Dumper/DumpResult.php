<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

final class DumpResult
{
    /** @param list<string> $warnings @param array<string, int> $entityCounts */
    public function __construct(
        public readonly string $dump,
        public readonly string $file,
        public readonly int $recordCount,
        public readonly array $warnings = [],
        public readonly array $entityCounts = [],
    ) {
    }
}