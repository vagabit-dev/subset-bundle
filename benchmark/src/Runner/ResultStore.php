<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Runner;

use Vagabit\SubsetBundle\Benchmark\Scenario\ScenarioCatalog;

/**
 * Reads and writes `<results dir>/<run id>/<engine>-<scale>.json`. Re-running some scenarios replaces only their
 * entries, so a single scenario can be refreshed without losing the others.
 *
 * @internal
 */
final class ResultStore
{
    public const FORMAT_VERSION = 1;

    public function __construct(private readonly string $resultsDirectory)
    {
    }

    public static function defaultDirectory(): string
    {
        return dirname(__DIR__, 2).'/results';
    }

    public function path(string $runId, string $engine, string $scale): string
    {
        return sprintf('%s/%s/%s-%s.json', rtrim($this->resultsDirectory, '/'), $runId, $engine, $scale);
    }

    /**
     * @param array<string, mixed>       $environment
     * @param array<string, mixed>       $settings
     * @param list<array<string, mixed>> $results
     */
    public function save(string $runId, string $engine, string $scale, array $environment, array $settings, array $results): string
    {
        $path = $this->path($runId, $engine, $scale);
        $byName = [];
        if (is_file($path)) {
            foreach (self::read($path)['results'] ?? [] as $result) {
                $byName[$result['scenario']] = $result;
            }
        }
        foreach ($results as $result) {
            $byName[$result['scenario']] = $result;
        }
        $order = array_flip(ScenarioCatalog::names());
        uksort($byName, static fn (string $left, string $right): int => ($order[$left] ?? PHP_INT_MAX) <=> ($order[$right] ?? PHP_INT_MAX));

        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Unable to create "%s".', $directory));
        }
        $document = [
            'format_version' => self::FORMAT_VERSION,
            'env' => $environment,
            'settings' => $settings,
            'results' => array_values($byName),
        ];
        file_put_contents($path, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");

        return $path;
    }

    /** @return array<string, mixed> */
    public static function read(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException(sprintf('Unable to read "%s".', $path));
        }

        return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    }

    /** The most recently modified run directory, or null when there are no results. */
    public function latestRun(): ?string
    {
        $runs = glob(rtrim($this->resultsDirectory, '/').'/*', GLOB_ONLYDIR) ?: [];
        $runs = array_filter($runs, static fn (string $run): bool => (glob($run.'/*.json') ?: []) !== []);
        usort($runs, static fn (string $left, string $right): int => filemtime($right) <=> filemtime($left));

        return $runs[0] ?? null;
    }
}
