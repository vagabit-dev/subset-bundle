<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Dumper\DumpProgressListenerInterface;
use Vagabit\SubsetBundle\Exporter\ExportContext;
use Vagabit\SubsetBundle\Exporter\StreamingDumpExporterInterface;
use Vagabit\SubsetBundle\Exporter\TableInfo;

final class FullTableStreamer
{
    public function __construct(private readonly PhpBatchAnonymizer $batchAnonymizer)
    {
    }

    /** @return list<TableInfo> */
    public function describe(EntityManagerInterface $entityManager, FullDumpPlan $plan): array
    {
        $connection = $entityManager->getConnection();
        $schemaManager = $connection->createSchemaManager();
        $tables = [];
        foreach ($plan->tables as $tablePlan) {
            $details = method_exists($schemaManager, 'introspectTable')
                ? $schemaManager->introspectTable($tablePlan->table)
                : $schemaManager->listTableDetails($tablePlan->table);
            $columns = [];
            $binaryColumns = [];
            $autoIncrementColumn = null;
            foreach ($details->getColumns() as $column) {
                $name = $column->getName();
                $columns[] = $name;
                $type = strtolower(DbalNames::type($column->getType()));
                if (str_contains($type, 'binary') || str_contains($type, 'blob') || str_contains($type, 'large_object')) {
                    $binaryColumns[] = $name;
                }
                if ($autoIncrementColumn === null && method_exists($column, 'getAutoincrement') && $column->getAutoincrement()) {
                    $autoIncrementColumn = $name;
                }
            }
            $primaryKey = $details->getPrimaryKey();
            $primaryKeyColumns = $primaryKey === null ? $tablePlan->primaryKey : array_values($primaryKey->getColumns());
            $tables[] = new TableInfo(
                $tablePlan->table,
                $columns,
                $binaryColumns,
                $this->batchAnonymizer->countRows($connection, $tablePlan),
                $autoIncrementColumn,
                $primaryKeyColumns,
            );
        }

        return $tables;
    }

    /**
     * @param list<TableInfo> $tables
     * @param array<string, StreamingDumpExporterInterface> $exporters
     * @param array<string, ExportContext> $contexts
     */
    public function stream(
        EntityManagerInterface $entityManager,
        FullDumpPlan $plan,
        AnonymizationConfig $config,
        array $tables,
        array $exporters,
        array $contexts,
        int $batchSize,
        ?DumpProgressListenerInterface $progress = null,
    ): void {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('The full dump batch size must be a positive integer.');
        }

        $started = [];
        try {
            foreach ($exporters as $format => $exporter) {
                $exporter->begin($contexts[$format]);
                $started[] = $exporter;
            }
            $progress?->start(array_sum(array_map(static fn (TableInfo $table): int => $table->recordCount, $tables)));
            $connection = $entityManager->getConnection();
            foreach ($tables as $tableInfo) {
                $tablePlan = $plan->table($tableInfo->name);
                if ($tablePlan === null) {
                    throw new \LogicException(sprintf('The full dump plan does not contain table "%s".', $tableInfo->name));
                }
                $hasRows = false;
                foreach ($this->rowBatches($connection, $tableInfo, $batchSize) as $rows) {
                    $hasRows = true;
                    $anonymizedRows = $this->batchAnonymizer->anonymizeRows($entityManager, $tablePlan, $rows, $config);
                    foreach ($exporters as $exporter) {
                        $exporter->writeRows($tableInfo, $anonymizedRows);
                    }
                    foreach ($rows as $_row) {
                        $progress?->advance();
                    }
                    $entityManager->clear();
                }
                if (!$hasRows) {
                    foreach ($exporters as $exporter) {
                        $exporter->writeRows($tableInfo, []);
                    }
                }
            }
        } finally {
            $progress?->finish();
            foreach (array_reverse($started) as $exporter) {
                $exporter->finish();
            }
        }
    }

    /** @return \Generator<int, list<array<string, mixed>>> */
    private function rowBatches(Connection $connection, TableInfo $table, int $batchSize): \Generator
    {
        if ($table->primaryKey === []) {
            yield from $this->cursorBatches($connection, $table, $batchSize);

            return;
        }

        $lastKey = null;
        do {
            $rows = $this->fetchBatch($connection, $table, $batchSize, $lastKey);
            if ($rows === []) {
                break;
            }
            yield $rows;
            $lastKey = $this->rowPrimaryKey($rows[array_key_last($rows)], $table);
        } while (count($rows) === $batchSize);
    }

    /** @return \Generator<int, list<array<string, mixed>>> */
    private function cursorBatches(Connection $connection, TableInfo $table, int $batchSize): \Generator
    {
        $result = $connection->executeQuery('SELECT * FROM '.$this->quoteTable($table->name, $connection));
        $batch = [];
        foreach ($result->iterateAssociative() as $row) {
            $batch[] = $row;
            if (count($batch) >= $batchSize) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /** @param list<mixed>|null $lastKey @return list<array<string, mixed>> */
    private function fetchBatch(Connection $connection, TableInfo $table, int $batchSize, ?array $lastKey): array
    {
        $platform = $connection->getDatabasePlatform();
        $quotedKeys = array_map($platform->quoteIdentifier(...), $table->primaryKey);
        $sql = 'SELECT * FROM '.$this->quoteTable($table->name, $connection);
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
        $sql .= ' ORDER BY '.implode(', ', $quotedKeys);
        $sql = $platform->modifyLimitQuery($sql, max(1, $batchSize));

        return $connection->fetchAllAssociative($sql, $parameters);
    }

    /** @param array<string, mixed> $row @return list<mixed> */
    private function rowPrimaryKey(array $row, TableInfo $table): array
    {
        $values = [];
        foreach ($table->primaryKey as $column) {
            $value = null;
            foreach ($row as $rowColumn => $rowValue) {
                if (strcasecmp((string) $rowColumn, $column) === 0) {
                    $value = $rowValue;
                    break;
                }
            }
            if ($value === null) {
                throw new \RuntimeException(sprintf('Primary key "%s.%s" unexpectedly contains NULL.', $table->name, $column));
            }
            $values[] = $value;
        }

        return $values;
    }

    private function quoteTable(string $table, Connection $connection): string
    {
        return implode('.', array_map($connection->getDatabasePlatform()->quoteIdentifier(...), explode('.', $table)));
    }
}