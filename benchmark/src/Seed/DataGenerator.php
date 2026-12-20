<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Seed;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Tools\SchemaTool;
use Vagabit\SubsetBundle\Benchmark\Connection\EngineFactory;

/**
 * Creates the benchmark schema and fills it with deterministic data.
 *
 * The schema comes from the ORM mapping (SchemaTool) plus the unmapped `audit_log` and `bench_meta` tables. Rows are
 * generated from a fixed seed with explicit sequential IDs, so every run produces identical data on every engine.
 * They are written with multi-row INSERT statements inside large transactions, with foreign-key checks disabled.
 *
 * @internal
 */
final class DataGenerator
{
    public const SEED = 20261220;
    public const SCHEMA_VERSION = 2;
    public const META_TABLE = 'bench_meta';

    /** Data tables in dependency order, with their primary-key columns. */
    public const TABLES = [
        'country' => ['id'],
        'tag' => ['id'],
        'product' => ['id'],
        'address' => ['id'],
        'customer' => ['id'],
        'customer_tag' => ['customer_id', 'tag_id'],
        'purchase_order' => ['id'],
        'order_line' => ['id'],
        'audit_log' => ['id'],
        'shipment' => ['purchase_order_id', 'seq'],
        'shipment_event' => ['id'],
    ];

    private const COLUMNS = [
        'country' => ['id', 'code', 'name'],
        'tag' => ['id', 'name'],
        'product' => ['id', 'sku', 'name', 'description', 'price', 'thumbnail'],
        'address' => ['id', 'street', 'city', 'postal_code', 'country_id'],
        'customer' => ['id', 'email', 'first_name', 'last_name', 'phone', 'created_at', 'address_id', 'referrer_id'],
        'customer_tag' => ['customer_id', 'tag_id'],
        'purchase_order' => ['id', 'number', 'status', 'placed_at', 'total', 'customer_id'],
        'order_line' => ['id', 'quantity', 'unit_price', 'purchase_order_id', 'product_id'],
        'audit_log' => ['id', 'customer_id', 'action', 'created_at', 'payload'],
        'shipment' => ['purchase_order_id', 'order_id', 'seq', 'carrier', 'shipped_at'],
        'shipment_event' => ['id', 'shipment_purchase_order_id', 'shipment_seq', 'status', 'occurred_at'],
    ];

    private const ROWS_PER_STATEMENT = 1_000;
    private const ROWS_PER_TRANSACTION = 50_000;
    private const BASE_TIMESTAMP = 1_577_836_800; // 2020-01-01 00:00:00 UTC
    private const TIME_SPAN = 5 * 365 * 86_400;
    private const FIRST_NAMES = ['Ada', 'Alan', 'Grace', 'Linus', 'Margaret', 'Dennis', 'Barbara', 'Ken', 'Frances', 'Donald', 'Radia', 'Tim', 'Hedy', 'Edsger', 'Joan', 'Niklaus'];
    private const LAST_NAMES = ['Lovelace', 'Turing', 'Hopper', 'Torvalds', 'Hamilton', 'Ritchie', 'Liskov', 'Thompson', 'Allen', 'Knuth', 'Perlman', 'Berners-Lee', 'Lamarr', 'Dijkstra', 'Clarke', 'Wirth'];
    private const STATUSES = ['pending', 'paid', 'shipped', 'delivered', 'cancelled'];
    private const ACTIONS = ['login', 'logout', 'update_profile', 'password_reset', 'export'];
    private const WORDS = ['lorem', 'ipsum', 'dolor', 'sit', 'amet', 'consectetur', 'adipiscing', 'elit', 'sed', 'do', 'eiusmod', 'tempor', 'incididunt', 'labore', 'magna', 'aliqua'];

    /** @var array<string, list<list<mixed>>> */
    private array $buffers = [];
    private int $rowsInTransaction = 0;
    private int $rowsWritten = 0;
    private Connection $connection;
    /** @var \Closure(string): void */
    private \Closure $log;

    public function __construct(private readonly EngineFactory $engines, ?callable $log = null)
    {
        $this->log = $log !== null ? \Closure::fromCallable($log) : static function (string $message): void {
        };
    }

