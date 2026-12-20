<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\Anonymizer;
use Vagabit\SubsetBundle\Command\ConsoleProgressListener;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;

final class PhpBatchAnonymizer
{
    /** @var \WeakMap<AnonymizationConfig, array<string, AnonymizationConfig>> */
    private \WeakMap $entityConfigs;

    public function __construct(
        private readonly MappingAccessor $mappingAccessor,
        private readonly Anonymizer $anonymizer,
    ) {
        $this->entityConfigs = new \WeakMap();
    }

    public function countRows(Connection $connection, TablePlan $table): int
    {
        return (int) $connection->fetchOne('SELECT COUNT(*) FROM '.$this->quoteTable($table->table, $connection));
    }

    /** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    public function anonymizeRows(
        EntityManagerInterface $entityManager,
        TablePlan $table,
        array $rows,
        AnonymizationConfig $config,
    ): array {
        if ($rows === []) {
            return [];
        }

        $needsEntity = $table->entityClass !== null && $table->entityRules !== [];
        $entities = $needsEntity
            ? $this->hydrateEntities($entityManager, $table, $rows)
            : [];
        $tableRules = $this->allTableRules($table);
        $result = [];
        foreach ($rows as $row) {
            $columns = $row;
            if ($needsEntity) {
                $key = $this->idKey($this->rowPrimaryKey($row, $table));
                $entity = $entities[$key] ?? null;
                if ($entity === null) {
                    throw new \RuntimeException(sprintf('Unable to hydrate row from "%s" for full export anonymization.', $table->table));
                }
                $metadata = $this->metadataForEntity($entityManager, $entity);
                $identifier = [];
                foreach ($this->mappingAccessor->identifiers($metadata) as $field) {
                    $identifier[$field] = $this->mappingAccessor->fieldValue($metadata, $entity, $field);
                }
                $columns = $this->anonymizer->anonymize($entityManager, $metadata, $entity, $identifier, $metadata, $columns, $config);
            }
            if ($tableRules !== []) {
                $columns = $this->anonymizer->anonymizeColumns($table->table, $columns, $tableRules, $config);
            }
            $result[] = $columns;
        }

        return $result;
    }

    public function anonymize(
        EntityManagerInterface $entityManager,
        EntityManagerInterface $originalEntityManager,
        TablePlan $table,
        AnonymizationConfig $config,
        int $batchSize,
        ?ConsoleProgressListener $progress = null,
    ): void {
        if ($table->phpRules === []) {
            return;
        }
        if ($table->primaryKey === []) {
            throw new \RuntimeException(sprintf('Table "%s" has PHP anonymization rules but no primary key.', $table->table));
        }

        $connection = $entityManager->getConnection();
        $progress?->start($this->countRows($connection, $table));
        $tableRules = $this->tablePhpRules($table);
        try {
            $lastKey = null;
            do {
                $rows = $this->fetchBatch($connection, $table, $batchSize, $lastKey);
                if ($rows === []) {
                    break;
                }

                $entityRows = $table->entityClass !== null && $table->entityRules !== []
                    ? $this->hydrateEntities($originalEntityManager, $table, $rows)
                    : [];
                $updates = [];
                foreach ($rows as $row) {
                    $identifierValues = $this->rowPrimaryKey($row, $table);
                    $key = $this->idKey($identifierValues);
                    $columns = $row;

                    if (isset($entityRows[$key])) {
                        $columns = $this->anonymizeEntityRow($originalEntityManager, $table, $entityRows[$key], $columns, $config);
                    } elseif ($table->entityClass !== null && $table->entityRules !== []) {
                        throw new \RuntimeException(sprintf('Unable to hydrate row from "%s" for PHP anonymization.', $table->table));
                    }
                    if ($tableRules !== []) {
                        $columns = $this->anonymizer->anonymizeColumns($table->table, $columns, $tableRules, $config);
                    }

                    $changed = $this->changedPhpColumns($table, $row, $columns);
                    if ($changed !== []) {
                        $updates[] = [$identifierValues, $changed];
                    }
                }

                $connection->beginTransaction();
                try {
                    foreach ($updates as [$identifierValues, $columns]) {
                        $this->updateRow($connection, $table, $identifierValues, $columns);
                    }
                    $connection->commit();
                } catch (\Throwable $exception) {
                    if ($connection->isTransactionActive()) {
                        $connection->rollBack();
                    }
                    throw $exception;
                }

                $lastKey = $this->rowPrimaryKey($rows[array_key_last($rows)], $table);
                $entityManager->clear();
                if ($originalEntityManager !== $entityManager) {
                    $originalEntityManager->clear();
                }
                foreach ($rows as $_row) {
                    $progress?->advance();
                }
            } while (count($rows) === $batchSize);
        } finally {
            $progress?->finish();
        }
    }

    /** @param list<mixed>|null $lastKey @return list<array<string, mixed>> */
    private function fetchBatch(Connection $connection, TablePlan $table, int $batchSize, ?array $lastKey): array
    {
        $platform = $connection->getDatabasePlatform();
        $quotedKeys = array_map($platform->quoteIdentifier(...), $table->primaryKey);
        $sql = 'SELECT * FROM '.$this->quoteTable($table->table, $connection);
        $parameters = [];
        if ($lastKey !== null) {
            $alternatives = [];
            foreach ($quotedKeys as $index => $column) {
                $parts = [];
                for ($equalIndex = 0; $equalIndex < $index; ++$equalIndex) {
                    $parts[] = $quotedKeys[$equalIndex].' = ?';
                    $parameters[] = $lastKey[$equalIndex];
                }
                $parts[] = $column.' > ?';
                $parameters[] = $lastKey[$index];
                $alternatives[] = '('.implode(' AND ', $parts).')';
            }
            $sql .= ' WHERE '.implode(' OR ', $alternatives);
        }
        $sql .= ' ORDER BY '.implode(', ', $quotedKeys).' LIMIT '.max(1, $batchSize);

        return $connection->fetchAllAssociative($sql, $parameters);
    }

