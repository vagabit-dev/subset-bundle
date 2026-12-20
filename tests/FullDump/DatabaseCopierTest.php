<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\FullDump;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Vagabit\SubsetBundle\FullDump\Copy\MysqlCopier;
use Vagabit\SubsetBundle\FullDump\Copy\PostgresCopier;
use Vagabit\SubsetBundle\FullDump\Copy\ProcessRunnerInterface;
use Vagabit\SubsetBundle\FullDump\Copy\SqliteCopier;

final class DatabaseCopierTest extends TestCase
{
    public function testPostgresAndMysqlPasswordsArePassedOnlyThroughEnvironment(): void
    {
        $runner = new class implements ProcessRunnerInterface {
            /** @var list<array{command: list<string>, environment: array<string, string|null>, inputFile: ?string}> */
            public array $calls = [];

            public function run(array $command, array $environment, OutputInterface $output, ?string $inputFile = null): void
            {
                $this->calls[] = ['command' => $command, 'environment' => $environment, 'inputFile' => $inputFile];
            }
        };
        $output = new BufferedOutput();
        $postgresSource = $this->connection(new PostgreSQLPlatform(), [
            'driver' => 'pdo_pgsql', 'host' => 'source-host', 'port' => 5432, 'user' => 'source-user', 'password' => 'pg-secret', 'dbname' => 'source_db',
        ]);
        $postgresTarget = $this->connection(new PostgreSQLPlatform(), [
            'driver' => 'pdo_pgsql', 'host' => 'target-host', 'port' => 5432, 'user' => 'target-user', 'password' => 'pg-target-secret', 'dbname' => 'target_db',
        ]);

        (new PostgresCopier($runner))->copy($postgresSource, $postgresTarget, $output);

        self::assertCount(2, $runner->calls);
        self::assertSame('pg-secret', $runner->calls[0]['environment']['PGPASSWORD']);
        self::assertSame('pg-target-secret', $runner->calls[1]['environment']['PGPASSWORD']);
        self::assertStringNotContainsString('pg-secret', implode(' ', $runner->calls[0]['command']));
        self::assertStringNotContainsString('pg-target-secret', implode(' ', $runner->calls[1]['command']));
        self::assertSame('source_db', $runner->calls[0]['environment']['PGDATABASE']);
        self::assertStringContainsString('--dbname=target_db', implode(' ', $runner->calls[1]['command']));

        $runner->calls = [];
        $mysqlSource = $this->connection(new MySQLPlatform(), [
            'driver' => 'pdo_mysql', 'host' => 'source-host', 'port' => 3306, 'user' => 'source-user', 'password' => 'mysql-secret', 'dbname' => 'source_db',
        ]);
        $mysqlTarget = $this->connection(new MySQLPlatform(), [
            'driver' => 'pdo_mysql', 'host' => 'target-host', 'port' => 3306, 'user' => 'target-user', 'password' => 'mysql-target-secret', 'dbname' => 'target_db',
        ]);

        (new MysqlCopier($runner))->copy($mysqlSource, $mysqlTarget, $output);

        self::assertCount(2, $runner->calls);
        self::assertSame('mysql-secret', $runner->calls[0]['environment']['MYSQL_PWD']);
        self::assertSame('mysql-target-secret', $runner->calls[1]['environment']['MYSQL_PWD']);
        self::assertStringNotContainsString('mysql-secret', implode(' ', $runner->calls[0]['command']));
        self::assertStringNotContainsString('mysql-target-secret', implode(' ', $runner->calls[1]['command']));
        self::assertSame($runner->calls[0]['command'][0], 'mysqldump');
        self::assertSame($runner->calls[1]['command'][0], 'mysql');
        self::assertSame('--result-file='.$runner->calls[1]['inputFile'], $runner->calls[0]['command'][9]);
    }

    public function testSqliteCopyReplacesTargetWithAConsistentDatabaseCopy(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $sourcePath = tempnam(sys_get_temp_dir(), 'vagabit-source-');
        $targetPath = tempnam(sys_get_temp_dir(), 'vagabit-target-');
        if ($sourcePath === false || $targetPath === false) {
            self::fail('Unable to allocate temporary SQLite files.');
        }
        $source = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $sourcePath]);
        $target = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $targetPath]);

        try {
            $source->executeStatement('CREATE TABLE customers (id INTEGER PRIMARY KEY, email TEXT NOT NULL)');
            $source->insert('customers', ['id' => 1, 'email' => 'source@example.test']);
            $target->executeStatement('CREATE TABLE old_target (id INTEGER PRIMARY KEY)');

            (new SqliteCopier())->copy($source, $target, new BufferedOutput());

            self::assertSame('source@example.test', $target->fetchOne('SELECT email FROM customers WHERE id = 1'));
            self::assertSame(0, (int) $target->fetchOne("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'old_target'"));
        } finally {
            $source->close();
            $target->close();
            foreach ([$sourcePath, $targetPath, $sourcePath.'-wal', $sourcePath.'-shm', $targetPath.'-wal', $targetPath.'-shm'] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    /** @param array<string, mixed> $params */
    private function connection(object $platform, array $params): Connection
    {
        $connection = $this->createMock(Connection::class);
        $schemaManager = $this->getMockBuilder(AbstractSchemaManager::class)->disableOriginalConstructor()->getMock();
        $schemaManager->method('listTableNames')->willReturn([]);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('getParams')->willReturn($params);
        $connection->method('createSchemaManager')->willReturn($schemaManager);

        return $connection;
    }
}