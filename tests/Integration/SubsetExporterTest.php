<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\Profile\EffectiveAnonymizationResolver;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileCompiler;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopeResolver;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidationException;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidator;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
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
        foreach (['country-profile.sql', 'country-plain.sql', 'country-strict.sql', 'country-nonstrict.sql', 'country-unmapped-default.sql', 'country-unmapped-excluded.sql', 'country-unmapped-rule.sql'] as $file) {
            $path = $this->outputDirectory.DIRECTORY_SEPARATOR.$file;
            if (is_file($path)) {
                unlink($path);
            }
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

    public function testSameEntityCanBeExportedWithAProfileOrInClear(): void
    {
        $profiles = new ProfileRegistry([
            'test' => [
                'entities' => [
                    Country::class => [
                        'id' => ['type' => 'integer', 'keep' => true],
                        'name' => ['type' => 'string', 'strategy' => 'fixed', 'value' => 'profile-mask'],
                    ],
                ],
            ],
        ]);
        $resolver = new EffectiveAnonymizationResolver($profiles, new ProfileCompiler());
        $dumper = $this->createDumper($resolver, [
            'entities' => [Country::class => ['name' => ['strategy' => 'fixed', 'value' => 'global-mask']]],
        ]);

        $profile = $dumper->dump(new DumpConfig('country-profile', entities: [Country::class], profile: 'test'));
        $plain = $dumper->dump(new DumpConfig('country-plain', entities: [Country::class], profile: 'none', allowPlain: true));
        $profileSql = (string) file_get_contents($profile->file);
        $plainSql = (string) file_get_contents($plain->file);

        self::assertStringContainsString('profile-mask', $profileSql);
        self::assertStringNotContainsString('global-mask', $profileSql);
        self::assertStringContainsString('Exampleland', $plainSql);
        self::assertStringNotContainsString('profile-mask', $plainSql);
    }

    public function testStrictProfileFailsBeforeExportAndNonStrictReportsWhileLeavingMissingFieldClear(): void
    {
        $profiles = new ProfileRegistry([
            'review' => [
                'entities' => [
                    Country::class => [
                        'id' => ['type' => 'integer', 'keep' => true],
                    ],
                ],
            ],
        ]);
        $resolver = new EffectiveAnonymizationResolver($profiles, new ProfileCompiler());
        $mappingAccessor = new MappingAccessor();
        $scopeResolver = new ScopeResolver($mappingAccessor, new \Vagabit\SubsetBundle\Dumper\AssociationPolicy($mappingAccessor));
        $validator = new ProfileValidator($profiles);
        $dumper = $this->createDumper($resolver, [
            'entities' => [Country::class => ['name' => ['strategy' => 'fixed', 'value' => 'global-mask']]],
        ], $scopeResolver, $validator);

        try {
            $dumper->dump(new DumpConfig(
                'country-strict',
                entities: [Country::class],
                options: new \Vagabit\SubsetBundle\Config\DumpOptions(strict: true),
                profile: 'review',
            ));
            self::fail('Expected strict validation to fail before export.');
        } catch (ProfileValidationException $exception) {
            self::assertStringContainsString('new field, not classified', $exception->getMessage());
            self::assertFileDoesNotExist($this->outputDirectory.DIRECTORY_SEPARATOR.'country-strict.sql');
        }

        $result = $dumper->dump(new DumpConfig(
            'country-nonstrict',
            entities: [Country::class],
            profile: 'review',
        ));
        $sql = (string) file_get_contents($result->file);

        self::assertStringContainsString('new field, not classified', implode("\n", $result->warnings));
        self::assertStringContainsString('Exampleland', $sql);
        self::assertStringNotContainsString('global-mask', $sql);
    }

    public function testUnmappedColumnsDefaultToIncludedAndCanBeExcludedOrAnonymized(): void
    {
        $this->entityManager->getConnection()->executeStatement('ALTER TABLE countries ADD COLUMN legacy_note VARCHAR(50)');
        $this->entityManager->getConnection()->executeStatement("UPDATE countries SET legacy_note = 'personal-note'");

        $default = $this->createDumper()->dump(new DumpConfig('country-unmapped-default', entities: [Country::class]));
        $defaultSql = (string) file_get_contents($default->file);
        self::assertStringContainsString('legacy_note', $defaultSql);
        self::assertStringContainsString('personal-note', $defaultSql);

        $excluded = $this->createDumper()->dump(new DumpConfig(
            'country-unmapped-excluded',
            entities: [Country::class],
            options: new DumpOptions(dumpUnmappedColumns: false),
        ));
        $excludedSql = (string) file_get_contents($excluded->file);
        self::assertStringNotContainsString('legacy_note', $excludedSql);
        self::assertStringNotContainsString('personal-note', $excludedSql);

        $profiles = new ProfileRegistry([
            'table-rules' => [
                'tables' => [
                    'countries' => [
                        'legacy_note' => ['type' => 'string', 'strategy' => 'fixed', 'value' => 'masked-note'],
                    ],
                ],
            ],
        ]);
        $resolver = new EffectiveAnonymizationResolver($profiles, new ProfileCompiler());
        $enabled = $this->createDumper($resolver)->dump(new DumpConfig(
            'country-unmapped-rule',
            entities: [Country::class],
            options: new DumpOptions(dumpUnmappedColumns: true),
            profile: 'table-rules',
        ));
        $enabledSql = (string) file_get_contents($enabled->file);

        self::assertStringContainsString('legacy_note', $enabledSql);
        self::assertStringContainsString('masked-note', $enabledSql);
        self::assertStringNotContainsString('personal-note', $enabledSql);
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

    private function createDumper(
        ?EffectiveAnonymizationResolver $resolver = null,
        array $globalAnonymization = [],
        ?ScopeResolver $scopeResolver = null,
        ?ProfileValidator $profileValidator = null,
    ): SubsetDumper
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->entityManager);

        return new SubsetDumper(
            new GraphCollector(new MappingAccessor()),
            new SqlWriter(),
            $registry,
            $this->outputDirectory,
            globalAnonymization: $globalAnonymization,
            effectiveAnonymizationResolver: $resolver,
            scopeResolver: $scopeResolver,
            profileValidator: $profileValidator,
            configDirectory: $this->outputDirectory,
        );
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