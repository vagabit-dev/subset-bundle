<?php

declare(strict_types=1);

/*
 * Renders docs/benchmarks.md from one results directory (default: the most recent one under benchmark/results).
 */

use Vagabit\SubsetBundle\Benchmark\Cli\Options;
use Vagabit\SubsetBundle\Benchmark\Report\MarkdownReport;
use Vagabit\SubsetBundle\Benchmark\Runner\ResultStore;

require dirname(__DIR__, 2).'/vendor/autoload.php';

Options::run('Usage: php benchmark/bin/report.php [--results=benchmark/results/<run>] [--output=docs/benchmarks.md]', static function () use ($argv): int {
    $root = dirname(__DIR__, 2);
    $options = Options::parse($argv, ['results', 'output']);
    $results = $options->get('results') ?? (new ResultStore(ResultStore::defaultDirectory()))->latestRun();
    if ($results === null) {
        fwrite(STDERR, "No benchmark results found; run `make bench-run` first.\n");

        return 1;
    }
    if (!is_dir($results)) {
        throw new InvalidArgumentException(sprintf('Results directory "%s" does not exist.', $results));
    }
    $output = $options->get('output') ?? $root.'/docs/benchmarks.md';
    $source = '`'.ltrim(str_replace(realpath($root) ?: $root, '', realpath($results) ?: $results), '/').'`';

    file_put_contents($output, (new MarkdownReport($results))->render($source));
    printf("Rendered %s from %s\n", str_replace($root.'/', '', $output), trim($source, '`'));

    return 0;
});
