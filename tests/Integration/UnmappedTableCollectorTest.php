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
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Dumper\SubsetDeleter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Dumper\UnmappedTableCollector;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\BookItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\BookReview;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\PurchaseOrder;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;

final class UnmappedTableCollectorTest extends TestCase
{
    private EntityManager $entityManager;
    private string $outputDirectory;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $this->outputDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'subset-unmapped-'.bin2hex(random_bytes(6));
        $this->entityManager = $this->createEntityManager();
        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        $this->createUnmappedTables();
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->isOpen()) {
            $this->entityManager->close();
        }
        if (isset($this->outputDirectory)) {
            $this->removeDirectory($this->outputDirectory);
        }
    }

    public function testCollectsWholeTableAndExportsSqlAndCsv(): void
    {
        $dump = new DumpConfig(
            'migration-table',
            tables: ['doctrine_migration_versions'],
            format: ['sql', 'csv'],
        );
        $result = $this->createDumper()->dump($dump);
        $graph = $this->createDumper()->collect($dump);

        self::assertSame(2, $result->recordCount);
        self::assertSame(2, $result->entityCounts['table doctrine_migration_versions']);
        self::assertStringContainsString('doctrine_migration_versions', (string) file_get_contents($result->outputs['sql']));
        self::assertStringContainsString('Version one', (string) file_get_contents($result->outputs['sql']));
        $csvRows = $this->readCsv($result->outputs['csv'].DIRECTORY_SEPARATOR.'doctrine_migration_versions.csv');
        self::assertSame(['version', 'description'], $csvRows[0]);
        $dataRows = array_slice($csvRows, 1);
        usort($dataRows, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        self::assertSame([
            ['V1', 'Version one'],
            ['V2', 'Version two'],
        ], $dataRows);
        self::assertSame(['table doctrine_migration_versions' => 2], $this->createDumper()->countEntities($graph));

        $summary = $this->createDumper()->summarize(new DumpConfig('migration-summary', tables: ['doctrine_migration_versions']));
        self::assertSame(2, $summary->recordCount);
        self::assertSame(2, $summary->countsByEntity['table doctrine_migration_versions']);
    }

    public function testFullSchemaDumpIncludesTheConfiguredUnmappedTableDdl(): void
    {
        $dump = new DumpConfig('migration-schema', tables: ['doctrine_migration_versions']);
        $result = $this->createDumper()->dump($dump, schema: SubsetDumper::SCHEMA_FULL);

        self::assertStringContainsString('CREATE TABLE doctrine_migration_versions', (string) file_get_contents($result->file));
    }

    public function testProfilerReportsTheTableCollectionPhase(): void
    {
        $profiler = new SubsetProfiler();
        $profiler->enable();
        $unmappedCollector = new UnmappedTableCollector(profiler: $profiler);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->entityManager);
        $dumper = new SubsetDumper(
            new GraphCollector(new MappingAccessor(), profiler: $profiler),
            new SqlWriter(),
            $registry,
            profiler: $profiler,
            unmappedTableCollector: $unmappedCollector,
        );

        $dumper->collect(new DumpConfig('profiled-tables', tables: ['doctrine_migration_versions']));
        $phase = $profiler->report()['phases']['collect.tables'];

        self::assertSame(1, $phase['calls']);
        self::assertSame(2, $phase['rows']);
    }

    public function testCombinesInlineAndFileIdsAndSupportsCompositeIdsWhereAndLimit(): void
    {
        $graph = $this->collect(new DumpConfig('selection-modes', tables: [
            [
                'table' => 'settings',
                'ids' => [1],
                'ids_file' => __DIR__.'/../Fixtures/Ids/ids.txt',
                'where' => "value != 'file-two'",
            ],
            [
                'table' => 'composite_settings',
                'ids' => [['scope' => 'shop', 'name' => 'locale']],
            ],
            [
                'table' => 'file_composite_settings',
                'ids_file' => __DIR__.'/../Fixtures/Ids/composite.json',
            ],
            [
                'table' => 'audit_trail',
                'where' => "created_at > '2024-01-01'",
                'limit' => 1,
            ],
        ]));
        $recordsByTable = [];
        foreach ($graph->records() as $record) {
            $recordsByTable[$record->table][] = $record;
        }

        self::assertCount(2, $recordsByTable['settings']);
        self::assertEqualsCanonicalizing(['inline', 'file-one'], array_column(array_map(static fn ($record): array => $record->columns, $recordsByTable['settings']), 'value'));
        self::assertCount(1, $recordsByTable['composite_settings']);
        self::assertSame('shop', $recordsByTable['composite_settings'][0]->columns['scope']);
        self::assertCount(1, $recordsByTable['file_composite_settings']);
        self::assertSame('from-file', $recordsByTable['file_composite_settings'][0]->columns['messageKey']);
        self::assertCount(1, $recordsByTable['audit_trail']);
        self::assertGreaterThan('2024-01-01', $recordsByTable['audit_trail'][0]->columns['created_at']);
    }

    public function testLinkedRowsAreRestrictedOrderedAndWarnWhenWholeTableRowsReferenceExcludedRecords(): void
    {
        $this->seedOrders();
        $linkedGraph = $this->collect(new DumpConfig(
            'linked-flags',
            entities: [new EntitySelection(PurchaseOrder::class, ids: [1])],
            tables: [['table' => 'order_flags', 'linked' => true]],
        ));
        $linkedFlags = array_values(array_filter($linkedGraph->records(), static fn ($record): bool => $record->table === 'order_flags'));
        self::assertCount(1, $linkedFlags);
        self::assertSame('selected', $linkedFlags[0]->columns['flag']);

        $order = array_values(array_filter($linkedGraph->records(), static fn ($record): bool => $record->table === 'purchase_orders'))[0];
        self::assertContains($order->key, $linkedFlags[0]->dependencies);
        $orderedKeys = array_map(static fn ($record): string => $record->key, $linkedGraph->orderedRecords());
        self::assertLessThan(array_search($linkedFlags[0]->key, $orderedKeys, true), array_search($order->key, $orderedKeys, true));

        $wholeGraph = $this->collect(new DumpConfig(
            'whole-flags',
            entities: [new EntitySelection(PurchaseOrder::class, ids: [1])],
            tables: ['order_flags'],
        ));
        $wholeFlags = array_values(array_filter($wholeGraph->records(), static fn ($record): bool => $record->table === 'order_flags'));
        self::assertCount(2, $wholeFlags);
        self::assertNotEmpty(array_filter($wholeGraph->warnings(), static fn (string $warning): bool => str_contains($warning, 'outside the subset')));
    }

    public function testValidatesUnknownMappedDuplicateIdAndLinkedSelections(): void
    {
        $this->assertSelectionFails(['unknown_support_table'], 'Unknown database table');
        $this->assertSelectionFails(['countries'], 'configure an entity selection instead');
        $this->assertSelectionFails([['table' => 'no_primary_key', 'ids' => [1]]], 'has no primary key');
        $this->assertSelectionFails([['table' => 'settings', 'linked' => true]], 'has no foreign key');
        $this->assertSelectionFails(['settings', 'settings'], 'configured more than once');
    }

    public function testAutomaticallyIncludesUnmappedTablesWithExclusionsAndExplicitOverride(): void
    {
        $country = new Country('Mapped table must not be auto-included');
        $book = new BookItem('Mapped book', '9780000000001');
        $review = new BookReview($book);
        $review->reviewedBooks->add($book);
        $this->entityManager->persist($country);
        $this->entityManager->persist($book);
        $this->entityManager->persist($review);
        $this->entityManager->flush();

        $options = new DumpOptions(includeUnmappedTables: true, unmappedTablesExclude: ['settings', 'audit_trail']);
        $automaticGraph = $this->collect(new DumpConfig('automatic', options: $options));
        $automaticTables = [];
        foreach ($automaticGraph->records() as $record) {
            if (str_starts_with($record->key, 'table:')) {
                $automaticTables[$record->table] = ($automaticTables[$record->table] ?? 0) + 1;
            }
        }

        self::assertArrayHasKey('doctrine_migration_versions', $automaticTables);
        self::assertArrayHasKey('no_primary_key', $automaticTables);
        self::assertArrayNotHasKey('settings', $automaticTables);
        self::assertArrayNotHasKey('audit_trail', $automaticTables);
        self::assertArrayNotHasKey('countries', $automaticTables);
        self::assertArrayNotHasKey('reviewed_books', $automaticTables);

        $overrideGraph = $this->collect(new DumpConfig(
            'explicit-override',
            options: $options,
            tables: [['table' => 'settings', 'ids' => [1]]],
        ));
        $settings = array_values(array_filter(
            $overrideGraph->records(),
            static fn ($record): bool => $record->table === 'settings',
        ));
        self::assertCount(1, $settings);
        self::assertSame('inline', $settings[0]->columns['value']);

        $disabledGraph = $this->collect(new DumpConfig(
            'automatic-disabled',
            entities: [new EntitySelection(Country::class, ids: [1])],
        ));
        self::assertCount(0, array_filter($disabledGraph->records(), static fn ($record): bool => str_starts_with($record->key, 'table:')));
    }

    public function testNoPrimaryKeyRowsUseStableHashesAndCountTowardMaxRecords(): void
    {
        $graph = $this->collect(new DumpConfig('without-primary-key', tables: ['no_primary_key']));
        $records = array_values($graph->records());
        self::assertCount(2, $records);
        self::assertStringStartsWith('table:no_primary_key:', $records[0]->key);
        self::assertSame(['table no_primary_key' => 2], $this->createDumper()->countEntities($graph));

        try {
            $this->collect(new DumpConfig(
                'limited-unmapped',
                tables: ['doctrine_migration_versions'],
                options: new DumpOptions(maxRecords: 1),
            ));
            self::fail('Expected max_records to include unmapped rows.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('max_records limit of 1', $exception->getMessage());
        }
    }

    public function testDeletesUnmappedRowsIncludingDuplicateRowsWithoutPrimaryKeys(): void
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->entityManager);
        $sqlWriter = new SqlWriter();
        $dumper = new SubsetDumper(new GraphCollector(new MappingAccessor()), $sqlWriter, $registry);
        $result = (new SubsetDeleter($registry, $dumper, $sqlWriter))->delete(new DumpConfig(
            'delete-unmapped',
            tables: ['no_primary_key'],
        ));

        self::assertSame(2, $result->recordCount);
        self::assertSame(3, $result->deletedRows);
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM no_primary_key'));
    }

    public function testDeletesLinkedTableRowsBeforeTheirReferencedEntityRows(): void
    {
        $this->seedOrders();
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('PRAGMA foreign_keys=ON');

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->entityManager);
        $sqlWriter = new SqlWriter();
        $dumper = new SubsetDumper(new GraphCollector(new MappingAccessor()), $sqlWriter, $registry);
        $result = (new SubsetDeleter($registry, $dumper, $sqlWriter))->delete(new DumpConfig(
            'delete-linked-table',
            entities: [new EntitySelection(PurchaseOrder::class, ids: [1])],
            tables: [['table' => 'order_flags', 'linked' => true]],
            options: new DumpOptions(disableForeignKeys: false),
        ));

        self::assertSame(5, $result->deletedRows);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM order_flags'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM purchase_orders'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM user_accounts'));
    }

    /** @param list<string|array<string, mixed>> $tables */
    private function assertSelectionFails(array $tables, string $message): void
    {
        try {
            $this->collect(new DumpConfig('invalid-selection', tables: $tables));
            self::fail(sprintf('Expected table selection to fail with "%s".', $message));
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function collect(DumpConfig $dump): \Vagabit\SubsetBundle\Dumper\DumpGraph
    {
        return $this->createDumper()->collect($dump);
    }

    private function createDumper(): SubsetDumper
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->entityManager);

        return new SubsetDumper(new GraphCollector(new MappingAccessor()), new SqlWriter(), $registry, $this->outputDirectory);
    }

    private function seedOrders(): void
    {
        foreach ([1, 2] as $index) {
            $country = new Country('Exampleland '.$index);
            $address = new Address('Main Street '.$index, $country);
            $account = new UserAccount('orders'.$index.'@example.test', $address);
            $this->entityManager->persist($country);
            $this->entityManager->persist($address);
            $this->entityManager->persist($account);
            $this->entityManager->persist(new PurchaseOrder('PO-'.$index, $account));
        }
        $this->entityManager->flush();

        $connection = $this->entityManager->getConnection();
        $connection->insert('order_flags', ['order_id' => 1, 'flag' => 'selected']);
        $connection->insert('order_flags', ['order_id' => 2, 'flag' => 'outside']);
    }

    private function createUnmappedTables(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('CREATE TABLE doctrine_migration_versions (version VARCHAR(64) PRIMARY KEY, description VARCHAR(255))');
        $connection->insert('doctrine_migration_versions', ['version' => 'V1', 'description' => 'Version one']);
        $connection->insert('doctrine_migration_versions', ['version' => 'V2', 'description' => 'Version two']);

        $connection->executeStatement('CREATE TABLE settings (id INTEGER PRIMARY KEY, value VARCHAR(64))');
        foreach ([1 => 'inline', 1001 => 'file-one', 1002 => 'file-two'] as $id => $value) {
            $connection->insert('settings', ['id' => $id, 'value' => $value]);
        }

        $connection->executeStatement('CREATE TABLE composite_settings (scope VARCHAR(32), name VARCHAR(32), value VARCHAR(64), PRIMARY KEY (scope, name))');
        $connection->insert('composite_settings', ['scope' => 'shop', 'name' => 'locale', 'value' => 'en']);
        $connection->executeStatement('CREATE TABLE file_composite_settings (locale VARCHAR(8), messageKey VARCHAR(64), value VARCHAR(64), PRIMARY KEY (locale, messageKey))');
        $connection->insert('file_composite_settings', ['locale' => 'en', 'messageKey' => 'from-file', 'value' => 'Loaded']);

        $connection->executeStatement('CREATE TABLE audit_trail (id INTEGER PRIMARY KEY, created_at VARCHAR(32), event VARCHAR(64))');
        foreach ([
            ['created_at' => '2023-12-31', 'event' => 'old'],
            ['created_at' => '2024-01-02', 'event' => 'new-one'],
            ['created_at' => '2024-01-03', 'event' => 'new-two'],
        ] as $row) {
            $connection->insert('audit_trail', $row);
        }

        $connection->executeStatement('CREATE TABLE order_flags (id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL, flag VARCHAR(64), FOREIGN KEY (order_id) REFERENCES purchase_orders (id))');
        $connection->executeStatement('CREATE TABLE no_primary_key (name VARCHAR(32), note VARCHAR(64))');
        $connection->insert('no_primary_key', ['name' => 'alpha', 'note' => 'one']);
        $connection->insert('no_primary_key', ['name' => 'beta', 'note' => 'two']);
        $connection->insert('no_primary_key', ['name' => 'alpha', 'note' => 'one']);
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

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($directory);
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