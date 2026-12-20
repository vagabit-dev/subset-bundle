<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Vagabit\SubsetBundle\Config\AdHocDumpFactory;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpRegistry;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Dumper\DeleteResult;
use Vagabit\SubsetBundle\Dumper\DiscoveryReport;
use Vagabit\SubsetBundle\Dumper\SubsetDeleter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Incremental\ChangeSet;
use Vagabit\SubsetBundle\Incremental\ChangeStatus;
use Vagabit\SubsetBundle\Incremental\IncrementalMode;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;
use Vagabit\SubsetBundle\Selection\IdListParser;

#[AsCommand(name: 'vagabit:subset:dump', description: 'Export configured Doctrine entity selections and their dependencies.')]
final class SubsetDumpCommand extends Command
{
    public function __construct(
        private readonly DumpRegistry $dumpRegistry,
        private readonly SubsetDumper $subsetDumper,
        private readonly ?SubsetDeleter $subsetDeleter = null,
        private readonly ?AdHocDumpFactory $adHocDumpFactory = null,
        private readonly ?IdListParser $idListParser = null,
        private readonly ?SubsetProfiler $profiler = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('dumps', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Dump names (omit to run all configured dumps).')
            ->addOption('output-dir', null, InputOption::VALUE_REQUIRED, 'Override the output directory for this invocation.')
            ->addOption('format', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Override export formats (repeat the option or separate formats with commas).')
            ->addOption('full', null, InputOption::VALUE_NONE, 'Stream every table through the anonymizer instead of collecting subset roots.')
            ->addOption('allow-plain', null, InputOption::VALUE_NONE, 'Allow an explicitly plain dump to export data without anonymization.')
            ->addOption('header', null, InputOption::VALUE_REQUIRED, 'Override SQL header mode: "none", "simple" or "rich".')
            ->addOption('deterministic', null, InputOption::VALUE_NEGATABLE, 'Enable or disable canonical record ordering.')
            ->addOption('list', null, InputOption::VALUE_NONE, 'List configured dumps without creating them.')
            ->addOption('check-cycles', null, InputOption::VALUE_NONE, 'Check the selected dumps for unresolvable non-nullable dependency cycles without writing any file.')
            ->addOption('delete', null, InputOption::VALUE_NONE, 'Delete the selected subset instead of exporting it.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Collect the subset and report what would be changed without writing or deleting data.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Delete without asking for confirmation.')
            ->addOption('disable-foreign-keys', null, InputOption::VALUE_NONE, 'Disable foreign-key checks during deletion.')
            ->addOption('schema', null, InputOption::VALUE_NONE, 'Include the schema for all mapped tables.')
            ->addOption('involved-schema', null, InputOption::VALUE_NONE, 'Include the schema only for tables involved in the dump.')
            ->addOption('entity', null, InputOption::VALUE_REQUIRED, 'Select one entity class for this invocation.')
            ->addOption('ids', null, InputOption::VALUE_REQUIRED, 'Comma-separated IDs; use field=value;field=value for composite IDs.')
            ->addOption('autodiscovery', null, InputOption::VALUE_NONE, 'Enable reverse-reference autodiscovery for this invocation.')
            ->addOption('no-autodiscovery', null, InputOption::VALUE_NONE, 'Disable reverse-reference autodiscovery for this invocation.')
            ->addOption('autodiscovery-depth', null, InputOption::VALUE_REQUIRED, 'Set reverse discovery depth; use "null" or "unlimited" for no limit.')
            ->addOption('autodiscovery-exclude', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exclude entity classes from reverse discovery (repeat or comma-separate values).')
            ->addOption('summary', null, InputOption::VALUE_NONE, 'Collect and summarize the selected subset without writing files.')
            ->addOption('incremental', null, InputOption::VALUE_OPTIONAL, 'Export changes (new, changes, or report); without a value, defaults to changes.')
            ->addOption('no-manifest-update', null, InputOption::VALUE_NONE, 'Do not update incremental manifest state after this dump.')
            ->addOption('incremental-reset', null, InputOption::VALUE_NONE, 'Ignore the previous manifest and treat every current record as new.')
            ->addOption('profile', null, InputOption::VALUE_NONE, 'Report phase timings, SQL query counts, and memory usage.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->hasOption('quiet') && $input->getOption('quiet')) {
            $output->setVerbosity(OutputInterface::VERBOSITY_QUIET);
        }

        $io = new SymfonyStyle($input, $output);
        $profile = (bool) $input->getOption('profile');
        if ($profile && $this->profiler === null) {
            $io->error('Profiling is not configured.');

            return Command::FAILURE;
        }
        $this->profiler?->reset();
        if ($profile) {
            $this->profiler?->enable();
        } else {
            $this->profiler?->disable();
        }
        if ($input->getOption('schema') && $input->getOption('involved-schema')) {
            $io->error('Options "--schema" and "--involved-schema" cannot be used together.');

            return Command::FAILURE;
        }

        $delete = (bool) $input->getOption('delete');
        $entityClass = $input->getOption('entity');
        $idsOption = $input->getOption('ids');
        $argumentNames = $input->getArgument('dumps');
        $summary = (bool) $input->getOption('summary');
        $allowPlain = (bool) $input->getOption('allow-plain');
        $autodiscovery = (bool) $input->getOption('autodiscovery');
        $noAutodiscovery = (bool) $input->getOption('no-autodiscovery');
        $fullOption = (bool) $input->getOption('full');
        $incrementalValue = $input->getOption('incremental');
        $incrementalRequested = $input->hasParameterOption('--incremental') || ($incrementalValue !== null && $incrementalValue !== false);
        $incrementalMode = null;
        if ($incrementalRequested) {
            $mode = is_string($incrementalValue) && trim($incrementalValue) !== '' ? trim($incrementalValue) : 'changes';
            $incrementalMode = IncrementalMode::tryFrom($mode);
            if ($incrementalMode === null) {
                $io->error(sprintf('Invalid incremental mode "%s". Supported modes: changes, new, report.', $mode));

                return Command::FAILURE;
            }
        }
        $noManifestUpdate = (bool) $input->getOption('no-manifest-update');
        $incrementalReset = (bool) $input->getOption('incremental-reset');
        $list = (bool) $input->getOption('list');
        $checkCycles = (bool) $input->getOption('check-cycles');
        if (($input->getOption('disable-foreign-keys') && !$delete)
            || ($input->getOption('force') && !$delete)
            || ($input->getOption('header') !== null && ($delete || $summary || $list || $checkCycles))
            || ($input->getOption('deterministic') !== null && ($delete || $summary || $list || $checkCycles))
            || ($delete && ($input->getOption('output-dir') || $input->getOption('format') !== [] || $input->getOption('schema') || $input->getOption('involved-schema') || $input->getOption('check-cycles')))
            || ($fullOption && ($delete || $summary || $checkCycles || $list || $incrementalRequested || $noManifestUpdate || $incrementalReset || $entityClass !== null || $idsOption !== null || $autodiscovery || $noAutodiscovery || $input->getOption('autodiscovery-depth') !== null || $input->getOption('autodiscovery-exclude') !== [] || $input->getOption('schema') || $input->getOption('involved-schema')))
            || (!$delete && $input->getOption('check-cycles') && $input->getOption('dry-run'))
            || ($incrementalRequested && ($delete || $summary || $checkCycles || $list))
            || ($incrementalReset && !$incrementalRequested)
            || ($delete && ($noManifestUpdate || $incrementalReset))
            || ($checkCycles && ($noManifestUpdate || $incrementalReset))
            || ($list && ($delete || $input->getOption('dry-run') || $input->getOption('force') || $input->getOption('disable-foreign-keys') || $entityClass !== null || $idsOption !== null || $autodiscovery || $noAutodiscovery || $input->getOption('autodiscovery-depth') !== null || $input->getOption('autodiscovery-exclude') !== [] || $incrementalRequested || $noManifestUpdate || $incrementalReset))
            || ($idsOption !== null && $entityClass === null)
            || ($entityClass !== null && $idsOption === null)
            || ($entityClass !== null && count($argumentNames) > 1)
            || ($autodiscovery && $noAutodiscovery)
            || ($summary && ($delete || $input->getOption('dry-run') || $input->getOption('format') !== [] || $input->getOption('output-dir') !== null || $input->getOption('schema') || $input->getOption('involved-schema') || $checkCycles || $list || $incrementalRequested || $noManifestUpdate || $incrementalReset))) {
            $io->error('The selected options cannot be used together.');

            return Command::FAILURE;
        }

        $all = $this->dumpRegistry->all();
        if ($list) {
            if ($all === []) {
                $io->comment('No subset dumps are configured.');
            } else {
                $io->listing(array_keys($all));
            }

            return Command::SUCCESS;
        }

        $dumps = [];
        try {
            if ($entityClass !== null) {
                if (!is_string($entityClass) || trim($entityClass) === '') {
                    throw new \InvalidArgumentException('The --entity option must contain a non-empty class name.');
                }
                if ($this->adHocDumpFactory === null || $this->idListParser === null) {
                    throw new \RuntimeException('Ad-hoc entity selection is not configured.');
                }
                $ids = $this->idListParser->parse((string) $idsOption);
                $base = $argumentNames === [] ? null : $this->dumpRegistry->get((string) $argumentNames[0]);
                $dumps[] = $this->adHocDumpFactory->create($entityClass, $ids, $base);
            } else {
                $names = $argumentNames === [] ? array_keys($all) : $argumentNames;
                if ($names === [] && $fullOption) {
                    $dumps = [new DumpConfig('full-database', 'default', options: new DumpOptions(full: true))];
                } elseif ($names === []) {
                    $io->error('No subset dumps are configured.');

                    return Command::FAILURE;
                } else {
                    foreach ($names as $name) {
                        $dumps[] = $this->dumpRegistry->get((string) $name);
                    }
                }
            }

            $depthOption = $input->getOption('autodiscovery-depth');
            $depthSet = $depthOption !== null;
            $depth = $depthSet ? $this->parseAutodiscoveryDepth((string) $depthOption) : null;
            $excludeOption = $input->getOption('autodiscovery-exclude');
            $exclude = $excludeOption === [] ? null : $this->parseAutodiscoveryExclude($excludeOption);
            $enabled = $autodiscovery ? true : ($noAutodiscovery ? false : null);
            if ($enabled !== null || $depthSet || $exclude !== null) {
                if ($this->adHocDumpFactory === null) {
                    throw new \RuntimeException('Autodiscovery command overrides are not configured.');
                }
                foreach ($dumps as $index => $dump) {
                    $dumps[$index] = $this->adHocDumpFactory->applyOverrides($dump, $enabled, $depth, $depthSet, $exclude);
                }
            }
            $header = $input->getOption('header');
            if ($header !== null) {
                if (!is_string($header)) {
                    throw new \InvalidArgumentException('The --header option must be "none", "simple", or "rich".');
                }
                foreach ($dumps as $index => $dump) {
                    $dumps[$index] = $dump->withHeader($header);
                }
            }
            $deterministicOrder = $input->getOption('deterministic');
            if ($deterministicOrder !== null) {
                foreach ($dumps as $index => $dump) {
                    $dumps[$index] = $dump->withDeterministicOrder($deterministicOrder);
                }
            }
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        foreach ($dumps as $dump) {
            if (($fullOption || $dump->options->full)
                && ($delete || $summary || $checkCycles || $incrementalRequested || $noManifestUpdate || $incrementalReset
                    || $entityClass !== null || $idsOption !== null || $autodiscovery || $noAutodiscovery
                    || $input->getOption('autodiscovery-depth') !== null || $input->getOption('autodiscovery-exclude') !== []
                    || $input->getOption('schema') || $input->getOption('involved-schema')
                    || $dump->options->unmappedTablesExclude !== [] || $dump->incrementalDefaultMode !== null)) {
                $io->error('Full database exports cannot be combined with roots, schema output, deletion, summary, or incremental options.');

                return Command::FAILURE;
            }
        }

        if ($checkCycles) {
            $status = $this->checkCycles($io, $dumps);
            if ($profile && !$output->isQuiet()) {
                $this->renderProfile($io);
            }

            return $status;
        }

        if ($delete && !$input->getOption('dry-run') && !$input->getOption('force') && !$input->isInteractive()) {
            $io->error('Deletion requires interactive confirmation; use --force to skip confirmation.');

            return Command::FAILURE;
        }

        try {
            $results = [];
            $formats = $this->requestedFormats($input->getOption('format'));
            $schema = $input->getOption('schema')
                ? SubsetDumper::SCHEMA_FULL
                : ($input->getOption('involved-schema') ? SubsetDumper::SCHEMA_INVOLVED : null);
            foreach ($dumps as $dump) {
                $fullDump = $fullOption || $dump->options->full;
                if ($summary) {
                    $io->text(sprintf('Summarizing subset "%s"...', $dump->name));
                    $report = $this->subsetDumper->summarize($dump, new ConsoleProgressListener($output));
                    $this->renderSummary($io, $dump, $report);

                    continue;
                }
                if ($delete) {
                    if ($input->isInteractive() && !$input->getOption('dry-run') && !$input->getOption('force')
                        && !$io->confirm(sprintf('Delete subset "%s"? This cannot be undone.', $dump->name), false)) {
                        $io->comment(sprintf('Deletion of "%s" cancelled.', $dump->name));

                        continue;
                    }
                    if ($this->subsetDeleter === null) {
                        throw new \RuntimeException('Subset deletion is not configured.');
                    }

                    $io->text(sprintf($input->getOption('dry-run') ? 'Checking subset "%s" for deletion...' : 'Deleting subset "%s"...', $dump->name));
                    $result = $this->subsetDeleter->delete(
                        $dump,
                        (bool) $input->getOption('dry-run'),
                        new ConsoleProgressListener($output),
                        (bool) $input->getOption('disable-foreign-keys'),
                    );
                    $results[] = $result;
                    $message = $result->dryRun
                        ? sprintf('Dry run: would delete %d rows (%d records) for "%s".', $result->deletedRows, $result->recordCount, $result->dump)
                        : sprintf('Deleted %d rows for "%s".', $result->deletedRows, $result->dump);
                    $io->success($message);
                    foreach ($result->warnings as $warning) {
                        $io->warning($warning);
                    }

                    continue;
                }

                $mode = $fullDump ? null : ($incrementalMode ?? ($dump->incrementalDefaultMode === null ? null : IncrementalMode::from($dump->incrementalDefaultMode)));
                $willExport = !$input->getOption('dry-run') && $mode !== IncrementalMode::Report;
                if ($dump->plain && $willExport) {
                    if (!$dump->allowPlain && !$allowPlain) {
                        throw new \InvalidArgumentException(sprintf(
                            'Plain dump "%s" requires allow_plain: true in its configuration or the --allow-plain option.',
                            $dump->name,
                        ));
                    }
                    $io->warning(sprintf('Dump "%s" is configured for plain export; its data will be written in clear.', $dump->name));
                }
                if ($mode === null) {
                    $io->text(sprintf('Creating dump "%s"...', $dump->name));
                } else {
                    $io->text(sprintf('Analyzing dump "%s" in %s mode...', $dump->name, $mode->value));
                }
                $result = $this->subsetDumper->dump(
                    $dump,
                    $input->getOption('output-dir') ?: null,
                    new ConsoleProgressListener($output),
                    $schema,
                    $formats,
                    (bool) $input->getOption('dry-run'),
                    $mode,
                    !$noManifestUpdate,
                    $incrementalReset,
                    $allowPlain,
                    $fullDump,
                );
                $results[] = $result;
                $message = $result->changes !== null && $mode === IncrementalMode::Report
                    ? sprintf('Reported changes for "%s"; no delta dump was written.', $result->dump)
                    : ($result->dryRun
                        ? sprintf('Dry run: collected %d records for "%s"; no export dump was written.', $result->recordCount, $result->dump)
                        : sprintf('Wrote %d records for "%s" to %s.', $result->recordCount, $result->dump, $this->formatOutputs($result->outputs)));
                $io->success($message);
                foreach ($result->warnings as $warning) {
                    $io->warning($warning);
                }
                if ($result->changes !== null) {
                    $this->renderChanges($io, $result->dump, $result->changes, $output);
                }
            }

            if (!$summary && !$output->isQuiet()) {
                $summaryRows = [];
                foreach ($results as $result) {
                    if ($result->entityCounts === []) {
                        $summaryRows[] = [$result->dump, 'No entities', 0];

                        continue;
                    }
                    foreach ($result->entityCounts as $entity => $count) {
                        $summaryRows[] = [$result->dump, $entity, $count];
                    }
                }

                $io->section('Summary');
                $io->table(['Dump', 'Entity', 'Count'], $summaryRows);
                foreach ($results as $result) {
                    if ($result instanceof DeleteResult) {
                        if (!$result->dryRun) {
                            $io->text(sprintf('Subset "%s" deleted (%d rows).', $result->dump, $result->deletedRows));
                        }

                        continue;
                    }
                    if ($result->changes !== null) {
                        continue;
                    }
                    if (!$result->dryRun) {
                        $io->text(sprintf('Dump "%s" written to %s.', $result->dump, $this->formatOutputs($result->outputs)));
                    }
                }
            }
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if ($profile && !$output->isQuiet()) {
            $this->renderProfile($io);
        }

        return Command::SUCCESS;
    }

    private function renderProfile(SymfonyStyle $io): void
    {
        $report = $this->profiler?->report();
        if ($report === null) {
            return;
        }

        $rows = [];
        foreach ($report['phases'] as $phase => $metrics) {
            $rows[] = [
                $phase,
                $metrics['calls'],
                $metrics['rows'],
                number_format($metrics['time_ms'], 2),
                $metrics['queries'],
                $this->formatBytes($metrics['memory_bytes']),
            ];
        }

        $io->section('Profile');
        $io->table(['Phase', 'Calls', 'Rows', 'Time (ms)', 'Queries', 'Memory Δ'], $rows);
        $io->text(sprintf(
            'Total queries: %d | Peak memory: %s',
            $report['total_queries'],
            $this->formatBytes($report['peak_memory_bytes']),
        ));
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $size = (float) $bytes;
        foreach ($units as $unit) {
            if (abs($size) < 1024 || $unit === 'GB') {
                return sprintf('%s %s', number_format($size, 2), $unit);
            }
            $size /= 1024;
        }

        return sprintf('%s GB', number_format($size, 2));
    }

    /** @param list<string> $formats */
    private function requestedFormats(array $formats): ?array
    {
        if ($formats === []) {
            return null;
        }

        $selected = [];
        foreach ($formats as $format) {
            foreach (explode(',', $format) as $item) {
                $item = trim($item);
                if ($item === '') {
                    throw new \InvalidArgumentException('The --format option must contain non-empty format names.');
                }
                $selected[] = $item;
            }
        }

        return array_values(array_unique($selected));
    }

    /** @param array<string, string> $outputs */
    private function formatOutputs(array $outputs): string
    {
        $formatted = [];
        foreach ($outputs as $format => $path) {
            $formatted[] = sprintf('%s: %s', $format, $path);
        }

        return implode(', ', $formatted);
    }

    private function parseAutodiscoveryDepth(string $value): ?int
    {
        $value = trim($value);
        if (in_array(strtolower($value), ['null', 'unlimited'], true)) {
            return null;
        }

        if (!preg_match('/^[1-9][0-9]*$/D', $value)) {
            throw new \InvalidArgumentException('The --autodiscovery-depth option must be a positive integer or "null".');
        }
        $depth = filter_var($value, FILTER_VALIDATE_INT);
        if ($depth === false) {
            throw new \InvalidArgumentException('The --autodiscovery-depth value is outside the supported integer range.');
        }

        return $depth;
    }

    /** @param list<string> $values @return list<string> */
    private function parseAutodiscoveryExclude(array $values): array
    {
        $classes = [];
        foreach ($values as $value) {
            foreach (explode(',', $value) as $class) {
                $class = trim($class);
                if ($class === '') {
                    throw new \InvalidArgumentException('The --autodiscovery-exclude option must contain non-empty class names.');
                }
                $classes[] = $class;
            }
        }

        return array_values(array_unique($classes));
    }

    private function renderSummary(SymfonyStyle $io, DumpConfig $dump, DiscoveryReport $report): void
    {
        $io->section(sprintf('Summary: %s', $dump->name));
        $entityRows = [];
        foreach ($report->countsByEntity as $entity => $count) {
            $entityRows[] = [$entity, $count];
        }
        $io->table(['Entity / table', 'Count'], $entityRows);

        $depthRows = [];
        foreach ($report->countsByDepth as $depth => $counts) {
            foreach ($counts as $entity => $count) {
                $depthRows[] = [$depth, $entity, $count];
            }
        }
        $io->table(['Reverse depth', 'Entity', 'Count'], $depthRows);

        $associationRows = array_map(
            static fn (array $association): array => [
                sprintf('%s::%s → %s', $association['class'], $association['field'], $association['target']),
                $association['rows'],
                $association['nullable'] ? 'Yes' : 'No',
            ],
            $report->associations,
        );
        $io->table(['Discovered association (Class::field → Target)', 'Rows', 'Nullable'], $associationRows);

        $cutOffRows = array_map(
            static fn (array $cutOff): array => [
                sprintf('%s::%s → %s', $cutOff['class'], $cutOff['field'], $cutOff['target']),
                $cutOff['rows'],
                $cutOff['nullable'] ? 'Yes' : 'No',
            ],
            $report->cutOffs,
        );
        $io->section('Cut off at depth limit');
        if ($cutOffRows === []) {
            $io->text('None.');
        } else {
            $io->table(['Association', 'Rows', 'Nullable'], $cutOffRows);
        }
        $io->text(sprintf(
            'Total records: %d; maximum reverse depth reached: %d; BFS levels: %d.',
            $report->recordCount,
            $report->maxDepthReached,
            $report->levels,
        ));
    }

    private function renderChanges(SymfonyStyle $io, string $dump, ChangeSet $changes, OutputInterface $output): void
    {
        $io->section(sprintf('Changes: %s', $dump));
        $rows = [];
        foreach ($changes->countsByEntity as $entity => $counts) {
            $rows[] = [
                $entity,
                $counts[ChangeStatus::New->value],
                $counts[ChangeStatus::Modified->value],
                $counts[ChangeStatus::Unchanged->value],
                $counts[ChangeStatus::Gone->value],
            ];
        }
        $io->table(['Entity / table', 'New', 'Modified', 'Unchanged', 'Gone'], $rows);

        if (!$output->isVerbose()) {
            return;
        }

        foreach ($changes->keysByEntity as $entity => $keysByStatus) {
            foreach (ChangeStatus::cases() as $status) {
                $keys = $keysByStatus[$status->value];
                if ($keys !== []) {
                    $io->text(sprintf('%s %s: %s', ucfirst($status->value), $entity, implode(', ', $keys)));
                }
            }
        }
    }

    /** @param list<DumpConfig> $dumps */
    private function checkCycles(SymfonyStyle $io, array $dumps): int
    {
        $found = false;
        try {
            foreach ($dumps as $dump) {
                $cycles = $this->subsetDumper->findCycles($dump);
                if ($cycles === []) {
                    $io->success(sprintf('No dependency cycles found in dump "%s".', $dump->name));

                    continue;
                }

                $found = true;
                $io->warning(sprintf('Dump "%s" contains %d dependency cycle(s).', $dump->name, count($cycles)));
                foreach ($cycles as $i => $cycle) {
                    $io->section(sprintf('Cycle %d (%d records)', $i + 1, count($cycle)));
                    $io->text(sprintf('%s -> %s', implode(' -> ', $cycle), $cycle[0]));
                    foreach ($cycle as $j => $key) {
                        $io->text(sprintf('  "%s" depends on "%s"', $key, $cycle[($j + 1) % count($cycle)]));
                    }
                }
            }
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        return $found ? Command::FAILURE : Command::SUCCESS;
    }
}