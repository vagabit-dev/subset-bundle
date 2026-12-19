<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Vagabit\SubsetBundle\Incremental\ChangeSet;

final class DumpResult
{
    /** @var array<string, string> */
    public readonly array $outputs;

    /** @param list<string> $warnings @param array<string, int> $entityCounts @param array<string, string> $outputs */
    public function __construct(
        public readonly string $dump,
        public readonly string $file,
        public readonly int $recordCount,
        public readonly array $warnings = [],
        public readonly array $entityCounts = [],
        public readonly string $format = 'sql',
        array $outputs = [],
        public readonly bool $dryRun = false,
        public readonly ?ChangeSet $changes = null,
    ) {
        $this->outputs = $outputs === [] ? [$format => $file] : $outputs;
    }
}