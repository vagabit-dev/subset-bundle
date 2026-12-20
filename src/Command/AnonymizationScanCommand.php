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
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Yaml;
use Vagabit\SubsetBundle\Anonymization\Profile\AnonymizationProfile;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\Anonymization\Scan\PendingMerger;
use Vagabit\SubsetBundle\Anonymization\Scan\PendingMergeResult;
use Vagabit\SubsetBundle\Anonymization\Scan\ProfileWriter;
use Vagabit\SubsetBundle\Anonymization\Scope\AnonymizationScope;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopeResolver;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidator;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\GithubReportRenderer;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\JsonReportRenderer;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\TextReportRenderer;
use Vagabit\SubsetBundle\Anonymization\Validation\ValidationIssue;
use Vagabit\SubsetBundle\Anonymization\Validation\ValidationReport;
use Vagabit\SubsetBundle\Config\DumpRegistry;

#[AsCommand(name: 'vagabit:subset:anonymization:scan', description: 'Scan and maintain anonymization profiles.')]
final class AnonymizationScanCommand extends Command
{
    public function __construct(
        private readonly DumpRegistry $dumps,
        private readonly ManagerRegistry $managerRegistry,
        private readonly ProfileRegistry $profiles,
        private readonly ScopeResolver $scopeResolver,
        private readonly ProfileValidator $profileValidator,
        private readonly ProfileWriter $profileWriter,
        private readonly PendingMerger $pendingMerger,
        private readonly TextReportRenderer $textRenderer,
        private readonly JsonReportRenderer $jsonRenderer,
        private readonly GithubReportRenderer $githubRenderer,
        private readonly string $configDirectory,
        private readonly bool $configDirectoryEnabled = true,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('dumps', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Dump names to scan (omit to scan every configured dump).')
            ->addOption('profile', null, InputOption::VALUE_REQUIRED, 'Override the anonymization profile for this scan.')
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'Write target: config or dir.', 'config')
            ->addOption('write', null, InputOption::VALUE_NONE, 'Write profile or pending files.')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Validate profiles without writing files.')
            ->addOption('merge', null, InputOption::VALUE_NONE, 'Merge reviewed pending files into profiles.')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text, json, github, or yaml.', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $target = (string) $input->getOption('target');
        $format = (string) $input->getOption('format');
        $write = (bool) $input->getOption('write');
        $check = (bool) $input->getOption('check');
        $merge = (bool) $input->getOption('merge');
        if (!in_array($target, ['config', 'dir'], true)) {
            $io->error('The --target option must be "config" or "dir".');

            return Command::FAILURE;
        }
        if (!in_array($format, ['text', 'json', 'github', 'yaml'], true)) {
            $io->error('The --format option must be text, json, github, or yaml.');

            return Command::FAILURE;
        }
        if (($write && $check) || ($merge && ($write || $check))) {
            $io->error('Use only one of --write, --check, or --merge.');

            return Command::FAILURE;
        }
        if (!$this->configDirectoryEnabled && $target === 'dir' && ($write || $merge)) {
            $io->note(sprintf('Directory-based profile files are written under "%s" but are not loaded automatically. Set vagabit_subset.config_dir to this directory to load them.', $this->configDirectory));
        }
        try {
            $dumpNames = $input->getArgument('dumps');
            if ($dumpNames === []) {
                $dumpNames = array_keys($this->dumps->all());
            }
            if ($dumpNames === []) {
                throw new \InvalidArgumentException('No subset dumps are configured.');
            }

            if ($merge) {
                $profileNames = [];
                foreach ($dumpNames as $dumpName) {
                    $dump = $this->dumps->get((string) $dumpName);
                    $profileName = $input->getOption('profile') ?? $dump->profile;
                    if (!is_string($profileName) || $profileName === '' || $profileName === 'none') {
                        throw new \InvalidArgumentException(sprintf('Dump "%s" has no anonymization profile; use --profile to select one.', $dump->name));
                    }
                    if (!$this->profiles->has($profileName)) {
                        throw new \InvalidArgumentException(sprintf('Unknown anonymization profile "%s".', $profileName));
                    }
                    $profileNames[$profileName] = true;
                }

                $results = [];
                foreach (array_keys($profileNames) as $profileName) {
                    $results[] = $this->pendingMerger->merge($profileName, $this->profiles->get($profileName), $target);
                }
                $this->renderMergeOutput($io, $results, $format);

                return Command::SUCCESS;
            }

            $reports = [];
            $scopesByProfile = [];
            $profilesByName = [];
            foreach ($dumpNames as $dumpName) {
                $dump = $this->dumps->get((string) $dumpName);
                $profileName = $input->getOption('profile') ?? $dump->profile;
                if (!is_string($profileName) || $profileName === '' || $profileName === 'none') {
                    throw new \InvalidArgumentException(sprintf('Dump "%s" has no anonymization profile; use --profile to select one.', $dump->name));
                }

                $manager = $this->managerRegistry->getManager($dump->entityManager);
                if (!$manager instanceof EntityManagerInterface) {
                    throw new \RuntimeException(sprintf('Manager "%s" is not a Doctrine ORM entity manager.', $dump->entityManager));
                }
                $scope = $this->scopeResolver->resolve($dump, $manager);
                $profile = $this->profiles->has($profileName) ? $this->profiles->get($profileName) : null;
                $profilesByName[$profileName] = $profile;
                $validationProfile = $profile ?? new AnonymizationProfile($profileName, null, null, [], []);
                $reports[] = $this->profileValidator->validateProfile($dump, $profileName, $validationProfile, $scope, $this->configDirectory);
                $scopesByProfile[$profileName] = isset($scopesByProfile[$profileName])
                    ? $this->mergeScopes($scopesByProfile[$profileName], $scope)
                    : $scope;
            }

            $files = [];
            $deleteFiles = [];
            if (!$check) {
                foreach ($scopesByProfile as $profileName => $scope) {
                    $profileReports = array_values(array_filter($reports, static fn (ValidationReport $report): bool => $report->profile === $profileName));
                    $firstReport = $profileReports[0] ?? null;
                    $result = $this->profileWriter->generate($profileName, $profilesByName[$profileName], $scope, $target, $firstReport ?: null);
                    $files = array_replace($files, $result->files);
                    $deleteFiles = array_merge($deleteFiles, $result->deleteFiles);
                    if ($write) {
                        $this->profileWriter->write($result);
                    }
                }
            }

            $this->renderOutput($io, $reports, $files, $deleteFiles, $format, $write, $check);

            if ($check) {
                foreach ($reports as $report) {
                    if ($report->hasIssues()) {
                        return Command::FAILURE;
                    }
                }
            }

            return Command::SUCCESS;
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    /** @param list<ValidationReport> $reports @param array<string, string> $files @param list<string> $deleteFiles */
    private function renderOutput(SymfonyStyle $io, array $reports, array $files, array $deleteFiles, string $format, bool $write, bool $check): void
    {
        if ($format === 'text') {
            foreach ($reports as $report) {
                $io->writeln($this->textRenderer->render($report));
            }
            if (!$check) {
                foreach ($files as $path => $content) {
                    $io->writeln(sprintf('%s: %s', $write ? 'Wrote' : 'Would write', $path));
                    if (!$write) {
                        $io->writeln($content);
                    }
                }
                foreach ($deleteFiles as $path) {
                    $io->writeln(sprintf('%s stale pending file: %s', $write ? 'Removed' : 'Would remove', $path));
                }
            }

            return;
        }

        if ($format === 'json') {
            if (count($reports) === 1) {
                $io->write($this->jsonRenderer->render($reports[0], $files));
            } else {
                $io->write(json_encode([
                    'reports' => array_map(fn (ValidationReport $report): array => $this->reportData($report), $reports),
                    'files' => $files,
                    'removedPendingFiles' => $deleteFiles,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
            }

            return;
        }

        if ($format === 'github') {
            foreach ($reports as $report) {
                $io->write($this->githubRenderer->render($report));
            }

            return;
        }

        $yaml = Yaml::dump([
            'reports' => array_map(fn (ValidationReport $report): array => $this->reportData($report), $reports),
            'files' => $files,
            'removed_pending_files' => $deleteFiles,
        ], 6, 2);
        $io->write($yaml);
    }

    /** @param list<PendingMergeResult> $results */
    private function renderMergeOutput(SymfonyStyle $io, array $results, string $format): void
    {
        $updated = [];
        $removed = [];
        $pending = [];
        foreach ($results as $result) {
            $updated = array_merge($updated, $result->updatedFiles);
            $removed = array_merge($removed, $result->removedPendingFiles);
            $pending = array_merge($pending, $result->pendingFiles);
        }

        if ($format === 'text') {
            foreach ($updated as $file) {
                $io->writeln('Merged: '.$file);
            }
            foreach ($removed as $file) {
                $io->writeln('Removed pending: '.$file);
            }
            foreach ($pending as $file) {
                $io->warning('Pending review remains: '.$file);
            }
            if ($updated === [] && $removed === [] && $pending === []) {
                $io->success('No pending anonymization files to merge.');
            }

            return;
        }

        $data = ['updated_files' => $updated, 'removed_pending_files' => $removed, 'pending_files' => $pending];
        if ($format === 'json') {
            $io->write(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        } elseif ($format === 'yaml') {
            $io->write(Yaml::dump($data, 4, 2));
        } else {
            foreach ($pending as $file) {
                $io->writeln('::warning file="'.$file.'"::Pending anonymization review remains.');
            }
            foreach ($updated as $file) {
                $io->writeln('::notice::Merged '.$file);
            }
        }
    }

    /** @return array<string, mixed> */
    private function reportData(ValidationReport $report): array
    {
        return [
            'profile' => $report->profile,
            'dump' => $report->dump,
            'entity_count' => $report->entityCount,
            'issues' => array_map(static fn (ValidationIssue $issue): array => [
                'type' => $issue->type->value,
                'entity' => $issue->entity,
                'field' => $issue->field,
                'file' => $issue->file,
                'line' => $issue->line,
                'from' => $issue->from,
                'to' => $issue->to,
                'message' => $issue->message,
            ], $report->issues),
        ];
    }

    private function mergeScopes(AnonymizationScope $left, AnonymizationScope $right): AnonymizationScope
    {
        $entities = $left->entities;
        foreach ($right->entities as $class => $entity) {
            if (!isset($entities[$class])) {
                $entities[$class] = $entity;
                continue;
            }
            $existing = $entities[$class];
            $fields = array_replace($existing->fields, $entity->fields);
            $implicitKeep = array_values(array_unique(array_merge($existing->implicitKeep, $entity->implicitKeep)));
            $declaringFor = array_replace($existing->declaringFor, $entity->declaringFor);
            $entities[$class] = new \Vagabit\SubsetBundle\Anonymization\Scope\ScopedEntity($class, $existing->table, $fields, $implicitKeep, $declaringFor);
        }

        $unmappedColumns = $left->unmappedColumns;
        foreach ($right->unmappedColumns as $table => $columns) {
            $unmappedColumns[$table] = array_replace($unmappedColumns[$table] ?? [], $columns);
        }

        return new AnonymizationScope($entities, $unmappedColumns);
    }
}