<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

final class Record
{
    /** @param array<string, mixed> $columns @param list<string> $dependencies @param list<string> $identifierColumns @param list<string> $binaryColumns @param array<string, string> $sqlColumnNames */
    public function __construct(
        public readonly string $key,
        public readonly string $table,
        public readonly array $columns,
        public readonly array $dependencies = [],
        public readonly array $identifierColumns = [],
        public readonly bool $autoIncrement = false,
        public readonly array $binaryColumns = [],
        public readonly ?string $sqlTableName = null,
        public readonly array $sqlColumnNames = [],
        public readonly ?string $fingerprint = null,
        public readonly ?string $version = null,
    ) {
    }
}