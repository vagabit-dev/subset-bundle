<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\MappingAccessor;
use Vagabit\SubsetBundle\Dumper\SubsetDeleter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Dumper\SubsetImporter;
use Vagabit\SubsetBundle\Dumper\SqlWriter;
use Vagabit\SubsetBundle\Profiling\QueryCountingMiddleware;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;
use Vagabit\SubsetBundle\Tests\Benchmark\Entity\ProfileUuidRecord;
use Vagabit\SubsetBundle\Tests\Benchmark\ProfileUuid;
use Vagabit\SubsetBundle\Tests\Benchmark\ProfileUuidType;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Address;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\Country;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\LocaleMessage;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\OrderLine;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\PurchaseOrder;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserAccount;
use Vagabit\SubsetBundle\Tests\Fixtures\Entity\UserGroup;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/** @internal */
final class BenchmarkManagerRegistry implements ManagerRegistry
{
    public function __construct(private readonly EntityManager $entityManager)
    {
    }

    public function getDefaultConnectionName()
    {
        return 'default';
    }

    public function getConnection($name = null)
    {
        return $this->entityManager->getConnection();
    }

    public function getConnections()
    {
        return ['default' => $this->entityManager->getConnection()];
    }

    public function getConnectionNames()
    {
        return ['default'];
    }

    public function getDefaultManagerName()
    {
        return 'default';
    }

    public function getManager($name = null)
    {
        return $this->entityManager;
    }

    public function getManagers()
    {
        return ['default' => $this->entityManager];
    }

    public function resetManager($name = null)
    {
        return $this->entityManager;
    }

    public function getAliasNamespace($alias)
    {
        throw new LogicException('Benchmark aliases are not configured.');
    }

    public function getManagerNames()
    {
        return ['default' => EntityManager::class];
    }

    public function getRepository($persistentObject, $persistentManagerName = null)
    {
        return $this->entityManager->getRepository($persistentObject);
    }

    public function getManagerForClass($class)
    {
        try {
            return $this->entityManager->getMetadataFactory()->isTransient($class) ? null : $this->entityManager;
        } catch (Throwable) {
            return null;
        }
    }
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "The pdo_sqlite extension is required.\n");
    exit(1);
}

$arguments = array_values(array_filter(array_slice($argv, 1), static fn (string $argument): bool => !str_starts_with($argument, '--')));
$count = isset($arguments[0]) ? filter_var($arguments[0], FILTER_VALIDATE_INT) : 100;
$insertBatchSize = isset($arguments[1]) ? filter_var($arguments[1], FILTER_VALIDATE_INT) : 1;
$includeCycle = in_array('--cycle', $argv, true);
if ($count === false || $count < 1 || $insertBatchSize === false || $insertBatchSize < 1) {
    fwrite(STDERR, "Usage: php tests/Benchmark/profile_dump.php [positive-row-count] [insert-batch-size] [--cycle]\n");
    exit(2);
}

$databasePath = tempnam(sys_get_temp_dir(), 'vagabit-subset-profile-db-');
if ($databasePath === false) {
    throw new RuntimeException('Unable to create the temporary SQLite database.');
}
$outputDirectory = $databasePath.'-output';
if (!mkdir($outputDirectory) && !is_dir($outputDirectory)) {
    unlink($databasePath);
    throw new RuntimeException('Unable to create the temporary dump directory.');
}

$profiler = new SubsetProfiler();
$entityManager = null;
$accounts = [];

