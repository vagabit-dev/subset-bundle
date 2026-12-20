<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Anonymization\Scope;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\Scope\ScopeResolver;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Config\ReferencingSelection;
use Vagabit\SubsetBundle\Dumper\AssociationPolicy;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\BookItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\BookReview;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\CustomerProfile;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\DigitalItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\EBookItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\JoinedItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\OrderLine;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Payment;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\PaymentRefund;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\PurchaseOrder;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\SingleTableItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserGroup;

final class ScopeResolverTest extends TestCase
{
    private EntityManager $entityManager;
    private ScopeResolver $scopeResolver;

    protected function setUp(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../../Fixtures/Entity'], true);
        if (PHP_VERSION_ID >= 80400 && method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->entityManager = method_exists(EntityManager::class, 'create')
            ? EntityManager::create($connection, $configuration)
            : new EntityManager($connection, $configuration);
        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        $mappingAccessor = new MappingAccessor();
        $this->scopeResolver = new ScopeResolver($mappingAccessor, new AssociationPolicy($mappingAccessor));
    }

    protected function tearDown(): void
    {
        if ($this->entityManager->isOpen()) {
            $this->entityManager->close();
        }
    }

    public function testOwningToOneScopeIncludesReferencedEntitiesAndImplicitForeignKeys(): void
    {
        $scope = $this->resolve(new DumpConfig('purchase', entities: [PurchaseOrder::class]));

        self::assertArrayHasKey(PurchaseOrder::class, $scope->entities);
        self::assertArrayHasKey(UserAccount::class, $scope->entities);
        self::assertArrayHasKey(Address::class, $scope->entities);
        self::assertArrayHasKey(Country::class, $scope->entities);
        self::assertSame('integer', $scope->entities[PurchaseOrder::class]->fields['account']);
        self::assertContains('account', $scope->entities[PurchaseOrder::class]->implicitKeep);
        self::assertContains('id', $scope->entities[PurchaseOrder::class]->implicitKeep);
    }

    public function testManyToManyModesFollowOwningAndInverseAssociationsAsConfigured(): void
    {
        $none = $this->resolve(new DumpConfig(
            'groups-none',
            entities: [UserAccount::class],
            options: new DumpOptions(followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_NONE),
        ));
        $owning = $this->resolve(new DumpConfig(
            'groups-owning',
            entities: [UserAccount::class],
            options: new DumpOptions(followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_OWNING),
        ));
        $both = $this->resolve(new DumpConfig(
            'groups-both',
            entities: [UserGroup::class],
            options: new DumpOptions(followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_BOTH),
        ));

        self::assertArrayNotHasKey(UserGroup::class, $none->entities);
        self::assertArrayHasKey(UserGroup::class, $owning->entities);
        self::assertArrayHasKey(UserAccount::class, $both->entities);
    }

    public function testReferencingSelectionsHonorFollowAssociation(): void
    {
        $selection = static fn (bool $followAssociation): EntitySelection => new EntitySelection(
            PurchaseOrder::class,
            referencing: [new ReferencingSelection(Payment::class, followAssociation: $followAssociation)],
        );
        $limited = $this->resolve(new DumpConfig(
            'referencing-limited',
            entities: [$selection(false)],
            options: new DumpOptions(followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_NONE),
        ));
        $expanded = $this->resolve(new DumpConfig(
            'referencing-expanded',
            entities: [$selection(true)],
            options: new DumpOptions(followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_NONE),
        ));

        self::assertArrayHasKey(Payment::class, $limited->entities);
        self::assertArrayNotHasKey(PaymentRefund::class, $limited->entities);
        self::assertArrayHasKey(PaymentRefund::class, $expanded->entities);
    }

    public function testAutodiscoveryIncludesReverseReferencesToConfiguredDepthAndHonorsExclusions(): void
    {
        $depthOne = $this->resolve(new DumpConfig(
            'reverse-one',
            entities: [UserAccount::class],
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 1, followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_NONE),
        ));
        $depthTwo = $this->resolve(new DumpConfig(
            'reverse-two',
            entities: [UserAccount::class],
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 2, followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_NONE),
        ));
        $excluded = $this->resolve(new DumpConfig(
            'reverse-excluded',
            entities: [UserAccount::class],
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 2, autodiscoveryExclude: [Payment::class]),
        ));

        self::assertArrayHasKey(PurchaseOrder::class, $depthOne->entities);
        self::assertArrayNotHasKey(OrderLine::class, $depthOne->entities);
        self::assertArrayHasKey(OrderLine::class, $depthTwo->entities);
        self::assertArrayHasKey(Payment::class, $depthTwo->entities);
        self::assertArrayNotHasKey(Payment::class, $excluded->entities);
    }

    public function testInheritanceAndEmbeddedFieldsAreExpandedFromMetadata(): void
    {
        $joined = $this->resolve(new DumpConfig('joined', entities: [JoinedItem::class]));
        $singleTable = $this->resolve(new DumpConfig('single-table', entities: [SingleTableItem::class]));
        $embedded = $this->resolve(new DumpConfig('embedded', entities: [CustomerProfile::class]));

        self::assertArrayHasKey(BookItem::class, $joined->entities);
        self::assertArrayHasKey(EBookItem::class, $joined->entities);
        self::assertArrayHasKey(DigitalItem::class, $singleTable->entities);
        self::assertArrayHasKey('address.street', $embedded->entities[CustomerProfile::class]->fields);
        self::assertArrayHasKey('address.postalCode', $embedded->entities[CustomerProfile::class]->fields);
        self::assertSame(JoinedItem::class, $joined->entities[JoinedItem::class]->declaringFor['title']);
    }

    public function testUnmappedColumnsAreReadFromSchemaOnlyWhenEnabled(): void
    {
        $this->entityManager->getConnection()->executeStatement('ALTER TABLE user_accounts ADD COLUMN extra_note VARCHAR(40) NOT NULL');

        $disabled = $this->resolve(new DumpConfig(
            'unmapped-disabled',
            entities: [UserAccount::class],
            options: new DumpOptions(dumpUnmappedColumns: false),
        ));
        self::assertSame([], $disabled->unmappedColumns);

        $scope = $this->resolve(new DumpConfig(
            'unmapped',
            entities: [UserAccount::class],
            options: new DumpOptions(dumpUnmappedColumns: true),
        ));

        self::assertSame('string', $scope->unmappedColumns['user_accounts']['extra_note']['type']);
        self::assertTrue($scope->unmappedColumns['user_accounts']['extra_note']['notnull']);
        self::assertNull($scope->unmappedColumns['user_accounts']['extra_note']['default']);
    }

    private function resolve(DumpConfig $dump): \Vagabit\SubsetBundle\Anonymization\Scope\AnonymizationScope
    {
        return $this->scopeResolver->resolve($dump, $this->entityManager);
    }
}