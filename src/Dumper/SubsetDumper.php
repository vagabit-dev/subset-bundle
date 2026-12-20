<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Dumper;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\Profile\EffectiveAnonymizationResolver;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileCompiler;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\Anonymization\Scope\AnonymizationScope;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopeResolver;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidationException;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidator;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\TextReportRenderer;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Exporter\CsvDumpExporter;
use Vagabit\SubsetBundle\Exporter\DumpExporterInterface;
use Vagabit\SubsetBundle\Exporter\ExportContext;
use Vagabit\SubsetBundle\Exporter\SqlDumpExporter;
use Vagabit\SubsetBundle\Exporter\StreamingDumpExporterInterface;
use Vagabit\SubsetBundle\Exporter\TableInfo;
use Vagabit\SubsetBundle\FullDump\DatabaseAnonymizer;
use Vagabit\SubsetBundle\FullDump\FullTableStreamer;
use Vagabit\SubsetBundle\Incremental\ChangeSet;
use Vagabit\SubsetBundle\Incremental\DumpConfigHasher;
use Vagabit\SubsetBundle\Incremental\IncrementalMode;
use Vagabit\SubsetBundle\Incremental\IncrementalPlanner;
use Vagabit\SubsetBundle\Incremental\ManifestStoreInterface;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;

class SubsetDumper
{
    public const SCHEMA_NONE = 'none';
    public const SCHEMA_FULL = 'full';
    public const SCHEMA_INVOLVED = 'involved';

    private readonly AnonymizationConfig $globalAnonymization;
    private readonly SchemaWriter $schemaWriter;
    private readonly UnmappedTableCollector $unmappedTableCollector;
    private readonly IncrementalPlanner $incrementalPlanner;
    private readonly ?ManifestStoreInterface $manifestStore;
    private readonly EffectiveAnonymizationResolver $effectiveAnonymizationResolver;
    private readonly ?ScopeResolver $scopeResolver;
    private readonly ?ProfileValidator $profileValidator;
    private readonly TextReportRenderer $reportRenderer;
    private readonly string $configDirectory;
    /** @var array<string, DumpExporterInterface> */
    private readonly array $exporters;

    public function __construct(
        private readonly GraphCollector $graphCollector,
        private readonly SqlWriter $sqlWriter,
        private readonly ManagerRegistry $managerRegistry,
        private readonly ?string $globalOutputDirectory = null,
        private readonly ?LoggerInterface $logger = null,
        AnonymizationConfig|array|null $globalAnonymization = null,
        ?SchemaWriter $schemaWriter = null,
        ?iterable $exporters = null,
        private readonly string|array $defaultFormat = 'sql',
        private readonly ?SubsetProfiler $profiler = null,
        ?UnmappedTableCollector $unmappedTableCollector = null,
        ?ManifestStoreInterface $manifestStore = null,
        ?IncrementalPlanner $incrementalPlanner = null,
        private readonly bool $incrementalEnabled = false,
        ?EffectiveAnonymizationResolver $effectiveAnonymizationResolver = null,
        ?ScopeResolver $scopeResolver = null,
        ?ProfileValidator $profileValidator = null,
        ?TextReportRenderer $reportRenderer = null,
        string $configDirectory = 'config/subset',
        private readonly ?DatabaseAnonymizer $databaseAnonymizer = null,
        private readonly ?FullTableStreamer $fullTableStreamer = null,
    ) {
        $this->globalAnonymization = $globalAnonymization instanceof AnonymizationConfig
            ? $globalAnonymization
            : AnonymizationConfig::fromArray($globalAnonymization ?? []);
        $this->schemaWriter = $schemaWriter ?? new SchemaWriter();
        $this->unmappedTableCollector = $unmappedTableCollector ?? new UnmappedTableCollector(profiler: $profiler);
        $this->manifestStore = $manifestStore;
        $this->incrementalPlanner = $incrementalPlanner ?? new IncrementalPlanner();
        $this->effectiveAnonymizationResolver = $effectiveAnonymizationResolver ?? new EffectiveAnonymizationResolver(new ProfileRegistry(), new ProfileCompiler());
        $this->scopeResolver = $scopeResolver;
        $this->profileValidator = $profileValidator;
        $this->reportRenderer = $reportRenderer ?? new TextReportRenderer();
        $this->configDirectory = $configDirectory;
        $exporters ??= [new SqlDumpExporter($this->sqlWriter, $this->schemaWriter), new CsvDumpExporter()];
        $registeredExporters = [];
        foreach ($exporters as $exporter) {
            $format = $exporter->getFormat();
            if ($format === '') {
                throw new \InvalidArgumentException('A dump exporter format cannot be empty.');
            }
            if (isset($registeredExporters[$format])) {
                throw new \LogicException(sprintf('More than one dump exporter is registered for format "%s".', $format));
            }
            $registeredExporters[$format] = $exporter;
        }
        $this->exporters = $registeredExporters;
    }

