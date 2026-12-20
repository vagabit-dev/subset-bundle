<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Scenario;

use Vagabit\SubsetBundle\Benchmark\Runner\BenchmarkContext;
use Vagabit\SubsetBundle\Config\DumpConfig;

/**
 * Exports a configured subset with the selected formats, or only collects it (`summary`).
 *
 * @internal
 */
final class DumpScenario implements ScenarioInterface
{
    /**
     * @param \Closure(BenchmarkContext): DumpConfig $dump
     * @param list<string>                           $formats
     */
    public function __construct(
        private readonly string $name,
        private readonly string $description,
        private readonly \Closure $dump,
        private readonly array $formats = ['sql'],
        private readonly bool $collectOnly = false,
    ) {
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
        return false;
    }

    public function prepare(BenchmarkContext $context): void
    {
    }

    public function run(BenchmarkContext $context): ScenarioOutcome
    {
        $dump = ($this->dump)($context);
        if ($this->collectOnly) {
            $graph = $context->collector->collect($context->entityManager, $dump, countCutOffs: true);

            return new ScenarioOutcome($graph->count());
        }

        $result = $context->dumper->dump($dump, format: $this->formats);
        $bytes = 0;
        foreach ($result->outputs as $path) {
            $bytes += BenchmarkContext::sizeOf($path);
        }

        return new ScenarioOutcome($result->recordCount, $bytes, entityCounts: $result->entityCounts);
    }

    public function restore(BenchmarkContext $context): void
    {
    }
}
