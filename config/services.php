<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Vagabit\SubsetBundle\Anonymization\Anonymizer;
use Vagabit\SubsetBundle\Anonymization\FieldAnonymizerInterface;
use Vagabit\SubsetBundle\Anonymization\Profile\EffectiveAnonymizationResolver;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileCompiler;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\Anonymization\Scan\ProfileFileLocator;
use Vagabit\SubsetBundle\Anonymization\Scan\PendingMerger;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopeResolver;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidator;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\GithubReportRenderer;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\JsonReportRenderer;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\TextReportRenderer;
use Vagabit\SubsetBundle\Config\AdHocDumpFactory;
use Vagabit\SubsetBundle\Config\DumpProviderInterface;
use Vagabit\SubsetBundle\Config\DumpRegistry;
use Vagabit\SubsetBundle\Command\AnonymizeDatabaseCommand;
use Vagabit\SubsetBundle\Command\AnonymizationScanCommand;
use Vagabit\SubsetBundle\Command\SubsetImportCommand;
use Vagabit\SubsetBundle\Command\SubsetDumpCommand;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\BatchedRowFetcher;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\SubsetDeleter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Dumper\UnmappedTableCollector;
use Vagabit\SubsetBundle\Dumper\SubsetImporter;
use Vagabit\SubsetBundle\Dumper\SchemaWriter;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Exporter\CsvDumpExporter;
use Vagabit\SubsetBundle\Exporter\DumpExporterInterface;
use Vagabit\SubsetBundle\Exporter\SqlDumpExporter;
use Vagabit\SubsetBundle\FullDump\DatabaseAnonymizer;
use Vagabit\SubsetBundle\FullDump\FullTableStreamer;
use Vagabit\SubsetBundle\FullDump\FullDumpPlan;
use Vagabit\SubsetBundle\FullDump\PreparedFullDump;
use Vagabit\SubsetBundle\FullDump\TablePlan;
use Vagabit\SubsetBundle\FullDump\Copy\MysqlCopier;
use Vagabit\SubsetBundle\FullDump\Copy\PostgresCopier;
use Vagabit\SubsetBundle\FullDump\Copy\ProcessRunnerInterface;
use Vagabit\SubsetBundle\FullDump\Copy\SqliteCopier;
use Vagabit\SubsetBundle\FullDump\Copy\SymfonyProcessRunner;
use Vagabit\SubsetBundle\Incremental\JsonFileManifestStore;
use Vagabit\SubsetBundle\Incremental\IncrementalPlanner;
use Vagabit\SubsetBundle\Incremental\ManifestStoreInterface;
use Vagabit\SubsetBundle\Profiling\QueryCountingMiddleware;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;
use Vagabit\SubsetBundle\Selection\IdFileReader;
use Vagabit\SubsetBundle\Selection\IdListParser;
use Vagabit\SubsetBundle\Selection\IdResolver;
use Vagabit\SubsetBundle\Selection\IdSelectorInterface;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_locator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Vagabit\\SubsetBundle\\', '../src/')
        ->exclude('../src/{VagabitSubsetBundle.php,Anonymization/AnonymizationConfig.php,Anonymization/AnonymizationContext.php,Anonymization/FieldAnonymizerInterface.php,Anonymization/FieldRule.php,Anonymization/Profile/AnonymizationProfile.php,Anonymization/Profile/EntityProfile.php,Anonymization/Profile/FieldClassification.php,Anonymization/Profile/ProfileField.php,Anonymization/Profile/TableProfile.php,Config/DumpOptions.php,Config/EntitySelection.php,Config/TableSelection.php,Config/DumpConfig.php,Config/DumpProviderInterface.php,Config/DumpRegistry.php,Command/ConsoleProgressListener.php,DependencyInjection,Exception,Exporter/DumpExporterInterface.php,Exporter/StreamingDumpExporterInterface.php,Exporter/ExportContext.php,FullDump/FullDumpPlan.php,FullDump/TablePlan.php,FullDump/PreparedFullDump.php,FullDump/Copy/DatabaseCopierInterface.php,FullDump/Copy/ProcessRunnerInterface.php,Dumper/DeleteResult.php,Dumper/MaxRecordsGuard.php}');

    $services->set(ProfileRegistry::class)
        ->arg('$profiles', '%vagabit_subset.anonymization_profiles%');
    $services->set(ProfileCompiler::class);
    $services->set(EffectiveAnonymizationResolver::class)
        ->arg('$profiles', service(ProfileRegistry::class))
        ->arg('$compiler', service(ProfileCompiler::class));
    $services->set(MappingAccessor::class);
    $services->set(ScopeResolver::class);
    $services->set(ProfileValidator::class)
        ->arg('$profiles', service(ProfileRegistry::class));
    $services->set(TextReportRenderer::class);
    $services->set(JsonReportRenderer::class);
    $services->set(GithubReportRenderer::class);
    $services->set(ProfileFileLocator::class)
        ->arg('$configDirectory', '%vagabit_subset.config_dir%')
        ->arg('$projectDirectory', '%kernel.project_dir%');
    $services->set(PendingMerger::class);
    $services->set(AnonymizationScanCommand::class)
        ->arg('$configDirectory', '%vagabit_subset.config_dir%')
        ->arg('$configDirectoryEnabled', '%vagabit_subset.config_dir_enabled%');
    $services->set(SubsetProfiler::class);
    $services->set(QueryCountingMiddleware::class)->tag('doctrine.middleware');
    $services->set(IdFileReader::class);
    $services->set(IdListParser::class);
    $services->set(IdResolver::class)
        ->arg('$selectorServices', tagged_locator(IdSelectorInterface::class));
    $services->set(BatchedRowFetcher::class);
    $services->set(UnmappedTableCollector::class)
        ->arg('$idFileReader', service(IdFileReader::class))
        ->arg('$rowFetcher', service(BatchedRowFetcher::class))
        ->arg('$profiler', service(SubsetProfiler::class));
    $services->set(AdHocDumpFactory::class)
        ->arg('$globalOptions', '%vagabit_subset.options%')
        ->arg('$globalAnonymization', '%vagabit_subset.anonymization%')
        ->arg('$globalOutputDirectory', '%vagabit_subset.output_dir%')
        ->arg('$defaultFormat', '%vagabit_subset.format%');
    $services->set(GraphCollector::class)
        ->arg('$batchedRowFetcher', service(BatchedRowFetcher::class))
        ->arg('$logger', service('logger')->ignoreOnInvalid())
        ->arg('$profiler', service(SubsetProfiler::class));
    $services->set(Anonymizer::class)
        ->arg('$logger', service('logger')->ignoreOnInvalid())
        ->arg('$customAnonymizers', tagged_locator(FieldAnonymizerInterface::class));
    $services->set(SqlWriter::class);
    $services->set(SchemaWriter::class);
    $services->set(SqlDumpExporter::class);
    $services->set(CsvDumpExporter::class)
        ->arg('$nullValue', '%vagabit_subset.csv_null_value%');
    $services->set(JsonFileManifestStore::class)
        ->arg('$directory', '%vagabit_subset.incremental.manifest_dir%');
    $services->alias(ManifestStoreInterface::class, JsonFileManifestStore::class);
    $services->set(SubsetDumper::class)
        ->arg('$effectiveAnonymizationResolver', service(EffectiveAnonymizationResolver::class))
        ->arg('$scopeResolver', service(ScopeResolver::class))
        ->arg('$profileValidator', service(ProfileValidator::class))
        ->arg('$reportRenderer', service(TextReportRenderer::class))
        ->arg('$configDirectory', '%vagabit_subset.config_dir%')
        ->arg('$unmappedTableCollector', service(UnmappedTableCollector::class))
        ->arg('$globalOutputDirectory', '%vagabit_subset.output_dir%')
        ->arg('$logger', service('logger')->ignoreOnInvalid())
        ->arg('$globalAnonymization', '%vagabit_subset.anonymization%')
        ->arg('$exporters', tagged_iterator(DumpExporterInterface::class))
        ->arg('$defaultFormat', '%vagabit_subset.format%')
        ->arg('$profiler', service(SubsetProfiler::class))
        ->arg('$manifestStore', service(ManifestStoreInterface::class))
        ->arg('$incrementalPlanner', service(IncrementalPlanner::class))
        ->arg('$databaseAnonymizer', service(DatabaseAnonymizer::class))
        ->arg('$fullTableStreamer', service(FullTableStreamer::class))
        ->arg('$incrementalEnabled', '%vagabit_subset.incremental.enabled%');
    $services->set(SubsetDeleter::class)
        ->arg('$profiler', service(SubsetProfiler::class));
    $services->set(DumpRegistry::class)
        ->arg('$dumps', '%vagabit_subset.dumps%')
        ->arg('$providers', tagged_iterator(DumpProviderInterface::class));
    $services->set(SubsetDumpCommand::class)
        ->arg('$adHocDumpFactory', service(AdHocDumpFactory::class))
        ->arg('$idListParser', service(IdListParser::class))
        ->arg('$profiler', service(SubsetProfiler::class))
        ->tag('console.command');
    $services->set(SubsetImporter::class)
        ->arg('$profiler', service(SubsetProfiler::class));
    $services->set(SubsetImportCommand::class)
        ->tag('console.command');
    $services->set(DatabaseAnonymizer::class)
        ->arg('$globalAnonymization', '%vagabit_subset.anonymization%')
        ->arg('$configDirectory', '%vagabit_subset.config_dir%')
        ->arg('$databaseCopiers', tagged_iterator('vagabit_subset.database_copier'));
    $services->set(SymfonyProcessRunner::class);
    $services->alias(ProcessRunnerInterface::class, SymfonyProcessRunner::class);
    $services->set(PostgresCopier::class)
        ->tag('vagabit_subset.database_copier');
    $services->set(MysqlCopier::class)
        ->tag('vagabit_subset.database_copier');
    $services->set(SqliteCopier::class)
        ->tag('vagabit_subset.database_copier');
    $services->set(AnonymizeDatabaseCommand::class)
        ->tag('console.command');
};