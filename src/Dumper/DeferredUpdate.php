<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

final class DeferredUpdate
{
    /** @param array<string, mixed> $columns */
    public function __construct(
        public readonly Record $record,
        public readonly array $columns,
    ) {
    }
}