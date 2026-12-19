<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Dumper;

use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\Record;
use Vagabit\SubsetBundle\Dumper\SqlWriter;

final class SqlWriterTest extends TestCase
{
    public function testWritesQuotedLiteralsAndSqliteBinaryValues(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('one', 'sample', [
            'id' => 7,
            'active' => true,
            'optional' => null,
            'label' => "O'Reilly",
            'payload' => "\x00\xFF",
        ], [], [], false, ['payload']));

        $sql = (new SqlWriter())->write($graph, self::sqlitePlatform(), new DumpOptions(disableForeignKeys: false));

        self::assertStringContainsString('INSERT INTO "sample"', $sql);
        self::assertStringContainsString("'O''Reilly'", $sql);
        self::assertStringContainsString("X'00FF'", $sql);
        self::assertStringContainsString('NULL', $sql);
    }

    public function testWritesMetadataInHeaderAndSkipsEmptyValues(): void
    {
        $sql = (new SqlWriter())->write(
            new DumpGraph(),
            self::sqlitePlatform(),
            new DumpOptions(disableForeignKeys: false),
            metadata: [
                'Database' => 'app',
                'Host' => "db.example\n-- injected",
                'Port' => null,
                'Empty' => '',
            ],
        );

        self::assertStringContainsString("-- Database: app\n-- Host: db.example -- injected\n-- Records: 0", $sql);
        self::assertStringNotContainsString('-- Port:', $sql);
        self::assertStringNotContainsString('-- Empty:', $sql);
    }

    public function testOmitsHeaderWhenDisabled(): void
    {
        $sql = (new SqlWriter())->write(
            new DumpGraph(),
            self::sqlitePlatform(),
            new DumpOptions(disableForeignKeys: false, header: DumpOptions::HEADER_NONE),
            metadata: ['Database' => 'app'],
        );

        self::assertSame('', $sql);
    }

    public function testWritesRichHeaderAndPerTableCounts(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('one', 'orders', ['id' => 1], identifierColumns: ['id']));
        $graph->add(new Record('two', 'orders', ['id' => 2], identifierColumns: ['id']));
        $graph->add(new Record('one-user', 'users', ['id' => 1], identifierColumns: ['id']));

        $sql = (new SqlWriter())->write(
            $graph,
            self::sqlitePlatform(),
            new DumpOptions(disableForeignKeys: false, header: DumpOptions::HEADER_RICH),
            metadata: [
                'Generated At' => '2026-12-19T16:14:00Z',
                'Bundle Version' => '1.2.1',
                'PHP Version' => '8.4.0',
                'Config Hash' => 'abc123',
            ],
        );

        self::assertStringContainsString('-- Generated At: 2026-12-19T16:14:00Z', $sql);
        self::assertStringContainsString('-- Bundle Version: 1.2.1', $sql);
        self::assertStringContainsString('-- PHP Version: 8.4.0', $sql);
        self::assertStringContainsString('-- Config Hash: abc123', $sql);
        self::assertStringContainsString('-- Records per table: orders: 2, users: 1', $sql);
    }

    public function testWritesDeferredUpdatesAfterInsertsAndBeforeCommit(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('one', 'accounts', ['id' => 1, 'manager_id' => 2], [], ['id']));
        $graph->add(new Record('two', 'accounts', ['id' => 2, 'manager_id' => 1], [], ['id']));
        $graph->addDependency('one', 'two', ['manager_id'], true);
        $graph->addDependency('two', 'one', ['manager_id'], true);

        $sql = (new SqlWriter())->write($graph, self::sqlitePlatform(), new DumpOptions(disableForeignKeys: false, transaction: true));
        $secondInsert = strpos($sql, 'INSERT INTO "accounts" ("id", "manager_id") VALUES (2, NULL);');
        $firstUpdate = strpos($sql, 'UPDATE "accounts" SET "manager_id" = 2 WHERE "id" = 1;');
        $secondUpdate = strpos($sql, 'UPDATE "accounts" SET "manager_id" = 1 WHERE "id" = 2;');
        $commit = strpos($sql, 'COMMIT;');

        self::assertNotFalse($secondInsert);
        self::assertNotFalse($firstUpdate);
        self::assertNotFalse($secondUpdate);
        self::assertNotFalse($commit);
        self::assertLessThan($firstUpdate, $secondInsert);
        self::assertLessThan($secondUpdate, $firstUpdate);
        self::assertLessThan($commit, $secondUpdate);
    }

    public function testWritesModifiedRowsAsIdentifierUpdatesBetweenInsertBatches(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('one', 'accounts', ['tenant_id' => 7, 'id' => 1, 'name' => 'New one'], identifierColumns: ['tenant_id', 'id']));
        $graph->add(new Record('two', 'accounts', ['tenant_id' => 7, 'id' => 2, 'name' => 'Updated two', 'active' => false], identifierColumns: ['tenant_id', 'id']));
        $graph->add(new Record('three', 'accounts', ['tenant_id' => 7, 'id' => 3, 'name' => 'New three'], identifierColumns: ['tenant_id', 'id']));

        $sql = (new SqlWriter())->write(
            $graph,
            self::sqlitePlatform(),
            new DumpOptions(disableForeignKeys: false, insertBatchSize: 10),
            updateKeys: ['two' => true],
        );

        $firstInsert = strpos($sql, 'INSERT INTO "accounts" ("tenant_id", "id", "name") VALUES (7, 1, \'New one\');');
        $update = strpos($sql, 'UPDATE "accounts" SET "name" = \'Updated two\', "active" = 0 WHERE "tenant_id" = 7 AND "id" = 2;');
        $secondInsert = strpos($sql, 'INSERT INTO "accounts" ("tenant_id", "id", "name") VALUES (7, 3, \'New three\');');

        self::assertNotFalse($firstInsert);
        self::assertNotFalse($update);
        self::assertNotFalse($secondInsert);
        self::assertLessThan($update, $firstInsert);
        self::assertLessThan($secondInsert, $update);
        self::assertSame(2, substr_count($sql, 'INSERT INTO "accounts"'));
    }

    public function testRejectsDeferredUpdatesWithoutIdentifierColumns(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('one', 'accounts', ['manager_id' => 2]));
        $graph->add(new Record('two', 'accounts', ['manager_id' => 1]));
        $graph->addDependency('one', 'two', ['manager_id'], true);
        $graph->addDependency('two', 'one', ['manager_id'], true);

        $this->expectException(\LogicException::class);
        (new SqlWriter())->write($graph, self::sqlitePlatform(), new DumpOptions(disableForeignKeys: false));
    }

    public function testWritesSchemaStatementsBeforeForeignKeySetup(): void
    {
        $sql = (new SqlWriter())->write(
            new DumpGraph(),
            self::sqlitePlatform(),
            new DumpOptions(disableForeignKeys: true),
            ['CREATE TABLE "sample" ("id" INTEGER)'],
        );

        self::assertLessThan(strpos($sql, '-- Schema'), strpos($sql, '-- Generated by Vagabit Subset Bundle.'));
        self::assertLessThan(strpos($sql, 'PRAGMA foreign_keys=OFF;'), strpos($sql, '-- Schema'));
        self::assertStringContainsString('CREATE TABLE "sample" ("id" INTEGER);', $sql);
    }

    public function testGroupsConsecutiveRowsIntoMultiRowInsertsWhenEnabled(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('c1', 'countries', ['id' => 1, 'name' => 'One']));
        $graph->add(new Record('c2', 'countries', ['id' => 2, 'name' => 'Two']));
        $graph->add(new Record('c3', 'countries', ['id' => 3, 'name' => 'Three']));
        $graph->add(new Record('d1', 'documents', ['id' => 1, 'payload' => "\x01"], [], [], false, ['payload']));
        $graph->add(new Record('c4', 'countries', ['id' => 4, 'name' => 'Four']));
        $graph->add(new Record('c5', 'countries', ['id' => 5]));

        $sql = (new SqlWriter())->write($graph, self::sqlitePlatform(), new DumpOptions(disableForeignKeys: false, insertBatchSize: 2));

        // The graph emits independent rows table by table, so c4 joins the other countries. A batch never crosses
        // another table or a different column list, and never exceeds the batch size.
        self::assertStringContainsString("INSERT INTO \"countries\" (\"id\", \"name\") VALUES\n(1, 'One'),\n(2, 'Two');\n", $sql);
        self::assertStringContainsString("INSERT INTO \"countries\" (\"id\", \"name\") VALUES\n(3, 'Three'),\n(4, 'Four');\n", $sql);
        self::assertStringContainsString("INSERT INTO \"countries\" (\"id\") VALUES (5);\n", $sql);
        self::assertStringContainsString("INSERT INTO \"documents\" (\"id\", \"payload\") VALUES (1, X'01');\n", $sql);
        self::assertSame(4, substr_count($sql, 'INSERT INTO'));
    }

    public function testDefaultBatchSizeAndOracleKeepOneRowPerInsert(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('c1', 'countries', ['id' => 1]));
        $graph->add(new Record('c2', 'countries', ['id' => 2]));

        $default = (new SqlWriter())->write($graph, self::sqlitePlatform(), new DumpOptions(disableForeignKeys: false));
        $oracle = (new SqlWriter())->write($graph, new OraclePlatform(), new DumpOptions(disableForeignKeys: false, insertBatchSize: 100));

        self::assertSame(2, substr_count($default, 'INSERT INTO'));
        self::assertSame(2, substr_count($oracle, 'INSERT INTO'));
    }

    public function testSqlServerWrapsEachBatchWithIdentityInsert(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('a1', 'accounts', ['id' => 1], [], ['id'], true));
        $graph->add(new Record('a2', 'accounts', ['id' => 2], [], ['id'], true));

        $sql = (new SqlWriter())->write($graph, new SQLServerPlatform(), new DumpOptions(disableForeignKeys: false, insertBatchSize: 10));

        self::assertStringContainsString("SET IDENTITY_INSERT [accounts] ON;\nINSERT INTO [accounts] ([id]) VALUES\n(1),\n(2);\nSET IDENTITY_INSERT [accounts] OFF;\n", $sql);
    }

    public function testStreamsTheSameOutputAsWrite(): void
    {
        $graph = new DumpGraph();
        for ($index = 1; $index <= 20000; ++$index) {
            $graph->add(new Record('c'.$index, 'countries', ['id' => $index, 'name' => str_repeat('x', 60)]));
        }
        $writer = new SqlWriter();
        $options = new DumpOptions(disableForeignKeys: true);

        $stream = fopen('php://memory', 'w+b');
        $writer->writeTo($stream, $graph, self::sqlitePlatform(), $options);
        rewind($stream);
        $streamed = stream_get_contents($stream);
        fclose($stream);

        // Larger than the write buffer, so it was flushed several times.
        self::assertGreaterThan(1048576, strlen($streamed));
        self::assertSame($writer->write($graph, self::sqlitePlatform(), $options), $streamed);
    }

    #[DataProvider('platformProvider')]
    public function testGeneratesDialectSpecificForeignKeyStatements(object $platform, string $disable, string $enable): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('one', 'sample', ['id' => 1]));
        $sql = (new SqlWriter())->write($graph, $platform, new DumpOptions(disableForeignKeys: true));

        self::assertStringContainsString($disable, $sql);
        self::assertStringContainsString($enable, $sql);
    }

    public static function platformProvider(): iterable
    {
        yield 'mysql' => [new MySQLPlatform(), 'SET FOREIGN_KEY_CHECKS=0;', 'SET FOREIGN_KEY_CHECKS=1;'];
        yield 'postgresql' => [new PostgreSQLPlatform(), 'session_replication_role = replica', 'session_replication_role = origin'];
        yield 'sqlite' => [self::sqlitePlatform(), 'PRAGMA foreign_keys=OFF;', 'PRAGMA foreign_keys=ON;'];
        yield 'sql server' => [new SQLServerPlatform(), 'NOCHECK CONSTRAINT ALL', 'WITH CHECK CHECK CONSTRAINT ALL'];
        yield 'oracle' => [new OraclePlatform(), 'constraints must be declared DEFERRABLE', 'constraints must be declared DEFERRABLE'];
    }

    private static function sqlitePlatform(): object
    {
        $class = class_exists(SQLitePlatform::class)
            ? SQLitePlatform::class
            : 'Doctrine\\DBAL\\Platforms\\SqlitePlatform';

        return new $class();
    }
}