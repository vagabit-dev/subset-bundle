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
use Vagabit\SubsetBundle\Dumper\SubsetDumper;

#[AsCommand(name: 'vagabit:subset:dump', description: 'Export configured Doctrine entity selections and their dependencies as SQL.')]
final class SubsetDumpCommand extends Command
{
    public function __construct(
        private readonly DumpRegistry $dumpRegistry,
        private readonly SubsetDumper $subsetDumper,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('dumps', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Dump names (omit to run all configured dumps).')
            ->addOption('output-dir', null, InputOption::VALUE_REQUIRED, 'Override the output directory for this invocation.')
            ->addOption('list', null, InputOption::VALUE_NONE, 'List configured dumps without creating them.')
            ->addOption('check-cycles', null, InputOption::VALUE_NONE, 'Check the selected dumps for unresolvable non-nullable dependency cycles without writing any file.')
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

        try {
            $results = [];
            $schema = $input->getOption('schema')
                ? SubsetDumper::SCHEMA_FULL
                : ($input->getOption('involved-schema') ? SubsetDumper::SCHEMA_INVOLVED : null);
            foreach ($names as $name) {
                $dump = $this->dumpRegistry->get((string) $name);
                $io->text(sprintf('Creating dump "%s"...', $dump->name));
                $result = $this->subsetDumper->dump($dump, $input->getOption('output-dir') ?: null, new ConsoleProgressListener($output), $schema);
                $results[] = $result;
                $io->success(sprintf('Wrote %d records for "%s" to %s.', $result->recordCount, $result->dump, $result->file));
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
                    $io->text(sprintf('Dump "%s" written to %s.', $result->dump, $result->file));
                }
            }
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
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