    public function dump(
        DumpConfig $dump,
        ?string $outputDirectory = null,
        ?DumpProgressListenerInterface $progress = null,
        ?string $schema = null,
        string|array|null $format = null,
        bool $dryRun = false,
        ?IncrementalMode $incremental = null,
        bool $updateManifest = true,
        bool $resetManifest = false,
        bool $allowPlain = false,
        bool $full = false,
    ): DumpResult
    {
        $full = $full || $dump->options->full;
        if ($schema !== null && !in_array($schema, [self::SCHEMA_NONE, self::SCHEMA_FULL, self::SCHEMA_INVOLVED], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported schema mode "%s".', $schema));
        }
        if ($full && $incremental !== null) {
            throw new \InvalidArgumentException('Full database exports cannot be incremental.');
        }
        if (!$full && $incremental !== null && !$this->incrementalEnabled) {
            throw new \LogicException('Incremental dumping is disabled by bundle configuration.');
        }
        if (!$full && $incremental !== null && $this->manifestStore === null) {
            throw new \LogicException('Incremental dumping requires a ManifestStoreInterface service.');
        }
        if (!$full && $incremental === null && $this->incrementalEnabled && $updateManifest && !$dryRun && $this->manifestStore === null) {
            throw new \LogicException('Manifest updates require a ManifestStoreInterface service.');
        }
        if (!$dryRun && $incremental !== IncrementalMode::Report && $dump->plain && !$dump->allowPlain && !$allowPlain) {
            throw new \InvalidArgumentException(sprintf(
                'Plain dump "%s" requires allow_plain: true in its configuration or the --allow-plain option.',
                $dump->name,
            ));
        }

        $formats = $this->resolveFormats($dump, $format);
        if (count($formats) > 1 && $dump->outputFile !== null) {
            throw new \InvalidArgumentException(sprintf('Dump "%s" cannot write multiple formats to a single configured output_file.', $dump->name));
        }
        $manager = $this->managerRegistry->getManager($dump->entityManager);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \RuntimeException(sprintf('Manager "%s" is not a Doctrine ORM entity manager.', $dump->entityManager));
        }

        if ($full) {
            return $this->dumpFull($dump, $manager, $outputDirectory, $progress, $schema, $formats, $dryRun, $allowPlain);
        }

        $scope = null;
        $validationReport = null;
        $hasProfile = $dump->profile !== null && $dump->profile !== 'none';
        $shouldValidate = !$dryRun && $incremental !== IncrementalMode::Report;
        if ($hasProfile) {
            if ($this->scopeResolver !== null) {
                $scope = $this->scopeResolver->resolve($dump, $manager);
            }
            if ($shouldValidate) {
                if ($scope === null || $this->profileValidator === null) {
                    if ($dump->options->strict) {
                        throw new \LogicException('Strict anonymization validation services are not configured.');
                    }
                } else {
                    $validationReport = $this->profileValidator->validate($dump, (string) $dump->profile, $scope, $this->configDirectory);
                    if ($dump->options->strict && $validationReport->hasIssues()) {
                        throw new ProfileValidationException($validationReport, $this->reportRenderer->render($validationReport));
                    }
                }
            }
        }
        $effectiveAnonymization = $this->effectiveAnonymization($dump, $scope);

        $this->logger?->debug('Starting subset dump.', ['dump' => $dump->name, 'entity_manager' => $dump->entityManager, 'formats' => $formats]);
        $outputPaths = [];
        $usedPaths = [];
        foreach ($formats as $selectedFormat) {
            $path = $this->resolveOutputFile($dump, $outputDirectory, $selectedFormat);
            if (isset($usedPaths[$path])) {
                throw new \InvalidArgumentException(sprintf('Multiple dump formats resolve to the same output path "%s".', $path));
            }
            $usedPaths[$path] = true;
            $outputPaths[$selectedFormat] = $path;
        }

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
        if ($dump->options->header === DumpOptions::HEADER_RICH) {
            $version = class_exists(\Composer\InstalledVersions::class)
                ? (\Composer\InstalledVersions::getPrettyVersion('vagabit/subset-bundle')
                    ?? \Composer\InstalledVersions::getVersion('vagabit/subset-bundle')
                    ?? 'unknown')
                : 'unknown';
            $metadata += [
                'Generated At' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s\\Z'),
                'Bundle Version' => $version,
                'PHP Version' => PHP_VERSION,
                'Config Hash' => (new DumpConfigHasher())->hash($dump, $effectiveAnonymization),
            ];
        }
        $contexts = [];
        foreach ($formats as $selectedFormat) {
            $context = new ExportContext($dump, $manager, $outputPaths[$selectedFormat], $schema ?? self::SCHEMA_NONE, $metadata);
            $this->exporters[$selectedFormat]->validate($context);
            $contexts[$selectedFormat] = $context;
        }

        $graph = $this->collect($dump, $progress, true, false, $effectiveAnonymization);
        $changes = null;
        $nextManifest = null;
        $updateKeys = [];
        $shouldPlan = $incremental !== null || ($this->incrementalEnabled && $updateManifest && !$dryRun);
        if ($shouldPlan) {
            if ($this->manifestStore === null) {
                throw new \LogicException('Manifest updates require a ManifestStoreInterface service.');
            }
            $previous = $incremental !== null && !$resetManifest
                ? $this->manifestStore->load($dump->name)
                : null;
            $plan = $this->profiled('incremental.plan', fn () => $this->incrementalPlanner->plan(
                $dump,
                $graph,
                $previous,
                $incremental ?? IncrementalMode::Changes,
                $effectiveAnonymization,
            ));
            $this->profiler?->addRows('incremental.plan', $graph->count());
            $nextManifest = $plan->nextManifest;
            if ($incremental !== null) {
                $graph = $plan->graph;
                $changes = $plan->changes;
                $updateKeys = $plan->updateKeys;
            }
        }

        foreach ($formats as $selectedFormat) {
            $contexts[$selectedFormat] = new ExportContext(
                $dump,
                $manager,
                $outputPaths[$selectedFormat],
                $schema ?? self::SCHEMA_NONE,
                $metadata,
                $updateKeys,
            );
        }

        if (!$dryRun && $incremental !== IncrementalMode::Report) {
            foreach ($formats as $selectedFormat) {
                $phase = 'export.'.$selectedFormat;
                $this->profiled($phase, function () use ($selectedFormat, $contexts, $graph, $phase): void {
                    $this->exporters[$selectedFormat]->export($graph, $contexts[$selectedFormat]);
                    $this->profiler?->addRows($phase, $graph->count());
                });
            }
        }

        if ($changes !== null && $incremental !== null) {
            $this->writeChangesReport($dump->name, $incremental, $changes, $outputPaths[$formats[0]]);
        }

        if ($nextManifest !== null && $this->incrementalEnabled && $updateManifest && !$dryRun && $incremental !== IncrementalMode::Report) {
            $this->profiled('manifest.save', function () use ($nextManifest): void {
                $this->manifestStore?->save($nextManifest);
            });
        }

        $firstFormat = $formats[0];
        $file = $outputPaths[$firstFormat];
        $warnings = $graph->warnings();
        if ($validationReport !== null && $validationReport->hasIssues()) {
            $warnings[] = $this->reportRenderer->render($validationReport);
        }
        $result = new DumpResult($dump->name, $file, $graph->count(), $warnings, $this->countEntities($graph), $firstFormat, $outputPaths, $dryRun, $changes);
        $this->logger?->debug($dryRun || $incremental === IncrementalMode::Report ? 'Subset dump analysis completed.' : 'Subset dump written.', ['dump' => $dump->name, 'outputs' => $outputPaths, 'record_count' => $result->recordCount]);

        return $result;
    }

