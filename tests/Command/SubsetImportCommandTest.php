<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Vagabit\SubsetBundle\Command\SubsetImportCommand;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Config\DumpRegistry;
use Vagabit\SubsetBundle\Dumper\ImportResult;
use Vagabit\SubsetBundle\Dumper\SubsetImporter;

final class SubsetImportCommandTest extends TestCase
{
    public function testPassesInputDirectoryAndDisablesForeignKeysByDefault(): void
    {
        $dump = new DumpConfig('orders', entities: ['App\\Entity\\Order'], outputDirectory: '/configured');
        $registry = new DumpRegistry(['orders' => $dump]);
        $importer = $this->createMock(SubsetImporter::class);
        $importer->expects(self::once())
            ->method('import')
            ->with($dump, '/tmp/imports', true)
            ->willReturn(new ImportResult('orders', '/tmp/imports/orders.sql', 2));

        $tester = new CommandTester(new SubsetImportCommand($registry, $importer));
        self::assertSame(0, $tester->execute(['dump' => 'orders', '--input-dir' => '/tmp/imports'], ['interactive' => false]));
        self::assertStringContainsString('Imported 2 statements', $tester->getDisplay());
    }

    public function testCanKeepForeignKeysEnabled(): void
    {
        $dump = new DumpConfig('orders', entities: ['App\\Entity\\Order'], outputDirectory: '/configured');
        $registry = new DumpRegistry(['orders' => $dump]);
        $importer = $this->createMock(SubsetImporter::class);
        $importer->expects(self::once())
            ->method('import')
            ->with($dump, null, false)
            ->willReturn(new ImportResult('orders', '/configured/orders.sql', 2));

        $tester = new CommandTester(new SubsetImportCommand($registry, $importer));
        self::assertSame(0, $tester->execute([
            'dump' => 'orders',
            '--no-disable-foreign-keys' => true,
            '--force' => true,
        ], ['interactive' => false]));
    }

    public function testUnknownDumpReturnsFailure(): void
    {
        $importer = $this->createMock(SubsetImporter::class);
        $importer->expects(self::never())->method('import');

        $tester = new CommandTester(new SubsetImportCommand(new DumpRegistry(), $importer));
        self::assertSame(1, $tester->execute(['dump' => 'missing'], ['interactive' => false]));
        self::assertStringContainsString('Unknown subset dump', $tester->getDisplay());
    }

    public function testDeclinedConfirmationDoesNotImport(): void
    {
        $dump = new DumpConfig('orders', entities: ['App\\Entity\\Order'], outputDirectory: '/configured');
        $importer = $this->createMock(SubsetImporter::class);
        $importer->expects(self::never())->method('import');

        $tester = new CommandTester(new SubsetImportCommand(new DumpRegistry(['orders' => $dump]), $importer));
        $tester->setInputs(['no']);
        self::assertSame(0, $tester->execute(['dump' => 'orders'], ['interactive' => true]));
        self::assertStringContainsString('Import cancelled', $tester->getDisplay());
    }
}