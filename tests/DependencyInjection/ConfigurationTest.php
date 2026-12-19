<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Vagabit\SubsetBundle\Config\EntitySelection;
use Vagabit\SubsetBundle\Config\ReferencingSelection;
use Vagabit\SubsetBundle\DependencyInjection\Configuration;
use Vagabit\SubsetBundle\DependencyInjection\VagabitSubsetExtension;

final class ConfigurationTest extends TestCase
{
    public function testNormalizesStringSelectionsAndOptions(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'output_dir' => '/tmp/dumps',
            'options' => ['reset_sequences' => true],
            'dumps' => [
                'sample' => [
                    'entities' => ['App\\Entity\\Order'],
                ],
            ],
        ]]);

        self::assertSame('/tmp/dumps', $config['output_dir']);
        self::assertSame('App\\Entity\\Order', $config['dumps']['sample']['entities'][0]['class']);
        self::assertTrue($config['options']['reset_sequences']);
        self::assertTrue($config['options']['dump_unmapped_columns']);
        self::assertSame(1, $config['options']['insert_batch_size']);
        self::assertFalse($config['options']['autodiscovery']);
        self::assertSame(1, $config['options']['autodiscovery_depth']);
        self::assertSame([], $config['options']['autodiscovery_exclude']);
    }

    public function testSupportsManyToManyModesAndGlobalOrPerDumpRecordLimits(): void
    {
        $input = [[
            'options' => [
                'follow_many_to_many' => 'owning',
                'max_records' => 50000,
                'dump_unmapped_columns' => true,
            ],
            'dumps' => [
                'sample' => [
                    'options' => ['max_records' => 1000, 'dump_unmapped_columns' => false, 'insert_batch_size' => 250],
                    'entities' => ['App\\Entity\\Order'],
                ],
            ],
        ]];
        $config = (new Processor())->processConfiguration(new Configuration(), $input);

        self::assertSame('owning', $config['options']['follow_many_to_many']);
        self::assertSame(50000, $config['options']['max_records']);
        self::assertSame(1000, $config['dumps']['sample']['options']['max_records']);
        self::assertFalse($config['dumps']['sample']['options']['dump_unmapped_columns']);

        $container = new ContainerBuilder();
        (new VagabitSubsetExtension())->load($input, $container);
        $dumpOptions = $container->getParameter('vagabit_subset.dumps')['sample']['options'];
        self::assertTrue($dumpOptions['disable_foreign_keys']);
        self::assertSame('owning', $dumpOptions['follow_many_to_many']);
        self::assertSame(1000, $dumpOptions['max_records']);
        self::assertFalse($dumpOptions['reset_sequences']);
        self::assertFalse($dumpOptions['transaction']);
        self::assertFalse($dumpOptions['dump_unmapped_columns']);
        self::assertSame(250, $dumpOptions['insert_batch_size']);
    }

    public function testRejectsUnknownManyToManyMode(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [[
            'options' => ['follow_many_to_many' => 'sometimes'],
        ]]);
    }

    public function testSupportsGlobalAndPerDumpAutodiscoveryOptions(): void
    {
        $input = [[
            'options' => [
                'autodiscovery' => true,
                'autodiscovery_depth' => null,
                'autodiscovery_exclude' => ['App\\Entity\\AuditLog'],
            ],
            'dumps' => [
                'sample' => [
                    'options' => [
                        'autodiscovery_depth' => 3,
                        'autodiscovery_exclude' => ['App\\Entity\\History'],
                    ],
                    'entities' => ['App\\Entity\\Order'],
                ],
            ],
        ]];

        $config = (new Processor())->processConfiguration(new Configuration(), $input);
        self::assertTrue($config['options']['autodiscovery']);
        self::assertNull($config['options']['autodiscovery_depth']);
        self::assertSame(['App\\Entity\\AuditLog'], $config['options']['autodiscovery_exclude']);

        $container = new ContainerBuilder();
        (new VagabitSubsetExtension())->load($input, $container);
        self::assertSame($config['options'], $container->getParameter('vagabit_subset.options'));
        $dumpOptions = $container->getParameter('vagabit_subset.dumps')['sample']['options'];
        self::assertTrue($dumpOptions['autodiscovery']);
        self::assertSame(3, $dumpOptions['autodiscovery_depth']);
        self::assertSame(['App\\Entity\\History'], $dumpOptions['autodiscovery_exclude']);
    }

    public function testRejectsInvalidAutodiscoveryOptions(): void
    {
        foreach ([
            ['autodiscovery_depth' => 0],
            ['autodiscovery_exclude' => ['']],
            ['autodiscovery_exclude' => [1]],
        ] as $options) {
            try {
                (new Processor())->processConfiguration(new Configuration(), [['options' => $options]]);
                self::fail('Expected invalid autodiscovery options to be rejected.');
            } catch (InvalidConfigurationException) {
                self::assertTrue(true);
            }
        }
    }

    public function testNormalizesReferencingEntriesAndReferencedPaths(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'dumps' => [
                'sample' => [
                    'entities' => [
                        ['class' => 'App\\Entity\\Order', 'referencing' => 'App\\Entity\\Payment'],
                        ['class' => 'App\\Entity\\Invoice', 'referencing' => ['App\\Entity\\Payment', 'App\\Entity\\Item']],
                        ['class' => 'App\\Entity\\Order', 'referencing' => [
                            ['class' => 'App\\Entity\\Payment', 'referenced' => 'store.cashRegister', 'property' => 'register', 'follow_association' => true],
                            ['class' => 'App\\Entity\\Item'],
                        ]],
                    ],
                ],
            ],
        ]]);

        self::assertSame([
            ['class' => 'App\\Entity\\Payment', 'referenced' => null, 'property' => null, 'follow_association' => false],
        ], $config['dumps']['sample']['entities'][0]['referencing']);
        self::assertSame([
            ['class' => 'App\\Entity\\Payment', 'referenced' => null, 'property' => null, 'follow_association' => false],
            ['class' => 'App\\Entity\\Item', 'referenced' => null, 'property' => null, 'follow_association' => false],
        ], $config['dumps']['sample']['entities'][1]['referencing']);
        self::assertSame([
            ['class' => 'App\\Entity\\Payment', 'referenced' => 'store.cashRegister', 'property' => 'register', 'follow_association' => true],
            ['class' => 'App\\Entity\\Item', 'referenced' => null, 'property' => null, 'follow_association' => false],
        ], $config['dumps']['sample']['entities'][2]['referencing']);

        $selection = EntitySelection::fromConfig($config['dumps']['sample']['entities'][2]);
        self::assertEquals([
            new ReferencingSelection('App\\Entity\\Payment', 'store.cashRegister', 'register', true),
            new ReferencingSelection('App\\Entity\\Item'),
        ], $selection->referencing);
    }

    public function testExtensionRegistersNormalizedDumpArraysAndLoadsServices(): void
    {
        $container = new ContainerBuilder();
        (new VagabitSubsetExtension())->load([[
            'output_dir' => '/tmp/dumps',
            'dumps' => [
                'sample' => ['entities' => ['App\\Entity\\Order']],
            ],
        ]], $container);

        self::assertSame('/tmp/dumps', $container->getParameter('vagabit_subset.output_dir'));
        self::assertSame('/tmp/dumps', $container->getParameter('vagabit_subset.dumps')['sample']['output_directory']);
        self::assertSame(['sql'], $container->getParameter('vagabit_subset.format'));
        self::assertSame(['sql'], $container->getParameter('vagabit_subset.dumps')['sample']['format']);
        self::assertTrue($container->hasDefinition(\Vagabit\SubsetBundle\Command\SubsetDumpCommand::class));
    }

    public function testSupportsGlobalAndPerDumpExportFormats(): void
    {
        $input = [[
            'format' => ['csv', 'sql'],
            'csv_null_value' => 'NULL',
            'dumps' => [
                'default_format' => ['entities' => ['App\\Entity\\Order']],
                'sql_format' => ['format' => ['sql', 'csv'], 'entities' => ['App\\Entity\\Order']],
            ],
        ]];
        $config = (new Processor())->processConfiguration(new Configuration(), $input);

        self::assertSame(['csv', 'sql'], $config['format']);
        self::assertNull($config['dumps']['default_format']['format']);
        self::assertSame(['sql', 'csv'], $config['dumps']['sql_format']['format']);

        $container = new ContainerBuilder();
        (new VagabitSubsetExtension())->load($input, $container);

        self::assertSame(['csv', 'sql'], $container->getParameter('vagabit_subset.format'));
        self::assertSame('NULL', $container->getParameter('vagabit_subset.csv_null_value'));
        self::assertSame(['csv', 'sql'], $container->getParameter('vagabit_subset.dumps')['default_format']['format']);
        self::assertSame(['sql', 'csv'], $container->getParameter('vagabit_subset.dumps')['sql_format']['format']);

        $scalarConfig = (new Processor())->processConfiguration(new Configuration(), [[
            'format' => 'csv',
            'dumps' => [
                'scalar' => ['format' => 'sql', 'entities' => ['App\\Entity\\Order']],
            ],
        ]]);
        self::assertSame('csv', $scalarConfig['format']);
        self::assertSame('sql', $scalarConfig['dumps']['scalar']['format']);
    }

    public function testSupportsCompositeIdentifierSelections(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'output_dir' => '/tmp/dumps',
            'dumps' => [
                'composite' => [
                    'entities' => [[
                        'class' => 'App\\Entity\\LocaleMessage',
                        'ids' => [['locale' => 'en', 'key' => 'welcome']],
                    ]],
                ],
            ],
        ]]);

        self::assertSame([['locale' => 'en', 'key' => 'welcome']], $config['dumps']['composite']['entities'][0]['ids']);
    }

    public function testSupportsIdFilesAndSelectorConfiguration(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', '/project');
        (new VagabitSubsetExtension())->load([[
            'dumps' => [
                'selected' => [
                    'entities' => [[
                        'class' => 'App\\Entity\\Order',
                        'ids_file' => '%kernel.project_dir%/var/order-ids.json',
                        'selector' => 'App\\Selector\\RecentOrders',
                        'selector_options' => ['file' => '%kernel.project_dir%/var/recent.csv', 'status' => 'paid'],
                    ]],
                ],
            ],
        ]], $container);

        $selection = $container->getParameter('vagabit_subset.dumps')['selected']['entities'][0];
        self::assertSame('/project/var/order-ids.json', $selection['ids_file']);
        self::assertSame('App\\Selector\\RecentOrders', $selection['selector']);
        self::assertSame(['file' => '/project/var/recent.csv', 'status' => 'paid'], $selection['selector_options']);
    }

    public function testSupportsGlobalAndPerDumpAnonymizationConfiguration(): void
    {
        $container = new ContainerBuilder();
        (new VagabitSubsetExtension())->load([[
            'anonymization' => [
                'secret' => 'global-secret',
                'default_strategy' => ['strategy' => 'fixed', 'value' => 'masked'],
                'entities' => ['App\\Entity\\User' => ['email' => null]],
            ],
            'dumps' => [
                'users' => [
                    'entities' => ['App\\Entity\\User'],
                    'anonymization' => [
                        'entities' => ['App\\Entity\\User' => [
                            'email' => ['strategy' => 'hmac', 'length' => 16],
                            'name' => ['anonymizer' => 'app.name_anonymizer', 'options' => ['mode' => 'safe']],
                        ]],
                    ],
                ],
            ],
        ]], $container);

        self::assertSame('global-secret', $container->getParameter('vagabit_subset.anonymization')['secret']);
        self::assertSame(['strategy' => 'fixed', 'value' => 'masked'], $container->getParameter('vagabit_subset.anonymization')['default_strategy']);
        self::assertSame(['email' => null], $container->getParameter('vagabit_subset.anonymization')['entities']['App\\Entity\\User']);
        self::assertSame(
            [
                'email' => ['strategy' => 'hmac', 'length' => 16],
                'name' => ['anonymizer' => 'app.name_anonymizer', 'options' => ['mode' => 'safe']],
            ],
            $container->getParameter('vagabit_subset.dumps')['users']['anonymization']['entities']['App\\Entity\\User'],
        );
    }

    public function testRejectsDumpWithBothOutputDirectoryAndFile(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [[
            'dumps' => [
                'invalid' => [
                    'output_dir' => '/tmp/dumps',
                    'output_file' => '/tmp/dump.sql',
                    'entities' => ['App\\Entity\\Order'],
                ],
            ],
        ]]);
    }
}