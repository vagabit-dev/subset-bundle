<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\FieldRule;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;

final class RulePlanner
{
    public function __construct(private readonly MappingAccessor $mappingAccessor)
    {
    }

    public function plan(
        EntityManagerInterface $entityManager,
        AnonymizationConfig $config,
        ?AbstractPlatform $platform = null,
    ): FullDumpPlan {
        $platform ??= $entityManager->getConnection()->getDatabasePlatform();
        $metadataFactory = $entityManager->getMetadataFactory();
        $metadataByClass = [];
        $tables = [];

        foreach ($metadataFactory->getAllMetadata() as $metadata) {
            $class = $this->mappingAccessor->className($metadata);
            if ($class === '' || $this->isMappedSuperclass($metadata)) {
                continue;
            }
            $metadataByClass[$class] = $metadata;
        }

        foreach ($this->databaseTableNames($entityManager) as $tableName) {
            $key = $this->tableKey($tableName);
            $tables[$key] = $this->newTableData($tableName, $this->databasePrimaryKey($entityManager, $tableName));
        }

        foreach ($metadataByClass as $class => $metadata) {
            $tableName = $this->mappingAccessor->tableName($metadata);
            if ($tableName === '') {
                continue;
            }
            $key = $this->resolveTableKey($tableName, $tables);
            $tables[$key] ??= $this->newTableData($tableName, []);
            $tables[$key]['mapped'] = true;
            $tables[$key]['entityClass'] ??= $this->mappingAccessor->rootEntityName($metadata);
            $tables[$key]['primaryKey'] = $this->identifierColumns($metadata);

            foreach ($this->mappingAccessor->fields($metadata) as $field => $mapping) {
                $owner = $this->declaringMetadata($mapping, $metadata, $metadataByClass);
                $ownerTable = $this->mappingAccessor->tableName($owner);
                if ($ownerTable === '') {
                    $ownerTable = $tableName;
                }
                $ownerKey = $this->resolveTableKey($ownerTable, $tables);
                $tables[$ownerKey] ??= $this->newTableData($ownerTable, []);
                $tables[$ownerKey]['mapped'] = true;
                $column = $this->mappingAccessor->columnName($mapping, (string) $field);
                $tables[$ownerKey]['mappedColumns'][$this->columnKey($column)] = true;
                $tables[$ownerKey]['fieldMappings'][$column] = (string) $field;
                $tables[$ownerKey]['columnTypes'][$this->columnKey($column)] = (string) $this->mappingAccessor->value($mapping, 'type', '');
            }

            foreach ($this->mappingAccessor->associations($metadata) as $association) {
                if (!$this->mappingAccessor->isOwning($association) || !$this->mappingAccessor->isToOne($association)) {
                    continue;
                }
                foreach ($this->mappingAccessor->associationJoinColumns($association) as $joinColumn) {
                    $column = (string) $this->mappingAccessor->value($joinColumn, 'name', '');
                    if ($column !== '') {
                        $tables[$key]['mappedColumns'][$this->columnKey($column)] = true;
                    }
                }
            }

            $discriminator = $this->mappingAccessor->value($metadata, 'discriminatorColumn');
            $discriminatorColumn = $this->mappingAccessor->value($discriminator, 'name');
            if (is_string($discriminatorColumn) && $discriminatorColumn !== '') {
                $tables[$key]['mappedColumns'][$this->columnKey($discriminatorColumn)] = true;
            }

            foreach ($this->mappingAccessor->identifiers($metadata) as $field) {
                $mapping = $this->mappingAccessor->fields($metadata)[$field] ?? null;
                if ($mapping !== null) {
                    $owner = $this->declaringMetadata($mapping, $metadata, $metadataByClass);
                    $ownerKey = $this->resolveTableKey($this->mappingAccessor->tableName($owner), $tables);
                    $tables[$ownerKey]['primaryKey'] = array_values(array_unique(array_merge(
                        $tables[$ownerKey]['primaryKey'] ?? [],
                        [$this->mappingAccessor->columnName($mapping, $field)],
                    )));
                }
            }

            $classes = array_reverse($this->mappingAccessor->parents($metadata));
            $classes[] = $class;
            $suppressed = $config->suppressedFieldsFor($classes);
            $rules = $config->rulesFor($classes);
            foreach ($suppressed as $field => $isSuppressed) {
                if (!$isSuppressed || !isset($this->mappingAccessor->fields($metadata)[$field])) {
                    continue;
                }
                $mapping = $this->mappingAccessor->fields($metadata)[$field];
                $owner = $this->declaringMetadata($mapping, $metadata, $metadataByClass);
                $ownerTable = $this->mappingAccessor->tableName($owner) ?: $tableName;
                $ownerKey = $this->resolveTableKey($ownerTable, $tables);
                $column = $this->mappingAccessor->columnName($mapping, (string) $field);
                $tables[$ownerKey]['suppressedColumns'][$this->columnKey($column)] = true;
            }
            foreach ($rules as $field => $rule) {
                if ($suppressed[$field] ?? false) {
                    continue;
                }
                if (!array_key_exists($field, $this->mappingAccessor->fields($metadata))) {
                    throw new \InvalidArgumentException(sprintf('Cannot anonymize unknown field "%s::%s".', $class, $field));
                }
                $rule ??= $config->defaultRule;
                if ($rule === null) {
                    continue;
                }
                if (in_array($field, $this->mappingAccessor->identifiers($metadata), true)) {
                    throw new \InvalidArgumentException(sprintf('Identifier field "%s::%s" cannot be anonymized.', $class, $field));
                }

                $mapping = $this->mappingAccessor->fields($metadata)[$field];
                $owner = $this->declaringMetadata($mapping, $metadata, $metadataByClass);
                $ownerTable = $this->mappingAccessor->tableName($owner);
                if ($ownerTable === '') {
                    $ownerTable = $tableName;
                }
                $ownerKey = $this->resolveTableKey($ownerTable, $tables);
                $column = $this->mappingAccessor->columnName($mapping, (string) $field);
                $tables[$ownerKey] ??= $this->newTableData($ownerTable, []);
                $tables[$ownerKey]['entityRules'][(string) $field] = $rule;
                $tables[$ownerKey]['mappedColumns'][$this->columnKey($column)] = true;
                $tables[$ownerKey]['columnTypes'][$this->columnKey($column)] = (string) $this->mappingAccessor->value($mapping, 'type', '');
            }

            $this->addJoinTables($metadata, $tables);
        }

        foreach ($tables as &$table) {
            $entityRuleColumns = [];
            foreach ($table['entityRules'] as $field => $rule) {
                $mapping = $this->fieldMappingFor($table['fieldMappings'], $field);
                $column = $mapping ?? $field;
                $entityRuleColumns[$this->columnKey($column)]['column'] = $column;
                $entityRuleColumns[$this->columnKey($column)]['rules'][] = $rule;
            }
            foreach ($entityRuleColumns as $columnKey => $columnRules) {
                $column = $columnRules['column'];
                $rulesByValue = [];
                foreach ($columnRules['rules'] as $rule) {
                    $rulesByValue[serialize($rule)] = $rule;
                }
                if (isset($table['suppressedColumns'][$columnKey]) || count($rulesByValue) > 1) {
                    $table['phpRules'][$column] = reset($rulesByValue);
                    continue;
                }
                $rule = reset($rulesByValue);
                if (in_array($rule->strategy, ['field', 'template'], true)) {
                    $entityRuleColumns[$columnKey]['deferredRule'] = $rule;
                    continue;
                }
                if ($this->isSqlTranslatable(
                    $rule,
                    $column,
                    $table['columnTypes'][$this->columnKey($column)] ?? '',
                    $table,
                    $platform,
                )) {
                    $table['sqlRules'][$column] = $rule;
                } else {
                    $table['phpRules'][$column] = $rule;
                }
            }
            foreach ($entityRuleColumns as $columnKey => $columnRules) {
                if (!isset($columnRules['deferredRule'])) {
                    continue;
                }
                $column = $columnRules['column'];
                $rule = $columnRules['deferredRule'];
                if ($this->isSqlTranslatable(
                    $rule,
                    $column,
                    $table['columnTypes'][$this->columnKey($column)] ?? '',
                    $table,
                    $platform,
                )) {
                    $table['sqlRules'][$column] = $rule;
                } else {
                    $table['phpRules'][$column] = $rule;
                }
            }

            foreach ($this->tableRulesFor($config, $table['table']) as $column => $rule) {
                if (isset($table['mappedColumns'][$this->columnKey($column)])) {
                    continue;
                }
                if (!in_array($rule->strategy, ['fixed', 'null', 'hmac'], true)) {
                    throw new \InvalidArgumentException(sprintf(
                        'Table column anonymization for "%s.%s" supports only fixed, null, and hmac strategies.',
                        $table['table'],
                        $column,
                    ));
                }
                $type = $table['columnTypes'][$this->columnKey($column)] ?? '';
                if ($type === '') {
                    $type = $this->databaseColumnType($entityManager, $table['table'], $column);
                }
                if ($this->isSqlTranslatable($rule, $column, $type, $table, $platform)) {
                    $table['sqlRules'][$column] = $rule;
                } else {
                    $table['phpRules'][$column] = $rule;
                }
            }
        }
        unset($table);

        $unmappedTables = [];
        $result = [];
        foreach ($tables as $table) {
            if (!$table['mapped'] && $table['sqlRules'] === [] && $table['phpRules'] === []) {
                $unmappedTables[] = $table['table'];
            }
            $result[] = new TablePlan(
                $table['table'],
                $table['entityClass'],
                $table['primaryKey'],
                $table['sqlRules'],
                $table['phpRules'],
                $table['fieldMappings'],
                $table['entityRules'],
                $table['mapped'],
                $table['columnTypes'],
            );
        }
        usort($result, static fn (TablePlan $left, TablePlan $right): int => strcasecmp($left->table, $right->table));
        sort($unmappedTables, SORT_STRING | SORT_FLAG_CASE);

        return new FullDumpPlan($result, $unmappedTables);
    }

