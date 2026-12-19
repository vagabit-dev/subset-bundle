<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Config;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\DumpOptions;

final class DumpOptionsTest extends TestCase
{
    public function testDumpUnmappedColumnsDefaultsToTrueAndRoundTrips(): void
    {
        $options = DumpOptions::fromArray([]);

        self::assertTrue($options->dumpUnmappedColumns);
        self::assertTrue($options->toArray()['dump_unmapped_columns']);
        self::assertFalse(DumpOptions::fromArray(['dump_unmapped_columns' => false])->dumpUnmappedColumns);
    }

    public function testInsertBatchSizeDefaultsToOneRowPerStatementAndRoundTrips(): void
    {
        self::assertSame(1, DumpOptions::fromArray([])->insertBatchSize);
        self::assertSame(500, DumpOptions::fromArray(['insert_batch_size' => 500])->toArray()['insert_batch_size']);
    }

    public function testRejectsInvalidInsertBatchSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DumpOptions::fromArray(['insert_batch_size' => 0]);
    }

    public function testAutodiscoveryOptionsDefaultAndRoundTrip(): void
    {
        $defaults = DumpOptions::fromArray([]);
        self::assertFalse($defaults->autodiscovery);
        self::assertSame(1, $defaults->autodiscoveryDepth);
        self::assertSame([], $defaults->autodiscoveryExclude);

        $options = DumpOptions::fromArray([
            'autodiscovery' => true,
            'autodiscovery_depth' => null,
            'autodiscovery_exclude' => ['App\\Entity\\AuditLog'],
        ]);
        self::assertSame([
            'autodiscovery' => true,
            'autodiscovery_depth' => null,
            'autodiscovery_exclude' => ['App\\Entity\\AuditLog'],
        ], array_intersect_key($options->toArray(), array_flip(['autodiscovery', 'autodiscovery_depth', 'autodiscovery_exclude'])));
    }

    public function testWithAutodiscoveryAppliesOnlySpecifiedOverrides(): void
    {
        $options = DumpOptions::fromArray([
            'autodiscovery' => true,
            'autodiscovery_depth' => 4,
            'autodiscovery_exclude' => ['App\\Entity\\AuditLog'],
            'insert_batch_size' => 12,
        ]);

        $updated = $options->withAutodiscovery(false, null, true, ['App\\Entity\\History']);
        self::assertFalse($updated->autodiscovery);
        self::assertNull($updated->autodiscoveryDepth);
        self::assertSame(['App\\Entity\\History'], $updated->autodiscoveryExclude);
        self::assertSame(12, $updated->insertBatchSize);

        $unchanged = $options->withAutodiscovery(null, null, false, null);
        self::assertSame($options->toArray(), $unchanged->toArray());
    }

    public function testRejectsInvalidAutodiscoveryOptions(): void
    {
        foreach ([
            ['autodiscovery_depth' => 0],
            ['autodiscovery_exclude' => ['']],
            ['autodiscovery_exclude' => [1]],
            ['autodiscovery_exclude' => ['AuditLog' => 'App\\Entity\\AuditLog']],
        ] as $options) {
            try {
                DumpOptions::fromArray($options);
                self::fail('Expected invalid autodiscovery options to be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}