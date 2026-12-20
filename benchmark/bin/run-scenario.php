<?php

declare(strict_types=1);

/*
 * Worker: runs one scenario and prints its result as a single JSON line. Started by bin/run.php, one process per
 * scenario, so peak memory is per scenario and a fatal error only loses that scenario.
 */

use Vagabit\SubsetBundle\Benchmark\Cli\Options;
use Vagabit\SubsetBundle\Benchmark\Connection\EngineFactory;
use Vagabit\SubsetBundle\Benchmark\Runner\BenchmarkRunner;
use Vagabit\SubsetBundle\Benchmark\Scenario\ScenarioCatalog;
use Vagabit\SubsetBundle\Benchmark\Seed\Scale;

require dirname(__DIR__, 2).'/vendor/autoload.php';

Options::run('Usage: php benchmark/bin/run-scenario.php --engine=<engine> --scale=<scale> --scenario=<name> [--iterations=3]', static function () use ($argv): int {
    $options = Options::parse($argv, ['engine', 'scale', 'scenario', 'iterations']);
    $engine = $options->get('engine') ?? throw new InvalidArgumentException('Missing --engine.');
    $scale = $options->get('scale') ?? throw new InvalidArgumentException('Missing --scale.');
    $scenario = $options->get('scenario') ?? throw new InvalidArgumentException('Missing --scenario.');
    $iterations = filter_var($options->get('iterations', '3'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($iterations === false) {
        throw new InvalidArgumentException('--iterations must be a positive integer.');
    }
    EngineFactory::assertEngine($engine);
    Scale::assertValid($scale);
    ScenarioCatalog::get($scenario);

    $result = (new BenchmarkRunner(new EngineFactory()))->run($engine, $scale, $scenario, $iterations);
    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";

    return 0;
});
