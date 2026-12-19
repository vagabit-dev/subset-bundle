<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Exporter;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\Record;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Exporter\CsvDumpExporter;
use Vagabit\SubsetBundle\Exporter\ExportContext;

final class CsvDumpExporterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'subset-csv-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        foreach (scandir($this->directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $path = $this->directory.DIRECTORY_SEPARATOR.$entry;
                if (is_dir($path)) {
                    foreach (scandir($path) ?: [] as $child) {
                        if ($child !== '.' && $child !== '..') {
                            unlink($path.DIRECTORY_SEPARATOR.$child);
                        }
                    }
                    rmdir($path);
                } else {
                    unlink($path);
                }
            }
        }
        rmdir($this->directory);
    }

    public function testWritesColumnUnionAndOriginalDeferredValuesWithCsvEncodings(): void
    {
        $outputPath = $this->directory.DIRECTORY_SEPARATOR.'nodes';
        $graph = new DumpGraph();
        $graph->add(new Record(
            'Node:1@nodes',
            'nodes',
            ['id' => 1, 'parent_id' => 2, 'active' => true, 'payload' => "\x00\xFF", 'first' => 'one'],
            identifierColumns: ['id'],
            binaryColumns: ['payload'],
        ));
        $graph->add(new Record(
            'Node:2@nodes',
            'nodes',
            ['id' => 2, 'parent_id' => 1, 'active' => false, 'payload' => null, 'second' => 'two'],
            identifierColumns: ['id'],
            binaryColumns: ['payload'],
        ));
        $graph->addDependency('Node:1@nodes', 'Node:2@nodes', ['parent_id'], true);
        $graph->addDependency('Node:2@nodes', 'Node:1@nodes', ['parent_id'], true);

        $exporter = new CsvDumpExporter();
        $exporter->export($graph, $this->context($outputPath));

        $rows = $this->readCsv($outputPath.DIRECTORY_SEPARATOR.'nodes.csv');
        self::assertSame(['id', 'parent_id', 'active', 'payload', 'first', 'second'], $rows[0]);
        self::assertSame(['1', '2', '1', '00ff', 'one', ''], $rows[1]);
        self::assertSame(['2', '1', '0', '', '', 'two'], $rows[2]);
    }

    public function testSanitizesTableNamesAndAddsSuffixOnFilenameCollision(): void
    {
        $outputPath = $this->directory.DIRECTORY_SEPARATOR.'tables';
        $graph = new DumpGraph();
        $graph->add(new Record('one', 'foo/bar', ['id' => 1]));
        $graph->add(new Record('two', 'foo?bar', ['id' => 2]));

        (new CsvDumpExporter())->export($graph, $this->context($outputPath));

        self::assertFileExists($outputPath.DIRECTORY_SEPARATOR.'foo_bar.csv');
        self::assertFileExists($outputPath.DIRECTORY_SEPARATOR.'foo_bar-2.csv');
    }

    public function testUsesConfiguredTextForNullValues(): void
    {
        $outputPath = $this->directory.DIRECTORY_SEPARATOR.'nulls';
        $graph = new DumpGraph();
        $graph->add(new Record('one', 'nullable_values', ['value' => null]));

        (new CsvDumpExporter('NULL'))->export($graph, $this->context($outputPath));

        self::assertSame([
            ['value'],
            ['NULL'],
        ], $this->readCsv($outputPath.DIRECTORY_SEPARATOR.'nullable_values.csv'));
    }

    public function testWritesModifiedRowsToAnUpdatesFileWithTheSameHeader(): void
    {
        $outputPath = $this->directory.DIRECTORY_SEPARATOR.'updates';
        $graph = new DumpGraph();
        $graph->add(new Record('Account:1@accounts', 'accounts', ['id' => 1, 'email' => 'new@example.test'], identifierColumns: ['id']));
        $graph->add(new Record('Account:2@accounts', 'accounts', ['id' => 2, 'email' => 'changed@example.test'], identifierColumns: ['id']));

        (new CsvDumpExporter())->export($graph, $this->context($outputPath, updateKeys: ['Account:2@accounts' => true]));

        self::assertSame([
            ['id', 'email'],
            ['1', 'new@example.test'],
        ], $this->readCsv($outputPath.DIRECTORY_SEPARATOR.'accounts.csv'));
        self::assertSame([
            ['id', 'email'],
            ['2', 'changed@example.test'],
        ], $this->readCsv($outputPath.DIRECTORY_SEPARATOR.'accounts.updates.csv'));
    }

    public function testUpdateOnlyTableDoesNotCreateAnEmptyInsertFile(): void
    {
        $outputPath = $this->directory.DIRECTORY_SEPARATOR.'update-only';
        $graph = new DumpGraph();
        $graph->add(new Record('Account:1@accounts', 'accounts', ['id' => 1, 'email' => 'changed@example.test'], identifierColumns: ['id']));

        (new CsvDumpExporter())->export($graph, $this->context($outputPath, updateKeys: ['Account:1@accounts' => true]));

        self::assertFileExists($outputPath.DIRECTORY_SEPARATOR.'accounts.updates.csv');
        self::assertFileDoesNotExist($outputPath.DIRECTORY_SEPARATOR.'accounts.csv');
    }

    public function testRejectsSchemaOutput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('CSV export does not support schema output.');

        (new CsvDumpExporter())->export(new DumpGraph(), $this->context($this->directory, SubsetDumper::SCHEMA_FULL));
    }

    private function context(
        string $outputPath,
        string $schemaMode = SubsetDumper::SCHEMA_NONE,
        array $updateKeys = [],
    ): ExportContext
    {
        return new ExportContext(
            new DumpConfig('test', entities: ['App\\Entity\\Example']),
            $this->createMock(EntityManagerInterface::class),
            $outputPath,
            $schemaMode,
            [],
            $updateKeys,
        );
    }

    /** @return list<list<string|null>> */
    private function readCsv(string $file): array
    {
        $handle = fopen($file, 'rb');
        self::assertNotFalse($handle);
        $rows = [];
        try {
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }
}