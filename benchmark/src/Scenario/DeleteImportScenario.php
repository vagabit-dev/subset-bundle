<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Scenario;

use Vagabit\SubsetBundle\Benchmark\Runner\BenchmarkContext;
use Vagabit\SubsetBundle\Config\DumpConfig;

/**
 * Measures {@see \Vagabit\SubsetBundle\Dumper\SubsetDeleter} or {@see \Vagabit\SubsetBundle\Dumper\SubsetImporter}
 * on a customer subset, restoring the database from the subset's own SQL dump.
 *
 * The subset shares products, countries and referrers with rows outside it, so deletion runs with foreign-key checks
 * disabled (as `--delete --disable-foreign-keys` would); the import puts the same rows back. After each iteration the
 * row count of every table must match the count before the first iteration.
 *
 * - delete: prepare = (once) unmeasured dump; run = delete; restore = import + verify.
 * - import: prepare = (once) unmeasured dump, then delete; run = import; restore = verify.
 *
 * @internal
 */
final class DeleteImportScenario implements ScenarioInterface
{
    public const DELETE = 'delete';
    public const IMPORT = 'import';

    private ?DumpConfig $dump = null;
    private int $dumpRecords = 0;
    /** @var array<string, int>|null */
    private ?array $expectedCounts = null;

    public function __construct(
        private readonly string $name,
        private readonly string $description,
        private readonly string $mode,
        private readonly int $percent,
    ) {
        if (!in_array($mode, [self::DELETE, self::IMPORT], true)) {
            throw new \InvalidArgumentException(sprintf('Unknown mode "%s".', $mode));
        }
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function mutatesData(): bool
    {
        return true;
    }

    public function prepare(BenchmarkContext $context): void
    {
        if ($this->dump === null) {
            $this->expectedCounts = $context->rowCounts();
            $dump = Dumps::customerPercentage($context, 'restore_'.$this->name, $this->percent);
            $this->dump = new DumpConfig(
                $dump->name,
                entities: $dump->entities,
                outputDirectory: $context->stateDirectory,
                options: $dump->options,
                tables: $dump->tables,
            );
            $this->dumpRecords = $context->dumper->dump($this->dump)->recordCount;
            $context->entityManager->clear();
        }

        if ($this->mode === self::IMPORT) {
            $context->deleter->delete($this->dump, disableForeignKeys: true);
            $context->entityManager->clear();
        }
    }

    public function run(BenchmarkContext $context): ScenarioOutcome
    {
        $dump = $this->dump ?? throw new \LogicException('prepare() was not called.');
        if ($this->mode === self::DELETE) {
            $result = $context->deleter->delete($dump, disableForeignKeys: true);

            return new ScenarioOutcome($result->recordCount, statements: $result->deletedRows, entityCounts: $result->entityCounts);
        }

        $result = $context->importer->import($dump, $context->stateDirectory);

        return new ScenarioOutcome($this->dumpRecords, BenchmarkContext::sizeOf($result->file), $result->statementCount);
    }

    public function restore(BenchmarkContext $context): void
    {
        $dump = $this->dump ?? throw new \LogicException('prepare() was not called.');
        $context->entityManager->clear();
        try {
            if ($this->mode === self::DELETE) {
                $context->importer->import($dump, $context->stateDirectory);
            }
            $counts = $context->rowCounts();
        } catch (\Throwable $exception) {
            throw new RestoreFailedException('Restoring the deleted rows failed: '.$exception->getMessage(), 0, $exception);
        }

        if ($counts !== $this->expectedCounts) {
            $differences = [];
            foreach ($this->expectedCounts ?? [] as $table => $expected) {
                if (($counts[$table] ?? null) !== $expected) {
                    $differences[] = sprintf('%s %d≠%d', $table, $counts[$table] ?? -1, $expected);
                }
            }
            throw new RestoreFailedException('Row counts differ after restore: '.implode(', ', $differences));
        }
    }
}
