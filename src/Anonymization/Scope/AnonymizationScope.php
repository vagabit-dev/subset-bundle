<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Scope;

final class AnonymizationScope
{
    /**
     * @param array<string, ScopedEntity> $entities
     * @param array<string, array<string, array{type: string, notnull: bool, default: mixed}>> $unmappedColumns
     */
    public function __construct(
        public readonly array $entities,
        public readonly array $unmappedColumns = [],
    ) {
    }
}