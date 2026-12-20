<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Scenario;

use Vagabit\SubsetBundle\Benchmark\Runner\BenchmarkContext;

/**
 * One measured operation. Only {@see run()} is timed and profiled; {@see prepare()} and {@see restore()} run before
 * and after every iteration (including the warm-up) and are not measured.
 *
 * @internal
 */
interface ScenarioInterface
{
    public function name(): string;

    public function description(): string;

    /** Whether {@see run()} changes the database, so {@see restore()} must bring it back to its seeded state. */
    public function mutatesData(): bool;

    public function prepare(BenchmarkContext $context): void;

    public function run(BenchmarkContext $context): ScenarioOutcome;

    /** @throws RestoreFailedException when the database could not be brought back to its seeded state */
    public function restore(BenchmarkContext $context): void;
}
