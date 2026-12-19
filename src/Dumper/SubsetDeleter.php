<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;

class SubsetDeleter
{
    private const MAX_PARAMETERS = 900;

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly SubsetDumper $subsetDumper,
        private readonly SqlWriter $sqlWriter,
        private readonly ?SubsetProfiler $profiler = null,
    ) {
    }

    public function delete(
        DumpConfig $dump,
        bool $dryRun = false,
        ?DumpProgressListenerInterface $progress = null,
        bool $disableForeignKeys = false,
    ): DeleteResult {
        return $this->profiled('delete', fn (): DeleteResult => $this->deleteSubset($dump, $dryRun, $progress, $disableForeignKeys));
    }

    private function deleteSubset(
        DumpConfig $dump,
        bool $dryRun,
        ?DumpProgressListenerInterface $progress,
        bool $disableForeignKeys,
    ): DeleteResult {
        $manager = $this->managerRegistry->getManager($dump->entityManager);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \RuntimeException(sprintf('Manager "%s" is not a Doctrine ORM entity manager.', $dump->entityManager));
        }

        $graph = $this->subsetDumper->collect($dump, $progress, false, $dump->options->autodiscovery);
        $report = $graph->discoveryReport();
        if ($dump->options->autodiscovery && $report?->hasNonNullableCutOffs()) {
            $cutOffs = array_filter($report->cutOffs, static fn (array $cutOff): bool => $cutOff['rows'] > 0 && !$cutOff['nullable']);
            $details = array_map(
                static fn (array $cutOff): string => sprintf('%s::%s → %s (%d row(s))', $cutOff['class'], $cutOff['field'], $cutOff['target'], $cutOff['rows']),
                $cutOffs,
            );

            throw new \RuntimeException(sprintf(
                'Deletion refused: autodiscovery depth limit %s leaves non-nullable referencing rows outside the subset: %s.',
                $dump->options->autodiscoveryDepth === null ? 'unlimited' : (string) $dump->options->autodiscoveryDepth,
                implode('; ', $details),
            ));
        }
        $records = $graph->orderedRecords();
        foreach ($report?->cutOffs ?? [] as $cutOff) {
            if ($cutOff['nullable']) {
                $graph->addWarning(sprintf(
                    'Autodiscovery depth limit leaves %d nullable referencing row(s) at %s::%s → %s.',
                    $cutOff['rows'],
                    $cutOff['class'],
                    $cutOff['field'],
                    $cutOff['target'],
                ));
            }
        }
        $connection = $manager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $tables = array_values(array_unique(array_map(static fn (Record $record): string => $record->table, $records)));
        $deleteRecords = array_reverse($records);
        $deleteBatches = $this->deleteBatches($deleteRecords, $platform, $graph->deferredDependencies(), $dryRun);

        if ($dryRun) {
            $deletedRows = $this->executeDeleteBatches($connection, $deleteBatches, $platform, true);
            $this->profiler?->addRows('delete', $deletedRows);

            return new DeleteResult($dump->name, $graph->count(), $this->subsetDumper->countEntities($graph), $graph->warnings(), true, $deletedRows);
        }

        $disableStatements = $disableForeignKeys
            ? $this->executableStatements($this->sqlWriter->foreignKeyToggleStatements($platform, $tables, true))
            : [];
        $restoreStatements = $disableForeignKeys
            ? $this->executableStatements($this->sqlWriter->foreignKeyToggleStatements($platform, $tables, false))
            : [];
        $foreignKeysDisabled = false;
        $deletedRows = 0;
        try {
            foreach ($disableStatements as $statement) {
                $connection->executeStatement($statement);
                $foreignKeysDisabled = true;
            }

            $connection->beginTransaction();
            try {
                $this->executeDeferredUpdateBatches($connection, $graph->deferredUpdates(), $platform);

                $deletedRows = $this->executeDeleteBatches($connection, $deleteBatches, $platform, false);

                $connection->commit();
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    try {
                        $connection->rollBack();
                    } catch (\Throwable) {
                        // Keep the original failure.
                    }
                }
                throw $exception;
            }
        } catch (\Throwable $exception) {
            if ($foreignKeysDisabled) {
                try {
                    foreach ($restoreStatements as $statement) {
                        $connection->executeStatement($statement);
                    }
                } catch (\Throwable) {
                    // Keep the original failure.
                }
            }
            throw $exception;
        }

        if ($foreignKeysDisabled) {
            foreach ($restoreStatements as $statement) {
                $connection->executeStatement($statement);
            }
        }

        $this->profiler?->addRows('delete', $deletedRows);

        return new DeleteResult($dump->name, $graph->count(), $this->subsetDumper->countEntities($graph), $graph->warnings(), false, $deletedRows);
    }

    private function profiled(string $phase, callable $operation): mixed
    {
        return $this->profiler === null ? $operation() : $this->profiler->measure($phase, $operation);
    }

    /** @param list<list<Record>> $batches */
    private function executeDeleteBatches(
        \Doctrine\DBAL\Connection $connection,
        array $batches,
        \Doctrine\DBAL\Platforms\AbstractPlatform $platform,
        bool $dryRun,
    ): int {
        $affectedRows = 0;
        foreach ($batches as $batch) {
            $record = $batch[0];
            $allColumns = str_starts_with($record->key, 'join:')
                || (str_starts_with($record->key, 'table:') && $record->identifierColumns === []);
            if (count($batch) === 1) {
                [$where, $parameters, $types] = $this->predicate($record, $platform, $allColumns);
            } else {
                [$where, $parameters, $types] = $this->batchPredicate($batch, $platform, $allColumns);
            }

            $table = $this->sqlWriter->quoteTableName($platform, $record);
            if ($dryRun) {
                $affectedRows += (int) $connection->executeQuery(
                    sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where),
                    $parameters,
                    $types,
                )->fetchOne();
            } else {
                $affectedRows += $connection->executeStatement(
                    sprintf('DELETE FROM %s WHERE %s', $table, $where),
                    $parameters,
                    $types,
                );
            }
        }

        return $affectedRows;
    }

    /**
     * @param list<Record> $records
     * @param array<string, array<string, true>> $ignoredEdges
     * @return list<list<Record>>
     */
    private function deleteBatches(
        array $records,
        \Doctrine\DBAL\Platforms\AbstractPlatform $platform,
        array $ignoredEdges,
        bool $ignoreAllEdges,
    ): array
    {
        $recordsByKey = [];
        $recordTables = [];
        $tableOrder = [];
        $remainingByTable = [];
        foreach ($records as $record) {
            $table = $this->sqlWriter->quoteTableName($platform, $record);
            if (!isset($remainingByTable[$table])) {
                $tableOrder[] = $table;
                $remainingByTable[$table] = 0;
            }
            ++$remainingByTable[$table];
            $recordsByKey[$record->key] = $record;
            $recordTables[$record->key] = $table;
        }

        $dependenciesByKey = [];
        $dependentCount = array_fill_keys(array_keys($recordsByKey), 0);
        foreach ($records as $record) {
            if ($ignoreAllEdges) {
                continue;
            }
            foreach ($record->dependencies as $dependencyKey) {
                if (!isset($recordsByKey[$dependencyKey]) || isset($ignoredEdges[$record->key][$dependencyKey])) {
                    continue;
                }
                $dependenciesByKey[$record->key][] = $dependencyKey;
                ++$dependentCount[$dependencyKey];
            }
        }

        $readyQueues = [];
        $readyHeads = array_fill_keys($tableOrder, 0);
        $readyCounts = array_fill_keys($tableOrder, 0);
        foreach ($records as $record) {
            if ($dependentCount[$record->key] === 0) {
                $table = $recordTables[$record->key];
                $readyQueues[$table][] = $record->key;
                ++$readyCounts[$table];
            }
        }

        $batches = [];
        $remaining = count($recordsByKey);
        while ($remaining > 0) {
            $selectedTable = null;
            $mostReady = 0;
            foreach ($tableOrder as $table) {
                if ($remainingByTable[$table] === 0 || $readyCounts[$table] === 0) {
                    continue;
                }
                if ($readyCounts[$table] === $remainingByTable[$table]) {
                    $selectedTable = $table;
                    break;
                }
                if ($readyCounts[$table] > $mostReady) {
                    $mostReady = $readyCounts[$table];
                    $selectedTable = $table;
                }
            }

            if ($selectedTable === null) {
                // A non-nullable cycle has no safe ready row. Preserve the previous row-wise fallback for this case.
                foreach ($records as $record) {
                    if (isset($recordsByKey[$record->key])) {
                        $readyKeys = [$record->key];
                        break;
                    }
                }
            } else {
                // Take a snapshot: rows unlocked by this set must wait for the next statement to avoid deleting
                // rows that depend on each other in one multi-row statement on databases with immediate FK checks.
                $readyKeys = [];
                for ($index = 0, $readyCount = $readyCounts[$selectedTable]; $index < $readyCount; ++$index) {
                    $readyKeys[] = $readyQueues[$selectedTable][$readyHeads[$selectedTable]++];
                    --$readyCounts[$selectedTable];
                }
            }

            $readyRecords = array_map(static fn (string $key): Record => $recordsByKey[$key], $readyKeys);
            $this->appendDeleteBatches($batches, $readyRecords, $platform);
            foreach ($readyKeys as $key) {
                $record = $recordsByKey[$key];
                unset($recordsByKey[$key]);
                --$remaining;
                $table = $recordTables[$key];
                --$remainingByTable[$table];

                foreach ($dependenciesByKey[$key] ?? [] as $dependencyKey) {
                    if (!isset($recordsByKey[$dependencyKey])) {
                        continue;
                    }
                    if (--$dependentCount[$dependencyKey] === 0) {
                        $dependencyTable = $recordTables[$dependencyKey];
                        $readyQueues[$dependencyTable][] = $dependencyKey;
                        ++$readyCounts[$dependencyTable];
                    }
                }
            }
        }

        return $batches;
    }

    /** @param list<list<Record>> $batches @param list<Record> $readyRecords */
    private function appendDeleteBatches(array &$batches, array $readyRecords, \Doctrine\DBAL\Platforms\AbstractPlatform $platform): void
    {
        $groups = [];
        $groupIndexes = [];
        foreach ($readyRecords as $record) {
            $allColumns = str_starts_with($record->key, 'join:')
                || (str_starts_with($record->key, 'table:') && $record->identifierColumns === []);
            $signature = $this->deleteBatchSignature($record, $platform, $allColumns);
            if ($signature === null) {
                $groups[] = ['records' => [$record], 'batch_size' => 1];

                continue;
            }

            if (!isset($groupIndexes[$signature])) {
                $columns = $allColumns ? array_keys($record->columns) : $record->identifierColumns;
                $groupIndexes[$signature] = count($groups);
                $groups[] = [
                    'records' => [],
                    'batch_size' => max(1, intdiv(self::MAX_PARAMETERS, count($columns))),
                ];
            }
            $groups[$groupIndexes[$signature]]['records'][] = $record;
        }

        foreach ($groups as $group) {
            foreach (array_chunk($group['records'], $group['batch_size']) as $batch) {
                $batches[] = $batch;
            }
        }
    }

    /** @param list<DeferredUpdate> $updates */
    private function executeDeferredUpdateBatches(
        \Doctrine\DBAL\Connection $connection,
        array $updates,
        \Doctrine\DBAL\Platforms\AbstractPlatform $platform,
    ): void {
        $groups = [];
        $groupIndexes = [];
        foreach ($updates as $update) {
            $record = $update->record;
            if ($record->identifierColumns === []) {
                throw new \LogicException(sprintf('Cannot null deferred columns for record "%s" without identifier columns.', $record->key));
            }
            $columns = array_map('strval', array_keys($update->columns));
            sort($columns, SORT_STRING);
            $signature = $this->deleteBatchSignature($record, $platform, false);
            $groupKey = $signature === null
                ? null
                : serialize([$signature, $columns, array_map(fn (string $column): string => $this->quoteColumn($record, $column, $platform), $columns)]);
            if ($groupKey === null) {
                $groups[] = ['updates' => [$update], 'columns' => $columns, 'batch_size' => 1];

                continue;
            }
            if (!isset($groupIndexes[$groupKey])) {
                $groupIndexes[$groupKey] = count($groups);
                $groups[] = [
                    'updates' => [],
                    'columns' => $columns,
                    'batch_size' => max(1, intdiv(self::MAX_PARAMETERS, count($record->identifierColumns))),
                ];
            }
            $groups[$groupIndexes[$groupKey]]['updates'][] = $update;
        }

        foreach ($groups as $group) {
            foreach (array_chunk($group['updates'], $group['batch_size']) as $updateBatch) {
                $record = $updateBatch[0]->record;
                $records = array_map(static fn (DeferredUpdate $update): Record => $update->record, $updateBatch);
                $set = array_map(fn (string $column): string => $this->quoteColumn($record, $column, $platform).' = NULL', $group['columns']);
                [$where, $parameters, $types] = count($records) === 1
                    ? $this->predicate($record, $platform)
                    : $this->batchPredicate($records, $platform, false);
                $connection->executeStatement(
                    sprintf('UPDATE %s SET %s WHERE %s', $this->sqlWriter->quoteTableName($platform, $record), implode(', ', $set), $where),
                    $parameters,
                    $types,
                );
            }
        }
    }

    private function deleteBatchSignature(Record $record, \Doctrine\DBAL\Platforms\AbstractPlatform $platform, bool $allColumns): ?string
    {
        $columns = $allColumns ? array_keys($record->columns) : $record->identifierColumns;
        if ($columns === [] || count($columns) > self::MAX_PARAMETERS) {
            return null;
        }
        foreach ($columns as $column) {
            if (!array_key_exists($column, $record->columns) || $record->columns[$column] === null) {
                return null;
            }
        }

        $quotedColumns = array_map(fn (string $column): string => $this->quoteColumn($record, $column, $platform), $columns);

        return serialize([
            $record->table,
            $this->sqlWriter->quoteTableName($platform, $record),
            $quotedColumns,
            $record->binaryColumns,
            $allColumns,
        ]);
    }

    /** @param list<Record> $records @return array{string, list<mixed>, list<int|ParameterType>} */
    private function batchPredicate(array $records, \Doctrine\DBAL\Platforms\AbstractPlatform $platform, bool $allColumns): array
    {
        $firstRecord = $records[0];
        $columns = $allColumns ? array_keys($firstRecord->columns) : $firstRecord->identifierColumns;
        $quotedColumns = array_map(fn (string $column): string => $this->quoteColumn($firstRecord, $column, $platform), $columns);
        $parameters = [];
        $types = [];
        $binaryColumns = array_fill_keys($firstRecord->binaryColumns, true);

        foreach ($records as $record) {
            foreach ($columns as $column) {
                $value = $record->columns[$column];
                $parameters[] = $value;
                $types[] = $this->parameterType($record, $column, $value, $binaryColumns);
            }
        }

        if (count($columns) === 1) {
            $where = $quotedColumns[0].' IN ('.implode(', ', array_fill(0, count($records), '?')).')';
        } else {
            $tuple = '('.implode(' AND ', array_map(static fn (string $column): string => $column.' = ?', $quotedColumns)).')';
            $where = '('.implode(' OR ', array_fill(0, count($records), $tuple)).')';
        }

        return [$where, $parameters, $types];
    }

    /** @return array{string, list<mixed>, list<int|ParameterType>} */
    private function predicate(Record $record, \Doctrine\DBAL\Platforms\AbstractPlatform $platform, bool $allColumns = false): array
    {
        $columns = $allColumns ? array_keys($record->columns) : $record->identifierColumns;
        if ($columns === []) {
            throw new \LogicException(sprintf('Cannot safely delete record "%s" without predicate columns.', $record->key));
        }

        $conditions = [];
        $parameters = [];
        $types = [];
        $binaryColumns = array_fill_keys($record->binaryColumns, true);
        foreach ($columns as $column) {
            if (!array_key_exists($column, $record->columns)) {
                throw new \LogicException(sprintf('Cannot delete record "%s": predicate column "%s" is missing.', $record->key, $column));
            }
            $value = $record->columns[$column];
            $quotedColumn = $this->quoteColumn($record, $column, $platform);
            if ($value === null) {
                $conditions[] = $quotedColumn.' IS NULL';

                continue;
            }

            $conditions[] = $quotedColumn.' = ?';
            $parameters[] = $value;
            $types[] = $this->parameterType($record, $column, $value, $binaryColumns);
        }

        return [implode(' AND ', $conditions), $parameters, $types];
    }

    /** @param array<string, true>|null $binaryColumns */
    private function parameterType(Record $record, string $column, mixed $value, ?array $binaryColumns = null): int|ParameterType
    {
        $binaryColumns ??= array_fill_keys($record->binaryColumns, true);

        return isset($binaryColumns[$column])
            ? ParameterType::BINARY
            : (is_int($value) ? ParameterType::INTEGER : (is_bool($value) ? ParameterType::BOOLEAN : ParameterType::STRING));
    }

    private function quoteColumn(Record $record, string $column, \Doctrine\DBAL\Platforms\AbstractPlatform $platform): string
    {
        return $record->sqlColumnNames[$column] ?? $platform->quoteIdentifier($column);
    }

    /** @param list<string> $statements @return list<string> */
    private function executableStatements(array $statements): array
    {
        return array_values(array_filter($statements, static fn (string $statement): bool => trim($statement) !== '' && !str_starts_with(ltrim($statement), '--')));
    }
}