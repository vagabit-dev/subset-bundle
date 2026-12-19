<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Config\ReferencingSelection;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\DumpProgressListenerInterface;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Selection\IdSelectorInterface;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\AbstractBookItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\BinaryDocument;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\BookItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\BookReview;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\DigitalItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\EBookItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\JoinedItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\ItemNote;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\LocaleMessage;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\OrderLine;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Payment;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\PaymentRefund;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\PurchaseOrder;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\SingleTableItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserGroup;

final class GraphCollectorTest extends TestCase
{
    private EntityManager $entityManager;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite extension is not available.');
        }

        $this->entityManager = $this->createEntityManager();
        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->isOpen()) {
            $this->entityManager->close();
        }
    }

    public function testAutodiscoveryExpandsBackwardsToTheConfiguredDepth(): void
    {
        $country = new Country('Exampleland');
        $sharedAddress = new Address('Main Street', $country);
        $account = new UserAccount('orders@example.test', $sharedAddress);
        $otherAccount = new UserAccount('other@example.test', $sharedAddress);
        $firstOrder = new PurchaseOrder('PO-1', $account);
        $secondOrder = new PurchaseOrder('PO-2', $account);
        $line = new OrderLine('First line', $firstOrder);
        $payment = new Payment('PAY-1', $firstOrder);
        $refund = new PaymentRefund('REF-1', $payment);
        foreach ([$country, $sharedAddress, $account, $otherAccount, $firstOrder, $secondOrder, $line, $payment, $refund] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $collect = function (?int $depth): array {
            $dump = new DumpConfig(
                'autodiscovery-depth',
                entities: [new EntitySelection(UserAccount::class, ids: [1])],
                options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: $depth),
            );
            $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
            $counts = [];
            foreach ($graph->records() as $record) {
                $counts[$record->table] = ($counts[$record->table] ?? 0) + 1;
            }

            return $counts;
        };

        $depthOne = $collect(1);
        self::assertSame(1, $depthOne['user_accounts'] ?? 0);
        self::assertSame(2, $depthOne['purchase_orders'] ?? 0);
        self::assertSame(0, $depthOne['order_lines'] ?? 0);
        self::assertSame(0, $depthOne['payments'] ?? 0);

        $depthTwo = $collect(2);
        self::assertSame(1, $depthTwo['user_accounts'] ?? 0);
        self::assertSame(2, $depthTwo['purchase_orders'] ?? 0);
        self::assertSame(1, $depthTwo['order_lines'] ?? 0);
        self::assertSame(1, $depthTwo['payments'] ?? 0);
        self::assertSame(0, $depthTwo['payment_refunds'] ?? 0);

        $unlimited = $collect(null);
        self::assertSame(1, $unlimited['payment_refunds'] ?? 0);

        $explicitAndAutomatic = new DumpConfig(
            'explicit-and-automatic-referencing',
            entities: [new EntitySelection(UserAccount::class, ids: [1], referencing: [new ReferencingSelection(PurchaseOrder::class)])],
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 1),
        );
        $combinedGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $explicitAndAutomatic);
        $combinedOrders = array_filter($combinedGraph->records(), static fn ($record): bool => $record->table === 'purchase_orders');
        self::assertCount(2, $combinedOrders);
    }

    public function testAutodiscoveryExcludesClassesWithoutBlockingForwardDependencies(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('orders@example.test', $address);
        $otherAccount = new UserAccount('other@example.test', $address);
        $firstOrder = new PurchaseOrder('PO-1', $account);
        $secondOrder = new PurchaseOrder('PO-2', $account);
        foreach ([$country, $address, $account, $otherAccount, $firstOrder, $secondOrder] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $excludedDump = new DumpConfig(
            'exclude-purchases',
            entities: [new EntitySelection(UserAccount::class, ids: [1])],
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: null, autodiscoveryExclude: [PurchaseOrder::class]),
        );
        $excludedGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $excludedDump);
        $excludedTables = array_map(static fn ($record): string => $record->table, array_values($excludedGraph->records()));
        self::assertNotContains('purchase_orders', $excludedTables);

        $forwardDump = new DumpConfig(
            'forward-excluded-account',
            entities: [new EntitySelection(PurchaseOrder::class, ids: [1])],
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: null, autodiscoveryExclude: [UserAccount::class]),
        );
        $forwardGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $forwardDump);
        $forwardTables = array_map(static fn ($record): string => $record->table, array_values($forwardGraph->records()));
        self::assertContains('user_accounts', $forwardTables);
        self::assertSame(1, count(array_filter($forwardTables, static fn (string $table): bool => $table === 'user_accounts')));
    }

    public function testAutodiscoveryMatchesAssociationsTargetingAnInheritanceParent(): void
    {
        $book = new BookItem('A book', '9780000000001');
        $note = new ItemNote('A note', $book);
        $this->entityManager->persist($book);
        $this->entityManager->persist($note);
        $this->entityManager->flush();

        $dump = new DumpConfig(
            'inherited-autodiscovery',
            entities: [new EntitySelection(BookItem::class, ids: [1])],
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 1),
        );
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $tables = array_map(static fn ($record): string => $record->table, array_values($graph->records()));

        self::assertContains('item_notes', $tables);
    }

    public function testSummaryReportsCountsDepthAssociationsAndCutOffs(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('orders@example.test', $address);
        $order = new PurchaseOrder('PO-1', $account);
        $line = new OrderLine('First line', $order);
        $payment = new Payment('PAY-1', $order);
        $refund = new PaymentRefund('REF-1', $payment);
        foreach ([$country, $address, $account, $order, $line, $payment, $refund] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $dump = new DumpConfig(
            'summary',
            entities: [new EntitySelection(UserAccount::class, ids: [1])],
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 2),
        );
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->entityManager);
        $dumper = new SubsetDumper(new GraphCollector(new MappingAccessor()), new SqlWriter(), $registry);

        $report = $dumper->summarize($dump);

        self::assertSame(6, $report->recordCount);
        self::assertSame(2, $report->maxDepthReached);
        self::assertSame(3, $report->levels);
        self::assertSame(1, $report->countsByEntity[UserAccount::class]);
        self::assertSame(1, $report->countsByDepth[0][UserAccount::class]);
        self::assertSame(1, $report->countsByDepth[1][PurchaseOrder::class]);
        self::assertSame(1, $report->countsByDepth[2][OrderLine::class]);
        self::assertSame(1, $report->countsByDepth[2][Payment::class]);
        self::assertSame(1, $report->associations[0]['rows']);
        self::assertCount(1, $report->cutOffs);
        self::assertSame(PaymentRefund::class, $report->cutOffs[0]['class']);
        self::assertSame('payment', $report->cutOffs[0]['field']);
        self::assertSame(1, $report->cutOffs[0]['rows']);
        self::assertFalse($report->cutOffs[0]['nullable']);
        self::assertTrue($report->hasNonNullableCutOffs());
    }

    public function testRecursivelyDumpsDependenciesJoinRowsAndImportsIntoAnEmptySchema(): void
    {
        $debugMessages = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(static function ($message) use (&$debugMessages): void {
            $debugMessages[] = (string) $message;
        });

        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $firstUser = new UserAccount('first@example.test', $address);
        $manager = new UserAccount('manager@example.test', $address);
        $firstUser->manager = $manager;
        $manager->manager = $firstUser;
        $group = new UserGroup('reviewers');
        $firstUser->addGroup($group);
        $order = new PurchaseOrder('PO-1', $firstUser);

        foreach ([$country, $address, $firstUser, $manager, $group, $order] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $dump = new DumpConfig('orders', entities: [new EntitySelection(PurchaseOrder::class, ids: [1])]);
        $graph = (new GraphCollector(new MappingAccessor(), logger: $logger))->collect($this->entityManager, $dump);
        $tables = array_map(static fn ($record): string => $record->table, array_values($graph->records()));

        self::assertContains('countries', $tables);
        self::assertContains('addresses', $tables);
        self::assertContains('user_accounts', $tables);
        self::assertContains('user_groups', $tables);
        self::assertContains('account_groups', $tables);
        self::assertContains('purchase_orders', $tables);
        self::assertSame([], $graph->warnings());

        $sql = (new SqlWriter())->write($graph, $this->entityManager->getConnection()->getDatabasePlatform(), $dump->options);
        self::assertSame(0, count(array_filter(
            $debugMessages,
            static fn (string $message): bool => str_starts_with($message, 'Dependency cycle detected:'),
        )));
        self::assertStringNotContainsString('-- WARNING: Dependency cycle detected:', $sql);
        self::assertLessThan(strpos($sql, 'INSERT INTO addresses'), strpos($sql, 'INSERT INTO countries'));
        self::assertLessThan(strpos($sql, 'INSERT INTO purchase_orders'), strpos($sql, 'INSERT INTO addresses'));

        $target = $this->createEntityManager();
        (new SchemaTool($target))->createSchema($target->getMetadataFactory()->getAllMetadata());
        $target->getConnection()->executeStatement('PRAGMA foreign_keys=ON');
        foreach (explode(";\n", $sql) as $statement) {
            if (trim($statement) !== '') {
                $target->getConnection()->executeStatement($statement);
            }
        }

        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM countries'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM addresses'));
        self::assertSame(2, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM user_accounts'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM user_groups'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM account_groups'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM purchase_orders'));
        self::assertSame([], $target->getConnection()->fetchFirstColumn('PRAGMA foreign_key_check'));
        $target->close();

        $groupDump = new DumpConfig('group-root', entities: [new EntitySelection(UserGroup::class, ids: [1])]);
        $groupGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $groupDump);
        $groupTables = array_map(static fn ($record): string => $record->table, array_values($groupGraph->records()));
        self::assertContains('user_accounts', $groupTables);
        self::assertContains('account_groups', $groupTables);
    }

    public function testOwningManyToManyModeOnlyFollowsOwningAssociations(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('member@example.test', $address);
        $group = new UserGroup('reviewers');
        $account->addGroup($group);
        foreach ([$country, $address, $account, $group] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $options = new DumpOptions(followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_OWNING);
        $groupDump = new DumpConfig('group-root', entities: [new EntitySelection(UserGroup::class, ids: [1])], options: $options);
        $groupGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $groupDump);
        $groupTables = array_map(static fn ($record): string => $record->table, array_values($groupGraph->records()));
        self::assertContains('user_groups', $groupTables);
        self::assertNotContains('user_accounts', $groupTables);
        self::assertNotContains('account_groups', $groupTables);

        $accountDump = new DumpConfig('account-root', entities: [new EntitySelection(UserAccount::class, ids: [1])], options: $options);
        $accountGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $accountDump);
        $accountTables = array_map(static fn ($record): string => $record->table, array_values($accountGraph->records()));
        self::assertContains('user_accounts', $accountTables);
        self::assertContains('user_groups', $accountTables);
        self::assertContains('account_groups', $accountTables);

        $noneDump = new DumpConfig(
            'no-many-to-many',
            entities: [new EntitySelection(UserAccount::class, ids: [1])],
            options: new DumpOptions(followManyToMany: false),
        );
        $noneGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $noneDump);
        $noneTables = array_map(static fn ($record): string => $record->table, array_values($noneGraph->records()));
        self::assertNotContains('user_groups', $noneTables);
        self::assertNotContains('account_groups', $noneTables);
    }

    public function testAssociationsToJoinedSubclassImportWithForeignKeysEnabled(): void
    {
        $book = new BookItem('A book', '9780000000001');
        $review = new BookReview($book);
        $review->reviewedBooks->add($book);
        $this->entityManager->persist($book);
        $this->entityManager->persist($review);
        $this->entityManager->flush();

        $dump = new DumpConfig(
            'book-reviews',
            entities: [new EntitySelection(BookReview::class, ids: [1])],
            options: new DumpOptions(disableForeignKeys: false),
        );
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $sql = (new SqlWriter())->write($graph, $this->entityManager->getConnection()->getDatabasePlatform(), $dump->options);
        $bookItemInsert = strpos($sql, 'INSERT INTO book_items');
        $reviewInsert = strpos($sql, 'INSERT INTO book_reviews');
        $joinInsert = strpos($sql, 'INSERT INTO reviewed_books');

        self::assertNotFalse($bookItemInsert);
        self::assertNotFalse($reviewInsert);
        self::assertNotFalse($joinInsert);
        self::assertLessThan($reviewInsert, $bookItemInsert);
        self::assertLessThan($joinInsert, $bookItemInsert);

        $target = $this->createEntityManager();
        (new SchemaTool($target))->createSchema($target->getMetadataFactory()->getAllMetadata());
        $target->getConnection()->executeStatement('PRAGMA foreign_keys=ON');
        foreach (explode(";\n", $sql) as $statement) {
            if (trim($statement) !== '') {
                $target->getConnection()->executeStatement($statement);
            }
        }

        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM book_items'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM book_reviews'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM reviewed_books'));
        self::assertSame([], $target->getConnection()->fetchFirstColumn('PRAGMA foreign_key_check'));
        $target->close();
    }

    public function testSelfReferencingManagerChainIsDumpedParentFirst(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $first = new UserAccount('chain-1@example.test', $address);
        $second = new UserAccount('chain-2@example.test', $address);
        $third = new UserAccount('chain-3@example.test', $address);
        $second->manager = $first;
        $third->manager = $second;
        foreach ([$country, $address, $first, $second, $third] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $dump = new DumpConfig(
            'manager-chain',
            entities: [new EntitySelection(UserAccount::class, ids: [3])],
            options: new DumpOptions(disableForeignKeys: false),
        );
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $emails = array_map(
            static fn ($record): string => (string) $record->columns['email'],
            array_values(array_filter($graph->orderedRecords(), static fn ($record): bool => $record->table === 'user_accounts')),
        );
        self::assertSame(['chain-1@example.test', 'chain-2@example.test', 'chain-3@example.test'], $emails);

        $target = $this->createEntityManager();
        (new SchemaTool($target))->createSchema($target->getMetadataFactory()->getAllMetadata());
        $target->getConnection()->executeStatement('PRAGMA foreign_keys=ON');
        $sql = (new SqlWriter())->write($graph, $this->entityManager->getConnection()->getDatabasePlatform(), $dump->options);
        foreach (explode(";\n", $sql) as $statement) {
            if (trim($statement) !== '') {
                $target->getConnection()->executeStatement($statement);
            }
        }

        self::assertSame([], $target->getConnection()->fetchFirstColumn('PRAGMA foreign_key_check'));
        self::assertSame([
            ['email' => 'chain-1@example.test', 'manager_id' => null],
            ['email' => 'chain-2@example.test', 'manager_id' => 1],
            ['email' => 'chain-3@example.test', 'manager_id' => 2],
        ], $target->getConnection()->fetchAllAssociative('SELECT email, manager_id FROM user_accounts ORDER BY id'));
        $target->close();
    }

    public function testSelfReferencingManagerIsNotACycleAndImportsWithForeignKeysEnabled(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('self@example.test', $address);
        $account->manager = $account;
        foreach ([$country, $address, $account] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $dump = new DumpConfig(
            'self-manager',
            entities: [new EntitySelection(UserAccount::class, ids: [1])],
            options: new DumpOptions(disableForeignKeys: false),
        );
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        self::assertSame([], $graph->findCycles());
        self::assertSame([], $graph->warnings());

        $target = $this->createEntityManager();
        (new SchemaTool($target))->createSchema($target->getMetadataFactory()->getAllMetadata());
        $target->getConnection()->executeStatement('PRAGMA foreign_keys=ON');
        $sql = (new SqlWriter())->write($graph, $this->entityManager->getConnection()->getDatabasePlatform(), $dump->options);
        foreach (explode(";\n", $sql) as $statement) {
            if (trim($statement) !== '') {
                $target->getConnection()->executeStatement($statement);
            }
        }

        self::assertSame([], $target->getConnection()->fetchFirstColumn('PRAGMA foreign_key_check'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM user_accounts WHERE manager_id = id AND email = ?',
            ['self@example.test'],
        ));
        $target->close();
    }

    public function testNullableMutualManagerLoopImportsWithForeignKeysEnabled(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $first = new UserAccount('loop-1@example.test', $address);
        $second = new UserAccount('loop-2@example.test', $address);
        $first->manager = $second;
        $second->manager = $first;
        foreach ([$country, $address, $first, $second] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $dump = new DumpConfig(
            'manager-loop',
            entities: [new EntitySelection(UserAccount::class, ids: [1])],
            options: new DumpOptions(disableForeignKeys: false),
        );
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        self::assertSame([], $graph->warnings());

        $target = $this->createEntityManager();
        (new SchemaTool($target))->createSchema($target->getMetadataFactory()->getAllMetadata());
        $target->getConnection()->executeStatement('PRAGMA foreign_keys=ON');
        $sql = (new SqlWriter())->write($graph, $this->entityManager->getConnection()->getDatabasePlatform(), $dump->options);
        foreach (explode(";\n", $sql) as $statement) {
            if (trim($statement) !== '') {
                $target->getConnection()->executeStatement($statement);
            }
        }

        self::assertSame([], $target->getConnection()->fetchFirstColumn('PRAGMA foreign_key_check'));
        self::assertSame([
            ['email' => 'loop-1@example.test', 'manager_email' => 'loop-2@example.test'],
            ['email' => 'loop-2@example.test', 'manager_email' => 'loop-1@example.test'],
        ], $target->getConnection()->fetchAllAssociative(
            'SELECT account.email, manager.email AS manager_email FROM user_accounts account JOIN user_accounts manager ON manager.id = account.manager_id ORDER BY account.email',
        ));
        $target->close();
    }

    public function testReferencingCanFollowAllAssociationsFromMatchedEntities(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $selectedAccount = new UserAccount('selected@example.test', $address);
        $otherAccount = new UserAccount('other@example.test', $address);
        $selectedOrder = new PurchaseOrder('PO-1', $selectedAccount);
        $otherOrder = new PurchaseOrder('PO-2', $otherAccount);
        $selectedPayment = new Payment('PAY-1', $selectedOrder);
        $otherPayment = new Payment('PAY-2', $otherOrder);
        $selectedRefund = new PaymentRefund('REF-1', $selectedPayment);
        $otherRefund = new PaymentRefund('REF-2', $otherPayment);

        foreach ([$country, $address, $selectedAccount, $otherAccount, $selectedOrder, $otherOrder, $selectedPayment, $otherPayment, $selectedRefund, $otherRefund] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $withoutFollowing = new DumpConfig('referencing-without-associations', entities: [new EntitySelection(
            PurchaseOrder::class,
            ids: [1],
            referencing: [new ReferencingSelection(Payment::class)],
        )]);
        $withoutFollowingGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $withoutFollowing);
        $withoutFollowingTables = array_map(static fn ($record): string => $record->table, array_values($withoutFollowingGraph->records()));
        self::assertNotContains('payment_refunds', $withoutFollowingTables);

        $withFollowing = new DumpConfig('referencing-with-associations', entities: [new EntitySelection(
            PurchaseOrder::class,
            ids: [1],
            referencing: [new ReferencingSelection(Payment::class, followAssociation: true)],
        )]);
        $withFollowingGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $withFollowing);
        $refunds = array_values(array_filter(
            $withFollowingGraph->records(),
            static fn ($record): bool => $record->table === 'payment_refunds',
        ));
        self::assertCount(1, $refunds);
        self::assertSame('REF-1', $refunds[0]->columns['reference']);

        $sql = (new SqlWriter())->write($withFollowingGraph, $this->entityManager->getConnection()->getDatabasePlatform(), $withFollowing->options);
        $target = $this->createEntityManager();
        (new SchemaTool($target))->createSchema($target->getMetadataFactory()->getAllMetadata());
        $target->getConnection()->executeStatement('PRAGMA foreign_keys=ON');
        foreach (explode(";\n", $sql) as $statement) {
            if (trim($statement) !== '') {
                $target->getConnection()->executeStatement($statement);
            }
        }

        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM payment_refunds'));
        self::assertSame([], $target->getConnection()->fetchFirstColumn('PRAGMA foreign_key_check'));
        $target->close();
    }

    public function testFollowAssociationExpandsDependenciesOfLazyLoadedEntities(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('selected@example.test', $address);
        $order = new PurchaseOrder('PO-1', $account);
        $payment = new Payment('PAY-1', $order);
        $refund = new PaymentRefund('REF-1', $payment);
        foreach ([$country, $address, $account, $order, $payment, $refund] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $dump = new DumpConfig('referencing-lazy-associations', entities: [new EntitySelection(
            Payment::class,
            ids: [1],
            referencing: [new ReferencingSelection(PaymentRefund::class, followAssociation: true)],
        )]);
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $tables = array_map(static fn ($record): string => $record->table, array_values($graph->records()));

        foreach (['payment_refunds', 'payments', 'purchase_orders', 'user_accounts', 'addresses', 'countries'] as $table) {
            self::assertContains($table, $tables);
        }
    }

    public function testReferencingFollowAssociationIncludesManyToManyWhenGloballyDisabled(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('member@example.test', $address);
        $group = new UserGroup('reviewers');
        $account->addGroup($group);
        foreach ([$country, $address, $account, $group] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $dump = new DumpConfig(
            'referencing-many-to-many',
            entities: [new EntitySelection(
                UserGroup::class,
                ids: [1],
                referencing: [new ReferencingSelection(UserAccount::class, followAssociation: true)],
            )],
            options: new DumpOptions(followManyToMany: false),
        );
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $tables = array_map(static fn ($record): string => $record->table, array_values($graph->records()));

        self::assertContains('user_accounts', $tables);
        self::assertContains('user_groups', $tables);
        self::assertContains('account_groups', $tables);
    }

    public function testMaxRecordsAbortsAndReportsCountsByTable(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('member@example.test', $address);
        foreach ([$country, $address, $account] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $dump = new DumpConfig(
            'limited',
            entities: [new EntitySelection(UserAccount::class, ids: [1])],
            options: new DumpOptions(maxRecords: 1),
        );

        try {
            (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
            self::fail('Expected the record limit to abort collection.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('max_records limit of 1', $exception->getMessage());
            self::assertStringContainsString('addresses=1', $exception->getMessage());
            self::assertStringContainsString('user_accounts=1', $exception->getMessage());
        }
    }

    public function testLongToOneChainDoesNotUseRecursiveCallStack(): void
    {
        $chainLength = 5000;
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $accounts = [];
        for ($index = 0; $index < $chainLength; ++$index) {
            $accounts[] = new UserAccount(sprintf('chain-%d@example.test', $index), $address);
        }
        for ($index = 0; $index < $chainLength - 1; ++$index) {
            $accounts[$index]->manager = $accounts[$index + 1];
        }

        $this->entityManager->persist($country);
        $this->entityManager->persist($address);
        foreach ($accounts as $account) {
            $this->entityManager->persist($account);
        }
        $this->entityManager->flush();
        unset($accounts, $account, $country, $address);
        $this->entityManager->clear();

        $dump = new DumpConfig(
            'long-chain',
            entities: [new EntitySelection(UserAccount::class, where: ['email' => 'chain-0@example.test'])],
            options: new DumpOptions(followManyToMany: false),
        );
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $accountRecords = array_filter(
            $graph->records(),
            static fn ($record): bool => $record->table === 'user_accounts',
        );

        self::assertCount($chainLength, $accountRecords);
    }

    public function testSelectsEntitiesReferencingTheSeedsAndTheirDependencies(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('orders@example.test', $address);
        $order = new PurchaseOrder('PO-1', $account);
        $otherOrder = new PurchaseOrder('PO-2', $account);
        foreach ([$country, $address, $account, $order, $otherOrder] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->persist(new Payment('PAY-1', $order));
        $this->entityManager->persist(new Payment('PAY-2', $otherOrder));
        $this->entityManager->persist(new OrderLine('LINE-1', $order));
        $this->entityManager->persist(new OrderLine('LINE-2', $otherOrder));
        $this->entityManager->flush();

        $dump = new DumpConfig('referencing', entities: [new EntitySelection(
            PurchaseOrder::class,
            ids: [1],
            referencing: [new ReferencingSelection(Payment::class), new ReferencingSelection(OrderLine::class)],
        )], options: new DumpOptions(disableForeignKeys: false));
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $records = array_values($graph->records());
        $payments = array_values(array_filter($records, static fn ($record): bool => $record->table === 'payments'));
        $orderLines = array_values(array_filter($records, static fn ($record): bool => $record->table === 'order_lines'));

        self::assertCount(1, $payments);
        self::assertContains('PAY-1', $payments[0]->columns);
        self::assertCount(1, $orderLines);
        self::assertContains('LINE-1', $orderLines[0]->columns);

        $sql = (new SqlWriter())->write($graph, $this->entityManager->getConnection()->getDatabasePlatform(), $dump->options);
        $target = $this->createEntityManager();
        (new SchemaTool($target))->createSchema($target->getMetadataFactory()->getAllMetadata());
        $target->getConnection()->executeStatement('PRAGMA foreign_keys=ON');
        foreach (explode(";\n", $sql) as $statement) {
            if (trim($statement) !== '') {
                $target->getConnection()->executeStatement($statement);
            }
        }

        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM payments'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM order_lines'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM purchase_orders'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM user_accounts'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM addresses'));
        self::assertSame(1, (int) $target->getConnection()->fetchOne('SELECT COUNT(*) FROM countries'));
        self::assertSame([], $target->getConnection()->fetchFirstColumn('PRAGMA foreign_key_check'));
        $target->close();
    }

    public function testReferencingClassWithoutAssociationToSeedThrows(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('orders@example.test', $address);
        $order = new PurchaseOrder('PO-1', $account);
        foreach ([$country, $address, $account, $order] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not reference');

        $dump = new DumpConfig('invalid-referencing', entities: [new EntitySelection(
            PurchaseOrder::class,
            referencing: [new ReferencingSelection(Country::class)],
        )]);
        (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
    }

    public function testReferencedPathSelectsEntitiesReferencingTheResolvedAssociation(): void
    {
        $country = new Country('Exampleland');
        $otherCountry = new Country('Otherland');
        $sharedAddress = new Address('Main Street', $country);
        $otherAddress = new Address('Other Street', $otherCountry);
        $orderAccount = new UserAccount('orders@example.test', $sharedAddress);
        $sharedAddressAccount = new UserAccount('shared@example.test', $sharedAddress);
        $otherAccount = new UserAccount('other@example.test', $otherAddress);
        $order = new PurchaseOrder('PO-1', $orderAccount);
        foreach ([$country, $otherCountry, $sharedAddress, $otherAddress, $orderAccount, $sharedAddressAccount, $otherAccount, $order] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $dump = new DumpConfig('referenced-path', entities: [new EntitySelection(
            PurchaseOrder::class,
            ids: [1],
            referencing: [new ReferencingSelection(UserAccount::class, 'account.address', 'address')],
        )]);
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $accounts = array_values(array_filter(
            $graph->records(),
            static fn ($record): bool => $record->table === 'user_accounts',
        ));
        $emails = array_map(static fn ($record): string => (string) $record->columns['email'], $accounts);

        self::assertCount(2, $accounts);
        self::assertContains('orders@example.test', $emails);
        self::assertContains('shared@example.test', $emails);
        self::assertNotContains('other@example.test', $emails);
    }

    public function testReferencingPropertyPathSelectsEntitiesByTheResolvedAssociation(): void
    {
        $country = new Country('Exampleland');
        $otherCountry = new Country('Otherland');
        $sharedAddress = new Address('Main Street', $country);
        $otherAddress = new Address('Other Street', $otherCountry);
        $orderAccount = new UserAccount('orders@example.test', $sharedAddress);
        $matchingAccount = new UserAccount('matching@example.test', $sharedAddress);
        $otherAccount = new UserAccount('other@example.test', $otherAddress);
        $order = new PurchaseOrder('PO-1', $orderAccount);
        $matchingOrder = new PurchaseOrder('PO-2', $matchingAccount);
        $otherOrder = new PurchaseOrder('PO-3', $otherAccount);
        foreach ([$country, $otherCountry, $sharedAddress, $otherAddress, $orderAccount, $matchingAccount, $otherAccount, $order, $matchingOrder, $otherOrder] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $dump = new DumpConfig('referencing-property-path', entities: [new EntitySelection(
            PurchaseOrder::class,
            ids: [1],
            referencing: [new ReferencingSelection(PurchaseOrder::class, 'account.address', 'account.address')],
        )]);
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $orders = array_values(array_filter(
            $graph->records(),
            static fn ($record): bool => $record->table === 'purchase_orders',
        ));
        $references = array_map(static fn ($record): string => (string) $record->columns['reference'], $orders);

        self::assertCount(2, $orders);
        self::assertContains('PO-1', $references);
        self::assertContains('PO-2', $references);
        self::assertNotContains('PO-3', $references);
    }

    public function testReferencingPropertyPathMustUseAssociations(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('orders@example.test', $address);
        $order = new PurchaseOrder('PO-1', $account);
        foreach ([$country, $address, $account, $order] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('contains "email", which is not an association of');

        $dump = new DumpConfig('invalid-referencing-property-path', entities: [new EntitySelection(
            PurchaseOrder::class,
            ids: [1],
            referencing: [new ReferencingSelection(PurchaseOrder::class, 'account.address', 'account.email')],
        )]);
        (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
    }

    public function testReferencingPropertyMustBeAnOwningAssociation(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('orders@example.test', $address);
        $order = new PurchaseOrder('PO-1', $account);
        foreach ([$country, $address, $account, $order] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not an owning to-one or many-to-many association');

        $dump = new DumpConfig('invalid-referencing-property', entities: [new EntitySelection(
            PurchaseOrder::class,
            ids: [1],
            referencing: [new ReferencingSelection(UserAccount::class, 'account.address', 'email')],
        )]);
        (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
    }

    public function testReferencedPathMustUseAssociations(): void
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $account = new UserAccount('orders@example.test', $address);
        $order = new PurchaseOrder('PO-1', $account);
        foreach ([$country, $address, $account, $order] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not an association');

        $dump = new DumpConfig('invalid-referenced-path', entities: [new EntitySelection(
            PurchaseOrder::class,
            referencing: [new ReferencingSelection(UserAccount::class, 'account.email')],
        )]);
        (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
    }

    public function testSelectionsIncludeJoinedAndSingleTableInheritanceCompositeIdsAndBinaryValues(): void
    {
        $book = new BookItem('A book', '9780000000001');
        $digital = new DigitalItem('Download');
        $digital->downloadUrl = 'https://example.test/file';
        $message = new LocaleMessage('en', 'welcome', 'Hello');
        $document = new BinaryDocument("\x00\xFF\x10");
        foreach ([$book, $digital, $message, $document] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $dump = new DumpConfig('special', entities: [
            new EntitySelection(JoinedItem::class, where: ['title' => 'A book'], limit: 1),
            new EntitySelection(SingleTableItem::class, where: ['name' => 'Download']),
            new EntitySelection(LocaleMessage::class, ids: [['locale' => 'en', 'messageKey' => 'welcome']]),
            new EntitySelection(BinaryDocument::class),
        ]);
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump);
        $tables = array_map(static fn ($record): string => $record->table, array_values($graph->records()));

        self::assertContains('items', $tables);
        self::assertContains('book_items', $tables);
        self::assertContains('single_table_items', $tables);
        self::assertContains('locale_messages', $tables);
        self::assertContains('binary_documents', $tables);

        $records = array_values($graph->records());
        $binaryRecords = array_values(array_filter($records, static fn ($record): bool => $record->table === 'binary_documents'));
        self::assertCount(1, $binaryRecords);
        self::assertContains('payload', $binaryRecords[0]->binaryColumns);
    }

    public function testSelectionSupportsUnmappedAbstractParentAndConcreteSubclass(): void
    {
        $ebook = new EBookItem('An ebook');
        $this->entityManager->persist($ebook);
        $this->entityManager->flush();

        $abstractDump = new DumpConfig('abstract-book', entities: [new EntitySelection(AbstractBookItem::class)]);
        $abstractGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $abstractDump);
        $abstractTables = array_map(static fn ($record): string => $record->table, array_values($abstractGraph->records()));

        self::assertContains('items', $abstractTables);
        self::assertContains('ebook_items', $abstractTables);

        $concreteDump = new DumpConfig('ebook', entities: [new EntitySelection(EBookItem::class)]);
        $concreteGraph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $concreteDump);
        $concreteTables = array_map(static fn ($record): string => $record->table, array_values($concreteGraph->records()));

        self::assertContains('items', $concreteTables);
        self::assertContains('ebook_items', $concreteTables);
    }

    public function testCombinesCompositeIdsFromFileAndSelector(): void
    {
        $this->entityManager->persist(new LocaleMessage('en', 'from-file', 'Loaded from file'));
        $this->entityManager->persist(new LocaleMessage('fr', 'from-selector', 'Loaded from selector'));
        $this->entityManager->flush();

        $dump = new DumpConfig('composite-sources', entities: [new EntitySelection(
            LocaleMessage::class,
            idsFile: __DIR__.'/../Fixtures/Ids/composite.json',
            selector: IntegrationLocaleMessageSelector::class,
            selectorOptions: ['locale' => 'fr', 'messageKey' => 'from-selector'],
        )]);
        $progress = $this->createMock(DumpProgressListenerInterface::class);
        $progress->expects(self::once())->method('start')->with(2);
        $progress->expects(self::exactly(2))->method('advance');
        $progress->expects(self::once())->method('finish');
        $graph = (new GraphCollector(new MappingAccessor()))->collect($this->entityManager, $dump, $progress);
        $records = array_values(array_filter(
            $graph->records(),
            static fn ($record): bool => $record->table === 'locale_messages',
        ));

        self::assertCount(2, $records);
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

final class IntegrationLocaleMessageSelector implements IdSelectorInterface
{
    public function selectIds(\Doctrine\ORM\EntityManagerInterface $entityManager, string $entityClass, array $options = []): iterable
    {
        return [['locale' => $options['locale'], 'messageKey' => $options['messageKey']]];
    }
}