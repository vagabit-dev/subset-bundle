<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Profiling;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Psr\Log\AbstractLogger;

final class QueryCountingMiddleware implements Middleware
{
    public function __construct(private readonly SubsetProfiler $profiler)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        return (new LoggingMiddleware(new QueryCountingLogger($this->profiler)))->wrap($driver);
    }
}

/** @internal */
final class QueryCountingLogger extends AbstractLogger
{
    public function __construct(private readonly SubsetProfiler $profiler)
    {
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (str_starts_with((string) $message, 'Executing')) {
            $this->profiler->queryExecuted();
        }
    }
}