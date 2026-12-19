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
use Vagabit\SubsetBundle\Config\DumpRegistry;
use Vagabit\SubsetBundle\Dumper\DeleteResult;
use Vagabit\SubsetBundle\Dumper\SubsetDeleter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;

#[AsCommand(name: 'vagabit:subset:dump', description: 'Export configured Doctrine entity selections and their dependencies.')]
final class SubsetDumpCommand extends Command
{
    public function __construct(
        private readonly DumpRegistry $dumpRegistry,
        private readonly SubsetDumper $subsetDumper,
        private readonly ?SubsetDeleter $subsetDeleter = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('dumps', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Dump names (omit to run all configured dumps).')
            ->addOption('output-dir', null, InputOption::VALUE_REQUIRED, 'Override the output directory for this invocation.')
            ->addOption('format', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Override export formats (repeat the option or separate formats with commas).')
            ->addOption('list', null, InputOption::VALUE_NONE, 'List configured dumps without creating them.')
            ->addOption('check-cycles', null, InputOption::VALUE_NONE, 'Check the selected dumps for unresolvable non-nullable dependency cycles without writing any file.')
            ->addOption('delete', null, InputOption::VALUE_NONE, 'Delete the selected subset instead of exporting it.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Collect the subset and report what would be changed without writing or deleting data.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Delete without asking for confirmation.')
            ->addOption('disable-foreign-keys', null, InputOption::VALUE_NONE, 'Disable foreign-key checks during deletion.')
            ->addOption('schema', null, InputOption::VALUE_NONE, 'Include the schema for all mapped tables.')
            ->addOption('involved-schema', null, InputOption::VALUE_NONE, 'Include the schema only for tables involved in the dump.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->hasOption('quiet') && $input->getOption('quiet')) {
            $output->setVerbosity(OutputInterface::VERBOSITY_QUIET);
        }

        $io = new SymfonyStyle($input, $output);
        if ($input->getOption('schema') && $input->getOption('involved-schema')) {
            $io->error('Options "--schema" and "--involved-schema" cannot be used together.');

            return Command::FAILURE;
        }

        $delete = (bool) $input->getOption('delete');
        if (($input->getOption('disable-foreign-keys') && !$delete)
            || ($input->getOption('force') && !$delete)
            || ($delete && ($input->getOption('output-dir') || $input->getOption('format') !== [] || $input->getOption('schema') || $input->getOption('involved-schema') || $input->getOption('check-cycles')))
            || (!$delete && $input->getOption('check-cycles') && $input->getOption('dry-run'))
            || ($input->getOption('list') && ($delete || $input->getOption('dry-run') || $input->getOption('force') || $input->getOption('disable-foreign-keys')))) {
            $io->error('The selected options cannot be used together.');

            return Command::FAILURE;
        }

        $all = $this->dumpRegistry->all();
        if ($input->getOption('list')) {
            if ($all === []) {
                $io->comment('No subset dumps are configured.');
            } else {
                $io->listing(array_keys($all));
            }

            return Command::SUCCESS;
        }

        $names = $input->getArgument('dumps');
        if ($names === []) {
            $names = array_keys($all);
        }
        if ($names === []) {
            $io->error('No subset dumps are configured.');

            return Command::FAILURE;
        }

        if ($input->getOption('check-cycles')) {
            return $this->checkCycles($io, $names);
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
            foreach ($names as $name) {
                $dump = $this->dumpRegistry->get((string) $name);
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

                $io->text(sprintf('Creating dump "%s"...', $dump->name));
                $result = $input->getOption('dry-run')
                    ? $this->subsetDumper->dump($dump, $input->getOption('output-dir') ?: null, new ConsoleProgressListener($output), $schema, $formats, true)
                    : $this->subsetDumper->dump($dump, $input->getOption('output-dir') ?: null, new ConsoleProgressListener($output), $schema, $formats);
                $results[] = $result;
                $message = $result->dryRun
                    ? sprintf('Dry run: collected %d records for "%s"; no files were written.', $result->recordCount, $result->dump)
                    : sprintf('Wrote %d records for "%s" to %s.', $result->recordCount, $result->dump, $this->formatOutputs($result->outputs));
                $io->success($message);
                foreach ($result->warnings as $warning) {
                    $io->warning($warning);
                }
            }

            if (!$output->isQuiet()) {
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
                    if (!$result->dryRun) {
                        $io->text(sprintf('Dump "%s" written to %s.', $result->dump, $this->formatOutputs($result->outputs)));
                    }
                }
            }
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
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

    /** @param list<string> $names */
    private function checkCycles(SymfonyStyle $io, array $names): int
    {
        $found = false;
        try {
            foreach ($names as $name) {
                $dump = $this->dumpRegistry->get((string) $name);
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