<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\TableSelection;
use Vagabit\SubsetBundle\Incremental\RecordFingerprinter;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;
use Vagabit\SubsetBundle\Selection\IdFileReader;

final class UnmappedTableCollector
{
    private readonly IdFileReader $idFileReader;
    private readonly BatchedRowFetcher $rowFetcher;
    private readonly RecordFingerprinter $recordFingerprinter;

    public function __construct(
        ?IdFileReader $idFileReader = null,
        ?BatchedRowFetcher $rowFetcher = null,
        private readonly ?SubsetProfiler $profiler = null,
    ) {
        $this->idFileReader = $idFileReader ?? new IdFileReader();
        $this->rowFetcher = $rowFetcher ?? new BatchedRowFetcher();
        $this->recordFingerprinter = new RecordFingerprinter();
    }

    public function collect(EntityManagerInterface $em, DumpConfig $dump, DumpGraph $graph): void
    {
        if ($dump->tables === [] && !$dump->options->includeUnmappedTables) {
            return;
        }

        $this->profiled('collect.tables', function () use ($em, $dump, $graph): void {
            $recordCount = $graph->count();
            $this->collectConfiguredTables($em, $dump, $graph);
            $this->profiler?->addRows('collect.tables', $graph->count() - $recordCount);
        });
    }

    private function collectConfiguredTables(EntityManagerInterface $em, DumpConfig $dump, DumpGraph $graph): void
    {
        if ($dump->tables === [] && !$dump->options->includeUnmappedTables) {
            return;
        }

        $connection = $em->getConnection();
        $platform = $connection->getDatabasePlatform();
        $schemaManager = $connection->createSchemaManager();
        $availableTables = [];
        foreach ($schemaManager->listTableNames() as $tableName) {
            $availableTables[$this->normalizeName((string) $tableName)] = (string) $tableName;
        }

        $mappedTables = [];
        $mappedSchema = (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
        foreach ($mappedSchema->getTables() as $table) {
            $mappedTables[] = $table->getName();
        }

        $selections = $this->resolveSelections($dump, $availableTables, $mappedTables);
        $entries = $this->validateSelections($selections, $availableTables, $mappedTables, $schemaManager, $platform);
        $collectedRecords = [];

        foreach ([false, true] as $linked) {
            foreach ($entries as $entry) {
                if (($entry['selection']->linked !== false) !== $linked) {
                    continue;
                }

                $rows = $this->fetchRows($connection, $platform, $entry, $graph);
                foreach ($rows as $row) {
                    $record = $this->createRecord($entry, $row);
                    $graph->add($record);
                    MaxRecordsGuard::assertWithinLimit($graph, $dump->options->maxRecords);
                    $collectedRecords[] = [$record, $entry['foreignKeys']];
                }
            }
        }

        $this->addDependencies($graph, $collectedRecords);
    }

    /** @param array<string, string> $availableTables @param list<string> $mappedTables @return list<TableSelection> */
    private function resolveSelections(DumpConfig $dump, array $availableTables, array $mappedTables): array
    {
        $selections = $dump->tables;
        if (!$dump->options->includeUnmappedTables) {
            return $selections;
        }

        $explicitTables = array_map(static fn (TableSelection $selection): string => $selection->table, $selections);
        foreach ($availableTables as $tableName) {
            if ($this->matchesAnyTable($tableName, $mappedTables)
                || $this->matchesAnyTable($tableName, $explicitTables)
                || $this->matchesAnyTable($tableName, $dump->options->unmappedTablesExclude)
            ) {
                continue;
            }

            $selections[] = new TableSelection($tableName);
        }

        return $selections;
    }

    /** @param list<TableSelection> $selections @param array<string, string> $availableTables @param list<string> $mappedTables @return list<array<string, mixed>> */
    private function validateSelections(
        array $selections,
        array $availableTables,
        array $mappedTables,
        AbstractSchemaManager $schemaManager,
        AbstractPlatform $platform,
    ): array {
        $entries = [];
        $seenTables = [];
        foreach ($selections as $selection) {
            $tableName = $this->resolveTableName($selection->table, $availableTables);
            $tableKey = $this->normalizeName($tableName);
            if (isset($seenTables[$tableKey])) {
                throw new \InvalidArgumentException(sprintf('Unmapped table "%s" is configured more than once.', $selection->table));
            }
            $seenTables[$tableKey] = true;

            if ($this->matchesAnyTable($tableName, $mappedTables)) {
                throw new \InvalidArgumentException(sprintf('Table "%s" is mapped by Doctrine; configure an entity selection instead.', $selection->table));
            }

            $table = $schemaManager->introspectTable($tableName);
            $primaryKey = $table->getPrimaryKey()?->getColumns() ?? [];
            if (($selection->ids !== [] || $selection->idsFile !== null) && $primaryKey === []) {
                throw new \InvalidArgumentException(sprintf('Table "%s" has no primary key and cannot be selected by IDs.', $selection->table));
            }

            $columnNames = [];
            $columnTypes = [];
            foreach ($table->getColumns() as $column) {
                $normalizedColumn = $this->normalizeName($column->getName());
                $columnNames[$normalizedColumn] = $column->getName();
                $columnTypes[$normalizedColumn] = $column->getType();
            }
            $foreignKeys = $this->foreignKeys($table, $columnNames, $columnTypes);
            $linkedForeignKeys = $this->linkedForeignKeys($selection, $foreignKeys);
            if ($selection->linked !== false && $linkedForeignKeys === []) {
                $targetTables = $selection->linked === true ? 'any referenced table' : implode(', ', $selection->linked);
                throw new \InvalidArgumentException(sprintf('Table "%s" has no foreign key to %s for its linked selection.', $selection->table, $targetTables));
            }

            $entries[] = [
                'selection' => $selection,
                'tableName' => $tableName,
                'normalizedTable' => $tableKey,
                'sqlTableName' => $this->quoteTable($tableName, $platform),
                'table' => $table,
                'primaryKey' => array_map(fn (string $column): string => $columnNames[$this->normalizeName($column)] ?? $column, $primaryKey),
                'primaryKeyTypes' => array_map(fn (string $column): Type => $columnTypes[$this->normalizeName($column)], $primaryKey),
                'foreignKeys' => $foreignKeys,
                'linkedForeignKeys' => $linkedForeignKeys,
            ];
        }

        return $entries;
    }

    /** @param array<string, string> $availableTables */
    private function resolveTableName(string $requestedName, array $availableTables): string
    {
        $normalized = $this->normalizeName($requestedName);
        if (isset($availableTables[$normalized])) {
            return $availableTables[$normalized];
        }

        $matches = [];
        if (!str_contains($normalized, '.')) {
            foreach ($availableTables as $name => $actualName) {
                if ($this->tableBasename($name) === $normalized) {
                    $matches[] = $actualName;
                }
            }
        }
        if (count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) > 1) {
            throw new \InvalidArgumentException(sprintf('Unmapped table name "%s" is ambiguous; use a schema-qualified name.', $requestedName));
        }

        throw new \InvalidArgumentException(sprintf('Unknown database table "%s".', $requestedName));
    }

