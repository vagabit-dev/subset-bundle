<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Config\DumpConfig;

class SubsetDumper
{
    public const SCHEMA_NONE = 'none';
    public const SCHEMA_FULL = 'full';
    public const SCHEMA_INVOLVED = 'involved';

    private readonly AnonymizationConfig $globalAnonymization;
    private readonly SchemaWriter $schemaWriter;

    public function __construct(
        private readonly GraphCollector $graphCollector,
        private readonly SqlWriter $sqlWriter,
        private readonly ManagerRegistry $managerRegistry,
        private readonly ?string $globalOutputDirectory = null,
        private readonly ?LoggerInterface $logger = null,
        AnonymizationConfig|array|null $globalAnonymization = null,
        ?SchemaWriter $schemaWriter = null,
    ) {
        $this->globalAnonymization = $globalAnonymization instanceof AnonymizationConfig
            ? $globalAnonymization
            : AnonymizationConfig::fromArray($globalAnonymization ?? []);
        $this->schemaWriter = $schemaWriter ?? new SchemaWriter();
    }

    public function dump(
        DumpConfig $dump,
        ?string $outputDirectory = null,
        ?DumpProgressListenerInterface $progress = null,
        ?string $schema = null,
    ): DumpResult
    {
        if ($schema !== null && !in_array($schema, [self::SCHEMA_NONE, self::SCHEMA_FULL, self::SCHEMA_INVOLVED], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported schema mode "%s".', $schema));
        }

        $manager = $this->managerRegistry->getManager($dump->entityManager);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \RuntimeException(sprintf('Manager "%s" is not a Doctrine ORM entity manager.', $dump->entityManager));
        }

        $this->logger?->debug('Starting SQL dump.', ['dump' => $dump->name, 'entity_manager' => $dump->entityManager]);
        $graph = $this->graphCollector->collect($manager, $dump, $progress, $this->globalAnonymization->merge($dump->anonymization));
        $file = $this->resolveOutputFile($dump, $outputDirectory);
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Unable to create dump directory "%s".', $directory));
        }

        $schemaStatements = match ($schema ?? self::SCHEMA_NONE) {
            self::SCHEMA_FULL => $this->schemaWriter->createStatements(
                $manager,
                includeUnmappedColumns: $dump->options->dumpUnmappedColumns,
            ),
            self::SCHEMA_INVOLVED => $this->schemaWriter->createStatements(
                $manager,
                $graph,
                $dump->options->dumpUnmappedColumns,
            ),
            default => [],
        };
        $connection = $manager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $connectionParams = $connection->getParams();
        $databaseParams = isset($connectionParams['primary']) && is_array($connectionParams['primary'])
            ? $connectionParams['primary']
            : $connectionParams;
        $database = $databaseParams['dbname'] ?? $databaseParams['path'] ?? null;
        if (($database === null || $database === '') && ($databaseParams['memory'] ?? false)) {
            $database = ':memory:';
        }
        if ($database === null || $database === '') {
            try {
                $database = $connection->getDatabase();
            } catch (\Throwable) {
                $database = null;
            }
        }
        $platformName = method_exists($platform, 'getName') ? $platform->getName() : $platform::class;
        $metadata = [
            'Dump' => $dump->name,
            'Entity Manager' => $dump->entityManager,
            'Database' => $database,
            'Host' => $databaseParams['host'] ?? null,
            'Port' => $databaseParams['port'] ?? null,
            'Driver' => $databaseParams['driver'] ?? null,
            'Platform' => $platformName,
        ];
        // The dump is streamed to the file instead of being built as one string first, so memory does not grow with
        // the size of the dump. Locking and truncation mirror the former file_put_contents($file, $sql, LOCK_EX).
        $handle = @fopen($file, 'cb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Unable to write SQL dump to "%s".', $file));
        }
        try {
            if (!flock($handle, LOCK_EX) || !ftruncate($handle, 0)) {
                throw new \RuntimeException(sprintf('Unable to write SQL dump to "%s".', $file));
            }
            try {
                $this->sqlWriter->writeTo($handle, $graph, $platform, $dump->options, $schemaStatements, $metadata);
            } catch (\RuntimeException $exception) {
                throw new \RuntimeException(sprintf('Unable to write SQL dump to "%s".', $file), 0, $exception);
            }
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        $result = new DumpResult($dump->name, $file, $graph->count(), $graph->warnings(), $this->countEntities($graph->records()));
        $this->logger?->debug('SQL dump written.', ['dump' => $dump->name, 'file' => $file, 'record_count' => $result->recordCount]);

        return $result;
    }

    /**
     * Collects the dump graph without writing any file and returns its dependency cycles.
     *
     * @return list<list<string>>
     */
    public function findCycles(DumpConfig $dump, ?DumpProgressListenerInterface $progress = null): array
    {
        $manager = $this->managerRegistry->getManager($dump->entityManager);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \RuntimeException(sprintf('Manager "%s" is not a Doctrine ORM entity manager.', $dump->entityManager));
        }

        return $this->graphCollector->collect($manager, $dump, $progress, $this->globalAnonymization->merge($dump->anonymization))->findCycles();
    }

    /** @param array<string, Record> $records @return array<string, int> */
    private function countEntities(array $records): array
    {
        $entities = [];
        $counts = [];
        foreach ($records as $record) {
            if (str_starts_with($record->key, 'join:')) {
                $label = 'join table '.$record->table;
                $counts[$label] = ($counts[$label] ?? 0) + 1;

                continue;
            }

            $tableSeparator = strrpos($record->key, '@');
            $classSeparator = strpos($record->key, ':');
            if ($tableSeparator === false || $classSeparator === false) {
                continue;
            }

            $entityKey = substr($record->key, 0, $tableSeparator);
            $class = substr($record->key, 0, $classSeparator);
            $entities[$class][$entityKey] = true;
        }

        foreach ($entities as $class => $entityKeys) {
            $counts[$class] = count($entityKeys);
        }

        return $counts;
    }

    public function resolveOutputFile(DumpConfig $dump, ?string $outputDirectory = null): string
    {
        if ($outputDirectory !== null) {
            return rtrim($outputDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$dump->name.'.sql';
        }
        if ($dump->outputFile !== null) {
            return $dump->outputFile;
        }

        $directory = $dump->outputDirectory ?? $this->globalOutputDirectory;
        if ($directory === null || $directory === '') {
            throw new \InvalidArgumentException(sprintf('No output directory or file configured for dump "%s".', $dump->name));
        }

        return rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$dump->name.'.sql';
    }
}