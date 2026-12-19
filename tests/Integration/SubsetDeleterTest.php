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
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;

final class SubsetDeleterTest extends TestCase
{
    private EntityManager $entityManager;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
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
    }

    public function testDeletesSelectedRecordsAndTheirDependenciesInForeignKeyOrder(): void
    {
        $selectedCountry = new Country('Selected');
        $selectedAddress = new Address('Selected address', $selectedCountry);
        $otherCountry = new Country('Other');
        $otherAddress = new Address('Other address', $otherCountry);
        foreach ([$selectedCountry, $selectedAddress, $otherCountry, $otherAddress] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $result = $this->createDeleter()->delete(new DumpConfig(
            'selected-address',
            entities: [new EntitySelection(Address::class, ids: [1])],
        ));

        $connection = $this->entityManager->getConnection();
        self::assertSame(2, $result->recordCount);
        self::assertSame(2, $result->deletedRows);
        self::assertFalse($result->dryRun);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM addresses'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM countries'));
        self::assertFalse($connection->isTransactionActive());
        self::assertSame(1, (int) $connection->fetchOne('PRAGMA foreign_keys'));
    }

    public function testDryRunReportsRowsWithoutDeletingThem(): void
    {
        $country = new Country('Selected');
        $address = new Address('Selected address', $country);
        $this->entityManager->persist($country);
        $this->entityManager->persist($address);
        $this->entityManager->flush();

        $result = $this->createDeleter()->delete(
            new DumpConfig('selected-address', entities: [new EntitySelection(Address::class, ids: [1])]),
            dryRun: true,
        );

        $connection = $this->entityManager->getConnection();
        self::assertTrue($result->dryRun);
        self::assertSame(2, $result->deletedRows);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM addresses'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM countries'));
        self::assertFalse($connection->isTransactionActive());
    }

    public function testFailureRollsBackEarlierDeletes(): void
    {
        $country = new Country('Referenced outside subset');
        $outsideAddress = new Address('Outside subset', $country);
        $this->entityManager->persist($country);
        $this->entityManager->persist($outsideAddress);
        $this->entityManager->flush();

        $failed = false;
        try {
            $this->createDeleter()->delete(new DumpConfig(
                'country-only',
                entities: [new EntitySelection(Country::class, ids: [1])],
            ));
        } catch (\Throwable) {
            $failed = true;
        }

        self::assertTrue($failed, 'Deleting a country referenced by a row outside the subset should fail.');
        $connection = $this->entityManager->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM countries'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM addresses'));
        self::assertFalse($connection->isTransactionActive());
        self::assertSame(1, (int) $connection->fetchOne('PRAGMA foreign_keys'));
    }

    public function testAutodiscoveryRefusesDeleteWhenNonNullableRowsAreCutOff(): void
    {
        $country = new Country('Selected');
        $address = new Address('Selected address', $country);
        $account = new UserAccount('outside@example.test', $address);
        foreach ([$country, $address, $account] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        try {
            $this->createDeleter()->delete(new DumpConfig(
                'country-with-cutoff',
                entities: [new EntitySelection(Country::class, ids: [1])],
                options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 1),
            ));
            self::fail('Expected deletion to be rejected when non-nullable referencing rows are cut off.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('non-nullable referencing rows', $exception->getMessage());
            self::assertStringContainsString('UserAccount::address', $exception->getMessage());
        }

        $connection = $this->entityManager->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM countries'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM addresses'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM user_accounts'));
    }

    public function testAutodiscoveryWarnsForNullableCutOffRows(): void
    {
        $country = new Country('Exampleland');
        $rootAddress = new Address('Root address', $country);
        $dependentAddress = new Address('Dependent address', $country);
        $outsideAddress = new Address('Outside address', $country);
        $root = new UserAccount('root@example.test', $rootAddress);
        $dependent = new UserAccount('dependent@example.test', $dependentAddress);
        $outside = new UserAccount('outside@example.test', $outsideAddress);
        $dependent->manager = $root;
        $outside->manager = $dependent;
        foreach ([$country, $rootAddress, $dependentAddress, $outsideAddress, $root, $dependent, $outside] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $result = $this->createDeleter()->delete(
            new DumpConfig(
                'account-with-nullable-cutoff',
                entities: [new EntitySelection(UserAccount::class, ids: [1])],
                options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 1),
            ),
            dryRun: true,
        );

        self::assertTrue($result->dryRun);
        self::assertCount(1, $result->warnings);
        self::assertStringContainsString('1 nullable referencing row(s)', $result->warnings[0]);
        self::assertStringContainsString('UserAccount::manager', $result->warnings[0]);
        self::assertSame(3, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM user_accounts'));
    }

    private function createDeleter(): SubsetDeleter
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->entityManager);
        $sqlWriter = new SqlWriter();
        $subsetDumper = new SubsetDumper(new GraphCollector(new MappingAccessor()), $sqlWriter, $registry);

        return new SubsetDeleter($registry, $subsetDumper, $sqlWriter);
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