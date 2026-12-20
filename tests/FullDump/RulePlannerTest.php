<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\FullDump;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\FieldRule;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\FullDump\RulePlanner;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;

final class RulePlannerTest extends TestCase
{
    private EntityManager $entityManager;
    private RulePlanner $planner;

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
        $this->planner = new RulePlanner(new MappingAccessor());
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->isOpen()) {
            $this->entityManager->close();
        }
    }

    public function testClassifiesSqlAndPhpStrategiesForCurrentPlatform(): void
    {
        $config = new AnonymizationConfig(
            secret: 'test-secret',
            entities: [
                UserAccount::class => [
                    'email' => FieldRule::fromConfig(['strategy' => 'hmac']),
                ],
                Address::class => [
                    'street' => FieldRule::fromConfig(['strategy' => 'field', 'field' => 'country.name']),
                ],
            ],
        );

        $postgresPlan = $this->planner->plan($this->entityManager, $config, new PostgreSQLPlatform());
        $postgresUsers = $postgresPlan->table('user_accounts');
        self::assertNotNull($postgresUsers);
        self::assertArrayHasKey('email', $postgresUsers->sqlRules);

        $mysqlPlan = $this->planner->plan($this->entityManager, $config, new MySQLPlatform());
        $mysqlUsers = $mysqlPlan->table('user_accounts');
        self::assertNotNull($mysqlUsers);
        self::assertArrayHasKey('email', $mysqlUsers->phpRules);

        $sqlitePlan = $this->planner->plan($this->entityManager, $config);
        $sqliteUsers = $sqlitePlan->table('user_accounts');
        self::assertNotNull($sqliteUsers);
        self::assertArrayHasKey('email', $sqliteUsers->phpRules);
        $sqliteAddresses = $sqlitePlan->table('addresses');
        self::assertNotNull($sqliteAddresses);
        self::assertArrayHasKey('street', $sqliteAddresses->phpRules);
    }

    public function testSameTableTemplateCanBeSqlAndCustomRulesRequirePhp(): void
    {
        $config = new AnonymizationConfig(entities: [
            UserAccount::class => [
                'email' => FieldRule::fromConfig(['strategy' => 'template', 'template' => 'user-{key}-{email}']),
            ],
            Address::class => [
                'street' => FieldRule::fromConfig(['strategy' => 'custom', 'anonymizer' => 'Example\\StreetAnonymizer']),
            ],
        ]);

        $plan = $this->planner->plan($this->entityManager, $config);

        self::assertArrayHasKey('email', $plan->table('user_accounts')->sqlRules);
        self::assertArrayHasKey('street', $plan->table('addresses')->phpRules);
    }

    public function testMysqlSelfReferenceFallsBackToPhp(): void
    {
        $config = new AnonymizationConfig(entities: [
            UserAccount::class => [
                'email' => FieldRule::fromConfig(['strategy' => 'field', 'field' => 'email']),
            ],
        ]);

        $plan = $this->planner->plan($this->entityManager, $config, new MySQLPlatform());

        self::assertArrayHasKey('email', $plan->table('user_accounts')->phpRules);
    }

    public function testUnmappedTableRulesArePlannedAndMysqlTemplateReferencesFallBack(): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'CREATE TABLE legacy_customer_data (id INTEGER PRIMARY KEY, email VARCHAR(255) NOT NULL)',
        );
        $config = new AnonymizationConfig(
            tables: [
                'legacy_customer_data' => [
                    'email' => FieldRule::fromConfig(['strategy' => 'fixed', 'value' => 'redacted']),
                ],
            ],
            entities: [
                UserAccount::class => [
                    'email' => FieldRule::fromConfig(['strategy' => 'template', 'template' => 'user-{key}-{email}']),
                ],
            ],
        );

        $plan = $this->planner->plan($this->entityManager, $config, new MySQLPlatform());

        self::assertArrayHasKey('email', $plan->table('legacy_customer_data')->sqlRules);
        self::assertArrayHasKey('email', $plan->table('user_accounts')->phpRules);
    }
}