    /** @param list<array<string, mixed>> $rows @return array<string, object> */
    private function hydrateEntities(EntityManagerInterface $entityManager, TablePlan $table, array $rows): array
    {
        $class = $table->entityClass;
        $metadata = $entityManager->getClassMetadata($class);
        $identifierFields = $this->mappingAccessor->identifiers($metadata);
        $fields = $this->mappingAccessor->fields($metadata);
        $idRows = [];
        foreach ($rows as $row) {
            $values = [];
            $rawValues = [];
            foreach ($identifierFields as $field) {
                $mapping = $fields[$field] ?? null;
                if ($mapping === null) {
                    throw new \RuntimeException(sprintf('PHP anonymization of "%s" cannot hydrate association identifier "%s".', $class, $field));
                }
                $column = $this->mappingAccessor->columnName($mapping, $field);
                $value = $this->rowValue($row, $column);
                if ($value === null) {
                    throw new \RuntimeException(sprintf('Primary key "%s.%s" unexpectedly contains NULL.', $table->table, $column));
                }
                $values[$field] = $this->toPhpValue($value, $mapping, $entityManager);
                $rawValues[] = $value;
            }
            $idRows[$this->idKey($rawValues)] = $values;
        }

        if ($idRows === []) {
            return [];
        }

        $result = [];
        $parameterLimit = method_exists($entityManager->getConnection()->getDatabasePlatform(), 'getMaxParameters')
            ? $entityManager->getConnection()->getDatabasePlatform()->getMaxParameters()
            : 900;
        $chunkSize = max(1, intdiv($parameterLimit, max(1, count($identifierFields))));
        foreach (array_chunk($idRows, $chunkSize, true) as $idChunk) {
            $queryBuilder = $entityManager->createQueryBuilder()->select('entity')->from($class, 'entity');
            $orConditions = [];
            $parameters = [];
            $counter = 0;
            foreach ($idChunk as $values) {
                $andConditions = [];
                foreach ($values as $field => $value) {
                    $parameter = 'batch_id_'.$counter++;
                    $andConditions[] = 'entity.'.$field.' = :'.$parameter;
                    $parameters[$parameter] = $value;
                }
                $orConditions[] = '('.implode(' AND ', $andConditions).')';
            }
            $queryBuilder->where(implode(' OR ', $orConditions));
            foreach ($parameters as $name => $value) {
                $queryBuilder->setParameter($name, $value);
            }

            foreach ($queryBuilder->getQuery()->getResult() as $entity) {
                $entityMetadata = $this->metadataForEntity($entityManager, $entity);
                $entityIds = [];
                foreach ($this->mappingAccessor->identifiers($entityMetadata) as $field) {
                    $entityIds[] = $this->mappingAccessor->fieldValue($entityMetadata, $entity, $field);
                }
                $result[$this->idKey($this->toDatabaseIdentifier($entityMetadata, $entityIds, $entityManager))] = $entity;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function anonymizeEntityRow(
        EntityManagerInterface $entityManager,
        TablePlan $table,
        object $entity,
        array $row,
        AnonymizationConfig $config,
    ): array {
        $metadata = $this->metadataForEntity($entityManager, $entity);
        $class = $this->mappingAccessor->className($metadata);
        $cacheKey = strtolower($table->table).'|'.$class;
        $resolvedConfigs = $this->entityConfigs[$config] ?? [];
        if (isset($resolvedConfigs[$cacheKey])) {
            $phpConfig = $resolvedConfigs[$cacheKey];
        } else {
            $classes = array_reverse($this->mappingAccessor->parents($metadata));
            $classes[] = $class;
            $effectiveRules = $config->rulesFor($classes);
            $suppressed = $config->suppressedFieldsFor($classes);
            $phpColumns = array_fill_keys(array_map('strtolower', array_keys($table->phpRules)), true);
            $phpRules = [];
            foreach ($table->fieldMappings as $column => $field) {
                if (!isset($phpColumns[strtolower($column)]) || !isset($table->entityRules[$field]) || ($suppressed[$field] ?? false)) {
                    continue;
                }
                if (array_key_exists($field, $effectiveRules)) {
                    $phpRules[$field] = $effectiveRules[$field];
                }
            }
            if ($phpRules === []) {
                return $row;
            }

            $phpConfig = new AnonymizationConfig(
                $config->secret,
                $config->defaultRule,
                [$class => $phpRules],
                $config->suppressedFields,
            );
            $resolvedConfigs[$cacheKey] = $phpConfig;
            $this->entityConfigs[$config] = $resolvedConfigs;
        }
        if ($phpConfig->entities === []) {
            return $row;
        }
        $identifiers = [];
        foreach ($this->mappingAccessor->identifiers($metadata) as $field) {
            $identifiers[$field] = $this->mappingAccessor->fieldValue($metadata, $entity, $field);
        }

        return $this->anonymizer->anonymize($entityManager, $metadata, $entity, $identifiers, $metadata, $row, $phpConfig);
    }

    /** @param array<string, mixed> $row @return list<mixed> */
    private function rowPrimaryKey(array $row, TablePlan $table): array
    {
        $values = [];
        foreach ($table->primaryKey as $column) {
            $value = $this->rowValue($row, $column);
            if ($value === null) {
                throw new \RuntimeException(sprintf('Primary key "%s.%s" unexpectedly contains NULL.', $table->table, $column));
            }
            $values[] = $value;
        }

        return $values;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function changedPhpColumns(TablePlan $table, array $original, array $anonymized): array
    {
        $rules = array_fill_keys(array_map('strtolower', array_keys($table->phpRules)), true);
        $changed = [];
        foreach ($anonymized as $column => $value) {
            if (!isset($rules[strtolower((string) $column)])) {
                continue;
            }
            $originalColumn = $this->columnKey($original, (string) $column);
            if ($originalColumn !== null && $original[$originalColumn] !== $value) {
                $changed[$originalColumn] = $value;
            }
        }

        return $changed;
    }

    /** @return array<string, FieldRule> */
    private function tablePhpRules(TablePlan $table): array
    {
        $entityColumns = [];
        foreach ($table->fieldMappings as $column => $field) {
            if (isset($table->entityRules[$field])) {
                $entityColumns[strtolower($column)] = true;
            }
        }
        $rules = [];
        foreach ($table->phpRules as $column => $rule) {
            if (!isset($entityColumns[strtolower($column)])) {
                $rules[$column] = $rule;
            }
        }

        return $rules;
    }

    /** @return array<string, FieldRule> */
    private function allTableRules(TablePlan $table): array
    {
        $entityColumns = [];
        foreach ($table->fieldMappings as $column => $field) {
            if (isset($table->entityRules[$field])) {
                $entityColumns[strtolower($column)] = true;
            }
        }
        $rules = [];
        foreach (array_merge($table->sqlRules, $table->phpRules) as $column => $rule) {
            if (!isset($entityColumns[strtolower((string) $column)])) {
                $rules[$column] = $rule;
            }
        }

        return $rules;
    }

    /** @param list<mixed> $values */
    private function idKey(array $values): string
    {
        $key = '';
        foreach ($values as $value) {
            if (is_resource($value)) {
                $value = stream_get_contents($value);
            }
            if (!is_scalar($value) && !$value instanceof \Stringable) {
                throw new \RuntimeException('Composite primary key values must be scalar or stringable.');
            }
            $value = (string) $value;
            $key .= strlen($value).':'.$value;
        }

        return $key;
    }

    /** @param array<string, mixed> $row */
    private function rowValue(array $row, string $column): mixed
    {
        $actualColumn = $this->columnKey($row, $column);

        return $actualColumn === null ? null : $row[$actualColumn];
    }

    /** @param array<string, mixed> $row */
    private function columnKey(array $row, string $column): ?string
    {
        foreach (array_keys($row) as $rowColumn) {
            if (strcasecmp((string) $rowColumn, $column) === 0) {
                return (string) $rowColumn;
            }
        }

        return null;
    }

    private function toPhpValue(mixed $value, mixed $mapping, EntityManagerInterface $entityManager): mixed
    {
        $type = $this->mappingAccessor->value($mapping, 'type');
        if (!is_string($type) || $type === '') {
            return $value;
        }

        return Type::getType($type)->convertToPHPValue($value, $entityManager->getConnection()->getDatabasePlatform());
    }

    private function metadataForEntity(EntityManagerInterface $entityManager, object $entity): object
    {
        $class = $entity::class;
        $metadataFactory = $entityManager->getMetadataFactory();
        while ($metadataFactory->isTransient($class)) {
            $parent = get_parent_class($class);
            if ($parent === false) {
                throw new \RuntimeException(sprintf('No Doctrine metadata was found for hydrated entity "%s".', $entity::class));
            }
            $class = $parent;
        }

        return $entityManager->getClassMetadata($class);
    }

    /** @param list<mixed> $values @return list<mixed> */
    private function toDatabaseIdentifier(object $metadata, array $values, EntityManagerInterface $entityManager): array
    {
        $result = [];
        $fields = $this->mappingAccessor->fields($metadata);
        foreach ($this->mappingAccessor->identifiers($metadata) as $index => $field) {
            $mapping = $fields[$field] ?? null;
            $value = $values[$index] ?? null;
            $type = $this->mappingAccessor->value($mapping, 'type');
            $result[] = is_string($type) && $type !== ''
                ? Type::getType($type)->convertToDatabaseValue($value, $entityManager->getConnection()->getDatabasePlatform())
                : $value;
        }

        return $result;
    }

    /** @param array<string, mixed> $identifierValues @param array<string, mixed> $columns */
    private function updateRow(Connection $connection, TablePlan $table, array $identifierValues, array $columns): void
    {
        $platform = $connection->getDatabasePlatform();
        $set = [];
        $parameters = [];
        foreach ($columns as $column => $value) {
            $set[] = $platform->quoteIdentifier((string) $column).' = ?';
            $parameters[] = $value;
        }
        $where = [];
        foreach ($table->primaryKey as $index => $column) {
            $where[] = $platform->quoteIdentifier($column).' = ?';
            $parameters[] = $identifierValues[$index];
        }
        $connection->executeStatement(
            'UPDATE '.$this->quoteTable($table->table, $connection).' SET '.implode(', ', $set).' WHERE '.implode(' AND ', $where),
            $parameters,
        );
    }

    private function quoteTable(string $table, Connection $connection): string
    {
        $platform = $connection->getDatabasePlatform();

        return implode('.', array_map($platform->quoteIdentifier(...), explode('.', $table)));
    }
}