    /** @param list<string> $primaryKey @return array<string, mixed> */
    private function newTableData(string $name, array $primaryKey): array
    {
        return [
            'table' => $name,
            'entityClass' => null,
            'primaryKey' => $primaryKey,
            'sqlRules' => [],
            'phpRules' => [],
            'fieldMappings' => [],
            'entityRules' => [],
            'columnTypes' => [],
            'mappedColumns' => [],
            'suppressedColumns' => [],
            'mapped' => false,
        ];
    }

    /** @param array<string, object> $metadataByClass */
    private function declaringMetadata(mixed $mapping, object $metadata, array $metadataByClass): object
    {
        $declared = $this->mappingAccessor->value($mapping, 'declared');
        if (is_string($declared) && isset($metadataByClass[$declared])) {
            return $metadataByClass[$declared];
        }

        return $metadata;
    }

    /** @return list<string> */
    private function identifierColumns(object $metadata): array
    {
        $fields = $this->mappingAccessor->fields($metadata);
        $columns = [];
        foreach ($this->mappingAccessor->identifiers($metadata) as $field) {
            if (isset($fields[$field])) {
                $columns[] = $this->mappingAccessor->columnName($fields[$field], $field);
            }
        }

        return $columns;
    }

    /** @param array<string, array<string, mixed>> $tables */
    private function addJoinTables(object $metadata, array &$tables): void
    {
        foreach ($this->mappingAccessor->associations($metadata) as $association) {
            if (!$this->mappingAccessor->isManyToMany($association) || !$this->mappingAccessor->isOwning($association)) {
                continue;
            }
            $joinTable = $this->mappingAccessor->value($association, 'joinTable');
            $name = $this->mappingAccessor->value($joinTable, 'name');
            if (!is_string($name) || $name === '') {
                continue;
            }
            $schema = $this->mappingAccessor->value($joinTable, 'schema');
            $tableName = is_string($schema) && $schema !== '' ? $schema.'.'.$name : $name;
            $key = $this->resolveTableKey($tableName, $tables);
            $tables[$key] ??= $this->newTableData($tableName, []);
            $tables[$key]['mapped'] = true;
            $columns = [];
            foreach (['joinColumns', 'inverseJoinColumns'] as $joinColumnSet) {
                foreach ((array) $this->mappingAccessor->value($joinTable, $joinColumnSet, []) as $joinColumn) {
                    $column = (string) $this->mappingAccessor->value($joinColumn, 'name', '');
                    if ($column !== '') {
                        $columns[] = $column;
                        $tables[$key]['mappedColumns'][$this->columnKey($column)] = true;
                    }
                }
            }
            if ($tables[$key]['primaryKey'] === []) {
                $tables[$key]['primaryKey'] = $columns;
            }
        }
    }

