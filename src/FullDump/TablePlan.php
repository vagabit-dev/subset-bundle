<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump;

use Vagabit\SubsetBundle\Anonymization\FieldRule;

final class TablePlan
{
    /**
     * @param list<string> $primaryKey
     * @param array<string, FieldRule> $sqlRules
     * @param array<string, FieldRule> $phpRules
     * @param array<string, string> $fieldMappings Database column => mapped field name.
     * @param array<string, FieldRule> $entityRules Mapped field name => effective rule.
     * @param array<string, string> $columnTypes Database column => Doctrine/DBAL type name.
     */
    public function __construct(
        public readonly string $table,
        public readonly ?string $entityClass,
        public readonly array $primaryKey,
        public readonly array $sqlRules,
        public readonly array $phpRules,
        public readonly array $fieldMappings = [],
        public readonly array $entityRules = [],
        public readonly bool $mapped = false,
        public readonly array $columnTypes = [],
    ) {
    }
}