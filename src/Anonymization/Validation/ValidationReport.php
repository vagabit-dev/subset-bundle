<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Validation;

final class ValidationReport
{
    /** @param list<ValidationIssue> $issues */
    public function __construct(
        public readonly string $profile,
        public readonly string $dump,
        public readonly int $entityCount,
        public readonly array $issues,
    ) {
    }

    public function hasIssues(): bool
    {
        return $this->issues !== [];
    }
}