    private function dumpFull(
        DumpConfig $dump,
        EntityManagerInterface $manager,
        ?string $outputDirectory,
        ?DumpProgressListenerInterface $progress,
        ?string $schema,
        array $formats,
        bool $dryRun,
        bool $allowPlain,
    ): DumpResult {
        if ($schema !== null && $schema !== self::SCHEMA_NONE) {
            throw new \InvalidArgumentException('Full database export does not support schema output.');
        }
        if ($dump->entities !== [] || $dump->tables !== []) {
            throw new \InvalidArgumentException('Full database export cannot be combined with entity or table roots.');
        }
        if ($dump->options->maxRecords !== null || $dump->options->autodiscovery) {
            throw new \InvalidArgumentException('Full database export cannot use max_records or autodiscovery options.');
        }
        if ($dump->options->unmappedTablesExclude !== []) {
            throw new \InvalidArgumentException('Full database export cannot exclude physical tables.');
        }
        if ($this->databaseAnonymizer === null || $this->fullTableStreamer === null) {
            throw new \LogicException('Full database streaming services are not configured.');
        }

        $prepared = $this->profiled('full.prepare', fn () => $this->databaseAnonymizer->prepare(
            $manager,
            $dump,
            $dump->entityManager,
            allowPlain: $allowPlain,
        ));
        $tableInfos = $this->fullTableStreamer->describe($manager, $prepared->plan);
        $outputPaths = [];
        $usedPaths = [];
        $contexts = [];
        $streamingExporters = [];
        $metadata = $this->fullExportMetadata($dump, $manager, $prepared->anonymization);
        foreach ($formats as $format) {
            $path = $this->resolveOutputFile($dump, $outputDirectory, $format);
            if (isset($usedPaths[$path])) {
                throw new \InvalidArgumentException(sprintf('Multiple dump formats resolve to the same output path "%s".', $path));
            }
            $usedPaths[$path] = true;
            $exporter = $this->exporters[$format];
            if (!$exporter instanceof StreamingDumpExporterInterface) {
                throw new \InvalidArgumentException(sprintf('Dump format "%s" does not support full database streaming.', $format));
            }
            $context = new ExportContext($dump, $manager, $path, self::SCHEMA_NONE, $metadata, [], $tableInfos);
            $exporter->validate($context);
            $outputPaths[$format] = $path;
            $contexts[$format] = $context;
            $streamingExporters[$format] = $exporter;
        }

        $recordCount = array_sum(array_map(static fn (TableInfo $table): int => $table->recordCount, $tableInfos));
        $entityCounts = [];
        foreach ($tableInfos as $table) {
            $entityCounts['table '.$table->name] = $table->recordCount;
        }
        $warnings = $this->databaseAnonymizer->warnings($manager, $prepared->plan);
        $firstFormat = $formats[0];
        $firstPath = $outputPaths[$firstFormat];
        if (!$dryRun) {
            $this->profiled('full.export', function () use ($manager, $prepared, $tableInfos, $streamingExporters, $contexts, $progress): void {
                $this->fullTableStreamer?->stream(
                    $manager,
                    $prepared->plan,
                    $prepared->anonymization,
                    $tableInfos,
                    $streamingExporters,
                    $contexts,
                    1000,
                    $progress,
                );
            });
            $this->profiler?->addRows('full.export', $recordCount);
        }

        return new DumpResult($dump->name, $firstPath, $recordCount, $warnings, $entityCounts, $firstFormat, $outputPaths, $dryRun);
    }

