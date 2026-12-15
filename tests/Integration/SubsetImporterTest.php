<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Dumper\SubsetImporter;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;

final class SubsetImporterTest extends TestCase
{
    private EntityManager $entityManager;
    private string $inputDirectory;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $this->inputDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'safe-import-'.bin2hex(random_bytes(6));
        if (!mkdir($this->inputDirectory, 0775, true) && !is_dir($this->inputDirectory)) {
            throw new \RuntimeException(sprintf('Unable to create test directory "%s".', $this->inputDirectory));
        }

        $this->entityManager = $this->createEntityManager();
        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        $this->entityManager->getConnection()->executeStatement('PRAGMA foreign_keys=ON');
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->isOpen()) {
            $this->entityManager->close();
        }
        if (isset($this->inputDirectory)) {
            $file = $this->inputDirectory.DIRECTORY_SEPARATOR.'orders.sql';
            if (is_file($file)) {
                unlink($file);
            }
            if (is_dir($this->inputDirectory)) {
                rmdir($this->inputDirectory);
            }
        }
    }

    public function testImportsOutOfOrderRowsAndRestoresForeignKeyChecks(): void
    {
        $this->writeDump();

        $result = $this->createImporter()->import($this->dumpConfig(['csv', 'sql']), $this->inputDirectory);
        $connection = $this->entityManager->getConnection();

        self::assertSame(2, $result->statementCount);
        self::assertSame('Example; -- country', $connection->fetchOne('SELECT name FROM countries WHERE id = 20'));
        self::assertSame("Main; street\n-- still part of the value", $connection->fetchOne('SELECT street FROM addresses WHERE id = 10'));
        self::assertSame(1, (int) $connection->fetchOne('PRAGMA foreign_keys'));
    }

    public function testRejectsNonSqlDumpFormatClearly(): void
    {
        $dump = new DumpConfig('csv-dump', entities: [Country::class], format: 'csv');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot import dump "csv-dump" in "csv" format; only SQL dumps can be imported.');
        $this->createImporter()->import($dump, $this->inputDirectory);
    }

    public function testImportWithForeignKeysEnabledFailsForOutOfOrderRows(): void
    {
        $this->writeDump();

        try {
            $this->createImporter()->import($this->dumpConfig(), $this->inputDirectory, false);
            self::fail('Import should fail while foreign-key checks are enabled.');
        } catch (\Throwable $exception) {
            self::assertStringContainsString('foreign key constraint failed', strtolower($exception->getMessage()));
        }

        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('PRAGMA foreign_keys'));
    }

    public function testDataStatementsShareOneTransactionThatIsRolledBackOnFailure(): void
    {
        file_put_contents($this->inputDirectory.DIRECTORY_SEPARATOR.'orders.sql', <<<'SQL'
INSERT INTO countries (id, name) VALUES (1, 'First');
INSERT INTO countries (id, name) VALUES (1, 'Duplicate');
SQL);

        try {
            $this->createImporter()->import($this->dumpConfig(), $this->inputDirectory);
            self::fail('The duplicate primary key should abort the import.');
        } catch (\Throwable) {
        }

        $connection = $this->entityManager->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM countries'));
        self::assertFalse($connection->isTransactionActive());
        self::assertSame(1, (int) $connection->fetchOne('PRAGMA foreign_keys'));
    }

    public function testDumpsWithTheirOwnTransactionAndMultiRowInsertsAreExecutedAsTheyAre(): void
    {
        file_put_contents($this->inputDirectory.DIRECTORY_SEPARATOR.'orders.sql', <<<'SQL'
CREATE TABLE extra_notes (id INTEGER PRIMARY KEY, note VARCHAR(20));
BEGIN;
INSERT INTO countries (id, name) VALUES
(1, 'One'),
(2, 'Two; still two');
INSERT INTO extra_notes (id, note) VALUES (1, 'note');
COMMIT;
SQL);

        $result = $this->createImporter()->import($this->dumpConfig(), $this->inputDirectory);
        $connection = $this->entityManager->getConnection();

        self::assertSame(5, $result->statementCount);
        self::assertSame(['One', 'Two; still two'], $connection->fetchFirstColumn('SELECT name FROM countries ORDER BY id'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM extra_notes'));
        self::assertFalse($connection->isTransactionActive());
    }

    public function testStreamingParserMatchesTheReferenceParserAtEveryChunkBoundary(): void
    {
        $statements = new \ReflectionMethod(SubsetImporter::class, 'statements');
        $importer = $this->createImporter();
        $alphabet = ["'", '"', '`', '[', ']', ';', '-', '-', "\n", 'a', 'b', ' ', '1'];
        mt_srand(20261212);

        for ($iteration = 0; $iteration < 300; ++$iteration) {
            $sql = '';
            for ($index = 0, $length = mt_rand(0, 80); $index < $length; ++$index) {
                $sql .= $alphabet[mt_rand(0, count($alphabet) - 1)];
            }
            $expected = $this->referenceSplit($sql);

            foreach ([1, 2, 3, 5, 1048576] as $chunkSize) {
                $handle = fopen('php://memory', 'w+b');
                fwrite($handle, $sql);
                rewind($handle);
                $actual = iterator_to_array($statements->invoke($importer, $handle, $chunkSize), false);
                fclose($handle);

                self::assertSame($expected, $actual, sprintf('Chunk size %d, input %s', $chunkSize, json_encode($sql)));
            }
        }
    }

    /**
     * The byte-by-byte parser used before the streaming parser, kept as the reference behaviour.
     *
     * @return list<string>
     */
    private function referenceSplit(string $sql): array
    {
        $statements = [];
        $statement = '';
        $quote = null;
        $length = strlen($sql);
        $append = static function (string $statement) use (&$statements): void {
            $statement = trim($statement);
            if ($statement !== '') {
                $statements[] = $statement;
            }
        };

        for ($i = 0; $i < $length; ++$i) {
            $character = $sql[$i];
            $next = $sql[$i + 1] ?? null;

            if ($quote !== null) {
                $statement .= $character;
                if ($quote === '[' && $character === ']') {
                    if ($next === ']') {
                        $statement .= $next;
                        ++$i;
                    } else {
                        $quote = null;
                    }
                } elseif ($quote !== '[' && $character === $quote) {
                    if ($next === $quote) {
                        $statement .= $next;
                        ++$i;
                    } else {
                        $quote = null;
                    }
                }

                continue;
            }

            if ($character === '-' && $next === '-') {
                while ($i < $length && $sql[$i] !== "\n") {
                    ++$i;
                }
                $statement .= "\n";

                continue;
            }

            if (in_array($character, ["'", '"', '`', '['], true)) {
                $quote = $character;
                $statement .= $character;

                continue;
            }

            if ($character === ';') {
                $append($statement);
                $statement = '';

                continue;
            }

            $statement .= $character;
        }
        $append($statement);

        return $statements;
    }

    private function writeDump(): void
    {
        $sql = <<<'SQL'
-- A comment with a quote ' and a semicolon ; must not change parsing.
PRAGMA foreign_keys=OFF;
INSERT INTO addresses (id, street, country_id) VALUES (10, 'Main; street
-- still part of the value', 20);
INSERT INTO countries (id, name) VALUES (20, 'Example; -- country');
PRAGMA foreign_keys=ON;
SQL;

        file_put_contents($this->inputDirectory.DIRECTORY_SEPARATOR.'orders.sql', $sql);
    }

    private function createImporter(): SubsetImporter
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->entityManager);
        $subsetDumper = new SubsetDumper(
            new GraphCollector(new MappingAccessor()),
            new SqlWriter(),
            $registry,
        );

        return new SubsetImporter($registry, $subsetDumper, new SqlWriter());
    }

    /** @param string|list<string>|null $format */
    private function dumpConfig(string|array|null $format = null): DumpConfig
    {
        return new DumpConfig('orders', entities: [Country::class], outputDirectory: '/unused', format: $format);
    }

    private function createEntityManager(): EntityManager
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Fixtures/Entity'], true);
        if (PHP_VERSION_ID >= 80400 && method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);

        return method_exists(EntityManager::class, 'create')
            ? EntityManager::create($connection, $configuration)
            : new EntityManager($connection, $configuration);
    }
}