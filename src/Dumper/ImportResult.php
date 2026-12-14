<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

final class ImportResult
{
    public function __construct(
        public readonly string $dump,
        public readonly string $file,
        public readonly int $statementCount,
    ) {
    }
}