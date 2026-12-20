<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Runner;

use Doctrine\ORM\EntityManager;
use Vagabit\SubsetBundle\Benchmark\Connection\BenchmarkManagerRegistry;
use Vagabit\SubsetBundle\Benchmark\Connection\EngineFactory;
use Vagabit\SubsetBundle\Benchmark\Seed\DataGenerator;
use Vagabit\SubsetBundle\Benchmark\Seed\Scale;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Dumper\SubsetDeleter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Dumper\SubsetImporter;
use Vagabit\SubsetBundle\Profiling\QueryCountingMiddleware;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;

/**
 * Bundle services wired against one seeded benchmark database, as `tests/Benchmark/profile_dump.php` does, without a
 * Symfony kernel. One context lives for one scenario run (one worker process).
 *
 * @internal
 */
final class BenchmarkContext
{
    public readonly SubsetProfiler $profiler;
    public readonly EntityManager $entityManager;
    public readonly GraphCollector $collector;
    public readonly SubsetDumper $dumper;
    public readonly SubsetDeleter $deleter;
    public readonly SubsetImporter $importer;
    /** Per-iteration output directory; emptied before every iteration. */
    public readonly string $outputDirectory;
    /** Scenario-owned directory that survives iterations (for example a dump used to restore deleted rows). */
    public readonly string $stateDirectory;

    public function __construct(
        public readonly EngineFactory $engines,
        public readonly string $engine,
        public readonly string $scale,
        string $workDirectory,
    ) {
        $this->profiler = new SubsetProfiler();
        $this->entityManager = $engines->createEntityManager(
            $engine,
            EngineFactory::databaseName($scale),
            DataGenerator::entityPaths(),
            [new QueryCountingMiddleware($this->profiler)],
        );
        $registry = new BenchmarkManagerRegistry($this->entityManager);
        $sqlWriter = new SqlWriter();
        $this->collector = new GraphCollector(new MappingAccessor(), profiler: $this->profiler);
        $this->dumper = new SubsetDumper($this->collector, $sqlWriter, $registry, globalOutputDirectory: $workDirectory, profiler: $this->profiler);
        $this->deleter = new SubsetDeleter($registry, $this->dumper, $sqlWriter, $this->profiler);
        $this->importer = new SubsetImporter($registry, $this->dumper, $sqlWriter, $this->profiler);
        $this->outputDirectory = $workDirectory.'/output';
        $this->stateDirectory = $workDirectory.'/state';
        foreach ([$this->outputDirectory, $this->stateDirectory] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Unable to create "%s".', $directory));
            }
        }
    }

    public function customers(): int
    {
        return Scale::customers($this->scale);
    }

    /** @return array<string, int> */
    public function rowCounts(): array
    {
        return (new DataGenerator($this->engines))->rowCounts($this->entityManager->getConnection());
    }

    public function resetOutput(): void
    {
        self::removeContents($this->outputDirectory);
        $this->entityManager->clear();
    }

    public function close(): void
    {
        $this->entityManager->close();
        $this->entityManager->getConnection()->close();
    }

    /** Size in bytes of a file, or of all files below a directory. */
    public static function sizeOf(string $path): int
    {
        if (is_file($path)) {
            return (int) filesize($path);
        }
        $size = 0;
        if (is_dir($path)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $size += $file->isFile() ? $file->getSize() : 0;
            }
        }

        return $size;
    }

    public static function removeContents(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
    }
}