    /** @return array<string, scalar|null> */
    private function fullExportMetadata(DumpConfig $dump, EntityManagerInterface $manager, AnonymizationConfig $anonymization): array
    {
        $connection = $manager->getConnection();
        $params = $connection->getParams();
        $params = isset($params['primary']) && is_array($params['primary']) ? $params['primary'] : $params;
        $database = $params['dbname'] ?? $params['path'] ?? null;
        if (($database === null || $database === '') && ($params['memory'] ?? false)) {
            $database = ':memory:';
        }
        if ($database === null || $database === '') {
            try {
                $database = $connection->getDatabase();
            } catch (\Throwable) {
                $database = null;
            }
        }
        $platform = $connection->getDatabasePlatform();
        $platformName = method_exists($platform, 'getName') ? $platform->getName() : $platform::class;
        $metadata = [
            'Dump' => $dump->name,
            'Entity Manager' => $dump->entityManager,
            'Database' => is_scalar($database) ? $database : null,
            'Host' => is_scalar($params['host'] ?? null) ? $params['host'] : null,
            'Port' => is_scalar($params['port'] ?? null) ? $params['port'] : null,
            'Driver' => is_scalar($params['driver'] ?? null) ? $params['driver'] : null,
            'Platform' => $platformName,
        ];
        if ($dump->options->header === DumpOptions::HEADER_RICH) {
            $version = class_exists(\Composer\InstalledVersions::class)
                ? (\Composer\InstalledVersions::getPrettyVersion('vagabit/subset-bundle')
                    ?? \Composer\InstalledVersions::getVersion('vagabit/subset-bundle')
                    ?? 'unknown')
                : 'unknown';
            $metadata += [
                'Generated At' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s\\Z'),
                'Bundle Version' => $version,
                'PHP Version' => PHP_VERSION,
                'Config Hash' => (new DumpConfigHasher())->hash($dump, $anonymization),
            ];
        }

        return $metadata;
    }

