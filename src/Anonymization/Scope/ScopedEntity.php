<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Scope;

final class ScopedEntity
{
    /** @param array<string, string> $fields @param list<string> $implicitKeep @param array<string, string> $declaringFor */
    public function __construct(
        public readonly string $class,
        public readonly string $table,
        public readonly array $fields,
        public readonly array $implicitKeep,
        public readonly array $declaringFor,
    ) {
    }
}