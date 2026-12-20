<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Connection;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;

/**
 * Builds connections and entity managers for the benchmark engines.
 *
 * Server DSNs default to the `bench` compose services and can be overridden with `BENCH_PGSQL_DSN`,
 * `BENCH_MYSQL_DSN` and `BENCH_MARIADB_DSN` (for example `pdo-pgsql://user:secret@localhost:5432`). SQLite files
 * are written to `BENCH_SQLITE_DIR` (default `benchmark/var`).
 *
 * @internal
 */
final class EngineFactory
{
    public const ENGINES = ['pgsql', 'mysql', 'mariadb', 'sqlite'];

    private const DEFAULT_DSNS = [
        'pgsql' => 'pdo-pgsql://bench:bench@postgres:5432',
        'mysql' => 'pdo-mysql://root:bench@mysql:3306',
        'mariadb' => 'pdo-mysql://root:bench@mariadb:3306',
    ];

    public static function assertEngine(string $engine): void
    {
        if (!in_array($engine, self::ENGINES, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown engine "%s"; expected one of: %s.', $engine, implode(', ', self::ENGINES)));
        }
    }

    public static function databaseName(string $scale): string
    {
        return 'bench_'.$scale;
    }

    public function isSqlite(string $engine): bool
    {
        return $engine === 'sqlite';
    }

    /** @return array<string, mixed> */
    public function connectionParams(string $engine, ?string $database = null): array
    {
        self::assertEngine($engine);
        if ($this->isSqlite($engine)) {
            if ($database === null) {
                throw new \InvalidArgumentException('SQLite connections need a database name.');
            }

            return ['driver' => 'pdo_sqlite', 'path' => $this->sqlitePath($database)];
        }

        $dsn = getenv('BENCH_'.strtoupper($engine).'_DSN') ?: self::DEFAULT_DSNS[$engine];
        $params = (new DsnParser(['pdo-pgsql' => 'pdo_pgsql', 'pdo-mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql']))->parse($dsn);
        // Server-level connections use the maintenance database on PostgreSQL and no database on MySQL/MariaDB.
        $params['dbname'] = $database ?? ($engine === 'pgsql' ? 'postgres' : null);
        if ($params['dbname'] === null) {
            unset($params['dbname']);
        }
        if ($engine !== 'pgsql') {
            $params['charset'] = 'utf8mb4';
        }

        return $params;
    }

    /** @param list<Middleware> $middlewares */
    public function connect(string $engine, ?string $database = null, array $middlewares = []): Connection
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares($middlewares);

        return DriverManager::getConnection($this->connectionParams($engine, $database), $configuration);
    }

    /** @param list<string> $entityPaths @param list<Middleware> $middlewares */
    public function createEntityManager(string $engine, string $database, array $entityPaths, array $middlewares = []): EntityManager
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration($entityPaths, true);
        if (PHP_VERSION_ID >= 80400 && method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $configuration->setMiddlewares($middlewares);
        $connection = DriverManager::getConnection($this->connectionParams($engine, $database), $configuration);

        return method_exists(EntityManager::class, 'create')
            ? EntityManager::create($connection, $configuration)
            : new EntityManager($connection, $configuration);
    }

    public function databaseExists(string $engine, string $database): bool
    {
        if ($this->isSqlite($engine)) {
            return is_file($this->sqlitePath($database));
        }

        $server = $this->connect($engine);
        try {
            return in_array($database, $server->createSchemaManager()->listDatabases(), true);
        } finally {
            $server->close();
        }
    }

    public function dropDatabase(string $engine, string $database): void
    {
        if ($this->isSqlite($engine)) {
            $path = $this->sqlitePath($database);
            foreach ([$path, $path.'-journal', $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            return;
        }

        $server = $this->connect($engine);
        try {
            $name = $server->getDatabasePlatform()->quoteSingleIdentifier($database);
            $server->executeStatement($engine === 'pgsql'
                ? sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', $name)
                : sprintf('DROP DATABASE IF EXISTS %s', $name));
        } finally {
            $server->close();
        }
    }

    public function createDatabase(string $engine, string $database): void
    {
        $this->dropDatabase($engine, $database);
        if ($this->isSqlite($engine)) {
            $directory = dirname($this->sqlitePath($database));
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Unable to create the SQLite directory "%s".', $directory));
            }
            touch($this->sqlitePath($database));

            return;
        }

        $server = $this->connect($engine);
        try {
            $name = $server->getDatabasePlatform()->quoteSingleIdentifier($database);
            $server->executeStatement($engine === 'pgsql'
                ? sprintf("CREATE DATABASE %s ENCODING 'UTF8'", $name)
                : sprintf('CREATE DATABASE %s CHARACTER SET utf8mb4 COLLATE utf8mb4_bin', $name));
        } finally {
            $server->close();
        }
    }

    /** Whether the engine can copy a whole database cheaply (PostgreSQL templates, SQLite file copies). */
    public function canCopyDatabase(string $engine): bool
    {
        return $engine === 'pgsql' || $this->isSqlite($engine);
    }

    /** Replaces $target with a copy of $source. All connections to $source must be closed. */
    public function copyDatabase(string $engine, string $source, string $target): void
    {
        if (!$this->canCopyDatabase($engine)) {
            throw new \LogicException(sprintf('Engine "%s" cannot copy databases.', $engine));
        }
        $this->dropDatabase($engine, $target);
        if ($this->isSqlite($engine)) {
            if (!copy($this->sqlitePath($source), $this->sqlitePath($target))) {
                throw new \RuntimeException(sprintf('Unable to copy SQLite database "%s".', $source));
            }

            return;
        }

        $server = $this->connect($engine);
        try {
            $platform = $server->getDatabasePlatform();
            $server->executeStatement(sprintf(
                'CREATE DATABASE %s TEMPLATE %s',
                $platform->quoteSingleIdentifier($target),
                $platform->quoteSingleIdentifier($source),
            ));
        } finally {
            $server->close();
        }
    }

    public function serverVersion(Connection $connection): string
    {
        // DBAL 3 names the class SqlitePlatform, DBAL 4 SQLitePlatform; class names are case-insensitive.
        $platform = $connection->getDatabasePlatform();

        $version = (string) $connection->fetchOne(match (true) {
            $platform instanceof \Doctrine\DBAL\Platforms\SQLitePlatform => 'SELECT sqlite_version()',
            $platform instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform => 'SHOW server_version',
            default => 'SELECT version()',
        });

        // "16.4 (Debian 16.4-1.pgdg120+2)" -> "16.4"; MariaDB keeps its "-MariaDB" suffix.
        return explode(' ', trim($version))[0];
    }

    public function sqlitePath(string $database): string
    {
        $directory = getenv('BENCH_SQLITE_DIR') ?: dirname(__DIR__, 2).'/var';

        return rtrim($directory, '/').'/'.$database.'.sqlite';
    }
}
