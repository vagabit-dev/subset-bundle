<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Exporter;

/**
 * Describes one table group passed to an AbstractTableDumpExporter.
 *
 * Column lists preserve first-seen order while combining the columns of every record in the
 * table. A row passed to writeRow() contains every column in this union; columns absent from an
 * individual record have a null value.
 */
final class TableInfo
{
    /**
     * @param string       $name          Logical table name used by records in the graph.
     * @param list<string> $columns       Union of this table's columns in first-seen order.
     * @param list<string> $binaryColumns Columns identified as binary by at least one record.
     * @param int          $recordCount   Number of records that will be written for this table.
     */
    public function __construct(
        public readonly string $name,
        public readonly array $columns,
        public readonly array $binaryColumns,
        public readonly int $recordCount,
    ) {
    }

    /**
     * Reports whether a column is marked as binary in any record for this table.
     *
     * @param string $column Column name to inspect.
     *
     * @return bool True when the column should be treated as binary.
     */
    public function isBinary(string $column): bool
    {
        return in_array($column, $this->binaryColumns, true);
    }
}