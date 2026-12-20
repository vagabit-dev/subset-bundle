<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Scan;

final class PendingMergeResult
{
    /** @param list<string> $updatedFiles @param list<string> $removedPendingFiles @param list<string> $pendingFiles */
    public function __construct(
        public readonly array $updatedFiles,
        public readonly array $removedPendingFiles,
        public readonly array $pendingFiles,
    ) {
    }
}