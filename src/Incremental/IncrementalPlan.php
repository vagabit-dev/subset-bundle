<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

use Vagabit\SubsetBundle\Dumper\DumpGraph;

final class IncrementalPlan
{
    /** @param array<string, true> $updateKeys */
    public function __construct(
        public readonly DumpGraph $graph,
        public readonly ChangeSet $changes,
        public readonly Manifest $nextManifest,
        public readonly array $updateKeys,
    ) {
    }
}