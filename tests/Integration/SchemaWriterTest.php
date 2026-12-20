<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\Record;
use Vagabit\SubsetBundle\Dumper\SchemaWriter;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;

final class SchemaWriterTest extends TestCase
{
    private EntityManager $entityManager;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $this->entityManager = $this->createEntityManager();
        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->isOpen()) {
            $this->entityManager->close();
        }
    }

    public function testFullSchemaIncludesEveryMappedTableAndImportsWithDumpIntoEmptyDatabase(): void
    {
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $mappedTables = (new SchemaTool($this->entityManager))->getSchemaFromMetadata($metadata)->getTables();
        $schemaStatements = (new SchemaWriter())->createStatements($this->entityManager);
        $createTableStatements = array_filter($schemaStatements, static fn (string $statement): bool => str_starts_with(strtoupper($statement), 'CREATE TABLE'));

        self::assertCount(count($mappedTables), $createTableStatements);

        $graph = new DumpGraph();
        $graph->add(new Record('country', 'countries', ['id' => 1, 'name' => 'Exampleland']));
        $sql = (new SqlWriter())->write(
            $graph,
            $this->entityManager->getConnection()->getDatabasePlatform(),
            new DumpOptions(disableForeignKeys: false),
            $schemaStatements,
        );

        $target = $this->createEntityManager();
        try {
            $this->executeSql($target, $sql);
            self::assertSame('Exampleland', $target->getConnection()->fetchOne('SELECT name FROM countries WHERE id = 1'));
        } finally {
            $target->close();
        }
    }

    public function testInvolvedSchemaIncludesOnlyRecordTablesAndDropsForeignKeysToExcludedTables(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('address', 'addresses', ['id' => 1, 'street' => 'Main Street', 'country_id' => 1]));

        $schemaStatements = (new SchemaWriter())->createStatements($this->entityManager, $graph);
        $createTableStatements = array_values(array_filter(
            $schemaStatements,
            static fn (string $statement): bool => str_starts_with(strtoupper($statement), 'CREATE TABLE'),
        ));

        self::assertCount(1, $createTableStatements);
        self::assertStringContainsString('addresses', strtolower($createTableStatements[0]));
        self::assertStringNotContainsString('references countries', strtolower(implode("\n", $schemaStatements)));

        $sql = (new SqlWriter())->write(
            $graph,
            $this->entityManager->getConnection()->getDatabasePlatform(),
            new DumpOptions(disableForeignKeys: false),
            $schemaStatements,
        );
        $target = $this->createEntityManager();
        try {
            $this->executeSql($target, $sql);
            self::assertSame('Main Street', $target->getConnection()->fetchOne('SELECT street FROM addresses WHERE id = 1'));
        } finally {
            $target->close();
        }
    }

    public function testInvolvedSchemaIncludesIntrospectedUnmappedTableAndRemovesExcludedForeignKeys(): void
    {
        $this->createUnmappedSupportTable();
        $graph = new DumpGraph();
        $graph->add(new Record(
            'table:legacy_support:1',
            'legacy_support',
            ['id' => 1, 'country_id' => 999, 'payload' => 'support'],
            [],
            ['id'],
        ));

        $schemaStatements = (new SchemaWriter())->createStatements($this->entityManager, $graph);
        $createTableStatements = array_values(array_filter(
            $schemaStatements,
            static fn (string $statement): bool => str_starts_with(strtoupper($statement), 'CREATE TABLE'),
        ));

        self::assertCount(1, $createTableStatements);
        self::assertStringContainsString('legacy_support', strtolower($createTableStatements[0]));
        self::assertStringNotContainsString('references countries', strtolower(implode("\n", $schemaStatements)));

        $sql = (new SqlWriter())->write(
            $graph,
            $this->entityManager->getConnection()->getDatabasePlatform(),
            new DumpOptions(disableForeignKeys: false),
            $schemaStatements,
        );
        $target = $this->createEntityManager();
        try {
            $this->executeSql($target, $sql);
            self::assertSame('support', $target->getConnection()->fetchOne('SELECT payload FROM legacy_support WHERE id = 1'));
        } finally {
            $target->close();
        }
    }

    public function testFullSchemaIncludesUnmappedTablesPresentInTheDumpGraph(): void
    {
        $this->createUnmappedSupportTable();
        $graph = new DumpGraph();
        $graph->add(new Record(
            'table:legacy_support:1',
            'legacy_support',
            ['id' => 1, 'country_id' => 1, 'payload' => 'support'],
            [],
            ['id'],
        ));
        $mappedTables = (new SchemaTool($this->entityManager))
            ->getSchemaFromMetadata($this->entityManager->getMetadataFactory()->getAllMetadata())
            ->getTables();

        $schemaStatements = (new SchemaWriter())->createStatements($this->entityManager, graph: $graph);
        $createTableStatements = array_values(array_filter(
            $schemaStatements,
            static fn (string $statement): bool => str_starts_with(strtoupper($statement), 'CREATE TABLE'),
        ));

        self::assertCount(count($mappedTables) + 1, $createTableStatements);
        self::assertStringContainsString('legacy_support', strtolower(implode("\n", $createTableStatements)));
        self::assertStringContainsString('references countries', strtolower(implode("\n", $createTableStatements)));
    }

    public function testUnmappedColumnsCanBeEnabledWithMatchingSchema(): void
    {
        $this->entityManager->getConnection()->executeStatement('ALTER TABLE countries ADD legacy_code VARCHAR(32)');
        $country = new Country('Exampleland');
        $this->entityManager->persist($country);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement("UPDATE countries SET legacy_code = 'LEGACY' WHERE name = 'Exampleland'");

        $dump = new DumpConfig(
            'unmapped-enabled',
            entities: [new EntitySelection(Country::class, ids: [1])],
            options: new DumpOptions(dumpUnmappedColumns: true),
        );
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $record = array_values($graph->records())[0];
        $schemaStatements = (new SchemaWriter())->createStatements($this->entityManager, $graph);

        self::assertSame('LEGACY', $record->columns['legacy_code']);
        self::assertStringContainsString('legacy_code', strtolower(implode("\n", $schemaStatements)));

        $sql = (new SqlWriter())->write($graph, $this->entityManager->getConnection()->getDatabasePlatform(), $dump->options, $schemaStatements);
        $target = $this->createEntityManager();
        try {
            $this->executeSql($target, $sql);
            self::assertSame('LEGACY', $target->getConnection()->fetchOne('SELECT legacy_code FROM countries WHERE id = 1'));
        } finally {
            $target->close();
        }
    }

    public function testUnmappedColumnsAreOmittedFromRecordsAndSchemaWhenDisabled(): void
    {
        $this->entityManager->getConnection()->executeStatement('ALTER TABLE countries ADD legacy_code VARCHAR(32)');
        $country = new Country('Exampleland');
        $this->entityManager->persist($country);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement("UPDATE countries SET legacy_code = 'LEGACY' WHERE name = 'Exampleland'");

        $dump = new DumpConfig(
            'unmapped-disabled',
            entities: [new EntitySelection(Country::class, ids: [1])],
            options: new DumpOptions(dumpUnmappedColumns: false),
        );
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $record = array_values($graph->records())[0];
        $schemaStatements = (new SchemaWriter())->createStatements($this->entityManager, $graph, false);

        self::assertArrayNotHasKey('legacy_code', $record->columns);
        self::assertStringNotContainsString('legacy_code', strtolower(implode("\n", $schemaStatements)));

        $sql = (new SqlWriter())->write($graph, $this->entityManager->getConnection()->getDatabasePlatform(), $dump->options, $schemaStatements);
        $target = $this->createEntityManager();
        try {
            $this->executeSql($target, $sql);
            self::assertSame('Exampleland', $target->getConnection()->fetchOne('SELECT name FROM countries WHERE id = 1'));
        } finally {
            $target->close();
        }
    }

    private function executeSql(EntityManager $entityManager, string $sql): void
    {
        foreach (explode(";\n", $sql) as $statement) {
            if (trim($statement) !== '') {
                $entityManager->getConnection()->executeStatement($statement);
            }
        }
    }

    private function createUnmappedSupportTable(): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'CREATE TABLE legacy_support (id INTEGER PRIMARY KEY, country_id INTEGER NOT NULL, payload VARCHAR(32), FOREIGN KEY (country_id) REFERENCES countries (id))',
        );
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