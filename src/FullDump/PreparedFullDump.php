<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump;

use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Config\DumpConfig;

final class PreparedFullDump
{
    public function __construct(
        public readonly DumpConfig $dump,
        public readonly AnonymizationConfig $anonymization,
        public readonly FullDumpPlan $plan,
    ) {
    }
}