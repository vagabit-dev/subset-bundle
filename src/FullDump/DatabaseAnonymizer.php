<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\FullDump;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\Profile\EffectiveAnonymizationResolver;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\Anonymization\Scope\AnonymizationScope;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopeResolver;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidationException;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidator;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\TextReportRenderer;
use Vagabit\SubsetBundle\Command\ConsoleProgressListener;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\FullDump\Copy\DatabaseCopierInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class DatabaseAnonymizer
{
    private readonly AnonymizationConfig $globalAnonymization;

    public function __construct(
        private readonly RulePlanner $rulePlanner,
        private readonly SqlUpdateGenerator $sqlUpdateGenerator,
        private readonly PhpBatchAnonymizer $phpBatchAnonymizer,
        private readonly EffectiveAnonymizationResolver $effectiveAnonymizationResolver,
        private readonly ProfileRegistry $profileRegistry,
        private readonly ScopeResolver $scopeResolver,
        private readonly ProfileValidator $profileValidator,
        private readonly TextReportRenderer $reportRenderer,
        private readonly MappingAccessor $mappingAccessor,
        AnonymizationConfig|array|null $globalAnonymization = null,
        private readonly string $configDirectory = 'config/subset',
        private readonly iterable $databaseCopiers = [],
    ) {
        $this->globalAnonymization = $globalAnonymization instanceof AnonymizationConfig
            ? $globalAnonymization
            : AnonymizationConfig::fromArray($globalAnonymization ?? []);
    }

    public function prepare(
        EntityManagerInterface $entityManager,
        ?DumpConfig $dump,
        string $entityManagerName,
        ?string $profileOverride = null,
        bool $allowPlain = false,
    ): PreparedFullDump {
        $classes = [];
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($this->isMappedSuperclass($metadata)) {
                continue;
            }
            $class = $this->mappingAccessor->className($metadata);
            if ($class !== '') {
                $classes[] = $class;
            }
        }
        $classes = array_values(array_unique($classes));
        sort($classes, SORT_STRING);

        $profile = $profileOverride ?? $dump?->profile;
        $fullDump = new DumpConfig(
            $dump?->name ?? 'full-database',
            $entityManagerName,
            $classes,
            options: new DumpOptions(
                dumpUnmappedColumns: true,
                followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_BOTH,
                includeUnmappedTables: true,
                strict: true,
            ),
            anonymization: $dump?->anonymization ?? [],
            profile: $profile,
            plain: $profile === 'none' || ($profileOverride === null && ($dump?->plain ?? false)),
            allowPlain: ($dump?->allowPlain ?? false) || $allowPlain,
            overrides: $dump?->overrides,
        );

        if ($profile === null && !$fullDump->plain) {
            throw new \InvalidArgumentException('Full database anonymization requires a named strict profile; use anonymization: none with allow_plain: true for a plain copy.');
        }
        if ($fullDump->plain && !$fullDump->allowPlain) {
            throw new \InvalidArgumentException('A plain full-database operation requires allow_plain: true or --allow-plain.');
        }

        $scope = $this->scopeResolver->resolve($fullDump, $entityManager);
        if ($profile !== null && $profile !== 'none') {
            $scope = $this->includeProfileTablesInScope($scope, $entityManager, $profile);
            $report = $this->profileValidator->validate($fullDump, $profile, $scope, $this->configDirectory, false);
            if ($report->hasIssues()) {
                throw new ProfileValidationException($report, $this->reportRenderer->render($report));
            }
        }

        $effectiveAnonymization = $this->effectiveAnonymizationResolver->resolve($fullDump, $this->globalAnonymization, $scope)
            ?? new AnonymizationConfig();
        $plan = $this->rulePlanner->plan($entityManager, $effectiveAnonymization);

        return new PreparedFullDump($fullDump, $effectiveAnonymization, $plan);
    }

    public function assertDifferentDatabases(EntityManagerInterface $source, EntityManagerInterface $target): void
    {
        $sourceConnection = $source->getConnection();
        $targetConnection = $target->getConnection();
        if (get_class($sourceConnection->getDatabasePlatform()) !== get_class($targetConnection->getDatabasePlatform())) {
            throw new \InvalidArgumentException('The source and target connections must use the same DBMS platform.');
        }
        if ($sourceConnection === $targetConnection || $this->connectionIdentity($sourceConnection) === $this->connectionIdentity($targetConnection)) {
            throw new \InvalidArgumentException('The target connection points to the source database; choose a separate database copy.');
        }
    }

    public function copyDatabase(EntityManagerInterface $source, EntityManagerInterface $target, OutputInterface $output): void
    {
        $this->assertDifferentDatabases($source, $target);
        foreach ($this->databaseCopiers as $copier) {
            if ($copier instanceof DatabaseCopierInterface && $copier->supports($source->getConnection(), $target->getConnection())) {
                $copier->copy($source->getConnection(), $target->getConnection(), $output);

                return;
            }
        }

        throw new \RuntimeException(sprintf(
            'No database copier is available for platform "%s".',
            DbalNames::platform($source->getConnection()->getDatabasePlatform()),
        ));
    }

    public function dryRun(EntityManagerInterface $entityManager, PreparedFullDump $prepared, OutputInterface $output): void
    {
        $connection = $entityManager->getConnection();
        foreach ($prepared->plan->tables as $table) {
            $count = $this->phpBatchAnonymizer->countRows($connection, $table);
            $sqlRules = $table->sqlRules === [] ? 'none' : implode(', ', array_keys($table->sqlRules));
            $phpRules = $table->phpRules === [] ? 'none' : implode(', ', array_keys($table->phpRules));
            $output->writeln(sprintf('%s: %d rows; SQL: %s; PHP: %s', $table->table, $count, $sqlRules, $phpRules));
        }
        foreach ($this->warnings($entityManager, $prepared->plan) as $warning) {
            $output->writeln('<comment>WARNING: '.$warning.'</comment>');
        }
    }

    public function anonymize(
        EntityManagerInterface $entityManager,
        EntityManagerInterface $originalEntityManager,
        PreparedFullDump $prepared,
        int $batchSize,
        OutputInterface $output,
    ): void {
        foreach ($this->warnings($entityManager, $prepared->plan) as $warning) {
            $output->writeln('<comment>WARNING: '.$warning.'</comment>');
        }

        $progress = new ConsoleProgressListener($output);
        foreach ($prepared->plan->tables as $table) {
            if ($table->phpRules === []) {
                continue;
            }
            $output->writeln(sprintf('Applying PHP rules to %s.', $table->table));
            $this->phpBatchAnonymizer->anonymize($entityManager, $originalEntityManager, $table, $prepared->anonymization, $batchSize, $progress);
        }

        $connection = $entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        foreach ($prepared->plan->tables as $table) {
            $statement = $this->sqlUpdateGenerator->generate($table, $platform, $prepared->anonymization);
            if ($statement === null) {
                continue;
            }
            $output->writeln(sprintf('Applying SQL rules to %s.', $table->table));
            $connection->executeStatement($statement['sql'], $statement['params']);
        }
    }

    public function sqlScript(EntityManagerInterface $entityManager, PreparedFullDump $prepared): string
    {
        $offendingFields = [];
        foreach ($prepared->plan->tables as $table) {
            foreach (array_keys($table->phpRules) as $column) {
                $offendingFields[] = $table->table.'.'.$column;
            }
        }
        if ($offendingFields !== []) {
            sort($offendingFields, SORT_STRING);
            throw new \InvalidArgumentException('SQL-only output cannot handle PHP rules for: '.implode(', ', $offendingFields));
        }

        $platform = $entityManager->getConnection()->getDatabasePlatform();
        $statements = [];
        foreach ($prepared->plan->tables as $table) {
            $statement = $this->sqlUpdateGenerator->renderScript($table, $platform, $prepared->anonymization);
            if ($statement !== null) {
                $statements[] = $statement;
            }
        }

        return $statements === [] ? "-- No SQL-translatable anonymization rules.\n" : implode("\n", $statements)."\n";
    }

    /** @return list<string> */
    public function warnings(EntityManagerInterface $entityManager, FullDumpPlan $plan): array
    {
        $warnings = [];
        foreach ($plan->unmappedTables as $table) {
            $warnings[] = sprintf('Unmapped table "%s" has no anonymization rules and will remain unchanged.', $table);
        }

        $schemaManager = $entityManager->getConnection()->createSchemaManager();
        foreach ($plan->tables as $table) {
            $details = method_exists($schemaManager, 'introspectTable')
                ? $schemaManager->introspectTable($table->table)
                : $schemaManager->listTableDetails($table->table);
            foreach ($details->getIndexes() as $index) {
                if (!$index->isUnique()) {
                    continue;
                }
                foreach ($index->getColumns() as $column) {
                    $rule = $this->ruleForColumn($table, $column);
                    if ($rule !== null && in_array($rule->strategy, ['fixed', 'null'], true)) {
                        $warnings[] = sprintf(
                            'Rule %s on "%s.%s" targets a unique index and may fail when multiple rows receive the same value.',
                            $rule->strategy,
                            $table->table,
                            $column,
                        );
                    }
                }
            }
        }

        return array_values(array_unique($warnings));
    }

    private function ruleForColumn(TablePlan $table, string $column): ?\Vagabit\SubsetBundle\Anonymization\FieldRule
    {
        foreach (array_merge($table->sqlRules, $table->phpRules) as $ruleColumn => $rule) {
            if (strcasecmp((string) $ruleColumn, $column) === 0) {
                return $rule;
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

    private function connectionIdentity(Connection $connection): string
    {
        $params = $connection->getParams();
        if (isset($params['primary']) && is_array($params['primary'])) {
            $params = $params['primary'];
        }
        $driver = strtolower((string) ($params['driver'] ?? $params['driverClass'] ?? ''));
        if (str_contains($driver, 'sqlite')) {
            $path = (string) ($params['path'] ?? $params['dbname'] ?? '');
            if (($path === '' || $path === ':memory:') && ($params['memory'] ?? $path === ':memory:')) {
                return 'sqlite:memory:'.spl_object_id($connection);
            }

            $resolvedPath = str_starts_with($path, '/') ? $path : (realpath($path) ?: $path);

            return 'sqlite:'.$resolvedPath;
        }

        $database = (string) ($params['dbname'] ?? '');
        if ($database === '') {
            try {
                $database = (string) $connection->getDatabase();
            } catch (\Throwable) {
            }
        }

        $port = $params['port'] ?? (str_contains($driver, 'mysql') ? 3306 : (str_contains($driver, 'pgsql') ? 5432 : ''));
        $host = strtolower((string) ($params['host'] ?? 'localhost'));
        $resolvedHost = gethostbyname($host);
        if ($resolvedHost !== $host) {
            $host = $resolvedHost;
        }

        return implode('|', [
            $driver,
            $host,
            (string) $port,
            strtolower($database),
        ]);
    }

    private function includeProfileTablesInScope(
        AnonymizationScope $scope,
        EntityManagerInterface $entityManager,
        string $profileName,
    ): AnonymizationScope {
        $unmappedColumns = $scope->unmappedColumns;
        $schemaManager = $entityManager->getConnection()->createSchemaManager();
        foreach ($this->profileRegistry->get($profileName)->tables as $tableName => $_tableProfile) {
            if (array_key_exists($tableName, $unmappedColumns)) {
                continue;
            }
            $scopedMatches = [];
            $tableBasename = $this->tableBasename($tableName);
            foreach (array_keys($unmappedColumns) as $scopedTable) {
                if ($this->tableBasename($scopedTable) === $tableBasename) {
                    $scopedMatches[] = $scopedTable;
                }
            }
            if (count($scopedMatches) === 1) {
                $scopedTable = $scopedMatches[0];
                $unmappedColumns[$tableName] = $unmappedColumns[$scopedTable];
                unset($unmappedColumns[$scopedTable]);
                continue;
            }
            if (count($scopedMatches) > 1) {
                throw new \InvalidArgumentException(sprintf('Table profile name "%s" is ambiguous; use a schema-qualified table name.', $tableName));
            }

            try {
                $details = method_exists($schemaManager, 'introspectTable')
                    ? $schemaManager->introspectTable($tableName)
                    : $schemaManager->listTableDetails($tableName);
            } catch (\Throwable) {
                continue;
            }
            foreach ($details->getColumns() as $column) {
                $type = method_exists($column, 'getTypeName') ? $column->getTypeName() : DbalNames::type($column->getType());
                $unmappedColumns[$tableName][$column->getName()] = [
                    'type' => $type,
                    'notnull' => $column->getNotnull(),
                    'default' => $column->getDefault(),
                ];
            }
        }

        return new AnonymizationScope($scope->entities, $unmappedColumns);
    }

    private function tableBasename(string $table): string
    {
        return strtolower(substr($table, (int) strrpos('.'.$table, '.') + 1));
    }
}