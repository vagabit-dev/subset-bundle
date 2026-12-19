<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Config;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\TableSelection;

final class TableSelectionTest extends TestCase
{
    public function testCreatesWholeTableSelectionFromString(): void
    {
        $selection = TableSelection::fromConfig('doctrine_migration_versions');

        self::assertSame('doctrine_migration_versions', $selection->table);
        self::assertTrue($selection->isWholeTable());
    }

    public function testCreatesFilteredSelectionFromArray(): void
    {
        $selection = TableSelection::fromConfig([
            'table' => 'legacy_flags',
            'ids' => [1, ['tenant_id' => 2, 'flag' => 'enabled']],
            'ids_file' => '/tmp/ids.csv',
            'where' => 'active = 1',
            'limit' => 20,
            'linked' => true,
        ]);

        self::assertSame('legacy_flags', $selection->table);
        self::assertSame([1, ['tenant_id' => 2, 'flag' => 'enabled']], $selection->ids);
        self::assertSame('/tmp/ids.csv', $selection->idsFile);
        self::assertSame('active = 1', $selection->where);
        self::assertSame(20, $selection->limit);
        self::assertTrue($selection->linked);
        self::assertFalse($selection->isWholeTable());
    }

    public function testRejectsInvalidSelectionValues(): void
    {
        foreach ([
            ['table' => ''],
            ['table' => 'settings', 'ids' => ['id' => 1]],
            ['table' => 'settings', 'ids' => [[]]],
            ['table' => 'settings', 'limit' => 0],
            ['table' => 'settings', 'linked' => ['']],
        ] as $config) {
            try {
                TableSelection::fromConfig($config);
                self::fail('Expected invalid table selection to be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}