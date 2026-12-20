<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Scan;

use Vagabit\SubsetBundle\Anonymization\Validation\ValidationReport;

final class ScanResult
{
    /** @param array<string, string> $files @param list<string> $deleteFiles */
    public function __construct(
        public readonly ValidationReport $report,
        public readonly array $files,
        public readonly array $deleteFiles = [],
    ) {
    }
}