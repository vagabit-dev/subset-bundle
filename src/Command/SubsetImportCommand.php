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
use Vagabit\SubsetBundle\Dumper\SubsetImporter;

#[AsCommand(name: 'vagabit:subset:import', description: 'Import a named SQL dump into its configured Doctrine connection.')]
final class SubsetImportCommand extends Command
{
    public function __construct(
        private readonly DumpRegistry $dumpRegistry,
        private readonly SubsetImporter $subsetImporter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('dump', InputArgument::REQUIRED, 'Configured dump name to import.')
            ->addOption('input-dir', null, InputOption::VALUE_REQUIRED, 'Override the directory containing the dump file.')
            ->addOption('disable-foreign-keys', null, InputOption::VALUE_NEGATABLE, 'Disable foreign-key checks during import.', true)
            ->addOption('force', null, InputOption::VALUE_NONE, 'Import without asking for confirmation.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->hasOption('quiet') && $input->getOption('quiet')) {
            $output->setVerbosity(OutputInterface::VERBOSITY_QUIET);
        }

        $io = new SymfonyStyle($input, $output);
        try {
            $dump = $this->dumpRegistry->get((string) $input->getArgument('dump'));
            if ($input->isInteractive() && !$input->getOption('force') && !$io->confirm(sprintf('Import dump "%s"?', $dump->name), false)) {
                $io->comment('Import cancelled.');

                return Command::SUCCESS;
            }

            $result = $this->subsetImporter->import(
                $dump,
                $input->getOption('input-dir') ?: null,
                (bool) $input->getOption('disable-foreign-keys'),
            );
            $io->success(sprintf('Imported %d statements for "%s" from %s.', $result->statementCount, $result->dump, $result->file));
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}