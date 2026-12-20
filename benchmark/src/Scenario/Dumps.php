<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Scenario;

use Vagabit\SubsetBundle\Benchmark\Entity\Address;
use Vagabit\SubsetBundle\Benchmark\Entity\Customer;
use Vagabit\SubsetBundle\Benchmark\Entity\Shipment;
use Vagabit\SubsetBundle\Benchmark\Entity\ShipmentEvent;
use Vagabit\SubsetBundle\Benchmark\Runner\BenchmarkContext;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Config\TableSelection;

/**
 * The dump configurations used by the scenarios.
 *
 * Customer subsets select the first N customers by ID and discover their orders (depth 1) and order lines (depth 2)
 * backwards; customers are excluded from backward discovery so referrals don't pull in unrelated customers. Owning
 * references (address, country, referrer chain, products) and owning many-to-many tag rows are always included, and
 * the unmapped `audit_log` rows linked to collected customers are added.
 *
 * @internal
 */
final class Dumps
{
    /** Rows per INSERT statement in SQL dumps; recorded in the results. */
    public const INSERT_BATCH_SIZE = 100;
    public const HMAC_SECRET = 'benchmark-secret';

    public static function customers(BenchmarkContext $context, string $name, EntitySelection $seeds, array $anonymization = []): DumpConfig
    {
        return new DumpConfig(
            $name,
            entities: [$seeds],
            outputDirectory: $context->outputDirectory,
            options: new DumpOptions(
                followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_OWNING,
                insertBatchSize: self::INSERT_BATCH_SIZE,
                autodiscovery: true,
                autodiscoveryDepth: 2,
                autodiscoveryExclude: [Customer::class, Shipment::class, ShipmentEvent::class],
            ),
            anonymization: $anonymization,
            tables: [new TableSelection('audit_log', linked: ['customer'])],
        );
    }

    public static function customerPercentage(BenchmarkContext $context, string $name, int $percent, array $anonymization = []): DumpConfig
    {
        $limit = max(1, intdiv($context->customers() * $percent, 100));

        return self::customers($context, $name, new EntitySelection(Customer::class, limit: $limit), $anonymization);
    }

    public static function customerCount(BenchmarkContext $context, string $name, int $count, array $anonymization = []): DumpConfig
    {
        $limit = min($count, $context->customers());

        return self::customers($context, $name, new EntitySelection(Customer::class, limit: $limit), $anonymization);
    }

    public static function shipments(BenchmarkContext $context, string $name, int $percent): DumpConfig
    {
        $limit = max(1, intdiv($context->customers() * $percent, 100));

        return new DumpConfig(
            $name,
            entities: [new EntitySelection(Customer::class, limit: $limit)],
            outputDirectory: $context->outputDirectory,
            options: new DumpOptions(
                followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_OWNING,
                insertBatchSize: self::INSERT_BATCH_SIZE,
                autodiscovery: true,
                autodiscoveryDepth: 3,
                autodiscoveryExclude: [Customer::class],
            ),
            tables: [new TableSelection('audit_log', linked: ['customer'])],
        );
    }

    /** @param list<array{purchaseOrderId: int, seq: int}> $ids */
    public static function shipmentIds(BenchmarkContext $context, string $name, array $ids): DumpConfig
    {
        return new DumpConfig(
            $name,
            entities: [new EntitySelection(Shipment::class, ids: $ids)],
            outputDirectory: $context->outputDirectory,
            options: new DumpOptions(
                followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_OWNING,
                insertBatchSize: self::INSERT_BATCH_SIZE,
                autodiscovery: true,
                autodiscoveryDepth: 1,
            ),
        );
    }

    /** @param list<int> $ids */
    public static function autodiscovery(BenchmarkContext $context, string $name, string $class, array $ids, int $depth): DumpConfig
    {
        return new DumpConfig(
            $name,
            entities: [new EntitySelection($class, ids: $ids)],
            outputDirectory: $context->outputDirectory,
            options: new DumpOptions(
                followManyToManyMode: DumpOptions::FOLLOW_MANY_TO_MANY_OWNING,
                insertBatchSize: self::INSERT_BATCH_SIZE,
                autodiscovery: true,
                autodiscoveryDepth: $depth,
            ),
        );
    }

    /** Fixed, template, HMAC, null and field-path rules on customer and address PII. */
    public static function anonymization(): array
    {
        return [
            'secret' => self::HMAC_SECRET,
            'entities' => [
                Customer::class => [
                    'email' => ['strategy' => 'hmac', 'length' => 16],
                    'firstName' => ['strategy' => 'fixed', 'value' => '[redacted]'],
                    'lastName' => ['strategy' => 'template', 'template' => 'customer-{key}'],
                    'phone' => null,
                ],
                Address::class => [
                    'street' => ['strategy' => 'field', 'field' => 'country.name'],
                ],
            ],
        ];
    }
}
