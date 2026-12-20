<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Validation;

final class ValidationIssue
{
    public function __construct(
        public readonly IssueType $type,
        public readonly string $entity,
        public readonly ?string $field,
        public readonly ?string $file,
        public readonly ?int $line,
        public readonly ?string $from,
        public readonly ?string $to,
        public readonly string $message,
    ) {
    }
}