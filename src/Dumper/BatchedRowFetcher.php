<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

final class BatchedRowFetcher
{
    private const BATCH_SIZE = 500;
    private const MAX_PARAMETERS = 900;

    /**
     * Fetches the rows matching many equality filters on the same columns of one table.
     *
     * Batchable requests (all values are integers or strings) are fetched with `col IN (...)` for a single column or
     * `(a = ? AND b = ?) OR ...` for several, then mapped back to their requests by value. If the database returned a
     * row that cannot be mapped back (e.g. it compares strings case-insensitively), the requests left without a row
     * are re-queried one by one, as are non-batchable requests; the result is therefore always the same as running
     * `SELECT * FROM table WHERE a = ? AND b = ?` for every request.
     *
     * @param list<string> $columns
     * @param array<int|string, list<mixed>> $valueSets request key => values, in column order
     * @param list<Type> $columnTypes
     * @return array<int|string, non-empty-list<array<string, mixed>>> request key => matching rows
     */
    public function fetchMatchingRows(
        Connection $connection,
        AbstractPlatform $platform,
        string $quotedTable,
        array $columns,
        array $valueSets,
        ?string $additionalWhere = null,
        array $columnTypes = [],
    ): array {
        if ($columnTypes !== [] && count($columnTypes) !== count($columns)) {
            throw new \InvalidArgumentException('The number of bound column types must match the number of columns.');
        }
        $quotedColumns = array_map(static fn (string $column): string => $platform->quoteIdentifier($column), $columns);

        $batchable = [];
        $individual = [];
        foreach ($valueSets as $requestKey => $values) {
            $lookupKey = $this->lookupKey($values);
            if ($lookupKey === null) {
                $individual[] = $requestKey;
            } else {
                $batchable[$lookupKey][] = $requestKey;
            }
        }

        $result = [];
        $chunkSize = max(1, min(self::BATCH_SIZE, intdiv(self::MAX_PARAMETERS, max(1, count($columns)))));
        foreach (array_chunk($batchable, $chunkSize, true) as $chunk) {
            $parameters = [];
            $parameterTypes = [];
            if (count($columns) === 1) {
                $where = $quotedColumns[0].' IN ('.implode(', ', array_fill(0, count($chunk), '?')).')';
                foreach ($chunk as $requestKeys) {
                    $parameters[] = $valueSets[$requestKeys[0]][0];
                    if ($columnTypes !== []) {
                        $parameterTypes[] = $columnTypes[0];
                    }
                }
            } else {
                $tuple = '('.implode(' AND ', array_map(static fn (string $column): string => $column.' = ?', $quotedColumns)).')';
                $where = implode(' OR ', array_fill(0, count($chunk), $tuple));
                foreach ($chunk as $requestKeys) {
                    array_push($parameters, ...$valueSets[$requestKeys[0]]);
                    array_push($parameterTypes, ...$columnTypes);
                }
            }
            if ($additionalWhere !== null) {
                $where = '('.$where.') AND ('.$additionalWhere.')';
            }

            $rowColumns = null;
            $hasUnmatchedRow = false;
            foreach ($connection->fetchAllAssociative('SELECT * FROM '.$quotedTable.' WHERE '.$where, $parameters, $parameterTypes) as $row) {
                if ($rowColumns === null) {
                    $columnsByLowerName = $this->columnsByLowerName(array_keys($row));
                    $rowColumns = array_map(static fn (string $column): ?string => $columnsByLowerName[strtolower($column)] ?? null, $columns);
                }
                $values = [];
                foreach ($rowColumns as $rowColumn) {
                    $values[] = $rowColumn === null ? null : $row[$rowColumn];
                }
                $lookupKey = $this->lookupKey($values);
                if ($lookupKey === null || !isset($chunk[$lookupKey])) {
                    $hasUnmatchedRow = true;
                    continue;
                }
                foreach ($chunk[$lookupKey] as $requestKey) {
                    $result[$requestKey][] = $row;
                }
            }

            if ($hasUnmatchedRow) {
                foreach ($chunk as $requestKeys) {
                    foreach ($requestKeys as $requestKey) {
                        if (!isset($result[$requestKey])) {
                            $individual[] = $requestKey;
                        }
                    }
                }
            }
        }

        if ($individual !== []) {
            $where = implode(' AND ', array_map(static fn (string $column): string => $column.' = ?', $quotedColumns));
            if ($additionalWhere !== null) {
                $where = '('.$where.') AND ('.$additionalWhere.')';
            }
            foreach ($individual as $requestKey) {
                $rows = $connection->fetchAllAssociative('SELECT * FROM '.$quotedTable.' WHERE '.$where, $valueSets[$requestKey], $columnTypes);
                if ($rows !== []) {
                    $result[$requestKey] = $rows;
                }
            }
        }

        return $result;
    }

    /**
     * Unambiguous lookup key of a tuple of integer or string values (length-prefixed, so it can never be numeric and
     * never collide). Returns null for any other value, which is then handled by the exact per-request fallback.
     *
     * @param list<mixed> $values
     */
    public function lookupKey(array $values): ?string
    {
        $key = '';
        foreach ($values as $value) {
            if (is_int($value)) {
                $value = (string) $value;
            } elseif (!is_string($value)) {
                return null;
            }
            $key .= strlen($value).':'.$value;
        }

        return $key;
    }

    /**
     * @param list<int|string> $columns
     * @return array<string, string>
     */
    private function columnsByLowerName(array $columns): array
    {
        $columnsByLowerName = [];
        foreach ($columns as $column) {
            $columnsByLowerName[strtolower((string) $column)] ??= (string) $column;
        }

        return $columnsByLowerName;
    }
}