    /** @return list<string> */
    public static function entityPaths(): array
    {
        return [dirname(__DIR__).'/Entity'];
    }

    /** Whether the scale's database exists and was completely seeded with the current seed and schema version. */
    public function isSeeded(string $engine, string $scale): bool
    {
        $database = EngineFactory::databaseName($scale);
        if (!$this->engines->databaseExists($engine, $database)) {
            return false;
        }

        $connection = $this->engines->connect($engine, $database);
        try {
            $meta = $connection->fetchAssociative(sprintf('SELECT scale, seed, schema_version FROM %s', self::META_TABLE));
        } catch (\Throwable) {
            return false;
        } finally {
            $connection->close();
        }

        return $meta !== false
            && $meta['scale'] === $scale
            && (int) $meta['seed'] === self::SEED
            && (int) $meta['schema_version'] === self::SCHEMA_VERSION;
    }

    /** @return array<string, int> row count per table */
    public function seed(string $engine, string $scale): array
    {
        Scale::assertValid($scale);
        $database = EngineFactory::databaseName($scale);
        $this->engines->createDatabase($engine, $database);
        $entityManager = $this->engines->createEntityManager($engine, $database, self::entityPaths());
        $this->connection = $entityManager->getConnection();
        $this->buffers = [];
        $this->rowsInTransaction = 0;
        $this->rowsWritten = 0;

        try {
            $this->createSchema(new SchemaTool($entityManager), $entityManager->getMetadataFactory()->getAllMetadata());
            ($this->log)(sprintf('Schema created in %s (%s).', $database, $engine));

            $this->toggleForeignKeys(false);
            $this->connection->beginTransaction();
            $this->generate($scale);
            $this->flushAll();
            $this->connection->commit();
            $this->toggleForeignKeys(true);

            $counts = $this->rowCounts($this->connection);
            $this->analyze();
            $this->connection->insert(self::META_TABLE, [
                'scale' => $scale,
                'seed' => self::SEED,
                'schema_version' => self::SCHEMA_VERSION,
                'total_rows' => array_sum($counts),
                'seeded_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);

            return $counts;
        } finally {
            $entityManager->close();
            $this->connection->close();
        }
    }

    /** @return array<string, int> */
    public function rowCounts(Connection $connection): array
    {
        $counts = [];
        foreach (array_keys(self::TABLES) as $table) {
            $counts[$table] = (int) $connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $table));
        }

        return $counts;
    }

    /**
     * Content hash per table, streamed in primary-key order. Values are compared as the driver returns them, so
     * checksums are comparable between runs on the same engine, not across engines.
     *
     * @param list<string>|null $tables
     *
     * @return array<string, string>
     */
    public function checksums(Connection $connection, ?array $tables = null): array
    {
        $checksums = [];
        foreach ($tables ?? array_keys(self::TABLES) as $table) {
            $hash = hash_init('sha256');
            $sql = sprintf('SELECT %s FROM %s ORDER BY %s', implode(', ', self::COLUMNS[$table]), $table, implode(', ', self::TABLES[$table]));
            foreach ($connection->iterateNumeric($sql) as $row) {
                foreach ($row as $value) {
                    if (is_resource($value)) {
                        $value = stream_get_contents($value);
                    }
                    hash_update($hash, ($value === null ? "\0N" : (string) $value)."\x1f");
                }
                hash_update($hash, "\x1e");
            }
            $checksums[$table] = substr(hash_final($hash), 0, 16);
        }

        return $checksums;
    }

    /** @param list<\Doctrine\ORM\Mapping\ClassMetadata<object>> $metadata */
    private function createSchema(SchemaTool $schemaTool, array $metadata): void
    {
        $schema = $schemaTool->getSchemaFromMetadata($metadata);
        $this->addUnmappedTables($schema);
        $this->connection->createSchemaManager()->createSchemaObjects($schema);
    }

