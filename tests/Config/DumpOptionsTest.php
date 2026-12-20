<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Config;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\DumpOptions;

final class DumpOptionsTest extends TestCase
{
    public function testHeaderDefaultsToSimpleAndCanBeOverridden(): void
    {
        $options = DumpOptions::fromArray([]);
        self::assertSame(DumpOptions::HEADER_SIMPLE, $options->header);
        self::assertSame('simple', $options->toArray()['header']);

        $rich = $options->withHeader(DumpOptions::HEADER_RICH);
        self::assertSame(DumpOptions::HEADER_RICH, $rich->header);
        self::assertSame(DumpOptions::HEADER_SIMPLE, $options->header);
        self::assertSame(DumpOptions::HEADER_NONE, DumpOptions::fromArray(['header' => 'none'])->header);
    }

    public function testRejectsInvalidHeaderMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DumpOptions::fromArray(['header' => 'verbose']);
    }

    public function testDeterministicOrderDefaultsToTrueAndCanBeOverridden(): void
    {
        $options = DumpOptions::fromArray([]);
        self::assertTrue($options->deterministicOrder);
        self::assertTrue($options->toArray()['deterministic_order']);

        $disabled = $options->withDeterministicOrder(false);
        self::assertFalse($disabled->deterministicOrder);
        self::assertFalse(DumpOptions::fromArray(['deterministic_order' => false])->toArray()['deterministic_order']);
        self::assertTrue($options->deterministicOrder);
    }

    public function testRejectsNonBooleanDeterministicOrder(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DumpOptions::fromArray(['deterministic_order' => 'false']);
    }

    public function testDumpUnmappedColumnsDefaultsToTrueAndRoundTrips(): void
    {
        $options = DumpOptions::fromArray([]);

        self::assertTrue($options->dumpUnmappedColumns);
        self::assertTrue($options->toArray()['dump_unmapped_columns']);
        self::assertFalse(DumpOptions::fromArray(['dump_unmapped_columns' => false])->dumpUnmappedColumns);
        self::assertTrue(DumpOptions::fromArray(['dump_unmapped_columns' => true])->dumpUnmappedColumns);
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

    public function testUnmappedTableOptionsDefaultAndRoundTrip(): void
    {
        $defaults = DumpOptions::fromArray([]);
        self::assertFalse($defaults->includeUnmappedTables);
        self::assertSame([], $defaults->unmappedTablesExclude);

        $options = DumpOptions::fromArray([
            'include_unmapped_tables' => true,
            'unmapped_tables_exclude' => ['cache_table', 'audit_log'],
        ]);
        self::assertTrue($options->includeUnmappedTables);
        self::assertSame(['cache_table', 'audit_log'], $options->unmappedTablesExclude);
        self::assertSame(true, $options->toArray()['include_unmapped_tables']);
        self::assertSame(['cache_table', 'audit_log'], $options->toArray()['unmapped_tables_exclude']);

        $updated = $options->withAutodiscovery(null, null, false, null);
        self::assertSame($options->toArray(), $updated->toArray());
    }

    public function testRejectsInvalidUnmappedTableOptions(): void
    {
        foreach ([
            ['include_unmapped_tables' => 'true'],
            ['unmapped_tables_exclude' => ['']],
            ['unmapped_tables_exclude' => ['table' => 'cache_table']],
        ] as $options) {
            try {
                DumpOptions::fromArray($options);
                self::fail('Expected invalid unmapped-table options to be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testFullDatabaseOptionDefaultsToFalseAndRoundTripsThroughCopies(): void
    {
        $defaults = DumpOptions::fromArray([]);
        self::assertFalse($defaults->full);

        $full = DumpOptions::fromArray(['full' => true]);
        self::assertTrue($full->full);
        self::assertTrue($full->withHeader(DumpOptions::HEADER_RICH)->full);
        self::assertTrue($full->withDeterministicOrder(false)->full);
        self::assertTrue($full->withAutodiscovery(null, null, false, null)->full);
        self::assertTrue($full->toArray()['full']);
    }

    public function testRejectsNonBooleanFullOption(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DumpOptions::fromArray(['full' => 'yes']);
    }
}