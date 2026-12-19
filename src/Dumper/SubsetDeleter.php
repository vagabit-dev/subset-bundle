<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Vagabit\SubsetBundle\Config\DumpConfig;

class SubsetDeleter
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly SubsetDumper $subsetDumper,
        private readonly SqlWriter $sqlWriter,
    ) {
    }

    public function delete(
        DumpConfig $dump,
        bool $dryRun = false,
        ?DumpProgressListenerInterface $progress = null,
        bool $disableForeignKeys = false,
    ): DeleteResult {
        $manager = $this->managerRegistry->getManager($dump->entityManager);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \RuntimeException(sprintf('Manager "%s" is not a Doctrine ORM entity manager.', $dump->entityManager));
        }

        $graph = $this->subsetDumper->collect($dump, $progress, false);
        $records = $graph->orderedRecords();
        $connection = $manager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $tables = array_values(array_unique(array_map(static fn (Record $record): string => $record->table, $records)));
        $deleteRecords = array_reverse($records);

        if ($dryRun) {
            $deletedRows = 0;
            foreach ($deleteRecords as $record) {
                [$where, $parameters, $types] = $this->predicate($record, $platform, str_starts_with($record->key, 'join:'));
                $deletedRows += (int) $connection->executeQuery(
                    sprintf('SELECT COUNT(*) FROM %s WHERE %s', $this->sqlWriter->quoteTableName($platform, $record), $where),
                    $parameters,
                    $types,
                )->fetchOne();
            }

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
                foreach ($graph->deferredUpdates() as $update) {
                    $record = $update->record;
                    if ($record->identifierColumns === []) {
                        throw new \LogicException(sprintf('Cannot null deferred columns for record "%s" without identifier columns.', $record->key));
                    }
                    $set = [];
                    foreach ($update->columns as $column => $_value) {
                        $set[] = $this->quoteColumn($record, (string) $column, $platform).' = NULL';
                    }
                    [$where, $parameters, $types] = $this->predicate($record, $platform);
                    $connection->executeStatement(
                        sprintf('UPDATE %s SET %s WHERE %s', $this->sqlWriter->quoteTableName($platform, $record), implode(', ', $set), $where),
                        $parameters,
                        $types,
                    );
                }

                foreach ($deleteRecords as $record) {
                    [$where, $parameters, $types] = $this->predicate($record, $platform, str_starts_with($record->key, 'join:'));
                    $deletedRows += $connection->executeStatement(
                        sprintf('DELETE FROM %s WHERE %s', $this->sqlWriter->quoteTableName($platform, $record), $where),
                        $parameters,
                        $types,
                    );
                }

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

        return new DeleteResult($dump->name, $graph->count(), $this->subsetDumper->countEntities($graph), $graph->warnings(), false, $deletedRows);
    }

    /** @return array{string, list<mixed>, list<int>} */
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
            $types[] = isset($binaryColumns[$column])
                ? ParameterType::BINARY
                : (is_int($value) ? ParameterType::INTEGER : (is_bool($value) ? ParameterType::BOOLEAN : ParameterType::STRING));
        }

        return [implode(' AND ', $conditions), $parameters, $types];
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