    public function collect(
        DumpConfig $dump,
        ?DumpProgressListenerInterface $progress = null,
        bool $anonymize = true,
        bool $countCutOffs = false,
        ?AnonymizationConfig $resolvedAnonymization = null,
    ): DumpGraph {
        $manager = $this->managerRegistry->getManager($dump->entityManager);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \RuntimeException(sprintf('Manager "%s" is not a Doctrine ORM entity manager.', $dump->entityManager));
        }

        $anonymization = $anonymize ? ($resolvedAnonymization ?? $this->effectiveAnonymization($dump)) : new AnonymizationConfig();

        $graph = $this->graphCollector->collect($manager, $dump, $progress, $anonymization, $countCutOffs);
        $this->unmappedTableCollector->collect($manager, $dump, $graph);

        return $graph;
    }

    private function profiled(string $phase, callable $operation): mixed
    {
        return $this->profiler === null ? $operation() : $this->profiler->measure($phase, $operation);
    }

    private function writeChangesReport(string $dump, IncrementalMode $mode, ChangeSet $changes, string $outputPath): void
    {
        if ($dump === '' || $dump === '.' || $dump === '..' || str_contains($dump, '/') || str_contains($dump, '\\') || str_contains($dump, "\0")) {
            throw new \InvalidArgumentException(sprintf('Invalid dump name "%s" for a changes report.', $dump));
        }

        $directory = dirname($outputPath);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Unable to create changes report directory "%s".', $directory));
        }
        $path = $directory.DIRECTORY_SEPARATOR.$dump.'.changes.json';
        $json = json_encode([
            'dump' => $dump,
            'mode' => $mode->value,
            'generated_at' => (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.uP'),
            'changes' => $changes,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        $temporaryPath = tempnam($directory, '.changes-');
        if ($temporaryPath === false) {
            throw new \RuntimeException(sprintf('Unable to create a temporary changes report in "%s".', $directory));
        }

        try {
            $written = file_put_contents($temporaryPath, $json, LOCK_EX);
            if ($written !== strlen($json)) {
                throw new \RuntimeException(sprintf('Unable to write the complete changes report "%s".', $temporaryPath));
            }
            if (!rename($temporaryPath, $path)) {
                throw new \RuntimeException(sprintf('Unable to atomically replace changes report "%s".', $path));
            }
        } finally {
            if (file_exists($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }

    public function summarize(DumpConfig $dump, ?DumpProgressListenerInterface $progress = null): DiscoveryReport
    {
        $graph = $this->collect($dump, $progress, false, true);
        $report = $graph->discoveryReport();
        if ($report === null) {
            throw new \LogicException('The collected graph does not contain a discovery report.');
        }

        $countsByEntity = $report->countsByEntity;
        foreach ($this->countEntities($graph) as $label => $count) {
            if (str_starts_with($label, 'table ')) {
                $countsByEntity[$label] = $count;
            }
        }
        ksort($countsByEntity);

        return new DiscoveryReport(
            $graph->count(),
            $report->maxDepthReached,
            $report->levels,
            $countsByEntity,
            $report->countsByDepth,
            $report->associations,
            $report->cutOffs,
        );
    }

    /**
     * Collects the dump graph without writing any file and returns its dependency cycles.
     *
     * @return list<list<string>>
     */
    public function findCycles(DumpConfig $dump, ?DumpProgressListenerInterface $progress = null): array
    {
        return $this->collect($dump, $progress)->findCycles();
    }

    /** @return array<string, int> */
    public function countEntities(DumpGraph $graph): array
    {
        $entities = [];
        $counts = [];
        foreach ($graph->records() as $record) {
            if (str_starts_with($record->key, 'join:')) {
                $label = 'join table '.$record->table;
                $counts[$label] = ($counts[$label] ?? 0) + 1;

                continue;
            }
            if (str_starts_with($record->key, 'table:')) {
                $label = 'table '.$record->table;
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

    /** @return list<string> */
    public function resolveFormats(DumpConfig $dump, string|array|null $format = null): array
    {
        $selected = $format ?? ($dump->formats !== [] ? $dump->formats : $this->defaultFormat);
        $formats = is_array($selected) ? $selected : [$selected];
        foreach ($formats as $selectedFormat) {
            if (!is_string($selectedFormat) || $selectedFormat === '') {
                throw new \InvalidArgumentException(sprintf('Dump "%s" export formats must be non-empty strings.', $dump->name));
            }
        }
        $formats = array_values(array_unique($formats));
        if ($formats === []) {
            throw new \InvalidArgumentException(sprintf('Dump "%s" must select at least one export format.', $dump->name));
        }

        foreach ($formats as $selectedFormat) {
            if (!isset($this->exporters[$selectedFormat])) {
                $availableFormats = array_keys($this->exporters);
                sort($availableFormats);
                throw new \InvalidArgumentException(sprintf(
                    'Unknown dump format "%s". Available formats: %s.',
                    $selectedFormat,
                    $availableFormats === [] ? '(none)' : implode(', ', $availableFormats),
                ));
            }
        }

        return $formats;
    }

    public function resolveFormat(DumpConfig $dump, ?string $format = null): string
    {
        return $this->resolveFormats($dump, $format)[0];
    }

    public function resolveOutputFile(DumpConfig $dump, ?string $outputDirectory = null, ?string $format = null): string
    {
        $exporter = $this->exporters[$this->resolveFormat($dump, $format)];
        if ($outputDirectory !== null) {
            return $exporter->getOutputPath($outputDirectory, $dump->name);
        }
        if ($dump->outputFile !== null) {
            return $dump->outputFile;
        }

        $directory = $dump->outputDirectory ?? $this->globalOutputDirectory;
        if ($directory === null || $directory === '') {
            throw new \InvalidArgumentException(sprintf('No output directory or file configured for dump "%s".', $dump->name));
        }

        return $exporter->getOutputPath($directory, $dump->name);
    }

    private function effectiveAnonymization(DumpConfig $dump, ?AnonymizationScope $scope = null): AnonymizationConfig
    {
        return $this->effectiveAnonymizationResolver->resolve($dump, $this->globalAnonymization, $scope) ?? new AnonymizationConfig();
    }
}