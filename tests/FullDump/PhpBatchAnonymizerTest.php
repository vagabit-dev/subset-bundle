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
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\FullDump\PhpBatchAnonymizer;
use Vagabit\SubsetBundle\FullDump\RulePlanner;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;

final class PhpBatchAnonymizerTest extends TestCase
{
    private EntityManager $entityManager;
    private MappingAccessor $mappingAccessor;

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
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->isOpen()) {
            $this->entityManager->close();
        }
    }

    public function testPhpRulesRunInBoundedBatchesAndUseOriginalAssociationValues(): void
    {
        $country = new Country('Norway');
        $address = new Address('Original street', $country);
        $account = new UserAccount('person@example.test', $address);
        $this->entityManager->persist($country);
        $this->entityManager->persist($address);
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        $config = new AnonymizationConfig(
            secret: 'test-secret',
            entities: [
                UserAccount::class => ['email' => FieldRule::fromConfig('hmac')],
                Address::class => ['street' => FieldRule::fromConfig(['strategy' => 'field', 'field' => 'country.name'])],
            ],
        );
        $plan = (new RulePlanner($this->mappingAccessor))->plan($this->entityManager, $config);
        $batchAnonymizer = new PhpBatchAnonymizer($this->mappingAccessor, new Anonymizer($this->mappingAccessor));

        foreach ($plan->tables as $table) {
            if ($table->phpRules !== []) {
                $batchAnonymizer->anonymize($this->entityManager, $this->entityManager, $table, $config, 1);
            }
        }

        self::assertSame(hash_hmac('sha256', 'person@example.test', 'test-secret'), $this->entityManager->getConnection()->fetchOne('SELECT email FROM user_accounts'));
        self::assertSame('Norway', $this->entityManager->getConnection()->fetchOne('SELECT street FROM addresses'));
    }
}