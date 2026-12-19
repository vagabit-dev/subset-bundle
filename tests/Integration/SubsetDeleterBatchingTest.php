<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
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
use Vagabit\SubsetBundle\Dumper\SubsetDeleter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Profiling\QueryCountingMiddleware;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;
use Vagabit\SubsetBundle\Tests\Benchmark\Entity\ProfileUuidRecord;
use Vagabit\SubsetBundle\Tests\Benchmark\ProfileUuid;
use Vagabit\SubsetBundle\Tests\Benchmark\ProfileUuidType;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\LocaleMessage;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;

final class SubsetDeleterBatchingTest extends TestCase
{
    public function testDeleteQueryCountIsBoundedByTableBatches(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $profiler = new SubsetProfiler();
        if (!Type::hasType(ProfileUuidType::NAME)) {
            Type::addType(ProfileUuidType::NAME, ProfileUuidType::class);
        }
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Fixtures/Entity', __DIR__.'/../Benchmark/Entity'], true);
        if (PHP_VERSION_ID >= 80400 && method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $configuration->setMiddlewares([new QueryCountingMiddleware($profiler)]);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = method_exists(EntityManager::class, 'create')
            ? EntityManager::create($connection, $configuration)
            : new EntityManager($connection, $configuration);

        try {
            (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
            $connection->executeStatement('PRAGMA foreign_keys=ON');
            $accounts = [];
            for ($index = 0; $index < 20; ++$index) {
                $country = new Country('Country '.$index);
                $address = new Address('Street '.$index, $country);
                $entityManager->persist($country);
                $entityManager->persist($address);
                $entityManager->persist(new LocaleMessage('en', 'message-'.$index, 'Message '.$index));
                $entityManager->persist(new ProfileUuidRecord(
                    new ProfileUuid(sprintf('00000000-0000-4000-8000-%012x', $index)),
                    'UUID '.$index,
                ));
                $account = new UserAccount('user-'.$index.'@example.test', $address);
                if ($index > 0 && $index % 2 === 1) {
                    $account->manager = $accounts[$index - 1];
                    $accounts[$index - 1]->manager = $account;
                }
                $accounts[] = $account;
                $entityManager->persist($account);
            }
            $entityManager->flush();
            $entityManager->clear();

            $registry = $this->createMock(ManagerRegistry::class);
            $registry->method('getManager')->willReturn($entityManager);
            $sqlWriter = new SqlWriter();
            $dumper = new SubsetDumper(
                new GraphCollector(new MappingAccessor(), profiler: $profiler),
                $sqlWriter,
                $registry,
                profiler: $profiler,
            );
            $deleter = new SubsetDeleter($registry, $dumper, $sqlWriter, $profiler);
            $profiler->reset();
            $profiler->enable();

            $result = $deleter->delete(new DumpConfig('batch-delete', entities: [
                new EntitySelection(Address::class),
                new EntitySelection(LocaleMessage::class),
                new EntitySelection(ProfileUuidRecord::class),
                new EntitySelection(UserAccount::class),
            ]));

            $phases = $profiler->report()['phases'];
            $deleteStatementCount = $phases['delete']['queries'] - $phases['collect']['queries'];
            self::assertSame(100, $result->deletedRows);
            self::assertLessThan(20, $phases['collect']['queries'], 'Object-valued UUID identifiers should remain in batched row reads.');
            self::assertLessThan(12, $deleteStatementCount, 'Cyclic account deletes and deferred nullable updates should be batched.');
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM addresses'));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM countries'));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM locale_messages'));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM profile_uuid_records'));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM user_accounts'));
        } finally {
            $entityManager->close();
        }
    }
}