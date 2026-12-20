<?php

declare(strict_types=1);

use Vagabit\SubsetBundle\Benchmark\Cli\Options;
use Vagabit\SubsetBundle\Benchmark\Connection\EngineFactory;
use Vagabit\SubsetBundle\Benchmark\Seed\DataGenerator;
use Vagabit\SubsetBundle\Benchmark\Seed\Scale;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$usage = sprintf(
    'Usage: php benchmark/bin/seed.php --engine=<%s> --scale=<%s> [--force] [--checksum]',
    implode('|', EngineFactory::ENGINES),
    implode('|', Scale::names()),
);

Options::run($usage, static function () use ($argv): int {
    $options = Options::parse($argv, ['engine', 'scale'], ['force', 'checksum']);
    $engine = $options->get('engine') ?? throw new InvalidArgumentException('Missing --engine.');
    $scale = $options->get('scale') ?? throw new InvalidArgumentException('Missing --scale.');
    EngineFactory::assertEngine($engine);
    Scale::assertValid($scale);

    $engines = new EngineFactory();
    $generator = new DataGenerator($engines, static function (string $message): void {
        echo $message, "\n";
    });
    $database = EngineFactory::databaseName($scale);

    if (!$options->flag('force') && $generator->isSeeded($engine, $scale)) {
        printf("%s/%s is already seeded (seed %d, schema v%d); pass --force (FORCE=1) to reseed.\n", $engine, $database, DataGenerator::SEED, DataGenerator::SCHEMA_VERSION);
    } else {
        printf("Seeding %s/%s: ~%s rows, %s customers, seed %d\n", $engine, $database, number_format(Scale::TARGET_ROWS[$scale]), number_format(Scale::customers($scale)), DataGenerator::SEED);
        $started = hrtime(true);
        $generator->seed($engine, $scale);
        printf("Seeded in %.1f s\n", (hrtime(true) - $started) / 1e9);
    }

    $connection = $engines->connect($engine, $database);
    try {
        $counts = $generator->rowCounts($connection);
        $checksums = $options->flag('checksum') ? $generator->checksums($connection) : [];
    } finally {
        $connection->close();
    }

    printf("\n%-16s %12s%s\n", 'Table', 'Rows', $checksums === [] ? '' : '  Checksum');
    foreach ($counts as $table => $count) {
        printf("%-16s %12s%s\n", $table, number_format($count), isset($checksums[$table]) ? '  '.$checksums[$table] : '');
    }
    printf("%-16s %12s\n", 'total', number_format(array_sum($counts)));

    return 0;
});