    private function isSqlTranslatable(
        FieldRule $rule,
        string $targetColumn,
        string $type,
        array $table,
        AbstractPlatform $platform,
    ): bool {
        return match ($rule->strategy) {
            'fixed', 'null' => true,
            'hmac' => str_contains(DbalNames::platform($platform), 'postgres')
                && in_array(strtolower($type), ['string', 'text'], true),
            'field' => $this->isSqlFieldRule($rule, $targetColumn, $table, $platform),
            'template' => $this->isSqlTemplateRule($rule, $targetColumn, $table, $platform),
            default => false,
        };
    }

    /** @param array<string, mixed> $table */
    private function isSqlFieldRule(FieldRule $rule, string $targetColumn, array $table, AbstractPlatform $platform): bool
    {
        $sourceField = $rule->field ?? '';
        if ($sourceField === '' || str_contains($sourceField, '.')) {
            return false;
        }
        $sourceColumn = $this->fieldMappingFor($table['fieldMappings'], $sourceField);
        if ($sourceColumn === null || $this->columnHasPhpRule($table, $sourceColumn, $platform, $targetColumn)) {
            return false;
        }
        $sourceType = strtolower($table['columnTypes'][$this->columnKey($sourceColumn)] ?? '');
        $targetType = strtolower($table['columnTypes'][$this->columnKey($targetColumn)] ?? '');
        if ($sourceType === ''
            || $sourceType !== $targetType
            || !in_array($sourceType, ['string', 'text', 'integer', 'smallint', 'bigint', 'float', 'decimal', 'boolean'], true)) {
            return false;
        }

        return !str_contains(DbalNames::platform($platform), 'mysql')
            || $this->columnHasNoRule($table, $sourceColumn, $targetColumn);
    }