try {
    $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Fixtures/Entity', __DIR__.'/Entity'], true);
    if (PHP_VERSION_ID >= 80400 && method_exists($configuration, 'enableNativeLazyObjects')) {
        $configuration->enableNativeLazyObjects(true);
    }
    if (!Type::hasType(ProfileUuidType::NAME)) {
        Type::addType(ProfileUuidType::NAME, ProfileUuidType::class);
    }
    $configuration->setMiddlewares([new QueryCountingMiddleware($profiler)]);
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $databasePath], $configuration);
    $entityManager = method_exists(EntityManager::class, 'create')
        ? EntityManager::create($connection, $configuration)
        : new EntityManager($connection, $configuration);
    (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

    $group = new UserGroup('benchmark-group');
    $entityManager->persist($group);
    for ($index = 0; $index < $count; ++$index) {
        $country = new Country('Country '.$index);
        $address = new Address('Street '.$index, $country);
        $account = new UserAccount(sprintf('user-%d@example.test', $index), $address);
        if ($includeCycle && $index > 0 && $index % 2 === 1) {
            $account->manager = $accounts[$index - 1];
            $accounts[$index - 1]->manager = $account;
        }
        $accounts[] = $account;
        $account->addGroup($group);
        $order = new PurchaseOrder('PO-'.$index, $account);
        $entityManager->persist($country);
        $entityManager->persist($address);
        $entityManager->persist($account);
        $entityManager->persist($order);
        $entityManager->persist(new OrderLine('Line '.$index, $order));
        $entityManager->persist(new LocaleMessage('en', 'message-'.$index, 'Message '.$index));
        $entityManager->persist(new ProfileUuidRecord(new ProfileUuid(sprintf('00000000-0000-4000-8000-%012x', $index)), 'UUID '.$index));
    }
    $entityManager->flush();
    $entityManager->clear();
    $connection->executeStatement('PRAGMA foreign_keys = ON');

    $dump = new DumpConfig('profile-benchmark', entities: [
        new EntitySelection(UserAccount::class),
        new EntitySelection(OrderLine::class),
        new EntitySelection(LocaleMessage::class),
        new EntitySelection(ProfileUuidRecord::class),
    ], outputDirectory: $outputDirectory, options: new DumpOptions(insertBatchSize: $insertBatchSize));
    $registry = new BenchmarkManagerRegistry($entityManager);
    $sqlWriter = new SqlWriter();
    $dumper = new SubsetDumper(
        new GraphCollector(new MappingAccessor(), profiler: $profiler),
        $sqlWriter,
        $registry,
        globalOutputDirectory: $outputDirectory,
        profiler: $profiler,
    );

    $profiler->reset();
    $profiler->enable();
    $result = $dumper->dump($dump);
    printProfile(sprintf('Dump and export (%s, insert batch %d)', $includeCycle ? 'cycle' : 'acyclic', $insertBatchSize), $profiler);
    printf("Records exported: %d\n", $result->recordCount);

    $profiler->reset();
    $deleter = new SubsetDeleter($registry, $dumper, $sqlWriter, $profiler);
    $deleteResult = $deleter->delete($dump);
    printProfile('Delete', $profiler);
    printf("Rows deleted: %d\n", $deleteResult->deletedRows);

    $profiler->reset();
    $importer = new SubsetImporter($registry, $dumper, $sqlWriter, $profiler);
    $importResult = $importer->import($dump);
    printProfile('Import', $profiler);
    printf("Statements imported: %d\n", $importResult->statementCount);
} finally {
    $entityManager?->close();
    unlink($databasePath);
    foreach (glob($outputDirectory.'/*') ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($outputDirectory);
}

/** @internal */
function printProfile(string $label, SubsetProfiler $profiler): void
{
    $report = $profiler->report();
    printf("\n%s: %d queries, %.2f MB peak\n", $label, $report['total_queries'], $report['peak_memory_bytes'] / 1024 / 1024);
    printf("%-34s %7s %8s %12s %10s %12s\n", 'Phase', 'Calls', 'Rows', 'Time (ms)', 'Queries', 'Memory Δ');
    foreach ($report['phases'] as $phase => $metrics) {
        printf(
            "%-34s %7d %8d %12.2f %10d %11.2f MB\n",
            $phase,
            $metrics['calls'],
            $metrics['rows'],
            $metrics['time_ms'],
            $metrics['queries'],
            $metrics['memory_bytes'] / 1024 / 1024,
        );
    }
}