<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Exporter;

/**
 * Describes one physical table passed to an AbstractTableDumpExporter or streaming exporter.
 *
 * Column lists preserve schema order. A row passed to writeRow() or writeRows() contains these
 * columns; columns absent from an individual record have a null value.
 */
final class TableInfo
{
    /**
     * @param string       $name          Physical table name.
     * @param list<string> $columns       Ordered table columns from Doctrine DBAL metadata.
     * @param list<string> $binaryColumns Columns identified as binary by at least one record.
     * @param int          $recordCount   Number of records that will be written for this table.
     * @param list<string> $primaryKey    Physical primary-key columns, if available.
     */
    public function __construct(
        public readonly string $name,
        public readonly array $columns,
        public readonly array $binaryColumns,
        public readonly int $recordCount,
        public readonly ?string $autoIncrementColumn = null,
        public readonly array $primaryKey = [],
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