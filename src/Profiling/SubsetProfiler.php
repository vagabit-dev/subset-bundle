<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Profiling;

final class SubsetProfiler
{
    private bool $enabled = false;

    private int $totalQueries = 0;

    /** @var array<string, array{calls: int, rows: int, time_ms: float, queries: int, memory_bytes: int}> */
    private array $phases = [];

    /** @var list<array{phase: string, started_at: int, queries: int, memory_bytes: int}> */
    private array $stack = [];

    public function enable(): void
    {
        $this->enabled = true;
    }

    public function disable(): void
    {
        $this->enabled = false;
        $this->stack = [];
    }

    public function reset(): void
    {
        $this->totalQueries = 0;
        $this->phases = [];
        $this->stack = [];
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function start(string $phase): void
    {
        if (!$this->enabled) {
            return;
        }

        $this->stack[] = [
            'phase' => $phase,
            'started_at' => hrtime(true),
            'queries' => $this->totalQueries,
            'memory_bytes' => memory_get_usage(),
        ];
    }

    public function stop(string $phase): void
    {
        if (!$this->enabled) {
            return;
        }

        $started = array_pop($this->stack);
        if ($started === null || $started['phase'] !== $phase) {
            throw new \LogicException(sprintf('Profiler phase "%s" was not the most recently started phase.', $phase));
        }

        $result = $this->phases[$phase] ?? [
            'calls' => 0,
            'rows' => 0,
            'time_ms' => 0.0,
            'queries' => 0,
            'memory_bytes' => 0,
        ];
        ++$result['calls'];
        $result['time_ms'] += (hrtime(true) - $started['started_at']) / 1_000_000;
        $result['queries'] += $this->totalQueries - $started['queries'];
        $result['memory_bytes'] += memory_get_usage() - $started['memory_bytes'];
        $this->phases[$phase] = $result;
    }

    public function addRows(string $phase, int $rows): void
    {
        if (!$this->enabled || $rows === 0) {
            return;
        }

        $result = $this->phases[$phase] ?? [
            'calls' => 0,
            'rows' => 0,
            'time_ms' => 0.0,
            'queries' => 0,
            'memory_bytes' => 0,
        ];
        $result['rows'] += $rows;
        $this->phases[$phase] = $result;
    }

    public function measure(string $phase, callable $operation): mixed
    {
        if (!$this->enabled) {
            return $operation();
        }

        $this->start($phase);
        try {
            return $operation();
        } finally {
            $this->stop($phase);
        }
    }

    public function queryExecuted(): void
    {
        if ($this->enabled) {
            ++$this->totalQueries;
        }
    }

    /**
     * @return array{
     *     phases: array<string, array{calls: int, rows: int, time_ms: float, queries: int, memory_bytes: int}>,
     *     total_queries: int,
     *     peak_memory_bytes: int
     * }
     */
    public function report(): array
    {
        return [
            'phases' => $this->phases,
            'total_queries' => $this->totalQueries,
            'peak_memory_bytes' => memory_get_peak_usage(),
        ];
    }
}