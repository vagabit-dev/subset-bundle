<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

final class DiscoveryReport
{
    /**
     * @param array<string, int> $countsByEntity
     * @param array<int, array<string, int>> $countsByDepth
     * @param list<array{class: string, field: string, target: string, rows: int, nullable: bool}> $associations
     * @param list<array{class: string, field: string, target: string, rows: int, nullable: bool}> $cutOffs
     */
    public function __construct(
        public readonly int $recordCount,
        public readonly int $maxDepthReached,
        public readonly int $levels,
        public readonly array $countsByEntity,
        public readonly array $countsByDepth,
        public readonly array $associations,
        public readonly array $cutOffs,
    ) {
    }

    public function hasNonNullableCutOffs(): bool
    {
        foreach ($this->cutOffs as $cutOff) {
            if ($cutOff['rows'] > 0 && !$cutOff['nullable']) {
                return true;
            }
        }

        return false;
    }
}