<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

final class SchemaWriter
{
    /** @return list<string> */
    public function createStatements(
        EntityManagerInterface $entityManager,
        ?DumpGraph $onlyTablesOf = null,
        bool $includeUnmappedColumns = true,
        ?DumpGraph $graph = null,
    ): array {
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schema = (new SchemaTool($entityManager))->getSchemaFromMetadata($metadata);
        $graph ??= $onlyTablesOf;
        if ($graph !== null) {
            $schema = $this->includeUnmappedTables($schema, $entityManager, $graph, $onlyTablesOf !== null);
        }
        if ($onlyTablesOf !== null) {
            $this->filterToTables($schema, $entityManager, $onlyTablesOf, $metadata);
        }
        if ($includeUnmappedColumns) {
            $this->includeUnmappedColumns($schema, $entityManager);
        }

        return $schema->toSql($entityManager->getConnection()->getDatabasePlatform());
    }

    private function includeUnmappedTables(
        Schema $schema,
        EntityManagerInterface $entityManager,
        DumpGraph $graph,
        bool $involved,
    ): Schema {
        $schemaManager = $entityManager->getConnection()->createSchemaManager();
        $existingTables = [];
        foreach ($schema->getTables() as $table) {
            $existingTables[$this->normalizeName($this->assetName($table))] = true;
        }
        $availableTables = [];
        foreach ($schemaManager->listTableNames() as $tableName) {
            $availableTables[$this->normalizeName((string) $tableName)] = (string) $tableName;
        }

        $tables = [];
        $includedTables = [];
        foreach ($graph->records() as $record) {
            $includedTables[$this->normalizeName($record->table)] = true;
            if (!str_starts_with($record->key, 'table:') || $this->containsTable($existingTables, $record->table)) {
                continue;
            }

            $tableName = $this->findAvailableTable($record->table, $availableTables);
            $normalizedName = $this->normalizeName($tableName);
            if (isset($tables[$normalizedName])) {
                continue;
            }
            $tables[$normalizedName] = $schemaManager->introspectTable($tableName);
        }

        if ($tables === []) {
            return $schema;
        }

        if (!$involved) {
            foreach ($schema->getTables() as $table) {
                $includedTables[$this->normalizeName($this->assetName($table))] = true;
            }
            foreach ($tables as $table) {
                $this->removeForeignKeysToExcludedTables($table, $includedTables);
            }
        }

        return new Schema(
            [...$schema->getTables(), ...array_values($tables)],
            $schema->getSequences(),
            $schemaManager->createSchemaConfig(),
            $schema->getNamespaces(),
        );
    }

    /** @param array<string, string> $availableTables */
    private function findAvailableTable(string $tableName, array $availableTables): string
    {
        $normalized = $this->normalizeName($tableName);
        if (isset($availableTables[$normalized])) {
            return $availableTables[$normalized];
        }

        $matches = [];
        if (!str_contains($normalized, '.')) {
            foreach ($availableTables as $name => $actualName) {
                if (substr($name, (int) strrpos('.'.$name, '.')) === '.'.$normalized) {
                    $matches[] = $actualName;
                }
            }
        }
        if (count($matches) === 1) {
            return $matches[0];
        }

        throw new \RuntimeException(sprintf('The schema for collected table "%s" is no longer available.', $tableName));
    }

    private function includeUnmappedColumns(Schema $schema, EntityManagerInterface $entityManager): void
    {
        $schemaManager = $entityManager->getConnection()->createSchemaManager();
        // The table list is introspected once instead of once per table through tablesExist(). Names are compared in
        // lowercase, exactly as tablesExist() does.
        $existingTables = array_fill_keys(array_map('strtolower', $schemaManager->listTableNames()), true);
        foreach ($schema->getTables() as $table) {
            $tableName = $this->assetName($table);
            if (!isset($existingTables[strtolower($tableName)])) {
                continue;
            }

            foreach ($schemaManager->listTableColumns($tableName) as $columnName => $column) {
                $columnName = (string) $columnName;
                if ($table->hasColumn($columnName)) {
                    continue;
                }

                $options = [
                    'notnull' => $column->getNotnull(),
                    'default' => $column->getDefault(),
                ];
                foreach ([
                    'length' => 'getLength',
                    'precision' => 'getPrecision',
                    'scale' => 'getScale',
                    'fixed' => 'getFixed',
                    'unsigned' => 'getUnsigned',
                    'comment' => 'getComment',
                    'platformOptions' => 'getPlatformOptions',
                ] as $option => $method) {
                    if (method_exists($column, $method)) {
                        $options[$option] = $column->{$method}();
                    }
                }

                $table->addColumn($columnName, Type::getTypeRegistry()->lookupName($column->getType()), $options);
            }
        }
    }