    private function addUnmappedTables(Schema $schema): void
    {
        $auditLog = $schema->createTable('audit_log');
        $auditLog->addColumn('id', 'integer');
        $auditLog->addColumn('customer_id', 'integer');
        $auditLog->addColumn('action', 'string', ['length' => 32]);
        $auditLog->addColumn('created_at', 'datetime');
        $auditLog->addColumn('payload', 'text');
        $auditLog->setPrimaryKey(['id']);
        $auditLog->addIndex(['customer_id'], 'idx_audit_log_customer');
        $auditLog->addForeignKeyConstraint('customer', ['customer_id'], ['id'], [], 'fk_audit_log_customer');

        $meta = $schema->createTable(self::META_TABLE);
        $meta->addColumn('scale', 'string', ['length' => 10]);
        $meta->addColumn('seed', 'integer');
        $meta->addColumn('schema_version', 'integer');
        $meta->addColumn('total_rows', 'bigint');
        $meta->addColumn('seeded_at', 'string', ['length' => 32]);
        $meta->setPrimaryKey(['scale']);
    }

    private function generate(string $scale): void
    {
        mt_srand(self::SEED, MT_RAND_MT19937);
        $products = Scale::products($scale);
        $customers = Scale::customers($scale);
        $expected = Scale::TARGET_ROWS[$scale];
        $nextReport = $expected / 10;

        for ($id = 1; $id <= Scale::COUNTRIES; ++$id) {
            $this->add('country', [$id, chr(65 + intdiv($id - 1, 26) % 26).chr(65 + ($id - 1) % 26), 'Country '.$id]);
        }
        for ($id = 1; $id <= Scale::TAGS; ++$id) {
            $this->add('tag', [$id, 'tag-'.$id]);
        }
        $prices = [];
        for ($id = 1; $id <= $products; ++$id) {
            $price = mt_rand(100, 99_999);
            $prices[$id] = $price;
            $this->add('product', [$id, sprintf('SKU-%08d', $id), 'Product '.$id, $this->sentence(mt_rand(20, 80)), self::money($price), $this->bytes(mt_rand(64, 256))]);
        }

        $orderId = 0;
        $lineId = 0;
        $auditId = 0;
        $regularOrderCount = 0;
        for ($id = 1; $id <= $customers; ++$id) {
            $this->add('address', [$id, mt_rand(1, 9_999).' Main Street', 'City '.mt_rand(1, 5_000), sprintf('%05d', mt_rand(0, 99_999)), mt_rand(1, Scale::COUNTRIES)]);
            $firstName = self::FIRST_NAMES[mt_rand(0, count(self::FIRST_NAMES) - 1)];
            $lastName = self::LAST_NAMES[mt_rand(0, count(self::LAST_NAMES) - 1)];
            $this->add('customer', [
                $id,
                sprintf('customer%d@example.test', $id),
                $firstName,
                $lastName,
                sprintf('+1-555-%07d', mt_rand(0, 9_999_999)),
                $this->timestamp(),
                $id,
                $this->referrer($id, $customers),
            ]);

            $firstTag = mt_rand(1, Scale::TAGS);
            $secondTag = mt_rand(1, Scale::TAGS - 1);
            $this->add('customer_tag', [$id, $firstTag]);
            $this->add('customer_tag', [$id, $secondTag >= $firstTag ? $secondTag + 1 : $secondTag]);

            $orders = mt_rand(1, 9);
            $regularOrderCount += $orders;
            for ($order = 0; $order < $orders; ++$order) {
                ++$orderId;
                $status = self::STATUSES[mt_rand(0, count(self::STATUSES) - 1)];
                $placedAt = $this->timestamp();
                $total = 0;
                $lines = [];
                $lineCount = mt_rand(1, 7);
                for ($line = 0; $line < $lineCount; ++$line) {
                    $product = mt_rand(1, $products);
                    $quantity = mt_rand(1, 5);
                    $total += $prices[$product] * $quantity;
                    $lines[] = [++$lineId, $quantity, self::money($prices[$product]), $orderId, $product];
                }
                $this->add('purchase_order', [$orderId, sprintf('PO-%09d', $orderId), $status, $placedAt, self::money($total), $id]);
                foreach ($lines as $line) {
                    $this->add('order_line', $line);
                }
            }

            for ($entry = 0; $entry < 3; ++$entry) {
                $this->add('audit_log', [
                    ++$auditId,
                    $id,
                    self::ACTIONS[mt_rand(0, count(self::ACTIONS) - 1)],
                    $this->timestamp(),
                    sprintf('{"ip":"10.%d.%d.%d","agent":"bench/%d"}', mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255), mt_rand(1, 9)),
                ]);
            }

            if ($this->rowsWritten >= $nextReport) {
                ($this->log)(sprintf('  %s rows written (%d%%)', number_format($this->rowsWritten), min(99, intdiv($this->rowsWritten * 100, $expected))));
                $nextReport += $expected / 10;
            }
        }

