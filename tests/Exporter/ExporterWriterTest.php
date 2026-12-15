<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Exporter;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Vagabit\SubsetBundle\Config\DumpConfig;
use Vagabit\SubsetBundle\Dumper\DeferredUpdate;
use Vagabit\SubsetBundle\Dumper\DumpGraph;
use Vagabit\SubsetBundle\Dumper\Record;
use Vagabit\SubsetBundle\Dumper\SubsetDumper;
use Vagabit\SubsetBundle\Exporter\AbstractRowDumpExporter;
use Vagabit\SubsetBundle\Exporter\AbstractTableDumpExporter;
use Vagabit\SubsetBundle\Exporter\ExportContext;
use Vagabit\SubsetBundle\Exporter\TableInfo;

final class ExporterWriterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'subset-writer-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testTableWriterGroupsRecordsAndProvidesColumnUnionAndLifecycle(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('first', 'things', ['id' => 1, 'first' => 'one']));
        $graph->add(new Record('second', 'things', ['id' => 2, 'second' => 'two']));
        $exporter = new TestTableExporter();

        $exporter->export($graph, $this->context());

        self::assertSame([
            ['begin'],
            ['table', 'things', ['id', 'first', 'second'], 2],
            ['row', ['id' => 1, 'first' => 'one', 'second' => null]],
            ['row', ['id' => 2, 'first' => null, 'second' => 'two']],
            ['end-table', 'things'],
            ['end'],
        ], $exporter->events);
    }

    public function testRowWriterUsesDependencyOrderAndCanEmitDeferredCycleValues(): void
    {
        $graph = new DumpGraph();
        $graph->add(new Record('dependent', 'nodes', ['id' => 2, 'parent_id' => 1], ['parent']));
        $graph->add(new Record('parent', 'nodes', ['id' => 1]));
        $orderedExporter = new TestRowExporter();
        $orderedExporter->export($graph, $this->context());

        self::assertSame(['parent', 'dependent'], array_column($orderedExporter->rows, 'key'));
        self::assertSame(['id' => 2, 'parent_id' => 1], $orderedExporter->rows[1]['values']);

        $cycle = new DumpGraph();
        $cycle->add(new Record('a', 'nodes', ['id' => 1, 'parent_id' => 2], [], ['id']));
        $cycle->add(new Record('b', 'nodes', ['id' => 2, 'parent_id' => 1], [], ['id']));
        $cycle->addDependency('a', 'b', ['parent_id'], true);
        $cycle->addDependency('b', 'a', ['parent_id'], true);
        $deferredExporter = new TestRowExporter(true);
        $deferredExporter->export($cycle, $this->context());

        self::assertSame([null, null], array_column(array_column($deferredExporter->rows, 'values'), 'parent_id'));
        self::assertCount(2, $deferredExporter->updates);
        self::assertSame(['parent_id' => 2], $deferredExporter->updates[0]->columns);
    }

    private function context(): ExportContext
    {
        return new ExportContext(
            new DumpConfig('test', entities: ['App\\Entity\\Example']),
            $this->createMock(EntityManagerInterface::class),
            $this->directory,
            SubsetDumper::SCHEMA_NONE,
        );
    }
}

final class TestTableExporter extends AbstractTableDumpExporter
{
    /** @var list<array<mixed>> */
    public array $events = [];

    public function getFormat(): string
    {
        return 'test-table';
    }

    public function getOutputPath(string $directory, string $dumpName): string
    {
        return $directory.DIRECTORY_SEPARATOR.$dumpName;
    }

    protected function begin(ExportContext $context): void
    {
        $this->events[] = ['begin'];
    }

    protected function beginTable(TableInfo $table, ExportContext $context): void
    {
        $this->events[] = ['table', $table->name, $table->columns, $table->recordCount];
    }

    protected function writeRow(array $row, Record $record, TableInfo $table): void
    {
        $this->events[] = ['row', $row];
    }

    protected function endTable(TableInfo $table): void
    {
        $this->events[] = ['end-table', $table->name];
    }

    protected function end(ExportContext $context): void
    {
        $this->events[] = ['end'];
    }
}

final class TestRowExporter extends AbstractRowDumpExporter
{
    /** @var list<array{key: string, values: array<string, mixed>}> */
    public array $rows = [];

    /** @var list<DeferredUpdate> */
    public array $updates = [];

    public function __construct(private readonly bool $defer = false)
    {
    }

    public function getFormat(): string
    {
        return 'test-row';
    }

    public function getOutputPath(string $directory, string $dumpName): string
    {
        return $directory.DIRECTORY_SEPARATOR.$dumpName;
    }

    protected function writeRow(Record $record, array $values): void
    {
        $this->rows[] = ['key' => $record->key, 'values' => $values];
    }

    protected function deferCycleColumns(): bool
    {
        return $this->defer;
    }

    protected function writeDeferredUpdate(DeferredUpdate $update): void
    {
        $this->updates[] = $update;
    }
}