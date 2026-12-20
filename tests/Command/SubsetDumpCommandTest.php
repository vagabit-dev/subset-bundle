<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Command;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Vagabit\SubsetBundle\Command\SubsetDumpCommand;
use Vagabit\SubsetBundle\Config\AdHocDumpFactory;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpOptions;
use Vagabit\SubsetBundle\Config\DumpRegistry;
use Vagabit\SubsetBundle\Dumper\DeleteResult;
use Vagabit\SubsetBundle\Dumper\DiscoveryReport;
use Vagabit\SubsetBundle\Dumper\DumpResult;
use Vagabit\SubsetBundle\Dumper\DumpProgressListenerInterface;
use Vagabit\SubsetBundle\Dumper\GraphCollector;
use Vagabit\SubsetBundle\Dumper\SubsetDeleter;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Incremental\ChangeSet;
use Vagabit\SubsetBundle\Incremental\ChangeStatus;
use Vagabit\SubsetBundle\Incremental\IncrementalMode;
use Vagabit\SubsetBundle\Profiling\SubsetProfiler;
use Vagabit\SubsetBundle\Selection\IdListParser;
use Vagabit\SubsetBundle\Dumper\SqlWriter;

final class SubsetDumpCommandTest extends TestCase
{
    public function testProfileOptionPrintsCollectedMetrics(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $profiler = new SubsetProfiler();
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->willReturnCallback(static function (DumpConfig $dump) use ($profiler): DumpResult {
                $profiler->measure('test.export', static function () use ($profiler): void {
                    $profiler->addRows('test.export', 42);
                });
                $profiler->queryExecuted();

                return new DumpResult($dump->name, '/tmp/only.sql', 1);
            });
        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper, profiler: $profiler));

        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--profile' => true]));
        self::assertStringContainsString('Profile', $tester->getDisplay());
        self::assertStringContainsString('test.export', $tester->getDisplay());
        self::assertStringContainsString('42', $tester->getDisplay());
        self::assertStringContainsString('Total queries: 1', $tester->getDisplay());
    }

    public function testProfileOptionPrintsForCycleChecks(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One']),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())->method('findCycles')->willReturn([]);
        $profiler = new SubsetProfiler();
        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper, profiler: $profiler));

        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--check-cycles' => true, '--profile' => true]));
        self::assertStringContainsString('Profile', $tester->getDisplay());
    }

    public function testListsDumpsAndRunsAllWhenNoNameIsGiven(): void
    {
        $registry = new DumpRegistry([
            'first' => new DumpConfig('first', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
            'second' => new DumpConfig('second', entities: ['App\\Entity\\Two'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::exactly(2))->method('dump')
            ->willReturnCallback(static fn (DumpConfig $dump, ?string $directory, ?DumpProgressListenerInterface $progress): DumpResult => new DumpResult($dump->name, '/tmp/'.$dump->name.'.sql', 1));
        $command = new SubsetDumpCommand($registry, $dumper);

        $listTester = new CommandTester($command);
        self::assertSame(0, $listTester->execute(['--list' => true]));
        self::assertStringContainsString('first', $listTester->getDisplay());

        $dumpTester = new CommandTester($command);
        self::assertSame(0, $dumpTester->execute([]));
        self::assertStringContainsString('Wrote 1 records', $dumpTester->getDisplay());
    }

    public function testPlainDumpExportRequiresExplicitPermission(): void
    {
        $dump = new DumpConfig('plain', entities: ['App\\Entity\\One'], profile: 'none');
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');
        $tester = new CommandTester(new SubsetDumpCommand(new DumpRegistry(['plain' => $dump]), $dumper));

        self::assertSame(1, $tester->execute(['dumps' => ['plain']]));
        self::assertStringContainsString('requires allow_plain: true', $tester->getDisplay());
        self::assertStringContainsString('--allow-plain', $tester->getDisplay());
    }

    public function testAllowPlainOptionWarnsAndExportsPlainDump(): void
    {
        $dump = new DumpConfig('plain', entities: ['App\\Entity\\One'], profile: 'none');
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->willReturn(new DumpResult('plain', '/tmp/plain.sql', 1));
        $tester = new CommandTester(new SubsetDumpCommand(new DumpRegistry(['plain' => $dump]), $dumper));

        self::assertSame(0, $tester->execute(['dumps' => ['plain'], '--allow-plain' => true]));
        self::assertStringContainsString('configured for plain export', $tester->getDisplay());
        self::assertStringContainsString('in clear', $tester->getDisplay());
    }

    public function testDumpLevelAllowPlainWarnsAndExportsWithoutCommandOption(): void
    {
        $dump = new DumpConfig('plain', entities: ['App\\Entity\\One'], profile: 'none', allowPlain: true);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->willReturn(new DumpResult('plain', '/tmp/plain.sql', 1));
        $tester = new CommandTester(new SubsetDumpCommand(new DumpRegistry(['plain' => $dump]), $dumper));

        self::assertSame(0, $tester->execute(['dumps' => ['plain']]));
        self::assertStringContainsString('configured for plain export', $tester->getDisplay());
        self::assertStringContainsString('in clear', $tester->getDisplay());
    }

    public function testPlainDryRunDoesNotRequirePermissionOrPrintPlainWarning(): void
    {
        $dump = new DumpConfig('plain', entities: ['App\\Entity\\One'], profile: 'none');
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->willReturn(new DumpResult('plain', '/tmp/plain.sql', 1, dryRun: true));
        $tester = new CommandTester(new SubsetDumpCommand(new DumpRegistry(['plain' => $dump]), $dumper));

        self::assertSame(0, $tester->execute(['dumps' => ['plain'], '--dry-run' => true]));
        self::assertStringNotContainsString('written in clear', $tester->getDisplay());
    }

    public function testSingleDumpAndOutputDirectoryOverride(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/configured'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->with(self::isInstanceOf(DumpConfig::class), '/tmp/override', self::isInstanceOf(DumpProgressListenerInterface::class), null, null, false, null, true, false, false)
            ->willReturn(new DumpResult('only', '/tmp/override/only.sql', 3));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--output-dir' => '/tmp/override']));
    }

    public function testHeaderOptionOverridesDumpConfiguration(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->willReturnCallback(static function (DumpConfig $dump): DumpResult {
                self::assertSame(DumpOptions::HEADER_RICH, $dump->options->header);

                return new DumpResult($dump->name, '/tmp/only.sql', 1);
            });

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--header' => 'rich']));
    }

    public function testNoDeterministicOptionOverridesDumpConfiguration(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp', options: new DumpOptions(deterministicOrder: true)),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->willReturnCallback(static function (DumpConfig $dump): DumpResult {
                self::assertFalse($dump->options->deterministicOrder);

                return new DumpResult($dump->name, '/tmp/only.sql', 1);
            });

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--no-deterministic' => true]));
    }

    public function testRejectsDeterministicOptionWithDelete(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(1, $tester->execute(['dumps' => ['only'], '--no-deterministic' => true, '--delete' => true]));
        self::assertStringContainsString('cannot be used together', $tester->getDisplay());
    }

    public function testRejectsInvalidHeaderMode(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(1, $tester->execute(['dumps' => ['only'], '--header' => 'verbose']));
        self::assertStringContainsString('Invalid header mode', $tester->getDisplay());
    }

    public function testRejectsHeaderOptionWithDelete(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $tester = new CommandTester(new SubsetDumpCommand($registry, $this->createMock(SubsetDumper::class)));

        self::assertSame(1, $tester->execute(['dumps' => ['only'], '--header' => 'none', '--delete' => true]));
        self::assertStringContainsString('cannot be used together', $tester->getDisplay());
    }

    public function testSchemaOptionPassesFullMode(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->with(
                self::isInstanceOf(DumpConfig::class),
                null,
                self::isInstanceOf(DumpProgressListenerInterface::class),
                SubsetDumper::SCHEMA_FULL,
                null,
                false,
                null,
                true,
                false,
            )
            ->willReturn(new DumpResult('only', '/tmp/only.sql', 1));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--schema' => true]));
    }

    public function testInvolvedSchemaOptionPassesInvolvedMode(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->with(
                self::isInstanceOf(DumpConfig::class),
                null,
                self::isInstanceOf(DumpProgressListenerInterface::class),
                SubsetDumper::SCHEMA_INVOLVED,
                null,
                false,
                null,
                true,
                false,
            )
            ->willReturn(new DumpResult('only', '/tmp/only.sql', 1));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--involved-schema' => true]));
    }

    public function testFormatOptionPassesSelectedFormat(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->with(
                self::isInstanceOf(DumpConfig::class),
                null,
                self::isInstanceOf(DumpProgressListenerInterface::class),
                null,
                ['csv'],
                false,
                null,
                true,
                false,
            )
            ->willReturn(new DumpResult('only', '/tmp/only', 1, format: 'csv'));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--format' => ['csv']]));
    }

    public function testFormatOptionAcceptsRepeatedAndCommaSeparatedValues(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->with(
                self::isInstanceOf(DumpConfig::class),
                null,
                self::isInstanceOf(DumpProgressListenerInterface::class),
                null,
                ['sql', 'csv'],
                false,
                null,
                true,
                false,
            )
            ->willReturn(new DumpResult('only', '/tmp/only.sql', 1, outputs: [
                'sql' => '/tmp/only.sql',
                'csv' => '/tmp/only',
            ]));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--format' => ['sql,csv', 'csv']]));
        self::assertStringContainsString('csv: /tmp/only', $tester->getDisplay());
    }

    public function testDeleteWithForceSkipsConfirmationAndDeletesSubset(): void
    {
        $dump = new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp');
        $registry = new DumpRegistry(['only' => $dump]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');
        $deleter = $this->createMock(SubsetDeleter::class);
        $deleter->expects(self::once())
            ->method('delete')
            ->with($dump, false, self::isInstanceOf(DumpProgressListenerInterface::class), true)
            ->willReturn(new DeleteResult('only', 1, ['App\\Entity\\One' => 1], [], false, 1));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper, $deleter));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--delete' => true, '--force' => true, '--disable-foreign-keys' => true]));
        self::assertStringContainsString('Deleted 1 rows', $tester->getDisplay());
    }

    public function testDeleteDryRunRunsWithoutConfirmationAndDoesNotMutate(): void
    {
        $dump = new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp');
        $registry = new DumpRegistry(['only' => $dump]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');
        $deleter = $this->createMock(SubsetDeleter::class);
        $deleter->expects(self::once())
            ->method('delete')
            ->with($dump, true, self::isInstanceOf(DumpProgressListenerInterface::class), false)
            ->willReturn(new DeleteResult('only', 2, ['App\\Entity\\One' => 1], [], true, 2));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper, $deleter));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--delete' => true, '--dry-run' => true], ['interactive' => false]));
        self::assertStringContainsString('would delete 2 rows', $tester->getDisplay());
    }

    public function testDeclinedDeleteConfirmationDoesNotDelete(): void
    {
        $dump = new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp');
        $registry = new DumpRegistry(['only' => $dump]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');
        $deleter = $this->createMock(SubsetDeleter::class);
        $deleter->expects(self::never())->method('delete');

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper, $deleter));
        $tester->setInputs(['no']);
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--delete' => true], ['interactive' => true]));
        self::assertStringContainsString('cancelled', $tester->getDisplay());
    }

    public function testNonInteractiveDeleteRequiresForce(): void
    {
        $dump = new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp');
        $registry = new DumpRegistry(['only' => $dump]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');
        $deleter = $this->createMock(SubsetDeleter::class);
        $deleter->expects(self::never())->method('delete');

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper, $deleter));
        self::assertSame(1, $tester->execute(['dumps' => ['only'], '--delete' => true], ['interactive' => false]));
        self::assertStringContainsString('use --force', $tester->getDisplay());
    }

    public function testDryRunOptionIsPassedToDumper(): void
    {
        $dump = new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp');
        $registry = new DumpRegistry(['only' => $dump]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->with($dump, null, self::isInstanceOf(DumpProgressListenerInterface::class), null, null, true)
            ->willReturn(new DumpResult('only', '/tmp/only.sql', 1, dryRun: true));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--dry-run' => true]));
        self::assertStringContainsString('no export dump was written', $tester->getDisplay());
    }

    public function testDeleteRejectsDumpOutputOptions(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');
        $deleter = $this->createMock(SubsetDeleter::class);
        $deleter->expects(self::never())->method('delete');

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper, $deleter));
        self::assertSame(1, $tester->execute(['dumps' => ['only'], '--delete' => true, '--format' => ['csv']]));
        self::assertStringContainsString('cannot be used together', $tester->getDisplay());
    }

    public function testSchemaOptionsCannotBeUsedTogether(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(1, $tester->execute(['dumps' => ['only'], '--schema' => true, '--involved-schema' => true]));
        self::assertStringContainsString('cannot be used together', $tester->getDisplay());
    }

    public function testDisplaysSummaryForNonQuietOutput(): void
    {
        $registry = new DumpRegistry([
            'summary' => new DumpConfig('summary', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->method('dump')->willReturn(new DumpResult(
            'summary',
            '/tmp/summary.sql',
            3,
            entityCounts: ['App\\Entity\\One' => 2, 'table doctrine_migration_versions' => 1],
        ));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['summary']]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('Summary', $display);
        self::assertStringContainsString('App\\Entity\\One', $display);
        self::assertStringContainsString('table doctrine_migration_versions', $display);
        self::assertStringContainsString('2', $display);
        self::assertStringContainsString('/tmp/summary.sql', $display);
    }

    public function testProgressAndQuietOption(): void
    {
        $registry = new DumpRegistry([
            'progress' => new DumpConfig('progress', entities: ['App\\Entity\\One'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->method('dump')->willReturnCallback(static function (DumpConfig $dump, ?string $directory, ?DumpProgressListenerInterface $progress): DumpResult {
            $progress?->start(2);
            $progress?->advance();
            $progress?->advance();
            $progress?->finish();

            return new DumpResult($dump->name, '/tmp/progress.sql', 2);
        });
        $command = new SubsetDumpCommand($registry, $dumper);

        $normalTester = new CommandTester($command);
        self::assertSame(0, $normalTester->execute(['dumps' => ['progress']]));
        self::assertStringContainsString('Creating dump', $normalTester->getDisplay());
        self::assertStringContainsString('2/2', $normalTester->getDisplay());

        $quietCommand = new SubsetDumpCommand($registry, $dumper);
        $quietCommand->setApplication(new Application());
        $quietTester = new CommandTester($quietCommand);
        self::assertSame(0, $quietTester->execute(['dumps' => ['progress'], '--quiet' => true]));
        self::assertSame('', $quietTester->getDisplay());

        $shortQuietCommand = new SubsetDumpCommand($registry, $dumper);
        $shortQuietCommand->setApplication(new Application());
        $shortQuietTester = new CommandTester($shortQuietCommand);
        self::assertSame(0, $shortQuietTester->execute(['dumps' => ['progress'], '-q' => true]));
        self::assertSame('', $shortQuietTester->getDisplay());
    }

    public function testUnknownDumpReturnsFailure(): void
    {
        $registry = new DumpRegistry();
        $dumper = new SubsetDumper(new GraphCollector(new \Vagabit\SubsetBundle\Dumper\MappingAccessor()), new SqlWriter(), $this->createMock(ManagerRegistry::class));
        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));

        self::assertSame(1, $tester->execute(['dumps' => ['missing']]));
        self::assertStringContainsString('Unknown subset dump', $tester->getDisplay());
    }

    public function testAdHocEntitySelectionUsesGlobalDefaults(): void
    {
        $registry = new DumpRegistry();
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->with(self::callback(static function (DumpConfig $dump): bool {
                self::assertSame('adhoc', $dump->name);
                self::assertSame('App\\Entity\\User', $dump->entities[0]->class);
                self::assertSame(['1', '2'], $dump->entities[0]->ids);
                self::assertSame('/tmp/global', $dump->outputDirectory);
                self::assertTrue($dump->options->autodiscovery);

                return true;
            }), null, self::isInstanceOf(DumpProgressListenerInterface::class), null, null)
            ->willReturn(new DumpResult('adhoc', '/tmp/global/adhoc.sql', 2));
        $factory = new AdHocDumpFactory(['autodiscovery' => true], [], '/tmp/global', ['sql']);
        $command = new SubsetDumpCommand($registry, $dumper, null, $factory, new IdListParser());

        $tester = new CommandTester($command);
        self::assertSame(0, $tester->execute([
            '--entity' => 'App\\Entity\\User',
            '--ids' => '1,2',
        ]));
    }

    public function testConfiguredDumpEntitySelectionReplacesOnlyTheRoots(): void
    {
        $base = new DumpConfig(
            'configured',
            'reports',
            ['App\\Entity\\OldRoot'],
            '/configured/output',
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 3),
        );
        $registry = new DumpRegistry(['configured' => $base]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->with(self::callback(static function (DumpConfig $dump): bool {
                self::assertSame('configured', $dump->name);
                self::assertSame('reports', $dump->entityManager);
                self::assertSame('App\\Entity\\NewRoot', $dump->entities[0]->class);
                self::assertSame(['9'], $dump->entities[0]->ids);
                self::assertSame('/configured/output', $dump->outputDirectory);
                self::assertSame(3, $dump->options->autodiscoveryDepth);

                return true;
            }), null, self::isInstanceOf(DumpProgressListenerInterface::class), null, null)
            ->willReturn(new DumpResult('configured', '/configured/output/configured.sql', 1));
        $factory = new AdHocDumpFactory([], [], '/tmp/global', ['csv']);
        $command = new SubsetDumpCommand($registry, $dumper, null, $factory, new IdListParser());

        $tester = new CommandTester($command);
        self::assertSame(0, $tester->execute([
            'dumps' => ['configured'],
            '--entity' => 'App\\Entity\\NewRoot',
            '--ids' => '9',
        ]));
    }

    public function testEntityAndIdsOptionsRequireOneAnotherAndAtMostOneDump(): void
    {
        $registry = new DumpRegistry([
            'first' => new DumpConfig('first', entities: ['App\\Entity\\One']),
            'second' => new DumpConfig('second', entities: ['App\\Entity\\Two']),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');
        $factory = new AdHocDumpFactory();
        $command = new SubsetDumpCommand($registry, $dumper, null, $factory, new IdListParser());

        foreach ([
            ['--ids' => '1'],
            ['--entity' => 'App\\Entity\\One'],
            ['dumps' => ['first', 'second'], '--entity' => 'App\\Entity\\One', '--ids' => '1'],
        ] as $arguments) {
            $tester = new CommandTester($command);
            self::assertSame(1, $tester->execute($arguments));
            self::assertStringContainsString('cannot be used together', $tester->getDisplay());
        }
    }

    public function testAutodiscoveryOverridesApplyToEverySelectedDump(): void
    {
        $registry = new DumpRegistry([
            'first' => new DumpConfig('first', entities: ['App\\Entity\\One']),
            'second' => new DumpConfig('second', entities: ['App\\Entity\\Two']),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::exactly(2))
            ->method('dump')
            ->willReturnCallback(static function (DumpConfig $dump): DumpResult {
                self::assertTrue($dump->options->autodiscovery);
                self::assertNull($dump->options->autodiscoveryDepth);
                self::assertSame(['App\\Entity\\AuditLog', 'App\\Entity\\History'], $dump->options->autodiscoveryExclude);

                return new DumpResult($dump->name, '/tmp/'.$dump->name.'.sql', 1);
            });
        $command = new SubsetDumpCommand($registry, $dumper, null, new AdHocDumpFactory(), new IdListParser());

        $tester = new CommandTester($command);
        self::assertSame(0, $tester->execute([
            '--autodiscovery' => true,
            '--autodiscovery-depth' => 'null',
            '--autodiscovery-exclude' => ['App\\Entity\\AuditLog,App\\Entity\\History'],
        ]));
    }

    public function testNoAutodiscoveryOverrideAndExcludeReplacementAreApplied(): void
    {
        $dump = new DumpConfig(
            'configured',
            entities: ['App\\Entity\\One'],
            options: new DumpOptions(autodiscovery: true, autodiscoveryDepth: 5, autodiscoveryExclude: ['App\\Entity\\OldExclude']),
        );
        $registry = new DumpRegistry(['configured' => $dump]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->willReturnCallback(static function (DumpConfig $dump): DumpResult {
                self::assertFalse($dump->options->autodiscovery);
                self::assertSame(5, $dump->options->autodiscoveryDepth);
                self::assertSame(['App\\Entity\\NewExclude'], $dump->options->autodiscoveryExclude);

                return new DumpResult($dump->name, '/tmp/configured.sql', 1);
            });
        $command = new SubsetDumpCommand($registry, $dumper, null, new AdHocDumpFactory(), new IdListParser());

        $tester = new CommandTester($command);
        self::assertSame(0, $tester->execute([
            'dumps' => ['configured'],
            '--no-autodiscovery' => true,
            '--autodiscovery-exclude' => ['App\\Entity\\NewExclude'],
        ]));
    }

    public function testSummaryPrintsReportWithoutCallingDump(): void
    {
        $dump = new DumpConfig('summary', tables: ['doctrine_migration_versions']);
        $registry = new DumpRegistry(['summary' => $dump]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');
        $dumper->expects(self::once())
            ->method('summarize')
            ->with($dump, self::isInstanceOf(DumpProgressListenerInterface::class))
            ->willReturn(new DiscoveryReport(
                3,
                1,
                2,
                ['App\\Entity\\User' => 2, 'table doctrine_migration_versions' => 1],
                [0 => ['App\\Entity\\User' => 1], 1 => ['App\\Entity\\Order' => 1]],
                [['class' => 'App\\Entity\\Order', 'field' => 'user', 'target' => 'App\\Entity\\User', 'rows' => 1, 'nullable' => false]],
                [['class' => 'App\\Entity\\OrderLine', 'field' => 'order', 'target' => 'App\\Entity\\Order', 'rows' => 2, 'nullable' => true]],
            ));
        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));

        self::assertSame(0, $tester->execute(['dumps' => ['summary'], '--summary' => true]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Reverse depth', $display);
        self::assertStringContainsString('Discovered association', $display);
        self::assertStringContainsString('Cut off at depth limit', $display);
        self::assertStringContainsString('App\\Entity\\OrderLine::order', $display);
        self::assertStringContainsString('table doctrine_migration_versions', $display);
        self::assertStringContainsString('Total records: 3', $display);
        self::assertStringContainsString('BFS levels: 2', $display);
    }

    public function testDumpAllowsOnlyTableSelectionsAndDisplaysTheirCounts(): void
    {
        $dump = new DumpConfig('tables-only', tables: ['doctrine_migration_versions']);
        $registry = new DumpRegistry(['tables-only' => $dump]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->with($dump, null, self::isInstanceOf(DumpProgressListenerInterface::class), null, null, false, null, true, false, false)
            ->willReturn(new DumpResult(
                'tables-only',
                '/tmp/tables-only.sql',
                2,
                entityCounts: ['table doctrine_migration_versions' => 2],
            ));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['tables-only']]));
        self::assertStringContainsString('table doctrine_migration_versions', $tester->getDisplay());
        self::assertStringContainsString('Wrote 2 records', $tester->getDisplay());
    }

    public function testSummaryRejectsIncompatibleOptions(): void
    {
        $registry = new DumpRegistry(['only' => new DumpConfig('only', entities: ['App\\Entity\\One'])]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('summarize');
        $command = new SubsetDumpCommand($registry, $dumper);
        $tester = new CommandTester($command);

        self::assertSame(1, $tester->execute(['dumps' => ['only'], '--summary' => true, '--dry-run' => true]));
        self::assertStringContainsString('cannot be used together', $tester->getDisplay());
    }

    public function testBareIncrementalFlagDefaultsToChangesAndRendersVerboseKeys(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\Order'], outputDirectory: '/tmp'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->willReturnCallback(static function (
                DumpConfig $dump,
                ?string $outputDirectory,
                ?DumpProgressListenerInterface $progress,
                ?string $schema,
                string|array|null $format,
                bool $dryRun,
                ?IncrementalMode $incremental,
                bool $updateManifest,
                bool $resetManifest,
            ): DumpResult {
                self::assertSame(IncrementalMode::Changes, $incremental);
                self::assertTrue($updateManifest);
                self::assertFalse($resetManifest);
                $key = 'App\\Entity\\Order:42@orders';

                return new DumpResult(
                    $dump->name,
                    '/tmp/only.sql',
                    1,
                    entityCounts: ['App\\Entity\\Order' => 1],
                    outputs: ['sql' => '/tmp/only.sql'],
                    changes: new ChangeSet([$key => ChangeStatus::New], [$key => 'App\\Entity\\Order']),
                );
            });
        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));

        self::assertSame(0, $tester->execute(
            ['dumps' => ['only'], '--incremental' => null],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE],
        ));
        self::assertStringContainsString('Changes: only', $tester->getDisplay());
        self::assertStringContainsString('Modified', $tester->getDisplay());
        self::assertStringContainsString('App\\Entity\\Order:42@orders', $tester->getDisplay());
    }

    public function testModeFlagsAndPerDumpDefaultArePassedToDumper(): void
    {
        $dump = new DumpConfig('only', entities: ['App\\Entity\\Order'], outputDirectory: '/tmp');
        $registry = new DumpRegistry(['only' => $dump]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->willReturnCallback(static function (
                DumpConfig $dump,
                ?string $outputDirectory,
                ?DumpProgressListenerInterface $progress,
                ?string $schema,
                string|array|null $format,
                bool $dryRun,
                ?IncrementalMode $incremental,
                bool $updateManifest,
                bool $resetManifest,
            ): DumpResult {
                self::assertSame(IncrementalMode::New, $incremental);
                self::assertTrue($dryRun);
                self::assertFalse($updateManifest);
                self::assertTrue($resetManifest);

                return new DumpResult($dump->name, '/tmp/only.sql', 0, dryRun: true);
            });
        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));

        self::assertSame(0, $tester->execute([
            'dumps' => ['only'],
            '--incremental' => 'new',
            '--dry-run' => true,
            '--no-manifest-update' => true,
            '--incremental-reset' => true,
        ]));

        $defaultDump = new DumpConfig('default-mode', entities: ['App\\Entity\\Order'], incrementalDefaultMode: 'report');
        $defaultDumper = $this->createMock(SubsetDumper::class);
        $defaultDumper->expects(self::once())
            ->method('dump')
            ->willReturnCallback(static function (
                DumpConfig $dump,
                ?string $outputDirectory,
                ?DumpProgressListenerInterface $progress,
                ?string $schema,
                string|array|null $format,
                bool $dryRun,
                ?IncrementalMode $incremental,
            ): DumpResult {
                self::assertSame(IncrementalMode::Report, $incremental);
                return new DumpResult($dump->name, '/tmp/default-mode.sql', 0, changes: new ChangeSet([], []));
            });
        $defaultTester = new CommandTester(new SubsetDumpCommand(new DumpRegistry(['default-mode' => $defaultDump]), $defaultDumper));
        self::assertSame(0, $defaultTester->execute(['dumps' => ['default-mode']]));
        self::assertStringContainsString('Reported changes', $defaultTester->getDisplay());
    }

    public function testIncrementalRejectsInvalidModesAndConflictingOptions(): void
    {
        $registry = new DumpRegistry(['only' => new DumpConfig('only', entities: ['App\\Entity\\Order'])]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');
        $dumper->expects(self::never())->method('summarize');
        $command = new SubsetDumpCommand($registry, $dumper);

        foreach ([
            ['dumps' => ['only'], '--incremental' => 'invalid'],
            ['dumps' => ['only'], '--incremental' => 'new', '--delete' => true],
            ['dumps' => ['only'], '--incremental' => 'report', '--summary' => true],
            ['dumps' => ['only'], '--incremental' => null, '--check-cycles' => true],
            ['--incremental' => null, '--list' => true],
            ['dumps' => ['only'], '--incremental-reset' => true],
        ] as $arguments) {
            $tester = new CommandTester($command);
            self::assertSame(1, $tester->execute($arguments));
        }
    }

    public function testInvalidAutodiscoveryOverridesAreRejected(): void
    {
        $registry = new DumpRegistry(['only' => new DumpConfig('only', entities: ['App\\Entity\\One'])]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::never())->method('dump');
        $command = new SubsetDumpCommand($registry, $dumper, null, new AdHocDumpFactory(), new IdListParser());

        foreach ([
            ['dumps' => ['only'], '--autodiscovery' => true, '--no-autodiscovery' => true],
            ['dumps' => ['only'], '--autodiscovery-depth' => '0'],
            ['dumps' => ['only'], '--autodiscovery-exclude' => ['']],
        ] as $arguments) {
            $tester = new CommandTester($command);
            self::assertSame(1, $tester->execute($arguments));
        }
    }
}