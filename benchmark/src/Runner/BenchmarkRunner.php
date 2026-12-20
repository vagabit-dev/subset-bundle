<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Runner;

use Vagabit\SubsetBundle\Benchmark\Connection\EngineFactory;
use Vagabit\SubsetBundle\Benchmark\Scenario\RestoreFailedException;
use Vagabit\SubsetBundle\Benchmark\Scenario\ScenarioCatalog;
use Vagabit\SubsetBundle\Benchmark\Scenario\ScenarioInterface;
use Vagabit\SubsetBundle\Benchmark\Seed\DataGenerator;

/**
 * Runs one scenario: one unmeasured warm-up iteration, then N measured iterations, and reports the median.
 * Runs inside its own worker process (`bin/run-scenario.php`), so peak memory and fatal errors stay per scenario.
 *
 * @internal
 */
final class BenchmarkRunner
{
    public function __construct(private readonly EngineFactory $engines)
    {
    }

    /** @return array<string, mixed> one result entry */
    public function run(string $engine, string $scale, string $scenarioName, int $iterations): array
    {
        $scenario = ScenarioCatalog::get($scenarioName);
        $workDirectory = sys_get_temp_dir().'/vagabit-subset-bench-'.getmypid();
        $base = ['scenario' => $scenario->name(), 'description' => $scenario->description()];
        $context = null;
        $samples = [];

        try {
            $context = new BenchmarkContext($this->engines, $engine, $scale, $workDirectory);
            for ($iteration = 0; $iteration <= $iterations; ++$iteration) {
                $sample = $this->iteration($context, $scenario);
                if ($iteration > 0) {
                    $samples[] = $sample;
                }
            }
        } catch (RestoreFailedException $exception) {
            $this->markForReseed($engine, $scale);

            return $base + ['status' => 'failed', 'error' => $exception->getMessage(), 'database_dirty' => true];
        } catch (\Throwable $exception) {
            return $base + ['status' => 'failed', 'error' => sprintf('%s: %s', $exception::class, $exception->getMessage())];
        } finally {
            $context?->close();
            BenchmarkContext::removeContents($workDirectory);
            @rmdir($workDirectory);
        }

        return $base + self::summarize($samples);
    }

    /** @return array{wall_ms: float, report: array<string, mixed>, peak_memory_bytes: int, records: int, statements: int, output_bytes: int} */
    private function iteration(BenchmarkContext $context, ScenarioInterface $scenario): array
    {
        $context->resetOutput();
        $scenario->prepare($context);
        try {
            gc_collect_cycles();
            if (function_exists('memory_reset_peak_usage')) {
                memory_reset_peak_usage();
            }
            $context->profiler->reset();
            $context->profiler->enable();
            $started = hrtime(true);
            try {
                $outcome = $scenario->run($context);
            } finally {
                $wallMs = (hrtime(true) - $started) / 1e6;
                $context->profiler->disable();
            }
            $report = $context->profiler->report();
            // Taken before restore(), which must not count towards the measured operation.
            $peakMemory = memory_get_peak_usage();
        } finally {
            if ($scenario->mutatesData()) {
                $scenario->restore($context);
            }
        }

        return [
            'wall_ms' => $wallMs,
            'report' => $report,
            'peak_memory_bytes' => $peakMemory,
            'records' => $outcome->records,
            'statements' => $outcome->statements,
            'output_bytes' => $outcome->outputBytes,
        ];
    }

    /**
     * @param list<array{wall_ms: float, report: array<string, mixed>, peak_memory_bytes: int, records: int, statements: int, output_bytes: int}> $samples
     *
     * @return array<string, mixed>
     */
    private static function summarize(array $samples): array
    {
        $times = array_column($samples, 'wall_ms');
        $sorted = $samples;
        usort($sorted, static fn (array $left, array $right): int => $left['wall_ms'] <=> $right['wall_ms']);
        // The lower median keeps every reported metric from one real iteration.
        $median = $sorted[intdiv(count($sorted) - 1, 2)];
        $queries = array_map(static fn (array $sample): int => $sample['report']['total_queries'], $samples);
        $records = array_column($samples, 'records');

        $phases = [];
        foreach ($median['report']['phases'] as $phase => $metrics) {
            $phases[$phase] = [
                'calls' => $metrics['calls'],
                'rows' => $metrics['rows'],
                'time_ms' => round($metrics['time_ms'], 2),
                'queries' => $metrics['queries'],
                'memory_bytes' => $metrics['memory_bytes'],
            ];
        }

        return [
            'status' => 'ok',
            'iterations' => count($samples),
            'wall_ms' => [
                'median' => round($median['wall_ms'], 2),
                'min' => round(min($times), 2),
                'max' => round(max($times), 2),
                'samples' => array_map(static fn (float $time): float => round($time, 2), $times),
            ],
            'queries' => $median['report']['total_queries'],
            'records' => $median['records'],
            'statements' => $median['statements'],
            'output_bytes' => $median['output_bytes'],
            'peak_memory_bytes' => max(array_column($samples, 'peak_memory_bytes')),
            'records_per_sec' => $median['wall_ms'] > 0 ? (int) round($median['records'] / ($median['wall_ms'] / 1000)) : null,
            'queries_per_record' => $median['records'] > 0 ? round($median['report']['total_queries'] / $median['records'], 4) : null,
            'consistent' => count(array_unique($queries)) === 1 && count(array_unique($records)) === 1,
            'phases' => $phases,
        ];
    }

    /** Removes the seed marker, so the next `make bench-seed` reseeds and further runs refuse to use the database. */
    private function markForReseed(string $engine, string $scale): void
    {
        try {
            $connection = $this->engines->connect($engine, EngineFactory::databaseName($scale));
            $connection->executeStatement('DELETE FROM '.DataGenerator::META_TABLE);
            $connection->close();
        } catch (\Throwable) {
        }
    }
}
