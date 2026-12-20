<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Vagabit\SubsetBundle\Config\DumpRegistry;
use Vagabit\SubsetBundle\FullDump\DatabaseAnonymizer;

#[AsCommand(name: 'vagabit:subset:anonymize-database', description: 'Anonymize a full database copy in place.')]
final class AnonymizeDatabaseCommand extends Command
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly DumpRegistry $dumpRegistry,
        private readonly DatabaseAnonymizer $databaseAnonymizer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('dump', InputArgument::OPTIONAL, 'Configured dump name whose anonymization profile should be used.')
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Target Doctrine entity manager or connection name.')
            ->addOption('copy-from', null, InputOption::VALUE_REQUIRED, 'Copy this source connection into the target before anonymizing.')
            ->addOption('profile', null, InputOption::VALUE_REQUIRED, 'Override the anonymization profile.')
            ->addOption('sql-only', null, InputOption::VALUE_OPTIONAL, 'Write only SQL-translatable rules, optionally to a file.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report row counts and SQL/PHP rules without changing data.')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows processed per PHP batch.', '1000')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Run without an interactive confirmation.')
            ->addOption('allow-plain', null, InputOption::VALUE_NONE, 'Allow an explicitly plain anonymization profile.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->hasOption('quiet') && $input->getOption('quiet')) {
            $output->setVerbosity(OutputInterface::VERBOSITY_QUIET);
        }

        $io = new SymfonyStyle($input, $output);
        try {
            $targetName = trim((string) $input->getOption('connection'));
            if ($targetName === '') {
                throw new \InvalidArgumentException('The --connection option is required.');
            }
            $batchSize = filter_var($input->getOption('batch-size'), FILTER_VALIDATE_INT);
            if (!is_int($batchSize) || $batchSize < 1) {
                throw new \InvalidArgumentException('The --batch-size option must be a positive integer.');
            }
            $dryRun = (bool) $input->getOption('dry-run');
            $sqlOnly = $input->getOption('sql-only');
            $sqlOnlyRequested = $input->hasParameterOption('--sql-only');
            if ($dryRun && $sqlOnlyRequested) {
                throw new \InvalidArgumentException('The --dry-run and --sql-only options cannot be used together.');
            }

            $copyFrom = $input->getOption('copy-from');
            $copyRequested = is_string($copyFrom) && $copyFrom !== '';
            $sourceName = $copyRequested ? $copyFrom : 'default';
            $target = $this->entityManagerFor($targetName);
            $source = $this->entityManagerFor($sourceName);
            $this->databaseAnonymizer->assertDifferentDatabases($source, $target);

            $dumpName = $input->getArgument('dump');
            $dump = is_string($dumpName) && $dumpName !== '' ? $this->dumpRegistry->get($dumpName) : null;
            $planningManager = $copyRequested ? $source : $target;
            $prepared = $this->databaseAnonymizer->prepare(
                $planningManager,
                $dump,
                $targetName,
                is_string($input->getOption('profile')) ? $input->getOption('profile') : null,
                (bool) $input->getOption('allow-plain'),
            );
            if (!$dryRun && !$sqlOnlyRequested
                && $prepared->dump->plain
                && !$prepared->dump->allowPlain) {
                throw new \InvalidArgumentException(sprintf(
                    'Plain full-database anonymization "%s" requires allow_plain: true in its configuration or --allow-plain.',
                    $prepared->dump->name,
                ));
            }

            if ($dryRun) {
                $this->databaseAnonymizer->dryRun($planningManager, $prepared, $output);

                return Command::SUCCESS;
            }
            if ($sqlOnlyRequested) {
                $this->writeSqlOnly($target, $prepared, is_string($sqlOnly) && $sqlOnly !== '' ? $sqlOnly : null, $output, $io);

                return Command::SUCCESS;
            }

            if (!$input->getOption('force')) {
                if (!$input->isInteractive()) {
                    throw new \InvalidArgumentException('Non-interactive anonymization requires --force.');
                }
                $question = $copyRequested
                    ? sprintf('Replace target connection "%s" with a copy from "%s" and anonymize it?', $targetName, $sourceName)
                    : sprintf('Anonymize every table in target connection "%s"?', $targetName);
                if (!$io->confirm($question, false)) {
                    $io->comment('Anonymization cancelled.');

                    return Command::SUCCESS;
                }
            }

            if ($copyRequested) {
                $output->writeln(sprintf('Copying source connection "%s" into target "%s".', $sourceName, $targetName));
                $this->databaseAnonymizer->copyDatabase($source, $target, $output);
            }
            $this->databaseAnonymizer->anonymize($target, $source, $prepared, $batchSize, $output);
            $io->success(sprintf('Anonymized full database on connection "%s".', $targetName));
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function entityManagerFor(string $name): EntityManagerInterface
    {
        try {
            $manager = $this->managerRegistry->getManager($name);
            if ($manager instanceof EntityManagerInterface) {
                return $manager;
            }
        } catch (\Throwable) {
        }

        $connection = $this->managerRegistry->getConnection($name);
        foreach ($this->managerRegistry->getManagers() as $manager) {
            if ($manager instanceof EntityManagerInterface && $manager->getConnection() === $connection) {
                return $manager;
            }
        }

        throw new \InvalidArgumentException(sprintf('No Doctrine ORM entity manager is configured for connection "%s".', $name));
    }

    private function writeSqlOnly(
        EntityManagerInterface $entityManager,
        \Vagabit\SubsetBundle\FullDump\PreparedFullDump $prepared,
        ?string $file,
        OutputInterface $output,
        SymfonyStyle $io,
    ): void {
        $script = $this->databaseAnonymizer->sqlScript($entityManager, $prepared);
        $containsSecret = false;
        foreach ($prepared->plan->tables as $table) {
            foreach ($table->sqlRules as $rule) {
                if ($rule->strategy === 'hmac') {
                    $containsSecret = true;
                    break 2;
                }
            }
        }
        if ($containsSecret) {
            $warning = 'The SQL script contains the HMAC secret; handle the output as sensitive data.';
            $script = '-- WARNING: '.$warning."\n".$script;
            if ($output instanceof ConsoleOutputInterface) {
                $output->getErrorOutput()->writeln('<comment>WARNING: '.$warning.'</comment>');
            } elseif ($file !== null) {
                $io->warning($warning);
            }
        }

        if ($file === null) {
            $output->write($script);

            return;
        }

        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Unable to create SQL script directory "%s".', $directory));
        }
        if (is_file($file)) {
            @chmod($file, 0600);
        }
        $previousUmask = umask(0077);
        try {
            $written = file_put_contents($file, $script, LOCK_EX);
        } finally {
            umask($previousUmask);
        }
        if ($written === false) {
            throw new \RuntimeException(sprintf('Unable to write SQL script to "%s".', $file));
        }
        if (!@chmod($file, 0600)) {
            throw new \RuntimeException(sprintf('Unable to restrict SQL script permissions for "%s".', $file));
        }
        $io->success(sprintf('Wrote SQL anonymization script to %s.', $file));
    }
}