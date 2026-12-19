<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Command;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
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

    public function testSingleDumpAndOutputDirectoryOverride(): void
    {
        $registry = new DumpRegistry([
            'only' => new DumpConfig('only', entities: ['App\\Entity\\One'], outputDirectory: '/configured'),
        ]);
        $dumper = $this->createMock(SubsetDumper::class);
        $dumper->expects(self::once())
            ->method('dump')
            ->with(self::isInstanceOf(DumpConfig::class), '/tmp/override', self::isInstanceOf(DumpProgressListenerInterface::class), null)
            ->willReturn(new DumpResult('only', '/tmp/override/only.sql', 3));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['only'], '--output-dir' => '/tmp/override']));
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
        self::assertStringContainsString('no files were written', $tester->getDisplay());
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
            entityCounts: ['App\\Entity\\One' => 2],
        ));

        $tester = new CommandTester(new SubsetDumpCommand($registry, $dumper));
        self::assertSame(0, $tester->execute(['dumps' => ['summary']]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('Summary', $display);
        self::assertStringContainsString('App\\Entity\\One', $display);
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
        $dump = new DumpConfig('summary', entities: ['App\\Entity\\User']);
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
                ['App\\Entity\\User' => 2],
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
        self::assertStringContainsString('Total records: 3', $display);
        self::assertStringContainsString('BFS levels: 2', $display);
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