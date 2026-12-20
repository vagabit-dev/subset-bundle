<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Scenario;

/** @internal */
final class ScenarioOutcome
{
    /** @param array<string, int> $entityCounts */
    public function __construct(
        /** Records collected, deleted or (for imports) rows inserted. */
        public readonly int $records,
        public readonly int $outputBytes = 0,
        /** Statements executed (import) or rows affected (delete). */
        public readonly int $statements = 0,
        public readonly array $entityCounts = [],
    ) {
    }
}