    /** @param list<object> $metadata */
    private function filterToTables(Schema $schema, EntityManagerInterface $entityManager, DumpGraph $graph, array $metadata): void
    {
        $includedTables = [];
        foreach ($graph->records() as $record) {
            $includedTables[$this->normalizeName($record->table)] = true;
        }

        $tablesToKeep = [];
        foreach ($schema->getTables() as $table) {
            if ($this->containsTable($includedTables, $this->assetName($table))) {
                $tablesToKeep[] = $table;
            }
        }

        foreach ($tablesToKeep as $table) {
            $this->removeForeignKeysToExcludedTables($table, $includedTables);
        }

        foreach ($schema->getTables() as $table) {
            if (!$this->containsTable($includedTables, $this->assetName($table))) {
                $schema->dropTable($this->assetName($table));
            }
        }

        $platform = $entityManager->getConnection()->getDatabasePlatform();
        $involvedSequences = $this->sequenceNamesForIncludedTables($entityManager, $metadata, $includedTables, $platform);
        foreach ($schema->getSequences() as $sequence) {
            $sequenceName = $this->assetName($sequence);
            if (!isset($involvedSequences[$this->normalizeName($sequenceName)])) {
                $schema->dropSequence($sequenceName);
            }
        }
    }

    /** @param array<string, true> $includedTables */
    private function removeForeignKeysToExcludedTables(Table $table, array $includedTables): void
    {
        foreach ($table->getForeignKeys() as $name => $foreignKey) {
            if ($this->containsTable($includedTables, $foreignKey->getForeignTableName())) {
                continue;
            }

            if (method_exists($table, 'removeForeignKey')) {
                $table->removeForeignKey((string) $name);
            } elseif (method_exists($table, 'dropForeignKeyConstraint')) {
                $table->dropForeignKeyConstraint((string) $name);
            }
        }
    }

    /**
     * @param list<object> $metadata
     * @param array<string, true> $includedTables
     * @return array<string, true>
     */
    private function sequenceNamesForIncludedTables(
        EntityManagerInterface $entityManager,
        array $metadata,
        array $includedTables,
        AbstractPlatform $platform,
    ): array {
        $involvedSequences = [];
        $quoteStrategy = $entityManager->getConfiguration()->getQuoteStrategy();
        $mappingAccessor = new MappingAccessor();

        foreach ($metadata as $class) {
            if (!method_exists($class, 'isIdGeneratorSequence') || !$class->isIdGeneratorSequence()) {
                continue;
            }

            $className = $mappingAccessor->className($class);
            if ($className !== $mappingAccessor->rootEntityName($class)) {
                continue;
            }

            $tableName = $mappingAccessor->tableName($class);
            if (!$this->containsTable($includedTables, $tableName)) {
                continue;
            }

            $definition = $class->sequenceGeneratorDefinition ?? null;
            if (is_array($definition)) {
                $sequenceName = $quoteStrategy->getSequenceName($definition, $class, $platform);
                $involvedSequences[$this->normalizeName($sequenceName)] = true;
            }
        }

        return $involvedSequences;
    }

    /** @param array<string, true> $tables */
    private function containsTable(array $tables, string $tableName): bool
    {
        $normalizedName = $this->normalizeName($tableName);
        if (isset($tables[$normalizedName])) {
            return true;
        }

        if (str_contains($normalizedName, '.')) {
            return false;
        }

        $matches = 0;
        foreach (array_keys($tables) as $includedName) {
            if (substr($includedName, (int) strrpos('.'.$includedName, '.')) === '.'.$normalizedName) {
                ++$matches;
            }
        }

        return $matches === 1;
    }

    private function assetName(object $asset): string
    {
        $name = method_exists($asset, 'getName') ? $asset->getName() : $asset->getObjectName();
        if (is_object($name) && method_exists($name, 'getName')) {
            $name = $name->getName();
        }

        return (string) $name;
    }

    private function normalizeName(string $name): string
    {
        return strtolower(str_replace(['`', '"', '[', ']'], '', trim($name)));
    }
}