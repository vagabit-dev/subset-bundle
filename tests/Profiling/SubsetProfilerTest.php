<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Profiling;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Profiling\QueryCountingMiddleware;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;

final class SubsetProfilerTest extends TestCase
{
    public function testDisabledProfilerDoesNotRetainMeasurements(): void
    {
        $profiler = new SubsetProfiler();

        $result = $profiler->measure('disabled', static function () use ($profiler): string {
            $profiler->queryExecuted();

            return 'result';
        });

        self::assertSame('result', $result);
        self::assertSame([], $profiler->report()['phases']);
        self::assertSame(0, $profiler->report()['total_queries']);
    }

    public function testNestedPhasesAggregateInclusiveTimeAndQueryCounts(): void
    {
        $profiler = new SubsetProfiler();
        $profiler->enable();
        $profiler->measure('outer', function () use ($profiler): void {
            $profiler->queryExecuted();
            $profiler->addRows('outer', 4);
            $profiler->measure('inner', static fn () => $profiler->queryExecuted());
        });
        $profiler->measure('outer', function () use ($profiler): void {
            $profiler->queryExecuted();
            $profiler->addRows('outer', 3);
        });

        $report = $profiler->report();
        self::assertSame(2, $report['phases']['outer']['calls']);
        self::assertSame(7, $report['phases']['outer']['rows']);
        self::assertSame(3, $report['phases']['outer']['queries']);
        self::assertSame(1, $report['phases']['inner']['calls']);
        self::assertSame(1, $report['phases']['inner']['queries']);
        self::assertSame(3, $report['total_queries']);
        self::assertGreaterThan(0, $report['peak_memory_bytes']);
    }

    public function testMiddlewareCountsSqlExecutedWhileProfiling(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $profiler = new SubsetProfiler();
        $profiler->enable();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new QueryCountingMiddleware($profiler)]);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);

        $profiler->measure('database', static function () use ($connection): void {
            $connection->executeStatement('CREATE TABLE profile_probe (id INTEGER PRIMARY KEY)');
            self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));
        });

        $report = $profiler->report();
        self::assertSame(2, $report['total_queries']);
        self::assertSame(2, $report['phases']['database']['queries']);
        $connection->close();
    }
}