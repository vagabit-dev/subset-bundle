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
use Vagabit\SubsetBundle\Dumper\SubsetImporter;
use Vagabit\SubsetBundle\Incremental\ChangeStatus;
use Vagabit\SubsetBundle\Incremental\IncrementalMode;
use Vagabit\SubsetBundle\Incremental\JsonFileManifestStore;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;

final class IncrementalDumpTest extends TestCase
{
    private EntityManager $source;

    private EntityManager $target;

    private string $outputDirectory;

    private JsonFileManifestStore $manifestStore;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $this->outputDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'subset-incremental-'.bin2hex(random_bytes(6));
        $this->manifestStore = new JsonFileManifestStore($this->outputDirectory.DIRECTORY_SEPARATOR.'manifests');
        $this->source = $this->createEntityManager();
        $this->target = $this->createEntityManager();
        (new SchemaTool($this->source))->createSchema($this->source->getMetadataFactory()->getAllMetadata());
        (new SchemaTool($this->target))->createSchema($this->target->getMetadataFactory()->getAllMetadata());

        $this->source->persist(new Country('Exampleland'));
        $this->source->flush();
    }

    protected function tearDown(): void
    {
        foreach (['source', 'target'] as $name) {
            if (isset($this->{$name}) && $this->{$name}->isOpen()) {
                $this->{$name}->close();
            }
        }

        foreach (['country.sql', 'country.changes.json'] as $file) {
            $path = $this->outputDirectory.DIRECTORY_SEPARATOR.$file;
            if (is_file($path)) {
                unlink($path);
            }
        }
        $manifest = $this->outputDirectory.DIRECTORY_SEPARATOR.'manifests'.DIRECTORY_SEPARATOR.'country.manifest.json';
        if (is_file($manifest)) {
            unlink($manifest);
        }
        $manifestDirectory = dirname($manifest);
        if (is_dir($manifestDirectory)) {
            rmdir($manifestDirectory);
        }
        if (is_dir($this->outputDirectory)) {
            rmdir($this->outputDirectory);
        }
    }

    public function testChangesDumpUpdatesTheReplicaAndManifest(): void
    {
        $dump = $this->dumpConfig();
        $dumper = $this->createDumper();
        $initial = $dumper->dump($dump);
        $initialSql = file_get_contents($initial->file);
        $initialEntries = $this->manifestStore->load('country')?->entries ?? [];
        $initialFingerprint = array_values($initialEntries)[0]->fingerprint ?? null;
        $importer = new SubsetImporter($this->registry($this->target), $dumper, new SqlWriter());
        $importer->import($dump, $this->outputDirectory);

        self::assertSame('Exampleland', $this->target->find(Country::class, 1)?->name);
        self::assertNotNull($this->manifestStore->load('country'));

        $country = $this->source->find(Country::class, 1);
        self::assertInstanceOf(Country::class, $country);
        $country->name = 'Updatedland';
        $this->source->flush();

        $delta = $dumper->dump($dump, incremental: IncrementalMode::Changes);
        $sql = file_get_contents($delta->file);
        self::assertIsString($sql);
        self::assertStringContainsString('UPDATE countries SET name = \'Updatedland\' WHERE id = 1;', $sql);
        self::assertSame([ChangeStatus::Modified], array_values($delta->changes?->statuses ?? []));

        $deltaImport = $importer->import($dump, $this->outputDirectory);
        self::assertSame(1, $deltaImport->statementCount);
        self::assertSame('Updatedland', $this->target->getConnection()->fetchOne('SELECT name FROM countries WHERE id = 1'));
        $this->target->clear();
        self::assertSame('Updatedland', $this->target->find(Country::class, 1)?->name);
        self::assertNotSame($initialSql, $sql);
        self::assertFileExists($this->outputDirectory.DIRECTORY_SEPARATOR.'country.changes.json');
        $updatedEntries = $this->manifestStore->load('country')?->entries ?? [];
        $updatedFingerprint = array_values($updatedEntries)[0]->fingerprint ?? null;
        self::assertNotSame($initialFingerprint, $updatedFingerprint);
    }

    public function testReportAndDryRunDoNotChangeManifestOrDumpOutput(): void
    {
        $dump = $this->dumpConfig();
        $dumper = $this->createDumper();
        $initial = $dumper->dump($dump);
        $initialOutput = file_get_contents($initial->file);
        $initialManifest = file_get_contents($this->outputDirectory.DIRECTORY_SEPARATOR.'manifests'.DIRECTORY_SEPARATOR.'country.manifest.json');

        $country = $this->source->find(Country::class, 1);
        self::assertInstanceOf(Country::class, $country);
        $country->name = 'Previewland';
        $this->source->flush();

        $report = $dumper->dump($dump, incremental: IncrementalMode::Report);
        self::assertSame([ChangeStatus::Modified], array_values($report->changes?->statuses ?? []));
        self::assertSame($initialOutput, file_get_contents($initial->file));
        self::assertSame($initialManifest, file_get_contents($this->outputDirectory.DIRECTORY_SEPARATOR.'manifests'.DIRECTORY_SEPARATOR.'country.manifest.json'));
        $reportData = json_decode((string) file_get_contents($this->outputDirectory.DIRECTORY_SEPARATOR.'country.changes.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('report', $reportData['mode']);

        $dryRun = $dumper->dump($dump, dryRun: true, incremental: IncrementalMode::Changes);
        self::assertTrue($dryRun->dryRun);
        self::assertSame($initialOutput, file_get_contents($initial->file));
        self::assertSame($initialManifest, file_get_contents($this->outputDirectory.DIRECTORY_SEPARATOR.'manifests'.DIRECTORY_SEPARATOR.'country.manifest.json'));
        self::assertSame('changes', json_decode((string) file_get_contents($this->outputDirectory.DIRECTORY_SEPARATOR.'country.changes.json'), true, 512, JSON_THROW_ON_ERROR)['mode']);
    }

    private function dumpConfig(): DumpConfig
    {
        return new DumpConfig('country', entities: [new EntitySelection(Country::class, ids: [1])]);
    }

    private function createDumper(): SubsetDumper
    {
        return new SubsetDumper(
            new GraphCollector(new MappingAccessor()),
            new SqlWriter(),
            $this->registry($this->source),
            $this->outputDirectory,
            manifestStore: $this->manifestStore,
            incrementalEnabled: true,
        );
    }

    private function registry(EntityManager $entityManager): ManagerRegistry
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($entityManager);

        return $registry;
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