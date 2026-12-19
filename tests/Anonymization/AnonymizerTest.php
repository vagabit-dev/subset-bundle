<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Anonymization;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\AnonymizationContext;
use Vagabit\SubsetBundle\Anonymization\Anonymizer;
use Vagabit\SubsetBundle\Anonymization\FieldAnonymizerInterface;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\Record;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\DigitalItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\SingleTableItem;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;

final class AnonymizerTest extends TestCase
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

    public function testAppliesFixedFieldTemplateAndNullStrategies(): void
    {
        [$country, $address] = $this->persistAddressGraph();
        $user = new UserAccount('alice@example.test', $address);
        $singleTableItem = new SingleTableItem('Download');
        $this->entityManager->persist($user);
        $this->entityManager->persist($singleTableItem);
        $this->entityManager->flush();

        $dump = new DumpConfig('strategies', entities: [UserAccount::class, SingleTableItem::class], anonymization: [
            'entities' => [
                UserAccount::class => ['email' => ['strategy' => 'fixed', 'value' => 'anonymous@example.test']],
                Address::class => ['street' => ['strategy' => 'field', 'field' => 'country.name']],
                Country::class => ['name' => ['strategy' => 'template', 'template' => 'country-{key}-{name}']],
                SingleTableItem::class => ['name' => 'null'],
            ],
        ]);

        $records = $this->collect($dump);

        self::assertSame('anonymous@example.test', $records['user_accounts'][0]->columns['email']);
        self::assertSame('Exampleland', $records['addresses'][0]->columns['street']);
        self::assertSame('country-'.$this->entityId($country).'-Exampleland', $records['countries'][0]->columns['name']);
        self::assertNull($records['single_table_items'][0]->columns['name']);
    }

    public function testRecordFingerprintAndVersionAreCapturedBeforeAnonymization(): void
    {
        [, $address] = $this->persistAddressGraph();
        $this->entityManager->persist(new UserAccount('alice@example.test', $address));
        $this->entityManager->flush();

        $plainRecords = $this->collect(new DumpConfig('plain-fingerprint', entities: [UserAccount::class]));
        $anonymizedRecords = $this->collect(new DumpConfig(
            'anonymized-fingerprint',
            entities: [new EntitySelection(UserAccount::class, changeDetection: 'both', versionField: 'email')],
            anonymization: [
                'entities' => [UserAccount::class => ['email' => ['strategy' => 'fixed', 'value' => 'masked@example.test']]],
            ],
        ));

        $plainUser = $plainRecords['user_accounts'][0];
        $anonymizedUser = $anonymizedRecords['user_accounts'][0];
        self::assertSame('alice@example.test', $plainUser->columns['email']);
        self::assertSame('masked@example.test', $anonymizedUser->columns['email']);
        self::assertSame($plainUser->fingerprint, $anonymizedUser->fingerprint);
        self::assertSame('alice@example.test', $anonymizedUser->version);
    }

    public function testHmacIsDeterministicTruncatedAndKeepsNullValuesNull(): void
    {
        [, $address] = $this->persistAddressGraph();
        $user = new UserAccount('alice@example.test', $address);
        $digitalItem = new DigitalItem('Download');
        $digitalItem->downloadUrl = 'https://example.test/download';
        $nullUrlItem = new DigitalItem('No URL');
        $this->entityManager->persist($user);
        $this->entityManager->persist($digitalItem);
        $this->entityManager->persist($nullUrlItem);
        $this->entityManager->flush();

        $dump = new DumpConfig('hmac', entities: [UserAccount::class, DigitalItem::class], anonymization: [
            'secret' => 'test-secret',
            'entities' => [
                UserAccount::class => ['email' => ['strategy' => 'hmac', 'length' => 12]],
                DigitalItem::class => ['downloadUrl' => 'hmac'],
            ],
        ]);
        $records = $this->collect($dump);

        self::assertSame(substr(hash_hmac('sha256', 'alice@example.test', 'test-secret'), 0, 12), $records['user_accounts'][0]->columns['email']);
        $urls = array_column(array_map(static fn (Record $record): array => $record->columns, $records['single_table_items']), 'downloadUrl');
        self::assertContains(hash_hmac('sha256', 'https://example.test/download', 'test-secret'), $urls);
        self::assertContains(null, $urls);
    }

    public function testDefaultStrategyAndPerDumpRulesMergeByEntityField(): void
    {
        [, $address] = $this->persistAddressGraph();
        $user = new UserAccount('alice@example.test', $address);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $global = AnonymizationConfig::fromArray([
            'default_strategy' => ['strategy' => 'fixed', 'value' => 'global-mask'],
            'entities' => [
                UserAccount::class => ['email' => []],
                Country::class => ['name'],
            ],
        ]);
        $dump = new DumpConfig('merged', entities: [UserAccount::class], anonymization: [
            'entities' => [UserAccount::class => ['email' => ['strategy' => 'fixed', 'value' => 'dump-mask']]],
        ]);
        $records = $this->collect($dump, $global->merge($dump->anonymization));

        self::assertSame('dump-mask', $records['user_accounts'][0]->columns['email']);
        self::assertSame('global-mask', $records['countries'][0]->columns['name']);
        self::assertSame('global-mask', $global->defaultRule?->value);
    }

    public function testNullRuleExplicitlySetsFieldToNullWhenDefaultStrategyIsConfigured(): void
    {
        [, $address] = $this->persistAddressGraph();
        $this->entityManager->persist(new UserAccount('alice@example.test', $address));
        $this->entityManager->flush();

        $global = AnonymizationConfig::fromArray([
            'default_strategy' => ['strategy' => 'fixed', 'value' => 'global-mask'],
        ]);
        $dump = new DumpConfig('null-rule', entities: [UserAccount::class], anonymization: [
            'entities' => [UserAccount::class => ['email' => null]],
        ]);
        $records = $this->collect($dump, $global->merge($dump->anonymization));

        self::assertNull($records['user_accounts'][0]->columns['email']);
    }

    public function testRejectsNonStringFieldsInEntityRuleList(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Anonymization fields for "%s" must be strings.', UserAccount::class));

        AnonymizationConfig::fromArray([
            'entities' => [UserAccount::class => [123]],
        ]);
    }

    public function testRejectsUnknownAndIdentifierFields(): void
    {
        [, $address] = $this->persistAddressGraph();
        $this->entityManager->persist(new UserAccount('alice@example.test', $address));
        $this->entityManager->flush();

        foreach (['missing' => 'Cannot anonymize unknown field', 'id' => 'Identifier field'] as $field => $message) {
            $dump = new DumpConfig('invalid-'.$field, entities: [UserAccount::class], anonymization: [
                'entities' => [UserAccount::class => [$field => 'null']],
            ]);
            try {
                $this->collect($dump);
                self::fail(sprintf('Expected anonymization of "%s" to fail.', $field));
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public function testHmacRequiresSecretForNonNullValues(): void
    {
        [, $address] = $this->persistAddressGraph();
        $this->entityManager->persist(new UserAccount('alice@example.test', $address));
        $this->entityManager->flush();

        $dump = new DumpConfig('missing-secret', entities: [UserAccount::class], anonymization: [
            'entities' => [UserAccount::class => ['email' => 'hmac']],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a non-empty secret');
        $this->collect($dump);
    }

    public function testCustomAnonymizerReceivesPhpValueAndOptions(): void
    {
        [, $address] = $this->persistAddressGraph();
        $user = new UserAccount('alice@example.test', $address);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $dump = new DumpConfig('custom', entities: [UserAccount::class], anonymization: [
            'entities' => [UserAccount::class => [
                'email' => ['anonymizer' => TestFieldAnonymizer::class, 'options' => ['suffix' => 'redacted']],
            ]],
        ]);
        $records = $this->collect($dump, anonymizer: new Anonymizer(new MappingAccessor()));

        self::assertSame('alice@example.test-email-redacted', $records['user_accounts'][0]->columns['email']);
    }

    public function testCustomAnonymizerServiceMustImplementItsInterface(): void
    {
        [, $address] = $this->persistAddressGraph();
        $this->entityManager->persist(new UserAccount('alice@example.test', $address));
        $this->entityManager->flush();

        $container = new class implements \Psr\Container\ContainerInterface {
            public function get(string $id): mixed
            {
                return new \stdClass();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $dump = new DumpConfig('invalid-custom', entities: [UserAccount::class], anonymization: [
            'entities' => [UserAccount::class => ['email' => ['anonymizer' => 'invalid.service']]],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement '.FieldAnonymizerInterface::class);
        $this->collect($dump, anonymizer: new Anonymizer(new MappingAccessor(), customAnonymizers: $container));
    }

    public function testResolvesCustomAnonymizerServiceId(): void
    {
        [, $address] = $this->persistAddressGraph();
        $this->entityManager->persist(new UserAccount('alice@example.test', $address));
        $this->entityManager->flush();

        $container = new class implements \Psr\Container\ContainerInterface {
            public function get(string $id): mixed
            {
                return new TestFieldAnonymizer();
            }

            public function has(string $id): bool
            {
                return $id === 'test.anonymizer';
            }
        };
        $dump = new DumpConfig('custom-service', entities: [UserAccount::class], anonymization: [
            'entities' => [UserAccount::class => [
                'email' => ['strategy' => 'custom', 'anonymizer' => 'test.anonymizer', 'options' => ['suffix' => 'service']],
            ]],
        ]);
        $records = $this->collect($dump, anonymizer: new Anonymizer(new MappingAccessor(), customAnonymizers: $container));

        self::assertSame('alice@example.test-email-service', $records['user_accounts'][0]->columns['email']);
    }

    public function testRejectsUnknownCustomAnonymizer(): void
    {
        [, $address] = $this->persistAddressGraph();
        $this->entityManager->persist(new UserAccount('alice@example.test', $address));
        $this->entityManager->flush();

        $dump = new DumpConfig('unknown-custom', entities: [UserAccount::class], anonymization: [
            'entities' => [UserAccount::class => ['email' => ['anonymizer' => 'missing.anonymizer']]],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('neither a registered anonymizer service nor an instantiable');
        $this->collect($dump, anonymizer: new Anonymizer(new MappingAccessor()));
    }

    private function persistAddressGraph(): array
    {
        $country = new Country('Exampleland');
        $address = new Address('Main Street', $country);
        $this->entityManager->persist($country);
        $this->entityManager->persist($address);
        $this->entityManager->flush();

        return [$country, $address];
    }

    private function collect(DumpConfig $dump, ?AnonymizationConfig $anonymization = null, ?Anonymizer $anonymizer = null): array
    {
        $mappingAccessor = new MappingAccessor();

        return $this->recordsFor((new GraphCollector($mappingAccessor, anonymizer: $anonymizer))->collect($this->entityManager, $dump, null, $anonymization)->records());
    }

    /** @param array<string, Record> $records @return array<string, list<Record>> */
    private function recordsFor(array $records): array
    {
        $grouped = [];
        foreach ($records as $record) {
            $grouped[$record->table][] = $record;
        }

        return $grouped;
    }

    private function entityId(object $entity): string
    {
        return (string) $this->entityManager->getUnitOfWork()->getEntityIdentifier($entity)['id'];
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

final class TestFieldAnonymizer implements FieldAnonymizerInterface
{
    public function anonymize(mixed $value, AnonymizationContext $context): mixed
    {
        return $value.'-'.$context->field.'-'.$context->options['suffix'];
    }
}