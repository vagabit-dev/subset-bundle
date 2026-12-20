<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\FullDump;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\Anonymizer;
use Vagabit\SubsetBundle\Anonymization\FieldRule;
use Vagabit\SubsetBundle\Anonymization\Profile\EffectiveAnonymizationResolver;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileCompiler;
use Vagabit\SubsetBundle\Anonymization\Profile\ProfileRegistry;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopeResolver;
use Vagabit\SubsetBundle\Anonymization\Validation\ProfileValidator;
use Vagabit\SubsetBundle\Anonymization\Validation\Renderer\TextReportRenderer;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Dumper\AssociationPolicy;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\FullDump\DatabaseAnonymizer;
use Vagabit\SubsetBundle\FullDump\PhpBatchAnonymizer;
use Vagabit\SubsetBundle\FullDump\PreparedFullDump;
use Vagabit\SubsetBundle\FullDump\RulePlanner;
use Vagabit\SubsetBundle\FullDump\SqlUpdateGenerator;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;

final class DatabaseAnonymizerTest extends TestCase
{
    private EntityManager $entityManager;
    private MappingAccessor $mappingAccessor;
    private DatabaseAnonymizer $databaseAnonymizer;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Fixtures/Entity'], true);
        if (PHP_VERSION_ID >= 80400 && method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->entityManager = method_exists(EntityManager::class, 'create')
            ? EntityManager::create($connection, $configuration)
            : new EntityManager($connection, $configuration);
        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        $this->mappingAccessor = new MappingAccessor();
        $profiles = new ProfileRegistry();
        $this->databaseAnonymizer = new DatabaseAnonymizer(
            new RulePlanner($this->mappingAccessor),
            new SqlUpdateGenerator(),
            new PhpBatchAnonymizer($this->mappingAccessor, new Anonymizer($this->mappingAccessor)),
            new EffectiveAnonymizationResolver($profiles, new ProfileCompiler()),
            $profiles,
            new ScopeResolver($this->mappingAccessor, new AssociationPolicy($this->mappingAccessor)),
            new ProfileValidator($profiles),
            new TextReportRenderer(),
            $this->mappingAccessor,
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->isOpen()) {
            $this->entityManager->close();
        }
    }

    public function testSqlOnlyFailureListsFieldsThatRequirePhp(): void
    {
        $config = new AnonymizationConfig(entities: [
            Address::class => [
                'street' => FieldRule::fromConfig(['strategy' => 'field', 'field' => 'country.name']),
            ],
        ]);
        $dump = new DumpConfig('full-database', 'target', [Address::class], options: new DumpOptions());
        $prepared = new PreparedFullDump($dump, $config, (new RulePlanner($this->mappingAccessor))->plan($this->entityManager, $config));

        try {
            $this->databaseAnonymizer->sqlScript($this->entityManager, $prepared);
            self::fail('Expected SQL-only generation to reject a PHP-required rule.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('addresses.street', $exception->getMessage());
        }
    }

    public function testRefusesTheSameSourceAndTargetDatabase(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('target connection points to the source database');

        $this->databaseAnonymizer->assertDifferentDatabases($this->entityManager, $this->entityManager);
    }

    public function testFullOperationRequiresStrictProfileOrExplicitPlainMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a named strict profile');

        $this->databaseAnonymizer->prepare($this->entityManager, null, 'default');
    }
}