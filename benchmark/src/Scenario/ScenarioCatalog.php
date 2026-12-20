<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Scenario;

use Vagabit\SubsetBundle\Benchmark\Entity\Country;
use Vagabit\SubsetBundle\Benchmark\Entity\Customer;
use Vagabit\SubsetBundle\Benchmark\Entity\Product;
use Vagabit\SubsetBundle\Benchmark\Runner\BenchmarkContext;
use Vagabit\SubsetBundle\Benchmark\Seed\Scale;
use Vagabit\SubsetBundle\Config\EntitySelection;

/**
 * All benchmark scenarios, in run order. Each call returns fresh instances, because scenarios keep per-run state.
 *
 * @internal
 */
final class ScenarioCatalog
{
    /** @return array<string, ScenarioInterface> */
    public static function all(): array
    {
        $scenarios = [
            new DumpScenario(
                'single_root',
                'One customer (a referral cycle member) with its orders, lines, products and owning references, as SQL.',
                static fn (BenchmarkContext $context) => Dumps::customers($context, 'single_root', new EntitySelection(Customer::class, ids: [100])),
            ),
            new DumpScenario(
                'subset_1pct',
                'First 1% of customers with their orders and lines (discovered backwards) and linked audit_log rows, as SQL.',
                static fn (BenchmarkContext $context) => Dumps::customerPercentage($context, 'subset_1pct', 1),
            ),
            new DumpScenario(
                'subset_10pct',
                'Same as subset_1pct with 10% of customers.',
                static fn (BenchmarkContext $context) => Dumps::customerPercentage($context, 'subset_10pct', 10),
            ),
            new DumpScenario(
                'subset_fixed',
                'First 200 customers with their orders and lines (discovered backwards) and linked audit_log rows, as SQL.',
                static fn (BenchmarkContext $context) => Dumps::customerCount($context, 'subset_fixed', 200),
            ),
            new DumpScenario(
                'hub_customer',
                'The largest hub customer with its orders and lines, as SQL.',
                static fn (BenchmarkContext $context) => Dumps::customers($context, 'hub_customer', new EntitySelection(Customer::class, ids: [Scale::hubCustomerIds($context->scale)[0]])),
            ),
            new DumpScenario(
                'hub_product',
                'The bestseller product with every referencing order line (autodiscovery depth 1), as SQL.',
                static fn (BenchmarkContext $context) => Dumps::autodiscovery($context, 'hub_product', Product::class, [Scale::bestsellerProductId($context->scale)], 1),
            ),
            new DumpScenario(
                'composite_1pct',
                'First 1% of customers with their orders, composite-key shipments and shipment events, as SQL.',
                static fn (BenchmarkContext $context) => Dumps::shipments($context, 'composite_1pct', 1),
            ),
            new DumpScenario(
                'composite_ids',
                '1,000 shipments selected by their composite IDs, with shipment events, as SQL.',
                static fn (BenchmarkContext $context) => Dumps::shipmentIds(
                    $context,
                    'composite_ids',
                    array_map(static fn (int $orderId): array => ['purchaseOrderId' => $orderId, 'seq' => 1], range(10, 10_000, 10)),
                ),
            ),
            new DumpScenario(
                'autodiscovery_d1',
                'Products 1–10 with every order line referencing them (autodiscovery depth 1) and their owning graph, as SQL.',
                static fn (BenchmarkContext $context) => Dumps::autodiscovery($context, 'autodiscovery_d1', Product::class, range(1, 10), 1),
            ),
            new DumpScenario(
                'autodiscovery_d2',
                'Country 1 with its addresses and the customers living there (autodiscovery depth 2), as SQL.',
                static fn (BenchmarkContext $context) => Dumps::autodiscovery($context, 'autodiscovery_d2', Country::class, [1], 2),
            ),
            new DumpScenario(
                'autodiscovery_d3',
                'Country 1 as autodiscovery_d2, plus those customers\' orders and referred customers (depth 3), as SQL.',
                static fn (BenchmarkContext $context) => Dumps::autodiscovery($context, 'autodiscovery_d3', Country::class, [1], 3),
            ),
            new DumpScenario(
                'anonymized',
                'subset_1pct with HMAC, fixed, template, null and field-path anonymization rules, as SQL.',
                static fn (BenchmarkContext $context) => Dumps::customerPercentage($context, 'anonymized', 1, Dumps::anonymization()),
            ),
            new DumpScenario(
                'csv',
                'subset_1pct exported as CSV (one file per table).',
                static fn (BenchmarkContext $context) => Dumps::customerPercentage($context, 'csv', 1),
                ['csv'],
            ),
            new DumpScenario(
                'sql+csv',
                'subset_1pct exported as SQL and CSV from one collected graph.',
                static fn (BenchmarkContext $context) => Dumps::customerPercentage($context, 'sql_csv', 1),
                ['sql', 'csv'],
            ),
            new DumpScenario(
                'summary',
                'subset_1pct entity graph collected only (like --summary, without unmapped audit_log rows), no files written.',
                static fn (BenchmarkContext $context) => Dumps::customerPercentage($context, 'summary', 1),
                collectOnly: true,
            ),
            new DeleteImportScenario(
                'delete_1pct',
                'Deletes the subset_1pct records (foreign-key checks disabled); restored from its dump afterwards.',
                DeleteImportScenario::DELETE,
                1,
            ),
            new DeleteImportScenario(
                'import_1pct',
                'Imports the subset_1pct SQL dump after its records were deleted.',
                DeleteImportScenario::IMPORT,
                1,
            ),
        ];

        $byName = [];
        foreach ($scenarios as $scenario) {
            $byName[$scenario->name()] = $scenario;
        }

        return $byName;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::all());
    }

    public static function get(string $name): ScenarioInterface
    {
        return self::all()[$name] ?? throw new \InvalidArgumentException(sprintf('Unknown scenario "%s"; expected one of: %s.', $name, implode(', ', self::names())));
    }
}
