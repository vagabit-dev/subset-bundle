<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Config\ReferencingSelection;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\LocaleMessage;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\PurchaseOrder;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserGroup;

/**
 * Guards the batched collection: the number of queries must not depend on the number of collected records.
 */
final class GraphCollectorBatchingTest extends TestCase
{
    private QueryCounter $queries;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $this->queries = new QueryCounter();
    }

    public function testQueryCountDoesNotGrowWithTheNumberOfRecords(): void
    {
        [$smallQueries, $smallSql] = $this->dumpOrders(10);
        [$largeQueries, $largeSql] = $this->dumpOrders(60);

        // Rows, proxies, collections and join rows are loaded per level and batch, not per record.
        self::assertSame($smallQueries, $largeQueries);
        self::assertLessThan(25, $largeQueries);

        $this->assertImports($smallSql, 10);
        $this->assertImports($largeSql, 60);
    }

    public function testFollowedReferencingEntitiesAreCollectedInBatches(): void
    {
        $small = $this->dumpGroupsWithFollowedMembers(10);
        $large = $this->dumpGroupsWithFollowedMembers(60);

        self::assertSame($small, $large);
    }

    public function testAutodiscoveryQueriesAreBatchedByAssociationAndLevel(): void
    {
        $small = $this->dumpUsersWithAutodiscovery(10);
        $large = $this->dumpUsersWithAutodiscovery(150);

        self::assertSame(1, $small[1]);
        self::assertSame(1, $large[1]);
    }

    public function testCompositeIdentifiersAreLoadedTogetherInSelectionOrder(): void
    {
        $entityManager = $this->createEntityManager();
        foreach (['en', 'fr', 'de'] as $locale) {
            foreach (['a', 'b', 'c'] as $key) {
                $entityManager->persist(new LocaleMessage($locale, $key, $locale.'-'.$key));
            }
        }
        $entityManager->flush();
        $entityManager->clear();

        $ids = [
            ['locale' => 'fr', 'messageKey' => 'b'],
            ['locale' => 'it', 'messageKey' => 'missing'],
            ['locale' => 'en', 'messageKey' => 'a'],
            ['locale' => 'de', 'messageKey' => 'c'],
        ];
        $this->queries->count = 0;
        $graph = (new GraphCollector(new MappingAccessor()))->collect($entityManager, new DumpConfig('messages', entities: [
            new EntitySelection(LocaleMessage::class, ids: $ids, limit: 2),
        ]));

        self::assertSame(['fr-b', 'en-a'], array_values(array_map(
            static fn ($record): string => (string) $record->columns['message'],
            $graph->records(),
        )));
        // One query selects the identifiers and one fetches the rows, instead of one findOneBy() per identifier.
        self::assertSame(2, $this->queries->count);
        $entityManager->close();
    }

    public function testCompositeIdentifierSelectionHonoursWhereCriteria(): void
    {
        $entityManager = $this->createEntityManager();
        $entityManager->persist(new LocaleMessage('en', 'a', 'keep'));
        $entityManager->persist(new LocaleMessage('en', 'b', 'skip'));
        $entityManager->flush();
        $entityManager->clear();

        $graph = (new GraphCollector(new MappingAccessor()))->collect($entityManager, new DumpConfig('messages', entities: [
            new EntitySelection(
                LocaleMessage::class,
                ids: [['locale' => 'en', 'messageKey' => 'a'], ['locale' => 'en', 'messageKey' => 'b']],
                where: ['message' => 'keep'],
            ),
        ]));

        self::assertSame(['keep'], array_values(array_map(
            static fn ($record): string => (string) $record->columns['message'],
            $graph->records(),
        )));
        $entityManager->close();
    }

    public function testAnonymizedRowsKeepTheirLinks(): void
    {
        $entityManager = $this->createEntityManager();
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('member@example.test', $address);
        $group = new UserGroup('reviewers');
        $account->addGroup($group);
        foreach ([$country, $address, $account, $group] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
        $entityManager->clear();

        $dump = new DumpConfig(
            'anonymized',
            entities: [new EntitySelection(UserAccount::class, ids: [1])],
            anonymization: ['entities' => [UserAccount::class => ['email' => ['strategy' => 'fixed', 'value' => 'anonymous@example.test']]]],
        );
        $graph = (new GraphCollector(new MappingAccessor()))->collect($entityManager, $dump);
        $recordsByTable = [];
        foreach ($graph->records() as $record) {
            $recordsByTable[$record->table][] = $record;
        }

        self::assertSame('anonymous@example.test', $recordsByTable['user_accounts'][0]->columns['email']);
        self::assertCount(1, $recordsByTable['account_groups']);
        self::assertContains($recordsByTable['user_accounts'][0]->key, $recordsByTable['account_groups'][0]->dependencies);
        self::assertContains($recordsByTable['addresses'][0]->key, $recordsByTable['user_accounts'][0]->dependencies);
        $entityManager->close();
    }

    /** @return array{int, string} */
    private function dumpOrders(int $count): array
    {
        $entityManager = $this->createEntityManager();
        $groups = [new UserGroup('readers'), new UserGroup('writers'), new UserGroup('admins')];
        foreach ($groups as $group) {
            $entityManager->persist($group);
        }
        for ($index = 0; $index < $count; ++$index) {
            $country = new Country('Country '.$index);
            $address = new Address('Street '.$index, $country);
            $account = new UserAccount(sprintf('user-%d@example.test', $index), $address);
            $account->addGroup($groups[$index % 3]);
            $account->addGroup($groups[($index + 1) % 3]);
            foreach ([$country, $address, $account, new PurchaseOrder('PO-'.$index, $account)] as $entity) {
                $entityManager->persist($entity);
            }
        }
        $entityManager->flush();
        $entityManager->clear();

        $dump = new DumpConfig('orders', entities: [new EntitySelection(PurchaseOrder::class)]);
        $this->queries->count = 0;
        $graph = (new GraphCollector(new MappingAccessor()))->collect($entityManager, $dump);
        $queries = $this->queries->count;

        // orders, accounts, addresses and countries, plus the 3 groups and 2 join rows per account.
        self::assertCount(4 * $count + 3 + 2 * $count, $graph->records());
        $sql = (new SqlWriter())->write($graph, $entityManager->getConnection()->getDatabasePlatform(), new DumpOptions());
        $entityManager->close();

        return [$queries, $sql];
    }

    private function dumpGroupsWithFollowedMembers(int $count): int
    {
        $entityManager = $this->createEntityManager();
        $group = new UserGroup('members');
        $entityManager->persist($group);
        for ($index = 0; $index < $count; ++$index) {
            $country = new Country('Country '.$index);
            $address = new Address('Street '.$index, $country);
            $account = new UserAccount(sprintf('user-%d@example.test', $index), $address);
            $account->addGroup($group);
            foreach ([$country, $address, $account] as $entity) {
                $entityManager->persist($entity);
            }
        }
        $entityManager->flush();
        $entityManager->clear();

        $dump = new DumpConfig('groups', entities: [new EntitySelection(
            UserGroup::class,
            referencing: [new ReferencingSelection(UserAccount::class, followAssociation: true)],
        )]);
        $this->queries->count = 0;
        $graph = (new GraphCollector(new MappingAccessor()))->collect($entityManager, $dump);
        $queries = $this->queries->count;

        self::assertCount(1 + 4 * $count, $graph->records());
        $entityManager->close();

        return $queries;
    }

    /** @return array{int, int} total SQL queries and reverse-association query count */
    private function dumpUsersWithAutodiscovery(int $count): array
    {
        $entityManager = $this->createEntityManager();
        for ($index = 0; $index < $count; ++$index) {
            $country = new Country('Country '.$index);
            $address = new Address('Street '.$index, $country);
            $account = new UserAccount(sprintf('user-%d@example.test', $index), $address);
            foreach ([$country, $address, $account, new PurchaseOrder('PO-'.$index, $account)] as $entity) {
                $entityManager->persist($entity);
            }
        }
        $entityManager->flush();
        $entityManager->clear();

        $dump = new DumpConfig(
            'autodiscovered-users',
            entities: [new EntitySelection(UserAccount::class)],
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 1),
        );
        $this->queries->count = 0;
        $this->queries->statements = [];
        $graph = (new GraphCollector(new MappingAccessor()))->collect($entityManager, $dump);
        $queries = $this->queries->count;
        $reverseQueries = count(array_filter(
            $this->queries->statements,
            static fn (string $statement): bool => str_contains(strtolower($statement), 'purchase_orders') && str_contains(strtolower($statement), 'user_accounts'),
        ));

        self::assertCount(4 * $count, $graph->records());
        $entityManager->close();

        return [$queries, $reverseQueries];
    }

    private function assertImports(string $sql, int $count): void
    {
        $target = $this->createEntityManager();
        $connection = $target->getConnection();
        $connection->executeStatement('PRAGMA foreign_keys=ON');
        foreach (explode(";\n", $sql) as $statement) {
            if (trim($statement) !== '' && !str_starts_with(trim($statement), 'PRAGMA')) {
                $connection->executeStatement($statement);
            }
        }

        self::assertSame($count, (int) $connection->fetchOne('SELECT COUNT(*) FROM purchase_orders'));
        self::assertSame($count, (int) $connection->fetchOne('SELECT COUNT(*) FROM user_accounts'));
        self::assertSame($count, (int) $connection->fetchOne('SELECT COUNT(*) FROM countries'));
        self::assertSame(2 * $count, (int) $connection->fetchOne('SELECT COUNT(*) FROM account_groups'));
        self::assertSame([], $connection->fetchFirstColumn('PRAGMA foreign_key_check'));
        $target->close();
    }

    private function createEntityManager(): EntityManager
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Fixtures/Entity'], true);
        if (PHP_VERSION_ID >= 80400 && method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $configuration->setMiddlewares([new Middleware($this->queries)]);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = method_exists(EntityManager::class, 'create')
            ? EntityManager::create($connection, $configuration)
            : new EntityManager($connection, $configuration);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        return $entityManager;
    }
}

/** Counts the SQL queries and statements executed through the DBAL logging middleware. */
final class QueryCounter extends AbstractLogger
{
    public int $count = 0;

    /** @var list<string> */
    public array $statements = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (str_starts_with((string) $message, 'Executing')) {
            ++$this->count;
            $this->statements[] = (string) ($context['sql'] ?? $message);
        }
    }
}