    /** @param list<string> $tableNames */
    private function matchesAnyTable(string $tableName, array $tableNames): bool
    {
        foreach ($tableNames as $candidate) {
            if ($this->tableNamesMatch($tableName, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private function tableNamesMatch(string $left, string $right): bool
    {
        $left = $this->normalizeName($left);
        $right = $this->normalizeName($right);
        if ($left === $right) {
            return true;
        }
        if (str_contains($left, '.') && !str_contains($right, '.')) {
            return $this->tableBasename($left) === $right;
        }
        if (str_contains($right, '.') && !str_contains($left, '.')) {
            return $this->tableBasename($right) === $left;
        }

        return false;
    }

    /** @param array<string, string> $columnNames @param array<string, Type> $columnTypes @return list<array<string, mixed>> */
    private function foreignKeys(Table $table, array $columnNames, array $columnTypes): array
    {
        $foreignKeys = [];
        foreach ($table->getForeignKeys() as $foreignKey) {
            $localColumns = array_map(
                fn (string $column): string => $columnNames[$this->normalizeName($column)] ?? $column,
                $foreignKey->getLocalColumns(),
            );
            $localTypes = array_map(
                fn (string $column): Type => $columnTypes[$this->normalizeName($column)],
                $localColumns,
            );
            $foreignColumns = $foreignKey->getForeignColumns();
            $nullableColumns = [];
            foreach ($localColumns as $column) {
                if (!$table->getColumn($column)->getNotnull()) {
                    $nullableColumns[] = $column;
                }
            }
            $name = $foreignKey->getName();
            $foreignKeys[] = [
                'name' => $name === null || $name === '' ? implode('_', $localColumns) : $name,
                'foreignTable' => $foreignKey->getForeignTableName(),
                'foreignColumns' => $foreignColumns,
                'localColumns' => $localColumns,
                'localTypes' => $localTypes,
                'relationKey' => $this->relationKey($foreignKey->getForeignTableName(), $foreignColumns),
                'nullable' => $nullableColumns !== [],
                'nullableColumns' => $nullableColumns,
            ];
        }

        return $foreignKeys;
    }

    /** @param list<array<string, mixed>> $foreignKeys @return list<array<string, mixed>> */
    private function linkedForeignKeys(TableSelection $selection, array $foreignKeys): array
    {
        if ($selection->linked === false) {
            return [];
        }
        if ($selection->linked === true) {
            return $foreignKeys;
        }

        return array_values(array_filter(
            $foreignKeys,
            fn (array $foreignKey): bool => $this->matchesAnyTable($foreignKey['foreignTable'], $selection->linked),
        ));
    }

    /** @param array<string, mixed> $entry @return list<array<string, mixed>> */
    private function fetchRows(Connection $connection, AbstractPlatform $platform, array $entry, DumpGraph $graph): array
    {
        /** @var TableSelection $selection */
        $selection = $entry['selection'];
        $idsConfigured = $selection->ids !== [] || $selection->idsFile !== null;

        if ($idsConfigured) {
            $ids = $selection->ids;
            if ($selection->idsFile !== null) {
                array_push($ids, ...$this->idFileReader->read($selection->idsFile));
            }
            $valueSets = $this->normalizeIds($ids, $entry['primaryKey'], $selection->table);
            $rowsByRequest = $this->rowFetcher->fetchMatchingRows(
                $connection,
                $platform,
                $entry['sqlTableName'],
                $entry['primaryKey'],
                $valueSets,
                $selection->where,
                $entry['primaryKeyTypes'],
            );
            $rows = $this->flattenRows($rowsByRequest, $entry);
            if ($selection->linked !== false) {
                $references = $this->buildReferenceIndex($graph->records(), $entry['linkedForeignKeys']);
                $rows = array_values(array_filter(
                    $rows,
                    fn (array $row): bool => $this->rowMatchesLinkedForeignKeys($row, $entry['linkedForeignKeys'], $references),
                ));
            }

            return $this->applyLimit($rows, $selection->limit);
        }

        if ($selection->linked !== false) {
            $references = $this->buildReferenceIndex($graph->records(), $entry['linkedForeignKeys']);
            $rowsByRequest = [];
            $requestIndex = 0;
            foreach ($entry['linkedForeignKeys'] as $foreignKey) {
                $referenceValues = $references[$foreignKey['relationKey']] ?? [];
                if ($referenceValues === []) {
                    continue;
                }
                $valueSets = [];
                foreach ($referenceValues as $reference) {
                    $valueSets[$requestIndex++] = $reference['values'];
                }
                $rowsByRequest += $this->rowFetcher->fetchMatchingRows(
                    $connection,
                    $platform,
                    $entry['sqlTableName'],
                    $foreignKey['localColumns'],
                    $valueSets,
                    $selection->where,
                    $foreignKey['localTypes'],
                );
            }

            return $this->applyLimit($this->flattenRows($rowsByRequest, $entry), $selection->limit);
        }

        $sql = 'SELECT * FROM '.$entry['sqlTableName'];
        if ($selection->where !== null) {
            $sql .= ' WHERE '.$selection->where;
        }
        if ($selection->limit !== null) {
            $sql = $platform->modifyLimitQuery($sql, $selection->limit);
        }

        return $connection->fetchAllAssociative($sql);
    }

    /** @param list<mixed> $ids @param list<string> $primaryKey @return array<int, list<mixed>> */
    private function normalizeIds(array $ids, array $primaryKey, string $tableName): array
    {
        $valueSets = [];
        $seen = [];
        foreach ($ids as $id) {
            if (is_scalar($id)) {
                if (count($primaryKey) !== 1) {
                    throw new \InvalidArgumentException(sprintf('IDs for composite-primary-key table "%s" must be maps of primary-key column names to values.', $tableName));
                }
                $values = [$id];
            } elseif (is_array($id) && !array_is_list($id) && $id !== []) {
                $valuesByColumn = [];
                foreach ($id as $column => $value) {
                    if (!is_string($column) || !is_scalar($value)) {
                        throw new \InvalidArgumentException(sprintf('IDs for table "%s" must contain scalar values keyed by primary-key columns.', $tableName));
                    }
                    $valuesByColumn[$this->normalizeName($column)] = $value;
                }
                if (count($valuesByColumn) !== count($primaryKey)) {
                    throw new \InvalidArgumentException(sprintf('Each ID for table "%s" must specify every primary-key column and no others.', $tableName));
                }
                $values = [];
                foreach ($primaryKey as $column) {
                    if (!array_key_exists($this->normalizeName($column), $valuesByColumn)) {
                        throw new \InvalidArgumentException(sprintf('Each ID for table "%s" must specify primary-key column "%s".', $tableName, $column));
                    }
                    $values[] = $valuesByColumn[$this->normalizeName($column)];
                }
            } else {
                throw new \InvalidArgumentException(sprintf('IDs for table "%s" must be scalars for a single-column primary key or maps for a composite primary key.', $tableName));
            }

            $deduplicationKey = serialize($values);
            if (!isset($seen[$deduplicationKey])) {
                $seen[$deduplicationKey] = true;
                $valueSets[] = $values;
            }
        }

        return $valueSets;
    }

    /** @param array<int|string, non-empty-list<array<string, mixed>>> $rowsByRequest @param array<string, mixed> $entry @return list<array<string, mixed>> */
    private function flattenRows(array $rowsByRequest, array $entry): array
    {
        $rows = [];
        $seen = [];
        foreach ($rowsByRequest as $matchedRows) {
            foreach ($matchedRows as $row) {
                $key = $this->rowIdentity($row, $entry);
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private function applyLimit(array $rows, ?int $limit): array
    {
        return $limit === null ? $rows : array_slice($rows, 0, $limit);
    }

    /** @param array<string, mixed> $entry @param array<string, mixed> $row */
    private function createRecord(array $entry, array $row): Record
    {
        $rowColumns = $this->columnNameMap(array_keys($row));
        $primaryKey = $entry['primaryKey'];
        $identity = $this->rowValues($row, $primaryKey);
        if ($primaryKey !== [] && $identity === null) {
            throw new \RuntimeException(sprintf('A row from table "%s" is missing one or more primary-key columns.', $entry['tableName']));
        }
        $suffix = $primaryKey === []
            ? hash('xxh128', serialize($row))
            : base64_encode(serialize($identity));
        $key = 'table:'.$entry['normalizedTable'].':'.$suffix;
        $binaryColumns = [];
        foreach ($entry['table']->getColumns() as $column) {
            $type = strtolower(Type::getTypeRegistry()->lookupName($column->getType()));
            if (!in_array($type, ['binary', 'blob', 'varbinary', 'longblob', 'bytea'], true)) {
                continue;
            }
            $actualName = $rowColumns[$this->normalizeName($column->getName())] ?? null;
            if ($actualName !== null) {
                $binaryColumns[] = $actualName;
            }
        }
        $autoIncrement = count($primaryKey) === 1
            && $entry['table']->getColumn($primaryKey[0])->getAutoincrement();

        return new Record(
            $key,
            $entry['tableName'],
            $row,
            [],
            $primaryKey,
            $autoIncrement,
            $binaryColumns,
            $entry['sqlTableName'],
            [],
            $this->recordFingerprinter->fingerprint($row),
        );
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $entry */
    private function rowIdentity(array $row, array $entry): string
    {
        $primaryKey = $entry['primaryKey'];
        $values = $primaryKey === [] ? null : $this->rowValues($row, $primaryKey);
        if ($primaryKey !== [] && $values === null) {
            throw new \RuntimeException(sprintf('A row from table "%s" is missing one or more primary-key columns.', $entry['tableName']));
        }

        return $primaryKey === []
            ? hash('xxh128', serialize($row))
            : serialize($values);
    }

    /** @param list<array{0: Record, 1: list<array<string, mixed>>}> $collectedRecords */
    private function addDependencies(DumpGraph $graph, array $collectedRecords): void
    {
        if ($collectedRecords === []) {
            return;
        }

        $foreignKeys = [];
        foreach ($collectedRecords as [, $recordForeignKeys]) {
            foreach ($recordForeignKeys as $foreignKey) {
                $foreignKeys[$foreignKey['relationKey']] = $foreignKey;
            }
        }
        $references = $this->buildReferenceIndex($graph->records(), array_values($foreignKeys));

        foreach ($collectedRecords as [$record, $recordForeignKeys]) {
            foreach ($recordForeignKeys as $foreignKey) {
                $values = $this->rowValues($record->columns, $foreignKey['localColumns']);
                if ($values === null) {
                    continue;
                }
                $lookupKey = $this->rowFetcher->lookupKey($values);
                $matches = $lookupKey === null ? [] : ($references[$foreignKey['relationKey']][$lookupKey]['records'] ?? []);
                if ($matches === []) {
                    $graph->addWarning(sprintf(
                        'Foreign key "%s" on unmapped table "%s" record "%s" references a row outside the subset in table "%s".',
                        $foreignKey['name'],
                        $record->table,
                        $record->key,
                        $foreignKey['foreignTable'],
                    ));

                    continue;
                }
                foreach ($matches as $dependencyKey) {
                    $graph->addDependency($record->key, $dependencyKey, $foreignKey['nullableColumns'], $foreignKey['nullable']);
                }
            }
        }
    }

    /** @param array<string, Record> $records @param list<array<string, mixed>> $foreignKeys @return array<string, array<string, array{values: list<mixed>, records: list<string>}>> */
    private function buildReferenceIndex(array $records, array $foreignKeys): array
    {
        $references = [];
        foreach ($foreignKeys as $foreignKey) {
            $relationKey = $foreignKey['relationKey'];
            if (isset($references[$relationKey])) {
                continue;
            }
            foreach ($records as $record) {
                if (!$this->tableNamesMatch($record->table, $foreignKey['foreignTable'])) {
                    continue;
                }
                $values = $this->rowValues($record->columns, $foreignKey['foreignColumns']);
                if ($values === null) {
                    continue;
                }
                $lookupKey = $this->rowFetcher->lookupKey($values);
                if ($lookupKey === null) {
                    continue;
                }
                $references[$relationKey][$lookupKey]['values'] = $values;
                $references[$relationKey][$lookupKey]['records'][] = $record->key;
            }
        }

        return $references;
    }

    /** @param array<string, array{values: list<mixed>, records: list<string>}> $references @param list<array<string, mixed>> $foreignKeys @param array<string, mixed> $row */
    private function rowMatchesLinkedForeignKeys(array $row, array $foreignKeys, array $references): bool
    {
        foreach ($foreignKeys as $foreignKey) {
            $values = $this->rowValues($row, $foreignKey['localColumns']);
            if ($values === null) {
                continue;
            }
            $lookupKey = $this->rowFetcher->lookupKey($values);
            if ($lookupKey !== null && isset($references[$foreignKey['relationKey']][$lookupKey])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $row @param list<string> $columns @return list<mixed>|null */
    private function rowValues(array $row, array $columns, bool $rejectNull = true): ?array
    {
        $columnNames = $this->columnNameMap(array_keys($row));
        $values = [];
        foreach ($columns as $column) {
            $actualName = $columnNames[strtolower($column)] ?? null;
            if ($actualName === null) {
                return null;
            }
            $value = $row[$actualName];
            if ($rejectNull && $value === null) {
                return null;
            }
            $values[] = $value;
        }

        return $values;
    }


    /** @param list<int|string> $columns @return array<string, string> */
    private function columnNameMap(array $columns): array
    {
        $names = [];
        foreach ($columns as $column) {
            $names[$this->normalizeName((string) $column)] ??= (string) $column;
        }

        return $names;
    }

    private function relationKey(string $tableName, array $columns): string
    {
        return $this->normalizeName($tableName)."\0".implode("\0", array_map(fn (string $column): string => $this->normalizeName($column), $columns));
    }

    private function normalizeName(string $name): string
    {
        return strtolower(str_replace(['`', '"', '[', ']'], '', trim($name)));
    }

    private function tableBasename(string $name): string
    {
        $parts = explode('.', $name);

        return (string) end($parts);
    }

    private function quoteTable(string $tableName, AbstractPlatform $platform): string
    {
        return implode('.', array_map($platform->quoteIdentifier(...), explode('.', $tableName)));
    }

    private function profiled(string $phase, callable $operation): mixed
    {
        return $this->profiler === null ? $operation() : $this->profiler->measure($phase, $operation);
    }
}