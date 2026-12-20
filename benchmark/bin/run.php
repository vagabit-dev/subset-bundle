<?php

declare(strict_types=1);

/*
 * Runs the benchmark scenarios on one engine and scale, one worker process per scenario, and writes the results to
 * benchmark/results/<date>-<sha>/<engine>-<scale>.json.
 */

use Vagabit\SubsetBundle\Benchmark\Cli\Options;
use Vagabit\SubsetBundle\Benchmark\Connection\EngineFactory;
use Vagabit\SubsetBundle\Benchmark\Runner\EnvironmentInfo;
use Vagabit\SubsetBundle\Benchmark\Runner\ResultStore;
use Vagabit\SubsetBundle\Benchmark\Runner\WorkerProcess;
use Vagabit\SubsetBundle\Benchmark\Scenario\Dumps;
use Vagabit\SubsetBundle\Benchmark\Scenario\ScenarioCatalog;
use Vagabit\SubsetBundle\Benchmark\Seed\DataGenerator;
use Vagabit\SubsetBundle\Benchmark\Seed\Scale;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$usage = sprintf(
    "Usage: php benchmark/bin/run.php --engine=<%s> --scale=<%s> [--iterations=3] [--scenario=name[,name...]]\n"
    ."                                [--timeout=seconds] [--memory-limit=-1] [--results-dir=path]\nScenarios: %s",
    implode('|', EngineFactory::ENGINES),
    implode('|', Scale::names()),
    implode(', ', ScenarioCatalog::names()),
);

Options::run($usage, static function () use ($argv): int {
    $options = Options::parse($argv, ['engine', 'scale', 'iterations', 'scenario', 'timeout', 'memory-limit', 'results-dir']);
    $engine = $options->get('engine') ?? throw new InvalidArgumentException('Missing --engine.');
    $scale = $options->get('scale') ?? throw new InvalidArgumentException('Missing --scale.');
    EngineFactory::assertEngine($engine);
    Scale::assertValid($scale);
    $iterations = filter_var($options->get('iterations', '3'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $timeout = filter_var($options->get('timeout', '7200'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($iterations === false || $timeout === false) {
        throw new InvalidArgumentException('--iterations and --timeout must be positive integers.');
    }
    // Unlimited by default, so out-of-memory failures reflect the machine; set e.g. 512M to mimic a production limit.
    $memoryLimit = $options->get('memory-limit', '-1');
    if (!preg_match('/^(-1|\d+[KMG]?)$/i', (string) $memoryLimit)) {
        throw new InvalidArgumentException('--memory-limit must be -1 or a PHP size such as 512M.');
    }
    $scenarios = $options->get('scenario') === null ? ScenarioCatalog::names() : explode(',', (string) $options->get('scenario'));
    foreach ($scenarios as $scenario) {
        ScenarioCatalog::get($scenario);
    }

    $engines = new EngineFactory();
    $generator = new DataGenerator($engines);
    if (!$generator->isSeeded($engine, $scale)) {
        fwrite(STDERR, sprintf("%s/%s is not seeded; run `make bench-seed ENGINE=%s SCALE=%s` first.\n", $engine, EngineFactory::databaseName($scale), $engine, $scale));

        return 1;
    }

    $environment = EnvironmentInfo::collect($engines, $engine, $scale);
    $settings = [
        'iterations' => $iterations,
        'warmup_iterations' => 1,
        'insert_batch_size' => Dumps::INSERT_BATCH_SIZE,
        'timeout_s' => $timeout,
        'memory_limit' => $memoryLimit,
    ];
    printf(
        "%s %s · %s (%s rows) · %d iteration%s (+1 warm-up) · PHP %s\n",
        $engine,
        $environment['engine_version'],
        $scale,
        number_format($environment['total_rows']),
        $iterations,
        $iterations === 1 ? '' : 's',
        PHP_VERSION,
    );
    $format = "%-17s %10s %17s %8s %9s %10s %9s\n";
    printf($format, 'scenario', 'median', 'min–max', 'queries', 'records', 'output', 'peak mem');

    $worker = new WorkerProcess($timeout, (string) $memoryLimit);
    $results = [];
    $failures = 0;
    foreach ($scenarios as $scenario) {
        if (!$generator->isSeeded($engine, $scale)) {
            $result = ['scenario' => $scenario, 'status' => 'skipped', 'error' => 'The database must be reseeded after a failed restore.'];
        } else {
            $result = $worker->run($engine, $scale, $scenario, $iterations);
        }
        $results[] = $result;

        if (($result['status'] ?? null) !== 'ok') {
            ++$failures;
            printf("%-17s %s: %s\n", $scenario, strtoupper((string) $result['status']), $result['error'] ?? '');
            continue;
        }
        printf(
            $format,
            $scenario,
            formatMs($result['wall_ms']['median']),
            formatMs($result['wall_ms']['min']).'–'.formatMs($result['wall_ms']['max']),
            number_format($result['queries']),
            number_format($result['records']),
            $result['output_bytes'] > 0 ? formatBytes($result['output_bytes']) : '-',
            formatBytes($result['peak_memory_bytes']),
        );
        if (!$result['consistent']) {
            echo "  ! query or record counts differed between iterations\n";
        }
    }

    $path = (new ResultStore($options->get('results-dir') ?? ResultStore::defaultDirectory()))
        ->save(EnvironmentInfo::runId(), $engine, $scale, $environment, $settings, $results);
    printf("→ %s\n", str_replace(dirname(__DIR__, 2).'/', '', $path));
    if ($failures > 0) {
        // Failed scenarios are recorded results (an out-of-memory failure is useful data), not a reason to stop
        // grouped make targets, so the exit code stays 0.
        printf("%d scenario%s did not complete; see the JSON file for details.\n", $failures, $failures === 1 ? '' : 's');
    }

    return 0;
});

function formatMs(float $milliseconds): string
{
    return $milliseconds >= 10_000 ? sprintf('%.1f s', $milliseconds / 1000) : sprintf('%s ms', number_format($milliseconds, $milliseconds < 10 ? 1 : 0));
}

function formatBytes(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB'];
    $index = 0;
    $value = (float) $bytes;
    while ($value >= 1024 && $index < count($units) - 1) {
        $value /= 1024;
        ++$index;
    }

    return sprintf($index === 0 ? '%d %s' : '%.1f %s', $value, $units[$index]);
}
