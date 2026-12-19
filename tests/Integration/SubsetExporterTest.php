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
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;

final class SubsetExporterTest extends TestCase
{
    private EntityManager $entityManager;
    private string $outputDirectory;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $this->outputDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'subset-export-'.bin2hex(random_bytes(6));
        $this->entityManager = $this->createEntityManager();
        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        $this->entityManager->persist(new Country('Exampleland'));
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->isOpen()) {
            $this->entityManager->close();
        }
        $csvDirectory = $this->outputDirectory.DIRECTORY_SEPARATOR.'country-csv';
        $csvFile = $csvDirectory.DIRECTORY_SEPARATOR.'countries.csv';
        if (is_file($csvFile)) {
            unlink($csvFile);
        }
        if (is_dir($csvDirectory)) {
            rmdir($csvDirectory);
        }
        $sqlFile = $this->outputDirectory.DIRECTORY_SEPARATOR.'country-sql.sql';
        if (is_file($sqlFile)) {
            unlink($sqlFile);
        }
        $bothCsvDirectory = $this->outputDirectory.DIRECTORY_SEPARATOR.'country-both';
        $bothCsvFile = $bothCsvDirectory.DIRECTORY_SEPARATOR.'countries.csv';
        if (is_file($bothCsvFile)) {
            unlink($bothCsvFile);
        }
        if (is_dir($bothCsvDirectory)) {
            rmdir($bothCsvDirectory);
        }
        $bothSqlFile = $this->outputDirectory.DIRECTORY_SEPARATOR.'country-both.sql';
        if (is_file($bothSqlFile)) {
            unlink($bothSqlFile);
        }
        if (is_dir($this->outputDirectory)) {
            rmdir($this->outputDirectory);
        }
    }

    public function testExportsSqlAndCsvAndResolvesFormatSpecificPaths(): void
    {
        $dumper = $this->createDumper();
        $selection = [new EntitySelection(Country::class, ids: [1])];

        $sql = $dumper->dump(new DumpConfig('country-sql', entities: $selection));
        $csv = $dumper->dump(new DumpConfig('country-csv', entities: $selection, format: 'csv'));

        self::assertSame('sql', $sql->format);
        self::assertSame($this->outputDirectory.DIRECTORY_SEPARATOR.'country-sql.sql', $sql->file);
        self::assertFileExists($sql->file);
        self::assertStringContainsString('INSERT INTO countries', (string) file_get_contents($sql->file));
        self::assertSame('csv', $csv->format);
        self::assertSame($this->outputDirectory.DIRECTORY_SEPARATOR.'country-csv', $csv->file);
        self::assertSame([
            ['id', 'name'],
            ['1', 'Exampleland'],
        ], $this->readCsv($csv->file.DIRECTORY_SEPARATOR.'countries.csv'));
    }

    public function testUnknownFormatFailsBeforeAccessingManager(): void
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects(self::never())->method('getManager');
        $dumper = new SubsetDumper(new GraphCollector(new MappingAccessor()), new SqlWriter(), $registry, $this->outputDirectory);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown dump format "invalid". Available formats: csv, sql.');
        $dumper->dump(new DumpConfig('unknown', entities: [Country::class], format: 'invalid'));
    }

    public function testExportsSeveralFormatsFromOneDumpGraph(): void
    {
        $result = $this->createDumper()->dump(new DumpConfig(
            'country-both',
            entities: [new EntitySelection(Country::class, ids: [1])],
            format: ['sql', 'csv'],
        ));

        self::assertSame('sql', $result->format);
        self::assertSame($this->outputDirectory.DIRECTORY_SEPARATOR.'country-both.sql', $result->file);
        self::assertSame([
            'sql' => $this->outputDirectory.DIRECTORY_SEPARATOR.'country-both.sql',
            'csv' => $this->outputDirectory.DIRECTORY_SEPARATOR.'country-both',
        ], $result->outputs);
        self::assertFileExists($result->outputs['sql']);
        self::assertSame([
            ['id', 'name'],
            ['1', 'Exampleland'],
        ], $this->readCsv($result->outputs['csv'].DIRECTORY_SEPARATOR.'countries.csv'));
    }

    public function testDryRunCollectsWithoutWritingOutput(): void
    {
        $result = $this->createDumper()->dump(
            new DumpConfig('country-preview', entities: [new EntitySelection(Country::class, ids: [1])]),
            dryRun: true,
        );

        self::assertTrue($result->dryRun);
        self::assertSame(1, $result->recordCount);
        self::assertFileDoesNotExist($result->file);
    }

    public function testMultipleFormatsRejectSingleConfiguredOutputFileBeforeManagerLookup(): void
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects(self::never())->method('getManager');
        $dumper = new SubsetDumper(new GraphCollector(new MappingAccessor()), new SqlWriter(), $registry);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot write multiple formats to a single configured output_file');
        $dumper->dump(new DumpConfig(
            'single-file',
            entities: [Country::class],
            outputFile: '/tmp/single-output.sql',
            format: ['sql', 'csv'],
        ));
    }

    public function testSchemaValidationFailsBeforeAnySelectedFormatWrites(): void
    {
        $dumper = $this->createDumper();
        $sqlFile = $this->outputDirectory.DIRECTORY_SEPARATOR.'country-schema.sql';

        try {
            $dumper->dump(
                new DumpConfig('country-schema', entities: [Country::class], format: ['sql', 'csv']),
                schema: SubsetDumper::SCHEMA_FULL,
            );
            self::fail('CSV schema validation should reject the multi-format dump.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('CSV export does not support schema output.', $exception->getMessage());
        }

        self::assertFileDoesNotExist($sqlFile);
    }

    private function createDumper(): SubsetDumper
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->entityManager);

        return new SubsetDumper(new GraphCollector(new MappingAccessor()), new SqlWriter(), $registry, $this->outputDirectory);
    }

    /** @return list<list<string|null>> */
    private function readCsv(string $file): array
    {
        $handle = fopen($file, 'rb');
        self::assertNotFalse($handle);
        $rows = [];
        try {
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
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