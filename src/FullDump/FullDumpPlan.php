<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump;

final class FullDumpPlan
{
    /**
     * @param list<TablePlan> $tables
     * @param list<string> $unmappedTables
     */
    public function __construct(
        public readonly array $tables,
        public readonly array $unmappedTables = [],
    ) {
    }

    public function table(string $name): ?TablePlan
    {
        foreach ($this->tables as $table) {
            if (strcasecmp($table->table, $name) === 0) {
                return $table;
            }
        }

        return null;
    }
}