        $this->generateExtendedModel($scale, $products, $customers, $prices, $orderId, $lineId, $auditId, $regularOrderCount);
    }

    /** @param array<int, int> $prices */
    private function generateExtendedModel(
        string $scale,
        int $products,
        int $customers,
        array $prices,
        int $orderId,
        int $lineId,
        int $auditId,
        int $regularOrderCount,
    ): void {
        mt_srand(self::SEED + 1, MT_RAND_MT19937);

        $bestseller = Scale::bestsellerProductId($scale);
        $prices[$bestseller] = mt_rand(100, 99_999);
        $this->add('product', [$bestseller, sprintf('SKU-%08d', $bestseller), 'Bestseller', $this->sentence(mt_rand(20, 80)), self::money($prices[$bestseller]), $this->bytes(mt_rand(64, 256))]);

        foreach (Scale::hubCustomerIds($scale) as $index => $id) {
            $this->add('address', [$id, mt_rand(1, 9_999).' Main Street', 'Hub City '.($index + 1), sprintf('%05d', mt_rand(0, 99_999)), Scale::COUNTRIES]);
            $firstName = self::FIRST_NAMES[mt_rand(0, count(self::FIRST_NAMES) - 1)];
            $lastName = self::LAST_NAMES[mt_rand(0, count(self::LAST_NAMES) - 1)];
            $this->add('customer', [
                $id,
                sprintf('hub-customer%d@example.test', $id),
                $firstName,
                $lastName,
                sprintf('+1-555-%07d', mt_rand(0, 9_999_999)),
                $this->timestamp(),
                $id,
                null,
            ]);

            $firstTag = mt_rand(1, Scale::TAGS);
            $secondTag = mt_rand(1, Scale::TAGS - 1);
            $this->add('customer_tag', [$id, $firstTag]);
            $this->add('customer_tag', [$id, $secondTag >= $firstTag ? $secondTag + 1 : $secondTag]);

            for ($entry = 0; $entry < 3; ++$entry) {
                $this->add('audit_log', [
                    ++$auditId,
                    $id,
                    self::ACTIONS[mt_rand(0, count(self::ACTIONS) - 1)],
                    $this->timestamp(),
                    sprintf('{"ip":"10.%d.%d.%d","agent":"bench/%d"}', mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255), mt_rand(1, 9)),
                ]);
            }

            $orders = max(1, (int) round($regularOrderCount * Scale::HUB_ORDER_SHARES[$index]));
            for ($order = 0; $order < $orders; ++$order) {
                ++$orderId;
                $status = self::STATUSES[mt_rand(0, count(self::STATUSES) - 1)];
                $placedAt = $this->timestamp();
                $total = 0;
                $lines = [];
                $lineCount = mt_rand(1, 7);
                for ($line = 0; $line < $lineCount; ++$line) {
                    $product = $line === 0 ? $bestseller : mt_rand(1, $products);
                    $quantity = mt_rand(1, 5);
                    $total += $prices[$product] * $quantity;
                    $lines[] = [++$lineId, $quantity, self::money($prices[$product]), $orderId, $product];
                }
                $this->add('purchase_order', [$orderId, sprintf('PO-%09d', $orderId), $status, $placedAt, self::money($total), $id]);
                foreach ($lines as $line) {
                    $this->add('order_line', $line);
                }
            }
        }

        $this->flush('purchase_order');
        $this->generateShipments();
    }

    private function generateShipments(): void
    {
        $eventId = 0;
        foreach ($this->connection->iterateAssociative('SELECT id FROM purchase_order WHERE MOD(id, 10) = 0 ORDER BY id') as $order) {
            $orderId = (int) $order['id'];
            $shipmentCount = mt_rand(1, 2);
            for ($seq = 1; $seq <= $shipmentCount; ++$seq) {
                $this->add('shipment', [$orderId, $orderId, $seq, ['DHL', 'UPS', 'FedEx'][mt_rand(0, 2)], $this->timestamp()]);
                $eventCount = mt_rand(1, 3);
                for ($event = 0; $event < $eventCount; ++$event) {
                    $this->add('shipment_event', [
                        ++$eventId,
                        $orderId,
                        $seq,
                        self::STATUSES[mt_rand(0, count(self::STATUSES) - 1)],
                        $this->timestamp(),
                    ]);
                }
            }
        }
    }

    /** About 30% of customers have an earlier referrer; customers 99/100, 199/200, ... refer to each other (cycles). */
    private function referrer(int $id, int $customers): ?int
    {
        $random = mt_rand(1, 100);
        if ($id % 100 === 99 && $id < $customers) {
            return $id + 1;
        }
        if ($id % 100 === 0) {
            return $id - 1;
        }

        return $id > 1 && $random <= 30 ? mt_rand(1, $id - 1) : null;
    }

    /** @param list<mixed> $row */
    private function add(string $table, array $row): void
    {
        $this->buffers[$table][] = $row;
        if (count($this->buffers[$table]) >= self::ROWS_PER_STATEMENT) {
            $this->flush($table);
        }
    }

    private function flushAll(): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            $this->flush($table);
        }
    }

    private function flush(string $table): void
    {
        $rows = $this->buffers[$table] ?? [];
        if ($rows === []) {
            return;
        }
        $this->buffers[$table] = [];

        $columns = self::COLUMNS[$table];
        $placeholders = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        $sql = sprintf('INSERT INTO %s (%s) VALUES %s', $table, implode(', ', $columns), implode(', ', array_fill(0, count($rows), $placeholders)));
        $params = [];
        $types = [];
        foreach ($rows as $row) {
            foreach ($row as $index => $value) {
                $params[] = $value;
                $types[] = match (true) {
                    $columns[$index] === 'thumbnail' => ParameterType::LARGE_OBJECT,
                    $value === null => ParameterType::NULL,
                    is_int($value) => ParameterType::INTEGER,
                    default => ParameterType::STRING,
                };
            }
        }
        $this->connection->executeStatement($sql, $params, $types);

        $this->rowsWritten += count($rows);
        $this->rowsInTransaction += count($rows);
        if ($this->rowsInTransaction >= self::ROWS_PER_TRANSACTION) {
            $this->connection->commit();
            $this->connection->beginTransaction();
            $this->rowsInTransaction = 0;
        }
    }

    private function toggleForeignKeys(bool $enabled): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $sql = match (true) {
            $platform instanceof PostgreSQLPlatform => $enabled ? 'SET session_replication_role = DEFAULT' : 'SET session_replication_role = replica',
            $platform instanceof AbstractMySQLPlatform => $enabled ? 'SET FOREIGN_KEY_CHECKS = 1' : 'SET FOREIGN_KEY_CHECKS = 0',
            default => $enabled ? 'PRAGMA foreign_keys = ON' : 'PRAGMA foreign_keys = OFF',
        };
        $this->connection->executeStatement($sql);
    }

    private function analyze(): void
    {
        if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->connection->fetchAllAssociative('ANALYZE TABLE '.implode(', ', array_keys(self::TABLES)));

            return;
        }
        $this->connection->executeStatement('ANALYZE');
    }

    private function timestamp(): string
    {
        return gmdate('Y-m-d H:i:s', self::BASE_TIMESTAMP + mt_rand(0, self::TIME_SPAN));
    }

    private function sentence(int $words): string
    {
        $parts = [];
        for ($index = 0; $index < $words; ++$index) {
            $parts[] = self::WORDS[mt_rand(0, count(self::WORDS) - 1)];
        }

        return ucfirst(implode(' ', $parts)).'.';
    }

    private function bytes(int $length): string
    {
        $bytes = '';
        for ($index = 0; $index < $length; ++$index) {
            $bytes .= chr(mt_rand(0, 255));
        }

        return $bytes;
    }

    private static function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
