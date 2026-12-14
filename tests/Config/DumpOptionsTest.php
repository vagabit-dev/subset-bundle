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
}