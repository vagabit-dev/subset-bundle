<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Runner;

use Composer\InstalledVersions;
use Vagabit\SubsetBundle\Benchmark\Connection\EngineFactory;
use Vagabit\SubsetBundle\Benchmark\Seed\DataGenerator;

/**
 * Describes where a benchmark ran. CPU and RAM are read from the machine PHP runs on (the container or Docker VM);
 * `BENCH_HOST_OS` and `BENCH_HOST_CPU`, set by the Makefile, describe the physical host.
 *
 * @internal
 */
final class EnvironmentInfo
{
    /** @return array<string, mixed> */
    public static function collect(EngineFactory $engines, string $engine, string $scale): array
    {
        $connection = $engines->connect($engine, EngineFactory::databaseName($scale));
        try {
            $engineVersion = $engines->serverVersion($connection);
            $totalRows = (int) $connection->fetchOne(sprintf('SELECT total_rows FROM %s', DataGenerator::META_TABLE));
        } finally {
            $connection->close();
        }

        return [
            'engine' => $engine,
            'engine_version' => $engineVersion,
            'scale' => $scale,
            'seed' => DataGenerator::SEED,
            'schema_version' => DataGenerator::SCHEMA_VERSION,
            'total_rows' => $totalRows,
            'php' => PHP_VERSION,
            'opcache' => (bool) ini_get('opcache.enable_cli') && function_exists('opcache_get_status'),
            'xdebug' => extension_loaded('xdebug'),
            'os' => php_uname('s').' '.php_uname('r').' '.php_uname('m'),
            'host_os' => getenv('BENCH_HOST_OS') ?: null,
            'host_cpu' => getenv('BENCH_HOST_CPU') ?: null,
            'cpu' => self::cpuModel(),
            'cpu_cores' => self::cpuCores(),
            'ram_bytes' => self::ramBytes(),
            'docker' => is_file('/.dockerenv'),
            'bundle' => self::bundleVersion(),
            'git_sha' => self::git('rev-parse --short HEAD') ?: null,
            'doctrine_orm' => self::packageVersion('doctrine/orm'),
            'doctrine_dbal' => self::packageVersion('doctrine/dbal'),
            'started_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** `<date>-<short sha>[-dirty]`, the results directory name. */
    public static function runId(): string
    {
        $sha = self::git('rev-parse --short HEAD') ?: 'nogit';
        $dirty = self::git('status --porcelain --untracked-files=no');

        return gmdate('Y-m-d').'-'.$sha.($dirty !== null && $dirty !== '' ? '-dirty' : '');
    }

    private static function bundleVersion(): string
    {
        return (self::git('describe --tags --always --dirty') ?: null)
            ?? (class_exists(InstalledVersions::class) ? (string) InstalledVersions::getRootPackage()['pretty_version'] : 'unknown');
    }

    private static function packageVersion(string $package): ?string
    {
        return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled($package)
            ? InstalledVersions::getPrettyVersion($package)
            : null;
    }

    private static function git(string $arguments): ?string
    {
        $root = escapeshellarg(dirname(__DIR__, 3));
        // safe.directory: the repository is bind-mounted into the container with a different owner.
        $output = @shell_exec(sprintf('git -c safe.directory=* -C %s %s 2>/dev/null', $root, $arguments));

        return is_string($output) ? trim($output) : null;
    }

    private static function cpuModel(): ?string
    {
        $cpuInfo = @file_get_contents('/proc/cpuinfo');
        // x86 reports "model name"; many ARM kernels only report "Hardware" or nothing (then the architecture is used).
        if (is_string($cpuInfo) && preg_match('/^(?:model name|Hardware)\s*:\s*(.+)$/m', $cpuInfo, $match)) {
            return trim($match[1]);
        }

        return php_uname('m');
    }

    private static function cpuCores(): ?int
    {
        $cpuInfo = @file_get_contents('/proc/cpuinfo');
        if (is_string($cpuInfo)) {
            $count = preg_match_all('/^processor\s*:/mi', $cpuInfo);

            return $count > 0 ? $count : null;
        }
        $output = @shell_exec('sysctl -n hw.ncpu 2>/dev/null');

        return is_string($output) && trim($output) !== '' ? (int) $output : null;
    }

    private static function ramBytes(): ?int
    {
        $memInfo = @file_get_contents('/proc/meminfo');
        if (is_string($memInfo) && preg_match('/^MemTotal:\s+(\d+)\s+kB/mi', $memInfo, $match)) {
            return (int) $match[1] * 1024;
        }
        $output = @shell_exec('sysctl -n hw.memsize 2>/dev/null');

        return is_string($output) && trim($output) !== '' ? (int) $output : null;
    }
}