    /** @param array<string, mixed> $table */
    private function isSqlTemplateRule(FieldRule $rule, string $targetColumn, array $table, AbstractPlatform $platform): bool
    {
        $template = $rule->template ?? '';
        if ($template === ''
            || count($table['primaryKey']) !== 1
            || !in_array(strtolower($table['columnTypes'][$this->columnKey($targetColumn)] ?? ''), ['string', 'text'], true)) {
            return false;
        }
        $keyType = strtolower($table['columnTypes'][$this->columnKey($table['primaryKey'][0])] ?? '');
        if (!in_array($keyType, ['string', 'text', 'integer', 'smallint', 'bigint'], true)) {
            return false;
        }
        if (preg_match('/\{[^{}]*\}/', preg_replace('/\{(?:key|[A-Za-z_][A-Za-z0-9_]*)\}/', '', $template) ?? '') === 1) {
            return false;
        }

        preg_match_all('/\{([A-Za-z0-9_.]+)\}/', $template, $matches);
        foreach ($matches[1] as $path) {
            if ($path === 'key') {
                continue;
            }
            if (str_contains($path, '.')) {
                return false;
            }
            $column = $this->fieldMappingFor($table['fieldMappings'], $path);
            if ($column === null || !in_array(strtolower($table['columnTypes'][$this->columnKey($column)] ?? ''), ['string', 'text'], true)) {
                return false;
            }
            if ($this->columnHasPhpRule($table, $column, $platform, $targetColumn)
                || (str_contains(DbalNames::platform($platform), 'mysql') && $this->columnHasRule($table, $column))) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $table */
    private function columnHasNoRule(array $table, string $sourceColumn, string $targetColumn): bool
    {
        return $this->columnKey($sourceColumn) !== $this->columnKey($targetColumn)
            && !$this->columnHasRule($table, $sourceColumn);
    }

    /** @param array<string, mixed> $table */
    private function columnHasRule(array $table, string $columnName): bool
    {
        foreach ($table['entityRules'] as $field => $_rule) {
            $column = $this->fieldMappingFor($table['fieldMappings'], (string) $field);
            if ($column !== null && $this->columnKey($column) === $this->columnKey($columnName)) {
                return true;
            }
        }
        foreach (array_merge($table['sqlRules'], $table['phpRules']) as $column => $_rule) {
            if ($this->columnKey((string) $column) === $this->columnKey($columnName)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $table */
    private function columnHasPhpRule(array $table, string $columnName, AbstractPlatform $platform, string $targetColumn): bool
    {
        $columnKey = $this->columnKey($columnName);
        $targetColumnKey = $this->columnKey($targetColumn);
        if (isset($table['suppressedColumns'][$columnKey])) {
            return true;
        }
        foreach ($table['phpRules'] as $phpColumn => $_rule) {
            if ($this->columnKey((string) $phpColumn) === $columnKey) {
                return true;
            }
        }

        foreach ($table['entityRules'] as $field => $rule) {
            $column = $this->fieldMappingFor($table['fieldMappings'], (string) $field);
            if ($column === null || $this->columnKey($column) !== $columnKey) {
                continue;
            }
            if ($this->columnKey($column) === $targetColumnKey) {
                continue;
            }

            return match ($rule->strategy) {
                'fixed', 'null' => false,
                'hmac' => !str_contains(DbalNames::platform($platform), 'postgres')
                    || !in_array(strtolower($table['columnTypes'][$this->columnKey($columnName)] ?? ''), ['string', 'text'], true),
                default => true,
            };
        }

        return false;
    }

    /** @param array<string, string> $fieldMappings */
    private function fieldMappingFor(array $fieldMappings, string $field): ?string
    {
        foreach ($fieldMappings as $column => $mappedField) {
            if ($mappedField === $field) {
                return $column;
            }
        }

        return null;
    }

    private function isMappedSuperclass(object $metadata): bool
    {
        if (method_exists($metadata, 'isMappedSuperclass')) {
            return $metadata->isMappedSuperclass();
        }

        return (bool) $this->mappingAccessor->value($metadata, 'isMappedSuperclass', false);
    }

    /** @return list<string> */
    private function databaseTableNames(EntityManagerInterface $entityManager): array
    {
        $schemaManager = $entityManager->getConnection()->createSchemaManager();

        return $schemaManager->listTableNames();
    }

    /** @return list<string> */
    private function databasePrimaryKey(EntityManagerInterface $entityManager, string $table): array
    {
        $schemaManager = $entityManager->getConnection()->createSchemaManager();
        $details = method_exists($schemaManager, 'introspectTable')
            ? $schemaManager->introspectTable($table)
            : $schemaManager->listTableDetails($table);
        $primaryKey = $details->getPrimaryKey();

        return $primaryKey === null ? [] : array_values($primaryKey->getColumns());
    }

    private function databaseColumnType(EntityManagerInterface $entityManager, string $table, string $column): string
    {
        $schemaManager = $entityManager->getConnection()->createSchemaManager();
        $details = method_exists($schemaManager, 'introspectTable')
            ? $schemaManager->introspectTable($table)
            : $schemaManager->listTableDetails($table);
        foreach ($details->getColumns() as $databaseColumn) {
            if (strcasecmp($databaseColumn->getName(), $column) === 0) {
                return DbalNames::type($databaseColumn->getType());
            }
        }

        return '';
    }

    private function tableKey(string $table): string
    {
        return strtolower($table);
    }

    /** @param array<string, array<string, mixed>> $tables */
    private function resolveTableKey(string $table, array $tables): string
    {
        $key = $this->tableKey($table);
        if (isset($tables[$key])) {
            return $key;
        }

        $basename = strtolower(substr($table, (int) strrpos('.'.$table, '.') + 1));
        $matches = [];
        foreach ($tables as $candidateKey => $candidate) {
            $candidateName = (string) $candidate['table'];
            $candidateBase = strtolower(substr($candidateName, (int) strrpos('.'.$candidateName, '.') + 1));
            if ($candidateBase === $basename) {
                $matches[] = $candidateKey;
            }
        }
        if (count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) > 1) {
            throw new \InvalidArgumentException(sprintf('Database table name "%s" is ambiguous; use schema-qualified metadata.', $table));
        }

        return $key;
    }

    /** @return array<string, FieldRule> */
    private function tableRulesFor(AnonymizationConfig $config, string $table): array
    {
        $rules = $config->tableRulesFor($table);
        if ($rules !== []) {
            return $rules;
        }

        $basename = strtolower(substr($table, (int) strrpos('.'.$table, '.') + 1));
        $matches = [];
        foreach ($config->tables as $configuredTable => $columns) {
            $configuredBasename = strtolower(substr((string) $configuredTable, (int) strrpos('.'.$configuredTable, '.') + 1));
            if ($configuredBasename === $basename) {
                $matches[$configuredTable] = $columns;
            }
        }
        if (count($matches) === 1) {
            return reset($matches);
        }
        if (count($matches) > 1) {
            throw new \InvalidArgumentException(sprintf('Table anonymization rules for "%s" are ambiguous; use a schema-qualified table name.', $table));
        }

        return [];
    }

    private function columnKey(string $column): string
    {
        return strtolower($column);
    }
}