<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Config;

use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\AdHocDumpFactory;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;

final class AdHocDumpFactoryTest extends TestCase
{
    public function testCreatesAdHocDumpFromGlobalDefaults(): void
    {
        $factory = new AdHocDumpFactory(
            ['autodiscovery' => true, 'autodiscovery_depth' => 3],
            [
                'secret' => 'global-secret',
                'entities' => ['App\\Entity\\User' => ['email' => 'null']],
            ],
            '/tmp/subsets',
            ['csv'],
        );

        $dump = $factory->create('App\\Entity\\User', ['1', '2']);

        self::assertSame('adhoc', $dump->name);
        self::assertSame('default', $dump->entityManager);
        self::assertSame('App\\Entity\\User', $dump->entities[0]->class);
        self::assertSame(['1', '2'], $dump->entities[0]->ids);
        self::assertSame('/tmp/subsets', $dump->outputDirectory);
        self::assertSame(['csv'], $dump->formats);
        self::assertTrue($dump->options->autodiscovery);
        self::assertSame(3, $dump->options->autodiscoveryDepth);
        self::assertSame('global-secret', $dump->anonymization->secret);
        self::assertNotNull($dump->anonymization->rulesFor(['App\\Entity\\User'])['email']);
    }

    public function testReplacesBaseDumpRootsAndPreservesItsSettings(): void
    {
        $base = new DumpConfig(
            'configured',
            'reports',
            ['App\\Entity\\OldRoot'],
            '/configured/output',
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 4),
            anonymization: ['secret' => 'dump-secret'],
            format: ['sql', 'csv'],
            tables: ['migration_versions'],
        );

        $dump = (new AdHocDumpFactory())->create('App\\Entity\\NewRoot', ['8'], $base);

        self::assertSame('configured', $dump->name);
        self::assertSame('reports', $dump->entityManager);
        self::assertSame('App\\Entity\\NewRoot', $dump->entities[0]->class);
        self::assertSame(['8'], $dump->entities[0]->ids);
        self::assertSame('/configured/output', $dump->outputDirectory);
        self::assertSame(['sql', 'csv'], $dump->formats);
        self::assertSame('migration_versions', $dump->tables[0]->table);
        self::assertSame($base->options, $dump->options);
        self::assertSame($base->anonymization, $dump->anonymization);
    }

    public function testAppliesAutodiscoveryOverridesWhilePreservingOtherDumpSettings(): void
    {
        $base = new DumpConfig(
            'configured',
            'reports',
            ['App\\Entity\\Root'],
            '/configured/output',
            options: new DumpOptions(autodiscovery: false, autodiscoveryDepth: 4, autodiscoveryExclude: ['App\\Entity\\Old']),
            anonymization: ['secret' => 'dump-secret'],
            format: ['sql', 'csv'],
            tables: ['migration_versions'],
        );

        $dump = (new AdHocDumpFactory())->applyOverrides($base, true, null, true, ['App\\Entity\\New']);

        self::assertTrue($dump->options->autodiscovery);
        self::assertNull($dump->options->autodiscoveryDepth);
        self::assertSame(['App\\Entity\\New'], $dump->options->autodiscoveryExclude);
        self::assertSame('/configured/output', $dump->outputDirectory);
        self::assertSame(['sql', 'csv'], $dump->formats);
        self::assertSame('migration_versions', $dump->tables[0]->table);
        self::assertSame($base->anonymization, $dump->anonymization);
    }
}