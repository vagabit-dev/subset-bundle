<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\FullDump;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\Anonymizer;
use Vagabit\SubsetBundle\Anonymization\FieldRule;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\SchemaWriter;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Dumper\SubsetImporter;
use Vagabit\SubsetBundle\Exporter\CsvDumpExporter;
use Vagabit\SubsetBundle\Exporter\ExportContext;
use Vagabit\SubsetBundle\Exporter\SqlDumpExporter;
use Vagabit\SubsetBundle\FullDump\FullTableStreamer;
use Vagabit\SubsetBundle\FullDump\PhpBatchAnonymizer;
use Vagabit\SubsetBundle\FullDump\RulePlanner;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;

final class FullTableStreamerTest extends TestCase
{
    public function testFullSqlStreamImportsAllRowsWithAnonymizedValues(): void
    {
        [$source, $target, $config, $plan, $streamer, $dump] = $this->databasePair();
        $sqlPath = tempnam(sys_get_temp_dir(), 'vagabit-full-sql-');
        if ($sqlPath === false) {
            self::fail('Unable to allocate a temporary SQL dump file.');
        }

        try {
            $tables = $streamer->describe($source, $plan);
            $exporter = new SqlDumpExporter(new SqlWriter(), new SchemaWriter());
            $context = new ExportContext($dump, $source, $sqlPath, SubsetDumper::SCHEMA_NONE, [], [], $tables);
            $exporter->validate($context);
            $streamer->stream($source, $plan, $config, $tables, ['sql' => $exporter], ['sql' => $context], 2);

            $registry = $this->createMock(ManagerRegistry::class);
            $registry->method('getManager')->with('default')->willReturn($target);
            $subsetDumper = $this->createMock(SubsetDumper::class);
            $subsetDumper->method('resolveFormats')->willReturn(['sql']);
            $subsetDumper->method('resolveOutputFile')->with($dump, null, 'sql')->willReturn($sqlPath);
            $importer = new SubsetImporter($registry, $subsetDumper, new SqlWriter());
            $importer->import($dump);

            self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM user_accounts'));
            self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM addresses'));
            self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM countries'));
            self::assertSame(hash_hmac('sha256', 'person@example.test', 'stream-secret'), $target->getConnection()->fetchOne('SELECT email FROM user_accounts'));
            self::assertSame('Norway', $target->getConnection()->fetchOne('SELECT street FROM addresses'));
        } finally {
            $source->close();
            $target->close();
            @unlink($sqlPath);
        }
    }

    public function testCsvStreamWritesEveryTableAndAnonymizedRows(): void
    {
        [$source, $target, $config, $plan, $streamer, $dump] = $this->databasePair();
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vagabit-full-csv-'.bin2hex(random_bytes(6));

        try {
            $tables = $streamer->describe($source, $plan);
            $exporter = new CsvDumpExporter();
            $context = new ExportContext($dump, $source, $directory, SubsetDumper::SCHEMA_NONE, [], [], $tables);
            $exporter->validate($context);
            $streamer->stream($source, $plan, $config, $tables, ['csv' => $exporter], ['csv' => $context], 2);

            self::assertFileExists($directory.'/addresses.csv');
            self::assertFileExists($directory.'/user_accounts.csv');
            $handle = fopen($directory.'/addresses.csv', 'rb');
            self::assertIsResource($handle);
            $header = fgetcsv($handle, 0, ',', '"', '');
            $row = fgetcsv($handle, 0, ',', '"', '');
            fclose($handle);
            self::assertContains('street', $header);
            self::assertSame('Norway', $row[array_search('street', $header, true)]);
        } finally {
            $source->close();
            $target->close();
            if (is_dir($directory)) {
                foreach (scandir($directory) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..' && is_file($directory.'/'.$entry)) {
                        @unlink($directory.'/'.$entry);
                    }
                }
                @rmdir($directory);
            }
        }
    }

    /** @return array{EntityManager, EntityManager, AnonymizationConfig, \Vagabit\SubsetBundle\FullDump\FullDumpPlan, FullTableStreamer, DumpConfig} */
    private function databasePair(): array
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Fixtures/Entity'], true);
        if (PHP_VERSION_ID >= 80400 && method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $sourceConnection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $targetConnection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $source = method_exists(EntityManager::class, 'create')
            ? EntityManager::create($sourceConnection, $configuration)
            : new EntityManager($sourceConnection, $configuration);
        $target = method_exists(EntityManager::class, 'create')
            ? EntityManager::create($targetConnection, $configuration)
            : new EntityManager($targetConnection, $configuration);
        $metadata = $source->getMetadataFactory()->getAllMetadata();
        (new SchemaTool($source))->createSchema($metadata);
        (new SchemaTool($target))->createSchema($target->getMetadataFactory()->getAllMetadata());

        $country = new Country('Norway');
        $address = new Address('Original street', $country);
        $account = new UserAccount('person@example.test', $address);
        $source->persist($country);
        $source->persist($address);
        $source->persist($account);
        $source->flush();

        $mappingAccessor = new MappingAccessor();
        $config = new AnonymizationConfig(
            secret: 'stream-secret',
            entities: [
                UserAccount::class => ['email' => FieldRule::fromConfig('hmac')],
                Address::class => ['street' => FieldRule::fromConfig(['strategy' => 'field', 'field' => 'country.name'])],
            ],
        );
        $plan = (new RulePlanner($mappingAccessor))->plan($source, $config);
        $streamer = new FullTableStreamer(new PhpBatchAnonymizer($mappingAccessor, new Anonymizer($mappingAccessor)));
        $dump = new DumpConfig('full-stream', 'default', options: new DumpOptions(full: true));

        return [$source, $target, $config, $plan, $streamer, $dump];
    }
}